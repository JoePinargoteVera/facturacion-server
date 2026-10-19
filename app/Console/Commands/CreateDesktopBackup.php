<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\DesktopBackupService;
use Illuminate\Console\Command;

final class CreateDesktopBackup extends Command
{
    protected $signature = 'desktop:backup {--if-due : Crea el respaldo solamente cuando venció el intervalo configurado}';

    protected $description = 'Crea un respaldo cifrado de la base SQLite y los archivos locales';

    public function handle(DesktopBackupService $backups): int
    {
        $path = $backups->create((bool) $this->option('if-due'));
        $this->components->info($path === null ? 'El respaldo vigente todavía es reciente.' : "Respaldo creado: {$path}");

        return self::SUCCESS;
    }
}
