<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * READ-ONLY. Compares the `migrations` table and the real schema with the
 * migration files, and writes a reviewable SQL baseline that records ONLY the
 * migrations whose schema effects already exist.
 *
 * How: every unrecorded migration's up() runs in Laravel's pretend mode (the
 * SQL is captured, nothing is executed). The tables, columns, indexes and
 * foreign keys it would create or drop are then checked in information_schema:
 *   applied      every effect is already there        -> INSERT into migrations
 *   not applied  none of its effects are there         -> left for `migrate`
 *   ambiguous    partly there, or not verifiable (data changes, column
 *                modifications, raw statements, no schema effect)  -> you decide
 *
 * The command never writes to the database. The SQL file it writes is guarded
 * so it only inserts into the database it was generated for.
 *
 *   php artisan migrations:baseline --expect=tspapp
 */
class MigrationBaseline extends Command
{
    protected $signature = 'migrations:baseline
        {--expect= : The database name this must be connected to (required)}
        {--output= : Where to write the SQL (default: storage/app/migration-baseline-<db>-<time>.sql)}
        {--path= : Migrations directory (default: database/migrations)}';

    protected $description = 'Read-only: compare the migrations table and schema with the migration files and write a safe baseline SQL';

    private Connection $db;

    private string $database;

    /** @var array<string, string[]> captured SQL per migration file (pretend mode) */
    private array $queries = [];

    /** @var array<string, string[]> migration name => FK names that a LATER migration (re)defines */
    private array $redefinedLater = [];

    public function handle(): int
    {
        $this->db = DB::connection();

        if ($this->db->getDriverName() !== 'mysql') {
            $this->error('This command inspects information_schema and needs a MySQL/MariaDB connection.');

            return self::FAILURE;
        }

        $this->database = (string) $this->db->selectOne('select database() as db')->db;
        $expect = (string) $this->option('expect');

        $this->line("Connected to database <info>{$this->database}</info> on {$this->db->getConfig('host')}:{$this->db->getConfig('port')}");

        if ($expect === '') {
            $this->error("Pass --expect=<database name> (connected to '{$this->database}'). Nothing was read.");

            return self::FAILURE;
        }
        if ($expect !== $this->database) {
            $this->error("Connected to '{$this->database}', expected '{$expect}'. Run `php artisan config:clear` and check .env. Aborting.");

            return self::FAILURE;
        }
        if (! $this->tableExists('migrations')) {
            $this->error("There is no `migrations` table in '{$this->database}'. A baseline needs one; aborting.");

            return self::FAILURE;
        }

        $path = rtrim((string) ($this->option('path') ?: database_path('migrations')), '/\\');
        $files = collect(glob($path.'/*.php'))->sort()->mapWithKeys(fn ($f) => [basename($f, '.php') => $f]);
        $recorded = collect($this->db->table('migrations')->orderBy('id')->get(['migration', 'batch']));
        $recordedNames = $recorded->pluck('migration')->all();

        $unknownRows = $recorded->reject(fn ($row) => $files->has($row->migration))->values();
        $pending = $files->reject(fn ($f, $name) => in_array($name, $recordedNames, true));

        // Capture every migration once, then note which FKs a later migration redefines
        // (e.g. the lockdown changed optimal_paths FKs from CASCADE to RESTRICT): an earlier
        // migration's ON DELETE rule is only compared when nothing later changes it.
        $later = [];
        foreach ($files->reverse() as $name => $file) {
            $this->redefinedLater[$name] = array_keys($later);
            foreach ($this->foreignKeysAdded($file) as $fk) {
                $later[$fk] = true;
            }
        }

        $results = ['applied' => [], 'not_applied' => [], 'ambiguous' => []];
        foreach ($pending as $name => $file) {
            [$status, $notes] = $this->classify($file, true);
            $results[$status][$name] = $notes;
        }

        // Recorded migrations whose effects are missing: informational.
        $recordedButMissing = [];
        foreach ($files as $name => $file) {
            if (! in_array($name, $recordedNames, true)) {
                continue;
            }
            [$status, $notes] = $this->classify($file, false);
            if ($status !== 'applied' && $notes !== []) {
                $recordedButMissing[$name] = $notes;
            }
        }

        $this->report($files->count(), $recorded->count(), $unknownRows, $results, $recordedButMissing);

        $output = $this->option('output') ?: storage_path('app/migration-baseline-'.$this->database.'-'.now()->format('Ymd-His').'.sql');
        file_put_contents($output, $this->sql($results, $unknownRows, $recordedButMissing));
        $this->newLine();
        $this->info("Baseline SQL written to {$output} (not executed). Review it, then run it yourself.");

        return self::SUCCESS;
    }

    /**
     * @return array{0: 'applied'|'not_applied'|'ambiguous', 1: string[]}
     */
    private function classify(string $file, bool $checkForeignKeyRules): array
    {
        try {
            $queries = $this->captured($file);
        } catch (Throwable $e) {
            return ['ambiguous', ['could not be read in pretend mode: '.$e->getMessage()]];
        }

        $effects = $this->effects($queries);
        $present = [];
        $missing = [];
        $differs = []; // exists, but not as the migration defines it
        $unverifiable = $effects['unverifiable'];

        foreach ($effects['checks'] as [$label, $check, $rule]) {
            $ok = $check();
            $fkName = preg_match('/^foreign key [^.]+\.(.+)$/', $label, $fm) ? $fm[1] : null;
            $redefined = $fkName !== null && in_array($fkName, $this->redefinedLater[basename($file, '.php')] ?? [], true);
            if ($ok && $rule !== null && $checkForeignKeyRules && ! $redefined) {
                $actual = $rule();
                if ($actual !== null && strtoupper($actual) !== strtoupper($effects['rules'][$label])) {
                    $differs[] = "{$label}: ON DELETE is {$actual}, migration sets {$effects['rules'][$label]}";

                    continue;
                }
            }
            $ok ? $present[] = $label : $missing[] = $label;
        }

        if ($effects['checks'] === [] && $unverifiable === []) {
            return ['ambiguous', ['no schema change detected (may be data-only or conditional)']];
        }
        if ($differs !== []) {
            return ['ambiguous', array_merge(
                array_map(fn ($d) => "differs: {$d}", $differs),
                array_map(fn ($p) => "present: {$p}", $present),
                array_map(fn ($m) => "missing: {$m}", $missing),
            )];
        }
        if ($unverifiable !== []) {
            $notes = array_map(fn ($q) => 'not verifiable: '.Str::limit($q, 160), $unverifiable);

            return ['ambiguous', array_merge($notes, $missing ? array_map(fn ($m) => "missing: {$m}", $missing) : [])];
        }
        if ($missing === []) {
            return ['applied', []];
        }
        if ($present === []) {
            return ['not_applied', array_map(fn ($m) => "missing: {$m}", $missing)];
        }

        return ['ambiguous', array_merge(
            array_map(fn ($p) => "present: {$p}", $present),
            array_map(fn ($m) => "missing: {$m}", $missing),
        )];
    }

    /** @return string[] */
    private function captured(string $file): array
    {
        return $this->queries[$file] ??= $this->pretend($file);
    }

    /** @return string[] FK constraint names the migration adds */
    private function foreignKeysAdded(string $file): array
    {
        try {
            $sql = implode("\n", $this->captured($file));
        } catch (Throwable) {
            return [];
        }
        preg_match_all('/\badd\s+constraint\s+`([^`]+)`\s+foreign key/i', $sql, $m);

        return $m[1];
    }

    /** The SQL a migration's up() would run, captured without executing anything. @return string[] */
    private function pretend(string $file): array
    {
        $migration = require $file;
        if (! is_object($migration)) {
            $class = Str::studly(implode('_', array_slice(explode('_', basename($file, '.php')), 4)));
            $migration = new $class;
        }

        $connection = DB::connection(method_exists($migration, 'getConnection') ? $migration->getConnection() : null);
        $captured = $connection->pretend(fn () => $migration->up());

        return array_map(fn (array $q) => trim($q['query']), $captured);
    }

    /**
     * Turn captured SQL into checks against information_schema.
     *
     * @param  string[]  $queries
     * @return array{checks: array<int, array{0: string, 1: callable, 2: ?callable}>, rules: array<string, string>, unverifiable: string[]}
     */
    private function effects(array $queries): array
    {
        $checks = [];
        $rules = [];
        $unverifiable = [];
        $droppedForeignKeys = [];
        $addedForeignKeys = [];

        foreach ($queries as $sql) {
            $lower = strtolower($sql);

            // Reads done by the migration itself (hasTable / hasColumn) return nothing in pretend mode.
            if (str_starts_with($lower, 'select ')) {
                continue;
            }

            if (preg_match('/^create table `([^`]+)`\s*\((.*)\)/is', $sql, $m)) {
                $table = $m[1];
                $checks[] = ["table {$table}", fn () => $this->tableExists($table), null];
                preg_match_all('/(?:^|,)\s*`([^`]+)`\s+[a-z]/i', $m[2], $cols);
                foreach ($cols[1] as $col) {
                    $checks[] = ["column {$table}.{$col}", fn () => $this->columnExists($table, $col), null];
                }

                continue;
            }

            if (preg_match('/^drop table (?:if exists )?`([^`]+)`/i', $sql, $m)) {
                $table = $m[1];
                $checks[] = ["table {$table} dropped", fn () => ! $this->tableExists($table), null];

                continue;
            }

            if (preg_match('/^rename table `([^`]+)` to `([^`]+)`/i', $sql, $m)) {
                [$from, $to] = [$m[1], $m[2]];
                $checks[] = ["table {$from} renamed to {$to}", fn () => $this->tableExists($to) && ! $this->tableExists($from), null];

                continue;
            }

            if (preg_match('/^alter table `([^`]+)`\s+(.*)$/is', $sql, $m)) {
                $table = $m[1];
                $body = $m[2];
                $known = false;

                // Column type/default changes and renames: can't be verified reliably from the schema.
                if (preg_match('/(?:^|,)\s*(?:change|modify|rename\s+column|alter\s+(?:column\s+)?`?[a-z0-9_]+`?\s+(?:set|drop)\s+default|comment\s*=)/i', $body)) {
                    $unverifiable[] = $sql;

                    continue;
                }
                if (preg_match_all('/\badd\s+(?:column\s+)?`([^`]+)`/i', $body, $cols)) {
                    $known = true;
                    foreach ($cols[1] as $col) {
                        $checks[] = ["column {$table}.{$col}", fn () => $this->columnExists($table, $col), null];
                    }
                }
                if (preg_match_all('/\bdrop\s+(?:column\s+)?`([^`]+)`/i', $body, $cols)) {
                    $known = true;
                    foreach ($cols[1] as $col) {
                        $checks[] = ["column {$table}.{$col} dropped", fn () => ! $this->columnExists($table, $col), null];
                    }
                }
                if (preg_match_all('/\badd\s+constraint\s+`([^`]+)`\s+foreign key.*?(?:on delete (cascade|restrict|set null|no action))?(?=,\s*add\b|$)/is', $body, $fks, PREG_SET_ORDER)) {
                    $known = true;
                    foreach ($fks as $fk) {
                        $name = $fk[1];
                        $addedForeignKeys[$name] = true;
                        $label = "foreign key {$table}.{$name}";
                        $rules[$label] = strtoupper($fk[2] ?? '') ?: 'RESTRICT';
                        $checks[] = [$label, fn () => $this->foreignKeyRule($name, $table) !== null, fn () => $this->foreignKeyRule($name, $table)];
                    }
                }
                if (preg_match_all('/\bdrop\s+foreign key\s+`([^`]+)`/i', $body, $fks)) {
                    $known = true;
                    foreach ($fks[1] as $name) {
                        $droppedForeignKeys[$name] = $table;
                    }
                }
                if (preg_match_all('/\badd\s+(?:unique|index|fulltext|spatial index)\s+`([^`]+)`/i', $body, $idx)) {
                    $known = true;
                    foreach ($idx[1] as $name) {
                        $checks[] = ["index {$table}.{$name}", fn () => $this->indexExists($table, $name), null];
                    }
                }
                if (preg_match('/\badd\s+primary key/i', $body)) {
                    $known = true;
                    $checks[] = ["primary key on {$table}", fn () => $this->indexExists($table, 'PRIMARY'), null];
                }
                if (preg_match_all('/\bdrop\s+index\s+`([^`]+)`/i', $body, $idx)) {
                    $known = true;
                    foreach ($idx[1] as $name) {
                        $checks[] = ["index {$table}.{$name} dropped", fn () => ! $this->indexExists($table, $name), null];
                    }
                }

                if (! $known) {
                    $unverifiable[] = $sql;
                }

                continue;
            }

            // insert / update / delete / raw statements: data changes can't be verified from the schema
            $unverifiable[] = $sql;
        }

        // A foreign key that is dropped and not re-added must be gone.
        foreach ($droppedForeignKeys as $name => $table) {
            if (! isset($addedForeignKeys[$name])) {
                $checks[] = ["foreign key {$table}.{$name} dropped", fn () => $this->foreignKeyRule($name, $table) === null, null];
            }
        }

        return ['checks' => $checks, 'rules' => $rules, 'unverifiable' => $unverifiable];
    }

    private function tableExists(string $table): bool
    {
        return (bool) $this->db->selectOne(
            'select count(*) as n from information_schema.tables where table_schema = ? and table_name = ?',
            [$this->database, $table],
        )->n;
    }

    private function columnExists(string $table, string $column): bool
    {
        return (bool) $this->db->selectOne(
            'select count(*) as n from information_schema.columns where table_schema = ? and table_name = ? and column_name = ?',
            [$this->database, $table, $column],
        )->n;
    }

    private function indexExists(string $table, string $index): bool
    {
        return (bool) $this->db->selectOne(
            'select count(*) as n from information_schema.statistics where table_schema = ? and table_name = ? and index_name = ?',
            [$this->database, $table, $index],
        )->n;
    }

    private function foreignKeyRule(string $name, string $table): ?string
    {
        return $this->db->selectOne(
            'select delete_rule as r from information_schema.referential_constraints where constraint_schema = ? and table_name = ? and constraint_name = ?',
            [$this->database, $table, $name],
        )?->r;
    }

    private function report(int $fileCount, int $rowCount, $unknownRows, array $results, array $recordedButMissing): void
    {
        $this->newLine();
        $this->line("Migration files: {$fileCount}   rows in `migrations`: {$rowCount}");

        $this->section('Unrecorded, effects verified present (baseline will record them)', $results['applied']);
        $this->section('Unrecorded, no effects present (`migrate` will run them)', $results['not_applied']);
        $this->section('Unrecorded, AMBIGUOUS (you decide; not in the baseline)', $results['ambiguous']);
        $this->section('Recorded, but effects missing or partial (check)', $recordedButMissing);

        $this->newLine();
        $this->line('<comment>Rows in `migrations` with no matching file ('.count($unknownRows).'):</comment>');
        foreach ($unknownRows as $row) {
            $this->line("  - {$row->migration} (batch {$row->batch})");
        }
    }

    private function section(string $title, array $items): void
    {
        $this->newLine();
        $this->line("<comment>{$title} (".count($items).'):</comment>');
        foreach ($items as $name => $notes) {
            $this->line("  - {$name}");
            foreach ($notes as $note) {
                $this->line("      {$note}");
            }
        }
    }

    private function sql(array $results, $unknownRows, array $recordedButMissing): string
    {
        $db = $this->database;
        $q = fn (string $v) => "'".str_replace(["\\", "'"], ["\\\\", "\\'"], $v)."'";
        $out = [
            "-- Migration baseline for database `{$db}`",
            '-- Generated '.now()->toIso8601String().' by `php artisan migrations:baseline` (read-only).',
            '-- Records ONLY migrations whose schema effects were verified in information_schema.',
            "-- Every INSERT is guarded: it does nothing unless DATABASE() = '{$db}' and the row is missing.",
            '-- Batch 1 keeps these out of reach of `migrate:rollback` (which rolls back the highest batch).',
            "-- Run it yourself after review, e.g.:  mysql --database={$db} < this-file.sql",
            '',
            'START TRANSACTION;',
        ];

        foreach (array_keys($results['applied']) as $name) {
            $out[] = 'INSERT INTO `migrations` (`migration`, `batch`)'
                ." SELECT {$q($name)}, 1 FROM DUAL"
                ." WHERE DATABASE() = {$q($db)}"
                ." AND NOT EXISTS (SELECT 1 FROM `migrations` WHERE `migration` = {$q($name)});";
        }
        if ($results['applied'] === []) {
            $out[] = '-- (nothing to record)';
        }
        $out[] = 'COMMIT;';

        $comment = function (string $title, array $items) use (&$out) {
            $out[] = '';
            $out[] = "-- {$title}: ".count($items);
            foreach ($items as $name => $notes) {
                $out[] = "--   {$name}";
                foreach ($notes as $note) {
                    $out[] = '--       '.str_replace(["\r", "\n"], ' ', $note);
                }
            }
        };
        $comment('NOT APPLIED (left for `php artisan migrate`)', $results['not_applied']);
        $comment('AMBIGUOUS (not recorded; decide each one)', $results['ambiguous']);
        $comment('RECORDED BUT EFFECTS MISSING/PARTIAL (check)', $recordedButMissing);

        $out[] = '';
        $out[] = '-- Rows in `migrations` with no matching file: '.count($unknownRows);
        foreach ($unknownRows as $row) {
            $out[] = "--   {$row->migration} (batch {$row->batch})";
        }

        return implode("\n", $out)."\n";
    }
}
