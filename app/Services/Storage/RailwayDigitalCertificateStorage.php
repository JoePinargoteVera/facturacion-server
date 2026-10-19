<?php

declare(strict_types=1);

namespace App\Services\Storage;

use App\Contracts\DigitalCertificateStorage;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

final class RailwayDigitalCertificateStorage implements DigitalCertificateStorage
{
    public function put(string $companyId, string $certificateId, string $contents): string
    {
        $path = "companies/{$companyId}/certificates/{$certificateId}.p12";
        $stored = Storage::disk('railway_certificados')->put($path, $contents, [
            'ContentType' => 'application/x-pkcs12',
        ]);

        if (! $stored) {
            throw new RuntimeException('No se pudo almacenar el certificado digital.');
        }

        return $path;
    }

    public function get(string $fileId): string
    {
        $disk = Storage::disk('railway_certificados');
        if (! $disk->exists($fileId)) {
            throw new RuntimeException('No se encontró el certificado digital almacenado.');
        }

        return $disk->get($fileId);
    }

    public function delete(string $fileId): void
    {
        Storage::disk('railway_certificados')->delete($fileId);
    }
}
