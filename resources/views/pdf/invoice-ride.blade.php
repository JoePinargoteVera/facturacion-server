<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <style>
        @page { margin: 24px; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 10px; color: #15202b; }
        .grid { width: 100%; border-collapse: collapse; }
        .half { width: 50%; vertical-align: top; }
        .box { border: 1px solid #8a98a6; border-radius: 5px; padding: 10px; margin: 4px; }
        h1 { margin: 0 0 8px; font-size: 18px; }
        h2 { margin: 0 0 6px; font-size: 12px; }
        p { margin: 3px 0; }
        .key { font-family: monospace; font-size: 9px; word-break: break-all; }
        .items { width: 100%; border-collapse: collapse; margin-top: 10px; }
        .items th, .items td { border: 1px solid #b8c1c9; padding: 5px; }
        .items th { background: #edf1f4; text-align: left; }
        .right { text-align: right; }
        .totals { width: 45%; margin-left: 55%; margin-top: 8px; border-collapse: collapse; }
        .totals td { padding: 4px 6px; border-bottom: 1px solid #d8dee4; }
        .total { font-size: 13px; font-weight: bold; }
        .muted { color: #566573; }
    </style>
</head>
<body>
<table class="grid">
    <tr>
        <td class="half">
            <div class="box">
                <h1>{{ $document->company?->name }}</h1>
                @if($document->company?->trade_name)<p><strong>Nombre comercial:</strong> {{ $document->company->trade_name }}</p>@endif
                <p><strong>RUC:</strong> {{ $document->company?->ruc }}</p>
                <p><strong>Dirección:</strong> {{ $document->company?->address ?: 'No registrada' }}</p>
            </div>
        </td>
        <td class="half">
            <div class="box">
                <h2>FACTURA</h2>
                <p><strong>No.:</strong> {{ $document->number }}</p>
                <p><strong>Ambiente:</strong> {{ strtoupper((string) $document->company?->environment) }}</p>
                <p><strong>Estado:</strong> AUTORIZADO</p>
                <p><strong>Autorización:</strong> {{ data_get($document->sri_response, 'RespuestaAutorizacionComprobante.autorizaciones.autorizacion.numeroAutorizacion', $document->access_key) }}</p>
                <p><strong>Fecha de autorización:</strong> {{ optional($document->sri_authorization_date)->format('d/m/Y H:i') }}</p>
                <p class="key"><strong>Clave de acceso:</strong><br>{{ $document->access_key }}</p>
            </div>
        </td>
    </tr>
</table>

<div class="box">
    <p><strong>Cliente:</strong> {{ $document->partner?->name }}</p>
    <p><strong>Identificación:</strong> {{ $document->partner?->identification }}</p>
    <p><strong>Fecha de emisión:</strong> {{ optional($document->issue_date)->format('d/m/Y') }}</p>
    <p><strong>Dirección:</strong> {{ $document->partner?->address ?: 'No registrada' }}</p>
    <p><strong>Correo:</strong> {{ $document->partner?->email ?: 'No registrado' }}</p>
</div>

<table class="items">
    <thead><tr><th>Código</th><th>Descripción</th><th class="right">Cantidad</th><th class="right">P. unitario</th><th class="right">Descuento</th><th class="right">Total</th></tr></thead>
    <tbody>
    @foreach($document->items as $item)
        <tr>
            <td>{{ $item->product?->sku }}</td>
            <td>{{ $item->description }}</td>
            <td class="right">{{ number_format((float) $item->quantity, 2) }}</td>
            <td class="right">{{ number_format((float) $item->unit_price, 2) }}</td>
            <td class="right">{{ number_format((float) $item->discount, 2) }}</td>
            <td class="right">{{ number_format((float) ($item->total ?? $item->subtotal), 2) }}</td>
        </tr>
    @endforeach
    </tbody>
</table>

<table class="totals">
    <tr><td>Subtotal</td><td class="right">${{ number_format((float) $document->subtotal, 2) }}</td></tr>
    <tr><td>Descuento</td><td class="right">${{ number_format((float) $document->discount_total, 2) }}</td></tr>
    <tr><td>Impuestos</td><td class="right">${{ number_format((float) $document->tax_total, 2) }}</td></tr>
    <tr class="total"><td>Total</td><td class="right">${{ number_format((float) $document->total, 2) }}</td></tr>
</table>

<div class="box" style="margin-top:12px">
    <h2>Forma de pago</h2>
    <p>{{ $document->paymentMethod?->name ?: 'No especificada' }} — {{ $document->sale_condition === 'credit' ? 'Crédito' : 'Contado' }}</p>
    @if($document->sale_condition === 'credit')
        <p>Plazo: {{ (int) $document->payment_terms_days }} días. Vencimiento: {{ optional($document->due_date)->format('d/m/Y') }}</p>
    @endif
</div>
<p class="muted">Representación impresa de un comprobante electrónico (RIDE).</p>
</body>
</html>
