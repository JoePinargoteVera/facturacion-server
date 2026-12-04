<?php

use App\Services\SriEndpointResolver;

it('selecciona los servicios oficiales según el ambiente fiscal del comprobante', function (): void {
    config()->set('services.sri.wsdl_recepcion', null);
    config()->set('services.sri.wsdl_autorizacion', null);
    config()->set('services.sri.endpoints', []);
    $resolver = app(SriEndpointResolver::class);
    expect($resolver->resolve('recepcion', '2'))->toBe('https://cel.sri.gob.ec/comprobantes-electronicos-ws/RecepcionComprobantesOffline?wsdl')
        ->and($resolver->resolve('autorizacion', '1'))->toBe('https://celcer.sri.gob.ec/comprobantes-electronicos-ws/AutorizacionComprobantesOffline?wsdl');
});

it('detecta un WSDL oficial de pruebas configurado para un comprobante de producción', function (): void {
    config()->set('services.sri.endpoints.prod.recepcion', 'https://celcer.sri.gob.ec/comprobantes-electronicos-ws/RecepcionComprobantesOffline?wsdl');
    expect(fn () => app(SriEndpointResolver::class)->resolve('recepcion', '2'))->toThrow(RuntimeException::class);
});
