<?php

namespace App\Services;

use Carbon\CarbonImmutable;

final class ChristmasGallery
{
    public function snapshot(): array
    {
        $now = CarbonImmutable::now(config('christmas_gallery.timezone', 'Europe/Madrid'));
        $items = $this->released();
        $end = CarbonImmutable::parse(config('christmas_gallery.ends_at'), $now->timezone);
        $current = $now->lt($end) ? ($items[array_key_last($items)] ?? null) : null;

        return [
            'items' => array_map(fn (array $item) => $this->present($item, $now->toDateString()), $items),
            'current' => $current ? $this->present($current, $now->toDateString()) : null,
            'upcoming' => $this->upcoming($now),
            'refresh_after_ms' => max(1000, $now->diffInMilliseconds($now->addDay()->startOfDay()) + 500),
        ];
    }

    private function upcoming(CarbonImmutable $now): array
    {
        if (! config('christmas_gallery.enabled', false)) return [];

        // Only dates leave the server: no future artist, image, ID or source URL.
        $dates = [];
        foreach (config('christmas_gallery.items', []) as $item) {
            $date = CarbonImmutable::parse($item['date'], $now->timezone);
            if ($date->gt($now->startOfDay()) && $date->lte($now->startOfDay()->addDays(3))
                && $date->lt(CarbonImmutable::parse(config('christmas_gallery.ends_at'), $now->timezone))
                && is_file($this->path($item)) && is_file($this->path($item, true))) {
                $dates[$item['date']] = [
                    'date' => $item['date'],
                    'date_label' => $date->locale('es')->translatedFormat('j \\d\\e F'),
                ];
            }
        }
        ksort($dates);
        return array_values($dates);
    }

    public function released(): array
    {
        if (! config('christmas_gallery.enabled', false)) {
            return [];
        }

        $today = CarbonImmutable::now(config('christmas_gallery.timezone', 'Europe/Madrid'))->toDateString();
        $items = array_filter(config('christmas_gallery.items', []), fn (array $item) =>
            $item['date'] <= $today && is_file($this->path($item)) && is_file($this->path($item, true))
        );
        usort($items, fn ($a, $b) => [$a['date'], $a['id']] <=> [$b['date'], $b['id']]);

        return array_values($items);
    }

    public function findReleased(string $id): ?array
    {
        foreach ($this->released() as $item) {
            if ($item['id'] === $id) {
                return $item;
            }
        }

        return null;
    }

    public function path(array $item, bool $thumbnail = false): string
    {
        // Files live outside public/ and the public storage symlink.
        return storage_path('app/private/christmas-gallery/'.$item[$thumbnail ? 'thumbnail' : 'file']);
    }

    private function present(array $item, string $today): array
    {
        return [
            'id' => $item['id'],
            'date' => $item['date'],
            'date_label' => CarbonImmutable::parse($item['date'])->locale('es')->translatedFormat('j \d\e F'),
            'artist' => $item['artist'],
            'is_today' => $item['date'] === $today,
            'image' => route('christmas.image', ['id' => $item['id'], 'size' => 'full']),
            'thumbnail' => route('christmas.image', ['id' => $item['id'], 'size' => 'thumb']),
            'url' => route('christmas.show', ['id' => $item['id']]),
            'dedication' => $item['dedication'],
            'quote' => $item['quote'],
            'credit' => $item['credit'],
            'source' => $item['source'],
        ];
    }
}
