<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <style>
        @page { margin: 22px 26px 28px; }
        * { box-sizing: border-box; }
        body { margin: 0; color: #171717; font-family: DejaVu Sans, sans-serif; font-size: 8.4px; line-height: 1.28; }
        table { border-collapse: collapse; width: 100%; }
        td, th { vertical-align: top; }
        .masthead { margin-bottom: 10px; }
        .issuer-column { padding-right: 14px; width: 47%; }
        .document-column { width: 53%; }
        .issuer-name { font-size: 14px; font-weight: 700; line-height: 1.14; margin: 0 0 4px; text-transform: uppercase; }
        .trade-name { font-size: 9px; margin-bottom: 7px; text-transform: uppercase; }
        .issuer-box, .authorization-box { background: #f0f0f0; padding: 9px 10px; }
        .issuer-row { margin: 2px 0; }
        .label-inline { font-weight: 700; }
        .document-heading { border-bottom: 1.5px solid #111; font-size: 14px; font-weight: 700; margin-bottom: 7px; padding: 2px 1px 6px; }
        .document-heading .number { float: right; }
        .authorization-label { font-size: 8px; font-weight: 700; margin: 0 0 1px; }
        .authorization-value { font-family: DejaVu Sans Mono, monospace; font-size: 7.4px; margin-bottom: 5px; overflow-wrap: anywhere; }
        .authorization-meta { margin: 6px 0; }
        .barcode-label { font-weight: 700; margin-top: 5px; }
        .barcode { display: block; height: 48px; margin: 2px 0 1px; width: 100%; }
        .access-key { font-family: DejaVu Sans Mono, monospace; font-size: 7px; letter-spacing: .05px; text-align: center; }
        .receiver { border-bottom: 1.5px solid #111; margin-bottom: 10px; }
        .receiver td { border-bottom: 1px solid #c6c6c6; padding: 6px 7px; }
        .receiver tr:last-child td { border-bottom: 0; }
        .field-label { background: #ededed; color: #333; font-weight: 700; width: 16%; }
        .field-value { width: 34%; }
        .section-title { color: #333; font-size: 10px; font-weight: 700; margin: 9px 0 5px; }
        .details { margin-bottom: 10px; table-layout: fixed; }
        .details thead { display: table-header-group; }
        .details tr { page-break-inside: avoid; }
        .details th { background: #e5e5e5; border-bottom: 1.5px solid #111; font-size: 7.3px; padding: 5px 4px; text-align: left; }
        .details td { border-bottom: 1px solid #dedede; padding: 5px 4px; }
        .details tbody tr:nth-child(even) td { background: #fafafa; }
        .code { width: 13%; word-break: break-word; }
        .description { width: 31%; }
        .quantity { width: 8%; }
        .unit-price { width: 14%; }
        .discount { width: 11%; }
        .tax-rate { width: 9%; }
        .line-total { width: 14%; }
        .right { text-align: right !important; }
        .detail-extra { color: #555; font-size: 7px; margin-top: 2px; }
        .bottom-left { padding-right: 14px; width: 59%; }
        .bottom-right { width: 41%; }
        .block { margin-bottom: 8px; page-break-inside: avoid; }
        .block-title { background: #e5e5e5; border-bottom: 1px solid #c9c9c9; font-weight: 700; padding: 5px 6px; }
        .information td { border-bottom: 1px solid #e4e4e4; padding: 5px 6px; }
        .information .name { width: 31%; }
        .payment th { background: #ededed; border-bottom: 1.5px solid #111; padding: 5px 6px; text-align: left; }
        .payment td { border-bottom: 1px solid #e4e4e4; padding: 5px 6px; }
        .payment .payment-method { width: 58%; }
        .payment .payment-total { width: 23%; }
        .payment .payment-term { width: 19%; }
        .totals { page-break-inside: avoid; }
        .totals td { border-bottom: 1px solid #c4c4c4; padding: 5px 6px; }
        .totals .total-label { font-weight: 700; width: 68%; }
        .totals .total-value { text-align: right; white-space: nowrap; width: 32%; }
        .totals .grand td { border-bottom: 0; border-top: 1.5px solid #111; font-size: 10px; font-weight: 700; padding-top: 7px; }
        .empty { color: #555; padding: 8px !important; text-align: center; }
        .footer { color: #444; font-size: 7px; margin-top: 12px; text-align: center; }
        .clear { clear: both; }
    </style>
</head>
<body>
@php
    $dash = '—';
    $formatMoney = static function ($value): string {
        try {
            return '$'.\Brick\Math\BigDecimal::of((string) ($value === '' ? 0 : $value))
                ->toScale(2, \Brick\Math\RoundingMode::HalfUp);
        } catch (\Throwable) {
            return '$0.00';
        }
    };
    $formatQuantity = static function ($value): string {
        try {
            $formatted = (string) \Brick\Math\BigDecimal::of((string) ($value === '' ? 0 : $value))
                ->toScale(6, \Brick\Math\RoundingMode::HalfUp);
            return rtrim(rtrim($formatted, '0'), '.');
        } catch (\Throwable) {
            return '0';
        }
    };
    $issuer = $ride['issuer'];
    $voucher = $ride['document'];
    $buyer = $ride['buyer'];
    $totals = $ride['totals'];
@endphp

<table class="masthead">
    <tr>
        <td class="issuer-column">
            <div class="issuer-name">{{ $issuer['business_name'] ?: $dash }}</div>
            @if($issuer['trade_name'])
                <div class="trade-name">Nombre comercial: {{ $issuer['trade_name'] }}</div>
            @endif
            <div class="issuer-box">
                <div class="issuer-row"><span class="label-inline">RUC:</span> {{ $issuer['ruc'] ?: $dash }}</div>
                <div class="issuer-row"><span class="label-inline">Dirección matriz:</span> {{ $issuer['head_office_address'] ?: $dash }}</div>
                @if($issuer['establishment_address'] && $issuer['establishment_address'] !== $issuer['head_office_address'])
                    <div class="issuer-row"><span class="label-inline">Dirección establecimiento:</span> {{ $issuer['establishment_address'] }}</div>
                @endif
                @if($issuer['email'])<div class="issuer-row"><span class="label-inline">Correo:</span> {{ $issuer['email'] }}</div>@endif
                @if($issuer['phone'])<div class="issuer-row"><span class="label-inline">Teléfono:</span> {{ $issuer['phone'] }}</div>@endif
                <div class="issuer-row"><span class="label-inline">Obligado a llevar contabilidad:</span> {{ strtoupper($issuer['accounting_required'] ?: 'NO') }}</div>
            </div>
        </td>
        <td class="document-column">
            <div class="document-heading">{{ $voucher['label'] ?? 'FACTURA' }} <span class="number">No. {{ $voucher['number'] }}</span><div class="clear"></div></div>
            <div class="authorization-box">
                <div class="authorization-label">Número de autorización</div>
                <div class="authorization-value">{{ $voucher['authorization_number'] ?: $dash }}</div>
                <table class="authorization-meta">
                    <tr><td class="label-inline">Fecha y hora de autorización:</td><td>{{ $voucher['authorization_date'] ?: $dash }}</td></tr>
                    <tr><td class="label-inline">Ambiente:</td><td>{{ $voucher['environment'] }}</td></tr>
                    <tr><td class="label-inline">Emisión:</td><td>{{ $voucher['emission'] }}</td></tr>
                </table>
                <div class="barcode-label">Clave de acceso</div>
                @if($voucher['barcode'])
                    <img class="barcode" src="{{ $voucher['barcode'] }}" alt="">
                @endif
                <div class="access-key">{{ $voucher['access_key'] ?: $dash }}</div>
            </div>
        </td>
    </tr>
</table>

<table class="receiver">
    <tr>
        <td class="field-label">Razón social / nombres</td><td class="field-value">{{ $buyer['business_name'] ?: $dash }}</td>
        <td class="field-label">RUC / CI</td><td class="field-value">{{ $buyer['identification'] ?: $dash }}</td>
    </tr>
    <tr>
        <td class="field-label">Fecha de emisión</td><td class="field-value">{{ $buyer['issue_date'] ?: $dash }}</td>
        <td class="field-label">Moneda</td><td class="field-value">{{ $buyer['currency'] ?: 'USD' }}</td>
    </tr>
    <tr>
        <td class="field-label">Dirección</td><td class="field-value">{{ $buyer['address'] ?: $dash }}</td>
        <td class="field-label">Correo</td><td class="field-value">{{ $buyer['email'] ?: $dash }}</td>
    </tr>
    @if($buyer['phone'])
        <tr><td class="field-label">Teléfono</td><td class="field-value" colspan="3">{{ $buyer['phone'] }}</td></tr>
    @endif
</table>

@if(($voucher['type'] ?? 'invoice') === 'credit_note')
<div class="section-title">Comprobante modificado</div>
<p>Factura: <strong>{{ $voucher['modified_number'] }}</strong> · Fecha: {{ $voucher['modified_issue_date'] }}</p>
<p>Motivo: {{ $voucher['reason'] }}</p>
@endif
<div class="section-title">Detalle</div>
<table class="details">
    <thead>
        <tr>
            <th class="code">Código principal</th>
            <th class="description">Descripción</th>
            <th class="quantity right">Cant.</th>
            <th class="unit-price right">Precio unitario</th>
            <th class="discount right">Descuento</th>
            <th class="tax-rate right">IVA</th>
            <th class="line-total right">Subtotal</th>
        </tr>
    </thead>
    <tbody>
    @forelse($ride['details'] as $detail)
        <tr>
            <td class="code">{{ $detail['main_code'] ?: $dash }}@if($detail['auxiliary_code'])<div class="detail-extra">Aux.: {{ $detail['auxiliary_code'] }}</div>@endif</td>
            <td class="description">
                {{ $detail['description'] ?: $dash }}
                @foreach($detail['additional_details'] as $additional)
                    <div class="detail-extra">{{ $additional['name'] }}: {{ $additional['value'] }}</div>
                @endforeach
            </td>
            <td class="quantity right">{{ $formatQuantity($detail['quantity']) }}</td>
            <td class="unit-price right">{{ $formatMoney($detail['unit_price']) }}</td>
            <td class="discount right">{{ $formatMoney($detail['discount']) }}</td>
            <td class="tax-rate right">{{ $formatQuantity($detail['tax_rate']) }}%</td>
            <td class="line-total right">{{ $formatMoney($detail['subtotal']) }}</td>
        </tr>
    @empty
        <tr><td colspan="7" class="empty">Sin detalles registrados.</td></tr>
    @endforelse
    </tbody>
</table>

<table>
    <tr>
        <td class="bottom-left">
            @if(count($ride['additional_information']))
                <div class="block">
                    <div class="block-title">Información adicional</div>
                    <table class="information">
                        @foreach($ride['additional_information'] as $field)
                            <tr><td class="name">{{ $field['name'] }}</td><td>{{ $field['value'] ?: $dash }}</td></tr>
                        @endforeach
                    </table>
                </div>
            @endif

            @if(($voucher['type'] ?? 'invoice') !== 'credit_note')
            <div class="block">
                {{-- <div class="block-title">Formas de pago</div> --}}
                <table class="payment">
                    <thead><tr><th class="payment-method">Forma de pago</th><th class="payment-total right">Total</th><th class="payment-term right">Plazo</th></tr></thead>
                    <tbody>
                    @forelse($ride['payments'] as $payment)
                        <tr>
                            <td>{{ $payment['method'] }}</td>
                            <td class="right">{{ $formatMoney($payment['total']) }}</td>
                            <td class="right">{{ $formatQuantity($payment['term']) }} {{ $payment['time_unit'] }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="3" class="empty">No especificada.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
            @endif
        </td>
        <td class="bottom-right">
            <table class="totals">
                <tr><td class="total-label">Subtotal sin impuestos</td><td class="total-value">{{ $formatMoney($totals['total_without_taxes']) }}</td></tr>
                @foreach($totals['taxes'] as $tax)
                    <tr><td class="total-label">{{ $tax['base_label'] }}</td><td class="total-value">{{ $formatMoney($tax['base']) }}</td></tr>
                @endforeach
                <tr><td class="total-label">Descuentos</td><td class="total-value">{{ $formatMoney($totals['discount']) }}</td></tr>
                @foreach($totals['taxes'] as $tax)
                    @if((float) $tax['value'] !== 0.0 || !in_array($tax['percentage_code'], ['6', '7'], true))
                        <tr><td class="total-label">{{ $tax['value_label'] }}</td><td class="total-value">{{ $formatMoney($tax['value']) }}</td></tr>
                    @endif
                @endforeach
                @if((float) $totals['tip'] !== 0.0)
                    <tr><td class="total-label">Propina</td><td class="total-value">{{ $formatMoney($totals['tip']) }}</td></tr>
                @endif
                <tr class="grand"><td class="total-label">Valor total</td><td class="total-value">{{ $formatMoney($totals['total']) }}</td></tr>
            </table>
        </td>
    </tr>
</table>

<div class="footer">
    Representación impresa del comprobante electrónico autorizado por el Servicio de Rentas Internas.
    @if($ride['generated_from_authorized_xml']) Datos obtenidos del XML autorizado.@endif
</div>
</body>
</html>
