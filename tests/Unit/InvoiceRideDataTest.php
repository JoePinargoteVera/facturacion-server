<?php

use App\Models\Company;
use App\Models\Document;
use App\Models\DocumentItem;
use App\Models\Partner;
use App\Models\PaymentMethod;
use App\Services\Code128Barcode;
use App\Services\InvoiceRideData;
use Illuminate\Support\Collection;

it('construye el RIDE con los datos fiscales del XML autorizado', function (): void {
    $accessKey = '0903202301139193216100120010010000016513403952217';
    $xml = <<<XML
    <?xml version="1.0" encoding="UTF-8"?>
    <factura id="comprobante" version="1.1.0">
      <infoTributaria>
        <ambiente>2</ambiente><tipoEmision>1</tipoEmision>
        <razonSocial>EMISOR AUTORIZADO S.A.S.</razonSocial><nombreComercial>COMERCIAL AUTORIZADO</nombreComercial>
        <ruc>1391932161001</ruc><claveAcceso>{$accessKey}</claveAcceso><codDoc>01</codDoc>
        <estab>001</estab><ptoEmi>002</ptoEmi><secuencial>000001651</secuencial><dirMatriz>MANTA</dirMatriz>
      </infoTributaria>
      <infoFactura>
        <fechaEmision>09/03/2023</fechaEmision><dirEstablecimiento>MANTA / CENTRO</dirEstablecimiento>
        <obligadoContabilidad>SI</obligadoContabilidad><razonSocialComprador>JOE PINARGOTE VERA</razonSocialComprador>
        <identificacionComprador>1351770399</identificacionComprador><direccionComprador>MANTA</direccionComprador>
        <totalSinImpuestos>80.36</totalSinImpuestos><totalDescuento>0.00</totalDescuento>
        <totalConImpuestos><totalImpuesto><codigo>2</codigo><codigoPorcentaje>2</codigoPorcentaje><baseImponible>80.36</baseImponible><valor>9.64</valor></totalImpuesto></totalConImpuestos>
        <propina>0.00</propina><importeTotal>90.00</importeTotal><moneda>USD</moneda>
        <pagos><pago><formaPago>01</formaPago><total>90.00</total><plazo>0</plazo><unidadTiempo>días</unidadTiempo></pago></pagos>
      </infoFactura>
      <detalles><detalle><codigoPrincipal>NVME-256</codigoPrincipal><descripcion>DISCO NVME</descripcion><cantidad>1.000000</cantidad><precioUnitario>80.360000</precioUnitario><descuento>0.00</descuento><precioTotalSinImpuesto>80.36</precioTotalSinImpuesto><impuestos><impuesto><codigo>2</codigo><codigoPorcentaje>2</codigoPorcentaje><tarifa>12.00</tarifa><baseImponible>80.36</baseImponible><valor>9.64</valor></impuesto></impuestos></detalle></detalles>
      <infoAdicional><campoAdicional nombre="Observación">Venta mostrador</campoAdicional><campoAdicional nombre="Correo">xml@example.test</campoAdicional></infoAdicional>
    </factura>
    XML;

    $document = new Document([
        'number' => '999', 'access_key' => str_repeat('0', 49), 'issue_date' => '2026-01-01',
        'subtotal' => '1.00', 'tax_total' => '0.00', 'total' => '1.00', 'currency' => 'USD',
    ]);
    $document->setRelation('company', new Company(['name' => 'DATOS MUTABLES', 'ruc' => '0000000000000', 'environment' => 'test']));
    $document->setRelation('partner', new Partner(['name' => 'CLIENTE MUTABLE', 'identification' => '0000000000', 'email' => 'db@example.test']));
    $document->setRelation('paymentMethod', new PaymentMethod(['name' => 'Método mutable', 'sri_code' => '20']));
    $document->setRelation('paymentTerm', null);
    $document->setRelation('items', new Collection([new DocumentItem(['description' => 'Detalle mutable'])]));

    $ride = app(InvoiceRideData::class)->build($document, [
        'numeroAutorizacion' => $accessKey,
        'fechaAutorizacion' => '2023-03-09T08:53:33-05:00',
        'ambiente' => 'PRODUCCION',
        'comprobante' => $xml,
    ]);

    expect($ride['issuer']['business_name'])->toBe('EMISOR AUTORIZADO S.A.S.')
        ->and($ride['document']['number'])->toBe('001-002-000001651')
        ->and($ride['document']['environment'])->toBe('PRODUCCIÓN')
        ->and($ride['document']['access_key'])->toBe($accessKey)
        ->and($ride['document']['barcode'])->toStartWith('data:image/svg+xml;base64,')
        ->and($ride['buyer']['business_name'])->toBe('JOE PINARGOTE VERA')
        ->and($ride['buyer']['email'])->toBe('xml@example.test')
        ->and($ride['details'][0]['main_code'])->toBe('NVME-256')
        ->and($ride['payments'][0]['method'])->toBe('Sin utilización del sistema financiero')
        ->and($ride['totals']['taxes'][0]['base_label'])->toBe('Subtotal IVA 12%')
        ->and($ride['totals']['total'])->toBe('90.00')
        ->and($ride['generated_from_authorized_xml'])->toBeTrue();
});

it('genera un Code 128 válido para la clave de acceso', function (): void {
    $uri = app(Code128Barcode::class)->svgDataUri(str_repeat('1', 49));
    $svg = base64_decode(substr((string) $uri, strlen('data:image/svg+xml;base64,')), true);

    expect($uri)->toStartWith('data:image/svg+xml;base64,')
        ->and($svg)->toContain('<svg')
        ->and($svg)->toContain('<rect')
        ->and(app(Code128Barcode::class)->svgDataUri("clave\ninválida"))->toBeNull();
});
