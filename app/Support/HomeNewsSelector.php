<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Post;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;

final class HomeNewsSelector
{
    /**
     * Keep the first published URL of each headline. A later batch must not
     * make an old story new again. The query contains all visibility filters;
     * exclusions are applied afterwards so another copy cannot replace it.
     *
     * @param array<int, int> $excludeIds
     * @param array<string, bool> $excludeKeys
     * @return Collection<int, Post>
     */
    public function select(Builder $query, string $scope, int $limit = 5, array $excludeIds = [], array $excludeKeys = []): Collection
    {
        $version = (string) Cache::get('cache.version.posts', 'initial');
        $originals = Cache::remember("site.home.news.originals.v1.{$scope}.{$version}", now()->addSeconds(60), function () use ($query): array {
            $originals = [];
            $history = (clone $query)->withoutEagerLoads()->reorder('published_at')->orderBy('id')
                ->select(['posts.id', 'posts.title', 'posts.slug'])->cursor();

            foreach ($history as $post) {
                $key = Post::normalizedStoryKey($post);
                if ($key !== '' && ! isset($originals[$key])) {
                    $originals[$key] = (int) $post->id;
                }
            }

            return $originals;
        });

        $ids = array_values(array_diff(array_diff_key($originals, $excludeKeys), $excludeIds));

        // Equal publication times are common in bulk approval. Preserve intake
        // order within that batch, while genuinely newer publication dates lead.
        return (clone $query)->whereIn('posts.id', $ids)->reorder('published_at', 'desc')
            ->orderBy('id')->limit(max(1, $limit))->get();
    }
}
