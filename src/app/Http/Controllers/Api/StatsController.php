<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class StatsController extends Controller
{
    public const CACHE_KEY = 'api:stats:v1';

    /**
     * Public database statistics for active toilets.
     *
     * Returns aggregated counts for active toilets including qualified,
     * publicly accessible, wheelchair-accessible, and 24-hour activity metrics.
     * Results are cached server-side to avoid unnecessary database load.
     */
    public function stats(): JsonResponse
    {
        $ttlSeconds = max(1, (int) config('wcinfo.stats_cache_ttl', 300));

        $data = Cache::remember(self::CACHE_KEY, $ttlSeconds, function (): array {
            $since = now()->subHours(24);

            $counts = DB::table('toilets')
                ->where('status', 'active')
                ->selectRaw('COUNT(*) as total')
                ->selectRaw('COALESCE(SUM(CASE WHEN is_qualified = 1 THEN 1 ELSE 0 END), 0) as qualified')
                ->selectRaw('COALESCE(SUM(CASE WHEN created_at >= ? THEN 1 ELSE 0 END), 0) as added_last_24h', [$since])
                ->selectRaw(
                    'COALESCE(SUM(CASE WHEN updated >= ? AND (created_at IS NULL OR updated > created_at) THEN 1 ELSE 0 END), 0) as updated_last_24h',
                    [$since]
                )
                ->first();

            $properties = DB::table('toilet_properties as tp')
                ->join('toilets as t', 't.id', '=', 'tp.fk_toiletId')
                ->where('t.status', 'active')
                ->whereIn('tp.type', ['public_accessible', 'has_wheelchair_access'])
                ->where('tp.value', '1')
                ->selectRaw('tp.type, COUNT(DISTINCT tp.fk_toiletId) as cnt')
                ->groupBy('tp.type')
                ->pluck('cnt', 'type');

            return [
                'total' => (int) ($counts->total ?? 0),
                'qualified' => (int) ($counts->qualified ?? 0),
                'public_accessible' => (int) ($properties->get('public_accessible', 0)),
                'wheelchair_accessible' => (int) ($properties->get('has_wheelchair_access', 0)),
                'added_last_24h' => (int) ($counts->added_last_24h ?? 0),
                'updated_last_24h' => (int) ($counts->updated_last_24h ?? 0),
                'cached_at' => now()->toIso8601String(),
            ];
        });

        return response()
            ->json($data)
            ->header('Cache-Control', sprintf('public, max-age=%d', min($ttlSeconds, 60)));
    }
}
