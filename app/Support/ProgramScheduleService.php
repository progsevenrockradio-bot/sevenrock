<?php

namespace App\Support;

use App\Models\MasterProgram;
use App\Models\RadioProgram;
use App\Models\ThemeSetting;
use App\Support\ExternalHttp;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

class ProgramScheduleService
{
    public const MARGIN_BEFORE_MINUTES = 5;
    public const MARGIN_AFTER_MINUTES = 0;

    private const DAY_ORDER = [
        'LUNES' => 1,
        'MARTES' => 2,
        'MIERCOLES' => 3,
        'JUEVES' => 4,
        'VIERNES' => 5,
        'SABADO' => 6,
        'DOMINGO' => 7,
    ];

    private static ?bool $hasMasterProgramsTable = null;
    private static ?bool $hasMasterProgramsActivoCol = null;
    private static ?bool $hasEmisionesTable = null;
    private static ?bool $hasRadioProgramsTable = null;

    /** @var array<int, array<string, mixed>> */
    private array $memoizedResolutions = [];
    private ?string $lastMemoizedVersion = null;

    public function flushMemoization(): void
    {
        $this->memoizedResolutions = [];
        $this->lastMemoizedVersion = null;
    }

    public function resolve(int $limit = 5, bool $fresh = false): array
    {
        $limit = max(1, min(10, $limit));
        $version = (string) Cache::get('cache.version.program_schedule', '1');

        if ($this->lastMemoizedVersion !== $version) {
            $this->memoizedResolutions = [];
            $this->lastMemoizedVersion = $version;
        }

        if (! $fresh && isset($this->memoizedResolutions[$limit])) {
            return $this->memoizedResolutions[$limit];
        }

        $cacheKey = "program_schedule:resolve:occurrences:v{$version}:{$limit}";

        if (! $fresh) {
            $cached = Cache::get($cacheKey);
            if (is_array($cached) && isset($cached['payload'])) {
                $this->memoizedResolutions[$limit] = $cached['payload'];
                return $cached['payload'];
            }
        }

        $theme = ThemeSetting::current();
        $scheduledPrograms = $this->programsWithNextStart();

        if ($scheduledPrograms->isNotEmpty()) {
            $now = now('America/Caracas');
            $current = $this->currentProgramFromSchedule($scheduledPrograms) ?? $scheduledPrograms->first()['program'];
            $upcoming = $this->upcomingProgramsFromSchedule($scheduledPrograms, $current, $limit);

            $badge = $this->resolveProgramBadge($current, $now);

            $payload = [
                ...$this->programPayload($current, $theme, $badge),
                'upcoming' => $this->mapUpcoming($upcoming, $theme),
            ];

            $ttlSeconds = $this->calculateNextTransitionTtl($current, $upcoming);
            Cache::put($cacheKey, ['payload' => $payload], now()->addSeconds($ttlSeconds));

            $this->memoizedResolutions[$limit] = $payload;
            return $payload;
        }

        $fallback = $this->fallback();
        $this->memoizedResolutions[$limit] = $fallback;
        return $fallback;
    }

    private function calculateNextTransitionTtl(MasterProgram $current, Collection $upcoming): int
    {
        $now = now('America/Caracas');
        $transitionPoints = [];

        // 1. Programas por empezar: fecha de inicio y pre-alerta de 5 minutos
        $programsToCheck = collect([$current])->concat($upcoming)->unique(fn (MasterProgram $p) => $p->getKey());

        foreach ($programsToCheck as $prog) {
            $start = $this->nextProgramStart($prog, $now);
            if ($start instanceof Carbon && $start->greaterThan($now)) {
                $transitionPoints[] = $start;
                $preAlert = $start->copy()->subMinutes(self::MARGIN_BEFORE_MINUTES);
                if ($preAlert->greaterThan($now)) {
                    $transitionPoints[] = $preAlert;
                }
            }

            // 2. Final de emisión si el programa está actualmente en vivo
            if ($this->programIsLiveNow($prog, $now)) {
                $liveEnd = $this->currentLiveEmissionEnd($prog, $now);
                if ($liveEnd instanceof Carbon && $liveEnd->greaterThan($now)) {
                    $transitionPoints[] = $liveEnd;
                }
            }
        }

        if (empty($transitionPoints)) {
            return 60;
        }

        usort($transitionPoints, fn ($a, $b) => $a->timestamp <=> $b->timestamp);
        $next = $transitionPoints[0];

        $diff = $next->timestamp - $now->timestamp;

        if ($diff <= 0) {
            return 1;
        }

        return min(120, max(1, $diff));
    }

    public function currentLiveEmissionEnd(MasterProgram $program, ?Carbon $now = null): ?Carbon
    {
        $timezone = $this->programTimezone($program);
        $now = ($now ?? now($timezone))->copy()->setTimezone($timezone);

        if ($program->live_starts_at && $program->live_ends_at) {
            $endsAt = $program->live_ends_at->copy()->setTimezone($timezone);
            if ($endsAt->greaterThan($now)) {
                return $endsAt;
            }
        }

        $episode = $this->episodeForProgramOnDate($program, $now->toDateString());
        if ($episode) {
            $startTime = trim((string) ($episode->hora_inicio ?: $program->hora_transmision ?: ''));
            $start = $this->parseScheduleTimeToCarbon($now, $startTime);
            if ($start) {
                $endTime = trim((string) ($episode->hora_fin ?: ''));
                if ($endTime !== '') {
                    $end = $this->parseScheduleTimeToCarbon($now, $endTime);
                } else {
                    $dayKey = match ($now->dayOfWeekIso) {
                        1 => 'LUNES', 2 => 'MARTES', 3 => 'MIERCOLES', 4 => 'JUEVES',
                        5 => 'VIERNES', 6 => 'SABADO', 7 => 'DOMINGO',
                    };
                    $emision = $this->activeEmisionesFor($program)
                        ->first(fn ($e) => $e->dia_semana === $dayKey);

                    $segundos = $emision?->duracion_segundos ?? ((int) ($episode->duration_seconds ?? 0) > 0 ? (int) $episode->duration_seconds : null);
                    $duration = ($segundos && $segundos > 0)
                        ? (int) ceil($segundos / 60)
                        : max(15, (int) ($program->duracion_minutos ?? 120));
                    $end = $start->copy()->addMinutes($duration);
                }
                if ($end instanceof Carbon) {
                    if ($end->lessThanOrEqualTo($start)) {
                        $end = $end->copy()->addDay();
                    }
                    if ($end->greaterThan($now)) {
                        return $end;
                    }
                }
            }
        }

        $emisiones = $this->activeEmisionesFor($program);
        if ($emisiones->isNotEmpty()) {
            foreach ($emisiones as $emision) {
                $dayNumber = $this->dayNumber((string) $emision->dia_semana);
                if ($dayNumber === null) {
                    continue;
                }
                $hm = $this->parseScheduleTime((string) $emision->hora_inicio);
                if (! $hm) {
                    continue;
                }

                [$hour, $minute] = $hm;
                $daysSinceSchedule = ((int) $now->dayOfWeekIso - $dayNumber + 7) % 7;
                $scheduledStart = $now->copy()->startOfDay()->subDays($daysSinceSchedule)->setTime($hour, $minute, 0);

                $duration = (! empty($emision->duracion_segundos) && $emision->duracion_segundos > 0)
                    ? (int) ceil($emision->duracion_segundos / 60)
                    : max(15, (int) ($emision->duracion_minutos ?? $program->duracion_minutos ?? 120));

                $end = $scheduledStart->copy()->addMinutes($duration);
                if ($end->lessThanOrEqualTo($scheduledStart->copy()->subMinutes(self::MARGIN_BEFORE_MINUTES))) {
                    $end = $end->copy()->addDay();
                }

                if ($end->greaterThan($now) && $now->between($scheduledStart->copy()->subMinutes(self::MARGIN_BEFORE_MINUTES), $end)) {
                    return $end;
                }
            }
        }

        $dayNumber = $this->dayNumber((string) $program->dia_transmision);
        if ($dayNumber !== null) {
            $hm = $this->parseScheduleTime((string) $program->hora_transmision);
            if ($hm) {
                [$hour, $minute] = $hm;
                $daysSinceSchedule = ((int) $now->dayOfWeekIso - $dayNumber + 7) % 7;
                $scheduledStart = $now->copy()->startOfDay()->subDays($daysSinceSchedule)->setTime($hour, $minute, 0);
                $duration = max(15, (int) ($program->duracion_minutos ?? 120));
                $end = $scheduledStart->copy()->addMinutes($duration);
                if ($end->lessThanOrEqualTo($scheduledStart->copy()->subMinutes(self::MARGIN_BEFORE_MINUTES))) {
                    $end = $end->copy()->addDay();
                }
                if ($end->greaterThan($now) && $now->between($scheduledStart->copy()->subMinutes(self::MARGIN_BEFORE_MINUTES), $end)) {
                    return $end;
                }
            }
        }

        return null;
    }

    public function fallback(): array
    {
        return [
            'label' => 'Próximo programa',
            'subtitle' => 'Avance editorial del siguiente bloque en parrilla',
            'title' => 'PROGRAMACIÓN',
            'host' => 'Seven Rock Radio',
            'location' => 'Próxima emisión',
            'schedule' => 'Programación continua',
            'show' => 'Seven Rock Radio',
            'timezone' => 'America/Caracas',
            'summary' => 'La grilla editorial se muestra aquí cuando existe programación maestro o cuando RadioBOSS devuelve la siguiente emisión.',
            'image' => 'assets/lucille/pedalboard-1511069_1920.jpg',
            'badge' => 'A continuación',
            'button' => ['label' => 'Ver programación', 'url' => route('programs')],
            'upcoming' => [
                [
                    ...$this->fallbackProgramPayload('PROGRAMACIÓN', 'Seven Rock Radio', 'Próxima emisión', 'assets/lucille/microphone-1206364_1920.jpg'),
                    'time' => 'Próximamente',
                ],
                [
                    ...$this->fallbackProgramPayload('SEVEN ROCK RADIO', 'Seven Rock Radio', 'Programación continua', 'assets/lucille/pedalboard-1511069_1920.jpg'),
                    'time' => 'Próximamente',
                ],
                [
                    ...$this->fallbackProgramPayload('MULTIMEDIA', 'Seven Rock Radio', 'Bloque especial', 'assets/lucille/music-1284505_1920.jpg'),
                    'time' => 'Próximamente',
                ],
                [
                    ...$this->fallbackProgramPayload('EVENTOS', 'Seven Rock Radio', 'Agenda en vivo', 'assets/lucille/live-slider-bg.jpg'),
                    'time' => 'Próximamente',
                ],
                [
                    ...$this->fallbackProgramPayload('ENTREVISTAS', 'Seven Rock Radio', 'Cápsulas y especial', 'assets/lucille/guitar-1758005_1920.jpg'),
                    'time' => 'Próximamente',
                ],
            ],
        ];
    }

    /**
     * @return Collection<int, MasterProgram>
     */
    private function masterPrograms(): Collection
    {
        if (self::$hasMasterProgramsTable === null) {
            self::$hasMasterProgramsTable = Schema::hasTable('master_programs');
        }

        if (! self::$hasMasterProgramsTable) {
            return collect();
        }

        if (self::$hasEmisionesTable === null) {
            self::$hasEmisionesTable = Schema::hasTable('master_program_emisiones');
        }

        $query = MasterProgram::query();

        if (self::$hasEmisionesTable) {
            $query->with(['emisiones' => fn ($q) => $q->where('activo', true)]);
        }

        if (self::$hasMasterProgramsActivoCol === null) {
            self::$hasMasterProgramsActivoCol = Schema::hasColumn('master_programs', 'activo');
        }

        return $query
            ->when(self::$hasMasterProgramsActivoCol, fn ($q) => $q->where('activo', true))
            ->get()
            ->sort(function (MasterProgram $left, MasterProgram $right): int {
                return $this->sortTuple($left) <=> $this->sortTuple($right);
            })
            ->values();
    }

    /**
     * @return Collection<int, MasterProgramEmision>
     */
    private function activeEmisionesFor(MasterProgram $program): Collection
    {
        if ($program->relationLoaded('emisiones')) {
            return $program->emisiones->filter(fn ($e) => (bool) $e->activo)->values();
        }

        if (self::$hasEmisionesTable === null) {
            self::$hasEmisionesTable = Schema::hasTable('master_program_emisiones');
        }

        if (! self::$hasEmisionesTable) {
            return collect();
        }

        return $program->emisiones()->where('activo', true)->get();
    }

    private function sortTuple(MasterProgram $program): array
    {
        $today = now('America/Caracas')->dayOfWeekIso;
        $dayNumber = $this->dayNumber((string) $program->dia_transmision) ?? 8;
        $delta = ($dayNumber - $today + 7) % 7;
        $timeRank = $this->timeRank((string) $program->hora_transmision);

        if ($delta === 0 && $timeRank === PHP_INT_MAX) {
            $timeRank = 0;
        }

        return [$delta, $timeRank, (int) $program->getKey()];
    }

    private function timeRank(string $value): int
    {
        $hm = $this->parseScheduleTime($value);
        if (! $hm) {
            return PHP_INT_MAX;
        }

        return ((int) $hm[0] * 60) + (int) $hm[1];
    }

    private function dayNumber(string $day): ?int
    {
        $day = mb_strtoupper(\Illuminate\Support\Str::ascii(trim($day)));

        return self::DAY_ORDER[$day] ?? null;
    }

    private function parseScheduleTime(string $time): ?array
    {
        $time = trim($time);
        if ($time === '') {
            return null;
        }

        $time = str_replace('.', ':', $time);
        $parts = array_values(array_filter(explode(':', $time), static fn ($part) => trim($part) !== ''));

        if ($parts === []) {
            return null;
        }

        $hour = (int) preg_replace('/\D+/', '', (string) ($parts[0] ?? ''));
        $minute = (int) preg_replace('/\D+/', '', (string) ($parts[1] ?? '0'));

        if ($hour < 0 || $hour > 23 || $minute < 0 || $minute > 59) {
            return null;
        }

        return [$hour, $minute];
    }

    /**
     * @param Collection<int, MasterProgram> $programs
     */
    private function currentProgram(Collection $programs): ?MasterProgram
    {
        $now = now('America/Caracas');

        $scheduled = $programs
            ->map(function (MasterProgram $program) use ($now): array {
                return [
                    'program' => $program,
                    'next_start' => $this->nextProgramStart($program, $now),
                ];
            })
            ->filter(fn (array $item): bool => $item['next_start'] instanceof Carbon)
            ->sort(function (array $left, array $right): int {
                return ($left['next_start']?->timestamp ?? PHP_INT_MAX) <=> ($right['next_start']?->timestamp ?? PHP_INT_MAX);
            })
            ->values();

        return $this->currentProgramFromSchedule($scheduled);
    }

    /**
     * @param Collection<int, MasterProgram> $programs
     * @return Collection<int, MasterProgram>
     */
    private function upcomingPrograms(Collection $programs, ?MasterProgram $current, int $limit): Collection
    {
        if ($programs->isEmpty()) {
            return collect();
        }

        $indexed = $programs->values();

        if (! $current) {
            return $indexed->take($limit);
        }

        $currentIndex = $indexed->search(fn (MasterProgram $program): bool => (int) $program->getKey() === (int) $current->getKey());
        if ($currentIndex === false) {
            return $indexed->take($limit);
        }

        return $indexed
            ->slice($currentIndex + 1)
            ->concat($indexed->slice(0, $currentIndex))
            ->take($limit)
            ->values();
    }

    /**
     * @return Collection<int, array{program: MasterProgram, next_start: Carbon|null}>
     */
    private function programsWithNextStart(): Collection
    {
        if (! Schema::hasTable('master_programs')) {
            return collect();
        }

        return $this->masterPrograms()
            ->map(function (MasterProgram $program): array {
                return [
                    'program' => $program,
                    'next_start' => $this->nextProgramStart($program),
                ];
            })
            ->sort(function (array $left, array $right): int {
                $leftTs = $left['next_start']?->timestamp ?? PHP_INT_MAX;
                $rightTs = $right['next_start']?->timestamp ?? PHP_INT_MAX;

                if ($leftTs === $rightTs) {
                    return mb_strtolower(trim((string) $left['program']->name)) <=> mb_strtolower(trim((string) $right['program']->name));
                }

                return $leftTs <=> $rightTs;
            })
            ->values();
    }

    /**
     * @param Collection<int, array{program: MasterProgram, next_start: Carbon|null}> $programs
     */
    private function currentProgramFromSchedule(Collection $programs): ?MasterProgram
    {
        if ($programs->isEmpty()) {
            return null;
        }

        $now = now('America/Caracas');

        // 1. Programa efectivamente en emisión en vivo
        $live = $programs->first(fn (array $item): bool => $this->programIsLiveNow($item['program'], $now));
        if (is_array($live) && $live['program'] instanceof MasterProgram) {
            return $live['program'];
        }

        // 2. Programa en ventana de anticipo (5 minutos antes del inicio)
        $soon = $programs->first(fn (array $item): bool => $this->programIsUpcomingSoon($item['program'], $now));
        if (is_array($soon) && $soon['program'] instanceof MasterProgram) {
            return $soon['program'];
        }

        // 3. Siguiente emisión en parrilla
        $upcoming = $programs->first(fn (array $item): bool => $item['next_start'] instanceof Carbon && $item['next_start']->greaterThan($now));
        if (is_array($upcoming) && $upcoming['program'] instanceof MasterProgram) {
            return $upcoming['program'];
        }

        $first = $programs->first();

        return is_array($first) && $first['program'] instanceof MasterProgram ? $first['program'] : null;
    }

    /**
     * @param Collection<int, array{program: MasterProgram, next_start: Carbon|null}> $programs
     * @return Collection<int, MasterProgram>
     */
    private function upcomingProgramsFromSchedule(Collection $programs, ?MasterProgram $current, int $limit): Collection
    {
        if ($programs->isEmpty()) {
            return collect();
        }

        $indexed = $programs->values();

        if (! $current) {
            return $indexed->take($limit)->pluck('program')->values();
        }

        // Keep chronological order: the on-air program's next start may be
        // several days away, after other programs that still air today.
        return $indexed
            ->reject(fn (array $item): bool => (int) $item['program']->getKey() === (int) $current->getKey())
            ->take($limit)
            ->pluck('program')
            ->values();
    }

    public function resolveProgramBadge(MasterProgram $program, ?Carbon $now = null): string
    {
        if ($this->programIsLiveNow($program, $now)) {
            return 'En vivo';
        }

        if ($this->programIsUpcomingSoon($program, $now)) {
            return 'En breve';
        }

        return 'A continuación';
    }

    public function programIsUpcomingSoon(MasterProgram $program, ?Carbon $now = null): bool
    {
        $timezone = $this->programTimezone($program);
        $now = ($now ?? now($timezone))->copy()->setTimezone($timezone);

        if ($program->live_starts_at) {
            $startsAt = $program->live_starts_at->copy()->setTimezone($timezone);
            $preAlert = $startsAt->copy()->subMinutes(self::MARGIN_BEFORE_MINUTES);
            if ($now->greaterThanOrEqualTo($preAlert) && $now->lessThan($startsAt)) {
                return true;
            }
        }

        $nextStart = $this->nextProgramStart($program, $now);
        if ($nextStart instanceof Carbon) {
            $preAlert = $nextStart->copy()->subMinutes(self::MARGIN_BEFORE_MINUTES);
            if ($now->greaterThanOrEqualTo($preAlert) && $now->lessThan($nextStart)) {
                return true;
            }
        }

        return false;
    }

    public function programIsLiveNow(MasterProgram $program, ?Carbon $now = null): bool
    {
        $now ??= now($this->programTimezone($program));
        $timezone = $this->programTimezone($program);
        $now = $now->copy()->setTimezone($timezone);

        if ($program->live_starts_at && $program->live_ends_at) {
            $startsAt = $program->live_starts_at->copy()->setTimezone($timezone);
            $endsAt = $program->live_ends_at->copy()->setTimezone($timezone);
            if ($endsAt->lessThanOrEqualTo($startsAt)) {
                $endsAt = $endsAt->copy()->addDay();
            }

            return $now->between($startsAt, $endsAt);
        }

        $episode = $this->episodeForProgramOnDate($program, $now->toDateString());
        if ($episode) {
            $startTime = trim((string) ($episode->hora_inicio ?: $program->hora_transmision ?: ''));
            $start = $this->parseScheduleTimeToCarbon($now, $startTime);
            if ($start) {
                $endTime = trim((string) ($episode->hora_fin ?: ''));
                if ($endTime !== '') {
                    $end = $this->parseScheduleTimeToCarbon($now, $endTime);
                } else {
                    $dayKey = match ($now->dayOfWeekIso) {
                        1 => 'LUNES', 2 => 'MARTES', 3 => 'MIERCOLES', 4 => 'JUEVES',
                        5 => 'VIERNES', 6 => 'SABADO', 7 => 'DOMINGO',
                    };
                    $emision = $this->activeEmisionesFor($program)
                        ->first(fn ($e) => $e->dia_semana === $dayKey);

                    $segundos = $emision?->duracion_segundos ?? ((int) ($episode->duration_seconds ?? 0) > 0 ? (int) $episode->duration_seconds : null);

                    if ($segundos && $segundos > 0) {
                        $duracion = (int) ceil($segundos / 60);
                        $end = $start->copy()->addMinutes($duracion);
                    } else {
                        $duration = max(15, (int) ($program->duracion_minutos ?? 120));
                        $end = $start->copy()->addMinutes($duration);
                    }
                }

                if ($end instanceof Carbon) {
                    if ($end->lessThanOrEqualTo($start)) {
                        $end = $end->copy()->addDay();
                    }

                    return $now->between($start, $end);
                }
            }
        }

        $emisiones = $this->activeEmisionesFor($program);
        if ($emisiones->isNotEmpty()) {
            foreach ($emisiones as $emision) {
                $dayNumber = $this->dayNumber((string) $emision->dia_semana);
                if ($dayNumber === null) {
                    continue;
                }
                $hm = $this->parseScheduleTime((string) $emision->hora_inicio);
                if (! $hm) {
                    continue;
                }

                [$hour, $minute] = $hm;
                $daysSinceSchedule = ((int) $now->dayOfWeekIso - $dayNumber + 7) % 7;
                $scheduledStart = $now->copy()->startOfDay()->subDays($daysSinceSchedule)->setTime($hour, $minute, 0);

                if (! empty($emision->duracion_segundos) && $emision->duracion_segundos > 0) {
                    $duracion = (int) ceil($emision->duracion_segundos / 60);
                    $end = $scheduledStart->copy()->addMinutes($duracion);
                } else {
                    $duration = max(15, (int) ($emision->duracion_minutos ?? $program->duracion_minutos ?? 120));
                    $end = $scheduledStart->copy()->addMinutes($duration);
                }

                if ($end->lessThanOrEqualTo($scheduledStart)) {
                    $end = $end->copy()->addDay();
                }

                if ($now->between($scheduledStart, $end)) {
                    return true;
                }
            }
            return false;
        }

        $dayNumber = $this->dayNumber((string) $program->dia_transmision);
        if ($dayNumber === null) {
            return false;
        }

        $hm = $this->parseScheduleTime((string) $program->hora_transmision);
        if (! $hm) {
            return false;
        }

        [$hour, $minute] = $hm;
        $daysSinceSchedule = ((int) $now->dayOfWeekIso - $dayNumber + 7) % 7;
        $scheduledStart = $now->copy()->startOfDay()->subDays($daysSinceSchedule)->setTime($hour, $minute, 0);
        $duration = max(15, (int) ($program->duracion_minutos ?? 120));
        $end = $scheduledStart->copy()->addMinutes($duration);

        if ($end->lessThanOrEqualTo($scheduledStart)) {
            $end = $end->copy()->addDay();
        }

        return $now->between($scheduledStart, $end);
    }

    private function parseScheduleTimeToCarbon(Carbon $base, string $value): ?Carbon
    {
        $hm = $this->parseScheduleTime($value);
        if (! $hm) {
            return null;
        }

        [$hour, $minute] = $hm;

        return $base->copy()->startOfDay()->setTime($hour, $minute, 0);
    }

    private function nextProgramStart(MasterProgram $program, ?Carbon $reference = null): ?Carbon
    {
        $timezone = $this->programTimezone($program);
        $now = ($reference ?? now($timezone))->copy()->setTimezone($timezone);

        if ($program->live_starts_at) {
            $liveStart = $program->live_starts_at->copy()->setTimezone($timezone);
            if ($liveStart->greaterThan($now)) {
                return $liveStart;
            }
        }

        $emisiones = $this->activeEmisionesFor($program);
        if ($emisiones->isNotEmpty()) {
                $nextStarts = [];
                foreach ($emisiones as $emision) {
                    $day = $this->dayNumber((string) $emision->dia_semana);
                    $time = $this->parseScheduleTime((string) $emision->hora_inicio);
                    if ($day !== null && $time) {
                        [$hour, $minute] = $time;
                        $daysAhead = ($day - (int) $now->dayOfWeekIso + 7) % 7;
                        $startCandidate = $now->copy()->startOfDay()->addDays($daysAhead)->setTime($hour, $minute, 0);
                        if ($daysAhead === 0 && $startCandidate->lessThanOrEqualTo($now)) {
                            $startCandidate->addWeek();
                        }
                        $nextStarts[] = $startCandidate;
                    }
                }
                if (!empty($nextStarts)) {
                    usort($nextStarts, fn($a, $b) => $a->timestamp <=> $b->timestamp);
                    return $nextStarts[0];
                }
                return null;
            }

        $day = $this->dayNumber((string) $program->dia_transmision);
        $time = $this->parseScheduleTime((string) $program->hora_transmision);

        if ($day === null || ! $time) {
            return null;
        }

        [$hour, $minute] = $time;
        $daysAhead = ($day - (int) $now->dayOfWeekIso + 7) % 7;
        $candidate = $now->copy()->startOfDay()->addDays($daysAhead)->setTime($hour, $minute, 0);

        if ($candidate->lessThanOrEqualTo($now)) {
            $candidate->addWeek();
        }

        $episode = $this->episodeForProgramOnDate($program, $candidate->toDateString());
        if ($episode && $episode->hora_inicio) {
            $episodeHm = $this->parseScheduleTime((string) $episode->hora_inicio);
            if ($episodeHm) {
                [$episodeHour, $episodeMinute] = $episodeHm;
                $candidate = $candidate->copy()->setTime($episodeHour, $episodeMinute, 0);

                if ($candidate->lessThanOrEqualTo($now)) {
                    $candidate->addWeek();
                }
            }
        }

        return $candidate;
    }

    private function summaryFor(MasterProgram $program): string
    {
        $parts = array_filter([
            trim((string) $program->description),
            trim((string) $program->comentario_predeterminado),
        ]);

        if ($parts !== []) {
            return implode(' ', $parts);
        }

        return trim(sprintf(
            'El siguiente bloque programado es %s en %s.',
            $program->name ?: 'programación editorial',
            $program->schedule ?: 'horario continuo'
        ));
    }

    private function imageForProgram(MasterProgram $program, ThemeSetting $theme): string
    {
        if ($program->cover_url !== '') {
            return $program->cover_url;
        }

        return $theme->home_video_image_path ?: $theme->hero_slide_primary_path ?: 'assets/lucille/pedalboard-1511069_1920.jpg';
    }

    /**
     * @param Collection<int, MasterProgram> $programs
     * @return array<int, array{time:string,title:string,host:string,image:string}>
     */
    private function mapUpcoming(Collection $programs, ThemeSetting $theme): array
    {
        return $programs
            ->take(5)
            ->map(function (MasterProgram $program) use ($theme): array {
                $payload = $this->programPayload($program, $theme, 'A continuación');
                return [...$payload, 'time' => $payload['schedule']];
            })
            ->values()
            ->all();
    }

    private function programPayload(MasterProgram $program, ThemeSetting $theme, string $badge): array
    {
        $badgeLabel = $badge;
        $tipo = 'normal';
        $enlace = null;

        $now = now($this->programTimezone($program));
        $schedule = $program->schedule ?: 'Próxima emisión';
        $selected = null;
        $emisiones = $this->activeEmisionesFor($program);
        foreach ($emisiones as $em) {
            $day = $this->dayNumber((string) $em->dia_semana);
            $time = $this->parseScheduleTime((string) $em->hora_inicio);
            if ($day === null || ! $time) {
                continue;
            }
            $start = $now->copy()->startOfDay()
                ->subDays(($now->dayOfWeekIso - $day + 7) % 7)
                ->setTime($time[0], $time[1]);
            $duration = $em->duracion_segundos > 0
                ? (int) $em->duracion_segundos
                : max(15, (int) ($em->duracion_minutos ?? $program->duracion_minutos ?? 120)) * 60;
            $active = $now->greaterThanOrEqualTo($start) && $now->lessThan($start->copy()->addSeconds($duration));
            if (! $active && $start->lessThanOrEqualTo($now)) {
                $start->addWeek();
            }
            if ($selected === null || ($active && ! $selected['active'])
                || ($active === $selected['active'] && $start->lessThan($selected['start']))) {
                $selected = compact('em', 'start', 'active');
            }
        }
        if ($selected !== null) {
            $tipo = $selected['em']->tipo;
            $enlace = $selected['em']->enlace;
            $start = $selected['start'];
            $dayLabel = array_search($start->dayOfWeekIso, self::DAY_ORDER, true);
            $schedule = $dayLabel.' · '.$start->format('d/m').' · '.$start->format('H:i');
        } elseif ($program->dia_transmision && $program->hora_transmision) {
            $day = $this->dayNumber((string) $program->dia_transmision);
            $time = $this->parseScheduleTime((string) $program->hora_transmision);
            if ($day !== null && $time) {
                $start = $now->copy()->startOfDay()
                    ->subDays(($now->dayOfWeekIso - $day + 7) % 7)
                    ->setTime($time[0], $time[1]);
                $duration = max(15, (int) ($program->duracion_minutos ?? 120)) * 60;
                $active = $now->greaterThanOrEqualTo($start) && $now->lessThan($start->copy()->addSeconds($duration));
                if (! $active && $start->lessThanOrEqualTo($now)) {
                    $start->addWeek();
                }
                $dayLabel = array_search($start->dayOfWeekIso, self::DAY_ORDER, true);
                $schedule = $dayLabel.' · '.$start->format('d/m').' · '.$start->format('H:i');
            }
        }
        if ($badgeLabel === 'En vivo' && $tipo === 'retransmision') {
            $badgeLabel = 'En emisión';
        }

        $slug = $program->publicSlug();

        return [
            'label' => 'Próximo programa',
            'subtitle' => 'Avance editorial del siguiente bloque en parrilla',
            'slug' => $slug,
            'url' => route('programs.detail', $slug),
            'title' => mb_strtoupper($program->name ?: 'PROGRAMACIÓN'),
            'title_html' => formatear_titulo(mb_strtoupper($program->name ?: 'PROGRAMACIÓN')),
            'host' => $program->host ?: 'Seven Rock Radio',
            'location' => $schedule,
            'schedule' => $schedule,
            'show' => $program->name ?: 'Programación',
            'timezone' => $program->timezone ?: 'America/Caracas',
            'summary' => $this->summaryFor($program),
            'image' => $this->imageForProgram($program, $theme),
            'badge' => $badgeLabel,
            'tipo_emision' => $tipo,
            'enlace_en_vivo' => $enlace,
            'button' => [
                'label' => 'Ver programación',
                'url' => route('programs'),
            ],
        ];
    }

    private function fallbackProgramPayload(string $title, string $host, string $schedule, string $image): array
    {
        return [
            'label' => 'Próximo programa',
            'subtitle' => 'Avance editorial del siguiente bloque en parrilla',
            'slug' => null,
            'url' => route('programs'),
            'title' => $title,
            'title_html' => formatear_titulo($title),
            'host' => $host,
            'location' => $schedule,
            'schedule' => $schedule,
            'show' => $title,
            'timezone' => 'America/Caracas',
            'summary' => sprintf('Programación destacada de %s.', $title),
            'image' => $image,
            'badge' => 'On deck',
            'button' => [
                'label' => 'Ver programación',
                'url' => route('programs'),
            ],
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function remoteUpcomingEvents(int $limit): array
    {
        $apiUrl = trim((string) config('player.radioboss.api_url', ''));
        $stationId = trim((string) config('player.radioboss.station_id', ''));
        $apiKey = trim((string) config('player.radioboss.api_key', ''));

        if ($apiUrl === '' || $stationId === '' || $apiKey === '') {
            return [];
        }

        try {
            $response = ExternalHttp::client()->connectTimeout(1)
                ->timeout(2)
                ->acceptJson()
                ->get(rtrim($apiUrl, '/') . '/api/getupcomingevents/' . $stationId, [
                    'key' => $apiKey,
                ]);

            if (! $response->successful()) {
                return [];
            }

            $data = $response->json();
            if (! is_array($data)) {
                return [];
            }

            $items = collect($data)
                ->filter('is_array')
                ->map(function (array $event): array {
                    $event['_sort'] = $this->parseRemoteDate((string) ($event['nextstart'] ?? ''));

                    return $event;
                })
                ->sortBy(fn (array $event): int => $event['_sort'] ?? PHP_INT_MAX)
                ->values()
                ->map(function (array $event): array {
                    unset($event['_sort']);

                    return $event;
                })
                ->all();

            return array_slice($items, 0, max(1, $limit));
        } catch (\Throwable) {
            return [];
        }
    }

    private function warmRemoteCache(int $limit): void
    {
        // Cache warmup disabled on public page rendering to avoid file cache failures.
    }

    /**
     * @param array<int, array<string, mixed>> $events
     */
    private function resolveFromRemoteEvents(array $events, ThemeSetting $theme, int $limit): array
    {
        $primary = $events[0] ?? [];
        $primaryTitle = trim((string) ($primary['title'] ?? ''));
        $primaryStart = trim((string) ($primary['nextstart'] ?? ''));
        $primarySchedule = $this->formatRemoteSchedule($primaryStart);

        return [
            'label' => 'Próximo programa',
            'subtitle' => 'Avance editorial del siguiente bloque en parrilla',
            'title' => mb_strtoupper($primaryTitle !== '' ? $primaryTitle : 'PROGRAMACIÓN'),
            'host' => 'Seven Rock Radio',
            'location' => $primarySchedule !== '' ? $primarySchedule : 'Próxima emisión',
            'schedule' => $primarySchedule !== '' ? $primarySchedule : 'Programación continua',
            'show' => $primaryTitle !== '' ? $primaryTitle : 'Programación',
            'timezone' => 'America/Caracas',
            'summary' => sprintf(
                'La próxima emisión en vivo es %s%s.',
                $primaryTitle !== '' ? $primaryTitle : 'programación',
                $primaryStart !== '' ? ' (' . $primarySchedule . ')' : ''
            ),
            'image' => $theme->home_video_image_path ?: $theme->hero_slide_primary_path ?: 'assets/lucille/pedalboard-1511069_1920.jpg',
            'badge' => 'A continuación',
            'button' => [
                'label' => 'Ver programación',
                'url' => route('programs'),
            ],
            'upcoming' => $this->mapRemoteUpcoming($events, $theme, $limit),
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $events
     * @return array<int, array{time:string,title:string,host:string,image:string}>
     */
    private function mapRemoteUpcoming(array $events, ThemeSetting $theme, int $limit): array
    {
        return collect($events)
            ->map(function (array $event) use ($theme): array {
                $title = trim((string) ($event['title'] ?? 'PROGRAMACIÓN'));
                $time = $this->formatRemoteSchedule(trim((string) ($event['nextstart'] ?? '')));

                return [
                    'time' => $time !== '' ? $time : 'Próxima emisión',
                    'title' => mb_strtoupper($title !== '' ? $title : 'PROGRAMACIÓN'),
                    'host' => 'Seven Rock Radio',
                    'image' => $theme->home_video_image_path ?: $theme->hero_slide_primary_path ?: 'assets/lucille/microphone-1206364_1920.jpg',
                ];
            })
            ->take(max(1, $limit))
            ->values()
            ->all();
    }

    private function formatRemoteSchedule(string $value): string
    {
        $value = trim($value);
        if ($value === '') {
            return '';
        }

        try {
            return Carbon::parse($value, 'America/Caracas')->translatedFormat('D · d M Y');
        } catch (\Throwable) {
            return $value;
        }
    }

    private function parseRemoteDate(string $value): int
    {
        $value = trim($value);
        if ($value === '') {
            return PHP_INT_MAX;
        }

        try {
            return Carbon::parse($value, 'America/Caracas')->getTimestamp();
        } catch (\Throwable) {
            return PHP_INT_MAX;
        }
    }

    private function programTimezone(MasterProgram $program): string
    {
        $timezone = trim((string) ($program->timezone ?: 'America/Caracas'));

        return $timezone !== '' ? $timezone : 'America/Caracas';
    }

    public function nextProgramStartFor(MasterProgram $program, ?Carbon $reference = null): ?Carbon
    {
        return $this->nextProgramStart($program, $reference);
    }

    private function episodeForProgramOnDate(MasterProgram $program, ?string $date = null): ?RadioProgram
    {
        if (self::$hasRadioProgramsTable === null) {
            self::$hasRadioProgramsTable = Schema::hasTable('radio_programs');
        }

        if (! self::$hasRadioProgramsTable || ! class_exists(RadioProgram::class)) {
            return null;
        }

        $date ??= now($this->programTimezone($program))->toDateString();

        return RadioProgram::query()
            ->whereDate('fecha_emision', $date)
            ->where(function ($query) use ($program): void {
                $query->where('master_program_id', $program->getKey())
                    ->orWhere('titulo_programa', (string) $program->nombre);
            })
            ->latest('numero_episodio')
            ->latest('id')
            ->first();
    }
}
