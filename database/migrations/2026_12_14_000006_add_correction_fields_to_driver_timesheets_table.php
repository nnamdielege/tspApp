<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Admin corrections of driver_app timesheets: the driver's original
     * times are kept (set once, on the first admin edit).
     */
    public function up(): void
    {
        Schema::table('driver_timesheets', function (Blueprint $table) {
            $table->dateTime('original_started_at')->nullable()->after('break_minutes');
            $table->dateTime('original_finished_at')->nullable()->after('original_started_at');
            $table->unsignedInteger('original_break_minutes')->nullable()->after('original_finished_at');
            $table->foreignId('edited_by')->nullable()->after('original_break_minutes')->constrained('users')->nullOnDelete();
            $table->dateTime('edited_at')->nullable()->after('edited_by');
            $table->string('edit_reason', 500)->nullable()->after('edited_at');
        });
    }

    public function down(): void
    {
        Schema::table('driver_timesheets', function (Blueprint $table) {
            $table->dropConstrainedForeignId('edited_by');
            $table->dropColumn(['original_started_at', 'original_finished_at', 'original_break_minutes', 'edited_at', 'edit_reason']);
        });
    }
};
