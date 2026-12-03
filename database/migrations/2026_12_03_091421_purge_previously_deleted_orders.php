<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        DB::table('orders')->whereNotNull('deleted_at')->select('id', 'client_order_id', 'shop_id')
            ->chunkById(200, function ($orders): void {
                DB::transaction(function () use ($orders): void {
                    $ids = $orders->pluck('id')->all();
                    DB::table('deleted_order_uploads')->insert($orders->map(fn ($order) => [
                        'client_order_hash' => hash('sha256', $order->client_order_id),
                        'order_id' => $order->id,
                    ])->all());

                    DB::table('notification_messages')->where('data->type', 'order')
                        ->whereIn('data->order_id', [...$ids, ...array_map('strval', $ids)])
                        ->delete();

                    DB::table('shop_credit_entries')->whereIn('order_id', $ids)
                        ->where('source', 'order')->where('type', 'sale')->delete();
                    DB::table('orders')->whereIn('id', $ids)->delete();

                    foreach ($orders->pluck('shop_id')->unique() as $shopId) {
                        DB::table('shops')->where('id', $shopId)->update([
                            'credit_balance_paise' => DB::table('shop_credit_entries')
                                ->where('shop_id', $shopId)->whereNull('deleted_at')->sum('amount_paise'),
                        ]);
                    }
                });
            });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Permanently deleted orders and notifications cannot be restored.
    }
};
