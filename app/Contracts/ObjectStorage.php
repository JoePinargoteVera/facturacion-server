<?php

declare(strict_types=1);

namespace App\Contracts;

interface ObjectStorage
{
    public function driver(): string;

    public function put(string $area, string $path, string $contents, string $contentType): string;

    public function get(string $area, string $path): string;

    public function delete(string $area, string $path): void;

    public function publicUrl(string $area, string $path): string;
}
