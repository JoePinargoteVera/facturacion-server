<?php

namespace App\Services\Signer;

use RuntimeException;

class SignerMaterialCryptoService
{
    public function toRequestPayload(SignerMaterialPayload $payload): array
    {
        if (! $this->isEnabled()) {
            throw new RuntimeException(
                'XML_SIGNER_REQUEST_CRYPTO_ENABLED debe permanecer activo para enviar material de firma.'
            );
        }

        $keystoreEncrypted = $this->encrypt($payload->keystoreBase64);
        $keystorePasswordEncrypted = $this->encrypt($payload->keystorePassword);

        $requestPayload = [
            'keystoreBase64Encrypted' => $keystoreEncrypted['cipherTextBase64'],
            'keystoreIvBase64' => $keystoreEncrypted['ivBase64'],
            'keystorePasswordEncrypted' => $keystorePasswordEncrypted['cipherTextBase64'],
            'keystorePasswordIvBase64' => $keystorePasswordEncrypted['ivBase64'],
            'alias' => $payload->alias,
            'keystoreType' => $payload->keystoreType,
            'fullChain' => $payload->fullChain,
        ];

        $effectiveKeyPassword = $payload->keyPassword;
        if (is_string($effectiveKeyPassword) && trim($effectiveKeyPassword) !== '') {
            $keyPasswordEncrypted = $this->encrypt($effectiveKeyPassword);
            $requestPayload['keyPasswordEncrypted'] = $keyPasswordEncrypted['cipherTextBase64'];
            $requestPayload['keyPasswordIvBase64'] = $keyPasswordEncrypted['ivBase64'];
        }

        return $requestPayload;
    }

    private function isEnabled(): bool
    {
        return (bool) config('services.xml_signer.request_crypto_enabled', false);
    }

    private function encrypt(string $plainText): array
    {

        $key = $this->resolveBinaryKey();
        $iv = random_bytes(12);
        $tag = '';

        $cipherRaw = openssl_encrypt(
            $plainText,
            $this->resolveCipherAlgorithm(strlen($key)),
            $key,
            OPENSSL_RAW_DATA,
            $iv,
            $tag
        );

        if (! is_string($cipherRaw)) {
            throw new RuntimeException('No se pudo encriptar el material de firma para el microservicio.');
        }

        return [
            'cipherTextBase64' => base64_encode($cipherRaw.$tag),
            'ivBase64' => base64_encode($iv),
        ];
    }

    private function resolveBinaryKey(): string
    {
        $secretBase64 = trim((string) config('services.xml_signer.request_crypto_secret_base64', ''));
        if ($secretBase64 === '') {
            throw new RuntimeException(
                'XML_SIGNER_REQUEST_CRYPTO_SECRET_BASE64 es obligatorio cuando XML_SIGNER_REQUEST_CRYPTO_ENABLED=true.'
            );
        }

        $binaryKey = base64_decode($secretBase64, true);
        if (! is_string($binaryKey)) {
            throw new RuntimeException('XML_SIGNER_REQUEST_CRYPTO_SECRET_BASE64 no es Base64 valido.');
        }

        $length = strlen($binaryKey);
        if (! in_array($length, [16, 24, 32], true)) {
            throw new RuntimeException(
                'La llave AES para request crypto debe tener 16, 24 o 32 bytes (128/192/256 bits).'
            );
        }

        return $binaryKey;
    }

    private function resolveCipherAlgorithm(int $keyLength): string
    {
        return match ($keyLength) {
            16 => 'aes-128-gcm',
            24 => 'aes-192-gcm',
            32 => 'aes-256-gcm',
            default => throw new RuntimeException('Longitud de llave AES no soportada para request crypto.'),
        };
    }
}
