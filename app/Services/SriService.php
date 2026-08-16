<?php

namespace App\Services;

use App\Models\Document;
use App\Models\Partner;
use App\Models\Sequence;
use App\Models\SriLog;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use RuntimeException;
use SoapClient;
use Throwable;

class SriService
{
    public function __construct(
        private XmlSigner $xmlSigner,
        private CompanyCertificateService $companyCertificateService,
        private InvoiceService $invoiceService
    ) {
    }

    public function process(Document $doc): Document
    {
        $doc = $doc->fresh(['company', 'partner', 'items.tax', 'items.product']) ?? $doc->load(['company', 'partner', 'items.tax', 'items.product']);

        try {
            $xml = $this->generateXml($doc);
            $this->logStep($doc, 'xml_generated', $xml, null, 'OK');

            // dd($doc, $xml);
            $signedXml = $this->signXml($doc, $xml);
            $this->logStep($doc, 'xml_signed', null, $signedXml, 'OK');

            // file_put_contents(storage_path('app/signed4.xml'), $signedXml);
            $receptionRaw = $this->send($signedXml);
            $reception = $this->parseReceptionResponse($receptionRaw);
            $this->logStep($doc, 'sri_reception', ['signed_xml_sent' => true], $reception['raw'], $reception['estado']);

            if ($reception['estado'] !== 'RECIBIDA') {
                $doc->forceFill([
                    'sri_status' => 'rejected',
                    'status' => 'rejected',
                    'sri_response' => $reception['raw'],
                ])->save();

                return $doc->refresh();
            }

            $authorization = $this->authorizeUntilResolved((string) $doc->access_key);
            $this->logStep($doc, 'sri_authorization', ['access_key' => (string) $doc->access_key], $authorization['raw'], $authorization['estado']);

            $this->handleAuthorizationResult($doc, $authorization);

            return $doc->refresh();
        } catch (Throwable $e) {
            $doc->forceFill([
                'sri_status' => 'error',
                'sri_response' => [
                    'message' => $e->getMessage(),
                ],
            ])->save();

            $this->logStep($doc, 'sri_error', null, ['message' => $e->getMessage()], 'ERROR');
            throw $e;
        }
    }

    public function generateXml(Document $doc): string
    {
        $doc->loadMissing(['company', 'partner', 'items.tax', 'items.product']);

        if (!$doc->company) {
            throw new RuntimeException('La factura no tiene compania asociada para generar XML.');
        }

        if (!$doc->partner) {
            throw new RuntimeException('La factura no tiene cliente asociado para generar XML.');
        }

        if ($doc->items->isEmpty()) {
            throw new RuntimeException('La factura no tiene items para generar XML.');
        }

        $sequence = $this->resolveSequence($doc);
        $establishment = str_pad((string) ($doc->establishment ?: ($sequence?->establishment ?? '001')), 3, '0', STR_PAD_LEFT);
        $emissionPoint = str_pad((string) ($doc->emission_point ?: ($sequence?->emission_point ?? '001')), 3, '0', STR_PAD_LEFT);

        $buyerData = $this->resolveBuyerData($doc->partner);
        $preparedItems = $this->prepareItemsForXml($doc);
        // dd($doc, $buyerData, $preparedItems);

        return view('xml.invoice', [
            'doc' => $doc,
            'environmentCode' => $this->resolveEnvironmentCode((string) $doc->company->environment),
            'establishment' => $establishment,
            'emissionPoint' => $emissionPoint,
            'buyerIdentificationType' => $buyerData['type'],
            'buyerIdentification' => $buyerData['identification'],
            'buyerName' => $buyerData['name'],
            'obligadoContabilidad' => strtoupper((string) config('services.sri.obligado_contabilidad', 'NO')),
            'paymentCode' => (string) config('services.sri.default_payment_code', '01'),
            'totalDiscount' => $preparedItems['totalDiscount'],
            'details' => $preparedItems['details'],
            'taxTotals' => $preparedItems['taxTotals'],
        ])->render();
    }

    public function signXml(Document $doc, string $xml): string
    {
        $signerMaterial = $this->companyCertificateService->resolveSignerMaterialForCompany((string) $doc->company_id);
        return $this->xmlSigner->sign($xml, $signerMaterial);
    }

    public function send(string $xml): mixed
    {
        $wsdlRecepcion = (string) config('services.sri.wsdl_recepcion');
        if ($wsdlRecepcion === '') {
            throw new RuntimeException('No se ha configurado services.sri.wsdl_recepcion.');
        }

        $client = $this->buildSoapClient($wsdlRecepcion);

        // dd(base64_encode($xml));
        return $client->validarComprobante([
            'xml' => $xml,
        ]);
    }

    public function authorize(string $accessKey): mixed
    {
        $wsdlAutorizacion = (string) config('services.sri.wsdl_autorizacion');
        if ($wsdlAutorizacion === '') {
            throw new RuntimeException('No se ha configurado services.sri.wsdl_autorizacion.');
        }

        $client = $this->buildSoapClient($wsdlAutorizacion);

        return $client->autorizacionComprobante([
            'claveAccesoComprobante' => $accessKey,
        ]);
    }

    private function authorizeUntilResolved(string $accessKey): array
    {
        $attempts = max(1, (int) config('services.sri.authorization_attempts', 5));
        $waitMs = max(0, (int) config('services.sri.authorization_wait_ms', 1500));

        $last = [
            'estado' => 'PENDIENTE',
            'authorization' => null,
            'raw' => [],
        ];

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            $raw = $this->authorize($accessKey);
            $parsed = $this->parseAuthorizationResponse($raw);
            $last = $parsed;

            if (in_array($parsed['estado'], ['AUTORIZADO', 'NO AUTORIZADO'], true)) {
                return $parsed;
            }

            if ($attempt < $attempts && $waitMs > 0) {
                usleep($waitMs * 1000);
            }
        }

        return $last;
    }

    private function handleAuthorizationResult(Document $doc, array $authorization): void
    {
        if ($authorization['estado'] === 'AUTORIZADO') {
            $authorizationDate = $this->parseAuthorizationDate($authorization['authorization']);

            $doc->forceFill([
                'sri_status' => 'authorized',
                'status' => 'authorized',
                'sri_response' => $authorization['raw'],
                'sri_authorization_date' => $authorizationDate ?? now(),
            ])->save();

            $this->invoiceService->syncAuthorizedInvoiceSequence($doc);

            return;
        }

        if ($authorization['estado'] === 'PENDIENTE') {
            $doc->forceFill([
                'sri_status' => 'pending',
                'status' => 'issued',
                'sri_response' => $authorization['raw'],
            ])->save();

            return;
        }

        $doc->forceFill([
            'sri_status' => 'rejected',
            'status' => 'rejected',
            'sri_response' => $authorization['raw'],
        ])->save();
    }

    private function parseReceptionResponse(mixed $response): array
    {
        $payload = $this->toArray($response);

        $estado = strtoupper((string) (
            data_get($payload, 'RespuestaRecepcionComprobante.estado')
            ?? data_get($payload, 'estado')
            ?? ''
        ));

        if ($estado === '') {
            $estado = 'SIN_ESTADO';
        }

        return [
            'estado' => $estado,
            'raw' => $payload,
        ];
    }

    private function parseAuthorizationResponse(mixed $response): array
    {
        $payload = $this->toArray($response);

        $authNode = data_get($payload, 'RespuestaAutorizacionComprobante.autorizaciones.autorizacion');
        if ($authNode === null) {
            $authNode = data_get($payload, 'autorizaciones.autorizacion');
        }
        if ($authNode === null) {
            $authNode = data_get($payload, 'autorizacion');
        }

        $authorizations = $this->normalizeList($authNode);
        if ($authorizations === []) {
            return [
                'estado' => 'PENDIENTE',
                'authorization' => null,
                'raw' => $payload,
            ];
        }

        $firstAuthorization = $this->toArray($authorizations[0]);
        $authorized = null;

        foreach ($authorizations as $authorization) {
            $entry = $this->toArray($authorization);
            $state = strtoupper((string) data_get($entry, 'estado', ''));

            if ($state === 'AUTORIZADO') {
                $authorized = $entry;
                break;
            }
        }

        if ($authorized !== null) {
            return [
                'estado' => 'AUTORIZADO',
                'authorization' => $authorized,
                'raw' => $payload,
            ];
        }

        $state = strtoupper((string) data_get($firstAuthorization, 'estado', ''));
        if ($state === '') {
            $state = 'PENDIENTE';
        }

        return [
            'estado' => $state,
            'authorization' => $firstAuthorization,
            'raw' => $payload,
        ];
    }

    private function parseAuthorizationDate(mixed $authorization): ?Carbon
    {
        if (!is_array($authorization)) {
            return null;
        }

        $rawDate = data_get($authorization, 'fechaAutorizacion')
            ?? data_get($authorization, 'fechaautorizacion');

        if (!is_string($rawDate) || trim($rawDate) === '') {
            return null;
        }

        try {
            return Carbon::parse($rawDate);
        } catch (Throwable) {
            try {
                return Carbon::createFromFormat('d/m/Y H:i:s', $rawDate);
            } catch (Throwable) {
                return null;
            }
        }
    }

    private function resolveSequence(Document $doc): ?Sequence
    {
        return Sequence::query()
            ->where('company_id', $doc->company_id)
            ->where('document_type', 'invoice')
            ->where('active', true)
            ->first();
    }

    private function resolveBuyerData(Partner $partner): array
    {
        $identification = preg_replace('/\s+/', '', (string) ($partner->identification ?? ''));
        $typeHint = strtolower((string) ($partner->identification_type ?? ''));

        if ($identification === '') {
            return [
                'type' => '07',
                'identification' => '9999999999999',
                'name' => 'CONSUMIDOR FINAL',
            ];
        }

        $map = [
            'ruc' => '04',
            'ci' => '05',
            'cedula' => '05',
            'dni' => '05',
            'passport' => '06',
            'pasaporte' => '06',
            'consumidor_final' => '07',
            'consumidor final' => '07',
            'exterior' => '08',
            'placa' => '09',
        ];

        $code = $map[$typeHint] ?? null;

        if ($code === null) {
            if (preg_match('/^\d{13}$/', $identification) === 1) {
                $code = '04';
            } elseif (preg_match('/^\d{10}$/', $identification) === 1) {
                $code = '05';
            } else {
                $code = '05';
            }
        }

        return [
            'type' => $code,
            'identification' => $identification,
            'name' => (string) ($partner->name ?: 'CONSUMIDOR FINAL'),
        ];
    }

    private function prepareItemsForXml(Document $doc): array
    {
        $details = [];
        $taxTotals = [];
        $totalDiscount = 0.0;

        foreach ($doc->items as $index => $item) {
            $rate = $item->tax ? round((float) $item->tax->percentage, 2) : 12.0;
            $subtotal = round((float) $item->subtotal, 2);
            $discount = round((float) ($item->discount ?? 0), 2);
            $taxValue = round($subtotal * ($rate / 100), 2);

            $codigoPorcentaje = $this->mapIvaPercentageCode($rate);
            $taxGroupKey = '2-' . $codigoPorcentaje;

            if (!isset($taxTotals[$taxGroupKey])) {
                $taxTotals[$taxGroupKey] = [
                    'codigo' => '2',
                    'codigoPorcentaje' => $codigoPorcentaje,
                    'tarifa' => $rate,
                    'baseImponible' => 0.0,
                    'valor' => 0.0,
                ];
            }

            $taxTotals[$taxGroupKey]['baseImponible'] = round($taxTotals[$taxGroupKey]['baseImponible'] + $subtotal, 2);
            $taxTotals[$taxGroupKey]['valor'] = round($taxTotals[$taxGroupKey]['valor'] + $taxValue, 2);

            $totalDiscount += $discount;

            $details[] = [
                'codigoPrincipal' => (string) ($item->product?->sku ?: ('ITEM' . str_pad((string) ($index + 1), 3, '0', STR_PAD_LEFT))),
                'descripcion' => (string) $item->description,
                'cantidad' => round((float) $item->quantity, 2),
                'precioUnitario' => round((float) $item->unit_price, 2),
                'descuento' => $discount,
                'precioTotalSinImpuesto' => $subtotal,
                'impuesto' => [
                    'codigo' => '2',
                    'codigoPorcentaje' => $codigoPorcentaje,
                    'tarifa' => $rate,
                    'baseImponible' => $subtotal,
                    'valor' => $taxValue,
                ],
            ];
        }

        return [
            'details' => $details,
            'taxTotals' => array_values($taxTotals),
            'totalDiscount' => round($totalDiscount, 2),
        ];
    }

    private function mapIvaPercentageCode(float $percentage): string
    {
        return match ((string) $percentage) {
            '0', '0.0', '0.00' => '0',
            '12', '12.0', '12.00' => '2',
            '14', '14.0', '14.00' => '3',
            '15', '15.0', '15.00' => '4',
            default => '0',
        };
    }

    private function resolveEnvironmentCode(string $environment): string
    {
        return strtolower($environment) === 'prod' ? '2' : '1';
    }

    private function logStep(Document $doc, string $step, mixed $request, mixed $response, string $status): void
    {
        SriLog::create([
            'id' => (string) Str::uuid(),
            'document_id' => $doc->id,
            'step' => $step,
            'request' => $this->toLogText($request),
            'response' => $this->toLogText($response),
            'status' => $status,
        ]);
    }

    private function toLogText(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (is_string($value)) {
            return $value;
        }

        $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return is_string($encoded) ? $encoded : null;
    }

    private function toArray(mixed $value): array
    {
        if (is_array($value)) {
            return $value;
        }

        if (is_object($value)) {
            $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (is_string($encoded)) {
                $decoded = json_decode($encoded, true);
                if (is_array($decoded)) {
                    return $decoded;
                }
            }
        }

        return [];
    }

    private function normalizeList(mixed $value): array
    {
        if ($value === null) {
            return [];
        }

        if (!is_array($value)) {
            return [$value];
        }

        if ($value === []) {
            return [];
        }

        $keys = array_keys($value);
        $isList = $keys === range(0, count($value) - 1);

        return $isList ? $value : [$value];
    }

    private function buildSoapClient(string $wsdl): SoapClient
    {
        return new SoapClient($wsdl, [
            'exceptions' => true,
            'trace' => false,
            'cache_wsdl' => WSDL_CACHE_MEMORY,
            'connection_timeout' => (int) config('services.sri.soap_connection_timeout', 15),
        ]);
    }

    public function generatePdf(Document $doc): void
    {
        // Implementacion pendiente si se requiere RIDE/PDF.
    }
}
