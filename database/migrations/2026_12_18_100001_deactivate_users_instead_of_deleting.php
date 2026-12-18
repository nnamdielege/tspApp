<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Users are deactivated (soft deleted), never deleted. Deleting a user used
 * to cascade to every route they created or drove (optimal_paths.user_id /
 * employee_id ON DELETE CASCADE). Those FKs now RESTRICT, so a raw
 * DELETE FROM users fails instead of silently removing routes.
 *
 * SQLite (the test database) can't alter foreign keys in Laravel 10; there the
 * FK change is skipped and the soft delete alone protects the routes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->softDeletes();
        });

        $this->setRouteUserForeignKeys('restrict');
    }

    public function down(): void
    {
        $this->setRouteUserForeignKeys('cascade');

        Schema::table('users', function (Blueprint $table) {
            $table->dropSoftDeletes();
        });
    }

    private function setRouteUserForeignKeys(string $onDelete): void
    {
        if (DB::getDriverName() === 'sqlite') {
            return;
        }

        Schema::table('optimal_paths', function (Blueprint $table) use ($onDelete) {
            $table->dropForeign(['user_id']);
            $table->dropForeign(['employee_id']);
            $table->foreign('user_id')->references('id')->on('users')->onDelete($onDelete);
            $table->foreign('employee_id')->references('id')->on('users')->onDelete($onDelete);
        });
    }
};
