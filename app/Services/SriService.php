<?php

namespace App\Services;

use App\Domain\Billing\DocumentStateMachine;
use App\Domain\Billing\DocumentStatus;
use App\Domain\Billing\FinalConsumerInvoicePolicy;
use App\Domain\Billing\SriPipelineState;
use App\Models\Document;
use App\Models\Partner;
use App\Models\Sequence;
use App\Models\SriLog;
use App\Models\SriProcess;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use DOMDocument;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use SoapClient;
use Throwable;

class SriService
{
    public function __construct(
        private XmlSigner $xmlSigner,
        private CompanyCertificateService $companyCertificateService,
        private InvoiceService $invoiceService,
        private DocumentStateMachine $stateMachine,
        private InvoiceSnapshotService $snapshotService,
        private FinalConsumerInvoicePolicy $finalConsumerPolicy,
        private InvoiceDeliveryService $invoiceDeliveryService,
        private CreditNoteSettlementService $creditNotes,
        private CreditNoteXmlValidator $creditNoteValidator,
        private SriEndpointResolver $endpoints,
    ) {}

    public function process(Document $doc, ?SriProcess $process = null): Document
    {
        $doc = $doc->fresh(['company', 'partner', 'items.tax', 'items.product']) ?? $doc->load(['company', 'partner', 'items.tax', 'items.product']);
        $process ??= SriProcess::query()->firstOrCreate(
            ['document_id' => $doc->id],
            [
                'company_id' => $doc->company_id,
                'state' => SriPipelineState::Processing,
                'stage' => 'starting',
                'attempts' => 1,
                'started_at' => now(),
            ],
        );

        if ($doc->status === DocumentStatus::Authorized->value || $doc->sri_status === 'authorized') {
            $this->creditNotes->applyAuthorized($doc);
            $this->updateProcess($process, SriPipelineState::Authorized, 'completed', true);

            return $doc;
        }

        try {
            if ($process->reception_accepted_at === null) {
                $this->updateProcess($process, SriPipelineState::Processing, 'generating_xml');
                $xml = $this->generateXml($doc);
                $this->logStep($doc, 'xml_generated', ['access_key' => $doc->access_key], null, 'OK');

                $this->updateProcess($process, SriPipelineState::Processing, 'signing_xml');
                $signedXml = $this->signXml($doc, $xml);
                $this->logStep($doc, 'xml_signed', ['access_key' => $doc->access_key], null, 'OK');

                $this->updateProcess($process, SriPipelineState::Processing, 'sending_reception');
                $receptionRaw = $this->send($signedXml);
                $reception = $this->parseReceptionResponse($receptionRaw);
                $this->logStep($doc, 'sri_reception', ['access_key' => $doc->access_key], $reception['raw'], $reception['estado']);

                $registeredKey = false;
                array_walk_recursive($reception['raw'], static function ($value, $key) use (&$registeredKey): void {
                    if ($key === 'identificador' && (string) $value === '43') {
                        $registeredKey = true;
                    }
                });
                if ($reception['estado'] !== 'RECIBIDA' && ! $registeredKey) {
                    $doc->forceFill([
                        'sri_status' => 'rejected',
                        'sri_response' => $reception['raw'],
                    ]);
                    $this->stateMachine->transition($doc, DocumentStatus::Rejected, 'Comprobante rechazado en recepcion SRI.');
                    $this->updateProcess(
                        $process,
                        SriPipelineState::Rejected,
                        'reception_rejected',
                        true,
                        $this->extractSriError($reception['raw']),
                    );

                    return $doc->refresh();
                }

                $process->forceFill([
                    'state' => SriPipelineState::Received,
                    'stage' => 'reception_accepted',
                    'reception_accepted_at' => now(),
                    'last_error' => null,
                ])->save();
            }

            $this->updateProcess($process, SriPipelineState::Processing, 'authorizing');
            $authorization = $this->parseAuthorizationResponse($this->authorize((string) $doc->access_key));
            $this->logStep($doc, 'sri_authorization', ['access_key' => (string) $doc->access_key], $authorization['raw'], $authorization['estado']);

            $this->handleAuthorizationResult($doc, $authorization);

            if ($authorization['estado'] === 'AUTORIZADO') {
                $this->updateProcess($process, SriPipelineState::Authorized, 'completed', true);
            } elseif ($authorization['estado'] === 'PENDIENTE') {
                $process->forceFill([
                    'state' => SriPipelineState::Pending,
                    'stage' => 'authorization_pending',
                    'next_attempt_at' => now()->addSeconds(max(1, (int) config('services.sri.authorization_retry_seconds', 15))),
                ])->save();
            } else {
                $this->updateProcess(
                    $process,
                    SriPipelineState::Rejected,
                    'authorization_rejected',
                    true,
                    $this->extractSriError($authorization['raw']),
                );
            }

            return $doc->refresh();
        } catch (Throwable $e) {
            $doc->forceFill([
                'sri_status' => 'error',
                'sri_response' => [
                    'message' => $e->getMessage(),
                ],
            ])->save();

            $process->forceFill([
                'state' => SriPipelineState::Failed,
                'stage' => 'failed',
                'last_error' => mb_substr($e->getMessage(), 0, 4000),
                'next_attempt_at' => now()->addSeconds(max(1, (int) config('services.sri.retry_seconds', 15))),
            ])->save();

            $this->logStep($doc, 'sri_error', null, ['message' => $e->getMessage()], 'ERROR');
            throw $e;
        }
    }

    private function updateProcess(
        SriProcess $process,
        SriPipelineState $state,
        string $stage,
        bool $finished = false,
        ?string $lastError = null,
    ): void {
        $process->forceFill([
            'state' => $state,
            'stage' => $stage,
            'next_attempt_at' => null,
            'last_error' => $lastError,
            'finished_at' => $finished ? now() : null,
        ])->save();
    }

    private function extractSriError(array $payload): ?string
    {
        $messages = [];

        array_walk_recursive($payload, function (mixed $value, mixed $key) use (&$messages): void {
            if (! is_string($value) || ! in_array($key, ['mensaje', 'informacionAdicional'], true)) {
                return;
            }

            $message = trim($value);
            if ($message !== '') {
                $messages[] = $message;
            }
        });

        $message = implode(' — ', array_values(array_unique($messages)));

        return $message !== '' ? mb_substr($message, 0, 4000) : null;
    }

    public function generateXml(Document $doc): string
    {
        $doc->loadMissing(['company', 'partner', 'paymentMethod', 'items.tax', 'items.product']);
        $doc = $this->snapshotService->forXml($doc);

        if (! $doc->company) {
            throw new RuntimeException('La factura no tiene compania asociada para generar XML.');
        }

        if (! $doc->is_final_consumer && ! $doc->partner) {
            throw new RuntimeException('La factura no tiene cliente asociado para generar XML.');
        }

        if ($doc->items->isEmpty()) {
            throw new RuntimeException('La factura no tiene items para generar XML.');
        }

        $sequence = $this->resolveSequence($doc);
        $establishment = str_pad((string) ($doc->establishment ?: ($sequence?->establishment ?? '001')), 3, '0', STR_PAD_LEFT);
        $emissionPoint = str_pad((string) ($doc->emission_point ?: ($sequence?->emission_point ?? '001')), 3, '0', STR_PAD_LEFT);

        $this->finalConsumerPolicy->assertIssuable($doc);
        $buyerData = $this->resolveBuyerData($doc->partner, (bool) $doc->is_final_consumer);
        $preparedItems = $this->prepareItemsForXml($doc);
        // dd($doc, $buyerData, $preparedItems);

        $xml = view($doc->type === 'credit_note' ? 'xml.credit-note' : 'xml.invoice', [
            'doc' => $doc,
            'environmentCode' => $doc->sriEnvironmentCode() ?? $this->resolveEnvironmentCode((string) $doc->company->environment),
            'establishment' => $establishment,
            'emissionPoint' => $emissionPoint,
            'buyerIdentificationType' => $buyerData['type'],
            'buyerIdentification' => $buyerData['identification'],
            'buyerName' => $buyerData['name'],
            'obligadoContabilidad' => strtoupper((string) config('services.sri.obligado_contabilidad', 'NO')),
            'paymentCode' => (string) ($doc->paymentMethod?->sri_code ?: config('services.sri.default_payment_code', '01')),
            'paymentTermsDays' => (int) ($doc->payment_terms_days ?? 0),
            'totalDiscount' => $preparedItems['totalDiscount'],
            'details' => $preparedItems['details'],
            'taxTotals' => $preparedItems['taxTotals'],
        ])->render();
        if ($doc->type === 'credit_note') {
            $this->creditNoteValidator->validate($xml);
        }

        return $xml;
    }

    public function signXml(Document $doc, string $xml): string
    {
        $certificate = app(DigitalCertificateService::class)->findActiveForCompany((string) $doc->company_id);
        if ($certificate && $doc->certificate_id !== $certificate->id) {
            $doc->forceFill(['certificate_id' => $certificate->id])->save();
        }

        $signerMaterial = $this->companyCertificateService->resolveSignerMaterialForCompany((string) $doc->company_id);

        $signed = $this->xmlSigner->sign($xml, $signerMaterial);
        if ($doc->type === 'credit_note') {
            $this->creditNoteValidator->validate($signed);
        }

        return $signed;
    }

    public function send(string $xml): mixed
    {
        $document = new DOMDocument;
        if (! $document->loadXML($xml, LIBXML_NONET)) {
            throw new RuntimeException('El comprobante a transmitir no contiene XML válido.');
        }
        $environment = trim($document->getElementsByTagName('ambiente')->item(0)?->textContent ?? '');
        $wsdlRecepcion = $this->endpoints->resolve('recepcion', $environment);
        $client = $this->buildSoapClient($wsdlRecepcion);

        // dd(base64_encode($xml));
        return $client->validarComprobante([
            'xml' => $xml,
        ]);
    }

    public function authorize(string $accessKey): mixed
    {
        $wsdlAutorizacion = $this->endpoints->resolve('autorizacion', substr($accessKey, 23, 1));

        $client = $this->buildSoapClient($wsdlAutorizacion);

        return $client->autorizacionComprobante([
            'claveAccesoComprobante' => $accessKey,
        ]);
    }

    private function handleAuthorizationResult(Document $doc, array $authorization): void
    {
        if ($authorization['estado'] === 'AUTORIZADO') {
            $authorizationDate = $this->parseAuthorizationDate($authorization['authorization']);

            DB::transaction(function () use ($doc, $authorization, $authorizationDate): void {
                if ($doc->original_document_id) {
                    Document::query()->whereKey($doc->original_document_id)->lockForUpdate()->firstOrFail();
                }
                $locked = Document::query()->whereKey($doc->id)->lockForUpdate()->firstOrFail();
                if ($locked->status !== DocumentStatus::Authorized->value) {
                    $locked->forceFill([
                        'sri_status' => 'authorized',
                        'sri_response' => $authorization['raw'],
                        'sri_authorization_date' => $authorizationDate ?? now(),
                    ]);
                    $this->stateMachine->transition($locked, DocumentStatus::Authorized, 'Comprobante autorizado por el SRI.');
                }
                $this->creditNotes->applyAuthorized($locked);
                $this->invoiceService->syncAuthorizedInvoiceSequence($locked);
                $this->invoiceDeliveryService->queueAutomatic($locked->refresh());
            }, 3);
            $doc->refresh();

            return;
        }

        if ($authorization['estado'] === 'PENDIENTE') {
            $doc->forceFill([
                'sri_status' => 'pending',
                'sri_response' => $authorization['raw'],
            ])->save();

            return;
        }

        $doc->forceFill([
            'sri_status' => 'rejected',
            'sri_response' => $authorization['raw'],
        ]);
        $this->stateMachine->transition($doc, DocumentStatus::Rejected, 'Comprobante no autorizado por el SRI.');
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
        if (! is_array($authorization)) {
            return null;
        }

        $rawDate = data_get($authorization, 'fechaAutorizacion')
            ?? data_get($authorization, 'fechaautorizacion');

        if (! is_string($rawDate) || trim($rawDate) === '') {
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
            ->where('document_type', $doc->type)
            ->where('active', true)
            ->first();
    }

    private function resolveBuyerData(?Partner $partner, bool $isFinalConsumer): array
    {
        if ($isFinalConsumer) {
            return [
                'type' => '07',
                'identification' => '9999999999999',
                'name' => 'CONSUMIDOR FINAL',
            ];
        }

        if (! $partner) {
            throw new RuntimeException('La factura no tiene cliente asociado para generar XML.');
        }

        $identification = preg_replace('/\s+/', '', (string) ($partner->identification ?? ''));
        $typeHint = strtolower((string) ($partner->identification_type ?? ''));

        if ($identification === '') {
            throw new RuntimeException('El cliente identificado no tiene un número de identificación válido.');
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
        $totalDiscount = BigDecimal::zero()->toScale(2);

        foreach ($doc->items as $index => $item) {
            $rate = BigDecimal::of((string) ($item->tax_rate ?? $item->tax?->percentage ?? 0))
                ->toScale(2, RoundingMode::HalfUp);
            $subtotal = BigDecimal::of((string) $item->subtotal)->toScale(2, RoundingMode::HalfUp);
            $discount = BigDecimal::of((string) ($item->discount ?? 0))->toScale(2, RoundingMode::HalfUp);
            $taxValue = $item->tax_amount !== null
                ? BigDecimal::of((string) $item->tax_amount)->toScale(2, RoundingMode::HalfUp)
                : $subtotal->multipliedBy($rate)->dividedBy('100', 2, RoundingMode::HalfUp);

            $codigoPorcentaje = $this->mapIvaPercentageCode((string) $rate);
            $taxGroupKey = '2-'.$codigoPorcentaje;

            if (! isset($taxTotals[$taxGroupKey])) {
                $taxTotals[$taxGroupKey] = [
                    'codigo' => '2',
                    'codigoPorcentaje' => $codigoPorcentaje,
                    'tarifa' => (string) $rate,
                    'baseImponible' => BigDecimal::zero()->toScale(2),
                    'valor' => BigDecimal::zero()->toScale(2),
                ];
            }

            $taxTotals[$taxGroupKey]['baseImponible'] = $taxTotals[$taxGroupKey]['baseImponible']
                ->plus($subtotal)->toScale(2, RoundingMode::HalfUp);
            $taxTotals[$taxGroupKey]['valor'] = $taxTotals[$taxGroupKey]['valor']
                ->plus($taxValue)->toScale(2, RoundingMode::HalfUp);

            $totalDiscount = $totalDiscount->plus($discount)->toScale(2, RoundingMode::HalfUp);

            $details[] = [
                'codigoPrincipal' => (string) ($item->product?->sku ?: ('ITEM'.str_pad((string) ($index + 1), 3, '0', STR_PAD_LEFT))),
                'descripcion' => (string) $item->description,
                'cantidad' => (string) $item->quantity,
                'precioUnitario' => (string) $item->unit_price,
                'descuento' => (string) $discount,
                'precioTotalSinImpuesto' => (string) $subtotal,
                'impuesto' => [
                    'codigo' => '2',
                    'codigoPorcentaje' => $codigoPorcentaje,
                    'tarifa' => (string) $rate,
                    'baseImponible' => (string) $subtotal,
                    'valor' => (string) $taxValue,
                ],
            ];
        }

        return [
            'details' => $details,
            'taxTotals' => array_values($taxTotals),
            'totalDiscount' => (string) $totalDiscount,
        ];
    }

    private function mapIvaPercentageCode(string $percentage): string
    {
        return match ((string) BigDecimal::of($percentage)->toScale(2, RoundingMode::HalfUp)) {
            '0.00' => '0',
            '12.00' => '2',
            '14.00' => '3',
            '15.00' => '4',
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

        if (! is_array($value)) {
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
        if (app()->isProduction() && parse_url($wsdl, PHP_URL_SCHEME) !== 'https') {
            throw new RuntimeException('Los servicios SOAP del SRI deben usar HTTPS en produccion.');
        }

        $tlsOptions = [
            'verify_peer' => true,
            'verify_peer_name' => true,
        ];

        if (defined('STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT')) {
            $tlsOptions['crypto_method'] = STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT
                | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;
        } else {
            $tlsOptions['crypto_method'] = STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT;
        }

        return new SoapClient($wsdl, [
            'exceptions' => true,
            'trace' => false,
            'cache_wsdl' => WSDL_CACHE_MEMORY,
            'connection_timeout' => (int) config('services.sri.soap_connection_timeout', 15),
            'stream_context' => stream_context_create(['ssl' => $tlsOptions]),
        ]);
    }

    public function generatePdf(Document $doc): void
    {
        // Implementacion pendiente si se requiere RIDE/PDF.
    }
}
