<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Audit trail of every date or rate change on a partner rate card. */
    public function up(): void
    {
        Schema::create('rate_card_changes', function (Blueprint $table) {
            $table->id();
            // Explicit short names: MySQL limits identifiers to 64 characters.
            $table->foreignId('rate_card_id')->constrained('partner_rate_cards', 'id', 'rcc_rate_card_fk')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users', 'id', 'rcc_user_fk')->nullOnDelete();
            $table->string('field', 64);
            $table->string('old_value')->nullable();
            $table->string('new_value')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['rate_card_id', 'created_at'], 'rcc_card_created_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rate_card_changes');
    }
};
