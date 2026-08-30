<?php

namespace App\Services;

use App\Models\DigitalCertificate;
use App\Services\Signer\SignerMaterialPayload;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

class CompanyCertificateService
{
    public function resolveSignerMaterialForCompany(string $companyId): SignerMaterialPayload
    {
        $query = DigitalCertificate::query()
            ->where('company_id', $companyId);

        if (Schema::hasColumn('digital_certificates', 'is_active')) {
            $query->where('is_active', true);
        } elseif (Schema::hasColumn('digital_certificates', 'active')) {
            $query->where('active', true);
        }

        $certificate = $query
            ->orderByDesc('updated_at')
            ->orderByDesc('created_at')
            ->first();

        if (! $certificate) {
            $configuredMaterial = $this->resolveConfiguredSignerMaterial();
            if ($configuredMaterial !== null) {
                return $configuredMaterial;
            }

            throw new RuntimeException("No hay un certificado digital activo para la compania {$companyId}.");
        }

        if ($certificate->expires_at && $certificate->expires_at->isPast()) {
            throw new RuntimeException('El certificado digital activo esta expirado.');
        }

        $keystorePassword = $this->decrypt($certificate->password_encrypted, 'clave del certificado');
        $keyPassword = $certificate->key_password_encrypted
            ? $this->decrypt($certificate->key_password_encrypted, 'clave de llave privada')
            : null;

        $binaryFile = $this->resolveBinaryFile($certificate->file);

        return new SignerMaterialPayload(
            keystoreBase64: base64_encode($binaryFile),
            keystorePassword: $keystorePassword,
            keyPassword: $keyPassword ?: $keystorePassword,
            alias: $certificate->alias,
            keystoreType: $certificate->keystore_type ?: 'pkcs12',
            fullChain: (bool) $certificate->full_chain
        );
    }

    private function resolveConfiguredSignerMaterial(): ?SignerMaterialPayload
    {
        $path = trim((string) config('services.xml_signer.keystore_path', ''));
        $password = (string) config('services.xml_signer.keystore_password', '');

        if ($path === '' && $password === '') {
            return null;
        }

        if ($path === '') {
            throw new RuntimeException('XML_SIGNER_KEYSTORE_PATH es obligatorio cuando se configura certificado por archivo.');
        }

        if ($password === '') {
            throw new RuntimeException('XML_SIGNER_KEYSTORE_PASSWORD es obligatorio cuando se configura certificado por archivo.');
        }

        $binaryFile = $this->readConfiguredKeystore($path);
        $keyPassword = (string) config('services.xml_signer.key_password', '');
        $alias = trim((string) config('services.xml_signer.keystore_alias', ''));
        $keystoreType = trim((string) config('services.xml_signer.keystore_type', 'pkcs12'));

        return new SignerMaterialPayload(
            keystoreBase64: base64_encode($binaryFile),
            keystorePassword: $password,
            keyPassword: $keyPassword !== '' ? $keyPassword : $password,
            alias: $alias !== '' ? $alias : null,
            keystoreType: $keystoreType !== '' ? $keystoreType : 'pkcs12',
            fullChain: (bool) config('services.xml_signer.full_chain', true)
        );
    }

    private function readConfiguredKeystore(string $path): string
    {
        $resolvedPath = $this->resolveConfiguredKeystorePath($path);

        if (! is_file($resolvedPath) || ! is_readable($resolvedPath)) {
            throw new RuntimeException("No se puede leer el certificado digital configurado en {$path}.");
        }

        $contents = file_get_contents($resolvedPath);
        if (! is_string($contents) || $contents === '') {
            throw new RuntimeException('El certificado digital configurado por archivo esta vacio.');
        }

        return $contents;
    }

    private function resolveConfiguredKeystorePath(string $path): string
    {
        if ($this->isAbsolutePath($path)) {
            return $path;
        }

        return base_path($path);
    }

    private function isAbsolutePath(string $path): bool
    {
        return str_starts_with($path, '/')
            || preg_match('/^[A-Za-z]:[\\\\\\/]/', $path) === 1
            || str_starts_with($path, '\\\\');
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

    private function resolveBinaryFile(mixed $value): string
    {
        if (is_string($value) && $value !== '') {
            return $value;
        }

        if (is_resource($value)) {
            $contents = stream_get_contents($value);
            if (is_string($contents) && $contents !== '') {
                return $contents;
            }
        }

        throw new RuntimeException('El certificado digital activo no contiene archivo binario.');
    }
}
