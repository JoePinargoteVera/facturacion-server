<?php

namespace App\Services;

use App\Models\DigitalCertificate;
use App\Services\Signer\SignerMaterialPayload;
use Illuminate\Support\Facades\Crypt;
use RuntimeException;
use Throwable;

class CompanyCertificateService
{
    public function resolveSignerMaterialForCompany(string $companyId): SignerMaterialPayload
    {
        $certificate = DigitalCertificate::query()
            ->where('company_id', $companyId)
            ->where('is_active', true)
            ->orderByDesc('updated_at')
            ->orderByDesc('created_at')
            ->first();

        if (!$certificate) {
            throw new RuntimeException("No hay un certificado digital activo para la compania {$companyId}.");
        }

        if ($certificate->expires_at && $certificate->expires_at->isPast()) {
            throw new RuntimeException('El certificado digital activo esta expirado.');
        }

        $keystorePassword = $this->decrypt($certificate->password_encrypted, 'clave del certificado');
        $keyPassword = $certificate->key_password_encrypted
            ? $this->decrypt($certificate->key_password_encrypted, 'clave de llave privada')
            : null;

        /** @var string $binaryFile */
        $binaryFile = $certificate->file;
        if ($binaryFile === '') {
            throw new RuntimeException('El certificado digital activo no contiene archivo binario.');
        }

        return new SignerMaterialPayload(
            keystoreBase64: base64_encode($binaryFile),
            keystorePassword: $keystorePassword,
            keyPassword: $keyPassword ?: $keystorePassword,
            alias: $certificate->alias,
            keystoreType: $certificate->keystore_type ?: 'pkcs12',
            fullChain: (bool) $certificate->full_chain
        );
    }

    private function decrypt(string $cipherText, string $label): string
    {
        try {
            $value = Crypt::decryptString($cipherText);
            if ($value === '') {
                throw new RuntimeException("La {$label} desencriptada esta vacia.");
            }
            return $value;
        } catch (Throwable $e) {
            throw new RuntimeException("No se pudo desencriptar la {$label}.", previous: $e);
        }
    }
}
