<?php

namespace App\Actions\Billing;

use App\Models\DigitalCertificate;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class RegisterDigitalCertificateAction
{
    public function execute(array $data): DigitalCertificate
    {
        $binaryCertificate = $this->decodeCertificateBase64($data['certificate_base64']);
        $password = (string) $data['password'];
        $parsed = $this->parsePkcs12($binaryCertificate, $password);
        $expiresAt = $this->resolveExpiryDate($data, $parsed);
        $isActive = $data['is_active'] ?? true;

        return DB::transaction(function () use ($data, $binaryCertificate, $password, $expiresAt, $isActive) {
            if ($isActive) {
                DigitalCertificate::query()
                    ->where('company_id', $data['company_id'])
                    ->update(['is_active' => false]);
            }

            return DigitalCertificate::query()->create([
                'id' => (string) Str::uuid(),
                'company_id' => $data['company_id'],
                'file' => $binaryCertificate,
                'password_encrypted' => Crypt::encryptString($password),
                'key_password_encrypted' => isset($data['key_password']) && $data['key_password'] !== ''
                    ? Crypt::encryptString((string) $data['key_password'])
                    : null,
                'alias' => $data['alias'] ?? null,
                'keystore_type' => $data['keystore_type'] ?? 'pkcs12',
                'full_chain' => $data['full_chain'] ?? true,
                'is_active' => $isActive,
                'expires_at' => $expiresAt->toDateString(),
            ]);
        });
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
        $readResult = openssl_pkcs12_read($binaryCertificate, $certStore, $password);
        if (! $readResult || ! is_array($certStore) || ! isset($certStore['cert'])) {
            throw new RuntimeException('No se pudo leer el certificado PKCS12. Verifica archivo y clave.');
        }

        $x509Info = openssl_x509_parse($certStore['cert']);
        if ($x509Info === false || ! is_array($x509Info)) {
            throw new RuntimeException('No se pudo parsear el certificado X509.');
        }

        return $x509Info;
    }

    private function resolveExpiryDate(array $data, array $x509Info): Carbon
    {
        if (! empty($data['expires_at'])) {
            return Carbon::parse($data['expires_at']);
        }

        $validTo = $x509Info['validTo_time_t'] ?? null;
        if (! is_int($validTo)) {
            throw new RuntimeException('No fue posible determinar fecha de expiracion del certificado.');
        }

        return Carbon::createFromTimestamp($validTo);
    }
}
