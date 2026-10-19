<?php

declare(strict_types=1);

namespace App\Services\Storage;

use App\Contracts\ObjectStorage;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

final class LocalObjectStorage implements ObjectStorage
{
    public function driver(): string
    {
        return 'local';
    }

    public function put(string $area, string $path, string $contents, string $contentType): string
    {
        $stored = Storage::disk($this->disk($area))->put($path, $contents);
        if (! $stored) {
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

        return Storage::disk('public')->url($path);
    }

    private function disk(string $area): string
    {
        return $area === 'public_images' ? 'public' : 'local';
    }
}
