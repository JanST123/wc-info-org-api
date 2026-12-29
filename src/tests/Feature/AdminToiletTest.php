<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Place;
use App\Models\Toilet;
use App\Models\ToiletPhoto;
use App\Models\ToiletProperty;
use App\Models\ToiletRevision;
use App\Services\GeminiPlaceMatchingService;
use App\Services\GoogleCostService;
use App\Services\GooglePlacesService;
use App\Services\S3PhotoStorageService;
use Carbon\Carbon;
use Tests\TestCase;

class AdminToiletTest extends TestCase
{
    private array $createdToiletIds = [];

    private array $createdPlaceIds = [];

    protected function tearDown(): void
    {
        if (! empty($this->createdToiletIds)) {
            ToiletRevision::whereIn('toilet_id', $this->createdToiletIds)->delete();
            ToiletPhoto::whereIn('fk_toiletId', $this->createdToiletIds)->delete();
            ToiletProperty::whereIn('fk_toiletId', $this->createdToiletIds)->delete();
            Toilet::whereIn('id', $this->createdToiletIds)->delete();
        }

        if (! empty($this->createdPlaceIds)) {
            Place::whereIn('place_id', $this->createdPlaceIds)->delete();
        }

        parent::tearDown();
    }

    public function test_legacy_qualify_and_delete_endpoints_are_removed(): void
    {
        $toilet = Toilet::create([
            'name' => 'Legacy Endpoint Test Toilet',
            'status' => 'active',
        ]);
        $this->createdToiletIds[] = $toilet->id;

        $resQualify = $this->get('/toilet/'.$toilet->id.'/admin-qualify');
        $resQualify->assertStatus(404);

        $resDelete = $this->get('/toilet/'.$toilet->id.'/admin-delete');
        $resDelete->assertStatus(404);
    }

    public function test_dashboard_lists_toilets_added_in_last_24_hours(): void
    {
        // 1. Active toilet created recently (e.g. 10 mins ago)
        $recentToilet = Toilet::create([
            'name' => 'Recent Admin Toilet 24h',
            'owner' => 'City Council',
            'lat' => 52.5200,
            'lon' => 13.4050,
            'status' => 'active',
            'created_at' => Carbon::now()->subMinutes(10),
        ]);
        $this->createdToiletIds[] = $recentToilet->id;

        // 2. Hidden toilet created recently (e.g. 5 mins ago) - should NOT be in recent list
        $recentHiddenToilet = Toilet::create([
            'name' => 'Recent Hidden Toilet 24h',
            'owner' => 'Private Office',
            'lat' => 52.5201,
            'lon' => 13.4051,
            'status' => 'hidden',
            'created_at' => Carbon::now()->subMinutes(5),
        ]);
        $this->createdToiletIds[] = $recentHiddenToilet->id;

        // 3. Deleted toilet created recently (e.g. 5 mins ago) - should NOT be in recent list
        $recentDeletedToilet = Toilet::create([
            'name' => 'Recent Deleted Toilet 24h',
            'status' => 'deleted',
            'created_at' => Carbon::now()->subMinutes(5),
        ]);
        $this->createdToiletIds[] = $recentDeletedToilet->id;

        // 4. Active toilet created 3 days ago - should NOT be in recent list
        $oldToilet = Toilet::create([
            'name' => 'Old Toilet 3 Days Ago',
            'status' => 'active',
            'created_at' => Carbon::now()->subDays(3),
        ]);
        $this->createdToiletIds[] = $oldToilet->id;

        $response = $this->withSession(['admin_logged_in' => true])
            ->get('/admin');

        $response->assertStatus(200);
        $response->assertSee('Recent Admin Toilet 24h');
        $response->assertSee((string) $recentToilet->id);
        $response->assertSee('deleteRecentToilet('.$recentToilet->id, false);

        // Hidden, deleted and old toilets should not appear in recent list
        $response->assertDontSee('Recent Hidden Toilet 24h');
        $response->assertDontSee('Recent Deleted Toilet 24h');
        $response->assertDontSee('Old Toilet 3 Days Ago');
    }

    public function test_dashboard_recent_toilets_displays_type_icons_source_and_place_emoji(): void
    {
        $placeId = 'place_recent_test_'.uniqid();
        Place::create([
            'place_id' => $placeId,
            'data' => [
                'id' => $placeId,
                'displayName' => ['text' => 'Central Station Restroom'],
                'types' => ['public_bathroom', 'train_station'],
            ],
        ]);
        $this->createdPlaceIds[] = $placeId;

        $toilet = Toilet::create([
            'name' => 'WC Central Station',
            'owner' => 'City Services',
            'lat' => 52.5200,
            'lon' => 13.4050,
            'status' => 'active',
            'source' => 'auto_crawl_with_public_bathroom',
            'place_id' => $placeId,
            'created_at' => Carbon::now()->subHours(2),
        ]);
        $this->createdToiletIds[] = $toilet->id;

        ToiletProperty::create([
            'fk_toiletId' => $toilet->id,
            'type' => 'has_wheelchair_access',
            'value' => '1',
        ]);
        ToiletProperty::create([
            'fk_toiletId' => $toilet->id,
            'type' => 'has_changing_table',
            'value' => '1',
        ]);
        ToiletProperty::create([
            'fk_toiletId' => $toilet->id,
            'type' => 'is_gender_separated',
            'value' => '1',
        ]);
        ToiletProperty::create([
            'fk_toiletId' => $toilet->id,
            'type' => 'comment',
            'value' => 'Next to platform 3 in waiting area',
        ]);

        $response = $this->withSession(['admin_logged_in' => true])
            ->get('/admin');

        $response->assertStatus(200);
        // Type icons
        $response->assertSee('♿');
        $response->assertSee('👶');
        $response->assertSee('🚹🚺');
        // Source badge
        $response->assertSee('AUTO CRAWL WITH PUBLIC BATHROOM');
        // Place emoji & name
        $response->assertSee('🚽');
        $response->assertSee('Central Station Restroom');
        // Comment in italics
        $response->assertSee('Next to platform 3 in waiting area');
        $response->assertSee('font-style: italic', false);
    }

    public function test_update_status_sets_toilet_to_deleted(): void
    {
        $toilet = Toilet::create([
            'name' => 'Toilet To Delete',
            'status' => 'active',
        ]);
        $this->createdToiletIds[] = $toilet->id;

        $response = $this->withSession(['admin_logged_in' => true])
            ->postJson("/admin/toilets/{$toilet->id}/status", [
                'status' => 'deleted',
            ]);

        $response->assertStatus(200);
        $response->assertJson([
            'success' => true,
            'toilet_id' => $toilet->id,
            'status' => 'deleted',
        ]);

        $toilet->refresh();
        $this->assertSame('deleted', $toilet->status);
        $this->assertTrue($toilet->isUserOverridden('status'));
    }

    public function test_find_toilet_by_id(): void
    {
        $toilet = Toilet::create([
            'name' => 'Searchable Toilet',
            'status' => 'active',
        ]);
        $this->createdToiletIds[] = $toilet->id;

        // Existing toilet
        $response = $this->withSession(['admin_logged_in' => true])
            ->post('/admin/toilets/find', ['id' => $toilet->id]);

        $response->assertRedirect(route('admin.toilets.show', ['id' => $toilet->id]));

        // Non-existing toilet
        $invalidResponse = $this->withSession(['admin_logged_in' => true])
            ->post('/admin/toilets/find', ['id' => 99999999]);

        $invalidResponse->assertRedirect(route('admin.index'));
        $invalidResponse->assertSessionHas('error');
    }

    public function test_show_toilet_view_renders_correctly(): void
    {
        $place = Place::create([
            'place_id' => 'ChIJtestplace123',
            'data' => [
                'displayName' => ['text' => 'Alexanderplatz Station'],
                'formattedAddress' => 'Alexanderplatz, 10178 Berlin',
            ],
        ]);
        $this->createdPlaceIds[] = $place->place_id;

        $toilet = Toilet::create([
            'name' => 'Show View Test Toilet',
            'owner' => 'DB Station',
            'lat' => 52.5215,
            'lon' => 13.4112,
            'place_id' => 'ChIJtestplace123',
            'status' => 'active',
            'is_qualified' => 1,
            'last_diff' => json_encode(['name' => ['old' => 'Old Name', 'new' => 'Show View Test Toilet']]),
        ]);
        $this->createdToiletIds[] = $toilet->id;

        ToiletProperty::create([
            'fk_toiletId' => $toilet->id,
            'type' => 'has_wheelchair_access',
            'value' => '1',
            'user_overridden' => 1,
        ]);

        ToiletProperty::create([
            'fk_toiletId' => $toilet->id,
            'type' => 'euro_key',
            'value' => 'yes',
            'user_overridden' => 1,
        ]);

        $response = $this->withSession(['admin_logged_in' => true])
            ->get('/admin/toilets/'.$toilet->id);

        $response->assertStatus(200);
        $response->assertSee('Show View Test Toilet');
        $response->assertSee('DB Station');
        $response->assertSee('ChIJtestplace123');
        $response->assertSee('Alexanderplatz Station');
        $response->assertDontSee('Current Place');
        $response->assertSee('Old Name');
        $response->assertSee('Wheelchair Accessible');
        $response->assertSee('Open in Google Maps');
        $response->assertSee('https://www.google.com/maps/search/?api=1&amp;query=52.5215,13.4112', false);
        $response->assertSee('Insert Open 24hrs');
        $response->assertSee('setOpen24Hours()');
    }

    public function test_update_toilet_details_and_properties(): void
    {
        $toilet = Toilet::create([
            'name' => 'Original Name',
            'owner' => 'Original Owner',
            'lat' => 52.5200,
            'lon' => 13.4050,
            'status' => 'hidden',
            'is_qualified' => 0,
        ]);
        $this->createdToiletIds[] = $toilet->id;

        $updateData = [
            'name' => 'Updated Admin Toilet',
            'owner' => 'Updated City Authority',
            'lat' => 52.5300,
            'lon' => 13.4150,
            'place_id' => 'ChIJnewplace456',
            'status' => 'active',
            'is_qualified' => '1',
            'contact_email' => 'admin@example.com',
            'source' => 'admin_panel',
            'is_unisex' => '1',
            'is_gender_separated' => '0',
            'has_wheelchair_access' => '1',
            'has_changing_table' => '1',
            'accessible_outside_opening_times' => '1',
            'public_accessible' => '1',
            'euro_key' => 'yes',
            'storage_space' => 'much',
            'address' => 'Sample Street 123',
            'website' => 'https://example.com/toilet',
            'comment' => 'Clean and accessible',
            'place_opening_hours' => json_encode([
                ['open' => ['day' => 1, 'hour' => 8, 'minute' => 0], 'close' => ['day' => 1, 'hour' => 20, 'minute' => 0]],
            ]),
            'custom_property_type' => ['comment'],
            'custom_property_value' => ['Updated comment via dynamic row'],
        ];

        $response = $this->withSession(['admin_logged_in' => true])
            ->post('/admin/toilets/'.$toilet->id, $updateData);

        $response->assertRedirect(route('admin.toilets.show', ['id' => $toilet->id]));
        $response->assertSessionHas('success');

        $toilet->refresh();
        $this->assertSame('Updated Admin Toilet', $toilet->name);
        $this->assertSame('Updated City Authority', $toilet->owner);
        $this->assertEquals(52.5300, $toilet->lat);
        $this->assertEquals(13.4150, $toilet->lon);
        $this->assertSame('ChIJnewplace456', $toilet->place_id);
        $this->assertSame('active', $toilet->status);
        $this->assertTrue((bool) $toilet->is_qualified);
        $this->assertSame('admin@example.com', $toilet->contact_email);
        $this->assertSame('admin_panel', $toilet->source);

        // Verify properties
        $this->assertEquals('1', $toilet->propertyValue('is_unisex'));
        $this->assertEquals('1', $toilet->propertyValue('has_wheelchair_access'));
        $this->assertEquals('1', $toilet->propertyValue('has_changing_table'));
        $this->assertEquals('1', $toilet->propertyValue('accessible_outside_opening_times'));
        $this->assertEquals('1', $toilet->propertyValue('public_accessible'));
        $this->assertEquals('yes', $toilet->propertyValue('euro_key'));
        $this->assertEquals('much', $toilet->propertyValue('storage_space'));
        $this->assertEquals('Sample Street 123', $toilet->propertyValue('address'));
        $this->assertEquals('https://example.com/toilet', $toilet->propertyValue('website'));
        $this->assertEquals('Updated comment via dynamic row', $toilet->propertyValue('comment'));

        // Verify diff recorded
        $this->assertNotEmpty($toilet->last_diff);
        $diff = json_decode((string) $toilet->last_diff, true);
        $this->assertArrayHasKey('name', $diff);
        $this->assertSame('Original Name', $diff['name']['old']);
        $this->assertSame('Updated Admin Toilet', $diff['name']['new']);
    }

    public function test_reschedule_discovery_sets_last_included_to_now(): void
    {
        $toilet = Toilet::create([
            'name' => 'Reschedule Test Toilet',
            'status' => 'active',
            'last_included' => Carbon::now()->subDays(10),
        ]);
        $this->createdToiletIds[] = $toilet->id;

        $response = $this->withSession(['admin_logged_in' => true])
            ->post('/admin/toilets/'.$toilet->id.'/reschedule-discovery');

        $response->assertRedirect(route('admin.toilets.show', ['id' => $toilet->id]));
        $response->assertSessionHas('success');

        $toilet->refresh();
        $this->assertNotNull($toilet->last_included);
        $this->assertTrue($toilet->last_included->isToday());
    }

    public function test_delete_photo_soft_and_hard(): void
    {
        $toilet = Toilet::create([
            'name' => 'Photo Test Toilet',
            'status' => 'active',
        ]);
        $this->createdToiletIds[] = $toilet->id;

        $photo1 = ToiletPhoto::create([
            'fk_toiletId' => $toilet->id,
            'filename' => 'test_photo_1.jpg',
            'filename_thumb' => 'test_photo_1.thumb.jpg',
        ]);

        $photo2 = ToiletPhoto::create([
            'fk_toiletId' => $toilet->id,
            'filename' => 'test_photo_2.jpg',
            'filename_thumb' => 'test_photo_2.thumb.jpg',
        ]);

        // Mock S3
        $s3Mock = $this->createMock(S3PhotoStorageService::class);
        $s3Mock->method('exists')->willReturn(true);
        $s3Mock->expects($this->any())->method('rename');
        $s3Mock->expects($this->any())->method('delete');
        $this->app->instance(S3PhotoStorageService::class, $s3Mock);

        // 1. Soft delete photo 1
        $resSoft = $this->withSession(['admin_logged_in' => true])
            ->post('/admin/toilets/'.$toilet->id.'/photos/'.$photo1->filename.'/delete');

        $resSoft->assertRedirect(route('admin.toilets.show', ['id' => $toilet->id]));
        $photo1->refresh();
        $this->assertNotNull($photo1->deleted_ts);
        $this->assertStringStartsWith('_DELETED_', $photo1->filename);

        // 2. Hard delete photo 2
        $resHard = $this->withSession(['admin_logged_in' => true])
            ->post('/admin/toilets/'.$toilet->id.'/photos/'.$photo2->filename.'/delete', ['hard' => 1]);

        $resHard->assertRedirect(route('admin.toilets.show', ['id' => $toilet->id]));
        $this->assertNull(ToiletPhoto::find($photo2->id));
    }

    public function test_update_toilet_with_use_place_coordinates_sets_lat_lon_and_removes_override(): void
    {
        $place = Place::create([
            'place_id' => 'ChIJplacecoords789',
            'data' => [
                'displayName' => ['text' => 'Coordinates Place'],
                'formattedAddress' => 'Places Street 10, Berlin',
                'location' => [
                    'latitude' => 52.5412,
                    'longitude' => 13.4412,
                ],
            ],
        ]);
        $this->createdPlaceIds[] = $place->place_id;

        $toilet = Toilet::create([
            'name' => 'Overridden Toilet',
            'lat' => 52.5100,
            'lon' => 13.4100,
            'place_id' => 'ChIJplacecoords789',
            'status' => 'active',
            'user_overridden' => ['lat', 'lon', 'name'],
        ]);
        $this->createdToiletIds[] = $toilet->id;

        $this->assertTrue($toilet->isUserOverridden('lat'));
        $this->assertTrue($toilet->isUserOverridden('lon'));
        $this->assertTrue($toilet->isUserOverridden('name'));

        $updateData = [
            'name' => 'Overridden Toilet',
            'place_id' => 'ChIJplacecoords789',
            'use_place_coordinates' => '1',
            'status' => 'active',
        ];

        $response = $this->withSession(['admin_logged_in' => true])
            ->post('/admin/toilets/'.$toilet->id, $updateData);

        $response->assertRedirect(route('admin.toilets.show', ['id' => $toilet->id]));
        $response->assertSessionHas('success');

        $toilet->refresh();
        $this->assertEquals(52.5412, $toilet->lat);
        $this->assertEquals(13.4412, $toilet->lon);
        $this->assertFalse($toilet->isUserOverridden('lat'));
        $this->assertFalse($toilet->isUserOverridden('lon'));
        $this->assertTrue($toilet->isUserOverridden('name'));
    }

    public function test_flagged_toilets_are_displayed_in_dashboard_with_properties(): void
    {
        $place = Place::create([
            'place_id' => 'ChIJflaggedplace123',
            'data' => [
                'displayName' => ['text' => 'Flagged Cafe Place'],
                'formattedAddress' => 'Flagged Street 1, Berlin',
            ],
        ]);
        $this->createdPlaceIds[] = $place->place_id;

        $toilet = Toilet::create([
            'name' => 'Flagged Toilet Item',
            'owner' => 'Flagged Owner',
            'lat' => 52.5200,
            'lon' => 13.4050,
            'place_id' => 'ChIJflaggedplace123',
            'status' => 'active',
            'flagged' => 1,
        ]);
        $this->createdToiletIds[] = $toilet->id;

        ToiletProperty::create([
            'fk_toiletId' => $toilet->id,
            'type' => 'comment',
            'value' => 'Needs place re-verification',
        ]);
        ToiletProperty::create([
            'fk_toiletId' => $toilet->id,
            'type' => 'address',
            'value' => 'Alexanderplatz 5, 10178 Berlin',
        ]);

        $response = $this->withSession(['admin_logged_in' => true])
            ->get('/admin');

        $response->assertStatus(200);
        $response->assertSee('Flagged Toilet Item');
        $response->assertSee('Needs place re-verification');
        $response->assertSee('Alexanderplatz 5, 10178 Berlin');
        $response->assertSee('Flagged Cafe Place');
        $response->assertSee('https://www.google.com/maps/search/?api=1&query=52.52,13.405', false);
    }

    public function test_flagged_toilets_display_latest_revision_diff_and_source(): void
    {
        // 1. Flagged toilet with a ToiletRevision (source + diff)
        $toiletWithRev = Toilet::create([
            'name' => 'Toilet With Revision',
            'status' => 'active',
            'flagged' => 1,
            'version' => 2,
        ]);
        $this->createdToiletIds[] = $toiletWithRev->id;

        ToiletRevision::create([
            'toilet_id' => $toiletWithRev->id,
            'version' => 1,
            'source' => 'api_add',
            'toilet_data' => ['name' => 'Initial Name'],
            'properties_data' => [],
            'diff' => null,
            'summary' => 'Initial',
            'created_at' => now()->subDay(),
        ]);

        ToiletRevision::create([
            'toilet_id' => $toiletWithRev->id,
            'version' => 2,
            'source' => 'update_from_place',
            'toilet_data' => ['name' => 'New Place Name'],
            'properties_data' => [],
            'diff' => [
                'name' => ['old' => 'Old Cafe Name', 'new' => 'New Place Name'],
                'has_wheelchair_access' => ['old' => null, 'new' => '1'],
            ],
            'summary' => 'Updated from Google Place',
            'created_at' => now(),
        ]);

        // 2. Flagged toilet with fallback last_diff on Toilet model
        $toiletWithLastDiff = Toilet::create([
            'name' => 'Toilet With Last Diff',
            'status' => 'active',
            'flagged' => 1,
            'source' => 'cron_discovery',
            'last_diff' => [
                'status' => ['old' => 'active', 'new' => 'hidden'],
            ],
        ]);
        $this->createdToiletIds[] = $toiletWithLastDiff->id;

        // 3. Flagged toilet without any diff
        $toiletWithoutDiff = Toilet::create([
            'name' => 'Toilet Without Any Diff',
            'status' => 'active',
            'flagged' => 1,
        ]);
        $this->createdToiletIds[] = $toiletWithoutDiff->id;

        $response = $this->withSession(['admin_logged_in' => true])
            ->get('/admin');

        $response->assertStatus(200);

        // Header check
        $response->assertSee('Last Revision Diff');

        // Toilet 1: source badge and diff content
        $response->assertSee('UPDATE FROM PLACE');
        $response->assertSee('v2');
        $response->assertSee('Old Cafe Name');
        $response->assertSee('New Place Name');
        $response->assertSee('has_wheelchair_access:');

        // Toilet 2: fallback source and last_diff
        $response->assertSee('CRON DISCOVERY');
        $response->assertSee('status:');
        $response->assertSee('hidden');

        // Toilet 3: no diff fallback
        $response->assertSee('Toilet Without Any Diff');
    }

    public function test_get_nearby_places_returns_places_json(): void
    {
        $toilet = Toilet::create([
            'name' => 'Nearby Places Toilet',
            'lat' => 52.5200,
            'lon' => 13.4050,
            'status' => 'active',
            'flagged' => 1,
        ]);
        $this->createdToiletIds[] = $toilet->id;

        // Mock GoogleCostService to ensure budget is available
        $costMock = $this->createMock(GoogleCostService::class);
        $costMock->method('hasBudget')->willReturn(true);
        $this->app->instance(GoogleCostService::class, $costMock);

        // Mock GooglePlacesService
        $placesMock = $this->createMock(GooglePlacesService::class);
        $placesMock->expects($this->once())
            ->method('nearbySearchRaw')
            ->with(52.5200, 13.4050, 0.04)
            ->willReturn([
                [
                    'id' => 'ChIJnewplace456',
                    'displayName' => ['text' => 'Nearby Restroom'],
                    'formattedAddress' => 'Nearby Str. 2',
                    'types' => ['public_bathroom'],
                    'location' => ['latitude' => 52.5201, 'longitude' => 13.4051],
                ],
            ]);
        $this->app->instance(GooglePlacesService::class, $placesMock);

        $response = $this->withSession(['admin_logged_in' => true])
            ->getJson("/admin/toilets/{$toilet->id}/nearby-places");

        $response->assertStatus(200);
        $response->assertJsonStructure(['places' => [['place_id', 'name', 'address', 'types', 'is_public_bathroom', 'distance_m']]]);
        $response->assertJsonFragment([
            'place_id' => 'ChIJnewplace456',
            'name' => 'Nearby Restroom',
            'is_public_bathroom' => true,
        ]);

        // Verify place was saved in places table
        $this->assertNotNull(Place::find('ChIJnewplace456'));
        $this->createdPlaceIds[] = 'ChIJnewplace456';
    }

    public function test_get_nearby_places_returns_429_when_budget_exceeded(): void
    {
        $toilet = Toilet::create([
            'name' => 'Nearby Places Toilet Budget Exceeded',
            'lat' => 52.5200,
            'lon' => 13.4050,
            'status' => 'active',
            'flagged' => 1,
        ]);
        $this->createdToiletIds[] = $toilet->id;

        $costMock = $this->createMock(GoogleCostService::class);
        $costMock->method('hasBudget')->willReturn(false);
        $this->app->instance(GoogleCostService::class, $costMock);

        $response = $this->withSession(['admin_logged_in' => true])
            ->getJson("/admin/toilets/{$toilet->id}/nearby-places");

        $response->assertStatus(429);
        $response->assertJson([
            'error' => 'Monthly Google Cloud API budget exceeded',
            'places' => [],
        ]);
    }

    public function test_assign_place_updates_toilet(): void
    {
        $place = Place::create([
            'place_id' => 'ChIJassignedplace999',
            'data' => [
                'displayName' => ['text' => 'Assigned Place'],
            ],
        ]);
        $this->createdPlaceIds[] = $place->place_id;

        $toilet = Toilet::create([
            'name' => 'Assign Place Toilet',
            'status' => 'active',
            'place_id' => null,
            'flagged' => 1,
        ]);
        $this->createdToiletIds[] = $toilet->id;

        $response = $this->withSession(['admin_logged_in' => true])
            ->postJson("/admin/toilets/{$toilet->id}/assign-place", [
                'place_id' => 'ChIJassignedplace999',
            ]);

        $response->assertStatus(200);
        $response->assertJson([
            'success' => true,
            'toilet_id' => $toilet->id,
            'place_id' => 'ChIJassignedplace999',
            'place_name' => 'Assigned Place',
        ]);

        $toilet->refresh();
        $this->assertEquals('ChIJassignedplace999', $toilet->place_id);
        $this->assertTrue($toilet->isUserOverridden('place_id'));
    }

    public function test_assign_place_with_apply_coordinates(): void
    {
        $place = Place::create([
            'place_id' => 'ChIJplacecoords999',
            'data' => [
                'displayName' => ['text' => 'Coord Place'],
                'location' => [
                    'latitude' => 52.52055,
                    'longitude' => 13.40555,
                ],
            ],
        ]);
        $this->createdPlaceIds[] = $place->place_id;

        $toilet = Toilet::create([
            'name' => 'Toilet with Old Coords',
            'status' => 'active',
            'lat' => 52.51000,
            'lon' => 13.40000,
            'place_id' => null,
            'flagged' => 1,
        ]);
        $this->createdToiletIds[] = $toilet->id;

        $response = $this->withSession(['admin_logged_in' => true])
            ->postJson("/admin/toilets/{$toilet->id}/assign-place", [
                'place_id' => 'ChIJplacecoords999',
                'apply_coordinates' => true,
                'lat' => 52.52055,
                'lon' => 13.40555,
            ]);

        $response->assertStatus(200);
        $response->assertJson([
            'success' => true,
            'toilet_id' => $toilet->id,
            'place_id' => 'ChIJplacecoords999',
            'lat' => 52.52055,
            'lon' => 13.40555,
            'coordinates_updated' => true,
        ]);

        $toilet->refresh();
        $this->assertEquals('ChIJplacecoords999', $toilet->place_id);
        $this->assertEquals(52.52055, (float) $toilet->lat);
        $this->assertEquals(13.40555, (float) $toilet->lon);
        $this->assertTrue($toilet->isUserOverridden('place_id'));
        $this->assertTrue($toilet->isUserOverridden('lat'));
        $this->assertTrue($toilet->isUserOverridden('lon'));
    }

    public function test_assign_place_with_public_accessible(): void
    {
        $place = Place::create([
            'place_id' => 'ChIJpublicplace999',
            'data' => [
                'displayName' => ['text' => 'Public Place'],
                'types' => ['public_bathroom'],
            ],
        ]);
        $this->createdPlaceIds[] = $place->place_id;

        $toilet = Toilet::create([
            'name' => 'Toilet for Public Access',
            'status' => 'active',
            'place_id' => null,
            'flagged' => 1,
        ]);
        $this->createdToiletIds[] = $toilet->id;

        $this->assertFalse($toilet->isFlagSet('public_accessible'));

        $response = $this->withSession(['admin_logged_in' => true])
            ->postJson("/admin/toilets/{$toilet->id}/assign-place", [
                'place_id' => 'ChIJpublicplace999',
                'set_public_accessible' => true,
            ]);

        $response->assertStatus(200);
        $response->assertJson([
            'success' => true,
            'toilet_id' => $toilet->id,
            'place_id' => 'ChIJpublicplace999',
            'public_accessible' => true,
            'is_public_bathroom' => true,
        ]);

        $toilet->refresh();
        $this->assertEquals('ChIJpublicplace999', $toilet->place_id);
        $this->assertTrue($toilet->isFlagSet('public_accessible'));
    }

    public function test_unflag_sets_flagged_to_false(): void
    {
        $toilet = Toilet::create([
            'name' => 'Toilet to Unflag',
            'status' => 'active',
            'flagged' => 1,
        ]);
        $this->createdToiletIds[] = $toilet->id;

        $response = $this->withSession(['admin_logged_in' => true])
            ->postJson("/admin/toilets/{$toilet->id}/unflag");

        $response->assertStatus(200);
        $response->assertJson([
            'success' => true,
            'toilet_id' => $toilet->id,
            'flagged' => false,
        ]);

        $toilet->refresh();
        $this->assertFalse((bool) $toilet->flagged);
    }

    public function test_toggle_flag(): void
    {
        $toilet = Toilet::create([
            'name' => 'Toggle Flag Toilet',
            'status' => 'active',
            'flagged' => 0,
        ]);
        $this->createdToiletIds[] = $toilet->id;

        $response = $this->withSession(['admin_logged_in' => true])
            ->postJson("/admin/toilets/{$toilet->id}/toggle-flag");

        $response->assertStatus(200);
        $response->assertJson([
            'success' => true,
            'toilet_id' => $toilet->id,
            'flagged' => true,
        ]);

        $toilet->refresh();
        $this->assertTrue((bool) $toilet->flagged);
    }

    public function test_ai_suggest_place_endpoint(): void
    {
        $toilet = Toilet::create([
            'name' => 'Toilet for AI Test',
            'lat' => 52.5200,
            'lon' => 13.4050,
            'status' => 'active',
            'flagged' => 1,
        ]);
        $this->createdToiletIds[] = $toilet->id;

        $aiMock = $this->createMock(GeminiPlaceMatchingService::class);
        $aiMock->expects($this->once())
            ->method('suggestPlace')
            ->willReturn([
                'success' => true,
                'matched' => true,
                'toilet_id' => $toilet->id,
                'toilet_name' => $toilet->name,
                'toilet_lat' => 52.5200,
                'toilet_lon' => 13.4050,
                'place' => [
                    'place_id' => 'ChIJaiplace123',
                    'name' => 'AI Matched Train Station',
                    'address' => 'Station Square 1',
                    'types' => ['train_station', 'transit_station'],
                    'lat' => 52.5201,
                    'lon' => 13.4051,
                    'distance_m' => 15,
                    'maps_url' => 'https://www.google.com/maps/search/?api=1&query=52.52,13.405&query_place_id=ChIJaiplace123',
                    'is_public_accessible' => true,
                ],
                'confidence' => 'high',
                'reasoning' => 'Matched with train station at the same coordinate.',
                'source' => 'nearby_gemini',
            ]);
        $this->app->instance(GeminiPlaceMatchingService::class, $aiMock);

        $response = $this->withSession(['admin_logged_in' => true])
            ->getJson("/admin/toilets/{$toilet->id}/ai-suggest-place");

        $response->assertStatus(200);
        $response->assertJson([
            'success' => true,
            'matched' => true,
            'place' => [
                'place_id' => 'ChIJaiplace123',
                'name' => 'AI Matched Train Station',
                'is_public_accessible' => true,
            ],
            'confidence' => 'high',
        ]);
    }

    public function test_ai_accept_place_updates_place_and_sets_public_accessible(): void
    {
        $place = Place::create([
            'place_id' => 'ChIJacceptedAiPlace777',
            'data' => [
                'displayName' => ['text' => 'Accepted Station'],
                'location' => [
                    'latitude' => 52.5205,
                    'longitude' => 13.4055,
                ],
            ],
        ]);
        $this->createdPlaceIds[] = $place->place_id;

        $toilet = Toilet::create([
            'name' => 'Toilet for AI Accept',
            'status' => 'active',
            'lat' => 52.5200,
            'lon' => 13.4050,
            'place_id' => null,
            'flagged' => 1,
        ]);
        $this->createdToiletIds[] = $toilet->id;

        $response = $this->withSession(['admin_logged_in' => true])
            ->postJson("/admin/toilets/{$toilet->id}/ai-accept-place", [
                'place_id' => 'ChIJacceptedAiPlace777',
                'set_public_accessible' => true,
            ]);

        $response->assertStatus(200);
        $response->assertJson([
            'success' => true,
            'toilet_id' => $toilet->id,
            'place_id' => 'ChIJacceptedAiPlace777',
            'lat' => 52.5205,
            'lon' => 13.4055,
            'public_accessible' => true,
        ]);

        $toilet->refresh();
        $this->assertEquals('ChIJacceptedAiPlace777', $toilet->place_id);
        $this->assertEquals(52.5205, $toilet->lat);
        $this->assertEquals(13.4055, $toilet->lon);
        $this->assertTrue($toilet->isUserOverridden('place_id'));
        $this->assertTrue($toilet->isUserOverridden('lat'));
        $this->assertTrue($toilet->isUserOverridden('lon'));
        $this->assertEquals('1', $toilet->propertyValue('public_accessible'));
    }

    public function test_quick_update_status_endpoint(): void
    {
        $toilet = Toilet::create([
            'name' => 'Toilet for Status Quick Change',
            'status' => 'active',
            'flagged' => 1,
        ]);
        $this->createdToiletIds[] = $toilet->id;

        $response = $this->withSession(['admin_logged_in' => true])
            ->postJson("/admin/toilets/{$toilet->id}/status", [
                'status' => 'hidden',
            ]);

        $response->assertStatus(200);
        $response->assertJson([
            'success' => true,
            'toilet_id' => $toilet->id,
            'status' => 'hidden',
        ]);

        $toilet->refresh();
        $this->assertEquals('hidden', $toilet->status);
        $this->assertTrue($toilet->isUserOverridden('status'));
    }

    public function test_ai_accept_place_with_false_public_accessible_explicitly_sets_property_to_zero(): void
    {
        $place = Place::create([
            'place_id' => 'ChIJacceptedFalsePlace999',
            'data' => [
                'displayName' => ['text' => 'Private Cafe'],
                'location' => [
                    'latitude' => 52.5100,
                    'longitude' => 13.4000,
                ],
            ],
        ]);
        $this->createdPlaceIds[] = $place->place_id;

        $toilet = Toilet::create([
            'name' => 'Toilet for AI Accept False',
            'status' => 'active',
            'lat' => 52.5000,
            'lon' => 13.3900,
            'place_id' => null,
            'flagged' => 1,
        ]);
        $this->createdToiletIds[] = $toilet->id;

        // Existing public_accessible was '1'
        ToiletProperty::create([
            'fk_toiletId' => $toilet->id,
            'type' => 'public_accessible',
            'value' => '1',
        ]);

        $response = $this->withSession(['admin_logged_in' => true])
            ->postJson("/admin/toilets/{$toilet->id}/ai-accept-place", [
                'place_id' => 'ChIJacceptedFalsePlace999',
                'set_public_accessible' => false,
            ]);

        $response->assertStatus(200);
        $response->assertJson([
            'success' => true,
            'toilet_id' => $toilet->id,
            'place_id' => 'ChIJacceptedFalsePlace999',
            'public_accessible' => false,
        ]);

        $toilet->refresh();
        $this->assertEquals('0', $toilet->propertyValue('public_accessible'));
        $this->assertFalse($toilet->isFlagSet('public_accessible'));
    }

    public function test_update_public_accessible_endpoint(): void
    {
        $toilet = Toilet::create([
            'name' => 'Toilet for Public Accessible Toggle',
            'status' => 'active',
            'flagged' => 1,
        ]);
        $this->createdToiletIds[] = $toilet->id;

        // 1. Set to true
        $resTrue = $this->withSession(['admin_logged_in' => true])
            ->postJson("/admin/toilets/{$toilet->id}/public-accessible", [
                'public_accessible' => true,
            ]);

        $resTrue->assertStatus(200);
        $resTrue->assertJson([
            'success' => true,
            'toilet_id' => $toilet->id,
            'public_accessible' => true,
        ]);

        $toilet->refresh();
        $this->assertEquals('1', $toilet->propertyValue('public_accessible'));
        $this->assertTrue($toilet->isFlagSet('public_accessible'));

        // 2. Set to false
        $resFalse = $this->withSession(['admin_logged_in' => true])
            ->postJson("/admin/toilets/{$toilet->id}/public-accessible", [
                'public_accessible' => false,
            ]);

        $resFalse->assertStatus(200);
        $resFalse->assertJson([
            'success' => true,
            'toilet_id' => $toilet->id,
            'public_accessible' => false,
        ]);

        $toilet->refresh();
        $this->assertEquals('0', $toilet->propertyValue('public_accessible'));
        $this->assertFalse($toilet->isFlagSet('public_accessible'));
    }

    public function test_update_qualified_endpoint(): void
    {
        $toilet = Toilet::create([
            'name' => 'Toilet for Qualified Toggle',
            'status' => 'active',
            'flagged' => 1,
            'is_qualified' => 0,
        ]);
        $this->createdToiletIds[] = $toilet->id;

        // 1. Set to true
        $resTrue = $this->withSession(['admin_logged_in' => true])
            ->postJson("/admin/toilets/{$toilet->id}/qualified", [
                'is_qualified' => true,
            ]);

        $resTrue->assertStatus(200);
        $resTrue->assertJson([
            'success' => true,
            'toilet_id' => $toilet->id,
            'is_qualified' => true,
        ]);

        $toilet->refresh();
        $this->assertTrue((bool) $toilet->is_qualified);

        // 2. Set to false
        $resFalse = $this->withSession(['admin_logged_in' => true])
            ->postJson("/admin/toilets/{$toilet->id}/qualified", [
                'is_qualified' => false,
            ]);

        $resFalse->assertStatus(200);
        $resFalse->assertJson([
            'success' => true,
            'toilet_id' => $toilet->id,
            'is_qualified' => false,
        ]);

        $toilet->refresh();
        $this->assertFalse((bool) $toilet->is_qualified);
    }

    public function test_inline_update_name_endpoint(): void
    {
        $toilet = Toilet::create([
            'name' => 'Old Name',
            'status' => 'active',
            'flagged' => 1,
        ]);
        $this->createdToiletIds[] = $toilet->id;

        $response = $this->withSession(['admin_logged_in' => true])
            ->postJson("/admin/toilets/{$toilet->id}/name", [
                'name' => 'Brand New Name',
            ]);

        $response->assertStatus(200);
        $response->assertJson([
            'success' => true,
            'toilet_id' => $toilet->id,
            'name' => 'Brand New Name',
            'display_name' => 'Brand New Name',
        ]);

        $toilet->refresh();
        $this->assertEquals('Brand New Name', $toilet->name);
        $this->assertTrue($toilet->isUserOverridden('name'));
    }

    public function test_map_context_endpoint_returns_target_toilet_places_and_nearby_toilets(): void
    {
        $targetToilet = Toilet::create([
            'name' => 'Main Target Toilet',
            'status' => 'active',
            'flagged' => 1,
            'lat' => 52.5200,
            'lon' => 13.4050,
            'place_id' => 'ChIJtarget123',
        ]);
        $this->createdToiletIds[] = $targetToilet->id;

        $targetPlace = Place::create([
            'place_id' => 'ChIJtarget123',
            'data' => [
                'displayName' => ['text' => 'Alexanderplatz Station'],
                'formattedAddress' => 'Alexanderplatz, 10178 Berlin',
                'types' => ['transit_station', 'train_station'],
                'location' => ['latitude' => 52.5205, 'longitude' => 13.4055],
            ],
        ]);
        $this->createdPlaceIds[] = $targetPlace->place_id;

        $nearbyToilet = Toilet::create([
            'name' => 'Nearby DB Toilet',
            'status' => 'active',
            'lat' => 52.5210,
            'lon' => 13.4060,
        ]);
        $this->createdToiletIds[] = $nearbyToilet->id;

        $response = $this->withSession(['admin_logged_in' => true])
            ->getJson("/admin/toilets/{$targetToilet->id}/map-context");

        $response->assertStatus(200);
        $response->assertJsonStructure([
            'toilet' => [
                'id', 'name', 'status', 'flagged', 'lat', 'lon', 'place_id', 'place_name',
            ],
            'google_places',
            'nearby_toilets',
        ]);

        $response->assertJsonPath('toilet.id', $targetToilet->id);
        $response->assertJsonPath('toilet.name', 'Main Target Toilet');
        $response->assertJsonPath('toilet.place_name', 'Alexanderplatz Station');

        // Verify nearby toilet is included
        $nearbyToilets = $response->json('nearby_toilets');
        $this->assertNotEmpty($nearbyToilets);
        $this->assertContains($nearbyToilet->id, array_column($nearbyToilets, 'id'));
    }

    public function test_map_context_with_viewport_bounds(): void
    {
        $targetToilet = Toilet::create([
            'name' => 'Target for Bounds',
            'status' => 'active',
            'lat' => 52.5200,
            'lon' => 13.4050,
        ]);
        $this->createdToiletIds[] = $targetToilet->id;

        $inViewToilet = Toilet::create([
            'name' => 'In View DB Toilet',
            'status' => 'active',
            'lat' => 52.5220,
            'lon' => 13.4070,
        ]);
        $this->createdToiletIds[] = $inViewToilet->id;

        $response = $this->withSession(['admin_logged_in' => true])
            ->getJson("/admin/toilets/{$targetToilet->id}/map-context?south=52.518&west=13.400&north=52.525&east=13.410");

        $response->assertStatus(200);
        $response->assertJsonStructure([
            'toilet',
            'google_places',
            'nearby_toilets',
        ]);

        $nearbyToilets = $response->json('nearby_toilets');
        $this->assertContains($inViewToilet->id, array_column($nearbyToilets, 'id'));
    }

    public function test_update_coordinates_from_admin_map(): void
    {
        $toilet = Toilet::create([
            'name' => 'Coordinate Update Test Toilet',
            'status' => 'active',
            'lat' => 52.5200,
            'lon' => 13.4050,
        ]);
        $this->createdToiletIds[] = $toilet->id;

        $response = $this->withSession(['admin_logged_in' => true])
            ->postJson("/admin/toilets/{$toilet->id}/coordinates", [
                'lat' => 52.52555,
                'lon' => 13.41234,
            ]);

        $response->assertStatus(200);
        $response->assertJson([
            'success' => true,
            'toilet_id' => $toilet->id,
            'lat' => 52.52555,
            'lon' => 13.41234,
        ]);

        $toilet->refresh();
        $this->assertEquals(52.52555, (float) $toilet->lat);
        $this->assertEquals(13.41234, (float) $toilet->lon);
        $this->assertTrue($toilet->isUserOverridden('lat'));
        $this->assertTrue($toilet->isUserOverridden('lon'));
    }

    public function test_show_toilet_view_displays_deleted_photos_and_timestamps(): void
    {
        $toilet = Toilet::create([
            'name' => 'Photo View Test Toilet',
            'status' => 'active',
        ]);
        $this->createdToiletIds[] = $toilet->id;

        $activePhoto = ToiletPhoto::create([
            'fk_toiletId' => $toilet->id,
            'filename' => 'active_img_123.jpg',
            'filename_thumb' => 'active_img_123.thumb.jpg',
        ]);

        $deletedPhoto = ToiletPhoto::create([
            'fk_toiletId' => $toilet->id,
            'filename' => '_DELETED_deleted_img_456.jpg',
            'filename_thumb' => '_DELETED_deleted_img_456.thumb.jpg',
            'deleted_ts' => Carbon::parse('2026-09-20 12:30:00'),
        ]);

        $response = $this->withSession(['admin_logged_in' => true])
            ->get('/admin/toilets/'.$toilet->id);

        $response->assertStatus(200);
        $response->assertSee('active_img_123.jpg');
        $response->assertSee('_DELETED_deleted_img_456.jpg');
        $response->assertSee('2026-09-20 12:30');
        $response->assertSee('Soft Delete');
        $response->assertSee('Restore');
        $response->assertSee('Permanent');
    }

    public function test_restore_photo_unprefixes_filename_and_clears_deleted_ts(): void
    {
        $toilet = Toilet::create([
            'name' => 'Restore Photo Test Toilet',
            'status' => 'active',
        ]);
        $this->createdToiletIds[] = $toilet->id;

        $photo = ToiletPhoto::create([
            'fk_toiletId' => $toilet->id,
            'filename' => '_DELETED_sample_pic.jpg',
            'filename_thumb' => '_DELETED_sample_pic.thumb.jpg',
            'deleted_ts' => Carbon::now()->subDays(2),
            'email_sent' => 2,
        ]);

        // Mock S3
        $s3Mock = $this->createMock(S3PhotoStorageService::class);
        $s3Mock->method('exists')->willReturn(true);
        $s3Mock->expects($this->exactly(2))
            ->method('rename')
            ->willReturnCallback(function ($toiletId, $old, $new) {
                return true;
            });
        $this->app->instance(S3PhotoStorageService::class, $s3Mock);

        $response = $this->withSession(['admin_logged_in' => true])
            ->post('/admin/toilets/'.$toilet->id.'/photos/'.$photo->filename.'/restore');

        $response->assertRedirect(route('admin.toilets.show', ['id' => $toilet->id]));
        $response->assertSessionHas('success');

        $photo->refresh();
        $this->assertSame('sample_pic.jpg', $photo->filename);
        $this->assertSame('sample_pic.thumb.jpg', $photo->filename_thumb);
        $this->assertNull($photo->deleted_ts);
        $this->assertSame(0, $photo->email_sent);
    }

    public function test_nearby_places_and_show_dropdown_display_restroom_and_wheelchair_emojis(): void
    {
        $placeId = 'ChIJ_cafe_wc_'.uniqid();
        $this->createdPlaceIds[] = $placeId;

        $toilet = Toilet::create([
            'name' => 'Toilet with Place Emojis',
            'lat' => 52.5200,
            'lon' => 13.4050,
            'status' => 'active',
        ]);
        $this->createdToiletIds[] = $toilet->id;

        $placesMock = $this->createMock(GooglePlacesService::class);
        $placesMock->method('nearbySearchRaw')
            ->willReturn([
                [
                    'id' => $placeId,
                    'displayName' => ['text' => 'Cafe with Restroom and Wheelchair'],
                    'formattedAddress' => 'Alexanderplatz 1',
                    'types' => ['cafe'],
                    'restroom' => true,
                    'accessibilityOptions' => [
                        'wheelchairAccessibleRestroom' => true,
                    ],
                    'location' => ['latitude' => 52.5201, 'longitude' => 13.4051],
                ],
            ]);
        $this->app->instance(GooglePlacesService::class, $placesMock);

        // 1. Check /admin/toilets/{id}/nearby-places JSON API returns ☕🚾♿️
        $resJson = $this->withSession(['admin_logged_in' => true])
            ->getJson("/admin/toilets/{$toilet->id}/nearby-places");

        $resJson->assertStatus(200);
        $resJson->assertJsonFragment([
            'place_id' => $placeId,
            'emoji' => '☕🚾♿️',
        ]);

        // 2. Check GET /admin/toilets/{id} Blade view renders option with ☕🚾♿️
        $resView = $this->withSession(['admin_logged_in' => true])
            ->get("/admin/toilets/{$toilet->id}");

        $resView->assertStatus(200);
        $resView->assertSee('☕🚾♿️ Cafe with Restroom and Wheelchair');
    }

    public function test_dashboard_flagged_toilets_displays_type_icons(): void
    {
        $flaggedToilet = Toilet::create([
            'name' => 'Flagged Toilet with Icons',
            'status' => 'active',
            'flagged' => 1,
            'source' => 'auto_crawl_with_public_bathroom',
        ]);
        $this->createdToiletIds[] = $flaggedToilet->id;

        ToiletProperty::create([
            'fk_toiletId' => $flaggedToilet->id,
            'type' => 'has_wheelchair_access',
            'value' => '1',
        ]);
        ToiletProperty::create([
            'fk_toiletId' => $flaggedToilet->id,
            'type' => 'is_unisex',
            'value' => '1',
        ]);
        ToiletProperty::create([
            'fk_toiletId' => $flaggedToilet->id,
            'type' => 'public_accessible',
            'value' => '1',
        ]);

        $response = $this->withSession(['admin_logged_in' => true])
            ->get('/admin');

        $response->assertStatus(200);
        $response->assertSee('Flagged Toilet with Icons');
        $response->assertSee('Wheelchair Accessible (♿)');
        $response->assertSee('Unisex (⚧)');
        $response->assertSee('Publicly Accessible (🌐)');
    }
}
