<?php

namespace Tests\Feature;

use App\Models\Property;
use App\Models\SupportModerationAction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MapMarkerDiscoveryTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_marker_projection_keeps_pagination_cover_and_filters(): void
    {
        $owner = $this->owner();
        $first = $this->listing($owner, 15.30, 44.2, ['type' => 'shop', 'area_m2' => 86]);
        $second = $this->listing($owner, 15.35, 44.2, ['type' => 'shop', 'area_m2' => 90]);
        $second->images()->create(['path' => 'synthetic-a.jpg', 'is_primary' => false, 'sort_order' => 20]);
        $second->images()->create(['path' => 'synthetic-b.jpg', 'is_primary' => true, 'sort_order' => 0]);
        $this->listing($owner, 15.55, 44.2, ['type' => 'shop']);
        $this->listing($owner, 15.35, 44.2, ['type' => 'apartment']);
        $this->listing($owner, 15.35, 44.2, ['type' => 'shop', 'status' => 'draft']);
        $this->listing($owner, 15.35, 44.2, ['type' => 'shop'])
            ->forceFill(['availability_status' => 'sold'])->save();
        $moderated = $this->listing($owner, 15.35, 44.2, ['type' => 'shop']);
        SupportModerationAction::create([
            'actor_user_id' => $owner->id, 'user_id' => $owner->id, 'property_id' => $moderated->id,
            'scope' => 'listing', 'reason' => 'Synthetic effective restriction', 'expires_at' => now()->addDay(),
        ]);
        $this->getJson('/api/properties/'.$moderated->id)->assertNotFound();

        $bounds = ['south' => 15.30, 'west' => 44.10, 'north' => 15.4, 'east' => 44.3];
        $filters = ['purpose' => 'sale', 'type' => 'shop', 'per_page' => 1];
        $camera = array_combine(array_map(fn ($key) => 'view_'.$key, array_keys($bounds)), $bounds);
        $cards = $this->getJson('/api/properties?'.http_build_query($bounds + $filters))->assertOk();
        $pins = $this->getJson('/api/properties?'.http_build_query(
            $camera + $filters + ['representation' => 'markers'],
        ))->assertOk()->assertHeader('X-Aqer-Map-Contract', '1')
            ->assertHeader('Cache-Control', 'no-store, private');
        $pins->assertJsonPath('data.0.id', $second->id)->assertJsonPath('meta', $cards->json('meta') + ['map_contract' => 1]);
        $this->assertSame($cards->json('data.0.main_image'), $pins->json('data.0.main_image'));
        $this->assertSame($cards->json('data.0.area_m2'), $pins->json('data.0.area_m2'));
        foreach (['image_urls', 'documents', 'user_id', 'contact_phone', 'description', 'owner_key'] as $field) {
            $pins->assertJsonMissingPath("data.0.{$field}");
        }
        $saved = ['south' => 15.25, 'west' => 44.1, 'north' => 15.32, 'east' => 44.3];
        $this->getJson('/api/properties?'.http_build_query(
            $saved + $camera + $filters + ['representation' => 'markers'],
        ))->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $first->id);
        $this->getJson('/api/properties?'.http_build_query(
            $camera + $filters + ['representation' => 'markers', 'page' => 2],
        ))->assertOk()->assertJsonPath('data.0.id', $first->id);
    }

    public function test_ranked_viewport_clips_alternatives_on_both_sides_of_the_date_line(): void
    {
        $owner = $this->owner();
        $east = $this->listing($owner, 15, 179.995);
        $west = $this->listing($owner, 15, -179.995, ['price' => 110]);
        $outside = $this->listing($owner, 15, 179.986, ['price' => 110]);
        $query = ['south' => 14.99, 'west' => 179.99, 'north' => 15.01, 'east' => -179.99,
            'ranked_search' => 1, 'ranking_version' => 2, 'purpose' => 'sale', 'max_price' => 100];
        $legacy = $this->getJson('/api/properties?'.http_build_query($query))->assertOk();
        $this->assertContains($outside->id, array_column($legacy->json('data'), 'id'));
        $pins = $this->getJson('/api/properties?'.http_build_query(
            $query + ['representation' => 'markers', 'viewport' => 1],
        ))->assertOk()->assertHeader('X-Aqer-Ranked-Contract', '2');
        $this->assertSame([$east->id, $west->id], array_column($pins->json('data'), 'id'));
        $pins->assertJsonPath('data.0.discovery_match.kind', 'exact')
            ->assertJsonPath('data.1.discovery_match.kind', 'nearby');
    }

    public function test_marker_bounds_are_validated_before_search(): void
    {
        foreach ([
            'representation=markers&viewport=1',
            'representation=markers&viewport=1&south=&west=&north=&east=',
            'representation=markers&view_south=15',
            'representation=markers&view_south=16&view_west=44&view_north=15&view_east=45',
            'representation=unrecognized',
        ] as $query) {
            $this->getJson('/api/properties?'.$query)->assertUnprocessable();
        }
    }

    private function owner(): User
    {
        return User::create(['name' => 'Synthetic map owner', 'email' => 'map-owner@example.test',
            'password' => 'fixture-only', 'account_status' => 'active', 'phone_verified_at' => now()]);
    }

    private function listing(User $owner, float $latitude, float $longitude, array $overrides = []): Property
    {
        return Property::create($overrides + [
            'user_id' => $owner->id, 'title' => 'Synthetic map property', 'status' => 'published',
            'review_status' => 'approved', 'published_at' => now(), 'type' => 'house', 'purpose' => 'sale',
            'latitude' => $latitude, 'longitude' => $longitude, 'currency' => 'YER', 'price' => 100,
        ]);
    }
}
