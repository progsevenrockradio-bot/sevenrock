<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Post;
use App\Models\PostTaxonomy;
use App\Services\AuditTrailService;
use App\Services\FileUploadService;
use App\Support\EditorialClassification;
use App\Support\WordPressContent;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Illuminate\Database\Eloquent\Model;

class PostController extends Controller
{
    public function index(): View
    {
        return view('admin.posts.index', [
            'posts' => Post::query()->orderByDesc('published_at')->paginate(15),
        ]);
    }

    public function create(): View
    {
        $latestPost = Post::query()
            ->whereNotNull('author_email')
            ->where('author_email', '!=', '')
            ->orderByDesc('id')
            ->first();

        $post = new Post([
            'published_at' => now(),
            'categories' => [],
            'tags' => [],
            'content' => [],
            'is_published' => true,
            'author_email' => $latestPost?->author_email,
            'notification_sender' => $latestPost?->notification_sender,
            'timezone' => $latestPost?->timezone ?? 'Europe/Madrid',
        ]);

        return view('admin.posts.create', [
            'post' => $post,
            'editorBlocks' => [
                ['type' => 'paragraph', 'value' => ''],
            ],
            'editorialClassification' => EditorialClassification::resolve($post),
            'categoriesSuggestions' => $this->taxonomySuggestions(PostTaxonomy::TYPE_CATEGORY),
            'tagsSuggestions' => $this->taxonomySuggestions(PostTaxonomy::TYPE_TAG),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        try {
            $data = $this->validated($request);
            $categories = $data['categories'];
            $tags = $data['tags'];
            unset($data['_editorial_type_changed']);
            $data['slug'] = $data['slug'] ?: Str::slug($data['title']);
            $data['featured_image'] = $this->resolveImage($request, null, $data['featured_image'] ?? null);
            $data = $this->persistableAttributes($data);

            // Validar seguridad editorial si el post simulado o manual trae procedencia de correo
            $tempPost = new Post($data);
            if ($tempPost->isFromEmailPipeline()) {
                $this->validateEditorialRestrictions($tempPost, $data);
            }

            $post = Post::query()->create($data);
            $this->syncTaxonomies($post, $categories, $tags);

            return redirect()->route('admin.posts.index')->with('status', 'Post created.');
        } catch (\Throwable $exception) {
            if ($exception instanceof ValidationException) {
                throw $exception;
            }

            Log::error('Error al crear post', [
                'exception' => $exception,
                'input' => $request->except(['featured_image_file']),
            ]);

            return back()
                ->withInput()
                ->withErrors(['general' => 'No se pudo crear el post: ' . $exception->getMessage()]);
        }
    }

    public function edit(Post $post): View
    {
        $post->loadMissing(['taxonomies', 'sanitizedMeta']);

        if ($post->published_at) {
            $post->published_at = $post->published_at->timezone($post->timezone ?? 'Europe/Madrid');
        }

        return view('admin.posts.edit', [
            'post' => $post,
            'editorBlocks' => WordPressContent::toEditorBlocks($post->content ?? []),
            'editorialClassification' => EditorialClassification::resolve($post),
            'categoriesText' => implode(', ', $this->taxonomyNames($post, PostTaxonomy::TYPE_CATEGORY, 'categories')),
            'tagsText' => implode(', ', $this->taxonomyNames($post, PostTaxonomy::TYPE_TAG, 'tags')),
            'categoriesSuggestions' => $this->taxonomySuggestions(PostTaxonomy::TYPE_CATEGORY),
            'tagsSuggestions' => $this->taxonomySuggestions(PostTaxonomy::TYPE_TAG),
        ]);
    }

    public function update(Request $request, Post $post): RedirectResponse
    {
        try {
            return DB::transaction(function () use ($request, $post) {
                // Bloqueo pesimista para evitar condiciones de carrera en concurrencia
                $lockedPost = Post::lockForUpdate()->with(['taxonomies', 'sanitizedMeta'])->findOrFail($post->id);

                $data = $this->validated($request, $lockedPost->id, $lockedPost);
                $categories = $data['categories'];
                $tags = $data['tags'];
                $typeChangeAudit = $data['_editorial_type_changed'] ?? null;
                unset($data['_editorial_type_changed']);
                $data['slug'] = $data['slug'] ?: Str::slug($data['title']);
                $previousImage = trim((string) ($lockedPost->getRawOriginal('featured_image') ?: ($lockedPost->featured_image ?? '')));
                $data['featured_image'] = $this->resolveImage($request, $lockedPost->featured_image, $data['featured_image'] ?? null);
                $resolvedImage = trim((string) ($data['featured_image'] ?? ''));
                if ($request->hasFile('featured_image_file') || ($resolvedImage !== '' && $resolvedImage !== $previousImage)) {
                    $data['image_focal_mode'] = 'auto';
                    $data['image_focal_x'] = null;
                    $data['image_focal_y'] = null;
                }
                $data = $this->persistableAttributes($data);

                // Si el post procede de la ingesta editorial de correo, exigir las compuertas editoriales
                if ($lockedPost->isFromEmailPipeline()) {
                    $this->validateEditorialRestrictions($lockedPost, $data);
                }

                $lockedPost->update($data);
                $this->syncTaxonomies($lockedPost, $categories, $tags);

                // Registrar modificación manual para que la recuperación automática nunca sobrescriba ediciones humanas
                if ($lockedPost->sanitizedMeta && Schema::hasColumn('email_post_sanitized_meta', 'manually_modified_at')) {
                    $lockedPost->sanitizedMeta->manually_modified_at = now();
                    $lockedPost->sanitizedMeta->save();
                }

                if (is_array($typeChangeAudit)) {
                    app(AuditTrailService::class)->recordModel(
                        event: 'editorial_type_changed',
                        model: $lockedPost,
                        before: ['classification' => $typeChangeAudit['before']],
                        after: ['classification' => EditorialClassification::resolve($lockedPost->fresh(['taxonomies', 'sanitizedMeta'])), 'categories' => $categories],
                        context: ['actor_id' => auth()->id()]
                    );
                }

                return redirect()->route('admin.posts.index')->with('status', 'Post updated.');
            });
        } catch (\Throwable $exception) {
            if ($exception instanceof ValidationException) {
                throw $exception;
            }

            Log::error('Error al actualizar post', [
                'post_id' => $post->id,
                'exception' => $exception,
                'input' => $request->except(['featured_image_file']),
            ]);

            return back()
                ->withInput()
                ->withErrors(['general' => 'No se pudo actualizar el post: ' . $exception->getMessage()]);
        }
    }

    /**
     * Aplica a posts de correo las mismas restricciones de seguridad, embargo e incidencias que la bandeja.
     *
     * @param array<string, mixed> $proposedAttributes
     * @throws ValidationException
     */
    protected function validateEditorialRestrictions(Post $post, array $proposedAttributes): void
    {
        $targetStatus = $proposedAttributes['status'] ?? $post->status;
        $targetIsPublished = filter_var($proposedAttributes['is_published'] ?? $post->is_published, FILTER_VALIDATE_BOOLEAN);

        // Si el post ni está publicado ni se propone para publicarse o programarse, no se bloquea como borrador
        $isAttemptingPublishOrSchedule = $targetIsPublished || in_array($targetStatus, ['published', 'scheduled'], true);
        if (!$isAttemptingPublishOrSchedule) {
            return;
        }

        // 1. Incidencias editoriales pendientes de resolución
        if ($post->exists && $post->incidents()->where('resolution_status', 'pending_review')->exists()) {
            throw ValidationException::withMessages([
                'status' => 'No se puede publicar ni programar: tiene incidencias o rectificaciones editoriales pendientes de resolución.',
            ]);
        }

        // 2. Determinar la fecha objetivo de publicación
        // Regla: Publicación inmediata o mantenimiento de publicación actual evalúa con now().
        // Programación evalúa con la fecha futura propuesta y validada.
        $targetEvalDate = now();
        if ($targetStatus === 'scheduled') {
            if (empty($proposedAttributes['published_at'])) {
                throw ValidationException::withMessages([
                    'published_at' => 'Se requiere una fecha y hora futura para programar la publicación.',
                ]);
            }
            $targetEvalDate = $proposedAttributes['published_at'] instanceof Carbon
                ? $proposedAttributes['published_at']
                : Carbon::parse($proposedAttributes['published_at']);
        }

        // 3. Verificación de Estado de Seguridad en Metadata
        $meta = $post->sanitizedMeta;
        if ($meta) {
            // Retenciones técnicas / incidencias no son embargos temporales y no se liberan por fecha
            if (in_array($meta->security_status, ['held_security', 'rejected'], true)) {
                throw ValidationException::withMessages([
                    'status' => "Publicación bloqueada: el contenido se encuentra retenido cautelarmente por seguridad editorial ({$meta->security_status}). Requiere resolución técnica o editorial expresa.",
                ]);
            }

            // Verificación de Embargo Activo
            if ($meta->is_embargo_active) {
                // Embargo sin fecha precisa (indefinido/centinela)
                if ($meta->embargo_until === null) {
                    throw ValidationException::withMessages([
                        'status' => 'Publicación bloqueada: el material está bajo embargo indefinido o sin fecha confirmada. Requiere resolución expresa.',
                    ]);
                }

                if ($targetStatus === 'published' && now()->lt($meta->embargo_until)) {
                    $embargoStr = $meta->embargo_until->timezone(config('app.timezone', 'Europe/Madrid'))->format('d/m/Y H:i');
                    throw ValidationException::withMessages([
                        'status' => "Publicación bloqueada: el material está bajo embargo hasta el {$embargoStr}. Debe programarse para una fecha posterior.",
                    ]);
                }

                if ($targetStatus === 'scheduled' && $targetEvalDate->lt($meta->embargo_until)) {
                    $embargoStr = $meta->embargo_until->timezone(config('app.timezone', 'Europe/Madrid'))->format('d/m/Y H:i');
                    throw ValidationException::withMessages([
                        'published_at' => "La fecha programada no puede ser anterior al levantamiento del embargo ({$embargoStr}).",
                    ]);
                }
            }
        }

        // 4. Validación del estado propuesto en memoria con EmailSafetyValidator
        // Creamos una copia en memoria con los atributos propuestos para validar el contenido FINAL
        $evalPost = clone $post;
        $evalPost->fill($proposedAttributes);

        $safetyValidator = app(\App\Services\EmailSafetyValidator::class);
        $safetyReport = $safetyValidator->validatePost($evalPost, $targetEvalDate, [
            'require_cover_image' => true,
            'image_context' => \App\Models\AuthorizedImageOrigin::SCOPE_MANUAL_EDITORIAL,
        ]);

        if (!$safetyReport['is_safe']) {
            $violations = implode('; ', $safetyReport['violations']);
            throw ValidationException::withMessages([
                'content_text' => "Publicación rechazada por motivos de seguridad editorial: {$violations}",
            ]);
        }
    }
    public function destroy(Post $post): RedirectResponse
    {
        abort_unless(auth()->user()?->hasAdminAccess(),403);
        app(\App\Services\ContentTrashService::class)->move($post);

        return redirect()->route('admin.posts.index')->with('status', 'Contenido enviado a la papelera; archivos conservados.');
    }

    public function retryImage(Post $post, \App\Services\PostImageResolver $resolver): RedirectResponse
    {
        $result = $resolver->retryPostImage($post);

        if ($result['success']) {
            return back()->with('status', $result['message']);
        }

        return back()->withErrors(['image_retry' => $result['message']]);
    }

    public function uploadMedia(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'image' => ['nullable', 'image', 'max:6144'],
            'images' => ['nullable', 'array', 'max:10'],
            'images.*' => ['image', 'max:6144'],
        ]);

        $urls = [];

        if ($request->hasFile('image')) {
            $urls[] = $this->storeContentImage($request->file('image'));
        }

        foreach ($request->file('images', []) as $file) {
            $urls[] = $this->storeContentImage($file);
        }

        return response()->json([
            'data' => [
                'url' => $urls[0] ?? null,
                'urls' => $urls,
            ],
        ]);
    }

    private function validated(Request $request, ?int $ignoreId = null, ?Post $existingPost = null): array
    {
        $slug = $request->filled('slug')
            ? Str::slug($request->input('slug'))
            : Str::slug($request->input('title') ?? '');
        $request->merge(['slug' => $slug]);

        $rawFeaturedImage = $request->input('featured_image');
        if (is_string($rawFeaturedImage) && trim($rawFeaturedImage) !== '') {
            $trimmedImage = trim($rawFeaturedImage);
            $parsedUrl = parse_url($trimmedImage);
            $host = strtolower($parsedUrl['host'] ?? '');
            $path = strtolower($parsedUrl['path'] ?? '');

            // 1. Detectar páginas web interactivas / HTML de Facebook y redes sociales
            $isSocialPage = false;
            if (str_contains($host, 'facebook.com') || str_contains($host, 'fb.com')) {
                // Las páginas de Facebook (/photo, /photo.php, /permalink, /story, etc.) son HTML, no imágenes directas de CDN (.fbcdn.net)
                if (! str_contains($host, 'fbcdn.net') || str_starts_with($path, '/photo') || str_starts_with($path, '/permalink') || str_starts_with($path, '/story') || str_starts_with($path, '/posts')) {
                    $isSocialPage = true;
                }
            } elseif (str_contains($host, 'instagram.com') && (str_starts_with($path, '/p/') || str_starts_with($path, '/reel/') || str_starts_with($path, '/tv/'))) {
                $isSocialPage = true;
            } elseif (str_contains($host, 'twitter.com') || str_contains($host, 'x.com')) {
                $isSocialPage = true;
            }

            if ($isSocialPage) {
                $safetyValidator = app(\App\Services\EmailSafetyValidator::class);
                $msg = 'La URL introducida corresponde a una página de Facebook o red social, no a un archivo directo de imagen (.jpg, .png, etc.). Debe ingresar el enlace directo al archivo de imagen o subir una imagen desde su equipo.';
                session()->flash('image_rejection', $safetyValidator->buildImageRejectionReason(
                    code: 'invalid_image_content',
                    category: 'technical',
                    title: 'Contenido que no es una imagen válida',
                    message: $msg,
                    failedCheck: 'Enlace directo a archivo de imagen (se detectó una página web de red social)',
                    suggestedAction: 'Descarga la imagen y súbela desde tu equipo, o usa un enlace directo desde un origen autorizado.',
                    canRetry: false,
                    url: $trimmedImage,
                ));

                throw ValidationException::withMessages([
                    'featured_image' => $msg,
                ]);
            }

            // Las URLs remotas sin extensión se validan más abajo por host autorizado,
            // Content-Type y firma binaria. No inferir el formato solo por el path.
        }

        $action = $request->input('_action', 'publish');

        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'slug' => [
                'nullable',
                'string',
                'max:255',
                Rule::unique('posts', 'slug')->ignore($ignoreId),
            ],
            'author' => ['nullable', 'string', 'max:255'],
            'excerpt' => ['nullable', 'string'],
            'title_en' => ['nullable', 'string', 'max:255'],
            'excerpt_en' => ['nullable', 'string'],
            'content_en_text' => ['nullable', 'string'],
            'content_text' => ['nullable', 'string'],
            'content_blocks' => ['nullable', 'string'],
            'content' => ['nullable'],
            'quote' => ['nullable', 'string'],
            'featured_image' => [
                'nullable',
                'string',
                // The database stores this value in a VARCHAR(255) path column.
                // Social-media page URLs are not image files and can exceed that limit;
                // reject them as validation feedback instead of letting MySQL return 500.
                'max:255',
                Rule::requiredIf(fn () => empty($existingPost?->featured_image) && ! $request->hasFile('featured_image_file') && $action !== 'draft'),
            ],
            'featured_image_file' => ['nullable', 'image', 'max:6144'],
            'facebook_url' => ['nullable', 'url', 'max:2048'],
            'instagram_url' => ['nullable', 'url', 'max:2048'],
            'twitter_url' => ['nullable', 'url', 'max:2048'],
            'youtube_url' => ['nullable', 'url', 'max:2048'],
            'external_link_url' => ['nullable', 'url', 'max:2048'],
            'external_link_label' => ['nullable', 'string', 'max:255'],
            'source_name' => ['nullable', 'string', 'max:255'],
            'source_url' => ['nullable', 'url', 'max:2048'],
            'image_source' => ['nullable', 'string', 'max:255'],
            'image_alt' => ['nullable', 'string', 'max:255'],
            'image_focal_mode' => ['nullable', 'string', Rule::in(['auto', 'manual'])],
            'image_focal_x' => ['nullable', 'integer', 'min:0', 'max:100'],
            'image_focal_y' => ['nullable', 'integer', 'min:0', 'max:100'],
            'meta_title' => ['nullable', 'string', 'max:120'],
            'meta_description' => ['nullable', 'string'],
            'published_at' => ['nullable', 'date'],
            'status' => ['nullable', 'string', Rule::in(['draft', 'published', 'scheduled'])],
            'categories_text' => ['nullable', 'string'],
            'tags_text' => ['nullable', 'string'],
            'editorial_type' => ['nullable', 'string', Rule::in(['', EditorialClassification::TYPE_NOTICIA, EditorialClassification::TYPE_EFEMERIDE])],
            'is_published' => ['nullable', 'boolean'],
            'author_email' => ['nullable', 'email', 'max:255'],
            'notification_sender' => ['nullable', 'email', 'max:255'],
            'timezone' => ['nullable', 'string', 'timezone:all'],
            'en_memoria' => ['nullable', 'boolean'],
            'en_memoria_nombre' => ['nullable', 'string', 'max:255'],
        ], [
            'featured_image.max' => 'La ruta o URL de portada no puede superar 255 caracteres. Para fotos de Facebook u otras redes, descarga la imagen y súbela como archivo; el enlace de la publicación no es una imagen directa.',
        ]);

        $validated['en_memoria'] = $request->boolean('en_memoria');
        $validated['en_memoria_nombre'] = trim((string) ($validated['en_memoria_nombre'] ?? '')) ?: null;

        $focalMode = ($validated['image_focal_mode'] ?? 'auto') === 'manual' ? 'manual' : 'auto';
        $validated['image_focal_mode'] = $focalMode;
        if ($focalMode === 'manual') {
            $validated['image_focal_x'] = isset($validated['image_focal_x']) && $validated['image_focal_x'] !== ''
                ? max(0, min(100, (int) $validated['image_focal_x']))
                : 50;
            $validated['image_focal_y'] = isset($validated['image_focal_y']) && $validated['image_focal_y'] !== ''
                ? max(0, min(100, (int) $validated['image_focal_y']))
                : 22;
        } else {
            $validated['image_focal_x'] = null;
            $validated['image_focal_y'] = null;
        }

        $validated['author'] = trim((string) ($validated['author'] ?? '')) !== ''
            ? trim((string) $validated['author'])
            : 'admin';

        $tz = $validated['timezone'] ?? 'Europe/Madrid';
        $validated['published_at'] = ! empty($validated['published_at'])
            ? Carbon::parse($validated['published_at'], $tz)->utc()
            : null;

        $contentSource = $validated['content_text'] ?? $validated['content'] ?? '';

        // If content_blocks JSON is provided (from Alpine editor with links), use it directly
        if (! empty($validated['content_blocks'])) {
            $decoded = json_decode($validated['content_blocks'], true);
            if (is_array($decoded)) {
                $contentSource = $decoded;
            }
        }

        $validated['content'] = WordPressContent::toRenderableBlocks($contentSource);
        if (array_key_exists('content_en_text', $validated)) {
            $enText = trim((string) ($validated['content_en_text'] ?? ''));
            $validated['content_en'] = $enText !== '' ? WordPressContent::toRenderableBlocks($enText) : null;
            unset($validated['content_en_text']);
        }
        $categories = $this->splitCsv((string) ($validated['categories_text'] ?? ''));
        $requestedType = trim((string) ($validated['editorial_type'] ?? ''));

        if ($existingPost) {
            $currentClassification = EditorialClassification::resolve($existingPost);
            $currentType = $currentClassification['type'];
            $hasConflict = (bool) $currentClassification['has_conflict'];

            if ($requestedType !== '' && ($requestedType !== $currentType || $hasConflict)) {
                // Cambio explícito de tipo editorial por el editor: mantener coherentes clasificación y sección, conservando otras categorías compatibles
                $categories = EditorialClassification::applyExplicitTypeToCategories($categories, $requestedType);
                $validated['_editorial_type_changed'] = [
                    'before'     => $currentClassification,
                    'after_type' => $requestedType,
                ];
            } elseif (! $hasConflict && in_array($currentType, [EditorialClassification::TYPE_NOTICIA, EditorialClassification::TYPE_EFEMERIDE], true)) {
                // Conservar la clasificación existente al editar título, texto o portada (sin convertir una efeméride en noticia ni perder su sección)
                if ($categories === [] && ! $request->filled('categories_text')) {
                    $categories = $this->taxonomyNames($existingPost, PostTaxonomy::TYPE_CATEGORY, 'categories');
                }
                $categories = EditorialClassification::applyExplicitTypeToCategories($categories, $currentType);
            }
        } elseif (in_array($requestedType, [EditorialClassification::TYPE_NOTICIA, EditorialClassification::TYPE_EFEMERIDE], true)) {
            $categories = EditorialClassification::applyExplicitTypeToCategories($categories, $requestedType);
        }

        $validated['categories'] = $categories;
        $validated['tags'] = $this->splitCsv((string) ($validated['tags_text'] ?? ''));

        switch ($action) {
            case 'schedule':
                $validated['is_published'] = false;
                $validated['status'] = 'scheduled';
                break;
            case 'draft':
                $validated['is_published'] = false;
                $validated['status'] = 'draft';
                break;
            case 'publish':
            default:
                $validated['is_published'] = true;
                $validated['status'] = 'published';
                break;
        }

        // Validación estricta de portada utilizable al publicar o programar
        if (in_array($action, ['publish', 'schedule'], true)) {
            $effectiveImage = $request->hasFile('featured_image_file')
                ? 'file_upload_pending'
                : $this->resolveImage($request, $existingPost?->featured_image, $validated['featured_image'] ?? null);

            if ($effectiveImage !== 'file_upload_pending') {
                $safetyValidator = app(\App\Services\EmailSafetyValidator::class);
                $coverValidation = $safetyValidator->validatePublishableCoverImage($effectiveImage, [
                    'context' => \App\Models\AuthorizedImageOrigin::SCOPE_MANUAL_EDITORIAL,
                ]);
                if (! $coverValidation['is_safe']) {
                    if (! empty($coverValidation['reason'])) {
                        session()->flash('image_rejection', $coverValidation['reason']);
                    }

                    throw ValidationException::withMessages([
                        'featured_image' => $coverValidation['violation'],
                    ]);
                }
            }
        }

        unset(
            $validated['content_text'],
            $validated['categories_text'],
            $validated['tags_text'],
            $validated['editorial_type'],
            $validated['featured_image_file']
        );

        return $validated;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function persistableAttributes(array $data): array
    {
        $table = (new Post())->getTable();

        if (Schema::hasColumn($table, 'featured_image_path') && ! Schema::hasColumn($table, 'featured_image')) {
            $data['featured_image_path'] = $data['featured_image'];
            unset($data['featured_image']);
        }

        if (! Schema::hasColumn($table, 'is_published')) {
            unset($data['is_published']);
        }

        if (! Schema::hasColumn($table, 'status')) {
            unset($data['status']);
        }

        if (! Schema::hasColumn($table, 'categories')) {
            unset($data['categories']);
        }

        if (! Schema::hasColumn($table, 'tags')) {
            unset($data['tags']);
        }

        foreach ([
            'facebook_url',
            'instagram_url',
            'twitter_url',
            'youtube_url',
            'external_link_url',
            'external_link_label',
            'source_name',
            'source_url',
            'image_source',
            'image_alt',
            'image_focal_mode',
            'image_focal_x',
            'image_focal_y',
            'meta_title',
            'meta_description',
            'status',
            'author_email',
            'notification_sender',
            'timezone',
        ] as $column) {
            if (! Schema::hasColumn($table, $column)) {
                unset($data[$column]);
            }
        }

        return $data;
    }

    private function resolveImage(Request $request, ?string $current, ?string $input): string
    {
        if ($request->hasFile('featured_image_file')) {
            $this->deleteUploaded($current);

            return app(FileUploadService::class)->upload($request->file('featured_image_file'), 'catalog/posts')['url'];
        }

        return trim((string) $input) !== '' ? trim((string) $input) : (string) $current;
    }

    private function deleteUploaded(?string $path): void
    {
        if (! $path || str_starts_with($path, 'assets/') || str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
            return;
        }

        app(FileUploadService::class)->delete($path);
    }

    private function storeContentImage(\Illuminate\Http\UploadedFile $file): string
    {
        $result = app(FileUploadService::class)->upload($file, 'catalog/posts/content-images');

        return $result['url'];
    }

    private function splitCsv(string $text): array
    {
        return array_values(array_filter(array_map('trim', explode(',', $text))));
    }

    /**
     * @param array<int, string> $categories
     * @param array<int, string> $tags
     */
    private function syncTaxonomies(Post $post, array $categories, array $tags): void
    {
        if (! Schema::hasTable('post_taxonomy_post')) {
            return;
        }

        try {
            $taxonomyIds = [];

            foreach ($categories as $name) {
                $taxonomyIds[] = $this->ensureTaxonomy(PostTaxonomy::TYPE_CATEGORY, $name)->id;
            }

            foreach ($tags as $name) {
                $taxonomyIds[] = $this->ensureTaxonomy(PostTaxonomy::TYPE_TAG, $name)->id;
            }

            $post->taxonomies()->sync(array_values(array_unique($taxonomyIds)));
        } catch (\Throwable $exception) {
            Log::warning('No se pudieron sincronizar las taxonomías del post.', [
                'post_id' => $post->id,
                'exception' => $exception,
            ]);
        }
    }

    private function ensureTaxonomy(string $type, string $name): PostTaxonomy
    {
        $name = trim($name);

        return PostTaxonomy::query()->firstOrCreate(
            [
                'type' => $type,
                'slug' => Str::slug($name),
            ],
            [
                'name' => $name,
            ]
        );
    }

    /**
     * @return array<int, string>
     */
    private function taxonomyNames(Post $post, string $type, string $attribute): array
    {
        if (Schema::hasTable('post_taxonomy_post')) {
            try {
                $names = $post->taxonomies()
                    ->where('type', $type)
                    ->orderBy('name')
                    ->pluck('name')
                    ->all();

                if ($names !== []) {
                    return $names;
                }
            } catch (\Throwable $exception) {
                Log::warning('No se pudieron leer las taxonomías del post.', [
                    'post_id' => $post->id,
                    'type' => $type,
                    'exception' => $exception,
                ]);
            }
        }

        return array_values(array_filter(array_map('strval', $post->{$attribute} ?? [])));
    }

    /**
     * @return array<int, string>
     */
    private function taxonomySuggestions(string $type): array
    {
        if (Schema::hasTable('post_taxonomies')) {
            return PostTaxonomy::query()
                ->where('type', $type)
                ->orderBy('name')
                ->pluck('name')
                ->all();
        }

        $values = Post::query()
            ->pluck($type === PostTaxonomy::TYPE_CATEGORY ? 'categories' : 'tags')
            ->filter()
            ->flatten()
            ->filter()
            ->unique()
            ->sort()
            ->values()
            ->all();

        return array_map('strval', $values);
    }

}
