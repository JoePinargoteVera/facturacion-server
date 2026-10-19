<?php

declare(strict_types=1);

namespace App\Services\Storage;

use App\Contracts\ObjectStorage;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

final class RailwayObjectStorage implements ObjectStorage
{
    private const IMAGE_URL_TTL_DAYS = 7;

    public function driver(): string
    {
        // Private attachments still use the local disk; Railway stores images only.
        return 'local';
    }

    public function put(string $area, string $path, string $contents, string $contentType): string
    {
        $disk = Storage::disk($this->disk($area));
        $options = $area === 'public_images' ? ['ContentType' => $contentType] : [];

        if (! $disk->put($path, $contents, $options)) {
            throw new RuntimeException('No se pudo almacenar el archivo.');
        }

        return $path;
    }

    public function get(string $area, string $path): string
    {
        $disk = Storage::disk($this->disk($area));
        if (! $disk->exists($path)) {
            throw new RuntimeException('El archivo solicitado no existe.');
        }

        return $disk->get($path);
    }

    public function delete(string $area, string $path): void
    {
        Storage::disk($this->disk($area))->delete($path);
    }

    public function publicUrl(string $area, string $path): string
    {
        if ($area !== 'public_images') {
            throw new RuntimeException('El área indicada no admite URLs públicas.');
        }

        return Storage::disk('railway_imagenes')->temporaryUrl(
            $path,
            now()->addDays(self::IMAGE_URL_TTL_DAYS),
        );
    }

    private function disk(string $area): string
    {
        return match ($area) {
            'public_images' => 'railway_imagenes',
            'private_files' => 'local',
            default => throw new RuntimeException("El área de almacenamiento {$area} no está soportada."),
        };
    }
}
