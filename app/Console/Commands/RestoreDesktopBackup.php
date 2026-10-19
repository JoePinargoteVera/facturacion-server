<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\DesktopBackupService;
use Illuminate\Console\Command;

final class RestoreDesktopBackup extends Command
{
    protected $signature = 'desktop:restore {archive : Ruta del archivo .fbackup} {--key= : Clave de recuperación} {--force : Confirma que la aplicación está cerrada}';

    protected $description = 'Restaura una base SQLite y sus archivos desde un respaldo de escritorio';

    public function handle(DesktopBackupService $backups): int
    {
        if (! $this->option('force')) {
            $this->components->error('Cierra la aplicación y vuelve a ejecutar con --force.');

            return self::FAILURE;
        }

        $backups->restore((string) $this->argument('archive'), $this->option('key') ?: null);
        $this->components->info('Respaldo restaurado. Reinicia la aplicación.');

        return self::SUCCESS;
    }
}
