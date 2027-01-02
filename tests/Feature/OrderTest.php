<?php

namespace Tests\Feature;

use App\Models\NotificationMessage;
use App\Models\Order;
use App\Models\Product;
use App\Models\Shop;
use App\Models\ShopCreditEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OrderTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $employee;

    private Shop $shop;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->admin()->create();
        $this->employee = User::factory()->create();
        $this->shop = Shop::factory()->create(['created_by' => $this->employee->id]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function orderPayload(array $overrides = []): array
    {
        return [
            'client_order_id' => (string) Str::ulid(),
            'shop_id' => $this->shop->id,
            'notes' => 'Deliver before noon',
            'device_created_at' => now()->subMinutes(3)->toIso8601String(),
            'items' => [
                ['product_id' => 0, 'quantity' => 2, 'unit_price_paise' => 10000],
                ['product_id' => 0, 'quantity' => 3, 'unit_price_paise' => 2500],
            ],
            ...$overrides,
        ];
    }

    public function test_an_executive_places_an_order_and_the_administrators_are_notified(): void
    {
        $first = Product::factory()->create(['name' => 'Sunflower Oil 1L', 'unit' => 'ltr', 'price_paise' => 10000]);
        $second = Product::factory()->create(['name' => 'Detergent Powder 1kg', 'unit' => 'kg', 'price_paise' => 2500]);

        Sanctum::actingAs($this->employee);

        $payload = $this->orderPayload();
        $payload['items'][0]['product_id'] = $first->id;
        $payload['items'][0]['free_quantity'] = 5;
        $payload['items'][1]['product_id'] = $second->id;

        $response = $this->postJson('/api/v1/employee/orders', $payload)->assertCreated();

        $response->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.status_label', 'Pending')
            ->assertJsonPath('data.with_gst', true)
            ->assertJsonPath('data.subtotal_paise', 23305)
            ->assertJsonPath('data.tax_paise', 4195)
            ->assertJsonPath('data.tax_rate_bp', 1800)
            ->assertJsonPath('data.taxed', true)
            ->assertJsonPath('data.business_date', now()->toDateString())
            ->assertJsonPath('data.total_paise', 27500)
            ->assertJsonPath('data.shop.id', $this->shop->id)
            ->assertJsonPath('data.employee.id', $this->employee->id)
            ->assertJsonCount(2, 'data.items')
            ->assertJsonPath('data.items.0.product_name', 'Sunflower Oil 1L')
            ->assertJsonPath('data.items.0.quantity', 2)
            ->assertJsonPath('data.items.0.free_quantity', 5)
            ->assertJsonPath('data.items.0.line_total_paise', 16949)
            ->assertJsonPath('data.items.0.line_tax_paise', 3051)
            ->assertJsonPath('data.items.0.tax_rate_bp', 1800)
            ->assertJsonPath('data.items.1.free_quantity', 0)
            ->assertJsonPath('data.items.1.line_total_paise', 6356)
            ->assertJsonPath('data.items.1.line_tax_paise', 1144);

        $orderNumber = $response->json('order_number') ?? $response->json('data.order_number');
        $this->assertMatchesRegularExpression('/^ORD-\d{8}-\d{6}$/', $orderNumber);

        $this->assertDatabaseHas('orders', [
            'order_number' => $orderNumber,
            'shop_id' => $this->shop->id,
            'employee_id' => $this->employee->id,
            'status' => 'pending',
            'total_paise' => 27500,
            'subtotal_paise' => 23305,
            'tax_paise' => 4195,
            'tax_rate_bp' => 1800,
            'business_date' => now()->toDateString(),
            'client_order_id' => $payload['client_order_id'],
        ]);
        $this->assertDatabaseHas('order_items', [
            'order_id' => $response->json('data.id'),
            'product_id' => $first->id,
            'quantity' => 2,
            'free_quantity' => 5,
        ]);

        // Every active administrator gets an in-app notification row; the
        // push attempt itself is skipped while Firebase is disabled.
        $this->assertDatabaseHas('notification_messages', [
            'user_id' => $this->admin->id,
            'title' => 'New order '.$orderNumber,
        ]);

        $message = NotificationMessage::query()->where('user_id', $this->admin->id)->sole();
        $this->assertSame('order', $message->data['type']);
        $this->assertSame($response->json('data.id') ?? $response->json('id'), $message->data['order_id']);
    }

    public function test_re_uploading_the_same_client_order_id_records_one_order_and_one_notification(): void
    {
        $product = Product::factory()->create();
        Sanctum::actingAs($this->employee);

        $payload = $this->orderPayload();
        $payload['items'][0]['product_id'] = $product->id;
        $payload['items'] = [$payload['items'][0]];

        $first = $this->postJson('/api/v1/employee/orders', $payload)->assertCreated();
        $second = $this->postJson('/api/v1/employee/orders', $payload)->assertOk();

        $this->assertSame($first->json('data.id'), $second->json('data.id'));
        $this->assertSame($first->json('data.order_number'), $second->json('data.order_number'));
        $this->assertSame('Order already recorded.', $second->json('message'));

        $this->assertDatabaseCount('orders', 1);
        $this->assertSame(1, NotificationMessage::query()->where('user_id', $this->admin->id)->count());
    }

    public function test_an_administrator_can_place_an_order_for_a_shop(): void
    {
        $product = Product::factory()->create(['price_paise' => 1895]);
        $payload = $this->orderPayload([
            'with_gst' => false,
            'items' => [['product_id' => $product->id, 'quantity' => 2, 'free_quantity' => 1, 'unit_price_paise' => 1895]],
        ]);

        Sanctum::actingAs($this->employee);
        $this->postJson('/api/v1/admin/orders', $payload)->assertForbidden();

        Sanctum::actingAs($this->admin);
        $this->postJson('/api/v1/admin/orders', $payload)
            ->assertCreated()
            ->assertJsonPath('data.employee.id', $this->admin->id)
            ->assertJsonPath('data.with_gst', false)
            ->assertJsonPath('data.deliver_by_distributor', false)
            ->assertJsonPath('data.total_paise', 3790)
            ->assertJsonPath('data.items.0.free_quantity', 1);
        $this->postJson('/api/v1/admin/orders', $payload)->assertOk();
        $this->assertDatabaseCount('orders', 1);
        $this->assertSame(3790, $this->shop->fresh()->credit_balance_paise);
        $this->assertDatabaseCount('notification_messages', 0);
    }

    public function test_distributor_orders_stay_visible_and_never_create_a_linked_credit_sale(): void
    {
        $product = Product::factory()->create(['price_paise' => 1895]);
        $payload = $this->orderPayload([
            'with_gst' => false,
            'deliver_by_distributor' => true,
            'items' => [['product_id' => $product->id, 'quantity' => 2, 'unit_price_paise' => 1895]],
        ]);
        Sanctum::actingAs($this->employee);

        $order = $this->postJson('/api/v1/employee/orders', $payload)->assertCreated()
            ->assertJsonPath('data.deliver_by_distributor', true)
            ->assertJsonPath('data.with_gst', false)
            ->assertJsonPath('data.total_paise', 3790)->json('data');
        $url = '/api/v1/employee/orders/'.$order['id'];
        $this->postJson('/api/v1/employee/orders', $payload)->assertOk()->assertJsonPath('data.id', $order['id']);
        $this->putJson($url, [
            'revision' => $order['revision'],
            'items' => [[...$payload['items'][0], 'id' => $order['items'][0]['id'], 'quantity' => 3]],
        ])->assertOk()->assertJsonPath('data.deliver_by_distributor', true)->assertJsonPath('data.total_paise', 5685);
        $this->patchJson("{$url}/status", ['status' => 'delivered'])->assertOk();
        $this->getJson('/api/v1/employee/orders')->assertOk()->assertJsonPath('data.0.deliver_by_distributor', true);

        Sanctum::actingAs($this->admin);
        $this->getJson('/api/v1/admin/orders?with_gst=0')->assertOk()
            ->assertJsonPath('data.0.id', $order['id'])
            ->assertJsonPath('data.0.deliver_by_distributor', true);
        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('shop_credit_entries', 0);
        $this->assertSame(0, $this->shop->fresh()->credit_balance_paise);
    }

    public function test_administrators_can_filter_orders_by_gst_classification(): void
    {
        $product = Product::factory()->create(['price_paise' => 1895]);
        $items = [['product_id' => $product->id, 'quantity' => 1, 'unit_price_paise' => 1895]];

        Sanctum::actingAs($this->employee);
        $withoutGst = $this->postJson('/api/v1/employee/orders', $this->orderPayload([
            'with_gst' => false,
            'items' => $items,
        ]))->assertCreated()
            ->assertJsonPath('data.with_gst', false)
            ->assertJsonPath('data.total_paise', 1895)
            ->assertJsonPath('data.tax_paise', 289)
            ->json('data');

        $withGst = Order::factory()->for($this->shop)->for($this->employee, 'employee')->create();

        Sanctum::actingAs($this->admin);
        $this->getJson('/api/v1/admin/orders?per_page=1')
            ->assertOk()
            ->assertJsonPath('meta.total', 2);
        $this->getJson('/api/v1/admin/orders?with_gst=0&per_page=1&status=pending&q='.$withoutGst['order_number'])
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $withoutGst['id']);
        $this->getJson('/api/v1/admin/orders?with_gst=1&per_page=1')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $withGst->id)
            ->assertJsonPath('data.0.with_gst', true);
    }

    public function test_administrators_can_combine_customer_type_and_gst_filters(): void
    {
        $this->shop->update(['type' => Shop::TYPE_SHOP]);
        $dealer = Shop::factory()->dealer()->create();
        $expected = [];
        foreach ([$this->shop, $dealer] as $customer) {
            foreach ([0, 1] as $withGst) {
                $expected[$customer->type][$withGst] = Order::factory()->for($customer)->create(['with_gst' => $withGst])->id;
            }
        }
        $dealer->delete();

        Sanctum::actingAs($this->admin);
        foreach ($expected as $type => $orders) {
            foreach ($orders as $withGst => $id) {
                $this->getJson("/api/v1/admin/orders?with_gst={$withGst}&shop_type={$type}&per_page=1")
                    ->assertOk()
                    ->assertJsonPath('meta.total', 1)
                    ->assertJsonPath('data.0.id', $id);
            }
        }
    }

    public function test_admin_deletion_permanently_removes_the_order_its_notification_and_its_sale(): void
    {
        Queue::fake();
        $product = Product::factory()->create();
        $payload = $this->orderPayload([
            'items' => [['product_id' => $product->id, 'quantity' => 1, 'unit_price_paise' => 1895]],
        ]);
        Sanctum::actingAs($this->employee);
        $id = $this->postJson('/api/v1/employee/orders', $payload)->assertCreated()->json('data.id');
        $this->deleteJson("/api/v1/admin/orders/{$id}")->assertForbidden();

        Sanctum::actingAs($this->admin);
        $this->getJson('/api/v1/admin/notifications?status=pending')
            ->assertOk()->assertJsonPath('data.0.data.order_id', $id);
        $this->postJson("/api/v1/admin/shops/{$this->shop->id}/credit", [
            'type' => 'receipt',
            'amount_paise' => 500,
            'entry_date' => now()->toDateString(),
        ])->assertCreated();
        $this->patchJson("/api/v1/admin/orders/{$id}/status", ['status' => 'delivered'])->assertOk();
        $this->deleteJson("/api/v1/admin/orders/{$id}")->assertOk();
        $this->deleteJson("/api/v1/admin/orders/{$id}")->assertOk();
        $this->assertDatabaseMissing('orders', ['id' => $id]);
        $this->assertDatabaseMissing('order_items', ['order_id' => $id]);
        $this->assertDatabaseCount('shop_credit_entries', 1);
        $this->assertDatabaseCount('notification_messages', 0);
        $this->assertSame(-500, $this->shop->fresh()->credit_balance_paise);
        $this->getJson('/api/v1/admin/notifications?status=pending')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/admin/orders')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/admin/reports/orders')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/admin/reports/order-counts')->assertOk()->assertJsonCount(0, 'data');

        Sanctum::actingAs($this->employee);
        $this->getJson('/api/v1/employee/orders')->assertOk()->assertJsonCount(0, 'data');
        $this->postJson('/api/v1/employee/orders', $payload)->assertStatus(410);
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_field_staff_can_only_delete_their_own_orders_and_retry_the_deletion(): void
    {
        Queue::fake();
        $product = Product::factory()->create();
        $payload = $this->orderPayload([
            'items' => [['product_id' => $product->id, 'quantity' => 1, 'unit_price_paise' => 1895]],
        ]);
        $this->deleteJson('/api/v1/employee/orders/42')->assertUnauthorized();

        Sanctum::actingAs($this->employee);
        $id = $this->postJson('/api/v1/employee/orders', $payload)->assertCreated()->json('data.id');
        $url = "/api/v1/employee/orders/{$id}";
        $this->patchJson("{$url}/status", ['status' => 'delivered'])->assertOk();

        $colleague = User::factory()->create();
        Sanctum::actingAs($colleague);
        $this->deleteJson($url, ['employee_id' => $this->employee->id])->assertForbidden();
        $this->assertSame(1895, $this->shop->fresh()->credit_balance_paise);
        $this->assertDatabaseHas('orders', ['id' => $id]);

        Sanctum::actingAs($this->employee);
        $this->deleteJson($url)->assertOk();
        $this->deleteJson($url)->assertOk();
        $this->assertDatabaseMissing('orders', ['id' => $id]);
        $this->assertDatabaseMissing('order_items', ['order_id' => $id]);
        $this->assertDatabaseMissing('shop_credit_entries', ['order_id' => $id]);
        $this->assertDatabaseCount('notification_messages', 0);
        $this->assertSame(0, $this->shop->fresh()->credit_balance_paise);
        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $this->employee->id,
            'action' => 'order.deleted',
            'subject_type' => 'Order',
            'subject_id' => $id,
        ]);
        $this->postJson('/api/v1/employee/orders', $payload)->assertStatus(410);

        Sanctum::actingAs($colleague);
        $this->deleteJson($url)->assertNotFound();
    }

    public function test_an_upgrade_purges_old_deleted_orders_and_their_notifications(): void
    {
        Queue::fake();
        $product = Product::factory()->create();
        $payload = $this->orderPayload([
            'items' => [['product_id' => $product->id, 'quantity' => 1, 'unit_price_paise' => 1895]],
        ]);
        Sanctum::actingAs($this->employee);
        $id = $this->postJson('/api/v1/employee/orders', $payload)->assertCreated()->json('data.id');
        Order::query()->findOrFail($id)->delete();
        $message = NotificationMessage::query()->firstOrFail();
        $message->update(['data' => [...$message->data, 'order_id' => (string) $id]]);
        $unrelated = NotificationMessage::create([
            'user_id' => $this->admin->id,
            'title' => 'Visit',
            'body' => 'Keep this',
            'data' => ['type' => 'visit', 'order_id' => $id],
            'status' => 'pending',
        ]);

        $migration = require database_path('migrations/2026_12_03_091421_purge_previously_deleted_orders.php');
        $migration->up();

        $this->assertDatabaseMissing('orders', ['id' => $id]);
        $this->assertDatabaseMissing('notification_messages', ['id' => $message->id]);
        $this->assertDatabaseHas('notification_messages', ['id' => $unrelated->id]);
        $this->assertSame(0, $this->shop->fresh()->credit_balance_paise);
        $this->postJson('/api/v1/employee/orders', $payload)->assertGone();
    }

    public function test_the_creator_and_admin_can_edit_a_placed_order_and_update_its_sale(): void
    {
        $original = Product::factory()->create(['name' => 'Original label']);
        $extra = Product::factory()->create();
        $removed = Product::factory()->create();
        Sanctum::actingAs($this->employee);
        $placed = $this->postJson('/api/v1/employee/orders', $this->orderPayload([
            'items' => [
                ['product_id' => $original->id, 'quantity' => 1, 'unit_price_paise' => 1895],
                ['product_id' => $removed->id, 'quantity' => 1, 'unit_price_paise' => 3000],
            ],
        ]))->assertCreated();
        $id = $placed->json('data.id');
        $lineId = $placed->json('data.items.0.id');
        $original->update(['name' => 'Renamed in the catalogue', 'price_paise' => 2900]);

        Sanctum::actingAs($this->admin);
        $this->postJson("/api/v1/admin/shops/{$this->shop->id}/credit", [
            'type' => 'receipt',
            'amount_paise' => 500,
            'entry_date' => now()->toDateString(),
        ])->assertCreated();

        $edit = [
            'revision' => $placed->json('data.revision'),
            'notes' => 'Updated delivery instructions',
            'items' => [
                ['id' => $lineId, 'product_id' => $original->id, 'quantity' => 3, 'free_quantity' => 2, 'unit_price_paise' => 1800],
                ['product_id' => $extra->id, 'quantity' => 2, 'unit_price_paise' => 250],
            ],
        ];

        Sanctum::actingAs(User::factory()->create());
        $this->putJson("/api/v1/employee/orders/{$id}", $edit)->assertForbidden();

        Sanctum::actingAs($this->employee);
        $this->putJson("/api/v1/employee/orders/{$id}", [
            ...$edit,
            'items' => [[...$edit['items'][0], 'product_id' => $removed->id]],
        ])->assertUnprocessable()->assertJsonValidationErrors('items');
        $this->assertSame(4395, $this->shop->fresh()->credit_balance_paise);

        $this->putJson("/api/v1/employee/orders/{$id}", $edit)->assertOk()
            ->assertJsonPath('data.order_number', $placed->json('data.order_number'))
            ->assertJsonPath('data.employee.id', $this->employee->id)
            ->assertJsonPath('data.revision', 2)
            ->assertJsonPath('data.notes', $edit['notes'])
            ->assertJsonPath('data.total_paise', 5900)
            ->assertJsonPath('data.subtotal_paise', 5000)
            ->assertJsonPath('data.tax_paise', 900)
            ->assertJsonPath('data.items.0.id', $lineId)
            ->assertJsonPath('data.items.0.product_name', 'Original label')
            ->assertJsonPath('data.items.0.free_quantity', 2);
        $this->assertDatabaseMissing('order_items', ['id' => $placed->json('data.items.1.id')]);
        $this->assertSame(5400, $this->shop->fresh()->credit_balance_paise);

        Sanctum::actingAs($this->admin);
        $this->patchJson("/api/v1/admin/orders/{$id}/status", ['status' => 'delivered'])->assertOk();
        $this->putJson("/api/v1/admin/orders/{$id}", $edit)->assertConflict();
        $edit['revision'] = 2;
        $edit['items'] = [[...$edit['items'][0], 'quantity' => 4]];
        $this->putJson("/api/v1/admin/orders/{$id}", $edit)->assertOk()
            ->assertJsonPath('data.status', 'delivered')
            ->assertJsonPath('data.total_paise', 7200);
        $this->assertDatabaseCount('shop_credit_entries', 2);
        $this->assertSame(6700, $this->shop->fresh()->credit_balance_paise);
    }

    public function test_cash_discount_updates_the_bill_credit_sale_and_sales_summary(): void
    {
        $product = Product::factory()->create(['price_paise' => 50000]);
        $item = ['product_id' => $product->id, 'unit_price_paise' => 50000, 'quantity' => 2, 'free_quantity' => 3];

        Sanctum::actingAs($this->employee);
        $placed = $this->postJson('/api/v1/employee/orders', $this->orderPayload(['items' => [$item]]))
            ->assertCreated()->assertJsonPath('data.cash_discount_paise', 0);
        $id = $placed->json('data.id');
        $employeeOrder = "/api/v1/employee/orders/{$id}";
        $adminOrder = "/api/v1/admin/orders/{$id}";
        $discount = ['revision' => 1, 'cash_discount_paise' => 10000];

        Sanctum::actingAs(User::factory()->create());
        $this->patchJson("{$employeeOrder}/cash-discount", $discount)->assertForbidden();

        Sanctum::actingAs($this->employee);
        $this->patchJson("{$employeeOrder}/cash-discount", [...$discount, 'cash_discount_paise' => 100001])
            ->assertUnprocessable()->assertJsonValidationErrors('cash_discount_paise');
        $this->patchJson("{$employeeOrder}/cash-discount", $discount)->assertOk()
            ->assertJsonPath('data.revision', 2)
            ->assertJsonPath('data.cash_discount_paise', 10000)
            ->assertJsonPath('data.total_paise', 90000)
            ->assertJsonPath('data.tax_paise', 13729)
            ->assertJsonPath('data.subtotal_paise', 76271)
            ->assertJsonPath('data.items.0.unit_price_paise', 50000)
            ->assertJsonPath('data.items.0.quantity', 2)
            ->assertJsonPath('data.items.0.free_quantity', 3);
        $this->patchJson("{$employeeOrder}/cash-discount", $discount)->assertConflict();
        $this->getJson('/api/v1/employee/reports/sales')->assertOk()->assertJsonPath('data.total_paise', 90000);
        $this->assertSame(90000, $this->shop->fresh()->credit_balance_paise);
        $sale = ShopCreditEntry::query()->where('order_id', $id)->sole();
        $this->assertSame(90000, $sale->amount_paise);
        $this->artisan('orders:correct-gst-surcharge', ['orderNumber' => $placed->json('data.order_number'), '--apply' => true])
            ->expectsOutput('This order already matches its quoted prices.')
            ->assertSuccessful();
        $this->assertSame(90000, $sale->fresh()->amount_paise);

        Sanctum::actingAs($this->admin);
        $this->getJson('/api/v1/admin/reports/sales')->assertOk()->assertJsonPath('data.total_paise', 90000);
        $item['id'] = $placed->json('data.items.0.id');
        $this->putJson($adminOrder, ['revision' => 2, 'items' => [[...$item, 'unit_price_paise' => 1000]]])
            ->assertUnprocessable()->assertJsonValidationErrors('cash_discount_paise');
        $this->putJson($adminOrder, ['revision' => 2, 'items' => [[...$item, 'quantity' => 3]]])->assertOk()
            ->assertJsonPath('data.cash_discount_paise', 10000)
            ->assertJsonPath('data.total_paise', 140000);
        $this->patchJson("{$adminOrder}/cash-discount", ['revision' => 3, 'cash_discount_paise' => 0])->assertOk()
            ->assertJsonPath('data.cash_discount_paise', 0)
            ->assertJsonPath('data.total_paise', 150000)
            ->assertJsonPath('data.tax_paise', 22881);
        $this->assertSame(150000, $sale->fresh()->amount_paise);
        $this->assertSame(150000, $this->shop->fresh()->credit_balance_paise);
    }

    public function test_a_cancelled_order_cannot_be_edited(): void
    {
        $order = Order::factory()->cancelled()->create(['employee_id' => $this->employee->id]);
        $product = Product::factory()->create();

        Sanctum::actingAs($this->employee);
        $this->putJson("/api/v1/employee/orders/{$order->id}", [
            'revision' => 1,
            'items' => [['product_id' => $product->id, 'quantity' => 1, 'unit_price_paise' => 1895]],
        ])->assertConflict();
        $this->patchJson("/api/v1/employee/orders/{$order->id}/cash-discount", [
            'revision' => 1,
            'cash_discount_paise' => 100,
        ])->assertConflict();
    }

    public function test_the_quoted_1895_paise_is_the_bill_and_an_old_surcharge_can_be_corrected(): void
    {
        $product = Product::factory()->create(['price_paise' => 1895]);
        Sanctum::actingAs($this->employee);
        $response = $this->postJson('/api/v1/employee/orders', $this->orderPayload([
            'items' => [['product_id' => $product->id, 'quantity' => 1, 'free_quantity' => 2, 'unit_price_paise' => 1895]],
        ]))->assertCreated()
            ->assertJsonPath('data.total_paise', 1895)
            ->assertJsonPath('data.items.0.line_total_paise', 1606)
            ->assertJsonPath('data.items.0.line_tax_paise', 289);

        $order = Order::query()->findOrFail($response->json('data.id'));
        $sale = ShopCreditEntry::query()->where('order_id', $order->id)->sole();
        $this->assertSame(1895, $sale->amount_paise);

        $order->items()->update(['line_total_paise' => 1895, 'line_tax_paise' => 341]);
        $order->update(['total_paise' => 2236, 'subtotal_paise' => 1895, 'tax_paise' => 341]);
        $sale->update(['amount_paise' => 2236]);

        $arguments = ['orderNumber' => $order->order_number];
        $this->artisan('orders:correct-gst-surcharge', $arguments)->assertSuccessful();
        $this->assertSame(2236, $order->fresh()->total_paise);
        $this->assertSame(2236, $sale->fresh()->amount_paise);

        $this->artisan('orders:correct-gst-surcharge', [...$arguments, '--apply' => true])->assertSuccessful();
        $this->assertSame(1895, $order->fresh()->total_paise);
        $this->assertSame(1895, $order->items()->sole()->grossTotalPaise());
        $this->assertSame(1895, $sale->fresh()->amount_paise);
        $this->assertSame(1895, $this->shop->fresh()->credit_balance_paise);
        $this->assertDatabaseHas('activity_logs', ['action' => 'order.gst_surcharge_corrected', 'subject_id' => $order->id]);

        $this->artisan('orders:correct-gst-surcharge', [...$arguments, '--apply' => true])
            ->expectsOutput('This order already matches its quoted prices.')
            ->assertSuccessful();
    }

    public function test_a_new_order_sends_fcm_to_the_registered_admin_device(): void
    {
        $projectId = 'fieldtrack-test';
        $endpoint = "https://fcm.googleapis.com/v1/projects/{$projectId}/messages:send";
        config(['firebase.enabled' => true, 'firebase.project_id' => $projectId]);
        Cache::put('firebase:access_token:'.sha1($projectId), 'test-access-token', 60);
        Http::preventStrayRequests();
        Http::fake([$endpoint => Http::response(['name' => 'test-message'])]);

        $this->postJson('/api/v1/device-token')->assertUnauthorized();
        Sanctum::actingAs($this->admin);
        $this->postJson('/api/v1/device-token', [
            'device_id' => 'admin-device',
            'fcm_token' => 'admin-installation',
            'platform' => 'android',
        ])->assertOk();

        $product = Product::factory()->create();
        Sanctum::actingAs($this->employee);
        $payload = $this->orderPayload([
            'items' => [['product_id' => $product->id, 'quantity' => 10000, 'unit_price_paise' => 118]],
        ]);
        $order = $this->postJson('/api/v1/employee/orders', $payload)->assertCreated();
        $this->postJson('/api/v1/employee/orders', $payload)->assertOk();

        Http::assertSentCount(1);
        Http::assertSent(function (Request $request) use ($endpoint, $order): bool {
            $message = json_decode($request->body(), true)['message'];

            return $request->url() === $endpoint
                && $message['token'] === 'admin-installation'
                && $message['data']['order_id'] === (string) $order->json('data.id')
                && $message['data']['total_paise'] === '1180000';
        });
        $this->assertDatabaseHas('notification_messages', ['user_id' => $this->admin->id, 'status' => 'sent']);
    }

    public function test_order_input_is_validated(): void
    {
        $product = Product::factory()->create();
        Sanctum::actingAs($this->employee);

        $this->postJson('/api/v1/employee/orders', $this->orderPayload(['items' => []]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['items']);

        $payload = $this->orderPayload();
        $payload['items'][0]['product_id'] = $product->id;
        $payload['items'][0]['quantity'] = 0;
        $this->postJson('/api/v1/employee/orders', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['items.0.quantity']);

        foreach ([-1, 10001, 1.5] as $freeQuantity) {
            $payload = $this->orderPayload([
                'items' => [[
                    'product_id' => $product->id,
                    'quantity' => 1,
                    'free_quantity' => $freeQuantity,
                    'unit_price_paise' => 10000,
                ]],
            ]);
            $this->postJson('/api/v1/employee/orders', $payload)
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['items.0.free_quantity']);
        }

        $payload = $this->orderPayload();
        $payload['items'][0]['product_id'] = 999999;
        $this->postJson('/api/v1/employee/orders', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['items.0.product_id']);

        $payload = $this->orderPayload(['shop_id' => 999999]);
        $payload['items'][0]['product_id'] = $product->id;
        $this->postJson('/api/v1/employee/orders', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['shop_id']);

        $this->postJson('/api/v1/employee/orders', $this->orderPayload(['client_order_id' => 'too-short']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['client_order_id']);

        $this->assertDatabaseCount('orders', 0);
    }

    public function test_the_quoted_price_is_kept_even_when_the_catalogue_moves_on(): void
    {
        $product = Product::factory()->create(['price_paise' => 10000]);
        Sanctum::actingAs($this->employee);

        $payload = $this->orderPayload();
        $payload['items'] = [['product_id' => $product->id, 'quantity' => 2, 'unit_price_paise' => 9000]];

        $response = $this->postJson('/api/v1/employee/orders', $payload)->assertCreated();
        $this->assertSame(15254, $response->json('data.subtotal_paise'));
        $this->assertSame(2746, $response->json('data.tax_paise'));
        $this->assertSame(18000, $response->json('data.total_paise'));

        // The catalogue reprices (or is retired) while the order sits in the
        // queue: the synced order still says what the agent sold it for.
        $product->update(['price_paise' => 12500, 'is_active' => false]);

        $this->getJson('/api/v1/employee/orders/'.$response->json('data.id'))
            ->assertOk()
            ->assertJsonPath('data.total_paise', 18000)
            ->assertJsonPath('data.items.0.unit_price_paise', 9000);
    }

    public function test_only_the_creator_and_administrators_can_see_an_order(): void
    {
        $product = Product::factory()->create();
        $colleague = User::factory()->create();

        Sanctum::actingAs($this->employee);

        $payload = $this->orderPayload();
        $payload['items'] = [['product_id' => $product->id, 'quantity' => 1, 'unit_price_paise' => 5000]];
        $order = $this->postJson('/api/v1/employee/orders', $payload)->assertCreated()->json('data.id');

        // The creator's own list carries it…
        $this->getJson('/api/v1/employee/orders')->assertOk()->assertJsonCount(1, 'data');

        // …a colleague sees nothing and cannot open it directly…
        Sanctum::actingAs($colleague);
        $this->getJson('/api/v1/employee/orders')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/api/v1/employee/orders/{$order}")->assertForbidden();

        // …while an administrator sees every order.
        Sanctum::actingAs($this->admin);
        $this->getJson('/api/v1/admin/orders')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson("/api/v1/admin/orders/{$order}")->assertOk()->assertJsonPath('data.id', $order);
    }

    public function test_administrators_filter_orders_by_status_employee_and_search_term(): void
    {
        $other = User::factory()->create();
        $product = Product::factory()->create();

        // The second executive places orders for the same shop, so the
        // administrator has granted it to them.
        $this->shop->staff()->attach($other->id);

        $place = function (User $who) use ($product): int {
            Sanctum::actingAs($who);
            $payload = $this->orderPayload();
            $payload['items'] = [['product_id' => $product->id, 'quantity' => 1, 'unit_price_paise' => 1000]];

            return $this->postJson('/api/v1/employee/orders', $payload)->assertCreated()->json('data.id');
        };

        $mine = $place($this->employee);
        $theirs = $place($other);
        $delivered = $place($other);
        Order::query()->whereKey($delivered)->update(['status' => 'delivered']);

        Sanctum::actingAs($this->admin);

        $this->getJson('/api/v1/admin/orders?status=pending')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $theirs);

        $this->getJson('/api/v1/admin/orders?status=delivered')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $delivered);

        $this->getJson('/api/v1/admin/orders?employee_id='.$other->id)
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $this->getJson('/api/v1/admin/orders?employee_id='.$this->employee->id)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $mine);

        $number = Order::query()->whereKey($mine)->sole()->order_number;
        $this->getJson('/api/v1/admin/orders?q='.urlencode($number))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $mine);

        // The executive's own list applies the same filters to their slice.
        Sanctum::actingAs($this->employee);
        $this->getJson('/api/v1/employee/orders?status=delivered')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_the_creator_or_an_administrator_can_mark_a_pending_order_delivered(): void
    {
        $product = Product::factory()->create();
        Sanctum::actingAs($this->employee);

        $payload = $this->orderPayload();
        $payload['items'] = [['product_id' => $product->id, 'quantity' => 1, 'unit_price_paise' => 1000]];
        $id = $this->postJson('/api/v1/employee/orders', $payload)->assertCreated()->json('data.id');

        // The agent who placed it may mark it delivered from the field.
        $delivered = $this->patchJson("/api/v1/employee/orders/{$id}/status", ['status' => 'delivered'])
            ->assertOk()
            ->assertJsonPath('data.status', 'delivered')
            ->assertJsonPath('data.delivered_by.id', $this->employee->id);

        $this->assertNotNull($delivered->json('data.delivered_at'));
        $this->assertDatabaseHas('orders', ['id' => $id, 'status' => 'delivered', 'delivered_by' => $this->employee->id]);

        // Delivered is final: nothing can move it again.
        $this->patchJson("/api/v1/employee/orders/{$id}/status", ['status' => 'cancelled'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['status']);
    }

    public function test_an_administrator_can_mark_any_order_delivered_but_a_colleague_cannot(): void
    {
        $product = Product::factory()->create();
        Sanctum::actingAs($this->employee);

        $payload = $this->orderPayload();
        $payload['items'] = [['product_id' => $product->id, 'quantity' => 1, 'unit_price_paise' => 1000]];
        $id = $this->postJson('/api/v1/employee/orders', $payload)->assertCreated()->json('data.id');

        Sanctum::actingAs(User::factory()->create());
        $this->patchJson("/api/v1/employee/orders/{$id}/status", ['status' => 'delivered'])->assertForbidden();

        Sanctum::actingAs($this->admin);
        $this->patchJson("/api/v1/admin/orders/{$id}/status", ['status' => 'delivered'])
            ->assertOk()
            ->assertJsonPath('data.status', 'delivered')
            ->assertJsonPath('data.delivered_by.id', $this->admin->id);

        // Repeating the same status is a harmless no-op for a retried tap.
        $this->patchJson("/api/v1/admin/orders/{$id}/status", ['status' => 'delivered'])
            ->assertOk()
            ->assertJsonPath('data.status', 'delivered');

        $this->patchJson("/api/v1/admin/orders/{$id}/status", ['status' => 'bogus'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['status']);
    }

    public function test_a_pending_order_can_be_cancelled_by_its_creator_or_an_administrator(): void
    {
        $product = Product::factory()->create();
        Sanctum::actingAs($this->employee);

        $payload = $this->orderPayload();
        $payload['items'] = [['product_id' => $product->id, 'quantity' => 1, 'unit_price_paise' => 1000]];
        $id = $this->postJson('/api/v1/employee/orders', $payload)->assertCreated()->json('data.id');

        $this->patchJson("/api/v1/employee/orders/{$id}/status", ['status' => 'cancelled'])
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled')
            ->assertJsonPath('data.cancelled_by.id', $this->employee->id);

        $this->assertDatabaseHas('orders', ['id' => $id, 'status' => 'cancelled', 'cancelled_by' => $this->employee->id]);

        // A cancelled order is settled too.
        $this->patchJson("/api/v1/employee/orders/{$id}/status", ['status' => 'delivered'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['status']);
    }

    public function test_the_business_date_is_the_placement_day_in_the_company_timezone(): void
    {
        $product = Product::factory()->create();
        Sanctum::actingAs($this->employee);

        // 18:30 UTC on the 10th is 00:00 on the 11th in Asia/Kolkata, so the
        // report groups the order into the next business day.
        $payload = $this->orderPayload([
            'device_created_at' => '2026-11-10T18:30:00Z',
            'items' => [['product_id' => $product->id, 'quantity' => 1, 'unit_price_paise' => 1000]],
        ]);

        $response = $this->postJson('/api/v1/employee/orders', $payload)->assertCreated();

        $this->assertSame('2026-11-11', $response->json('data.business_date'));
        $this->assertDatabaseHas('orders', [
            'client_order_id' => $payload['client_order_id'],
            'business_date' => '2026-11-11',
        ]);
    }

    public function test_the_dashboard_reports_the_pending_order_count(): void
    {
        $product = Product::factory()->create();
        Sanctum::actingAs($this->employee);

        $payload = $this->orderPayload();
        $payload['items'] = [['product_id' => $product->id, 'quantity' => 1, 'unit_price_paise' => 1000]];
        $id = $this->postJson('/api/v1/employee/orders', $payload)->assertCreated()->json('data.id');

        Sanctum::actingAs($this->admin);
        $this->getJson('/api/v1/admin/dashboard')
            ->assertOk()
            ->assertJsonPath('data.pending_orders', 1);

        $this->patchJson("/api/v1/admin/orders/{$id}/status", ['status' => 'delivered'])->assertOk();

        $this->getJson('/api/v1/admin/dashboard')
            ->assertOk()
            ->assertJsonPath('data.pending_orders', 0);
    }
}
