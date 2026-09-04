<?php

use App\Providers\AppServiceProvider;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\Mail;

it('redirige todos los correos al destinatario seguro fuera de produccion', function (): void {
    app()->detectEnvironment(fn (): string => 'local');
    config([
        'mail.default' => 'array',
        'mail.test_recipient' => 'pinargotejoe@gmail.com',
    ]);

    Mail::purge();
    (new AppServiceProvider(app()))->boot();

    $transport = new ArrayTransport;
    Mail::mailer()->setSymfonyTransport($transport);
    Mail::raw('Mensaje de prueba', fn ($message) => $message->to('cliente@example.test'));

    $recipients = array_map(
        fn ($address): string => $address->getAddress(),
        $transport->messages()[0]->getOriginalMessage()->getTo(),
    );

    expect($recipients)->toBe(['pinargotejoe@gmail.com']);
});

it('conserva el destinatario original en produccion', function (): void {
    app()->detectEnvironment(fn (): string => 'production');
    config([
        'mail.default' => 'array',
        'mail.test_recipient' => 'pinargotejoe@gmail.com',
    ]);

    Mail::purge();
    (new AppServiceProvider(app()))->boot();

    $transport = new ArrayTransport;
    Mail::mailer()->setSymfonyTransport($transport);
    Mail::raw('Mensaje de produccion', fn ($message) => $message->to('cliente@example.test'));

    $recipients = array_map(
        fn ($address): string => $address->getAddress(),
        $transport->messages()[0]->getOriginalMessage()->getTo(),
    );

    expect($recipients)->toBe(['cliente@example.test']);
});
