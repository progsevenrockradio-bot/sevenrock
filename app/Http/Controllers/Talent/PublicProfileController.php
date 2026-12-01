<?php

declare(strict_types=1);

namespace App\Http\Controllers\Talent;

use App\Http\Controllers\Controller;
use App\Mail\NewInteractionMail;
use App\Models\Talent;
use App\Models\TalentInteraction;
use App\Models\TalentMedia;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;
use Illuminate\View\View;

class PublicProfileController extends Controller
{
    public function basicPlanInfo(): View
    {
        return view('talentos.public.plan-basico', [
            'basicPlan' => \App\Support\TalentPlan::definition('basic'),
            'allPlans' => \App\Support\TalentPlan::definitions(),
        ]);
    }

    public function proPlanInfo(): View
    {
        return view('talentos.public.plan-pro', [
            'proPlan' => \App\Support\TalentPlan::definition('pro'),
        ]);
    }

    public function index(Request $request): View
    {
        $search = trim((string) $request->input('search', ''));
        $plan = trim((string) $request->input('plan', ''));
        $country = trim((string) $request->input('country', ''));
        $hasAudio = (bool) $request->boolean('has_audio');
        $sort = $request->input('sort') === 'popular' ? 'popular' : 'recent';
        $viewMode = $request->input('view') === 'list' ? 'list' : 'grid';

        $baseQuery = Talent::query()->publiclyVisible();
        $hasPopularData = (clone $baseQuery)->where('interacts', '>', 0)->exists();
        if ($sort === 'popular' && ! $hasPopularData) {
            $sort = 'recent';
        }

        $countries = (clone $baseQuery)
            ->whereNotNull('country')
            ->where('country', '!=', '')
            ->distinct()
            ->orderBy('country')
            ->pluck('country');

        $featuredTalents = (clone $baseQuery)
            ->where('is_featured', true)
            ->with(['media' => function ($q): void {
                $q->where('status', 'approved')
                    ->where('type', 'mp3')
                    ->where('is_exclusive', false)
                    ->latest();
            }])
            ->orderByDesc('interacts')
            ->limit(6)
            ->get();

        $query = (clone $baseQuery)
            ->withCount(['media' => function ($q): void {
                $q->where('status', 'approved')->whereIn('type', ['mp3', 'photo', 'video']);
            }])
            ->with(['media' => function ($q): void {
                $q->where('status', 'approved')
                    ->where('type', 'mp3')
                    ->where('is_exclusive', false)
                    ->latest();
            }]);

        if ($search !== '') {
            $query->where(function ($q) use ($search): void {
                $q->where('band_name', 'like', '%' . $search . '%')
                    ->orWhere('country', 'like', '%' . $search . '%')
                    ->orWhere('bio', 'like', '%' . $search . '%');
            });
        }

        if ($plan !== '') {
            $query->where('plan', $plan);
        }

        if ($country !== '') {
            $query->where('country', $country);
        }

        if ($hasAudio) {
            $query->whereHas('media', function ($q): void {
                $q->where('status', 'approved')
                    ->where('type', 'mp3')
                    ->where('is_exclusive', false);
            });
        }

        if ($sort === 'popular') {
            $query->orderByDesc('interacts')->orderByDesc('created_at');
        } else {
            $query->orderByDesc('is_featured')->orderByDesc('created_at');
        }

        return view('talentos.public.index', [
            'talents' => $query->paginate(12)->withQueryString(),
            'featuredTalents' => $featuredTalents,
            'countries' => $countries,
            'selectedPlan' => $plan,
            'selectedCountry' => $country,
            'hasAudio' => $hasAudio,
            'sort' => $sort,
            'hasPopularData' => $hasPopularData,
            'viewMode' => $viewMode,
            'search' => $search,
            'plans' => config('payment.plans', []),
            'isDemoPreview' => false,
        ]);
    }

    public function preview(Request $request): View
    {
        $search = trim((string) $request->input('search', ''));
        $plan = trim((string) $request->input('plan', ''));
        $country = trim((string) $request->input('country', ''));
        $hasAudio = (bool) $request->boolean('has_audio');
        $sort = $request->input('sort') === 'popular' ? 'popular' : 'recent';
        $viewMode = $request->input('view') === 'list' ? 'list' : 'grid';

        $demoBands = $this->buildDemoBands();
        $hasPopularData = $demoBands->contains(fn (Talent $band): bool => (int) $band->interacts > 0);
        if ($sort === 'popular' && ! $hasPopularData) {
            $sort = 'recent';
        }
        $countries = $demoBands->pluck('country')->filter()->unique()->sort()->values();
        $featuredTalents = $demoBands->where('is_featured', true)->values();

        $filtered = $demoBands->filter(function (Talent $band) use ($search, $plan, $country, $hasAudio): bool {
            if ($search !== '') {
                $haystack = mb_strtolower($band->band_name . ' ' . $band->country . ' ' . $band->bio);
                if (! str_contains($haystack, mb_strtolower($search))) {
                    return false;
                }
            }
            if ($plan !== '' && $band->plan !== $plan) {
                return false;
            }
            if ($country !== '' && $band->country !== $country) {
                return false;
            }
            if ($hasAudio && $band->media->where('type', 'mp3')->isEmpty()) {
                return false;
            }

            return true;
        });

        $sorted = $sort === 'popular'
            ? $filtered->sortByDesc('interacts')->values()
            : $filtered->sortByDesc('is_featured')->values();

        $paginator = new LengthAwarePaginator(
            $sorted,
            $sorted->count(),
            12,
            1,
            ['path' => $request->url(), 'query' => $request->query()]
        );

        return view('talentos.public.index', [
            'talents' => $paginator,
            'featuredTalents' => $featuredTalents,
            'countries' => $countries,
            'selectedPlan' => $plan,
            'selectedCountry' => $country,
            'hasAudio' => $hasAudio,
            'sort' => $sort,
            'hasPopularData' => $hasPopularData,
            'viewMode' => $viewMode,
            'search' => $search,
            'plans' => config('payment.plans', []),
            'isDemoPreview' => true,
        ]);
    }

    /**
     * Build 8 in-memory demonstration bands for restricted visual preview only.
     * Uses only local authorized preview assets and creates zero DB records,
     * emails, stats, or broadcast jobs.
     *
     * @return Collection<int, Talent>
     */
    private function buildDemoBands(): Collection
    {
        $demoAudioUrl = file_exists(public_path('assets/dev/audio/sample.mp3'))
            ? asset('assets/dev/audio/sample.mp3')
            : '';

        $specs = [
            [
                'band_name' => 'Sombras del Sur (Demo)',
                'country' => 'España',
                'plan' => 'pro',
                'is_featured' => true,
                'interacts' => 142,
                'bio' => 'Rock alternativo con guitarras afiladas, dinámicas atmosféricas y letras directas grabadas en directo desde el sur.',
                'logo' => 'assets/lucille/guitar-1245856_1920.jpg',
                'has_audio' => true,
                'track_title' => 'Adelanto de demostración — Sombras del Sur',
                'socials' => ['instagram' => '#demo-instagram', 'spotify' => '#demo-spotify', 'youtube' => '#demo-youtube'],
            ],
            [
                'band_name' => 'Nómada Eléctrico (Demo)',
                'country' => 'México',
                'plan' => 'premium',
                'is_featured' => true,
                'interacts' => 198,
                'bio' => 'Metal moderno con base rítmica contundente, riffs afinados y producción independiente pensada para grandes escenarios.',
                'logo' => 'assets/lucille/pedalboard-1511069_1920.jpg',
                'has_audio' => true,
                'track_title' => 'Adelanto de demostración — Nómada Eléctrico',
                'socials' => ['instagram' => '#demo-instagram', 'spotify' => '#demo-spotify', 'youtube' => '#demo-youtube'],
            ],
            [
                'band_name' => 'Vértigo 84 (Demo)',
                'country' => 'Argentina',
                'plan' => 'basic',
                'is_featured' => true,
                'interacts' => 115,
                'bio' => 'Hard rock clásico de alto voltaje nacido en salas de ensayo porteñas con solos incendiarios y coros potentes.',
                'logo' => 'assets/lucille/man-597179_1920.jpg',
                'has_audio' => true,
                'track_title' => 'Adelanto de demostración — Vértigo 84',
                'socials' => ['instagram' => '#demo-instagram', 'youtube' => '#demo-youtube'],
            ],
            [
                'band_name' => 'Asfalto Rojo (Demo)',
                'country' => 'Chile',
                'plan' => 'free',
                'is_featured' => false,
                'interacts' => 64,
                'bio' => 'Rock urbano crudo con sello propio, letras callejeras y repertorio íntegramente en español.',
                'logo' => 'assets/lucille/music-1284505_1920.jpg',
                'has_audio' => false,
                'track_title' => null,
                'socials' => ['instagram' => '#demo-instagram', 'tiktok' => '#demo-tiktok'],
            ],
            [
                'band_name' => 'Indómita (Demo)',
                'country' => 'Colombia',
                'plan' => 'pro',
                'is_featured' => false,
                'interacts' => 89,
                'bio' => 'Cuarteto de rock potente con armonías vocales, bajo protagonista y energía arrolladora de directo.',
                'logo' => 'assets/lucille/freedom-at-21-header.jpg',
                'has_audio' => true,
                'track_title' => 'Adelanto de demostración — Indómita',
                'socials' => ['instagram' => '#demo-instagram', 'spotify' => '#demo-spotify', 'website' => '#demo-web'],
            ],
            [
                'band_name' => 'Desierto Líquido (Demo)',
                'country' => 'España',
                'plan' => 'basic',
                'is_featured' => false,
                'interacts' => 77,
                'bio' => 'Riffs pesados, afinaciones graves, pedales fuzz y pasajes instrumentales de espíritu stoner.',
                'logo' => 'assets/lucille/guitar-1758005_1920.jpg',
                'has_audio' => true,
                'track_title' => 'Adelanto de demostración — Desierto Líquido',
                'socials' => ['spotify' => '#demo-spotify', 'youtube' => '#demo-youtube'],
            ],
            [
                'band_name' => 'Ironía Urbana (Demo)',
                'country' => 'Uruguay',
                'plan' => 'premium',
                'is_featured' => false,
                'interacts' => 156,
                'bio' => 'Rock clásico en español con actitud, guitarras gemelas y esencia de carretera.',
                'logo' => 'assets/lucille/guitarist-407212_1920.jpg',
                'has_audio' => true,
                'track_title' => 'Adelanto de demostración — Ironía Urbana',
                'socials' => ['instagram' => '#demo-instagram', 'spotify' => '#demo-spotify', 'youtube' => '#demo-youtube'],
            ],
            [
                'band_name' => 'Mente Fugaz (Demo)',
                'country' => 'Perú',
                'plan' => 'free',
                'is_featured' => false,
                'interacts' => 41,
                'bio' => 'Sonidos envolventes, delays largos y guitarras atmosféricas surgidas de la escena independiente.',
                'logo' => 'assets/lucille/microphone-1206364_1920.jpg',
                'has_audio' => false,
                'track_title' => null,
                'socials' => ['instagram' => '#demo-instagram'],
            ],
        ];

        return collect($specs)->map(function (array $spec, int $index) use ($demoAudioUrl): Talent {
            $socials = $spec['socials'];
            $talent = new Talent([
                'band_name' => $spec['band_name'],
                'country' => $spec['country'],
                'plan' => $spec['plan'],
                'is_featured' => $spec['is_featured'],
                'interacts' => $spec['interacts'],
                'bio' => $spec['bio'],
                'logo' => $spec['logo'],
                'subscription_status' => 'active',
                'is_hidden' => false,
                'instagram_url' => $socials['instagram'] ?? null,
                'spotify_url' => $socials['spotify'] ?? null,
                'youtube_url' => $socials['youtube'] ?? null,
                'tiktok_url' => $socials['tiktok'] ?? null,
                'website_url' => $socials['website'] ?? null,
            ]);
            $talent->id = 9000 + $index;

            $media = collect();
            if ($spec['has_audio']) {
                $track = new TalentMedia([
                    'type' => 'mp3',
                    'status' => 'approved',
                    'is_exclusive' => false,
                    'title' => $spec['track_title'] ?? 'Adelanto de demostración',
                    'filename' => 'sample.mp3',
                    'url' => $demoAudioUrl,
                ]);
                $media->push($track);
            }
            $talent->setRelation('media', $media);
            $talent->setAttribute('media_count', $media->count());

            return $talent;
        });
    }

    public function show(string $bandName): View
    {
        $decoded = urldecode($bandName);
        $normalizedName = str_replace('-', ' ', $decoded);
        
        $talent = Talent::query()
            ->publiclyVisible()
            ->where(function ($q) use ($decoded, $normalizedName): void {
                $q->where('band_name', $decoded)
                  ->orWhere('band_name', $normalizedName);
            })
            ->first();

        if (! $talent) {
            $talent = \App\Models\RadioArtistTalentFallback::query()
                ->where('name', $decoded)
                ->orWhere('name', $normalizedName)
                ->firstOrFail();
        }

        if ($talent->exists && ! ($talent instanceof \App\Models\RadioArtistTalentFallback)) {
            $talent->increment('interacts');

            TalentInteraction::query()->create([
                'talent_id' => $talent->id,
                'visitor_ip' => (string) request()->ip(),
                'type' => 'view',
            ]);
        }

        $hasLiked = $talent->interactions()
            ->where('visitor_ip', (string) request()->ip())
            ->where('type', 'like')
            ->where('created_at', '>', now()->subDay())
            ->exists();

        $excludeIds = [$talent->id];

        // 1. Related by Style (matched genre keywords in bio/name)
        $genres = ['metal', 'grunge', 'punk', 'blues', 'indie', 'pop', 'alternative', 'alternativo', 'heavy', 'hard rock', 'rock', 'synth', 'retro', 'electronic'];
        $matchedGenres = [];
        $bioLower = strtolower($talent->bio ?? '');
        $nameLower = strtolower($talent->band_name);

        foreach ($genres as $genre) {
            if (str_contains($bioLower, $genre) || str_contains($nameLower, $genre)) {
                $matchedGenres[] = $genre;
            }
        }

        $relatedByStyle = collect();
        if (! empty($matchedGenres)) {
            $relatedByStyle = Talent::query()
                ->whereNotIn('id', $excludeIds)
                ->publiclyVisible()
                ->where(function ($q) use ($matchedGenres): void {
                    foreach ($matchedGenres as $genre) {
                        $q->orWhere('bio', 'like', '%' . $genre . '%')
                          ->orWhere('band_name', 'like', '%' . $genre . '%');
                    }
                })
                ->limit(2)
                ->get();

            $excludeIds = array_merge($excludeIds, $relatedByStyle->pluck('id')->toArray());
        }

        // 2. Related by Name (first letter match, visible talents only)
        $firstLetter = substr(trim($talent->band_name), 0, 1);
        $relatedByName = Talent::query()
            ->whereNotIn('id', $excludeIds)
            ->publiclyVisible()
            ->where('band_name', 'like', $firstLetter . '%')
            ->limit(2)
            ->get();

        $excludeIds = array_merge($excludeIds, $relatedByName->pluck('id')->toArray());

        // 3. Recommended (featured or most popular active visible talents)
        $recommended = Talent::query()
            ->whereNotIn('id', $excludeIds)
            ->publiclyVisible()
            ->orderByDesc('is_featured')
            ->orderByDesc('interacts')
            ->limit(2)
            ->get();

        return view('talentos.public.profile', [
            'talent' => $talent,
            'media' => $talent->media()->where('status', 'approved')->whereIn('type', ['mp3', 'photo', 'video'])->latest()->get(),
            'products' => $talent->products()->published()->latest()->get(),
            'likesCount' => $talent->interactions()->where('type', 'like')->count(),
            'viewsCount' => $talent->interactions()->where('type', 'view')->count(),
            'hasLiked' => $hasLiked,
            'relatedByStyle' => $relatedByStyle,
            'relatedByName' => $relatedByName,
            'recommended' => $recommended,
            'topComments' => $talent->interactions()
                ->where('type', 'comment')
                ->where('approved', true)
                ->latest()
                ->limit(10)
                ->get(),
        ]);
    }

    public function like(string $bandName): JsonResponse
    {
        $decoded = urldecode($bandName);
        $normalizedName = str_replace('-', ' ', $decoded);
        
        $talent = Talent::query()
            ->where('band_name', $decoded)
            ->orWhere('band_name', $normalizedName)
            ->firstOrFail();

        $recent = $talent->interactions()
            ->where('visitor_ip', (string) request()->ip())
            ->where('type', 'like')
            ->where('created_at', '>', now()->subDay())
            ->exists();

        if ($recent) {
            return response()->json(['error' => 'Ya has dado like hoy'], 429);
        }

        TalentInteraction::query()->create([
            'talent_id' => $talent->id,
            'visitor_ip' => (string) request()->ip(),
            'type' => 'like',
        ]);

        $talent->increment('interacts');

        if (filled($talent->email) && $talent->notificationPreferenceEnabled('likes')) {
            Mail::to($talent->email)->queue(new NewInteractionMail($talent, 'like', (string) request()->ip()));
        }

        return response()->json([
            'likes' => $talent->interactions()->where('type', 'like')->count(),
        ]);
    }

    public function comment(Request $request, string $bandName): RedirectResponse
    {
        $validated = $request->validate([
            'content' => ['required', 'string', 'max:500'],
        ]);

        $decoded = urldecode($bandName);
        $normalizedName = str_replace('-', ' ', $decoded);
        
        $talent = Talent::query()
            ->where('band_name', $decoded)
            ->orWhere('band_name', $normalizedName)
            ->firstOrFail();

        $isPending = app(\App\Services\ModerationService::class)->needsModeration('comment');

        $interaction = TalentInteraction::query()->create([
            'talent_id' => $talent->id,
            'visitor_ip' => (string) $request->ip(),
            'type' => 'comment',
            'content' => strip_tags((string) $validated['content']),
            'approved' => !$isPending,
        ]);

        $talent->increment('interacts');

        app(\App\Services\ModerationService::class)->registerIfRequired('comment', [
            'subject_type' => TalentInteraction::class,
            'subject_id' => $interaction->id,
            'title' => "Comentario en perfil: {$talent->band_name}",
            'summary' => \Illuminate\Support\Str::limit($interaction->content, 50),
            'submitter_name' => 'Visitante anónimo',
            'submitter_email' => null,
        ]);

        if (filled($talent->email) && $talent->notificationPreferenceEnabled('comments')) {
            Mail::to($talent->email)->queue(new NewInteractionMail($talent, 'comment', (string) $request->ip()));
        }

        return back()->with('success', $isPending ? 'Comentario enviado a moderación' : 'Comentario publicado');
    }
}
