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

        $scheme = strtolower((string) parse_url($baseUrl, PHP_URL_SCHEME));
        $host = strtolower((string) parse_url($baseUrl, PHP_URL_HOST));
        $usesRailwayPrivateHttp = $scheme === 'http'
            && str_ends_with($host, '.railway.internal');

        if (app()->isProduction() && $scheme !== 'https' && ! $usesRailwayPrivateHttp) {
            throw new RuntimeException(
                'El microservicio de firma debe usar HTTPS en produccion, excepto HTTP dentro de *.railway.internal.'
            );
        }

        if (app()->isProduction() && $scheme === 'https' && ! extension_loaded('curl')) {
            throw new RuntimeException('La extension PHP cURL es obligatoria en produccion para exigir TLS 1.2 o superior al firmador.');
        }

        $timeout = (int) config('services.xml_signer.timeout', 20);
        $connectTimeout = (int) config('services.xml_signer.connect_timeout', 5);
        $retries = max(0, (int) config('services.xml_signer.retries', 2));
        $retrySleepMs = max(0, (int) config('services.xml_signer.retry_sleep_ms', 300));
        $token = trim((string) config('services.xml_signer.token', ''));
        $caCertificate = trim((string) config('services.xml_signer.ca_certificate', ''));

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

            if (parse_url($baseUrl, PHP_URL_SCHEME) === 'https' && extension_loaded('curl')) {
                $request = $request->withOptions([
                    'verify' => $caCertificate !== '' ? $caCertificate : true,
                    'curl' => [
                        CURLOPT_SSLVERSION => CURL_SSLVERSION_TLSv1_2,
                        CURLOPT_SSL_VERIFYPEER => true,
                        CURLOPT_SSL_VERIFYHOST => 2,
                    ],
                ]);
            }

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
