<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;

/**
 * Short-lived caches for the trip / trip-request lists.
 *
 * Keys embed a generation number; bumping it invalidates every cached list at
 * once without Cache::flush(), which would also wipe unrelated entries
 * (rate limiters, locks, report and QuickBooks caches, ...).
 */
final class LogisticsListCache
{
    private const GENERATION_KEY = 'logistics_list_cache_generation';

    public static function key(string $scope, int|string|null $userId, array $params): string
    {
        return sprintf('%s_g%d_%s_%s', $scope, self::generation(), (string) $userId, md5(serialize($params)));
    }

    public static function bump(): void
    {
        Cache::forever(self::GENERATION_KEY, self::generation() + 1);
    }

    private static function generation(): int
    {
        return (int) Cache::get(self::GENERATION_KEY, 1);
    }
}
