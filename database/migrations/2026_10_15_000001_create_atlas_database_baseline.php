<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Bootstrap the Prisma-backed Atlas schema for new installations.
     * Existing tables are left in place so this migration can also be applied
     * safely to databases that were initialized by Prisma db push.
     */
    public function up(): void
    {
        $path = database_path('schema/atlas_baseline.sql');
        $contents = file_get_contents($path);

        if ($contents === false) {
            throw new RuntimeException('The Atlas PostgreSQL baseline schema could not be read.');
        }

        foreach (explode(';', $contents) as $statement) {
            $statement = trim(preg_replace('/^\s*--.*(?:\R|$)/m', '', $statement) ?? '');

            if ($statement === '') {
                continue;
            }

            if (preg_match('/^CREATE TYPE\b/i', $statement) === 1) {
                DB::unprepared('DO $$ BEGIN '.$statement.'; EXCEPTION WHEN duplicate_object THEN NULL; END; $$');
                continue;
            }

            if (preg_match('/^CREATE TABLE\b/i', $statement) === 1) {
                $statement = preg_replace('/^CREATE TABLE\b/i', 'CREATE TABLE IF NOT EXISTS', $statement, 1) ?? $statement;
                DB::unprepared($statement);
                continue;
            }

            if (preg_match('/^CREATE (?:UNIQUE )?INDEX\b/i', $statement) === 1) {
                $statement = preg_replace('/^CREATE (UNIQUE )?INDEX\b/i', 'CREATE $1INDEX IF NOT EXISTS', $statement, 1) ?? $statement;
                DB::unprepared($statement);
                continue;
            }

            if (preg_match('/^ALTER TABLE\b.*\bADD CONSTRAINT\b/is', $statement) === 1) {
                DB::unprepared('DO $$ BEGIN '.$statement.'; EXCEPTION WHEN duplicate_object THEN NULL; END; $$');
                continue;
            }

            throw new RuntimeException('Unsupported statement in the Atlas baseline schema.');
        }
    }

    /**
     * The baseline contains the complete operational schema; dropping it would
     * destroy company data. Restore a database backup to reverse this baseline.
     */
    public function down(): void
    {
        throw new LogicException('The Atlas database baseline cannot be rolled back because it contains application data.');
    }
};
