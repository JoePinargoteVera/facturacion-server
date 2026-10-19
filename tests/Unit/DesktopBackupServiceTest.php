<?php

use App\Services\DesktopBackupService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

it('creates an encrypted and restorable desktop snapshot', function (): void {
    $root = storage_path('framework/testing/desktop-backup-'.bin2hex(random_bytes(4)));
    $files = $root.'/files';
    $secrets = $root.'/desktop-secrets.json';
    $database = $root.'/facturacion.sqlite';

    File::ensureDirectoryExists($files);
    File::put($database, '');
    File::put($files.'/attachment.txt', 'archivo local');
    File::put($secrets, '{"appKey":"test"}');
    config()->set([
        'desktop.backup_path' => $root.'/backups',
        'desktop.backup_key' => 'recovery-key-for-tests',
        'desktop.secrets_path' => $secrets,
        'desktop.local_files_path' => $files,
        'desktop.backup_retention' => 2,
        'database.connections.sqlite.database' => $database,
    ]);
    DB::purge('sqlite');
    DB::connection('sqlite')->statement('CREATE TABLE smoke_test (id INTEGER PRIMARY KEY, value TEXT NOT NULL)');
    DB::connection('sqlite')->table('smoke_test')->insert(['value' => 'dato respaldado']);

    try {
        $backup = app(DesktopBackupService::class)->create();

        expect($backup)->not->toBeNull()->and(is_file($backup))->toBeTrue();
        $zip = new ZipArchive();
        expect($zip->open($backup))->toBeTrue();
        $zip->setPassword('recovery-key-for-tests');
        expect($zip->getFromName('manifest.json'))->not->toBeFalse()
            ->and($zip->getFromName('database/facturacion.sqlite'))->not->toBeFalse()
            ->and($zip->getFromName('storage/app/attachment.txt'))->toBe('archivo local')
            ->and($zip->getFromName('config/desktop-secrets.json'))->toBe('{"appKey":"test"}');
        $zip->close();

        DB::connection('sqlite')->table('smoke_test')->update(['value' => 'dato modificado']);
        app(DesktopBackupService::class)->restore($backup);
        expect(DB::connection('sqlite')->table('smoke_test')->value('value'))->toBe('dato respaldado')
            ->and(File::get($files.'/attachment.txt'))->toBe('archivo local');
    } finally {
        DB::purge('sqlite');
        File::deleteDirectory($root);
    }
});
