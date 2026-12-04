<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Document;
use Carbon\Carbon;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use Throwable;

final readonly class InvoiceRideData
{
    /** @var array<string, string> */
    private const PAYMENT_METHODS = [
        '01' => 'Sin utilización del sistema financiero',
        '15' => 'Compensación de deudas',
        '16' => 'Tarjeta de débito',
        '17' => 'Dinero electrónico',
        '18' => 'Tarjeta prepago',
        '19' => 'Tarjeta de crédito',
        '20' => 'Otros con utilización del sistema financiero',
        '21' => 'Endoso de títulos',
    ];

    public function __construct(
        private InvoiceSnapshotService $snapshotService,
        private Code128Barcode $barcode,
    ) {}

    /** @param array<string, mixed> $authorization
     * @return array<string, mixed>
     */
    public function build(Document $document, array $authorization): array
    {
        $source = $this->snapshotService->forXml($document);
        $xpath = $this->voucherXPath(data_get($authorization, 'comprobante'));
        $company = $source->company;
        $partner = $source->partner;
        $additionalInformation = $this->additionalInformation($xpath);

        $accessKey = $this->value($xpath, $this->path('infoTributaria', 'claveAcceso'))
            ?: trim((string) $source->access_key);
        $establishment = $this->value($xpath, $this->path('infoTributaria', 'estab'))
            ?: str_pad((string) ($source->establishment ?: '001'), 3, '0', STR_PAD_LEFT);
        $emissionPoint = $this->value($xpath, $this->path('infoTributaria', 'ptoEmi'))
            ?: str_pad((string) ($source->emission_point ?: '001'), 3, '0', STR_PAD_LEFT);
        $sequential = $this->value($xpath, $this->path('infoTributaria', 'secuencial'))
            ?: $this->sequential((string) $source->number);

        $authorizationEnvironment = trim((string) data_get($authorization, 'ambiente'));
        $environment = $authorizationEnvironment !== ''
            ? $authorizationEnvironment
            : ($this->value($xpath, $this->path('infoTributaria', 'ambiente')) ?: (string) $company?->environment);
        $authorizationNumber = trim((string) data_get($authorization, 'numeroAutorizacion')) ?: $accessKey;
        $authorizationDate = trim((string) data_get($authorization, 'fechaAutorizacion'));

        $taxes = $this->taxTotals($xpath);
        $details = $this->details($xpath, $source);
        $payments = $this->payments($xpath, $source);
        $currency = $this->value($xpath, $this->path('infoFactura', 'moneda')) ?: (string) ($source->currency ?: 'USD');
        $totalWithoutTaxes = $this->value($xpath, $this->path('infoFactura', 'totalSinImpuestos')) ?: (string) $source->subtotal;
        $discount = $this->value($xpath, $this->path('infoFactura', 'totalDescuento')) ?: (string) ($source->discount_total ?? 0);
        $tip = $this->value($xpath, $this->path('infoFactura', 'propina')) ?: '0.00';
        $total = $this->value($xpath, $this->path('infoFactura', $source->type === 'credit_note' ? 'valorModificacion' : 'importeTotal')) ?: (string) $source->total;

        return [
            'issuer' => [
                'business_name' => $this->value($xpath, $this->path('infoTributaria', 'razonSocial')) ?: (string) ($company?->name ?: 'Empresa emisora'),
                'trade_name' => $this->value($xpath, $this->path('infoTributaria', 'nombreComercial')) ?: (string) ($company?->trade_name ?: ''),
                'ruc' => $this->value($xpath, $this->path('infoTributaria', 'ruc')) ?: (string) ($company?->ruc ?: ''),
                'head_office_address' => $this->value($xpath, $this->path('infoTributaria', 'dirMatriz')) ?: (string) ($company?->address ?: ''),
                'establishment_address' => $this->value($xpath, $this->path('infoFactura', 'dirEstablecimiento')) ?: (string) ($company?->address ?: ''),
                'email' => (string) ($company?->email ?: ''),
                'phone' => (string) ($company?->phone ?: ''),
                'accounting_required' => $this->value($xpath, $this->path('infoFactura', 'obligadoContabilidad')) ?: (string) config('services.sri.obligado_contabilidad', 'NO'),
            ],
            'document' => [
                'type' => $source->type,
                'label' => $source->type === 'credit_note' ? 'NOTA DE CRÉDITO' : 'FACTURA',
                'modified_number' => $this->value($xpath, $this->path('infoFactura', 'numDocModificado')) ?: data_get($source->credit_note_reference, 'number'),
                'modified_issue_date' => $this->value($xpath, $this->path('infoFactura', 'fechaEmisionDocSustento')) ?: data_get($source->credit_note_reference, 'issue_date'),
                'reason' => $this->value($xpath, $this->path('infoFactura', 'motivo')) ?: $source->credit_note_reason,
                'number' => sprintf('%s-%s-%s', $establishment, $emissionPoint, $sequential),
                'authorization_number' => $authorizationNumber,
                'authorization_date' => $this->dateTime($authorizationDate, $source->sri_authorization_date),
                'environment' => $this->environmentLabel($environment),
                'emission' => $this->emissionLabel($this->value($xpath, $this->path('infoTributaria', 'tipoEmision'))),
                'access_key' => $accessKey,
                'barcode' => $this->barcode->svgDataUri($accessKey),
            ],
            'buyer' => [
                'business_name' => $this->value($xpath, $this->path('infoFactura', 'razonSocialComprador'))
                    ?: (string) ($partner?->name ?: ($source->is_final_consumer ? 'CONSUMIDOR FINAL' : '')),
                'identification' => $this->value($xpath, $this->path('infoFactura', 'identificacionComprador'))
                    ?: (string) ($partner?->identification ?: ($source->is_final_consumer ? '9999999999999' : '')),
                'address' => $this->value($xpath, $this->path('infoFactura', 'direccionComprador'))
                    ?: $this->additionalValue($additionalInformation, ['direccion', 'dirección'])
                    ?: (string) ($partner?->address ?: ''),
                'email' => $this->additionalValue($additionalInformation, ['correo', 'correo electronico', 'correo electrónico', 'email'])
                    ?: (string) ($partner?->email ?: ''),
                'phone' => $this->additionalValue($additionalInformation, ['telefono', 'teléfono', 'celular'])
                    ?: (string) ($partner?->phone ?: ''),
                'issue_date' => $this->value($xpath, $this->path('infoFactura', 'fechaEmision'))
                    ?: ($source->issue_date?->format('d/m/Y') ?? ''),
                'currency' => $currency,
            ],
            'details' => $details,
            'additional_information' => $this->displayAdditionalInformation($additionalInformation),
            'payments' => $payments,
            'totals' => [
                'total_without_taxes' => $totalWithoutTaxes,
                'discount' => $discount,
                'taxes' => $taxes,
                'tax_total' => $this->sum(array_column($taxes, 'value'), (string) $source->tax_total),
                'tip' => $tip,
                'total' => $total,
                'currency' => $currency,
            ],
            'generated_from_authorized_xml' => $xpath !== null,
        ];
    }

    private function voucherXPath(mixed $xml): ?DOMXPath
    {
        if (! is_string($xml) || trim($xml) === '') {
            return null;
        }

        $document = new DOMDocument('1.0', 'UTF-8');
        $previous = libxml_use_internal_errors(true);

        try {
            if (! $document->loadXML(trim($xml), LIBXML_NONET | LIBXML_NOBLANKS)) {
                return null;
            }

            return new DOMXPath($document);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    private function path(string $section, string $field): string
    {
        $sectionPath = $section === 'infoFactura'
            ? "local-name()='infoFactura' or local-name()='infoNotaCredito'"
            : "local-name()='{$section}'";

        return sprintf(
            "/*[local-name()='factura' or local-name()='notaCredito']/*[%s]/*[local-name()='%s']",
            $sectionPath,
            $field,
        );
    }

    private function value(?DOMXPath $xpath, string $expression, ?DOMNode $context = null): string
    {
        if ($xpath === null) {
            return '';
        }

        $node = $xpath->query($expression, $context)->item(0);

        return trim((string) $node?->textContent);
    }

    /** @return list<array<string, mixed>> */
    private function details(?DOMXPath $xpath, Document $fallback): array
    {
        if ($xpath === null) {
            return $fallback->items->map(fn ($item): array => [
                'main_code' => (string) ($item->product?->sku ?: ''),
                'auxiliary_code' => '',
                'description' => (string) $item->description,
                'additional_details' => [],
                'quantity' => (string) $item->quantity,
                'unit_price' => (string) $item->unit_price,
                'discount' => (string) $item->discount,
                'subtotal' => (string) $item->subtotal,
                'tax_rate' => (string) ($item->tax_rate ?? $item->tax?->percentage ?? 0),
            ])->values()->all();
        }

        $details = [];
        $nodes = $xpath->query("/*[local-name()='factura' or local-name()='notaCredito']/*[local-name()='detalles']/*[local-name()='detalle']");

        foreach ($nodes as $node) {
            $additionalDetails = [];

            foreach ($xpath->query("./*[local-name()='detallesAdicionales']/*[local-name()='detAdicional']", $node) as $additional) {
                if ($additional instanceof DOMElement) {
                    $additionalDetails[] = [
                        'name' => trim($additional->getAttribute('nombre')),
                        'value' => trim($additional->getAttribute('valor')),
                    ];
                }
            }

            $tax = $xpath->query("./*[local-name()='impuestos']/*[local-name()='impuesto']", $node)->item(0);
            $details[] = [
                'main_code' => $this->value($xpath, "./*[local-name()='codigoPrincipal']", $node)
                    ?: $this->value($xpath, "./*[local-name()='codigoInterno']", $node),
                'auxiliary_code' => $this->value($xpath, "./*[local-name()='codigoAuxiliar' or local-name()='codigoAdicional']", $node),
                'description' => $this->value($xpath, "./*[local-name()='descripcion']", $node),
                'additional_details' => $additionalDetails,
                'quantity' => $this->value($xpath, "./*[local-name()='cantidad']", $node),
                'unit_price' => $this->value($xpath, "./*[local-name()='precioUnitario']", $node),
                'discount' => $this->value($xpath, "./*[local-name()='descuento']", $node),
                'subtotal' => $this->value($xpath, "./*[local-name()='precioTotalSinImpuesto']", $node),
                'tax_rate' => $tax ? $this->value($xpath, "./*[local-name()='tarifa']", $tax) : '0',
            ];
        }

        return $details;
    }

    /** @return list<array{name: string, value: string}> */
    private function additionalInformation(?DOMXPath $xpath): array
    {
        if ($xpath === null) {
            return [];
        }

        $information = [];
        $nodes = $xpath->query("/*[local-name()='factura' or local-name()='notaCredito']/*[local-name()='infoAdicional']/*[local-name()='campoAdicional']");

        foreach ($nodes as $node) {
            if ($node instanceof DOMElement) {
                $information[] = [
                    'name' => trim($node->getAttribute('nombre')) ?: 'Información',
                    'value' => trim($node->textContent),
                ];
            }
        }

        return $information;
    }

    /** @param list<array{name: string, value: string}> $information
     * @param  list<string>  $names
     */
    private function additionalValue(array $information, array $names): string
    {
        $normalizedNames = array_map($this->normalize(...), $names);

        foreach ($information as $field) {
            if (in_array($this->normalize($field['name']), $normalizedNames, true)) {
                return $field['value'];
            }
        }

        return '';
    }

    /** @param list<array{name: string, value: string}> $information
     * @return list<array{name: string, value: string}>
     */
    private function displayAdditionalInformation(array $information): array
    {
        $contactFields = ['correo', 'correo electronico', 'email', 'telefono', 'celular', 'direccion'];

        return array_values(array_filter(
            $information,
            fn (array $field): bool => ! in_array($this->normalize($field['name']), $contactFields, true),
        ));
    }

    /** @return list<array<string, string>> */
    private function taxTotals(?DOMXPath $xpath): array
    {
        if ($xpath === null) {
            return [];
        }

        $totals = [];
        $nodes = $xpath->query("/*[local-name()='factura' or local-name()='notaCredito']/*[local-name()='infoFactura' or local-name()='infoNotaCredito']/*[local-name()='totalConImpuestos']/*[local-name()='totalImpuesto']");

        foreach ($nodes as $node) {
            $code = $this->value($xpath, "./*[local-name()='codigo']", $node);
            $percentageCode = $this->value($xpath, "./*[local-name()='codigoPorcentaje']", $node);
            $rate = $this->value($xpath, "./*[local-name()='tarifa']", $node) ?: $this->taxRate($code, $percentageCode);
            $base = $this->value($xpath, "./*[local-name()='baseImponible']", $node) ?: '0.00';
            $value = $this->value($xpath, "./*[local-name()='valor']", $node) ?: '0.00';

            $totals[] = [
                'code' => $code,
                'percentage_code' => $percentageCode,
                'rate' => $rate,
                'base' => $base,
                'value' => $value,
                'base_label' => $this->taxBaseLabel($code, $percentageCode, $rate),
                'value_label' => $this->taxValueLabel($code, $percentageCode, $rate, $base),
            ];
        }

        return $totals;
    }

    /** @return list<array<string, string>> */
    private function payments(?DOMXPath $xpath, Document $fallback): array
    {
        if ($xpath === null) {
            return [[
                'method' => (string) ($fallback->paymentMethod?->name ?: 'No especificada'),
                'code' => (string) ($fallback->paymentMethod?->sri_code ?: ''),
                'total' => (string) $fallback->total,
                'term' => (string) ($fallback->payment_terms_days ?? 0),
                'time_unit' => 'días',
            ]];
        }

        $payments = [];
        $nodes = $xpath->query("/*[local-name()='factura']/*[local-name()='infoFactura']/*[local-name()='pagos']/*[local-name()='pago']");

        foreach ($nodes as $node) {
            $code = $this->value($xpath, "./*[local-name()='formaPago']", $node);
            $payments[] = [
                'method' => self::PAYMENT_METHODS[$code] ?? ($fallback->paymentMethod?->name ?: "Código SRI {$code}"),
                'code' => $code,
                'total' => $this->value($xpath, "./*[local-name()='total']", $node),
                'term' => $this->value($xpath, "./*[local-name()='plazo']", $node) ?: '0',
                'time_unit' => $this->timeUnit($this->value($xpath, "./*[local-name()='unidadTiempo']", $node)),
            ];
        }

        return $payments;
    }

    private function taxRate(string $code, string $percentageCode): string
    {
        if ($code !== '2') {
            return '';
        }

        return match ($percentageCode) {
            '0' => '0',
            '2' => '12',
            '3' => '14',
            '4' => '15',
            '5' => '5',
            '8' => '8',
            '10' => '13',
            default => '',
        };
    }

    private function taxBaseLabel(string $code, string $percentageCode, string $rate): string
    {
        if ($code === '2' && $percentageCode === '6') {
            return 'Subtotal no objeto de IVA';
        }

        if ($code === '2' && $percentageCode === '7') {
            return 'Subtotal exento de IVA';
        }

        if ($code === '2') {
            return sprintf('Subtotal IVA %s%%', $rate !== '' ? $rate : '0');
        }

        return $code === '3' ? 'Base imponible ICE' : 'Base imponible impuesto';
    }

    private function taxValueLabel(string $code, string $percentageCode, string $rate, string $base): string
    {
        if ($code === '2' && in_array($percentageCode, ['6', '7'], true)) {
            return $percentageCode === '6' ? 'IVA no objeto' : 'IVA exento';
        }

        if ($code === '2') {
            return sprintf('IVA %s%% sobre $%s', $rate !== '' ? $rate : '0', $base);
        }

        return $code === '3' ? 'ICE' : 'Impuesto';
    }

    private function environmentLabel(string $environment): string
    {
        return in_array($this->normalize($environment), ['2', 'produccion'], true) ? 'PRODUCCIÓN' : 'PRUEBAS';
    }

    private function emissionLabel(string $emission): string
    {
        return $emission === '' || $emission === '1' ? 'NORMAL' : $emission;
    }

    private function timeUnit(string $unit): string
    {
        return match (mb_strtolower(mb_substr(trim($unit), 0, 1))) {
            '', 'd' => 'días',
            'm' => 'meses',
            'a' => 'años',
            default => $unit,
        };
    }

    private function sequential(string $number): string
    {
        if (preg_match('/(\d{1,9})$/', $number, $matches)) {
            return str_pad($matches[1], 9, '0', STR_PAD_LEFT);
        }

        return str_pad(preg_replace('/\D/', '', $number) ?: '0', 9, '0', STR_PAD_LEFT);
    }

    private function dateTime(string $authorizationDate, mixed $fallback): string
    {
        $value = $authorizationDate !== '' ? $authorizationDate : $fallback;

        if ($value === null || $value === '') {
            return '';
        }

        try {
            return Carbon::parse($value)->format('d/m/Y H:i:s');
        } catch (Throwable) {
            return (string) $value;
        }
    }

    /** @param list<string> $values */
    private function sum(array $values, string $fallback): string
    {
        if ($values === []) {
            return $fallback;
        }

        return number_format(array_sum(array_map('floatval', $values)), 2, '.', '');
    }

    private function normalize(string $value): string
    {
        $value = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', mb_strtolower(trim($value))) ?: $value;

        return preg_replace('/[^a-z0-9]+/', ' ', $value) ?: '';
    }
}
