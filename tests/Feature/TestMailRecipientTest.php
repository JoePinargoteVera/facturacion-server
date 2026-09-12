<?php

use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\Mail;

it('envía los correos al destinatario original en cualquier entorno', function (string $environment): void {
    app()->detectEnvironment(fn (): string => $environment);
    config(['mail.default' => 'array']);
    Mail::purge();
    $transport = new ArrayTransport;
    Mail::mailer()->setSymfonyTransport($transport);
    Mail::raw('Mensaje de prueba', fn ($message) => $message->to('cliente@example.test'));

    $recipients = array_map(fn ($address): string => $address->getAddress(), $transport->messages()[0]->getOriginalMessage()->getTo());
    expect($recipients)->toBe(['cliente@example.test']);
})->with(['local', 'production']);
