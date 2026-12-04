<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>{{ $mailSubject }}</title>
</head>
<body style="font-family: Arial, Helvetica, sans-serif; color: #1f2937; background-color: #f9fafb; margin: 0; padding: 24px;">
    <div style="max-width: 600px; margin: 0 auto; background-color: #ffffff; border: 1px solid #e5e7eb; border-top: 4px solid #c32720; padding: 24px;">
        <p style="margin: 0 0 12px; font-size: 12px; letter-spacing: 0.14em; text-transform: uppercase; color: #c32720; font-weight: bold;">
            Seven Rock Radio
        </p>

        <p style="margin: 0 0 16px; font-size: 15px; line-height: 1.55;">
            {{ $greeting }}
        </p>

        <p style="margin: 0 0 20px; font-size: 15px; line-height: 1.6;">
            {{ $bodyLine }}
        </p>

        <p style="margin: 0 0 24px;">
            <a href="{{ $publicUrl }}" style="display: inline-block; background-color: #c32720; color: #ffffff; text-decoration: none; font-weight: bold; font-size: 14px; padding: 10px 18px;">
                {{ $ctaLabel }}
            </a>
        </p>

        <p style="margin: 0 0 12px; font-size: 13px; color: #4b5563;">
            Enlace directo: <a href="{{ $publicUrl }}" style="color: #c32720;">{{ $publicUrl }}</a>
        </p>

        @if (! empty($promoInviteBlock))
            <div style="margin-top: 20px; padding-top: 16px; border-top: 1px solid #e5e7eb; font-size: 14px; line-height: 1.55;">
                {{ $promoInviteBlock }}
            </div>
        @endif

        <p style="margin: 20px 0 0; font-size: 13px; color: #6b7280;">
            Un saludo del equipo editorial de Seven Rock Radio.
        </p>
    </div>
</body>
</html>

