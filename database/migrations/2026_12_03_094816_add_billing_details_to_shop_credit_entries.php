<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('shops', function (Blueprint $table): void {
            $table->text('credit_last_transaction_details')->nullable();
        });

        Schema::table('shop_credit_entries', function (Blueprint $table) {
            $table->string('invoice_number', 120)->nullable();
            $table->date('billing_date')->nullable();
            $table->unsignedInteger('delayed_days')->nullable();
            $table->text('last_transaction_details')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('shops', function (Blueprint $table): void {
            $table->dropColumn('credit_last_transaction_details');
        });

        Schema::table('shop_credit_entries', function (Blueprint $table) {
            $table->dropColumn(['invoice_number', 'billing_date', 'delayed_days', 'last_transaction_details']);
        });
    }
};
