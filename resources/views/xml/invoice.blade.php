@php
    $formatDecimal = static fn ($value, int $scale) => (string) \Brick\Math\BigDecimal::of((string) $value)
        ->toScale($scale, \Brick\Math\RoundingMode::HalfUp);
    $formatMoney = static fn ($value) => $formatDecimal($value, 2);
    $formatQuantity = static fn ($value) => $formatDecimal($value, 6);
    $issueDate = $doc->issue_date ? $doc->issue_date->format('d/m/Y') : now()->format('d/m/Y');
    $emissionType = (string) config('services.sri.emission_type', '1');
@endphp
<?xml version="1.0" encoding="UTF-8"?>
<factura id="comprobante" version="1.1.0">
  <infoTributaria>
    <ambiente>{{ $environmentCode }}</ambiente>
    <tipoEmision>{{ $emissionType }}</tipoEmision>
    <razonSocial>{{ $doc->company->name }}</razonSocial>@if(!empty($doc->company->trade_name))

    <nombreComercial>{{ $doc->company->trade_name }}</nombreComercial>@endif

    <ruc>{{ $doc->company->ruc }}</ruc>
    <claveAcceso>{{ $doc->access_key }}</claveAcceso>
    <codDoc>01</codDoc>
    <estab>{{ $establishment }}</estab>
    <ptoEmi>{{ $emissionPoint }}</ptoEmi>
    <secuencial>{{ str_pad((string) preg_replace('/^.*-/', '', (string) $doc->number), 9, '0', STR_PAD_LEFT) }}</secuencial>
    <dirMatriz>{{ $doc->company->address ?: 'NO DEFINIDA' }}</dirMatriz>
  </infoTributaria>
  <infoFactura>
    <fechaEmision>{{ $issueDate }}</fechaEmision>
    <dirEstablecimiento>{{ $doc->company->address ?: 'NO DEFINIDA' }}</dirEstablecimiento>
    <obligadoContabilidad>{{ $obligadoContabilidad }}</obligadoContabilidad>
    <tipoIdentificacionComprador>{{ $buyerIdentificationType }}</tipoIdentificacionComprador>
    <razonSocialComprador>{{ $buyerName }}</razonSocialComprador>
    <identificacionComprador>{{ $buyerIdentification }}</identificacionComprador>
    <totalSinImpuestos>{{ $formatMoney($doc->subtotal) }}</totalSinImpuestos>
    <totalDescuento>{{ $formatMoney($totalDiscount) }}</totalDescuento>
    <totalConImpuestos>@foreach($taxTotals as $tax)

      <totalImpuesto>
        <codigo>{{ $tax['codigo'] }}</codigo>
        <codigoPorcentaje>{{ $tax['codigoPorcentaje'] }}</codigoPorcentaje>
        <baseImponible>{{ $formatMoney($tax['baseImponible']) }}</baseImponible>
        <valor>{{ $formatMoney($tax['valor']) }}</valor>
      </totalImpuesto>@endforeach

    </totalConImpuestos>
    <propina>0.00</propina>
    <importeTotal>{{ $formatMoney($doc->total) }}</importeTotal>
    <moneda>{{ $doc->currency ?: 'USD' }}</moneda>
    <pagos>
      <pago>
        <formaPago>{{ $paymentCode }}</formaPago>
        <total>{{ $formatMoney($doc->total) }}</total>
        @if($paymentTermsDays > 0)
        <plazo>{{ $paymentTermsDays }}</plazo>
        <unidadTiempo>dias</unidadTiempo>
        @endif
      </pago>
    </pagos>
  </infoFactura>
  <detalles>@foreach($details as $detail)

    <detalle>
      <codigoPrincipal>{{ $detail['codigoPrincipal'] }}</codigoPrincipal>
      <descripcion>{{ $detail['descripcion'] }}</descripcion>
      <cantidad>{{ $formatQuantity($detail['cantidad']) }}</cantidad>
      <precioUnitario>{{ $formatQuantity($detail['precioUnitario']) }}</precioUnitario>
      <descuento>{{ $formatMoney($detail['descuento']) }}</descuento>
      <precioTotalSinImpuesto>{{ $formatMoney($detail['precioTotalSinImpuesto']) }}</precioTotalSinImpuesto>
      <impuestos>
        <impuesto>
          <codigo>{{ $detail['impuesto']['codigo'] }}</codigo>
          <codigoPorcentaje>{{ $detail['impuesto']['codigoPorcentaje'] }}</codigoPorcentaje>
          <tarifa>{{ $formatMoney($detail['impuesto']['tarifa']) }}</tarifa>
          <baseImponible>{{ $formatMoney($detail['impuesto']['baseImponible']) }}</baseImponible>
          <valor>{{ $formatMoney($detail['impuesto']['valor']) }}</valor>
        </impuesto>
      </impuestos>
    </detalle>@endforeach

  </detalles>
</factura>
