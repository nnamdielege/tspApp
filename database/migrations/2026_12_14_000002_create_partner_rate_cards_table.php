<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('partner_rate_cards', function (Blueprint $table) {
            $table->id();
            $table->foreignId('delivery_partner_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('hourly_rate_cents');
            $table->unsignedInteger('min_billable_minutes')->default(0);
            $table->unsignedInteger('travel_start_minutes')->default(0);
            $table->unsignedInteger('travel_end_minutes')->default(0);
            $table->boolean('travel_counts_toward_minimum')->default(false);
            $table->unsignedInteger('rounding_increment_minutes')->default(15);
            $table->enum('rounding_mode', ['up', 'nearest'])->default('up');
            $table->decimal('gst_rate', 5, 4)->default(0.1000);
            $table->enum('billing_basis', ['job', 'run', 'day'])->default('day');
            $table->date('effective_from');
            $table->date('effective_to')->nullable();
            $table->timestamps();

            $table->index(['delivery_partner_id', 'effective_from']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('partner_rate_cards');
    }
};
