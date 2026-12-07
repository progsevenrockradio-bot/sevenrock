<?php

namespace App\Services;

use App\Models\{PressSubmission, Post, NewRelease};
use Illuminate\Support\Facades\{Cache, Crypt, DB, Storage};
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PressSubmissionService
{
    public function ready(): bool
    {
        if (! config('press_submissions.enabled') || ! config('press_submissions.private_bucket_verified')) {
            return false;
        }
        $disk = config('filesystems.disks.r2_private', []);
        return ! empty($disk['bucket']) && ! empty($disk['key']) && ! empty($disk['secret'])
            && ! empty($disk['endpoint']) && empty($disk['url'])
            && $disk['bucket'] !== config('filesystems.disks.r2.bucket');
    }

    public function token(): string
    {
        return Crypt::encryptString(json_encode(['id' => (string) Str::uuid(), 'at' => time()]));
    }

    public function receive(array $data, array $files): PressSubmission
    {
        abort_unless($this->ready(), 503, 'El formulario está temporalmente en preparación. Puedes enviarnos el material por correo.');
        try {
            $token = json_decode(Crypt::decryptString($data['submission_token']), true, 8, JSON_THROW_ON_ERROR);
            if (! Str::isUuid($token['id'] ?? '') || ($token['at'] ?? 0) < time() - 86400 || ($token['at'] ?? PHP_INT_MAX) > time() + 60) {
                throw new \RuntimeException('expired');
            }
        } catch (\Throwable) {
            throw ValidationException::withMessages(['submission_token' => 'La sesión del formulario ha caducado. Recarga la página y vuelve a enviarlo.']);
        }
        unset($data['submission_token'], $data['website'], $data['attachments']);
        $data['email'] = strtolower(trim($data['email']));
        $data['received_at'] = now()->toIso8601String();
        $hashData = $data;
        unset($hashData['received_at']);
        $hashData['files'] = array_map(fn ($f) => hash_file('sha256', $f->getRealPath()), $files);
        $hash = hash('sha256', json_encode($hashData, JSON_UNESCAPED_UNICODE));

        return Cache::lock('press-submit:'.$token['id'], 90)->block(5, function () use ($data, $files, $hash, $token): PressSubmission {
            if ($existing = PressSubmission::where('fingerprint', $hash)->first()) {
                return $existing;
            }
            // A replayed token with different content must never overwrite its first delivery.
            if (PressSubmission::find($token['id'])) {
                throw ValidationException::withMessages(['submission_token' => 'Este formulario ya se envió. Recarga la página para iniciar otro envío.']);
            }
            $prefix = 'prensa/envios/'.now('Europe/Madrid')->format('Y/m').'/'.$token['id'];
            $disk = Storage::disk('r2_private');
            $written = [];
            $manifest = [];
            try {
                foreach ($files as $file) {
                    $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($file->getRealPath());
                    $ext = match ($mime) {
                        'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'application/pdf' => 'pdf',
                        default => throw ValidationException::withMessages(['attachments' => 'El contenido de uno de los archivos no corresponde a un formato permitido.']),
                    };
                    $path = $prefix.'/'.Str::uuid().'.'.$ext;
                    $written[] = $path;
                    $stream = fopen($file->getRealPath(), 'rb');
                    try {
                        $ok = $disk->put($path, $stream, ['visibility' => 'private', 'ContentType' => $mime]);
                    } finally { if (is_resource($stream)) fclose($stream); }
                    if (! $ok) throw new \RuntimeException('private_upload_failed');
                    if ($disk->size($path) !== $file->getSize()) throw new \RuntimeException('private_upload_size_mismatch');
                    $manifest[] = ['path' => $path, 'name' => Str::limit(basename(str_replace('\\', '/', $file->getClientOriginalName())), 150, ''), 'mime' => $mime, 'size' => $file->getSize(), 'sha256' => hash_file('sha256', $file->getRealPath())];
                }
                $path = $prefix.'/submission.json';
                $written[] = $path;
                if (! $disk->put($path, json_encode(['submission' => $data, 'files' => $manifest], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), ['visibility' => 'private', 'ContentType' => 'application/json'])) {
                    throw new \RuntimeException('private_manifest_failed');
                }
                $submission = DB::transaction(fn () => PressSubmission::create([
                    'id' => $token['id'], 'fingerprint' => $hash, 'kind' => $data['kind'],
                    'artist' => $data['artist'], 'title' => $data['title'], 'payload' => $data,
                    'files' => $manifest, 'storage_disk' => 'r2_private', 'storage_prefix' => $prefix,
                    'status' => 'pending_review',
                ]));
            } catch (\Throwable $e) {
                // No successful acknowledgement until ALL objects and the DB record are durable.
                foreach ($written as $path) { try { $disk->delete($path); } catch (\Throwable) {} }
                throw $e;
            }
            return $submission;
        });
    }

    /** The editor starts a draft; never treat an anonymous web submission as an authenticated agency. */
    public function makeDraft(PressSubmission $submission, int $editorId): \Illuminate\Database\Eloquent\Model
    {
        return DB::transaction(function () use ($submission, $editorId) {
            $s = PressSubmission::whereKey($submission->id)->lockForUpdate()->firstOrFail();
            if ($s->target) return $s->target;
            if ($s->kind === 'correction') {
                throw ValidationException::withMessages(['submission' => 'Las rectificaciones deben revisarse sobre la publicación original; no se crea otra noticia.']);
            }
            $p = $s->payload;
            $body = \App\Support\ReleasePublicContentPolicy::sanitizePublicReview($p['body']);
            if (mb_strlen(trim(strip_tags($body))) < 80) {
                throw ValidationException::withMessages(['submission' => 'Falta contenido editorial suficiente después de retirar la información privada. Revisa la fuente antes de preparar el borrador.']);
            }
            $slug = Str::slug($s->title.'-'.$s->artist).'-'.substr($s->id, 0, 8);
            if ($s->kind === 'release') {
                $target = NewRelease::create([
                    'title' => $s->title, 'artist_name' => $s->artist, 'slug' => $slug,
                    'release_type' => $p['release_type'] ?? 'other', 'released_at' => $p['released_at'] ?? null,
                    'proposal_summary' => $p['body'], 'description' => $body, 'is_active' => false,
                    'review_status' => NewRelease::REVIEW_PENDING, 'show_in_feed' => false,
                    'origin' => 'press_form', 'received_at' => $s->created_at,
                    'is_embargo_active' => ! empty($p['embargo']),
                    'usage_conditions' => ! empty($p['embargo']) ? 'Embargo declarado: '.$p['embargo'] : null,
                    'cover_permission_credit' => $p['image_credit'] ?? null,
                    // author_email intentionally absent: this module owns the confirmation outbox.
                ]);
            } else {
                $target = Post::create([
                    'title' => $s->title, 'slug' => $slug,
                    'content' => nl2br(e($body)), 'excerpt' => Str::limit($body, 200),
                    'status' => 'draft', 'is_published' => false,
                    'author' => 'Seven Rock Radio', 'source_name' => 'Formulario de prensa',
                ]);
            }
            $s->update(['target_type' => $target->getMorphClass(), 'target_id' => $target->getKey(), 'status' => 'draft']);
            if (class_exists(\App\Services\PressMaterials\PressMaterialRegistryService::class)) {
                app(\App\Services\PressMaterials\PressMaterialRegistryService::class)->registerForDelivery($target,
                    app(\App\Services\PressMaterials\PressMaterialLinkExtractor::class)->extract(($p['private_links'] ?? '')."\n".($p['public_links'] ?? '')."\n".$p['body']));
            }
            return $target;
        });
    }
}
