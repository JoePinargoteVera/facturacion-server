<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('warehouses', function (Blueprint $table): void {
            $table->boolean('is_default')->default(false)->after('active');
        });

        DB::statement(<<<'SQL'
            WITH ranked AS (
                SELECT id, ROW_NUMBER() OVER (
                    PARTITION BY company_id
                    ORDER BY active DESC, created_at ASC, id ASC
                ) AS position
                FROM warehouses
            )
            UPDATE warehouses
            SET is_default = true
            FROM ranked
            WHERE warehouses.id = ranked.id AND ranked.position = 1
            SQL);

        DB::statement('CREATE UNIQUE INDEX warehouses_one_default_per_company ON warehouses (company_id) WHERE is_default = true');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS warehouses_one_default_per_company');
        Schema::table('warehouses', fn (Blueprint $table) => $table->dropColumn('is_default'));
    }
};
