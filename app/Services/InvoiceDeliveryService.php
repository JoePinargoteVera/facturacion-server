<?php

namespace App\Services;

use App\Jobs\SendAuthorizedInvoiceEmail;
use App\Models\Document;
use App\Models\InvoiceEmailDelivery;
use App\Models\User;
use Illuminate\Support\Str;
use RuntimeException;

class InvoiceDeliveryService
{
    public function queueAutomatic(Document $document): ?InvoiceEmailDelivery
    {
        $document->loadMissing('partner');
        if ($document->is_final_consumer) {
            return null;
        }

        $recipient = Str::lower(trim((string) $document->partner?->email));
        if (! filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
            return null;
        }

        $delivery = InvoiceEmailDelivery::query()->firstOrCreate(
            ['deduplication_key' => "automatic:{$document->id}:{$recipient}"],
            [
                'company_id' => $document->company_id,
                'document_id' => $document->id,
                'recipient' => $recipient,
                'mode' => 'automatic',
                'status' => 'pending',
            ],
        );

        if ($delivery->wasRecentlyCreated) {
            SendAuthorizedInvoiceEmail::dispatch(
                (string) $document->company_id,
                (string) $document->id,
                (string) $delivery->id,
            )->afterCommit();
        }

        return $delivery;
    }

    public function queueManual(Document $document, ?string $email, ?User $requestedBy): InvoiceEmailDelivery
    {
        if ($document->sri_status !== 'authorized' || $document->status !== 'authorized') {
            throw new RuntimeException('La factura debe estar autorizada por el SRI antes de enviarla.');
        }

        $document->loadMissing('partner');
        $recipient = Str::lower(trim($email ?: (string) $document->partner?->email));
        if (! filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('La factura no tiene un correo de cliente valido.');
        }

        $delivery = InvoiceEmailDelivery::query()->create([
            'company_id' => $document->company_id,
            'document_id' => $document->id,
            'requested_by' => $requestedBy?->id,
            'recipient' => $recipient,
            'mode' => 'manual',
            'status' => 'pending',
            'deduplication_key' => 'manual:'.Str::uuid(),
        ]);

        SendAuthorizedInvoiceEmail::dispatch(
            (string) $document->company_id,
            (string) $document->id,
            (string) $delivery->id,
        )->afterCommit();

        return $delivery;
    }
}
