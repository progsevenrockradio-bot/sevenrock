# Navidad con actitud: calendario y galería

## Alcance

Preparado en una copia aislada a partir de `91d18923feab0b5df2de1f75ef4a260c4b100e33`.
Integrado posteriormente sobre `3dcd661e1e5883a7bb26e9c5cea053a59234d345`, conservando la separación y automatización de noticias.
No modifica la carpeta activa de casa ni producción. No requiere migraciones ni cron.

- 2/12/2026: Lemmy Kilmister abre el carrusel durante 10 segundos.
- 3/12/2026: Freddie Mercury reemplaza esa apertura; Lemmy permanece en la galería.
- Se conserva la configuración guardada de apertura/cierre y los grupos intermedios. Solo se sustituye la apertura al renderizar.
- El calendario usa Europe/Madrid. El reloj ambiental del hero sigue siendo local al visitante.
- Tras el 6/1/2027 vuelve la apertura habitual; los homenajes publicados siguen disponibles en el archivo.
- La galería abre la imagen completa en un diálogo con Escape, foco contenido y devolución del foco. Pausa el carrusel durante la ampliación.
- La vista previa se encuentra en `/navidad/vista-previa`, exclusivamente con APP_ENV=local. Los enlaces públicos de los homenajes no admiten fechas simuladas.

## Imágenes y fuentes

Archivos WebP completos y miniaturas en `storage/app/private/christmas-gallery/2026/`.
No copiarlos a `public/`, al disco público ni a una URL pública de CDN: la ruta del controlador es quien comprueba la fecha antes de servirlos.
Las ilustraciones son homenajes ficticios, no fotografías de acontecimientos reales ni patrocinios.
Lemmy: traducción de su lema, acreditado en entrevista de Classic Rock.
Freddie: fragmento traducido de una canción de Queen; no se atribuye como cita personal de Freddie.
Los créditos y enlaces exactos se conservan en config/christmas_gallery.php.

Para agregar otra portada: preparar WebP y miniatura privados y añadir una entrada completa al calendario con fecha, artista, dedicatoria, atribución y fuente verificada. Las entradas futuras no salen en HTML/JSON, miniaturas, enlaces ni respuestas de imagen.

## Integración después del trabajo de Antigravity

No sustituir carpetas ni hacer checkout de esta rama sobre el trabajo pendiente. Integrar el commit revisando los cambios mínimos en SiteController, home, hero, rutas y los dos imports; pueden coincidir con la separación de noticias pendiente.
La protección de la ruta heredada `/storage/{path}` impide salir de app/public mediante rutas relativas, para no saltarse el control de publicación de portadas privadas.
Los archivos de la vista previa y el servidor temporal no son un acceso administrativo ni usan cuentas de producción.

Antes de desplegar: pruebas de ChristmasGalleryTest y HeroSequenceTest; compilar Vite en el checkout integrado. Respaldar y desplegar mediante design:protect cuando José lo autorice. Incluir expresamente los cuatro WebP privados en el destino y conservar permisos de lectura para PHP. Excluir .env y servidor de pruebas. Si falta un archivo, la entrada no se publica.
No almacenar en CDN cachés compartidas de /navidad/estado ni /navidad/imagen; respuestas privadas no-store. Si hay una regla de caché total para la portada, excluirla durante la campaña o garantizar purga en el cambio de día: la comprobación al cargar actualiza la portada, pero es preferible servir el HTML del día desde el principio.

## Comprobaciones realizadas

- 10 pruebas focalizadas / 97 aserciones: calendario de Madrid y cambio UTC, imagen futura y miniatura bloqueadas, ruta de almacenamiento fuera de raíz bloqueada, galería sin metadatos futuros, secuencia del carrusel, regreso tras Reyes y desactivación.
- Vite compilado en la copia aislada de casa.
- Chrome real independiente: apertura Lemmy, solo una miniatura, sin Freddie en DOM, imagen futura HTTP 404; diálogo con foco en Cerrar, Escape y foco devuelto; carrusel pausado con diálogo; escritorio y móvil sin desbordamiento.
- Capturas locales de escritorio, móvil y ampliación en .private/screenshots. La comprobación de cambio de día se realiza con reloj de pruebas en PHP, sin exponer un cambio de fecha público.

Pendiente: revisión visual de José e integración coordinada con Antigravity antes de producción. No se ha desplegado.
