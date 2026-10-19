<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\DB;
use PDO;
use RuntimeException;
use ZipArchive;

final class DesktopBackupService
{
    public function create(bool $onlyIfDue = false): ?string
    {
        $this->assertAvailable();
        $directory = (string) config('desktop.backup_path');
        $this->ensureDirectory($directory);

        if ($onlyIfDue && ! $this->isDue($directory)) {
            return null;
        }

        $temporary = $directory.DIRECTORY_SEPARATOR.'.snapshot-'.bin2hex(random_bytes(8)).'.sqlite';
        $destination = $directory.DIRECTORY_SEPARATOR.'facturacion-'.now()->format('Ymd-His').'.fbackup';

        try {
            DB::statement('VACUUM INTO ?', [$temporary]);
            $this->writeArchive($destination, $temporary);
            $this->prune($directory);

            return $destination;
        } finally {
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }

    public function restore(string $archive, ?string $recoveryKey = null): void
    {
        $this->assertAvailable($recoveryKey);
        if (! is_file($archive)) {
            throw new RuntimeException('El archivo de respaldo no existe.');
        }

        $temporaryRoot = (string) config('desktop.backup_path').DIRECTORY_SEPARATOR.'.restore-'.bin2hex(random_bytes(8));
        $this->ensureDirectory($temporaryRoot);
        $zip = new ZipArchive();

        try {
            if ($zip->open($archive) !== true) {
                throw new RuntimeException('El respaldo no se puede abrir o está dañado.');
            }
            $zip->setPassword($recoveryKey ?: (string) config('desktop.backup_key'));
            $manifest = $this->readArchiveEntry($zip, 'manifest.json');
            $database = $this->readArchiveEntry($zip, 'database/facturacion.sqlite');
            $metadata = json_decode($manifest, true, flags: JSON_THROW_ON_ERROR);
            if (! hash_equals((string) ($metadata['database_sha256'] ?? ''), hash('sha256', $database))) {
                throw new RuntimeException('El respaldo no superó la verificación de integridad.');
            }

            $restoredDatabase = $temporaryRoot.DIRECTORY_SEPARATOR.'facturacion.sqlite';
            file_put_contents($restoredDatabase, $database, LOCK_EX);
            $this->verifySqlite($restoredDatabase);
            $this->extractLocalFiles($zip, $temporaryRoot.DIRECTORY_SEPARATOR.'files');
            $secrets = $zip->getFromName('config/desktop-secrets.json');

            $this->replaceDatabase($restoredDatabase);
            $this->replaceLocalFiles($temporaryRoot.DIRECTORY_SEPARATOR.'files');
            $secretsPath = config('desktop.secrets_path');
            if (is_string($secretsPath) && $secrets !== false) {
                file_put_contents($secretsPath, $secrets, LOCK_EX);
            }
        } finally {
            if ($zip->status === ZipArchive::ER_OK) {
                $zip->close();
            }
            $this->deleteDirectory($temporaryRoot);
        }
    }

    private function writeArchive(string $destination, string $snapshot): void
    {
        $zip = new ZipArchive();
        if ($zip->open($destination, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
            throw new RuntimeException('No fue posible crear el respaldo local.');
        }

        $password = (string) config('desktop.backup_key');
        $zip->setPassword($password);
        $manifest = json_encode([
            'format' => 1,
            'created_at' => now()->toIso8601String(),
            'database_sha256' => hash_file('sha256', $snapshot),
        ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT);

        $zip->addFromString('manifest.json', $manifest);
        $zip->addFile($snapshot, 'database/facturacion.sqlite');
        $this->addDirectory($zip, (string) config('desktop.local_files_path'), 'storage/app');

        $secrets = config('desktop.secrets_path');
        if (is_string($secrets) && is_file($secrets)) {
            $zip->addFile($secrets, 'config/desktop-secrets.json');
        }

        foreach (range(0, $zip->numFiles - 1) as $index) {
            $name = $zip->getNameIndex($index);
            if ($name !== false && ! str_ends_with($name, '/')) {
                $zip->setEncryptionName($name, ZipArchive::EM_AES_256, $password);
            }
        }

        if (! $zip->close()) {
            throw new RuntimeException('No fue posible finalizar el respaldo local.');
        }
    }

    private function addDirectory(ZipArchive $zip, string $source, string $prefix): void
    {
        if (! is_dir($source)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($source, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::LEAVES_ONLY,
        );

        foreach ($iterator as $file) {
            if (! $file->isFile()) {
                continue;
            }
            $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($source) + 1));
            $zip->addFile($file->getPathname(), $prefix.'/'.$relative);
        }
    }

    private function isDue(string $directory): bool
    {
        $files = glob($directory.DIRECTORY_SEPARATOR.'*.fbackup') ?: [];
        if ($files === []) {
            return true;
        }
        $latest = max(array_map('filemtime', $files));

        return $latest < now()->subHours((int) config('desktop.backup_interval_hours'))->getTimestamp();
    }

    private function prune(string $directory): void
    {
        $files = glob($directory.DIRECTORY_SEPARATOR.'*.fbackup') ?: [];
        usort($files, fn (string $left, string $right): int => filemtime($right) <=> filemtime($left));
        foreach (array_slice($files, max(1, (int) config('desktop.backup_retention'))) as $expired) {
            @unlink($expired);
        }
    }

    private function ensureDirectory(string $directory): void
    {
        if (! is_dir($directory) && ! mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new RuntimeException("No fue posible crear el directorio de respaldos: {$directory}");
        }
    }

    private function readArchiveEntry(ZipArchive $zip, string $name): string
    {
        $contents = $zip->getFromName($name);
        if ($contents === false) {
            throw new RuntimeException("El respaldo no contiene {$name} o la clave de recuperación es incorrecta.");
        }

        return $contents;
    }

    private function extractLocalFiles(ZipArchive $zip, string $destination): void
    {
        $this->ensureDirectory($destination);
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $name = $zip->getNameIndex($index);
            if (! is_string($name) || ! str_starts_with($name, 'storage/app/') || str_ends_with($name, '/')) {
                continue;
            }
            $relative = substr($name, strlen('storage/app/'));
            if ($relative === '' || str_contains($relative, '..')) {
                throw new RuntimeException('El respaldo contiene una ruta de archivo inválida.');
            }
            $target = $destination.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relative);
            $this->ensureDirectory(dirname($target));
            file_put_contents($target, $this->readArchiveEntry($zip, $name), LOCK_EX);
        }
    }

    private function verifySqlite(string $database): void
    {
        $pdo = new PDO('sqlite:'.$database);
        if ($pdo->query('PRAGMA quick_check')->fetchColumn() !== 'ok') {
            throw new RuntimeException('La base incluida en el respaldo está dañada.');
        }
    }

    private function replaceDatabase(string $restoredDatabase): void
    {
        $target = (string) config('database.connections.sqlite.database');
        if ($target === '' || $target === ':memory:') {
            throw new RuntimeException('La restauración requiere una base SQLite almacenada en disco.');
        }
        $this->ensureDirectory(dirname($target));
        DB::purge('sqlite');
        $safetyCopy = $target.'.before-restore-'.now()->format('Ymd-His');
        if (is_file($target) && ! copy($target, $safetyCopy)) {
            throw new RuntimeException('No fue posible crear la copia de seguridad previa a la restauración.');
        }
        $replacement = $target.'.restore-new';
        if (! copy($restoredDatabase, $replacement)) {
            throw new RuntimeException('No fue posible preparar la base restaurada.');
        }
        if (is_file($target) && ! unlink($target)) {
            @unlink($replacement);
            throw new RuntimeException('La base local está en uso; cierra la aplicación antes de restaurar.');
        }
        if (! rename($replacement, $target)) {
            if (is_file($safetyCopy)) {
                @copy($safetyCopy, $target);
            }
            throw new RuntimeException('No fue posible activar la base restaurada.');
        }
    }

    private function replaceLocalFiles(string $restoredFiles): void
    {
        $target = (string) config('desktop.local_files_path');
        $safetyCopy = $target.'.before-restore-'.now()->format('Ymd-His');
        if (is_dir($target) && ! rename($target, $safetyCopy)) {
            throw new RuntimeException('No fue posible preservar los archivos locales actuales.');
        }
        if (! rename($restoredFiles, $target)) {
            if (is_dir($safetyCopy)) {
                @rename($safetyCopy, $target);
            }
            throw new RuntimeException('No fue posible activar los archivos restaurados.');
        }
    }

    private function deleteDirectory(string $directory): void
    {
        if (! is_dir($directory)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $entry) {
            $entry->isDir() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
        }
        @rmdir($directory);
    }

    private function assertAvailable(?string $recoveryKey = null): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            throw new RuntimeException('Los respaldos de escritorio solo están disponibles con SQLite.');
        }
        if (! class_exists(ZipArchive::class)) {
            throw new RuntimeException('La extensión ZIP de PHP es obligatoria para crear respaldos.');
        }
        if (blank($recoveryKey) && blank(config('desktop.backup_key'))) {
            throw new RuntimeException('DESKTOP_BACKUP_KEY no está configurada.');
        }
    }
}
