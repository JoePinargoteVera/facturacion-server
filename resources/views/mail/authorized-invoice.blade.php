<!doctype html>
<html lang="es">
<body style="margin:0;background:#f4f6f8;color:#18212b;font-family:Arial,sans-serif">
<div style="max-width:620px;margin:0 auto;padding:32px 18px">
    <div style="background:#fff;border:1px solid #dfe5ea;border-radius:12px;padding:32px">
        <p style="margin:0 0 8px;color:#536170;font-size:14px">{{ $document->company?->name }}</p>
        <h1 style="margin:0 0 20px;font-size:24px">Su {{ $document->type === 'credit_note' ? 'nota de crédito' : 'factura' }} fue autorizada</h1>
        <p>Hola {{ $document->partner?->name }},</p>
        <p>El SRI autorizó la {{ $document->type === 'credit_note' ? 'nota de crédito' : 'factura' }} <strong>{{ $document->number }}</strong>, emitida el {{ optional($document->issue_date)->format('d/m/Y') }} por un total de <strong>${{ number_format((float) $document->total, 2) }}</strong>.</p>
        <p>Adjuntamos el RIDE en PDF y el XML autorizado. Conserve ambos archivos como respaldo del comprobante electrónico.</p>
        <p style="margin-top:28px;color:#536170;font-size:13px">Clave de acceso: {{ $document->access_key }}</p>
    </div>
</div>
</body>
</html>
