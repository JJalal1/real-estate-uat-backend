<?php

namespace Tests\Feature;

use App\Models\AccountVerificationProfile;
use App\Models\ContentModerationCatalog;
use App\Models\ContentModerationEvent;
use App\Models\ContentModerationRule;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\BrokerRankingService;
use App\Services\ContentModeration\ModerationCatalog;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ContentModerationVerificationWriteTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Storage::fake('local');
        Storage::fake('public');
        Http::preventStrayRequests();
        config(['content_moderation.enabled' => false]);
    }

    public function test_disabled_moderation_preserves_submission_and_legacy_approval(): void
    {
        [$owner, $headers] = $this->actor('disabled-owner');
        [$reviewer, $reviewerHeaders] = $this->actor('disabled-reviewer', ['accounts.verify_profiles']);
        $profile = $this->office($owner);
        $input = $this->officeInput(['office_name' => 'مكتب syntheticbad', 'governorate' => 'عدن syntheticbad']);

        $this->withHeaders($headers)->postJson('/api/account-verification', $input)->assertOk();
        $this->withHeaders($reviewerHeaders)->postJson($this->approvalPath($owner), ['note' => 'private syntheticbad note'])->assertOk();

        $this->assertSame(AccountVerificationProfile::STATUS_APPROVED, $profile->fresh()->status);
        $this->assertSame('مكتب syntheticbad', $profile->fresh()->details['office_name']);
        $this->assertSame('عدن syntheticbad', $profile->fresh()->details['governorate']);
        $this->assertSame($reviewer->id, $profile->fresh()->reviewed_by_user_id);
        $this->assertDatabaseCount('content_moderation_events', 0);
    }

    public function test_blocked_office_name_stops_before_upload_and_does_not_change_the_application(): void
    {
        [$owner, $headers] = $this->actor('blocked-owner');
        $profile = $this->office($owner);
        $before = $profile->fresh()->getAttributes();
        $documents = $profile->documents()->get()->toArray();
        $this->enable('block');

        $this->withHeaders($headers)->post('/api/account-verification', $this->officeInput([
            'office_name' => 'مكتب syntheticbad',
            'selfie' => UploadedFile::fake()->image('syntheticbad-selfie.jpg'),
        ]))->assertUnprocessable()->assertJsonPath('code', 'content_moderation_blocked')
            ->assertJsonValidationErrors('office_name');

        $this->assertSame($before, $profile->fresh()->getAttributes());
        $this->assertSame($documents, $profile->documents()->get()->toArray());
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertSame([], Storage::disk('public')->allFiles());
        $this->assertDatabaseMissing('audit_logs', ['action' => 'account.verification_submitted']);
    }

    public function test_governorate_review_preserves_the_application_and_only_enqueues_public_text(): void
    {
        [$owner, $headers] = $this->actor('review-owner');
        $profile = $this->office($owner);
        $before = $profile->fresh()->getAttributes();
        $this->enable('review');

        $response = $this->withHeaders($headers)->postJson('/api/account-verification', $this->officeInput([
            'governorate' => 'عدن syntheticbad',
            'commercial_register_number' => 'private-registration-marker',
            'district' => 'private-district-marker',
            'password' => 'private-password-marker',
            'token' => 'private-token-marker',
        ]))->assertStatus(202)->assertJsonPath('code', 'content_moderation_review_required')
            ->assertJsonStructure(['errors' => ['governorate']]);

        $event = ContentModerationEvent::query()->findOrFail($response->json('moderation.event_id'));
        $this->assertSame($owner->id, $event->actor_user_id);
        $this->assertSame('user', $event->subject_type);
        $this->assertSame($owner->id, $event->subject_id);
        $this->assertSame(['text' => 'عدن syntheticbad'], $event->pending_fields);
        $this->assertSame($before, $profile->fresh()->getAttributes());
        $raw = DB::table('content_moderation_events')->get()->toJson();
        foreach (['private-registration-marker', 'private-district-marker', 'private-password-marker', 'private-token-marker'] as $marker) {
            $this->assertStringNotContainsString($marker, $raw);
        }
    }

    public function test_submission_masks_public_fields_without_touching_private_verification_fields(): void
    {
        [$owner, $headers] = $this->actor('mask-owner');
        $profile = $this->office($owner);
        $documents = $profile->documents()->get()->toArray();
        $this->enable('hide');
        $input = $this->officeInput([
            'office_name' => 'مكتب syntheticbad', 'governorate' => 'عدن syntheticbad',
            'commercial_register_number' => 'syntheticbad', 'district' => 'syntheticbad',
            'neighborhood' => 'syntheticbad', 'street' => 'syntheticbad', 'landmark' => 'syntheticbad',
        ]);

        $this->withHeaders($headers)->postJson('/api/account-verification', $input)->assertOk();

        $details = $profile->fresh()->details;
        $this->assertSame('مكتب '.str_repeat('*', 12), $details['office_name']);
        $this->assertSame('عدن '.str_repeat('*', 12), $details['governorate']);
        foreach (['commercial_register_number', 'district', 'neighborhood', 'street', 'landmark'] as $field) {
            $this->assertSame('syntheticbad', $details[$field], $field);
        }
        $this->assertSame($input['office_phone'], $details['office_phone']);
        $this->assertSame($documents, $profile->documents()->get()->toArray());
        $this->assertSame(AccountVerificationProfile::STATUS_PENDING, $profile->fresh()->status);
    }

    public function test_required_document_validation_precedes_content_review_and_upload(): void
    {
        [$owner, $headers] = $this->actor('invalid-owner');
        $profile = $this->office($owner);
        $profile->documents()->where('kind', 'office_license')->delete();
        $this->enable('review');

        $this->withHeaders($headers)->postJson('/api/account-verification', $this->officeInput([
            'office_name' => 'مكتب syntheticbad',
        ]))->assertUnprocessable()->assertJsonValidationErrors('documents');

        $this->assertDatabaseCount('content_moderation_events', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_legacy_approval_blocks_unscanned_office_name_before_publishing(): void
    {
        [$owner] = $this->actor('legacy-block-owner');
        [, $headers] = $this->actor('legacy-block-reviewer', ['accounts.verify_profiles']);
        $profile = $this->office($owner, ['office_name' => 'مكتب syntheticbad']);
        $before = $profile->fresh()->getAttributes();
        $this->enable('block');

        $this->withHeaders($headers)->postJson($this->approvalPath($owner))->assertUnprocessable()
            ->assertJsonPath('code', 'content_moderation_blocked')->assertJsonValidationErrors('office_name');

        $this->assertSame($before, $profile->fresh()->getAttributes());
        $this->assertDatabaseMissing('audit_logs', ['action' => 'account.verification_approved']);
        $this->assertDatabaseMissing('user_notifications', ['user_id' => $owner->id, 'type' => 'account_verification_approved']);
    }

    public function test_legacy_governorate_review_is_owned_by_the_applicant_and_approval_does_not_grant_verification_rights(): void
    {
        [$owner, $ownerHeaders] = $this->actor('legacy-review-owner');
        [$verifier, $verifyHeaders] = $this->actor('legacy-verifier', ['accounts.verify_profiles']);
        [, $contentHeaders] = $this->actor('content-reviewer', ['content.moderate']);
        $profile = $this->office($owner, ['governorate' => 'عدن syntheticbad', 'commercial_register_number' => 'private-legacy-marker']);
        $this->enable('review');

        $response = $this->withHeaders($verifyHeaders)->postJson($this->approvalPath($owner), ['note' => 'private-verifier-note'])
            ->assertStatus(202)->assertJsonStructure(['errors' => ['governorate']]);
        $event = ContentModerationEvent::query()->findOrFail($response->json('moderation.event_id'));
        $this->assertSame($owner->id, $event->actor_user_id);
        $this->assertSame($owner->id, $event->subject_id);
        $this->assertSame(['text' => 'عدن syntheticbad'], $event->pending_fields);
        $this->assertSame(AccountVerificationProfile::STATUS_PENDING, $profile->fresh()->status);

        $this->withHeaders($contentHeaders)->postJson('/api/admin/content-moderation/events/'.$event->id.'/decision', [
            'expected_revision' => 1, 'decision' => 'approve', 'reason' => 'context_allowed',
        ])->assertOk()->assertJsonPath('data.status', 'approved');
        $this->assertSame(AccountVerificationProfile::STATUS_PENDING, $profile->fresh()->status);
        $this->withHeaders($ownerHeaders)->postJson($this->approvalPath($owner))->assertForbidden();
        $this->withHeaders($contentHeaders)->postJson($this->approvalPath($owner))->assertForbidden();

        $this->withHeaders($verifyHeaders)->postJson($this->approvalPath($owner), ['note' => 'private-verifier-note'])->assertOk();
        $this->assertSame(AccountVerificationProfile::STATUS_APPROVED, $profile->fresh()->status);
        $this->assertSame($verifier->id, $profile->fresh()->reviewed_by_user_id);
        $this->assertSame('private-verifier-note', $profile->fresh()->review_note);
        $this->assertSame('private-legacy-marker', $profile->fresh()->details['commercial_register_number']);
        $this->assertSame('applied', $event->fresh()->status);
        $this->assertNull($event->fresh()->pending_fields);
    }

    public function test_legacy_approval_masks_only_public_display_data_and_preserves_roles_notes_and_documents(): void
    {
        [$owner] = $this->actor('legacy-hide-owner');
        [$verifier, $headers] = $this->actor('legacy-hide-verifier', ['accounts.verify_profiles']);
        $profile = $this->office($owner, ['office_name' => 'مكتب syntheticbad', 'governorate' => 'عدن syntheticbad',
            'commercial_register_number' => 'syntheticbad', 'district' => 'syntheticbad']);
        $documents = $profile->documents()->get()->toArray();
        $ownerRoles = $owner->roleKeys(); $permissions = $verifier->effectivePermissionKeys();
        $this->enable('hide');

        $this->withHeaders($headers)->postJson($this->approvalPath($owner), ['note' => 'syntheticbad'])->assertOk();

        $current = $profile->fresh();
        $this->assertSame('مكتب '.str_repeat('*', 12), $current->details['office_name']);
        $this->assertSame('عدن '.str_repeat('*', 12), $current->details['governorate']);
        $this->assertSame('syntheticbad', $current->details['commercial_register_number']);
        $this->assertSame('syntheticbad', $current->details['district']);
        $this->assertSame('syntheticbad', $current->review_note);
        $this->assertSame($documents, $profile->documents()->get()->toArray());
        $this->assertSame($ownerRoles, $owner->fresh()->roleKeys());
        $this->assertSame($permissions, $verifier->fresh()->effectivePermissionKeys());
        $identity = app(BrokerRankingService::class)->publicIdentity($owner->fresh());
        $this->assertSame($current->details['office_name'], $identity['name']);
        $this->assertSame($current->details['governorate'], $identity['governorate']);
    }

    public function test_legacy_approval_keeps_document_and_status_validation_before_moderation(): void
    {
        [$owner] = $this->actor('legacy-invalid-owner');
        [, $headers] = $this->actor('legacy-invalid-reviewer', ['accounts.verify_profiles']);
        $profile = $this->office($owner, ['office_name' => 'مكتب syntheticbad']);
        $profile->documents()->where('kind', 'selfie')->delete();
        $this->enable('review');

        $this->withHeaders($headers)->postJson($this->approvalPath($owner))->assertConflict();
        $this->assertDatabaseCount('content_moderation_events', 0);
        $this->assertSame(AccountVerificationProfile::STATUS_PENDING, $profile->fresh()->status);
    }

    public function test_approval_rejects_a_changed_application_after_scanning_instead_of_overwriting_private_details(): void
    {
        [$owner] = $this->actor('concurrent-owner');
        [, $headers] = $this->actor('concurrent-reviewer', ['accounts.verify_profiles']);
        $profile = $this->office($owner);
        $this->enable('allow');
        $changed = false;
        $replacement = array_replace($profile->details, ['commercial_register_number' => 'newer-private-application']);
        DB::listen(function (QueryExecuted $query) use (&$changed, $profile, $replacement): void {
            if (!$changed && str_contains($query->sql, 'content_moderation_catalogs')) {
                $changed = true;
                DB::table('account_verification_profiles')->where('id', $profile->id)->update([
                    'details' => json_encode($replacement),
                ]);
            }
        });

        $this->withHeaders($headers)->postJson($this->approvalPath($owner))->assertConflict();

        $this->assertTrue($changed);
        $this->assertSame('newer-private-application', $profile->fresh()->details['commercial_register_number']);
        $this->assertSame(AccountVerificationProfile::STATUS_PENDING, $profile->fresh()->status);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'account.verification_approved']);
    }

    private function enable(string $action): void
    {
        ContentModerationRule::query()->create([
            'key' => 'verification-synthetic-marker', 'kind' => 'literal', 'category' => 'insults',
            'pattern' => 'syntheticbad', 'language' => 'en', 'surfaces' => ['public_name', 'public_text'],
            'enabled' => true, 'evasion' => false,
        ]);
        $catalog = ContentModerationCatalog::query()->findOrFail(1);
        $surfaces = $catalog->surfaces; $policies = $catalog->policies;
        foreach (['public_name', 'public_text'] as $surface) {
            $surfaces[$surface] = true;
            $policies[$surface]['insults'] = $action;
        }
        $catalog->forceFill(['surfaces' => $surfaces, 'policies' => $policies, 'revision' => $catalog->revision + 1])->save();
        app(ModerationCatalog::class)->invalidate();
        config(['content_moderation.enabled' => true]);
    }

    private function officeInput(array $changes = []): array
    {
        return array_replace([
            'type' => 'office', 'governorate' => 'عدن', 'district' => 'صيرة',
            'office_name' => 'مكتب القبول الاصطناعي', 'commercial_register_number' => 'synthetic-register',
            'neighborhood' => 'حي اصطناعي', 'street' => 'شارع اصطناعي', 'landmark' => 'معلم اصطناعي',
            'latitude' => 12.79, 'longitude' => 45.03, 'office_phone' => '+967700001234',
        ], $changes);
    }

    private function office(User $owner, array $changes = []): AccountVerificationProfile
    {
        $details = $this->officeInput($changes); unset($details['type']);
        $profile = $owner->accountVerificationProfile()->create([
            'type' => 'office', 'status' => 'pending', 'details' => $details, 'submitted_at' => now(),
        ]);
        foreach (['responsible_identity', 'selfie', 'commercial_register', 'office_license', 'office_frontage'] as $kind) {
            $profile->documents()->create(['kind' => $kind, 'path' => 'private/synthetic-verification/'.$owner->id.'/'.$kind.'.jpg',
                'original_name' => 'syntheticbad-'.$kind.'.jpg', 'mime_type' => 'image/jpeg', 'size_bytes' => 123]);
        }
        return $profile;
    }

    private function actor(string $key, array $permissions = []): array
    {
        $user = User::query()->create([
            'name' => 'حساب قبول اصطناعي', 'email' => $key.'@verification-moderation.test',
            'phone' => '+9677'.str_pad((string) (User::query()->count() + 1000), 8, '0', STR_PAD_LEFT),
            'phone_verified_at' => now(), 'profile_completed_at' => now(),
            'account_status' => User::STATUS_ACTIVE, 'password' => Hash::make('synthetic-password'),
        ]);
        $user->roles()->attach(Role::query()->where('key', 'registered_user')->value('id'));
        foreach ($permissions as $permission) {
            $user->permissionOverrides()->create(['permission_id' => Permission::query()->where('key', $permission)->value('id'), 'effect' => 'allow']);
        }
        $token = 'verification-moderation-'.hash('sha256', $key);
        $user->apiTokens()->create(['name' => 'synthetic-local', 'token_hash' => hash('sha256', $token),
            'token_prefix' => substr($token, 0, 12), 'expires_at' => now()->addHour()]);
        return [$user, ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json', 'X-Aqari-UGC' => '1']];
    }

    private function approvalPath(User $owner): string
    {
        return '/api/admin/account-verifications/'.$owner->id.'/approve';
    }
}
