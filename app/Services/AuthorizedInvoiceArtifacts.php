<?php

namespace App\Services;

use App\Models\Document;
use Barryvdh\DomPDF\Facade\Pdf;
use DOMDocument;
use RuntimeException;

class AuthorizedInvoiceArtifacts
{
    public function __construct(private readonly InvoiceRideData $rideData) {}

    public function authorizedXml(Document $document): string
    {
        $this->ensureAuthorized($document);
        $authorization = $this->authorizationNode((array) $document->sri_response);
        $comprobante = data_get($authorization, 'comprobante');

        if (! is_string($comprobante) || trim($comprobante) === '') {
            throw new RuntimeException('El SRI no devolvio el XML autorizado del comprobante.');
        }

        $xml = new DOMDocument('1.0', 'UTF-8');
        $xml->formatOutput = true;
        $root = $xml->createElement('autorizacion');
        $xml->appendChild($root);

        foreach ([
            'estado' => data_get($authorization, 'estado', 'AUTORIZADO'),
            'numeroAutorizacion' => data_get($authorization, 'numeroAutorizacion', $document->access_key),
            'fechaAutorizacion' => data_get($authorization, 'fechaAutorizacion', optional($document->sri_authorization_date)->toIso8601String()),
            'ambiente' => data_get($authorization, 'ambiente', $document->company?->environment),
        ] as $name => $value) {
            $root->appendChild($xml->createElement($name, htmlspecialchars((string) $value, ENT_XML1)));
        }

        $voucher = $xml->createElement('comprobante');
        $voucher->appendChild($xml->createCDATASection(trim($comprobante)));
        $root->appendChild($voucher);

        return (string) $xml->saveXML();
    }

    public function ridePdf(Document $document): string
    {
        return Pdf::loadView('pdf.invoice-ride', [
            'ride' => $this->rideData($document),
        ])
            ->setPaper('a4')
            ->output();
    }

    /** @return array<string, mixed> */
    public function rideData(Document $document): array
    {
        $this->ensureAuthorized($document);
        $document->loadMissing([
            'company',
            'partner',
            'paymentMethod',
            'paymentTerm',
            'items.tax',
            'items.product',
        ]);

        $authorization = $this->authorizationNode((array) $document->sri_response);

        return $this->rideData->build($document, $authorization);
    }

    private function ensureAuthorized(Document $document): void
    {
        if ($document->sri_status !== 'authorized' || $document->status !== 'authorized') {
            throw new RuntimeException('Solo se pueden descargar comprobantes autorizados por el SRI.');
        }
    }

    /** @return array<string, mixed> */
    private function authorizationNode(array $payload): array
    {
        $node = data_get($payload, 'RespuestaAutorizacionComprobante.autorizaciones.autorizacion')
            ?? data_get($payload, 'autorizaciones.autorizacion')
            ?? data_get($payload, 'autorizacion');

        if (is_array($node) && array_is_list($node)) {
            foreach ($node as $entry) {
                if (is_array($entry) && strtoupper((string) data_get($entry, 'estado')) === 'AUTORIZADO') {
                    return $entry;
                }
            }

            $node = $node[0] ?? null;
        }

        if (! is_array($node)) {
            throw new RuntimeException('No se encontro la autorizacion del SRI almacenada para esta factura.');
        }

        return $node;
    }
}
