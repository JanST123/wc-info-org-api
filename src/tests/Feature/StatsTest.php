<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Controllers\Api\StatsController;
use App\Models\Toilet;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class StatsTest extends TestCase
{
    private array $createdToiletIds = [];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::forget(StatsController::CACHE_KEY);
    }

    protected function tearDown(): void
    {
        if (! empty($this->createdToiletIds)) {
            DB::table('toilet_properties')->whereIn('fk_toiletId', $this->createdToiletIds)->delete();
            Toilet::whereIn('id', $this->createdToiletIds)->delete();
        }
        Cache::forget(StatsController::CACHE_KEY);

        parent::tearDown();
    }

    public function test_stats_returns_accurate_active_toilet_counts_and_caches_result(): void
    {
        // Baseline counts before inserting test fixtures
        $baselineResponse = $this->withoutHeaders(['X-Api-Key'])->getJson('/stats');
        $baselineResponse->assertStatus(200)
            ->assertJsonStructure([
                'total',
                'qualified',
                'public_accessible',
                'wheelchair_accessible',
                'added_last_24h',
                'updated_last_24h',
                'cached_at',
            ]);
        $baseline = $baselineResponse->json();

        $now = now();
        $old = now()->subDays(5);

        // 1. Active, qualified, public + wheelchair, newly added (untouched -> NOT counted as updated_last_24h)
        $t1 = Toilet::create([
            'name' => 'Stats Active Qualified New',
            'owner' => 'City',
            'lat' => 52.52,
            'lon' => 13.40,
            'status' => 'active',
            'is_qualified' => 1,
            'created_at' => $now->copy()->subHours(2),
            'updated' => $now->copy()->subHours(2),
        ]);
        $this->createdToiletIds[] = $t1->id;
        DB::table('toilet_properties')->insert([
            ['fk_toiletId' => $t1->id, 'type' => 'public_accessible', 'value' => '1', 'user_overridden' => 0],
            ['fk_toiletId' => $t1->id, 'type' => 'has_wheelchair_access', 'value' => '1', 'user_overridden' => 0],
        ]);

        // 2. Active, unqualified, wheelchair only, created 5 days ago & updated 1h ago (-> counted as updated_last_24h)
        $t2 = Toilet::create([
            'name' => 'Stats Active Edited',
            'owner' => 'Cafe',
            'lat' => 52.52,
            'lon' => 13.40,
            'status' => 'active',
            'is_qualified' => 0,
            'created_at' => $old,
            'updated' => $now->copy()->subHour(),
        ]);
        $this->createdToiletIds[] = $t2->id;
        DB::table('toilet_properties')->insert([
            ['fk_toiletId' => $t2->id, 'type' => 'public_accessible', 'value' => '0', 'user_overridden' => 0],
            ['fk_toiletId' => $t2->id, 'type' => 'has_wheelchair_access', 'value' => '1', 'user_overridden' => 0],
        ]);

        // 3. Hidden toilet (must NOT be counted in any metric)
        $t3 = Toilet::create([
            'name' => 'Stats Hidden',
            'owner' => 'Hidden',
            'lat' => 52.52,
            'lon' => 13.40,
            'status' => 'hidden',
            'is_qualified' => 1,
            'created_at' => $now->copy()->subHour(),
            'updated' => $now,
        ]);
        $this->createdToiletIds[] = $t3->id;
        DB::table('toilet_properties')->insert([
            ['fk_toiletId' => $t3->id, 'type' => 'public_accessible', 'value' => '1', 'user_overridden' => 0],
            ['fk_toiletId' => $t3->id, 'type' => 'has_wheelchair_access', 'value' => '1', 'user_overridden' => 0],
        ]);

        // While cache is warm, /stats still returns the cached baseline snapshot
        $cachedResponse = $this->getJson('/stats');
        $cachedResponse->assertStatus(200);
        $this->assertSame($baseline['total'], $cachedResponse->json('total'));
        $this->assertSame($baseline['cached_at'], $cachedResponse->json('cached_at'));

        // After clearing cache, /stats reflects the new fixtures accurately
        Cache::forget(StatsController::CACHE_KEY);

        $freshResponse = $this->getJson('/stats');
        $freshResponse->assertStatus(200);
        $this->assertStringContainsString('public', (string) $freshResponse->headers->get('Cache-Control'));

        $fresh = $freshResponse->json();
        $this->assertSame($baseline['total'] + 2, $fresh['total']);
        $this->assertSame($baseline['qualified'] + 1, $fresh['qualified']);
        $this->assertSame($baseline['public_accessible'] + 1, $fresh['public_accessible']);
        $this->assertSame($baseline['wheelchair_accessible'] + 2, $fresh['wheelchair_accessible']);
        $this->assertSame($baseline['added_last_24h'] + 1, $fresh['added_last_24h']);
        $this->assertSame($baseline['updated_last_24h'] + 1, $fresh['updated_last_24h']);
    }
}
