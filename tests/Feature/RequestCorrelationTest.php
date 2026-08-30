<?php

declare(strict_types=1);

it('propaga una correlacion segura o crea una nueva para cada respuesta', function (): void {
    $provided = 'phase8-request-2026';

    $this->withHeader('X-Request-ID', $provided)
        ->get('/up')
        ->assertOk()
        ->assertHeader('X-Request-ID', $provided);

    $generated = $this->withHeader('X-Request-ID', 'no valido')
        ->get('/up')
        ->assertOk()
        ->headers->get('X-Request-ID');

    expect($generated)->toBeString()
        ->not->toBe('no valido')
        ->toMatch('/^[A-Za-z0-9._:-]{8,128}$/');
});

it('expone un resumen operativo seguro para automatizacion', function (): void {
    $this->artisan('operations:status', ['--json' => true])
        ->expectsOutputToContain('queue.pending')
        ->assertSuccessful();
});
