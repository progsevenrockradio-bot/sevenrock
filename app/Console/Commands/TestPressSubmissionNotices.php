<?php

namespace App\Console\Commands;

use App\Models\{NewRelease, Post, PressSubmission};
use App\Services\PressSubmissionNotifications;
use Illuminate\Console\Command;

class TestPressSubmissionNotices extends Command
{
    protected $signature = 'press-submissions:test-notices
        {--to=prog.sevenrockradio@gmail.com : Destinatario exclusivo permitido para la prueba}
        {--stage=both : Etapa: verification, publication o both (solo vista previa)}
        {--submission= : UUID de un fixture de prueba persistente (obligatorio con --send)}
        {--post= : ID de un Post publicado para vista previa o para --create-fixture}
        {--release= : ID de un NewRelease público para vista previa o para --create-fixture}
        {--contact=José Font : Nombre de contacto para el saludo}
        {--check-http : En vista previa, comprueba GET HTTP 200 sobre el enlace público}
        {--create-fixture : Crea un registro persistente de ensayo (requiere --post o --release, no envía correo)}
        {--cleanup-fixture= : Elimina únicamente un registro persistente de ensayo por UUID}
        {--send : Ejecuta un único envío controlado sobre un fixture de ensayo (requiere --confirm=SI, --submission y etapa única)}
        {--confirm= : Debe ser exactamente SI cuando se pasa --send}';

    protected $description = 'Vista previa segura, gestión de fixtures de ensayo y envío único controlado hacia prog.sevenrockradio@gmail.com';

    public function handle(PressSubmissionNotifications $notifier): int
    {
        $cleanupId = trim((string) $this->option('cleanup-fixture'));
        if ($cleanupId !== '') {
            return $this->handleCleanupFixture($cleanupId);
        }

        $requestedTo = (string) $this->option('to');
        $resolvedTo = $notifier->resolveTestRecipient($requestedTo);

        if ($resolvedTo === null) {
            $this->error('Destinatario rechazado (invalid_test_recipient). Solo se permite: '.PressSubmissionNotifications::ALLOWED_TEST_RECIPIENT.'. Sin fallback a contactos reales.');

            return self::FAILURE;
        }

        if ((bool) $this->option('create-fixture')) {
            return $this->handleCreateFixture($notifier);
        }

        $stage = strtolower(trim((string) $this->option('stage')));
        $isSend = (bool) $this->option('send');

        if ($isSend) {
            return $this->handleControlledSend($notifier, $resolvedTo, $stage);
        }

        if (! in_array($stage, ['verification', 'publication', 'both'], true)) {
            $this->error('Etapa no válida. Usa: verification, publication o both.');

            return self::FAILURE;
        }

        $isSynthetic = false;
        $submission = $this->resolvePreviewSubmission($isSynthetic);
        if (! $submission) {
            return self::FAILURE;
        }

        $this->line('=== VISTA PREVIA SEGURA (DRY-RUN · SIN ENVÍO DE CORREOS · SIN CAMBIOS EN BD) ===');
        $this->line('Destinatario exclusivo validado: '.$resolvedTo);
        $this->line('Fixture persistente verificado: '.($isSynthetic ? 'NO (vista previa sintética ilustrativa; no apta para confirmar enlace real)' : 'SÍ (is_test_fixture=true)'));
        $this->line('PRESS_SUBMISSIONS_NOTIFICATIONS_ENABLED='.((bool) config('press_submissions.notifications_enabled') ? 'true' : 'false'));
        $this->line('Referencia del envío: '.$submission->id);
        if ($isSynthetic) {
            $this->warn('Nota: el UUID sintético 00000000-0000-4000-8000-000000000001 es solo ilustrativo. Para probar verificación real usa --create-fixture.');
        }
        $this->newLine();

        $hasError = false;

        if (in_array($stage, ['verification', 'both'], true)) {
            $preview1 = $notifier->previewVerification($submission, $resolvedTo);
            $this->renderPreviewBlock('1. RECEPCIÓN Y CONFIRMACIÓN DE DIRECCIÓN', $preview1);
            if ($preview1['status'] !== 'ready') {
                $hasError = true;
            }
        }

        if (in_array($stage, ['publication', 'both'], true)) {
            $preview2 = $notifier->previewPublication($submission, $resolvedTo, (bool) $this->option('check-http'));
            $this->renderPreviewBlock('2. PUBLICACIÓN CONFIRMADA CON ENLACE PÚBLICO', $preview2);
            if ($preview2['status'] !== 'ready') {
                $hasError = true;
            }
        }

        return $hasError ? self::FAILURE : self::SUCCESS;
    }

    private function handleCreateFixture(PressSubmissionNotifications $notifier): int
    {
        $postId = trim((string) $this->option('post'));
        $releaseId = trim((string) $this->option('release'));

        if (($postId === '') === ($releaseId === '')) {
            $this->error('Para --create-fixture indica exactamente --post=<ID> o --release=<ID>.');

            return self::FAILURE;
        }

        $target = $postId !== '' ? Post::find((int) $postId) : NewRelease::find((int) $releaseId);
        if (! $target) {
            $this->error('No se encontró la ficha destino solicitada.');

            return self::FAILURE;
        }

        $contact = trim((string) $this->option('contact')) ?: 'José Font';
        $fixture = $notifier->createTestFixture($target, $contact);

        $this->info('Fixture persistente de ensayo creado sin tocar R2 ni enviar correos.');
        $this->line('FIXTURE_UUID='.$fixture->id);
        $this->line('Siguiente paso (vista previa): php artisan press-submissions:test-notices --submission='.$fixture->id.' --check-http');

        return self::SUCCESS;
    }

    private function handleCleanupFixture(string $cleanupId): int
    {
        $submission = PressSubmission::find($cleanupId);
        if (! $submission) {
            $this->error('No existe ningún registro con UUID: '.$cleanupId);

            return self::FAILURE;
        }

        if (! $submission->isTestFixture()) {
            $this->error('Rechazado (not_test_fixture): el UUID '.$cleanupId.' corresponde a un envío real y no puede eliminarse como fixture.');

            return self::FAILURE;
        }

        $submission->delete();
        $this->info('Fixture de ensayo eliminado: '.$cleanupId);

        return self::SUCCESS;
    }

    private function handleControlledSend(PressSubmissionNotifications $notifier, string $resolvedTo, string $stage): int
    {
        if ((string) $this->option('confirm') !== 'SI') {
            $this->error('Envío cancelado: --send requiere exactamente --confirm=SI.');

            return self::FAILURE;
        }

        if (! in_array($stage, ['verification', 'publication'], true)) {
            $this->error('En modo --send, --stage debe ser exactamente "verification" o "publication" (nunca "both").');

            return self::FAILURE;
        }

        $submissionId = trim((string) $this->option('submission'));
        if ($submissionId === '') {
            $this->error('En modo --send es obligatorio indicar --submission=<UUID> de un fixture de prueba.');

            return self::FAILURE;
        }

        $submission = PressSubmission::find($submissionId);
        if (! $submission) {
            $this->error('No existe ningún PressSubmission con UUID: '.$submissionId);

            return self::FAILURE;
        }

        if (! $submission->isTestFixture()) {
            $this->error('Bloqueado (not_test_fixture): el UUID '.$submissionId.' pertenece a un envío real. No se modificó ni se envió ningún correo.');

            return self::FAILURE;
        }

        $result = $notifier->processControlledTest($submission, $resolvedTo, $stage);
        $this->line(json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        if (($result['status'] ?? null) === 'sent') {
            $this->info("Envío controlado ({$stage}) completado exclusivamente hacia {$resolvedTo}.");

            return self::SUCCESS;
        }

        $this->warn('No se realizó el envío. Estado devuelto: '.($result['status'] ?? 'unknown'));

        return self::FAILURE;
    }

    private function resolvePreviewSubmission(bool &$isSynthetic): ?PressSubmission
    {
        $submissionId = trim((string) $this->option('submission'));
        if ($submissionId !== '') {
            $existing = PressSubmission::find($submissionId);
            if (! $existing) {
                $this->error('No existe ningún PressSubmission con UUID: '.$submissionId);

                return null;
            }

            if (! $existing->isTestFixture()) {
                $this->error('Bloqueado (not_test_fixture): el UUID '.$submissionId.' pertenece a un envío real y no puede usarse para pruebas.');

                return null;
            }

            $isSynthetic = false;

            return $existing;
        }

        $isSynthetic = true;
        $target = $this->resolvePreviewTarget();
        $contactName = trim((string) $this->option('contact')) ?: 'José Font';

        $artist = 'Seven Rock Radio';
        $title = 'Noticia de prueba';
        $kind = 'news';

        if ($target instanceof NewRelease) {
            $artist = (string) ($target->artist_name ?: 'Artista de prueba');
            $title = (string) ($target->title ?: 'Lanzamiento de prueba');
            $kind = 'release';
        } elseif ($target instanceof Post) {
            $artist = 'Seven Rock Radio';
            $title = (string) ($target->title ?: 'Publicación de prueba');
        }

        $syntheticId = '00000000-0000-4000-8000-000000000001';
        $synthetic = new PressSubmission([
            'id' => $syntheticId,
            'fingerprint' => str_repeat('0', 64),
            'kind' => $kind,
            'artist' => $artist,
            'title' => $title,
            'payload' => [
                'contact_name' => $contactName,
                'email' => PressSubmissionNotifications::ALLOWED_TEST_RECIPIENT,
                'artist' => $artist,
                'title' => $title,
                'private_links' => 'https://www.dropbox.com/scl/fi/prueba/kit-privado.zip?rlkey=no-exponer',
                '_test_fixture' => true,
            ],
            'files' => [],
            'storage_disk' => PressSubmission::TEST_FIXTURE_DISK,
            'storage_prefix' => PressSubmission::TEST_FIXTURE_PREFIX.$syntheticId,
            'status' => 'draft',
            'is_test_fixture' => true,
        ]);

        if ($target) {
            $synthetic->setRelation('target', $target);
        }

        return $synthetic;
    }

    private function resolvePreviewTarget(): Post|NewRelease|null
    {
        $postId = trim((string) $this->option('post'));
        if ($postId !== '') {
            return Post::find((int) $postId);
        }

        $releaseId = trim((string) $this->option('release'));
        if ($releaseId !== '') {
            return NewRelease::find((int) $releaseId);
        }

        $latestPost = Post::published()
            ->whereNotNull('published_at')
            ->where('published_at', '<=', now())
            ->latest('published_at')
            ->first();

        if ($latestPost) {
            return $latestPost;
        }

        return NewRelease::publiclyAccessible()->latest('id')->first();
    }

    private function renderPreviewBlock(string $heading, array $preview): void
    {
        $this->line('------------------------------------------------------------------------');
        $this->info($heading);
        $this->line('Estado: '.$preview['status']);
        $this->line('Para: '.($preview['recipient'] ?? '(bloqueado)'));
        $this->line('Protección enlaces privados: '.($preview['private_links_clean'] ? 'OK (sin fugas)' : 'BLOQUEADO ('.$preview['leak_reason'].')'));
        if (array_key_exists('http_ok', $preview) && $preview['http_ok'] !== null) {
            $this->line('Comprobación HTTP 200: '.($preview['http_ok'] ? 'OK' : 'FALLIDA'));
        }
        $this->line('Asunto: '.($preview['subject'] ?? '(no generado)'));
        if (! empty($preview['link'])) {
            $this->line('Enlace incluido: '.$preview['link']);
        }
        $this->line('Cuerpo:');
        $this->line($preview['text'] ?? '(sin cuerpo)');
        $this->newLine();
    }
}
