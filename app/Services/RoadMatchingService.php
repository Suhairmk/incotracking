<?php

namespace App\Services;

use App\Models\LocationPoint;
use App\Support\Geo;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class RoadMatchingService
{
    private const CHUNK_POINTS = 75;

    private array $points = [];

    private array $edges = [];

    private array $matched = [];

    private bool $pending = false;

    private readonly float $deadline;

    private ?array $lastSnap = null;

    public bool $unavailable = false;

    public function __construct(private readonly string $revision)
    {
        $this->deadline = microtime(true) + 35;
    }

    public function segment(?string $activity, LocationPoint $start, LocationPoint $end, float $meters): void
    {
        $seconds = $end->recorded_at->timestamp - $start->recorded_at->timestamp;
        if ($activity !== 'vehicle' || $seconds < 1 || $seconds > 12 || $meters < 3
            || max($start->accuracy_meters, $end->accuracy_meters) > 25) {
            $this->flush();
            $this->lastSnap = null;

            return;
        }
        if ($this->points !== [] && end($this->points)->id !== $start->id) {
            $this->flush();
            $this->lastSnap = null;
        }
        if ($this->points === []) {
            $this->points[] = $start;
        }
        $this->points[] = $end;
        $this->edges[] = $meters;
        if (count($this->points) === self::CHUNK_POINTS) {
            $this->flush();
        }
    }

    public function flush(): void
    {
        $points = $this->points;
        $edges = $this->edges;
        $this->points = $this->edges = [];
        if (count($points) < 4 || array_sum($edges) < 40) {
            return;
        }
        $first = $points[0];
        $last = end($points);
        $key = "osrm:{$this->revision}:{$first->id}:{$last->id}";
        $result = Cache::get($key);
        if ($result === null) {
            if ($this->unavailable || microtime(true) >= $this->deadline) {
                $this->pending = true;
                $this->lastSnap = null;

                return;
            }
            $result = $this->match($points, $edges);
            if ($result === null) {
                $this->unavailable = true;
                $this->lastSnap = null;

                return;
            }
            Cache::put($key, $result, now()->addDays(2));
        }

        if ($result === false || ($this->lastSnap !== null && $this->lastSnap['id'] === $first->id
            && $this->separation($this->lastSnap['location'], $result['start_snap']) > 12)) {
            $this->lastSnap = null;

            return;
        }
        $this->lastSnap = ['id' => $last->id, 'location' => $result['end_snap']];
        $this->matched[] = [
            'start_point_id' => $first->id,
            'end_point_id' => $last->id,
            'gps_meters' => array_sum($edges),
            'meters' => $result['meters'],
            'legs' => count($edges),
            'confidence' => $result['confidence'],
        ];
    }

    public function finish(): array
    {
        $this->flush();

        return [
            'pending' => $this->pending,
            'matched_meters' => array_sum(array_column($this->matched, 'meters')),
            'replaced_meters' => array_sum(array_column($this->matched, 'gps_meters')),
            'estimated_segment_count' => array_sum(array_column($this->matched, 'legs')),
            'estimated_sections' => $this->matched,
        ];
    }

    private function match(array $points, array $edges): array|false|null
    {
        $coordinates = array_map(fn (LocationPoint $point): string => sprintf('%.7F,%.7F',
            Geo::fromE7($point->longitude_e7),
            Geo::fromE7($point->latitude_e7),
        ), $points);
        $timestamps = array_map(fn (LocationPoint $point): int => $point->recorded_at->timestamp, $points);
        $accuracies = array_map(fn (LocationPoint $point): int => max(3, min(20, $point->accuracy_meters)), $points);

        try {
            $response = Http::acceptJson()->withoutRedirecting()->connectTimeout(1)->timeout(3)
                ->get(config('tracking.osrm_url').'/match/v1/driving/'.implode(';', $coordinates), [
                    'timestamps' => implode(';', $timestamps),
                    'radiuses' => implode(';', $accuracies),
                    'gaps' => 'split',
                    'tidy' => 'false',
                    'steps' => 'false',
                    'overview' => 'false',
                ]);
        } catch (ConnectionException) {
            return null;
        }

        if ($response->serverError() || in_array($response->status(), [401, 403, 429], true)) {
            return null;
        }
        $data = $response->json();
        if (! $response->successful() || ($data['code'] ?? null) !== 'Ok'
            || ! is_array($data['matchings'] ?? null) || count($data['matchings']) !== 1
            || ! is_array($data['tracepoints'] ?? null) || count($data['tracepoints']) !== count($points)) {
            return false;
        }
        $matching = $data['matchings'][0];
        $confidence = $matching['confidence'] ?? null;
        $legs = $matching['legs'] ?? null;
        if (! is_numeric($confidence) || ! is_finite((float) $confidence)
            || $confidence < config('tracking.osrm_min_confidence', 0.85) || $confidence > 1
            || ! is_array($legs) || count($legs) !== count($edges)) {
            return false;
        }
        foreach ($points as $index => $point) {
            $trace = $data['tracepoints'][$index];
            $location = $trace['location'] ?? null;
            if (($trace['matchings_index'] ?? null) !== 0 || ($trace['waypoint_index'] ?? null) !== $index
                || ! $this->validCoordinate($location)
                || $this->separation([Geo::fromE7($point->longitude_e7), Geo::fromE7($point->latitude_e7)], $location)
                    > max(12, $point->accuracy_meters * 1.5)) {
                return false;
            }
        }
        $meters = 0.0;
        foreach ($edges as $index => $gps) {
            $distance = $legs[$index]['distance'] ?? null;
            $seconds = $timestamps[$index + 1] - $timestamps[$index];
            if (! is_numeric($distance) || ! is_finite((float) $distance) || $distance < 0
                || $distance > max($gps * 1.6, $gps + 18)
                || Geo::speedKmh((float) $distance, $seconds) > (float) config('tracking.max_speed_kmh', 180)) {
                return false;
            }
            $meters += $distance;
        }
        $baseline = array_sum($edges);
        if ($meters < $baseline * 0.82 || $meters > $baseline * 1.22) {
            return false;
        }

        return [
            'meters' => $meters,
            'confidence' => (float) $confidence,
            'start_snap' => $data['tracepoints'][0]['location'],
            'end_snap' => $data['tracepoints'][count($points) - 1]['location'],
        ];
    }

    private function validCoordinate(mixed $coordinate): bool
    {
        return is_array($coordinate) && count($coordinate) === 2
            && is_numeric($coordinate[0] ?? null) && abs($coordinate[0]) <= 180
            && is_numeric($coordinate[1] ?? null) && abs($coordinate[1]) <= 90;
    }

    private function separation(array $first, array $last): float
    {
        return Geo::distanceMeters(Geo::toE7($first[1]), Geo::toE7($first[0]), Geo::toE7($last[1]), Geo::toE7($last[0]));
    }
}
