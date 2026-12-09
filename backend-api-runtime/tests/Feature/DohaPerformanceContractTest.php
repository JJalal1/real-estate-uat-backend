<?php

namespace Tests\Feature;

use App\Models\Property;
use App\Models\User;
use App\Services\PropertyDiscoveryFilterService;
use App\Services\RequestPerformance;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class DohaPerformanceContractTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->startOfDay());
        config(['background.reminders_via_scheduler' => true]);
    }

    public function test_cached_and_live_pages_keep_order_totals_prices_images_and_filters(): void
    {
        $owner = User::create(['name' => 'Synthetic owner', 'email' => 'perf-contract@example.test', 'password' => 'unusable']);
        for ($i = 0; $i < 8; $i++) $this->listing($owner, ['title' => 'Doha camera '.$i, 'price' => 100000 + $i]);
        $this->listing($owner, ['title' => 'Doha camera hidden', 'status' => 'draft', 'review_status' => 'draft']);
        foreach (['latest', 'price_asc', 'price_desc'] as $sort) {
            foreach ([1, 2, 9] as $page) {
                $url = '/api/properties?'.http_build_query(['search' => 'camera', 'per_page' => 3, 'page' => $page, 'sort' => $sort]);
                config(['background.discovery_search_cache' => null]);
                $live = $this->getJson($url)->assertOk()->json();
                config(['background.discovery_search_cache' => 'array', 'background.discovery_cache_public_feeds' => true]);
                $cold = $this->getJson($url)->assertOk()->json();
                $warm = $this->getJson($url)->assertOk()->json();
                $this->assertSame($live, $cold);
                $this->assertSame($live, $warm);
            }
        }
    }

    public function test_cached_ids_recheck_current_filters_and_private_visibility(): void
    {
        config(['background.discovery_search_cache' => 'array', 'background.discovery_cache_public_feeds' => true]);
        $owner = User::create(['name' => 'Synthetic owner', 'email' => 'perf-filter@example.test', 'password' => 'unusable']);
        $listing = $this->listing($owner, ['title' => 'Doha camera', 'price' => 100000]);
        $url = '/api/properties?search=camera&max_price=200000';
        $this->getJson($url)->assertOk()->assertJsonPath('data.0.id', $listing->id);
        // Simulate a committed external writer without a Laravel observer event.
        DB::table('properties')->where('id', $listing->id)->update(['price' => 300000]);
        $this->getJson($url)->assertOk()->assertJsonPath('meta.total', 0)->assertJsonCount(0, 'data');
        $this->getJson('/api/properties?search=camera')->assertOk()->assertJsonPath('data.0.id', $listing->id);
        DB::table('properties')->where('id', $listing->id)->update(['status' => 'draft', 'review_status' => 'draft']);
        $this->getJson('/api/properties?search=camera')->assertOk()->assertJsonPath('meta.total', 0)->assertJsonCount(0, 'data');
    }

    public function test_new_publication_invalidates_a_warm_catalog(): void
    {
        config(['background.discovery_search_cache' => 'array', 'background.discovery_cache_public_feeds' => true]);
        $owner = User::create(['name' => 'Synthetic owner', 'email' => 'perf-new@example.test', 'password' => 'unusable']);
        $this->listing($owner, ['title' => 'Old camera']);
        $this->getJson('/api/properties')->assertOk()->assertJsonPath('meta.total', 1);
        $new = $this->listing($owner, ['title' => 'New camera']);
        $this->getJson('/api/properties')->assertOk()->assertJsonPath('meta.total', 2)->assertJsonPath('data.0.id', $new->id);
    }

    public function test_a_changed_filter_fact_invalidates_even_a_cached_empty_page(): void
    {
        config(['background.discovery_search_cache' => 'array', 'background.discovery_cache_public_feeds' => true]);
        $owner = User::create(['name' => 'Synthetic owner', 'email' => 'perf-fact@example.test', 'password' => 'unusable']);
        $listing = $this->listing($owner, ['title' => 'Doha camera', 'bedrooms' => 1]);
        $url = '/api/properties?search=camera&min_bedrooms=2';
        $this->getJson($url)->assertOk()->assertJsonPath('meta.total', 0);
        $listing->forceFill(['bedrooms' => 3])->save();
        $this->getJson($url)->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $listing->id);
    }

    public function test_market_sections_preserve_payload_and_expire_spotlight(): void
    {
        $owner = User::create(['name' => 'Synthetic owner', 'email' => 'perf-market@example.test', 'password' => 'unusable']);
        $listing = $this->listing($owner, ['title' => 'Market camera']);
        $listing->forceFill(['spotlight_until' => now()->addSeconds(5)])->saveQuietly();
        $this->listing($owner, ['title' => 'Rent camera', 'purpose' => 'rent', 'monthly_rent' => 100000]);
        $url = '/api/marketplace?'.http_build_query(['governorate' => 'إب']);
        $live = $this->getJson($url)->assertOk()->json();
        config(['background.discovery_search_cache' => 'array', 'background.discovery_cache_public_feeds' => true]);
        $this->assertSame($live, $this->getJson($url)->assertOk()->json());
        $this->assertSame($live, $this->getJson($url)->assertOk()->json());
        $this->travel(6)->seconds();
        $this->getJson($url)->assertOk()->assertJsonCount(0, 'data.sections.spotlight');
    }

    public function test_postgres_normalization_keeps_the_legacy_expression_results(): void
    {
        if (DB::getDriverName() !== 'pgsql') $this->markTestSkipped('PostgreSQL expression parity needs PostgreSQL.');
        $service = app(PropertyDiscoveryFilterService::class);
        foreach (['أرض إِبّ', 'شَقّة حُـدّة', 'ٱلصنعاء آمنة على هدى', '', null, 'Doha CAMERA 42'] as $text) {
            $legacy = "lower(coalesce(title, ''))";
            foreach (['أ'=>'ا', 'إ'=>'ا', 'آ'=>'ا', 'ٱ'=>'ا', 'ى'=>'ي', 'ة'=>'ه', 'ً'=>'', 'ٌ'=>'', 'ٍ'=>'', 'َ'=>'', 'ُ'=>'', 'ِ'=>'', 'ّ'=>'', 'ْ'=>'', 'ٰ'=>'', 'ـ'=>''] as $from => $to) {
                $legacy = "replace({$legacy}, '{$from}', '{$to}')";
            }
            $row = DB::selectOne('select '.$legacy.' as legacy, '.$service->normalizedArabicSql('title').' as optimized from (select ?::text as title) fixture', [$text]);
            $this->assertSame($row->legacy, $row->optimized);
        }
    }

    public function test_profile_logs_numeric_groups_only_and_is_disabled_in_production(): void
    {
        config(['background.synthetic_timing' => true]);
        Log::spy();
        $response = $this->withHeaders(['X-Aqer-Load-Run' => 'phase1-contract'])->getJson('/api/properties')->assertOk();
        $this->assertNotNull($response->headers->get('Server-Timing'));
        Log::shouldHaveReceived('info')->once()->with('doha_phase1_timing', \Mockery::on(function (array $context): bool {
            return $context['route'] === 'properties' && $context['queries'] > 0
                && isset($context['query_groups']['listing_count']['total_ms'])
                && ! str_contains(json_encode($context), 'select ');
        }));
        app()->detectEnvironment(fn () => 'production');
        try {
            $this->withHeaders(['X-Aqer-Load-Run' => 'phase1-contract', 'X-Aqer-Diagnostics' => 'perf-109'])
                ->getJson('/api/properties')->assertOk()->assertHeaderMissing('Server-Timing');
        } finally {
            app()->detectEnvironment(fn () => 'testing');
        }
    }

    public function test_query_counters_never_retain_sql_or_bindings(): void
    {
        $metrics = new RequestPerformance(profileQueries: true);
        $metrics->query(12.5, 'select * from "properties" where secret = sensitive_literal');
        $metrics->query(2.5, 'select * from "property_images"');
        $this->assertSame(2, $metrics->queries);
        $this->assertSame(15.0, $metrics->databaseMs);
        $this->assertSame(['count' => 1, 'total_ms' => 12.5, 'max_ms' => 12.5], $metrics->queryGroups['listings']);
        $this->assertStringNotContainsString('sensitive_literal', json_encode($metrics));
    }

    private function listing(User $owner, array $overrides = []): Property
    {
        return Property::create(array_replace(['user_id' => $owner->id, 'title' => 'Synthetic listing',
            'description' => 'Synthetic description', 'type' => 'house', 'purpose' => 'sale', 'price' => 100000,
            'currency' => 'YER', 'latitude' => 13.96, 'longitude' => 44.18, 'address' => 'إب',
            'status' => 'published', 'review_status' => 'approved', 'availability_status' => 'available',
            'published_at' => now()], $overrides));
    }
}
