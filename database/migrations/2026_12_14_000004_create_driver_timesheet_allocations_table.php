<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('driver_timesheet_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('driver_timesheet_id')->constrained()->cascadeOnDelete();
            // Morph alias 'run' => App\Models\OptimalPath (see AppServiceProvider).
            $table->morphs('allocatable', 'dta_allocatable_index');
            $table->unsignedInteger('allocated_minutes')->nullable();
            $table->unsignedInteger('allocated_cost_ex_gst_cents')->default(0);
            $table->timestamps();

            $table->unique(['driver_timesheet_id', 'allocatable_type', 'allocatable_id'], 'dta_timesheet_allocatable_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('driver_timesheet_allocations');
    }
};
