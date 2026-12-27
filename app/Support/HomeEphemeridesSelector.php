<?php

declare(strict_types=1);

namespace App\Support;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Schema;

final class HomeEphemeridesSelector
{
    /** @return Collection<int, \App\Models\Post> */
    public function select(Builder $query): Collection
    {
        $today = Carbon::now(config('app.timezone', 'America/Caracas'));
        $hasMeta = Schema::hasTable('email_post_sanitized_meta');
        $query = (clone $query)->with(['sanitizedMeta', 'taxonomies'])
            ->whereNotNull('published_at')->where('published_at', '<=', now());
        if (Schema::hasColumn('posts', 'status')) {
            $query->where(fn ($q) => $q->whereNull('status')->orWhereNotIn('status', ['draft', 'pending', 'pending_review', 'rejected', 'archived']));
        }

        $sameAnniversary = fn ($q) => $q->whereMonth('event_date', $today->month)->whereDay('event_date', $today->day);
        $current = (clone $query)->where(function ($q) use ($today, $hasMeta, $sameAnniversary): void {
            if ($hasMeta) {
                $q->whereHas('sanitizedMeta', function ($meta) use ($today, $sameAnniversary): void {
                    $meta->whereDate('editorial_date', $today->toDateString())
                        ->where(fn ($date) => $date->whereNull('event_date')->orWhere($sameAnniversary));
                })->orWhere(function ($legacy) use ($today): void {
                    $legacy->whereDoesntHave('sanitizedMeta', fn ($meta) => $meta->whereNotNull('editorial_date'))
                        ->whereDate('published_at', $today->toDateString());
                });
            } else {
                $q->whereDate('published_at', $today->toDateString());
            }
        })->orderBy('id')->limit(20)->get();

        if ($current->isNotEmpty()) {
            return $current;
        }

        // Historical fallback is restricted to this exact anniversary. A future
        // editorial batch must never leak early through its publication date.
        return (clone $query)->where(function ($q) use ($today, $hasMeta, $sameAnniversary): void {
            if ($hasMeta) {
                $q->whereHas('sanitizedMeta', fn ($meta) => $sameAnniversary($meta)
                    ->whereDate('editorial_date', '<=', $today->toDateString()))
                    ->orWhere(function ($legacy) use ($today): void {
                        $legacy->whereDoesntHave('sanitizedMeta', fn ($meta) => $meta->whereNotNull('editorial_date'))
                            ->whereMonth('published_at', $today->month)->whereDay('published_at', $today->day);
                    });
            } else {
                $q->whereMonth('published_at', $today->month)->whereDay('published_at', $today->day);
            }
        })->orderByDesc('published_at')->orderBy('id')->limit(20)->get();
    }
}
