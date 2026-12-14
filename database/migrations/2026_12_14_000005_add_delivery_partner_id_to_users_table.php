<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** A user with a delivery partner is a contractor driver (may clock on). */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('delivery_partner_id')->nullable()->after('role')
                ->constrained('delivery_partners')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('delivery_partner_id');
        });
    }
};
