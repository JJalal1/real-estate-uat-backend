<?php

namespace Tests\Feature;

use App\Models\AccountVerificationProfile;
use App\Models\MessageThread;
use App\Models\User;
use App\Services\ApiTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MessageParticipantProfileTest extends TestCase
{
    use RefreshDatabase;

    public function test_both_participants_can_open_the_other_profile_and_outsiders_cannot(): void
    {
        Storage::fake('local');
        [$customer, $customerHeaders] = $this->account([
            'name' => 'عميل لديه محادثة',
            'public_professional_bio' => 'نبذة عامة اختار المستخدم نشرها',
        ]);
        [$office, $officeHeaders] = $this->account();
        AccountVerificationProfile::query()->create([
            'user_id' => $office->id, 'type' => 'office', 'status' => 'approved',
            'reviewed_at' => now(), 'details' => ['office_name' => 'مكتب الركن', 'governorate' => 'ذمار'],
        ]);
        $this->post('/api/broker/profile/photo', ['photo' => UploadedFile::fake()->image('office.jpg')], $officeHeaders)
            ->assertOk();
        $rankedOffice = $this->getJson('/api/marketplace?governorate_code=DHAMAR')->assertOk()
            ->json('data.brokers.0');
        $this->assertSame($office->id, $rankedOffice['id']);

        [, $outsiderHeaders] = $this->account();
        $thread = $this->postJson("/api/brokers/{$office->id}/conversation?unified=1", [], $customerHeaders)
            ->assertCreated()->json('data');
        $url = "/api/messages/threads/{$thread['id']}/profile";
        $this->assertStringContainsString("/api/advertisers/{$office->id}/photo?v=", $thread['other_user']['avatar_url']);
        $this->assertSame($rankedOffice['photo_url'], $thread['other_user']['avatar_url']);
        $this->get($rankedOffice['photo_url'])->assertOk()->assertHeader('Content-Type', 'image/jpeg');

        $this->getJson($url)->assertUnauthorized();
        $this->getJson('/api/messages/threads/90000/profile')->assertUnauthorized();
        $this->getJson($url, $outsiderHeaders)->assertNotFound();
        $this->getJson("/api/advertisers/{$customer->id}/profile")->assertNotFound();
        $this->getJson($url, $officeHeaders)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertExactJson([
                'data' => [
                    'id' => $customer->id,
                    'name' => $customer->name,
                    'account_type' => 'individual',
                    'verified' => false,
                    'bio' => $customer->public_professional_bio,
                    'photo_url' => null,
                ],
                'meta' => ['has_public_advertiser_profile' => false],
            ]);

        $directoryProfile = $this->getJson("/api/advertisers/{$office->id}/profile")->assertOk()->json();
        $this->getJson($url, $customerHeaders)->assertOk()
            ->assertJsonPath('data.account_type', 'office')
            ->assertJsonPath('data.name', 'مكتب الركن')
            ->assertJsonPath('data.photo_url', $thread['other_user']['avatar_url'])
            ->assertExactJson($directoryProfile + ['meta' => ['has_public_advertiser_profile' => true]]);
    }

    public function test_inactive_or_ambiguous_conversation_peers_do_not_expose_a_profile(): void
    {
        [$viewer, $headers] = $this->account();
        [$peer] = $this->account();
        [$third] = $this->account();
        $thread = MessageThread::query()->create([
            'started_by_user_id' => $viewer->id,
            'conversation_key' => "broker:{$viewer->id}:{$peer->id}",
        ]);
        foreach ([$viewer, $peer] as $person) {
            $thread->participants()->create(['user_id' => $person->id, 'user_name_snapshot' => $person->name]);
        }
        $url = "/api/messages/threads/{$thread->id}/profile";
        $this->getJson($url, $headers)->assertOk()->assertJsonPath('data.id', $peer->id);

        $peer->forceFill(['account_status' => User::STATUS_DELETED])->save();
        $this->getJson($url, $headers)->assertNotFound();

        $peer->forceFill(['account_status' => User::STATUS_ACTIVE])->save();
        $thread->participants()->create(['user_id' => $third->id, 'user_name_snapshot' => $third->name]);
        $this->getJson($url, $headers)->assertNotFound();
    }

    private function account(array $attributes = []): array
    {
        $user = User::factory()->create();
        $user->forceFill($attributes + ['phone_verified_at' => now(), 'account_status' => User::STATUS_ACTIVE])->save();
        $token = app(ApiTokenService::class)->issue($user, Request::create('/'), 'profile-test');

        return [$user, ['Authorization' => 'Bearer '.$token['plain_text_token']]];
    }
}
