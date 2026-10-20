<?php

namespace App\Mail\Transports;

use Illuminate\Support\Facades\Http;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mailer\Exception\TransportException;

class GmailApiTransport extends AbstractTransport
{
    protected function doSend(SentMessage $message): void
    {
        $config = config('services.gmail_api');

        $auth = Http::asForm()
            ->timeout(20)
            ->post('https://oauth2.googleapis.com/token', [
                'client_id' => $config['client_id'],
                'client_secret' => $config['client_secret'],
                'refresh_token' => $config['refresh_token'],
                'grant_type' => 'refresh_token',
            ]);

        $token = $auth->json('access_token');

        if (!$auth->successful() || !is_string($token) || $token === '') {
            throw new TransportException(
                'No se pudo obtener el token OAuth de Gmail. HTTP '
                . $auth->status()
            );
        }

        // Conserva el contenido MIME, incluyendo PDF y XML adjuntos.
        $mime = $message->getOriginalMessage()->toString();

        $raw = rtrim(
            strtr(base64_encode($mime), '+/', '-_'),
            '='
        );

        $response = Http::withToken($token)
            ->acceptJson()
            ->timeout(60)
            ->post(
                'https://gmail.googleapis.com/gmail/v1/users/me/messages/send',
                ['raw' => $raw]
            );

        if (!$response->successful()) {
            throw new TransportException(
                'Error al enviar mediante Gmail API. HTTP '
                . $response->status()
            );
        }
    }

    public function __toString(): string
    {
        return 'gmail-api';
    }
}
