<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Offline clock-on/off: started_at/finished_at may be device times; these
     * record when the server actually received each request.
     */
    public function up(): void
    {
        Schema::table('driver_timesheets', function (Blueprint $table) {
            $table->dateTime('received_started_at')->nullable()->after('finished_at');
            $table->dateTime('received_finished_at')->nullable()->after('received_started_at');
            $table->boolean('synced_late')->default(false)->after('received_finished_at');
            $table->unsignedInteger('synced_late_minutes')->nullable()->after('synced_late');
        });
    }

    public function down(): void
    {
        Schema::table('driver_timesheets', function (Blueprint $table) {
            $table->dropColumn(['received_started_at', 'received_finished_at', 'synced_late', 'synced_late_minutes']);
        });
    }
};
