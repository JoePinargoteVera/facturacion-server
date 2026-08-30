<?php

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

$companyId = (string) Str::uuid();
$sequenceId = (string) Str::uuid();
$ruc = '179'.str_pad((string) random_int(0, 9999999999), 10, '0', STR_PAD_LEFT);
$config = config('database.connections.pgsql');
$quote = static fn (mixed $value): string => "'".str_replace(['\\', "'"], ['\\\\', "\\'"], (string) $value)."'";
$connectionString = implode(' ', [
    'host='.$quote($config['host']),
    'port='.$quote($config['port']),
    'dbname='.$quote($config['database']),
    'user='.$quote($config['username']),
    'password='.$quote($config['password']),
]);
$first = null;
$second = null;

try {
    DB::table('companies')->insert([
        'id' => $companyId,
        'name' => 'Concurrency probe',
        'ruc' => $ruc,
        'active' => true,
        'environment' => 'test',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    DB::table('sequences')->insert([
        'id' => $sequenceId,
        'company_id' => $companyId,
        'document_type' => 'invoice',
        'establishment' => '999',
        'emission_point' => '999',
        'active' => true,
        'current_number' => 0,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $first = pg_connect($connectionString, PGSQL_CONNECT_FORCE_NEW);
    $second = pg_connect($connectionString, PGSQL_CONNECT_FORCE_NEW);

    if (! $first || ! $second) {
        throw new RuntimeException('No se pudieron abrir dos conexiones PostgreSQL.');
    }

    pg_query($first, 'BEGIN');
    $locked = pg_query_params($first, 'SELECT current_number FROM sequences WHERE id = $1 FOR UPDATE', [$sequenceId]);
    $firstValue = (int) pg_fetch_result($locked, 0, 'current_number');
    pg_query_params($first, 'UPDATE sequences SET current_number = $2 WHERE id = $1', [$sequenceId, $firstValue + 1]);

    pg_query($second, 'BEGIN');
    pg_send_query_params($second, 'SELECT current_number FROM sequences WHERE id = $1 FOR UPDATE', [$sequenceId]);
    usleep(150000);
    $blocked = pg_connection_busy($second);

    pg_query($first, 'COMMIT');

    $deadline = microtime(true) + 5;
    while (pg_connection_busy($second) && microtime(true) < $deadline) {
        usleep(20000);
    }

    $secondResult = pg_get_result($second);
    if (! $secondResult) {
        throw new RuntimeException('La segunda reserva no obtuvo resultado.');
    }

    $secondValue = (int) pg_fetch_result($secondResult, 0, 'current_number');
    pg_query_params($second, 'UPDATE sequences SET current_number = $2 WHERE id = $1', [$sequenceId, $secondValue + 1]);
    pg_query($second, 'COMMIT');

    $final = (int) DB::table('sequences')->where('id', $sequenceId)->value('current_number');
    if (! $blocked || $firstValue !== 0 || $secondValue !== 1 || $final !== 2) {
        throw new RuntimeException("Sonda invalida: blocked={$blocked}, first={$firstValue}, second={$secondValue}, final={$final}");
    }

    echo "PostgreSQL concurrency probe passed: 0 -> 1 -> 2\n";
} finally {
    if ($first) {
        @pg_query($first, 'ROLLBACK');
        @pg_close($first);
    }
    if ($second) {
        @pg_query($second, 'ROLLBACK');
        @pg_close($second);
    }
    DB::table('sequences')->where('id', $sequenceId)->delete();
    DB::table('companies')->where('id', $companyId)->delete();
}
