<?php

namespace App\Http\Controllers\Employee;

use App\Enums\OrderStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Employee\StoreOrderRequest;
use App\Http\Requests\Employee\UpdateOrderRequest;
use App\Http\Resources\OrderResource;
use App\Models\ActivityLog;
use App\Models\NotificationMessage;
use App\Models\Order;
use App\Models\Product;
use App\Models\Shop;
use App\Models\ShopCreditEntry;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\NotificationService;
use App\Support\BusinessTime;
use App\Support\Tax;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Orders are placed from the field — online, or from the offline queue once
 * connectivity returns — and can be marked delivered by the executive who
 * created them. Administrators read every order through AdminOrderController,
 * which subclasses this one so filtering behaves identically for both roles.
 */
class EmployeeOrderController extends Controller
{
    /**
     * Relations every response carries, so lists and details render without
     * N+1 queries.
     */
    protected const RELATIONS = [
        'shop',
        'employee:id,name,employee_code',
        'items',
        'deliveredBy:id,name',
        'cancelledBy:id,name',
    ];

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['nullable', 'in:pending,delivered,cancelled'],
            'shop_id' => ['nullable', 'integer', 'exists:shops,id'],
            'q' => ['nullable', 'string', 'max:120'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $paginator = $this->filteredQuery($validated, $request->user()->id)
            ->paginate((int) ($validated['per_page'] ?? 20))
            ->withQueryString();

        return response()->json([
            'data' => OrderResource::collection($paginator->getCollection()),
            'meta' => $this->meta($validated, $paginator),
        ]);
    }

    /**
     * Places an order. The device-supplied client id makes the call safe to
     * repeat: an offline upload that timed out but actually landed is
     * recognised as the same order, not a second one, and only a genuinely
     * new order notifies the administrators.
     */
    public function store(StoreOrderRequest $request, NotificationService $notifications): JsonResponse
    {
        $data = $request->validated();
        $actor = $request->user();

        $clientOrderId = strtoupper($data['client_order_id']);
        $order = Order::query()->where('client_order_id', $clientOrderId)->first();
        $created = false;

        if ($order === null) {
            $this->ensureOrderUploadWasNotDeleted($clientOrderId);
            // Only a shop this executive may actually see can be ordered
            // from. Checked here rather than in the request so a retried
            // offline upload still lands after the shop was hidden.
            $shop = Shop::query()->find($data['shop_id']);
            abort_if($shop === null, 422, 'This shop is no longer in the directory.');
            $this->authorize('view', $shop);

            try {
                $order = DB::transaction(function () use ($data, $actor, $clientOrderId, $notifications): Order {
                    $order = $this->insertOrder($data, $actor->id);
                    // The original insert and deletion may both have finished since the first lookup.
                    $this->ensureOrderUploadWasNotDeleted($clientOrderId, lock: true);
                    if (! $actor->isAdmin()) {
                        $this->notifyOrderPlaced($order, $notifications);
                    }

                    return $order;
                }, 3);
                $created = true;
            } catch (UniqueConstraintViolationException $exception) {
                // A concurrent retry of the same upload won the race.
                $order = Order::query()->where('client_order_id', $clientOrderId)->first();
                if ($order === null) {
                    $this->ensureOrderUploadWasNotDeleted($clientOrderId);
                    throw $exception;
                }
            }
        }

        abort_if(! $created && $order->employee_id !== $actor->id, 409, 'This order ID is already in use.');

        return response()->json([
            'data' => new OrderResource($order->load(self::RELATIONS)),
            'message' => $created ? 'Order placed.' : 'Order already recorded.',
        ], $created ? 201 : 200);
    }

    private function ensureOrderUploadWasNotDeleted(string $clientOrderId, bool $lock = false): void
    {
        $deleted = DB::table('deleted_order_uploads')
            ->where('client_order_hash', hash('sha256', $clientOrderId))
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->first(['order_id']);
        abort_if($deleted !== null, 410, 'This order was permanently deleted.');
    }

    private function notifyOrderPlaced(Order $order, NotificationService $notifications): void
    {
        $itemCount = $order->items()->count();

        $notifications->notifyAdmins(
            'New order '.$order->order_number,
            sprintf(
                '%s placed an order for %s — ₹%s (GST included) · %d item%s.',
                $order->employee?->name ?? 'An executive',
                $order->shop?->name ?? 'a shop',
                number_format($order->total_paise / 100, 2, '.', ','),
                $itemCount,
                $itemCount === 1 ? '' : 's',
            ),
            [
                'type' => 'order',
                'order_id' => $order->id,
                'order_number' => $order->order_number,
                'shop_id' => $order->shop_id,
                'total_paise' => $order->total_paise,
            ],
        );
    }

    public function show(Request $request, Order $order): JsonResponse
    {
        $this->authorize('view', $order);

        return response()->json([
            'data' => new OrderResource($order->load(self::RELATIONS)),
        ]);
    }

    public function destroy(Request $request, int $order, ActivityLogger $logger): JsonResponse
    {
        $actor = $request->user();
        DB::transaction(function () use ($actor, $order, $logger): void {
            $saved = Order::withTrashed()->lockForUpdate()->find($order);
            if ($saved === null) {
                // A retry can only confirm a deletion visible to this caller.
                $deleted = $actor->isAdmin()
                    ? DB::table('deleted_order_uploads')->where('order_id', $order)->exists()
                    : ActivityLog::query()->where('user_id', $actor->id)
                        ->where('action', 'order.deleted')->where('subject_type', class_basename(Order::class))
                        ->where('subject_id', $order)->exists();
                abort_unless($deleted, 404);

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
            $logger->log('order.deleted', $actor, $saved, ['order_number' => $saved->order_number]);
        }, 3);

        return response()->json(['message' => 'Order deleted.']);
    }

    public function update(UpdateOrderRequest $request, Order $order): JsonResponse
    {
        $data = $request->validated();
        $order = DB::transaction(function () use ($order, $data): Order {
            $saved = $this->lockOrderForEdit($order, (int) $data['revision']);
            $this->saveItemsAndTotals($saved, $data['items'], $saved->tax_rate_bp ?? 0);
            $saved->update([
                'revision' => $saved->revision + 1,
                'notes' => filled($data['notes'] ?? null) ? trim($data['notes']) : null,
            ]);

            $this->updateLinkedSales($saved);

            return $saved;
        }, 3);

        return response()->json([
            'data' => new OrderResource($order->load(self::RELATIONS)),
            'message' => 'Order updated.',
        ]);
    }

    public function updateCashDiscount(Request $request, Order $order): JsonResponse
    {
        abort_unless($request->user()->is_active, 403);
        $this->authorize('update', $order);
        $validated = $request->validate([
            'revision' => ['required', 'integer', 'min:1'],
            'cash_discount_paise' => ['required', 'integer', 'min:0'],
        ]);

        $order = DB::transaction(function () use ($order, $validated): Order {
            $saved = $this->lockOrderForEdit($order, (int) $validated['revision']);
            $items = $saved->items()->get();
            $gross = 0;
            $lineTax = 0;

            abort_if($items->isEmpty(), 409, 'Add order items before setting a cash discount.');
            foreach ($items as $item) {
                $quoted = $item->unit_price_paise * $item->quantity;
                abort_if($item->grossTotalPaise() !== $quoted, 409, 'Correct the saved order prices before setting a cash discount.');
                $gross += $quoted;
                $lineTax += $item->line_tax_paise ?? 0;
            }
            abort_if($saved->total_paise + ($saved->cash_discount_paise ?? 0) !== $gross, 409, 'Correct the saved order prices before setting a cash discount.');

            $this->saveTotals($saved, $gross, $lineTax, $saved->tax_rate_bp ?? 0, (int) $validated['cash_discount_paise']);
            $saved->increment('revision');
            $this->updateLinkedSales($saved);

            return $saved;
        }, 3);

        return response()->json([
            'data' => new OrderResource($order->load(self::RELATIONS)),
            'message' => 'Cash discount updated.',
        ]);
    }

    private function lockOrderForEdit(Order $order, int $revision): Order
    {
        $saved = Order::query()->lockForUpdate()->findOrFail($order->id);
        abort_if($saved->status === OrderStatus::Cancelled, 409, 'Cancelled orders cannot be edited.');
        abort_if($saved->revision !== $revision, 409, 'This order has changed. Reopen it to get the latest details.');

        Shop::withTrashed()->lockForUpdate()->findOrFail($saved->shop_id);

        return $saved;
    }

    private function updateLinkedSales(Order $order): void
    {
        $this->orderSales($order)->get()->each(
            fn (ShopCreditEntry $entry) => $entry->update(['amount_paise' => $order->total_paise]),
        );
    }

    /**
     * `pending` is the only state that moves: it can become delivered (by an
     * administrator or the executive who placed it) or cancelled while still
     * outstanding. Repeating a status that already applies is a no-op so a
     * retried tap never errors.
     */
    public function updateStatus(Request $request, Order $order): JsonResponse
    {
        $this->authorize('updateStatus', $order);

        $validated = $request->validate([
            'status' => ['required', 'in:delivered,cancelled'],
        ]);

        $target = OrderStatus::from($validated['status']);
        $order = DB::transaction(fn (): Order => $this->changeStatus(
            Order::query()->lockForUpdate()->findOrFail($order->id),
            $request->user(),
            $target,
        ));

        return response()->json([
            'data' => new OrderResource($order->load(self::RELATIONS)),
            'message' => 'Order marked '.$target->label().'.',
        ]);
    }

    /**
     * The scope shared by both roles: an executive's view is limited to the
     * orders they placed, an administrator's sees everything and adds the
     * employee filter.
     *
     * @param  array<string, mixed>  $validated
     */
    protected function filteredQuery(array $validated, ?int $viewerId = null): Builder
    {
        $query = Order::query()->with(self::RELATIONS)->orderByDesc('id');

        if ($viewerId !== null) {
            $query->where('employee_id', $viewerId);
        }

        $query->when($validated['status'] ?? null, fn (Builder $q, string $status) => $q->where('status', $status));
        $query->when($validated['shop_id'] ?? null, fn (Builder $q, int $shopId) => $q->where('shop_id', $shopId));

        if (filled($validated['q'] ?? null)) {
            $term = '%'.trim($validated['q']).'%';

            $query->where(function (Builder $query) use ($term): void {
                $query->where('order_number', 'like', $term)
                    ->orWhereHas('shop', fn (Builder $q) => $q->where('name', 'like', $term))
                    ->orWhereHas('employee', fn (Builder $q) => $q->where('name', 'like', $term));
            });
        }

        if (filled($validated['from'] ?? null)) {
            [$start] = BusinessTime::utcBounds((string) $validated['from']);
            $query->where('created_at', '>=', $start);
        }

        if (filled($validated['to'] ?? null)) {
            [, $end] = BusinessTime::utcBounds((string) $validated['to']);
            $query->where('created_at', '<', $end);
        }

        return $query;
    }

    /**
     * @param  array<string, mixed>  $validated
     * @param  LengthAwarePaginator  $paginator
     * @return array<string, mixed>
     */
    protected function meta(array $validated, $paginator): array
    {
        return [
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
            'from' => $validated['from'] ?? null,
            'to' => $validated['to'] ?? null,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function insertOrder(array $data, int $employeeId): Order
    {
        Shop::query()->lockForUpdate()->findOrFail($data['shop_id']);

        $order = Order::create([
            'client_order_id' => strtoupper($data['client_order_id']),
            'shop_id' => (int) $data['shop_id'],
            'employee_id' => $employeeId,
            'status' => OrderStatus::Pending,
            'total_paise' => 0,
            'with_gst' => $data['with_gst'] ?? true,
            'deliver_by_distributor' => $data['deliver_by_distributor'] ?? false,
            'notes' => filled($data['notes'] ?? null) ? trim($data['notes']) : null,
            'device_created_at' => $data['device_created_at'],
            'server_recorded_at' => now('UTC'),
            // Grouping key for reports: the placement day in the company's
            // timezone, not the server's UTC insert day.
            'business_date' => CarbonImmutable::parse($data['device_created_at'])
                ->setTimezone(BusinessTime::timezone())
                ->toDateString(),
        ]);

        $this->saveItemsAndTotals($order, $data['items'], Tax::ORDER_RATE_BP);
        $order->update([
            // Built from the auto-increment id so it is unique without a sequence table.
            'order_number' => sprintf(
                'ORD-%s-%06d',
                str_replace('-', '', BusinessTime::today()),
                $order->id,
            ),
        ]);

        if (! $order->deliver_by_distributor) {
            ShopCreditEntry::create([
                'shop_id' => $order->shop_id,
                'type' => ShopCreditEntry::TYPE_SALE,
                'amount_paise' => $order->total_paise,
                'entry_date' => $order->business_date,
                'reference' => $order->order_number,
                'details' => 'Order '.$order->order_number,
                'order_id' => $order->id,
                'source' => ShopCreditEntry::SOURCE_ORDER,
                'created_by' => $employeeId,
            ]);
        }

        return $order->fresh();
    }

    /**
     * @param  list<array{product_id: int, quantity: int, unit_price_paise: int, free_quantity?: int, id?: int}>  $lines
     */
    private function saveItemsAndTotals(Order $order, array $lines, int $rateBp): void
    {
        $existingItems = $order->items()->get()->keyBy('id');
        $newLines = array_filter($lines, fn (array $line): bool => ! isset($line['id']));
        $products = Product::query()->whereIn('id', array_column($newLines, 'product_id'))
            ->get(['id', 'name', 'unit'])->keyBy('id');
        $keptIds = [];
        $total = 0;
        $tax = 0;

        foreach ($lines as $line) {
            $productId = (int) $line['product_id'];
            $item = isset($line['id']) ? $existingItems->get((int) $line['id']) : null;
            if (isset($line['id']) && $item?->product_id !== $productId) {
                throw ValidationException::withMessages(['items' => 'A line does not match an item on this order.']);
            }

            $quantity = (int) $line['quantity'];
            $unitPrice = (int) $line['unit_price_paise'];
            $gross = $quantity * $unitPrice;
            $lineTax = Tax::includedLineTax($gross, $rateBp);
            $total += $gross;
            $tax += $lineTax;

            $attributes = [
                'unit_price_paise' => $unitPrice,
                'quantity' => $quantity,
                'free_quantity' => (int) ($line['free_quantity'] ?? $item?->free_quantity ?? 0),
                'line_total_paise' => $gross - $lineTax,
                'line_tax_paise' => $lineTax,
                'tax_rate_bp' => $rateBp,
            ];

            if ($item !== null) {
                $item->update($attributes);
                $keptIds[] = $item->id;

                continue;
            }

            $product = $products->get($productId);
            if ($product === null) {
                throw ValidationException::withMessages(['items' => 'A product in this order no longer exists.']);
            }

            $order->items()->create([
                ...$attributes,
                'product_id' => $product->id,
                'product_name' => $product->name,
                'unit' => $product->unit,
            ]);
        }

        $removedIds = $existingItems->except($keptIds)->modelKeys();
        if ($removedIds !== []) {
            $order->items()->whereKey($removedIds)->delete();
        }

        $this->saveTotals($order, $total, $tax, $rateBp, $order->cash_discount_paise ?? 0);
    }

    private function saveTotals(Order $order, int $gross, int $lineTax, int $rateBp, int $discount): void
    {
        if ($discount > $gross) {
            throw ValidationException::withMessages([
                'cash_discount_paise' => 'The cash discount cannot exceed the items total.',
            ]);
        }

        $payable = $gross - $discount;
        $tax = $discount > 0 ? Tax::includedLineTax($payable, $rateBp) : $lineTax;
        $order->update([
            'cash_discount_paise' => $discount,
            'total_paise' => $payable,
            'subtotal_paise' => $payable - $tax,
            'tax_paise' => $tax,
            'tax_rate_bp' => $rateBp,
        ]);
    }

    protected function changeStatus(Order $order, User $actor, OrderStatus $target): Order
    {
        if ($order->status === $target) {
            return $order;
        }

        if (! $order->isPending()) {
            throw ValidationException::withMessages([
                'status' => 'Only a pending order can change status; this one is '.$order->status->label().'.',
            ]);
        }

        $attributes = ['status' => $target];

        if ($target === OrderStatus::Delivered) {
            $attributes['delivered_at'] = now('UTC');
            $attributes['delivered_by'] = $actor->id;
        } else {
            $attributes['cancelled_at'] = now('UTC');
            $attributes['cancelled_by'] = $actor->id;
        }

        $order->fill($attributes)->save();

        if ($target === OrderStatus::Cancelled) {
            $this->withdrawOrderSale($order);
        }

        return $order;
    }

    protected function withdrawOrderSale(Order $order, bool $permanently = false): void
    {
        Shop::withTrashed()->lockForUpdate()->findOrFail($order->shop_id);

        $sales = $this->orderSales($order);
        if ($permanently) {
            $sales->withTrashed()->get()->each(fn (ShopCreditEntry $entry) => $entry->forceDelete());

            return;
        }

        $sales->get()->each(fn (ShopCreditEntry $entry) => $entry->delete());
    }

    /** @return Builder<ShopCreditEntry> */
    private function orderSales(Order $order): Builder
    {
        return ShopCreditEntry::query()
            ->where('order_id', $order->id)
            ->where('source', ShopCreditEntry::SOURCE_ORDER)
            ->where('type', ShopCreditEntry::TYPE_SALE);
    }
}
