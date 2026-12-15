<?php

namespace App\Console\Commands;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\ShopCreditEntry;
use App\Services\ActivityLogger;
use App\Support\Tax;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

#[Signature('orders:correct-gst-surcharge {orderNumber : The existing ORD number} {--apply : Save the correction to the order and its linked sale}')]
#[Description('Preview or correct an extra GST charge on one saved order')]
class CorrectOrderGstSurcharge extends Command
{
    public function handle(ActivityLogger $logger): int
    {
        return DB::transaction(function () use ($logger): int {
            $order = Order::query()
                ->where('order_number', strtoupper(trim((string) $this->argument('orderNumber'))))
                ->lockForUpdate()
                ->first();

            if ($order === null || $order->status === OrderStatus::Cancelled) {
                $this->error('Use the order number of a saved, active order.');

                return self::FAILURE;
            }

            $items = $order->items()->lockForUpdate()->get();
            $corrections = [];
            $recordedTotal = 0;
            $quotedTotal = 0;
            $includedTax = 0;

            foreach ($items as $item) {
                $quoted = $item->unit_price_paise * $item->quantity;
                $recorded = $item->grossTotalPaise();
                $tax = $item->line_tax_paise ?? 0;
                if ($recorded !== $quoted) {
                    $oldSurcharge = intdiv($quoted * Tax::ORDER_RATE_BP + 5000, 10000);
                    if ($item->line_total_paise !== $quoted || $item->tax_rate_bp !== Tax::ORDER_RATE_BP || $tax !== $oldSurcharge) {
                        $this->error('A line has an amount that requires manual review.');

                        return self::FAILURE;
                    }

                    $tax = Tax::includedLineTax($quoted);
                    $corrections[] = [$item, $quoted - $tax, $tax];
                }
                $recordedTotal += $recorded;
                $quotedTotal += $quoted;
                $includedTax += $tax;
            }

            $discount = $order->cash_discount_paise ?? 0;
            $recordedTotal -= $discount;
            $quotedTotal -= $discount;
            if ($items->isEmpty() || $order->total_paise !== $recordedTotal || $quotedTotal < 0) {
                $this->error('The saved order and line totals require manual review.');

                return self::FAILURE;
            }

            if ($corrections === []) {
                $this->info('This order already matches its quoted prices.');

                return self::SUCCESS;
            }

            $sales = ShopCreditEntry::query()
                ->where('order_id', $order->id)
                ->where('source', ShopCreditEntry::SOURCE_ORDER)
                ->lockForUpdate()
                ->get();
            $sale = $sales->first();
            if ($sales->count() !== 1 || $sale->shop_id !== $order->shop_id || $sale->type !== ShopCreditEntry::TYPE_SALE || $sale->amount_paise !== $recordedTotal) {
                $this->error('The linked sale requires manual review before correcting this order.');

                return self::FAILURE;
            }

            $this->info(sprintf('%s: ₹%.2f → ₹%.2f (GST included).', $order->order_number, $recordedTotal / 100, $quotedTotal / 100));
            if (! $this->option('apply')) {
                $this->info('Preview only. Add --apply to save this correction.');

                return self::SUCCESS;
            }

            foreach ($corrections as [$item, $subtotal, $tax]) {
                $item->update(['line_total_paise' => $subtotal, 'line_tax_paise' => $tax]);
            }

            if ($discount > 0) {
                $includedTax = Tax::includedLineTax($quotedTotal, $order->tax_rate_bp ?? 0);
            }
            $order->update([
                'total_paise' => $quotedTotal,
                'subtotal_paise' => $quotedTotal - $includedTax,
                'tax_paise' => $includedTax,
            ]);
            $sale->update(['amount_paise' => $quotedTotal]);

            $logger->log('order.gst_surcharge_corrected', subject: $order, metadata: [
                'previous_total_paise' => $recordedTotal,
                'corrected_total_paise' => $quotedTotal,
                'ledger_entry_id' => $sale->id,
                'corrected_lines' => count($corrections),
            ]);
            $this->info('Order and linked sale corrected.');

            return self::SUCCESS;
        });
    }
}
