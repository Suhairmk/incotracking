<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Employee\EmployeeOrderController;
use App\Http\Resources\OrderResource;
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
    public function destroy(Request $request, Order $order, ActivityLogger $logger): JsonResponse
    {
        $this->authorize('delete', $order);

        DB::transaction(function () use ($request, $order, $logger): void {
            $saved = Order::withTrashed()->lockForUpdate()->findOrFail($order->id);
            if ($saved->trashed()) {
                return;
            }

            $this->withdrawOrderSale($saved);
            $saved->delete();
            $logger->log('order.deleted', $request->user(), $saved, ['order_number' => $saved->order_number]);
        });

        return response()->json(['message' => 'Order deleted.']);
    }

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['nullable', 'in:pending,delivered,cancelled'],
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

        $paginator = $query->paginate((int) ($validated['per_page'] ?? 20))->withQueryString();

        return response()->json([
            'data' => OrderResource::collection($paginator->getCollection()),
            'meta' => $this->meta($validated, $paginator),
        ]);
    }
}
