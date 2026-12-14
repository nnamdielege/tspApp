<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('driver_timesheets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('delivery_partner_id')->constrained()->restrictOnDelete();
            // Snapshot of the rate card at creation, so later rate changes never
            // alter historical timesheets.
            $table->foreignId('partner_rate_card_id')->constrained()->restrictOnDelete();
            $table->foreignId('driver_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('driver_name')->nullable();
            $table->date('work_date');
            $table->enum('billing_basis', ['job', 'run', 'day'])->default('day');
            $table->dateTime('started_at')->nullable();
            $table->dateTime('finished_at')->nullable();
            $table->unsignedInteger('break_minutes')->default(0);
            $table->enum('source', ['manual', 'driver_app'])->default('manual');
            $table->enum('status', ['draft', 'submitted', 'approved', 'invoiced'])->default('draft');

            // Calculated server-side on every save; never taken from the client.
            $table->unsignedInteger('worked_minutes')->default(0);
            $table->unsignedInteger('billable_work_minutes')->default(0);
            $table->unsignedInteger('travel_minutes')->default(0);
            $table->unsignedInteger('total_billable_minutes')->default(0);
            $table->unsignedInteger('cost_ex_gst_cents')->default(0);
            $table->unsignedInteger('gst_cents')->default(0);
            $table->unsignedInteger('cost_inc_gst_cents')->default(0);

            $table->string('partner_invoice_ref')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('approved_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['work_date', 'status']);
            $table->index(['driver_id', 'work_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('driver_timesheets');
    }
};
