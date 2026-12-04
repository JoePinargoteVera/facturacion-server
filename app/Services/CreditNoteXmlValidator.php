<?php

declare(strict_types=1);

namespace App\Services;

use DOMDocument;
use RuntimeException;

final class CreditNoteXmlValidator
{
    public function validate(string $xml): void
    {
        $previous = libxml_use_internal_errors(true);
        try {
            $document = new DOMDocument;
            if (! $document->loadXML($xml, LIBXML_NONET) || $document->documentElement?->localName !== 'notaCredito'
                || ! $document->schemaValidate(resource_path('sri/notaCredito_V1.1.0.xsd'))) {
                $messages = array_map(static fn ($error): string => trim($error->message), libxml_get_errors());
                throw new RuntimeException('XML de nota de crédito inválido: '.implode(' ', array_slice($messages, 0, 4)));
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }
}
