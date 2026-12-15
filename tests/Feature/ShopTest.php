<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Product;
use App\Models\Shop;
use App\Models\ShopCreditEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ShopTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_adds_and_edits_a_shop_and_assigned_staff_can_update_its_gps_pin(): void
    {
        $admin = User::factory()->admin()->create();
        $staff = User::factory()->create();
        $payload = [
            'name' => 'Market Tools',
            'type' => 'shop',
            'location_name' => 'Kochi',
            'whatsapp_number' => '9845012345',
            'gst_number' => '27AAPFU0939F1ZV',
            'latitude' => 9.97,
            'longitude' => 76.29,
            'accuracy_meters' => 12,
        ];

        Sanctum::actingAs($admin);
        $shopId = $this->postJson('/api/v1/admin/shops', $payload)
            ->assertCreated()
            ->assertJsonPath('data.created_by.id', $admin->id)
            ->assertJsonPath('data.latitude', 9.97)
            ->assertJsonPath('data.accuracy_meters', 12)
            ->assertJsonPath('data.is_visible_to_field', true)
            ->json('data.id');
        $this->assertDatabaseMissing('shop_employee_access', ['shop_id' => $shopId, 'employee_id' => $admin->id]);

        $adminUrl = "/api/v1/admin/shops/{$shopId}";
        $updated = [...$payload, 'name' => 'Market Tools East', 'latitude' => 9.975, 'longitude' => 76.295];
        $this->putJson($adminUrl, $updated)
            ->assertOk()
            ->assertJsonPath('data.name', 'Market Tools East')
            ->assertJsonPath('data.latitude', 9.975);
        $this->getJson('/api/v1/admin/shops/gst-check?gst_number='.$payload['gst_number'])
            ->assertOk()
            ->assertJsonPath('data.duplicates.0.id', $shopId);

        Sanctum::actingAs($staff);
        $fieldUrl = "/api/v1/employee/shops/{$shopId}";
        $fieldEdit = [...$updated, 'phone' => '9845011111', 'longitude' => 76.298, 'accuracy_meters' => null];
        $this->putJson($fieldUrl, $fieldEdit)->assertForbidden();

        Sanctum::actingAs($admin);
        $this->putJson("{$adminUrl}/access", ['employee_ids' => [$staff->id]])->assertOk();

        Sanctum::actingAs($staff);
        $this->putJson($fieldUrl, $fieldEdit)
            ->assertOk()
            ->assertJsonPath('data.phone', '9845011111')
            ->assertJsonPath('data.longitude', 76.298)
            ->assertJsonPath('data.accuracy_meters', null);

        Sanctum::actingAs($admin);
        $this->getJson($adminUrl)->assertOk()->assertJsonPath('data.longitude', 76.298);
    }

    public function test_employee_adds_a_shop_and_a_colleague_sees_it_once_granted(): void
    {
        $author = User::factory()->create();
        $colleague = User::factory()->create();
        $admin = User::factory()->admin()->create();

        Sanctum::actingAs($author);

        $response = $this->postJson('/api/v1/employee/shops', [
            'name' => 'Sri Balaji Motors',
            'type' => 'dealer',
            'location_name' => 'Indiranagar',
            'address' => '100 ft Road, Bengaluru',
            'phone' => '9845012345',
            'whatsapp_number' => '9845012345',
            'latitude' => 12.9716,
            'longitude' => 77.5946,
            'accuracy_meters' => 14,
        ]);

        $response->assertCreated()->assertJsonPath('data.name', 'Sri Balaji Motors');
        $shopId = $response->json('data.id');
        $this->assertDatabaseHas('shops', [
            'id' => $shopId,
            'created_by' => $author->id,
            'type' => 'dealer',
        ]);
        // Creating it granted the author a seat on the access list.
        $this->assertDatabaseHas('shop_employee_access', [
            'shop_id' => $shopId,
            'employee_id' => $author->id,
        ]);

        // A colleague has not been granted this shop, so their directory
        // starts empty rather than leaking everyone else's entries.
        Sanctum::actingAs($colleague);

        $this->getJson('/api/v1/employee/shops')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        // The administrator shares it, and only then does it appear.
        Sanctum::actingAs($admin);

        $this->putJson("/api/v1/admin/shops/{$shopId}/access", [
            'employee_ids' => [$colleague->id],
        ])->assertOk()->assertJsonPath('data.staff.0.id', $colleague->id);

        Sanctum::actingAs($colleague);

        $this->getJson('/api/v1/employee/shops')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Sri Balaji Motors')
            ->assertJsonPath('data.0.created_by.id', $author->id);
    }

    public function test_directory_search_matches_name_or_area_and_filters_by_type(): void
    {
        $employee = User::factory()->create();
        Shop::factory()->create([
            'created_by' => $employee->id,
            'name' => 'Alpha Distributors',
            'location_name' => 'Whitefield',
            'type' => 'dealer',
        ]);
        Shop::factory()->create([
            'created_by' => $employee->id,
            'name' => 'Beta Kirana Store',
            'location_name' => 'Indiranagar',
            'type' => 'shop',
        ]);

        Sanctum::actingAs($employee);

        // One term finds a shop by its name…
        $this->getJson('/api/v1/employee/shops?q=alpha')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Alpha Distributors');

        // …or by the area it sits in, for either row.
        $this->getJson('/api/v1/employee/shops?q=indira')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Beta Kirana Store');

        $this->getJson('/api/v1/employee/shops?q=whitefield')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Alpha Distributors');

        $this->getJson('/api/v1/employee/shops?type=dealer')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.type', 'dealer');

        $this->getJson('/api/v1/employee/shops?q=beta&type=shop')
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }

    public function test_admin_and_employee_shop_search_ignores_spacing_and_case(): void
    {
        $employee = User::factory()->create();
        $admin = User::factory()->admin()->create();
        $traders = Shop::factory()->create([
            'created_by' => $employee->id,
            'name' => 'K M Traders',
            'location_name' => 'South Junction',
            'gst_number' => '27AAPFU0939F1ZV',
        ]);
        $suppliers = Shop::factory()->create([
            'created_by' => $employee->id,
            'name' => "P\u{00A0}S\u{202F}Suppliers",
            'location_name' => "North\u{00A0}Junction",
        ]);
        $store = Shop::factory()->create([
            'created_by' => $employee->id,
            'name' => 'കേരള സ്റ്റോർ',
        ]);
        $matches = [
            'km traders' => $traders,
            'K m   TrAdErS' => $traders,
            "K\u{00A0}M Traders" => $traders,
            'PS SUPPLIERS' => $suppliers,
            'northjunction' => $suppliers,
            'കേരളസ്റ്റോർ' => $store,
            '27aapfu0939f1zv' => $traders,
        ];

        foreach (['employee' => $employee, 'admin' => $admin] as $role => $viewer) {
            Sanctum::actingAs($viewer);

            foreach ($matches as $term => $shop) {
                $this->getJson("/api/v1/{$role}/shops?".http_build_query(['q' => $term]))
                    ->assertOk()
                    ->assertJsonCount(1, 'data')
                    ->assertJsonPath('data.0.name', $shop->name);
            }
        }
    }

    public function test_nearby_search_orders_by_distance_and_respects_the_radius(): void
    {
        $employee = User::factory()->create();
        $originLatitude = 12.9716;
        $originLongitude = 77.5946;

        $neighbourhood = Shop::factory()->create([
            'created_by' => $employee->id,
            'name' => 'Corner Shop',
            'latitude_e7' => (int) round(($originLatitude + 0.001) * 10_000_000),
            'longitude_e7' => (int) round($originLongitude * 10_000_000),
        ]);
        $nextDoor = Shop::factory()->create([
            'created_by' => $employee->id,
            'name' => 'Next Door Dealer',
            'latitude_e7' => (int) round(($originLatitude + 0.0001) * 10_000_000),
            'longitude_e7' => (int) round($originLongitude * 10_000_000),
        ]);
        // Roughly 35 km away: outside a 1 km radius.
        Shop::factory()->create([
            'created_by' => $employee->id,
            'name' => 'Far Away Traders',
            'latitude_e7' => (int) round(($originLatitude + 0.31) * 10_000_000),
            'longitude_e7' => (int) round($originLongitude * 10_000_000),
        ]);

        Sanctum::actingAs($employee);

        $response = $this->getJson(
            "/api/v1/employee/shops?latitude={$originLatitude}&longitude={$originLongitude}&radius_km=1"
        )->assertOk();

        $names = collect($response->json('data'))->pluck('name');
        $this->assertSame(['Next Door Dealer', 'Corner Shop'], $names->all());
        $this->assertNotNull($response->json('data.0.distance_meters'));
        $this->assertLessThan(1000, $response->json('data.0.distance_meters'));

        // Widening the radius brings the distant shop in, still ordered by distance.
        $wide = $this->getJson(
            "/api/v1/employee/shops?latitude={$originLatitude}&longitude={$originLongitude}&radius_km=100"
        )->assertOk();

        $this->assertSame(3, $wide->json('meta.total'));
        $this->assertGreaterThan(
            $wide->json('data.1.distance_meters'),
            $wide->json('data.2.distance_meters')
        );
        $this->assertSame($originLatitude, $wide->json('meta.latitude'));
        $this->assertNotNull($wide->json('meta.radius_km'));
    }

    public function test_mine_filter_and_edit_permissions_follow_the_creator(): void
    {
        $author = User::factory()->create();
        $colleague = User::factory()->create();

        $own = Shop::factory()->create(['created_by' => $author->id, 'name' => 'Own Shop']);
        Shop::factory()->create(['created_by' => $colleague->id, 'name' => 'Other Shop']);

        Sanctum::actingAs($author);

        $this->getJson('/api/v1/employee/shops?mine=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Own Shop');

        $this->putJson("/api/v1/employee/shops/{$own->id}", [
            'name' => 'Own Shop Renamed',
            'type' => 'shop',
            'location_name' => 'HSR Layout',
            'latitude' => 12.91,
            'longitude' => 77.63,
        ])->assertOk()->assertJsonPath('data.name', 'Own Shop Renamed');

        $other = Shop::query()->where('name', 'Other Shop')->sole();
        $this->putJson("/api/v1/employee/shops/{$other->id}", [
            'name' => 'Hijacked',
            'type' => 'shop',
            'location_name' => 'HSR Layout',
            'latitude' => 12.91,
            'longitude' => 77.63,
        ])->assertForbidden();

        $this->deleteJson("/api/v1/employee/shops/{$other->id}")->assertForbidden();
        $this->deleteJson("/api/v1/employee/shops/{$own->id}")->assertOk();
        $this->assertDatabaseMissing('shops', ['id' => $own->id]);
    }

    public function test_admin_sees_every_shop_with_attribution_and_moderates(): void
    {
        $author = User::factory()->create();
        $admin = User::factory()->admin()->create();

        $first = Shop::factory()->create(['created_by' => $author->id, 'name' => 'First Shop']);
        $second = Shop::factory()->create(['created_by' => $admin->id, 'name' => 'Second Shop']);

        Sanctum::actingAs($admin);

        $this->getJson('/api/v1/admin/shops')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.created_by.id', $author->id);

        $this->getJson('/api/v1/admin/shops?created_by='.$author->id)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'First Shop');

        $this->getJson("/api/v1/admin/shops/{$second->id}")
            ->assertOk()
            ->assertJsonPath('data.name', 'Second Shop');

        // An administrator moderates shops created by anyone.
        $this->deleteJson("/api/v1/employee/shops/{$first->id}")->assertForbidden();
        $this->deleteJson("/api/v1/admin/shops/{$first->id}")->assertOk();
        $this->assertDatabaseMissing('shops', ['id' => $first->id]);
    }

    public function test_admin_removes_a_shop_with_history_and_can_still_access_its_orders_and_ledger(): void
    {
        $staff = User::factory()->create();
        $shop = Shop::factory()->for($staff, 'creator')->create();
        $order = Order::factory()->for($shop)->create(['employee_id' => $staff->id]);
        $entry = ShopCreditEntry::factory()->for($shop)->create([
            'type' => ShopCreditEntry::TYPE_OPENING,
            'amount_paise' => 2_500,
        ]);
        $product = Product::factory()->create();
        $admin = User::factory()->admin()->create();
        Sanctum::actingAs($admin);

        $this->deleteJson("/api/v1/admin/shops/{$shop->id}")->assertOk();

        $this->assertSoftDeleted($shop);
        $this->getJson('/api/v1/admin/shops')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/admin/shops?archived=1')
            ->assertOk()
            ->assertJsonPath('data.0.id', $shop->id)
            ->assertJsonPath('data.0.is_archived', true);
        $this->getJson("/api/v1/admin/orders/{$order->id}")
            ->assertOk()->assertJsonPath('data.shop.name', $shop->name);
        $this->getJson("/api/v1/admin/shops/{$shop->id}/credit")
            ->assertOk()->assertJsonPath('data.0.id', $entry->id);
        $this->postJson("/api/v1/admin/shops/{$shop->id}/credit", [
            'type' => ShopCreditEntry::TYPE_RECEIPT,
            'amount_paise' => 500,
            'entry_date' => now()->toDateString(),
        ])->assertCreated()->assertJsonPath('balance_paise', 2_000);

        $this->postJson('/api/v1/admin/orders', [
            'shop_id' => $shop->id,
            'client_order_id' => (string) Str::ulid(),
            'device_created_at' => now()->toIso8601String(),
            'items' => [['product_id' => $product->id, 'quantity' => 1, 'unit_price_paise' => 500]],
        ])->assertUnprocessable();
        $this->patchJson("/api/v1/admin/orders/{$order->id}/status", ['status' => 'cancelled'])
            ->assertOk()->assertJsonPath('data.status', 'cancelled');

        Sanctum::actingAs($staff);
        $this->getJson('/api/v1/employee/reference-data')->assertOk()->assertJsonCount(0, 'data.shops');
        $this->getJson("/api/v1/employee/shops/{$shop->id}/credit")->assertNotFound();
        $this->deleteJson("/api/v1/employee/credit/{$entry->id}")->assertForbidden();
    }

    public function test_admin_removes_a_shop_whose_only_history_is_a_deleted_credit_entry(): void
    {
        $shop = Shop::factory()->create();
        $entry = ShopCreditEntry::factory()->for($shop)->create();
        $entry->delete();
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->deleteJson("/api/v1/admin/shops/{$shop->id}")->assertOk();

        $this->assertSoftDeleted($shop);
        $this->assertSoftDeleted($entry);
    }

    public function test_shop_validation_is_enforced(): void
    {
        $employee = User::factory()->create();
        Sanctum::actingAs($employee);

        $this->postJson('/api/v1/employee/shops', [
            'name' => '',
            'type' => 'warehouse',
            'location_name' => '',
            'latitude' => 999,
            'longitude' => 77.5946,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['name', 'type', 'location_name', 'latitude', 'whatsapp_number']);

        // The shared directory is readable without creating anything.
        $this->getJson('/api/v1/employee/shops')->assertOk()->assertJsonCount(0, 'data');
    }
}
