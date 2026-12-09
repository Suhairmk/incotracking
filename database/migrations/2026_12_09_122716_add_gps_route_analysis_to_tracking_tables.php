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
        Schema::table('location_points', function (Blueprint $table): void {
            $table->string('motion_activity', 12)->nullable();
            $table->boolean('break_before')->default(false);
        });
        Schema::table('attendance', function (Blueprint $table): void {
            $table->json('tracking_analysis')->nullable();
            $table->json('tracking_pause_windows')->nullable();
            $table->unsignedBigInteger('tracking_input_version')->default(0);
            $table->double('gps_distance_precise')->nullable();
            $table->timestamp('road_match_due_at')->nullable()->index();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('attendance', function (Blueprint $table): void {
            $table->dropIndex(['road_match_due_at']);
            $table->dropColumn(['tracking_analysis', 'tracking_pause_windows', 'tracking_input_version', 'gps_distance_precise', 'road_match_due_at']);
        });
        Schema::table('location_points', function (Blueprint $table): void {
            $table->dropColumn(['motion_activity', 'break_before']);
        });
    }
};
