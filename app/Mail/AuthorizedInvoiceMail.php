<?php

namespace App\Mail;

use App\Models\Document;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class AuthorizedInvoiceMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public Document $document,
        private readonly string $ride,
        private readonly string $xml,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Factura autorizada '.$this->document->number.' - '.$this->document->company?->name,
        );
    }

    public function content(): Content
    {
        return new Content(view: 'mail.authorized-invoice');
    }

    public function attachments(): array
    {
        $baseName = 'factura-'.preg_replace('/[^A-Za-z0-9_-]+/', '-', (string) $this->document->number);

        return [
            Attachment::fromData(fn (): string => $this->ride, $baseName.'-RIDE.pdf')
                ->withMime('application/pdf'),
            Attachment::fromData(fn (): string => $this->xml, $baseName.'-autorizado.xml')
                ->withMime('application/xml'),
        ];
    }
}
