@php
    $formatNumber = static fn ($value) => number_format((float) $value, 2, '.', '');
    $issueDate = $doc->issue_date ? $doc->issue_date->format('d/m/Y') : now()->format('d/m/Y');
    $emissionType = (string) config('services.sri.emission_type', '1');
@endphp
<?xml version="1.0" encoding="UTF-8"?>
<factura id="comprobante" version="1.1.0">

  <infoTributaria>
    <ambiente>{{ $environmentCode }}</ambiente>
    <tipoEmision>{{ $emissionType }}</tipoEmision>
    <razonSocial>{{ $doc->company->name }}</razonSocial>
    @if(!empty($doc->company->trade_name))
    <nombreComercial>{{ $doc->company->trade_name }}</nombreComercial>
    @endif
    <ruc>{{ $doc->company->ruc }}</ruc>
    <claveAcceso>{{ $doc->access_key }}</claveAcceso>
    <codDoc>01</codDoc>
    <estab>{{ $establishment }}</estab>
    <ptoEmi>{{ $emissionPoint }}</ptoEmi>
    <secuencial>{{ str_pad((string) $doc->number, 9, '0', STR_PAD_LEFT) }}</secuencial>
    <dirMatriz>{{ $doc->company->address ?: 'NO DEFINIDA' }}</dirMatriz>
  </infoTributaria>

  <infoFactura>
    <fechaEmision>{{ $issueDate }}</fechaEmision>
    <dirEstablecimiento>{{ $doc->company->address ?: 'NO DEFINIDA' }}</dirEstablecimiento>
    <obligadoContabilidad>{{ $obligadoContabilidad }}</obligadoContabilidad>
    <tipoIdentificacionComprador>{{ $buyerIdentificationType }}</tipoIdentificacionComprador>
    <razonSocialComprador>{{ $buyerName }}</razonSocialComprador>
    <identificacionComprador>{{ $buyerIdentification }}</identificacionComprador>
    <totalSinImpuestos>{{ $formatNumber($doc->subtotal) }}</totalSinImpuestos>
    <totalDescuento>{{ $formatNumber($totalDiscount) }}</totalDescuento>

    <totalConImpuestos>
      @foreach($taxTotals as $tax)
      <totalImpuesto>
        <codigo>{{ $tax['codigo'] }}</codigo>
        <codigoPorcentaje>{{ $tax['codigoPorcentaje'] }}</codigoPorcentaje>
        <baseImponible>{{ $formatNumber($tax['baseImponible']) }}</baseImponible>
        <valor>{{ $formatNumber($tax['valor']) }}</valor>
      </totalImpuesto>
      @endforeach
    </totalConImpuestos>

    <propina>0.00</propina>
    <importeTotal>{{ $formatNumber($doc->total) }}</importeTotal>
    <moneda>{{ $doc->currency ?: 'USD' }}</moneda>

    <pagos>
      <pago>
        <formaPago>{{ $paymentCode }}</formaPago>
        <total>{{ $formatNumber($doc->total) }}</total>
      </pago>
    </pagos>
  </infoFactura>

  <detalles>
    @foreach($details as $detail)
    <detalle>
      <codigoPrincipal>{{ $detail['codigoPrincipal'] }}</codigoPrincipal>
      <descripcion>{{ $detail['descripcion'] }}</descripcion>
      <cantidad>{{ $formatNumber($detail['cantidad']) }}</cantidad>
      <precioUnitario>{{ $formatNumber($detail['precioUnitario']) }}</precioUnitario>
      <descuento>{{ $formatNumber($detail['descuento']) }}</descuento>
      <precioTotalSinImpuesto>{{ $formatNumber($detail['precioTotalSinImpuesto']) }}</precioTotalSinImpuesto>

      <impuestos>
        <impuesto>
          <codigo>{{ $detail['impuesto']['codigo'] }}</codigo>
          <codigoPorcentaje>{{ $detail['impuesto']['codigoPorcentaje'] }}</codigoPorcentaje>
          <tarifa>{{ $formatNumber($detail['impuesto']['tarifa']) }}</tarifa>
          <baseImponible>{{ $formatNumber($detail['impuesto']['baseImponible']) }}</baseImponible>
          <valor>{{ $formatNumber($detail['impuesto']['valor']) }}</valor>
        </impuesto>
      </impuestos>
    </detalle>
    @endforeach
  </detalles>

</factura>