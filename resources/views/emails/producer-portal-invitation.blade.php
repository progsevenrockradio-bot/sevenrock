<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Acceso al Portal de Productores · {{ $programName }}</title>
</head>
<body style="margin:0;padding:0;background-color:#0f0f12;font-family:'Open Sans',Arial,Helvetica,sans-serif;color:#e5e5e5;line-height:1.6;">
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background-color:#0f0f12;padding:24px 12px;">
        <tr>
            <td align="center">
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:620px;background-color:#151518;border:1px solid #2a2a30;border-radius:10px;overflow:hidden;">
                    <tr>
                        <td style="background-color:#101012;border-bottom:3px solid #c32720;padding:24px 28px;">
                            <div style="font-size:11px;letter-spacing:2px;text-transform:uppercase;color:#c32720;font-weight:bold;">
                                Seven Rock Radio · Portal de Productores
                            </div>
                            <h1 style="margin:8px 0 0 0;font-size:22px;line-height:1.3;color:#ffffff;font-weight:700;">
                                Bienvenida al Portal de Productores
                            </h1>
                            <p style="margin:6px 0 0 0;font-size:14px;color:#b8b8c0;">
                                Acceso confirmado para el programa <strong style="color:#ffffff;">{{ $programName }}</strong>
                            </p>
                        </td>
                    </tr>

                    <tr>
                        <td style="padding:26px 28px;font-size:14px;color:#dcdcdc;">
                            <p style="margin:0 0 14px 0;">
                                Hola{{ $recipientName !== '' ? ' ' . $recipientName : '' }},
                            </p>

                            <p style="margin:0 0 16px 0;">
                                Te damos la bienvenida al <strong>Portal de Productores de Seven Rock Radio</strong>.
                                Confirmamos que tu correo <strong>{{ $recipientEmail }}</strong> ya está autorizado
                                exclusivamente para gestionar y entregar los episodios de <strong>{{ $programName }}</strong>.
                            </p>

                            @if ($needsPasswordSetup)
                                <div style="margin:20px 0;padding:18px 20px;background-color:#1c1c21;border:1px solid #303038;border-radius:8px;">
                                    <p style="margin:0 0 10px 0;font-size:14px;color:#ffffff;font-weight:700;">
                                        Paso previo: crea tu contraseña personal
                                    </p>
                                    <p style="margin:0 0 14px 0;font-size:13px;color:#cccccc;">
                                        Para activar tu cuenta por primera vez, pulsa el siguiente botón y define tu propia contraseña segura (mínimo 10 caracteres). Por seguridad, nunca enviamos contraseñas por correo.
                                    </p>
                                    <p style="margin:0 0 14px 0;">
                                        <a href="{{ $passwordSetupUrl ?: '#enlace-seguro-se-genera-al-enviar' }}"
                                           style="display:inline-block;padding:12px 22px;background-color:#c32720;color:#ffffff;text-decoration:none;font-weight:700;border-radius:6px;font-size:14px;">
                                            Establecer mi contraseña
                                        </a>
                                    </p>
                                    @if ($isPreview)
                                        <p style="margin:0 0 8px 0;font-size:12px;color:#fbbf24;">
                                            <em>Vista previa: el enlace único de creación de contraseña se generará al pulsar «Enviar invitación».</em>
                                        </p>
                                    @endif
                                    <p style="margin:0;font-size:12px;color:#a1a1aa;">
                                        Este enlace tiene una vigencia real de <strong>{{ $expireMinutes }} minutos</strong> desde el envío.
                                        Si caduca antes de usarlo, puedes solicitar uno nuevo en cualquier momento desde
                                        <a href="{{ $recoveryUrl }}" style="color:#ff6b63;text-decoration:underline;">{{ $recoveryUrl }}</a>
                                        (opción «¿Olvidaste tu contraseña?» en la pantalla de acceso).
                                    </p>
                                </div>
                            @else
                                <div style="margin:20px 0;padding:18px 20px;background-color:#1c1c21;border:1px solid #303038;border-radius:8px;">
                                    <p style="margin:0 0 10px 0;font-size:14px;color:#ffffff;font-weight:700;">
                                        Tu cuenta ya existe en el portal
                                    </p>
                                    <p style="margin:0 0 10px 0;font-size:13px;color:#cccccc;">
                                        Hemos conservado tu contraseña actual sin cambios. Puedes iniciar sesión directamente con tu correo <strong>{{ $recipientEmail }}</strong> y tu contraseña habitual.
                                    </p>
                                    <p style="margin:0;font-size:12px;color:#a1a1aa;">
                                        Si no recuerdas tu contraseña, puedes solicitar un enlace de recuperación seguro (con vigencia de {{ $expireMinutes }} minutos) en
                                        <a href="{{ $recoveryUrl }}" style="color:#ff6b63;text-decoration:underline;">{{ $recoveryUrl }}</a>.
                                    </p>
                                </div>
                            @endif

                            <div style="margin:20px 0;padding:14px 18px;background-color:#101012;border-left:3px solid #c32720;border-radius:4px;">
                                <div style="font-size:12px;text-transform:uppercase;letter-spacing:1px;color:#a1a1aa;margin-bottom:4px;">
                                    Enlace permanente de acceso al portal
                                </div>
                                <a href="{{ $portalUrl }}" style="font-size:15px;font-weight:700;color:#ffffff;text-decoration:underline;">
                                    {{ $portalUrl }}
                                </a>
                                <div style="font-size:12px;color:#a1a1aa;margin-top:4px;">
                                    Guarda esta dirección en tus favoritos para futuras entregas.
                                </div>
                            </div>

                            <h2 style="margin:24px 0 12px 0;font-size:16px;color:#ffffff;font-weight:700;">
                                Cómo entregar tu episodio paso a paso
                            </h2>

                            <ol style="margin:0 0 18px 0;padding-left:20px;color:#dcdcdc;font-size:14px;">
                                <li style="margin-bottom:10px;">
                                    <strong>Inicia sesión en el portal:</strong> entra en
                                    <a href="{{ $portalUrl }}" style="color:#ff6b63;text-decoration:underline;">{{ $portalUrl }}</a>
                                    con tu correo autorizado y tu contraseña.
                                </li>
                                <li style="margin-bottom:10px;">
                                    <strong>Crea tu entrega:</strong> pulsa <strong>«Nueva entrega»</strong> (o «Entregar episodio» junto a {{ $programName }}), revisa el <strong>número de episodio</strong> y la <strong>fecha de emisión</strong>, y completa los datos solicitados.
                                </li>
                                <li style="margin-bottom:10px;">
                                    <strong>Selecciona tu archivo MP3 y espera a que termine la subida:</strong> elige el audio definitivo y <strong>espera a que la subida se complete al 100%</strong> antes de enviar la entrega.
                                </li>
                                <li style="margin-bottom:10px;">
                                    <strong>Elige cómo guardar o enviar:</strong>
                                    <ul style="margin:6px 0 0 0;padding-left:18px;color:#cccccc;">
                                        <li style="margin-bottom:4px;"><strong>«Guardar borrador»</strong> conserva tu avance para retomarlo después, sin avisar al equipo editorial.</li>
                                        <li><strong>«Enviar a revisión editorial»</strong> entrega tu episodio para que el equipo de Seven Rock Radio lo revise.</li>
                                    </ul>
                                </li>
                                <li style="margin-bottom:10px;">
                                    <strong>Sigue tu entrega:</strong> desde el historial puedes abrir <strong>«Ver estado»</strong> en cualquier episodio para comprobar en qué etapa está y atender posibles observaciones del equipo.
                                </li>
                            </ol>

                            <p style="margin:0 0 14px 0;font-size:13px;color:#cccccc;">
                                <strong>Plazos de entrega:</strong> recuerda consultar siempre el plazo límite que muestra el portal para cada entrega antes de enviar tu archivo.
                            </p>

                            <div style="margin:18px 0 22px 0;padding:14px 16px;background-color:#261717;border:1px solid #5c2424;border-radius:6px;font-size:13px;color:#fecaca;">
                                <strong>Importante:</strong> Enviar a revisión no significa que el episodio esté aprobado ni programado para emisión.
                            </div>

                            <p style="margin:0;font-size:13px;color:#a1a1aa;">
                                Un saludo,<br>
                                <strong style="color:#e5e5e5;">Equipo de Seven Rock Radio</strong>
                            </p>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
