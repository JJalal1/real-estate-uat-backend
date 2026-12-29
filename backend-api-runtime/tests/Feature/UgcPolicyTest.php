<?php

namespace Tests\Feature;

use App\Models\Property;
use App\Models\User;
use App\Services\ApiTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class UgcPolicyTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_explicit_current_acceptance_allows_content_writes_for_that_account(): void
    {
        $this->enablePolicy();
        [$owner, $ownerHeaders] = $this->actor();
        [$author, $headers] = $this->actor();
        $listing = Property::create([
            'user_id' => $owner->id, 'title' => 'عقار اختبار',
            'description' => 'وصف اصطناعي للاختبار', 'purpose' => 'sale', 'type' => 'house',
            'price' => 100000, 'currency' => 'YER', 'area_m2' => 100, 'address' => 'صنعاء',
            'latitude' => 15.3694, 'longitude' => 44.191, 'status' => 'published',
            'review_status' => 'approved', 'published_at' => now(),
        ]);
        $comments = "/api/properties/{$listing->id}/comments";
        $body = ['body' => 'تعليق اصطناعي'];
        $capable = $headers + ['X-Aqari-UGC' => '1'];

        $this->getJson($comments)->assertOk()->assertJsonCount(0, 'data');
        $id = $this->getJson('/api/ugc-policy')->assertOk()
            ->assertJsonMissingPath('data.accepted')->assertJsonMissingPath('data.policy.approval_reference')
            ->json('data.policy.id');
        $this->getJson('/api/account/ugc-policy', $capable)->assertOk()->assertJsonPath('data.accepted', false);
        $this->postJson($comments, $body, $headers)->assertUnprocessable()
            ->assertJsonPath('code', 'ugc_policy_acceptance_required');
        $this->postJson($comments, $body, $capable)->assertStatus(428)->assertJsonPath('policy.id', $id);
        $this->assertDatabaseCount('listing_comments', 0);

        $accept = '/api/account/ugc-policy/accept';
        $this->postJson($accept, ['policy_id' => $id, 'accepted' => false], $capable)->assertUnprocessable();
        $this->postJson($accept, ['policy_id' => str_repeat('a', 64), 'accepted' => true], $capable)->assertConflict();
        $this->postJson($accept, ['policy_id' => $id, 'accepted' => true])->assertUnauthorized();
        $this->postJson($accept, ['policy_id' => $id, 'accepted' => true], $capable)
            ->assertOk()->assertJsonPath('data.accepted', true);
        $receipt = DB::table('ugc_policy_acceptances')->sole();
        $this->travel(1)->minutes();
        $this->postJson($accept, ['policy_id' => $id, 'accepted' => true], $capable)->assertOk();
        $this->assertEquals($receipt, DB::table('ugc_policy_acceptances')->sole());
        $this->assertSame($author->id, (int) $receipt->user_id);

        $this->postJson($comments, $body, $ownerHeaders)->assertUnprocessable();
        $comment = $this->postJson($comments, $body, $headers)->assertCreated()->json('data.id');
        config(['ugc_policy.version' => 'synthetic-2']);
        $this->patchJson("/api/comments/$comment", $body, $capable)->assertStatus(428);
        $this->postJson($accept, ['policy_id' => $id, 'accepted' => true], $capable)->assertConflict();
        $this->deleteJson("/api/comments/$comment", [], $headers)->assertOk();
        $this->getJson($comments)->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_missing_policy_blocks_guarded_content_only_when_enabled(): void
    {
        [, $headers] = $this->actor();
        $this->getJson('/api/ugc-policy')->assertOk()->assertJsonPath('data.policy', null);
        $this->getJson('/api/account/ugc-policy', $headers)->assertOk()->assertJsonPath('data.accepted', true);

        config(['ugc_policy.enabled' => true]);
        $this->postJson('/api/broker/profile/photo', [], $headers)->assertServiceUnavailable();
        $this->getJson('/api/properties')->assertOk();
        $this->getJson('/api/account/blocked-users', $headers)->assertOk();
        $this->assertDatabaseCount('ugc_policy_acceptances', 0);
    }

    public function test_listing_writes_use_account_guards_without_the_policy_required_for_other_content(): void
    {
        $this->enablePolicy();
        [, $headers] = $this->actor();
        $this->postJson('/api/broker/profile/photo', [], $headers)->assertUnprocessable()
            ->assertJsonPath('code', 'ugc_policy_acceptance_required');

        $draft = '/api/listing-editor-drafts/5fcd3428-83ad-4b85-8c54-457918e98282';
        $video = '0d8f93cb-e4cc-4b3e-9c1f-289642701c48';
        $listingWrites = [
            ['POST', '/api/properties'],
            ['POST', '/api/properties/1'],
            ['POST', '/api/properties/1/submit'],
            ['PUT', $draft],
            ['POST', "$draft/images/photo"],
            ['POST', "$draft/uploads/photo"],
            ['POST', "$draft/uploads/photo/offset"],
            ['POST', "$draft/uploads/photo/complete"],
            ['PUT', "$draft/video/files/$video"],
            ['POST', "$draft/video/$video/offset"],
            ['POST', "$draft/video/$video/complete"],
            ['POST', "$draft/video/$video/retry"],
        ];
        $routes = app('router')->getRoutes();
        foreach ($listingWrites as [$method, $path]) {
            $middleware = $routes->match(Request::create($path, $method))->gatherMiddleware();
            $this->assertContains('auth.api', $middleware);
            $this->assertContains('account.active', $middleware);
            $this->assertNotContains('ugc.accepted', $middleware);
        }
        foreach (['/api/properties/1/comments', '/api/properties/1/conversation', '/api/brokers/1/conversation',
            '/api/messages/threads/1/messages'] as $path) {
            $this->assertContains('ugc.accepted', $routes->match(Request::create($path, 'POST'))->gatherMiddleware());
        }
        foreach (['/api/reports', '/api/messages/threads/1/report', '/api/support/cases/1/messages'] as $path) {
            $this->assertNotContains('ugc.accepted', $routes->match(Request::create($path, 'POST'))->gatherMiddleware());
        }
    }

    private function enablePolicy(): void
    {
        config([
            'ugc_policy.enabled' => true,
            'ugc_policy.version' => 'synthetic-1',
            'ugc_policy.effective_at' => '2026-01-01T00:00:00+03:00',
            'ugc_policy.locale' => 'ar',
            'ugc_policy.terms_url' => 'https://example.test/policy/synthetic-1/terms',
            'ugc_policy.rules_url' => 'https://example.test/policy/synthetic-1/rules',
            'ugc_policy.approval_reference' => 'synthetic-fixture',
        ]);
    }

    private function actor(): array
    {
        $user = User::factory()->create([
            'account_status' => User::STATUS_ACTIVE,
            'phone_verified_at' => now(),
            'profile_completed_at' => now(),
        ]);
        $token = app(ApiTokenService::class)->issue($user, Request::create('/'));

        return [$user, ['Authorization' => 'Bearer '.$token['plain_text_token']]];
    }
}
