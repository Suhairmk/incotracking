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
        Schema::table('orders', function (Blueprint $table): void {
            $table->unsignedInteger('revision')->default(1);
        });

        Schema::create('deleted_order_uploads', function (Blueprint $table): void {
            // Keep only the identifiers required to reject a retried upload or deletion.
            $table->char('client_order_hash', 64)->primary();
            $table->unsignedBigInteger('order_id')->unique();
        });

    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('deleted_order_uploads');

        Schema::table('orders', function (Blueprint $table): void {
            $table->dropColumn('revision');
        });
    }
};
