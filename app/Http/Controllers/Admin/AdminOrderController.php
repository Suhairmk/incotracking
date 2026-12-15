<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Employee\EmployeeOrderController;
use App\Http\Resources\OrderResource;
use App\Models\NotificationMessage;
use App\Models\Order;
use App\Services\ActivityLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The administrator's view of the orders queue: same filtering and status
 * machinery as the field app (it lives in the employee controller), only the
 * ownership scope is dropped so every executive's orders appear, plus the
 * attribution filter.
 */
class AdminOrderController extends EmployeeOrderController
{
    public function destroy(Request $request, int $order, ActivityLogger $logger): JsonResponse
    {
        DB::transaction(function () use ($request, $order, $logger): void {
            $saved = Order::withTrashed()->lockForUpdate()->find($order);
            if ($saved === null) {
                abort_unless(DB::table('deleted_order_uploads')->where('order_id', $order)->exists(), 404);

                return;
            }

            $this->authorize('delete', $saved);
            $this->withdrawOrderSale($saved, permanently: true);
            NotificationMessage::query()->where('data->type', 'order')
                ->whereIn('data->order_id', [$saved->id, (string) $saved->id])
                ->delete();
            DB::table('deleted_order_uploads')->insert([
                'client_order_hash' => hash('sha256', $saved->client_order_id),
                'order_id' => $saved->id,
            ]);
            $saved->forceDelete();
            $logger->log('order.deleted', $request->user(), $saved, ['order_number' => $saved->order_number]);
        }, 3);

        return response()->json(['message' => 'Order deleted.']);
    }

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['nullable', 'in:pending,delivered,cancelled'],
            'with_gst' => ['sometimes', 'boolean'],
            'shop_type' => ['nullable', 'in:shop,dealer'],
            'shop_id' => ['nullable', 'integer', 'exists:shops,id'],
            'employee_id' => ['nullable', 'integer', 'exists:users,id'],
            'q' => ['nullable', 'string', 'max:120'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        // Null viewer: every order is in scope.
        $query = $this->filteredQuery($validated, null)
            ->when($validated['employee_id'] ?? null, fn ($q, int $id) => $q->where('employee_id', $id));

        if (isset($validated['with_gst'])) {
            $query->where('with_gst', (bool) $validated['with_gst']);
        }

        if (isset($validated['shop_type'])) {
            $query->whereHas('shop', fn ($shop) => $shop->where('type', $validated['shop_type']));
        }

        $paginator = $query->paginate((int) ($validated['per_page'] ?? 20))->withQueryString();

        return response()->json([
            'data' => OrderResource::collection($paginator->getCollection()),
            'meta' => $this->meta($validated, $paginator),
        ]);
    }
}
