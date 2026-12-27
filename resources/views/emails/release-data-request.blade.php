<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Completa tu lanzamiento en Seven Rock Radio</title>
</head>
<body style="margin:0;padding:0;background-color:#0a0a0b;color:#dcdcdc;font-family:Arial,Helvetica,sans-serif;">
    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background-color:#0a0a0b;padding:28px 16px;">
        <tr>
            <td align="center">
                <table role="presentation" width="600" cellspacing="0" cellpadding="0" style="max-width:600px;width:100%;background-color:#101012;border:1px solid #2b2b2b;border-radius:8px;overflow:hidden;">
                    <tr>
                        <td style="background-color:#c32720;padding:18px 24px;">
                            <div style="font-size:12px;letter-spacing:2px;text-transform:uppercase;color:#ffffff;font-weight:bold;">
                                Seven Rock Radio · Nuevos Lanzamientos
                            </div>
                        </td>
                    </tr>
                    <tr>
                        <td style="padding:26px 24px;font-size:14px;line-height:1.6;color:#dcdcdc;">
                            <p style="margin:0 0 14px 0;">Hola,</p>
                            <p style="margin:0 0 16px 0;">
                                Hemos recibido la propuesta del lanzamiento
                                <strong>«{{ $newRelease->title }}»</strong> de <strong>{{ $newRelease->artist_name }}</strong>.
                                Para poder completar su ficha antes de la revisión editorial de la radio, únicamente nos faltan los siguientes datos o materiales:
                            </p>

                            <div style="margin:0 0 20px 0;padding:14px 18px;background-color:#151515;border-left:3px solid #c32720;border-radius:4px;">
                                <ul style="margin:0;padding-left:18px;color:#f3f3f3;">
                                    @foreach ($dataRequest->requestedFieldLabels() as $label)
                                        <li style="margin:6px 0;">{{ $label }}</li>
                                    @endforeach
                                </ul>
                            </div>

                            <p style="margin:0 0 22px 0;text-align:center;">
                                <a href="{{ $completionUrl }}"
                                   style="display:inline-block;padding:13px 26px;background-color:#c32720;color:#ffffff;text-decoration:none;font-weight:bold;font-size:14px;border-radius:6px;letter-spacing:0.5px;">
                                    Completar mi lanzamiento
                                </a>
                            </p>

                            <p style="margin:0 0 12px 0;font-size:13px;color:#b5b5b5;">
                                Este enlace es privado, está limitado exclusivamente a este lanzamiento, no requiere crear ninguna cuenta y caduca el
                                <strong>{{ $dataRequest->expires_at?->timezone(config('app.timezone', 'Europe/Madrid'))->format('d/m/Y H:i') }}</strong>.
                            </p>

                            <p style="margin:0 0 12px 0;font-size:13px;color:#b5b5b5;">
                                Si lo prefieres, también puedes <strong>responder directamente a este correo</strong> adjuntando la imagen de portada o el audio MP3, o indicando los datos pendientes
                                (conserva la referencia <strong style="color:#dcdcdc;">[{{ $dataRequest->request_code }}]</strong> en el asunto).
                            </p>

                            <p style="margin:18px 0 0 0;font-size:12px;color:#7b7b7b;">
                                Referencia interna: {{ $dataRequest->request_code }}
                            </p>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>

