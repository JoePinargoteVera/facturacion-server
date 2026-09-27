<?php

namespace App\Actions\Billing;

use App\Contracts\DigitalCertificateStorage;
use App\Models\DigitalCertificate;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;
use Tymon\JWTAuth\Facades\JWTAuth;

class RegisterDigitalCertificateAction
{
    public function __construct(private readonly DigitalCertificateStorage $storage) {}

    public function execute(array $data): DigitalCertificate
    {
        $binaryCertificate = $this->decodeCertificateBase64($data['certificate_base64']);
        $password = (string) $data['password'];
        $parsed = $this->parsePkcs12($binaryCertificate, $password);
        $expiresAt = $this->resolveExpiryDate($parsed);
        $isActive = $data['is_active'] ?? true;
        $certificateId = (string) Str::uuid();
        $storageFileId = $this->storage->put((string) $data['company_id'], $certificateId, $binaryCertificate);

        try {
            return DB::transaction(function () use ($data, $password, $parsed, $expiresAt, $isActive, $certificateId, $storageFileId): DigitalCertificate {
                if ($isActive) {
                    DigitalCertificate::query()
                        ->where('company_id', $data['company_id'])
                        ->update(['is_active' => false]);
                }

                return DigitalCertificate::query()->create([
                    'id' => $certificateId,
                    'company_id' => $data['company_id'],
                    'storage_file_id' => $storageFileId,
                    'password_encrypted' => Crypt::encryptString($password),
                    'key_password_encrypted' => isset($data['key_password']) && $data['key_password'] !== ''
                        ? Crypt::encryptString((string) $data['key_password'])
                        : null,
                    'alias' => $data['alias'] ?? null,
                    'keystore_type' => 'pkcs12',
                    'full_chain' => $data['full_chain'] ?? true,
                    'is_active' => $isActive,
                    'expires_at' => $expiresAt->toDateString(),
                    'fingerprint' => $this->resolveFingerprint($parsed),
                    'serial_number' => $this->resolveSerialNumber($parsed),
                    'subject' => $parsed['subject'] ?? null,
                    'issuer' => $parsed['issuer'] ?? null,
                    'issued_at' => $this->resolveIssuedAt($parsed),
                    'created_by' => JWTAuth::user()->id,
                ]);
            });
        } catch (Throwable $e) {
            try {
                $this->storage->delete($storageFileId);
            } catch (Throwable $cleanupException) {
                Log::warning('digital_certificate.storage_cleanup_failed', [
                    'company_id' => $data['company_id'],
                    'certificate_id' => $certificateId,
                    'storage_file_id' => $storageFileId,
                    'exception' => $cleanupException::class,
                ]);
            }

            throw $e;
        }
    }

    private function decodeCertificateBase64(string $base64): string
    {
        $decoded = base64_decode($base64, true);
        if ($decoded === false || $decoded === '') {
            throw new RuntimeException('El certificado digital no es Base64 valido.');
        }

        return $decoded;
    }

    private function parsePkcs12(string $binaryCertificate, string $password): array
    {
        $this->configureOpenSslLegacyProvider();
        $readResult = openssl_pkcs12_read($binaryCertificate, $certStore, $password);
        if (! $readResult || ! is_array($certStore) || ! isset($certStore['cert'], $certStore['pkey'])) {
            $opensslError = $this->consumeOpenSslError();
            throw new RuntimeException($opensslError === 'error:0308010C:digital envelope routines::unsupported'
                ? 'El certificado PKCS12 usa un algoritmo legado no habilitado por OpenSSL.'
                : 'No se pudo leer el certificado PKCS12. Verifica archivo y clave.');
        }

        if (! openssl_x509_check_private_key($certStore['cert'], $certStore['pkey'])) {
            throw new RuntimeException('El certificado PKCS12 no contiene una clave privada utilizable.');
        }

        $x509Info = openssl_x509_parse($certStore['cert']);
        if ($x509Info === false || ! is_array($x509Info)) {
            throw new RuntimeException('No se pudo parsear el certificado X509.');
        }

        $x509Info['_certificate_pem'] = $certStore['cert'];

        return $x509Info;
    }

    private function configureOpenSslLegacyProvider(): void
    {
        if (! config('services.xml_signer.openssl_legacy_provider', true)) {
            return;
        }

        $configPath = trim((string) config('services.xml_signer.openssl_conf', ''));
        if ($configPath !== '' && is_file($configPath)) {
            putenv('OPENSSL_CONF='.$configPath);
        }

        $modulesPath = trim((string) config('services.xml_signer.openssl_modules', ''));
        if ($modulesPath !== '' && is_dir($modulesPath)) {
            putenv('OPENSSL_MODULES='.$modulesPath);
        }
    }

    private function consumeOpenSslError(): ?string
    {
        $errors = [];
        while (($error = openssl_error_string()) !== false) {
            $errors[] = $error;
        }

        return $errors[0] ?? null;
    }

    private function resolveFingerprint(array $x509Info): string
    {
        $fingerprint = openssl_x509_fingerprint($x509Info['_certificate_pem'] ?? '', 'sha256');
        if (! is_string($fingerprint) || $fingerprint === '') {
            throw new RuntimeException('No fue posible calcular la huella digital del certificado.');
        }

        return $fingerprint;
    }

    private function resolveSerialNumber(array $x509Info): ?string
    {
        $serial = $x509Info['serialNumberHex'] ?? $x509Info['serialNumber'] ?? null;

        return $serial === null ? null : (string) $serial;
    }

    private function resolveIssuedAt(array $x509Info): ?Carbon
    {
        $validFrom = $x509Info['validFrom_time_t'] ?? null;

        return is_int($validFrom) ? Carbon::createFromTimestamp($validFrom) : null;
    }

    private function resolveExpiryDate(array $x509Info): Carbon
    {
        $validTo = $x509Info['validTo_time_t'] ?? null;
        if (! is_int($validTo)) {
            throw new RuntimeException('No fue posible determinar fecha de expiracion del certificado.');
        }

        return Carbon::createFromTimestamp($validTo);
    }
}
