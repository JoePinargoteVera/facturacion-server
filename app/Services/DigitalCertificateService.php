<?php

namespace App\Services;

use App\Contracts\DigitalCertificateStorage;
use App\Models\DigitalCertificate;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

final class DigitalCertificateService
{
    public function __construct(private readonly DigitalCertificateStorage $storage) {}

    public function activeForCompany(string $companyId): DigitalCertificate
    {
        $certificate = $this->findActiveForCompany($companyId);

        if (! $certificate) {
            throw new RuntimeException("No hay un certificado digital activo para la compania {$companyId}.");
        }

        if ($certificate->expires_at && $certificate->expires_at->isPast()) {
            throw new RuntimeException('El certificado digital activo esta expirado.');
        }

        return $certificate;
    }

    public function findActiveForCompany(string $companyId): ?DigitalCertificate
    {
        $query = DigitalCertificate::query()->where('company_id', $companyId);

        if (Schema::hasColumn('digital_certificates', 'is_active')) {
            $query->where('is_active', true);
        } elseif (Schema::hasColumn('digital_certificates', 'active')) {
            $query->where('active', true);
        }

        $certificate = $query
            ->orderByDesc('updated_at')
            ->orderByDesc('created_at')
            ->first();

        return $certificate;
    }

    public function contents(DigitalCertificate $certificate): string
    {
        if ($certificate->storage_file_id) {
            return $this->storage->get((string) $certificate->storage_file_id);
        }

        if (is_string($certificate->file) && $certificate->file !== '') {
            return $certificate->file;
        }

        if (is_resource($certificate->file)) {
            $contents = stream_get_contents($certificate->file);
            if (is_string($contents) && $contents !== '') {
                return $contents;
            }
        }

        throw new RuntimeException('El certificado digital no contiene archivo almacenado.');
    }
}