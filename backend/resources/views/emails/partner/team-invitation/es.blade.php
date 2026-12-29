<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>Invitación al Equipo</title>
</head>
<body style="font-family: Arial, sans-serif; line-height: 1.6; color: #333;">
    <div style="max-width: 600px; margin: 0 auto; padding: 20px; border: 1px solid #e0e0e0; border-radius: 8px;">
        <h2 style="color: #2b6cb0;">Únete a {{ $companyName }} en Bookly</h2>
        <p>{{ $inviterName }} te ha invitado a unirte al equipo de socios de <strong>{{ $companyName }}</strong> como <strong>{{ $roleLabel }}</strong>.</p>
        <p>Para aceptar esta invitación y configurar tu acceso, haz clic en el siguiente botón:</p>
        <div style="text-align: center; margin: 30px 0;">
            <a href="{{ $acceptUrl }}" style="background-color: #3182ce; color: #ffffff; padding: 12px 24px; text-decoration: none; border-radius: 4px; font-weight: bold; display: inline-block;">Aceptar Invitación al Equipo</a>
        </div>
        <p style="font-size: 0.9em; color: #666;">Esta invitación es válida hasta el {{ $expiresAt }}. Si no esperabas esta invitación, puedes ignorar este correo.</p>
    </div>
</body>
</html>
