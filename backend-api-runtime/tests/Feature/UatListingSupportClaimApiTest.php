<?php
namespace Tests\Feature;

use App\Models\ListingReview;
use App\Models\Property;
use App\Models\Role;
use App\Models\SupportTask;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Concerns\ConfirmsListingImages;

class UatListingSupportClaimApiTest extends TestCase
{
    use RefreshDatabase;
    use ConfirmsListingImages;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Storage::fake('local');
    }

    public function test_listing_is_shared_until_one_support_agent_claims_it(): void
    {
        [, $ownerHeaders] = $this->user('claim-owner@example.test', '+967711100001');
        [$agentA, $agentAHeaders] = $this->user('claim-a@example.test', '+967711100002', ['support_agent']);
        [, $agentBHeaders] = $this->user('claim-b@example.test', '+967711100003', ['support_agent']);
        [, $managerHeaders] = $this->user('claim-manager@example.test', '+967711100004', ['support_manager']);

        $id = $this->createReady($ownerHeaders, 'Support claim property');
        $this->withHeaders($ownerHeaders)
            ->postJson("/api/properties/$id/submit")
            ->assertOk()
            ->assertJsonPath('data.review_status', 'submitted');

        $this->withHeaders($agentAHeaders)
            ->getJson('/api/admin/listing-review/queue')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $id);

        $this->withHeaders($agentBHeaders)
            ->getJson('/api/admin/listing-review/queue')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $id);

        $this->withHeaders($agentAHeaders)
            ->postJson("/api/admin/listing-review/listings/$id/start")
            ->assertOk()
            ->assertJsonPath('data.review_status', 'under_review');

        $this->assertDatabaseHas('properties', [
            'id' => $id,
            'review_assigned_to_user_id' => $agentA->id,
        ]);

        $this->withHeaders($agentBHeaders)
            ->getJson('/api/admin/listing-review/queue')
            ->assertOk()
            ->assertJsonPath('meta.total', 0);

        $this->withHeaders($agentAHeaders)
            ->getJson('/api/admin/listing-review/queue')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.review_status', 'under_review');

        $this->withHeaders($agentBHeaders)
            ->postJson("/api/admin/listing-review/listings/$id/start")
            ->assertStatus(409);

        $this->withHeaders($agentBHeaders)
            ->postJson("/api/admin/listing-review/listings/$id/approve")
            ->assertStatus(409);

        $this->withHeaders($managerHeaders)
            ->getJson('/api/admin/listing-review/queue')
            ->assertOk()
            ->assertJsonPath('meta.total', 1);

        $this->confirmListingImages($id, $agentAHeaders);
        $this->withHeaders($agentAHeaders)
            ->postJson("/api/admin/listing-review/listings/$id/approve", [
                'reason' => 'Support agent completed the claimed investigation.',
            ])
            ->assertOk()
            ->assertJsonPath('data.review_status', 'approved');
    }

    public function test_return_for_correction_retains_reviewer_and_conversation_on_resubmission(): void
    {
        [, $ownerHeaders] = $this->user('claim-return-owner@example.test', '+967711100011');
        [$reviewer, $agentAHeaders] = $this->user('claim-return-a@example.test', '+967711100012', ['support_agent']);
        [, $agentBHeaders] = $this->user('claim-return-b@example.test', '+967711100013', ['support_agent']);

        $id = $this->createReady($ownerHeaders, 'Claim return property');
        $this->withHeaders($ownerHeaders)->postJson("/api/properties/$id/submit")->assertOk();
        $this->withHeaders($agentAHeaders)->postJson("/api/admin/listing-review/listings/$id/start")->assertOk();
        $reason = 'Please correct the listing details before another investigation.';
        $submissionId = ListingReview::query()->where('listing_id', $id)->where('action', 'submitted')->sole()->id;
        $returnUrl = "/api/admin/listing-review/listings/$id/return";
        $decision = [
            'reason' => $reason,
            'submission_review_id' => $submissionId,
        ];
        $this->withHeaders($agentAHeaders)->postJson($returnUrl, $decision)
            ->assertOk()->assertJsonPath('data.review_status', 'returned_for_correction');
        $this->withHeaders($agentAHeaders)->postJson($returnUrl, $decision)
            ->assertOk()->assertJsonPath('data.review_status', 'returned_for_correction');
        $this->withHeaders($agentBHeaders)->postJson($returnUrl, $decision)->assertConflict();
        $this->withHeaders($agentAHeaders)->postJson($returnUrl, ['reason' => 'A different reason'] + $decision)->assertConflict();
        $this->assertSame(1, ListingReview::query()->where('listing_id', $id)->where('action', 'returned_for_correction')->count());

        $this->assertDatabaseHas('properties', [
            'id' => $id,
            'review_assigned_to_user_id' => $reviewer->id,
        ]);
        $returned = Property::query()->findOrFail($id);

        $task = SupportTask::where('source_type','listing_review')->where('source_id',$id)->sole();
        $this->assertSame('waiting_user',$task->status);
        $this->assertNull($task->sla_due_at);
        $firstMessage = ['body' => 'أحتاج توضيحًا لملاحظة المراجع.', 'client_key' => (string) Str::uuid()];
        $case = $this->withHeaders($ownerHeaders)->postJson("/api/support/listing-decisions/$id/review", $firstMessage)
            ->assertOk()->json('data.id');
        $this->assertDatabaseHas('support_cases',['id'=>$case, 'review_task_id'=>$task->id]);
        $this->assertDatabaseMissing('support_tasks',['source_type'=>'support_ticket','source_id'=>$case]);
        $message = ['body'=>'وضّحت بيانات الإعلان','client_key'=>'correction-1'];
        $this->withHeaders($ownerHeaders)->postJson("/api/support/cases/$case/messages",$message)->assertOk();
        $this->withHeaders($ownerHeaders)->postJson("/api/support/cases/$case/messages",$message)->assertOk();
        $this->assertSame(1,\App\Models\SupportCaseMessage::where('support_case_id',$case)->where('client_key','correction-1')->count());
        $this->withHeaders($agentAHeaders)->postJson("/api/admin/support/cases/$case/reply",['body'=>'وصل توضيحك','client_key'=>'staff-1'])->assertOk();
        $this->withHeaders($agentAHeaders)->postJson("/api/admin/support/cases/$case/reply",['body'=>'وصل توضيحك','client_key'=>'staff-1'])->assertOk();
        $this->withHeaders($agentAHeaders)->postJson("/api/admin/support/cases/$case/note",['body'=>'ملاحظة موظف خاصة'])->assertOk();
        $this->withHeaders($ownerHeaders)->getJson('/api/support/cases/mine')->assertOk()
            ->assertJsonPath('data.0.last_message_preview','وصل توضيحك')->assertJsonPath('data.0.unread_count',1)->assertJsonPath('meta.unread_count',1);
        $this->withHeaders($ownerHeaders)->getJson("/api/support/cases/$case")->assertOk()->assertJsonMissing(['body'=>'ملاحظة موظف خاصة']);
        $this->withHeaders($ownerHeaders)->getJson('/api/support/cases/mine')->assertJsonPath('data.0.unread_count',0)->assertJsonPath('meta.unread_count',0);
        $this->withHeaders($ownerHeaders)->postJson("/api/properties/$id", [
            'address' => 'Corrected claim test address',
        ])->assertOk()->assertJsonPath('data.id', $id)
            ->assertJsonPath('data.review_status', 'returned_for_correction')
            ->assertJsonPath('data.last_review_reason', $reason);
        $afterSave = $returned->fresh();
        $this->assertEquals($returned->submitted_at, $afterSave->submitted_at);
        $this->assertEquals($returned->reviewed_at, $afterSave->reviewed_at);
        $this->assertEquals($returned->review_assigned_at, $afterSave->review_assigned_at);
        $this->assertSame($reviewer->id, $afterSave->review_assigned_to_user_id);
        $this->assertSame('waiting_user', $task->fresh()->status);

        $this->withHeaders($ownerHeaders)->putJson("/api/properties/$id/sai", ['sai_payer' => 'buyer'])->assertOk();
        $submit = ['publish_now' => true];
        $this->withHeaders($ownerHeaders)->postJson("/api/properties/$id/submit", $submit)
            ->assertOk()->assertJsonPath('data.review_status', 'submitted');
        $this->withHeaders($ownerHeaders)->postJson("/api/properties/$id/submit", $submit)
            ->assertOk()->assertJsonPath('data.id', $id);
        $this->withHeaders($agentAHeaders)->postJson($returnUrl, $decision)->assertConflict();

        $task->refresh();
        $this->assertSame('needs_followup', $task->status);
        $this->assertSame($reviewer->id, $task->assigned_to_user_id);
        $this->assertEquals($returned->review_assigned_at, $returned->fresh()->review_assigned_at);
        $this->assertEquals($returned->fresh()->submitted_at->addHours(24), $task->sla_due_at);
        $this->assertDatabaseHas('support_cases', ['id' => $case, 'review_task_id' => $task->id]);
        $this->assertSame(2, ListingReview::query()->where('listing_id', $id)->where('action', 'submitted')->count());
        $this->assertDatabaseHas('listing_reviews', [
            'listing_id' => $id,
            'action' => 'submitted',
            'from_review_status' => 'returned_for_correction',
        ]);

        $this->withHeaders($agentBHeaders)->getJson('/api/admin/listing-review/queue')->assertOk()->assertJsonPath('meta.total', 0);
        $this->withHeaders($agentAHeaders)
            ->getJson('/api/admin/listing-review/queue')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $id);
    }

    public function test_reassigning_and_releasing_a_returned_listing_preserve_the_correction(): void
    {
        [, $ownerHeaders] = $this->user('claim-correction-owner@example.test', '+967711100021');
        [, $reviewerHeaders] = $this->user('claim-correction-reviewer@example.test', '+967711100022', ['support_agent']);
        [$nextReviewer, $nextHeaders] = $this->user('claim-correction-next@example.test', '+967711100023', ['support_agent']);
        [, $managerHeaders] = $this->user('claim-correction-manager@example.test', '+967711100024', ['support_manager']);

        $id = $this->createReady($ownerHeaders, 'Reassigned correction');
        $reviewUrl = "/api/admin/listing-review/listings/$id";
        $this->withHeaders($ownerHeaders)->postJson("/api/properties/$id/submit")->assertOk();
        $this->withHeaders($reviewerHeaders)->postJson("$reviewUrl/start")->assertOk();
        $reason = 'Please update the listing address.';
        $this->withHeaders($reviewerHeaders)->postJson("$reviewUrl/return", ['reason' => $reason])->assertOk();
        $task = SupportTask::where('source_type', 'listing_review')->where('source_id', $id)->sole();
        $taskUrl = "/api/admin/workspace/tasks/{$task->id}";

        $this->withHeaders($nextHeaders)->getJson('/api/admin/workspace/tasks')->assertOk();
        $this->withHeaders($managerHeaders)->putJson("$taskUrl/assign", ['user_id' => $nextReviewer->id])
            ->assertOk()->assertJsonPath('data.status', 'waiting_user');
        $this->withHeaders($nextHeaders)->getJson('/api/admin/workspace/tasks?scope=assigned')->assertOk()
            ->assertJsonPath('data.0.id', $task->id)
            ->assertJsonPath('data.0.can_claim', true)
            ->assertJsonPath('data.0.pickup_due_at', null);
        $this->withHeaders($nextHeaders)->postJson("$taskUrl/claim")
            ->assertOk()->assertJsonPath('data.status', 'waiting_user')->assertJsonPath('data.can_claim', false);
        $this->withHeaders($ownerHeaders)->getJson("/api/support/listing-decisions/$id")->assertOk()
            ->assertJsonPath('data.status', 'returned_for_correction')->assertJsonPath('data.reason', $reason);
        $this->assertDatabaseHas('properties', [
            'id' => $id, 'review_status' => 'returned_for_correction', 'review_assigned_to_user_id' => $nextReviewer->id,
        ]);

        $this->withHeaders($managerHeaders)->postJson("$taskUrl/release")
            ->assertOk()->assertJsonPath('data.status', 'waiting_user');
        $this->assertDatabaseHas('properties', [
            'id' => $id, 'review_status' => 'returned_for_correction', 'review_assigned_to_user_id' => null,
        ]);
        $this->withHeaders($nextHeaders)->postJson("$taskUrl/claim")->assertConflict();
        $this->withHeaders($ownerHeaders)->postJson("/api/properties/$id/submit")
            ->assertOk()->assertJsonPath('data.review_status', 'submitted');

        $task->refresh();
        $this->assertSame('needs_followup', $task->status);
        $this->assertNull($task->assigned_to_user_id);
        $this->withHeaders($nextHeaders)->postJson("$taskUrl/claim")
            ->assertOk()->assertJsonPath('data.assigned_to_user_id', $nextReviewer->id);
    }

    private function createReady(array $headers, string $title): int
    {
        $response = $this->withHeaders($headers)->post('/api/properties', $this->payload([
            'title' => $title,
            'images' => [UploadedFile::fake()->image('home.jpg')],
            'proof_documents' => [UploadedFile::fake()->image('proof.jpg')],
        ]));
        $response->assertCreated();
        return (int) $response->json('data.id');
    }

    private function user(string $email, string $phone, array $roles = []): array
    {
        $user = User::query()->create([
            'name' => 'Support Claim Test User',
            'email' => $email,
            'phone' => $phone,
            'phone_verified_at' => now(),
            'account_status' => User::STATUS_ACTIVE,
            'password' => Hash::make('StrongPass123!'),
        ]);
        $ids = [];
        foreach (array_unique(array_merge(['registered_user'], $roles)) as $key) {
            $role = Role::query()->where('key', $key)->firstOrFail();
            $ids[$role->id] = ['assigned_by_user_id' => null, 'created_at' => now()];
        }
        $user->roles()->sync($ids);
        $plain = 'claim_' . substr(hash('sha512', $email), 0, 80);
        $user->apiTokens()->create([
            'name' => 'listing-claim-test',
            'token_hash' => hash('sha256', $plain),
            'token_prefix' => substr($plain, 0, 12),
            'expires_at' => now()->addHour(),
        ]);
        return [$user, [
            'Authorization' => 'Bearer ' . $plain,
            'Accept' => 'application/json',
        ]];
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'title' => 'Support claim property',
            'description' => 'Listing support claim workflow test',
            'purpose' => 'sale',
            'type' => 'house',
            'price' => 60000000,
            'currency' => 'YER',
            'area_m2' => 230,
            'bedrooms' => 4,
            'bathrooms' => 3,
            'address' => 'Support claim test address',
            'latitude' => 15.3694,
            'longitude' => 44.1910,
            'contact_phone' => '+967700000000',
            'contact_whatsapp' => '+967700000000',
        ], $overrides);
    }
}
