<?php

namespace App\Services;

use App\Services\Signer\SignerMaterialCryptoService;
use App\Services\Signer\SignerMaterialPayload;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

class XmlSigner
{
    public function __construct(
        private SignerMaterialCryptoService $signerMaterialCryptoService
    ) {}

    public function sign(string $xml, ?SignerMaterialPayload $signerMaterial = null): string
    {
        if (trim($xml) === '') {
            throw new InvalidArgumentException('El XML a firmar no puede estar vacio.');
        }

        $baseUrl = rtrim((string) config('services.xml_signer.url'), '/');
        if ($baseUrl === '') {
            throw new RuntimeException('No se ha configurado services.xml_signer.url.');
        }

        $timeout = (int) config('services.xml_signer.timeout', 20);
        $connectTimeout = (int) config('services.xml_signer.connect_timeout', 5);
        $retries = max(0, (int) config('services.xml_signer.retries', 2));
        $retrySleepMs = max(0, (int) config('services.xml_signer.retry_sleep_ms', 300));
        $token = trim((string) config('services.xml_signer.token', ''));

        if ($token === '') {
            throw new RuntimeException('XML_SIGNER_TOKEN es obligatorio para invocar el microservicio de firma.');
        }

        $payload = [
            'xml' => $xml,
        ];

        if ($signerMaterial !== null) {
            $payload['signerMaterial'] = $this->signerMaterialCryptoService->toRequestPayload($signerMaterial);
        }

        try {
            $request = Http::baseUrl($baseUrl)
                ->acceptJson()
                ->asJson()
                ->timeout($timeout)
                ->connectTimeout($connectTimeout)
                ->retry($retries, $retrySleepMs);

            $request = $request->withToken($token);
            $response = $request->post('/api/sign', $payload);

            // return $response;
        } catch (Throwable $e) {
            // dd($response->body());
            throw new RuntimeException('No se pudo conectar con el microservicio de firma.'.$e->getMessage());
        }

        // dd($response->json());

        if ($response->failed()) {
            $message = $response->json('message') ?? $response->body();
            throw new RuntimeException(sprintf(
                'El microservicio de firma devolvio error HTTP %d: %s',
                $response->status(),
                trim((string) $message)
            ));
        }

        $signedXml = $response->json('signedXml');

        if (is_string($signedXml) && trim($signedXml) !== '') {
            return $signedXml;
        }

        $fallbackBody = trim((string) $response->body());
        if ($fallbackBody !== '' && str_starts_with($fallbackBody, '<')) {
            return $fallbackBody;
        }

        throw new RuntimeException("El microservicio de firma no devolvio el campo 'signedXml'.");
    }
}
