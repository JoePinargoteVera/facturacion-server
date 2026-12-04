@php
    $money = static fn ($value) => (string) \Brick\Math\BigDecimal::of((string) $value)->toScale(2, \Brick\Math\RoundingMode::HalfUp);
    $quantity = static fn ($value) => (string) \Brick\Math\BigDecimal::of((string) $value)->toScale(6, \Brick\Math\RoundingMode::HalfUp);
    $reference = $doc->credit_note_reference;
@endphp
<?xml version="1.0" encoding="UTF-8"?>
<notaCredito id="comprobante" version="1.1.0">
  <infoTributaria>
    <ambiente>{{ $environmentCode }}</ambiente>
    <tipoEmision>1</tipoEmision>
    <razonSocial>{{ $doc->company->name }}</razonSocial>
    @if($doc->company->trade_name)<nombreComercial>{{ $doc->company->trade_name }}</nombreComercial>@endif
    <ruc>{{ $doc->company->ruc }}</ruc>
    <claveAcceso>{{ $doc->access_key }}</claveAcceso>
    <codDoc>04</codDoc>
    <estab>{{ $establishment }}</estab>
    <ptoEmi>{{ $emissionPoint }}</ptoEmi>
    <secuencial>{{ str_pad((string) preg_replace('/^.*-/', '', $doc->number), 9, '0', STR_PAD_LEFT) }}</secuencial>
    <dirMatriz>{{ $doc->company->address ?: 'NO DEFINIDA' }}</dirMatriz>
  </infoTributaria>
  <infoNotaCredito>
    <fechaEmision>{{ $doc->issue_date->format('d/m/Y') }}</fechaEmision>
    <dirEstablecimiento>{{ $doc->company->address ?: 'NO DEFINIDA' }}</dirEstablecimiento>
    <tipoIdentificacionComprador>{{ $buyerIdentificationType }}</tipoIdentificacionComprador>
    <razonSocialComprador>{{ $buyerName }}</razonSocialComprador>
    <identificacionComprador>{{ $buyerIdentification }}</identificacionComprador>
    <obligadoContabilidad>{{ $obligadoContabilidad }}</obligadoContabilidad>
    <codDocModificado>01</codDocModificado>
    <numDocModificado>{{ $reference['number'] }}</numDocModificado>
    <fechaEmisionDocSustento>{{ \Carbon\Carbon::parse($reference['issue_date'])->format('d/m/Y') }}</fechaEmisionDocSustento>
    <totalSinImpuestos>{{ $money($doc->subtotal) }}</totalSinImpuestos>
    <valorModificacion>{{ $money($doc->total) }}</valorModificacion>
    <moneda>{{ $doc->currency }}</moneda>
    <totalConImpuestos>
      @foreach($taxTotals as $tax)
      <totalImpuesto>
        <codigo>{{ $tax['codigo'] }}</codigo>
        <codigoPorcentaje>{{ $tax['codigoPorcentaje'] }}</codigoPorcentaje>
        <baseImponible>{{ $money($tax['baseImponible']) }}</baseImponible>
        <valor>{{ $money($tax['valor']) }}</valor>
      </totalImpuesto>
      @endforeach
    </totalConImpuestos>
    <motivo>{{ $doc->credit_note_reason }}</motivo>
  </infoNotaCredito>
  <detalles>
    @foreach($details as $detail)
    <detalle>
      <codigoInterno>{{ $detail['codigoPrincipal'] }}</codigoInterno>
      <descripcion>{{ $detail['descripcion'] }}</descripcion>
      <cantidad>{{ $quantity($detail['cantidad']) }}</cantidad>
      <precioUnitario>{{ $quantity($detail['precioUnitario']) }}</precioUnitario>
      <descuento>{{ $money($detail['descuento']) }}</descuento>
      <precioTotalSinImpuesto>{{ $money($detail['precioTotalSinImpuesto']) }}</precioTotalSinImpuesto>
      <impuestos>
        <impuesto>
          <codigo>{{ $detail['impuesto']['codigo'] }}</codigo>
          <codigoPorcentaje>{{ $detail['impuesto']['codigoPorcentaje'] }}</codigoPorcentaje>
          <tarifa>{{ $money($detail['impuesto']['tarifa']) }}</tarifa>
          <baseImponible>{{ $money($detail['impuesto']['baseImponible']) }}</baseImponible>
          <valor>{{ $money($detail['impuesto']['valor']) }}</valor>
        </impuesto>
      </impuestos>
    </detalle>
    @endforeach
  </detalles>
  @if($doc->partner?->email)
  <infoAdicional><campoAdicional nombre="Email">{{ $doc->partner->email }}</campoAdicional></infoAdicional>
  @endif
</notaCredito>
