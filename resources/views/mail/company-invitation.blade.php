<!doctype html>
<html lang="es">
<body style="margin:0;background:#f4f6f8;color:#18212b;font-family:Arial,sans-serif">
<div style="max-width:620px;margin:0 auto;padding:32px 18px">
    <div style="background:#fff;border:1px solid #dfe5ea;border-radius:12px;padding:32px">
        <p style="margin:0 0 8px;color:#536170;font-size:14px">The Precision</p>
        <h1 style="margin:0 0 20px;font-size:24px">Te invitaron a {{ $companyName }}</h1>
        <p>Se te asignó el perfil <strong>{{ $roleName }}</strong>. Crea tu contraseña para activar tu acceso.</p>
        <p style="margin:26px 0"><a href="{{ $invitationUrl }}" style="background:#174a7e;color:#fff;text-decoration:none;padding:12px 18px;border-radius:7px;display:inline-block">Aceptar invitación</a></p>
        <p>Este enlace es de un solo uso y vence en {{ $expiresInHours }} horas. Si no esperabas esta invitación, puedes ignorar el correo.</p>
    </div>
</div>
</body>
</html>
