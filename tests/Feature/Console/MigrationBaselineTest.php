<?php

namespace Tests\Feature\Console;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** migrations:baseline is read-only and records only migrations whose effects exist. MySQL/MariaDB only. */
class MigrationBaselineTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    private string $out;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('migrations:baseline reads information_schema (MySQL/MariaDB).');
        }
        $this->dir = storage_path('framework/testing/baseline-'.uniqid());
        $this->out = $this->dir.'/baseline.sql';
        File::ensureDirectoryExists($this->dir);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    private function probe(string $name, string $up): void
    {
        File::put("{$this->dir}/{$name}.php", "<?php\n\nuse Illuminate\\Database\\Migrations\\Migration;\nuse Illuminate\\Database\\Schema\\Blueprint;\nuse Illuminate\\Support\\Facades\\DB;\nuse Illuminate\\Support\\Facades\\Schema;\n\nreturn new class extends Migration\n{\n    public function up(): void\n    {\n        {$up}\n    }\n};\n");
    }

    private function database(): string
    {
        return DB::selectOne('select database() as db')->db;
    }

    public function test_it_refuses_without_or_with_the_wrong_expected_database(): void
    {
        $this->artisan('migrations:baseline', ['--output' => $this->out])->assertFailed();
        $this->artisan('migrations:baseline', ['--expect' => 'crm', '--output' => $this->out])
            ->expectsOutputToContain("expected 'crm'")
            ->assertFailed();

        $this->assertFileDoesNotExist($this->out);
    }

    public function test_it_classifies_probe_migrations_without_running_them(): void
    {
        // applied: users already exists with these columns
        $this->probe('2099_01_01_000001_create_users_probe', "Schema::create('users', function (Blueprint \$t) { \$t->id(); \$t->string('name'); \$t->string('email'); });");
        // applied: column + index + FK that exist (FK rule matches: restrict since the lockdown)
        $this->probe('2099_01_01_000002_existing_column', "Schema::table('users', function (Blueprint \$t) { \$t->softDeletes(); });");
        // not applied
        $this->probe('2099_01_01_000003_create_probe_table', "Schema::create('baseline_probe', function (Blueprint \$t) { \$t->id(); \$t->string('label'); });");
        $this->probe('2099_01_01_000004_add_probe_column', "Schema::table('users', function (Blueprint \$t) { \$t->string('probe_col')->nullable(); });");
        // ambiguous: partial
        $this->probe('2099_01_01_000005_partial', "Schema::table('users', function (Blueprint \$t) { \$t->string('probe_x')->nullable(); \$t->string('name2')->nullable(); }); Schema::table('users', function (Blueprint \$t) { \$t->string('role2')->nullable(); });");
        $this->probe('2099_01_01_000006_partial_existing', "Schema::table('users', function (Blueprint \$t) { \$t->string('role')->nullable(); \$t->string('probe_y')->nullable(); });");
        // ambiguous: data change
        $this->probe('2099_01_01_000007_data', "DB::table('users')->update(['name' => 'CHANGED']);");
        // ambiguous: FK exists but with a different delete rule
        $this->probe('2099_01_01_000008_fk_rule', "Schema::table('optimal_paths', function (Blueprint \$t) { \$t->dropForeign(['user_id']); \$t->foreign('user_id')->references('id')->on('users')->cascadeOnDelete(); });");

        $user = \App\Models\User::factory()->create(['name' => 'Original']);

        $this->artisan('migrations:baseline', ['--expect' => $this->database(), '--path' => $this->dir, '--output' => $this->out])
            ->assertSuccessful();

        // nothing was executed
        $this->assertFalse(Schema::hasTable('baseline_probe'));
        $this->assertFalse(Schema::hasColumn('users', 'probe_col'));
        $this->assertFalse(Schema::hasColumn('users', 'probe_x'));
        $this->assertSame('Original', $user->fresh()->name);
        $this->assertSame('RESTRICT', DB::selectOne("select delete_rule r from information_schema.referential_constraints where constraint_schema = database() and constraint_name = 'optimal_paths_user_id_foreign'")->r);

        $sql = File::get($this->out);
        [$inserts, $notes] = explode('COMMIT;', $sql, 2);

        foreach (['2099_01_01_000001_create_users_probe', '2099_01_01_000002_existing_column'] as $applied) {
            $this->assertStringContainsString("SELECT '{$applied}', 1 FROM DUAL WHERE DATABASE() = '{$this->database()}'", $inserts);
        }
        foreach (['000003', '000004', '000005', '000006', '000007', '000008'] as $not) {
            $this->assertStringNotContainsString("2099_01_01_{$not}", $inserts, "{$not} must not be recorded");
        }

        $notApplied = $this->between($notes, 'NOT APPLIED', 'AMBIGUOUS');
        $this->assertStringContainsString('2099_01_01_000003_create_probe_table', $notApplied);
        $this->assertStringContainsString('2099_01_01_000004_add_probe_column', $notApplied);

        $ambiguous = $this->between($notes, 'AMBIGUOUS', 'RECORDED BUT');
        $this->assertStringContainsString('2099_01_01_000006_partial_existing', $ambiguous);
        $this->assertStringContainsString('present: column users.role', $ambiguous);
        $this->assertStringContainsString('missing: column users.probe_y', $ambiguous);
        $this->assertStringContainsString('2099_01_01_000007_data', $ambiguous);
        $this->assertStringContainsString('not verifiable: update `users`', $ambiguous);
        $this->assertStringContainsString('ON DELETE is RESTRICT, migration sets CASCADE', $ambiguous);
        // 000005: none of its columns exist -> not applied, not ambiguous
        $this->assertStringContainsString('2099_01_01_000005_partial', $notApplied);

        // every real migration row is unknown to the probe directory
        $this->assertStringContainsString('-- Rows in `migrations` with no matching file: '.DB::table('migrations')->count(), $notes);
    }

    public function test_the_real_migrations_match_a_fully_migrated_schema(): void
    {
        $name = '2026_12_15_000001_create_rate_card_changes_table';
        // Its FK was created ON DELETE CASCADE and later changed to RESTRICT by the
        // lockdown migration: it must still count as applied.
        $redefined = '2025_11_08_041105_add_employee_id_to_optimal_paths';
        DB::table('migrations')->whereIn('migration', [$name, $redefined])->delete(); // pretend they were never recorded

        $this->artisan('migrations:baseline', ['--expect' => $this->database(), '--output' => $this->out])
            ->assertSuccessful();

        $sql = File::get($this->out);
        [$inserts, $notes] = explode('COMMIT;', $sql, 2);
        $this->assertSame(2, substr_count($inserts, 'INSERT INTO'), $sql);
        $this->assertStringContainsString("SELECT '{$name}', 1", $inserts);
        $this->assertStringContainsString("SELECT '{$redefined}', 1", $inserts);
        $this->assertStringContainsString('-- Rows in `migrations` with no matching file: 0', $notes);
        $this->assertStringContainsString('-- RECORDED BUT EFFECTS MISSING/PARTIAL (check): 0', $notes, $sql);
        $this->assertStringContainsString('-- AMBIGUOUS (not recorded; decide each one): 0', $notes, $sql);
    }

    private function between(string $s, string $from, string $to): string
    {
        $a = strpos($s, $from);
        $b = strpos($s, $to, $a);

        return substr($s, $a, $b - $a);
    }
}
