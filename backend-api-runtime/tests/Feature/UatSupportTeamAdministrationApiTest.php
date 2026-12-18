<?php

namespace Tests\Feature;

use App\Models\Property;
use App\Models\Role;
use App\Models\ServiceOffering;
use App\Models\SupportTask;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class UatSupportTeamAdministrationApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_report_enters_the_same_inbox_for_staff_from_different_governorates(): void
    {
        [$first, $firstHeaders] = $this->actor(21, ['support_agent'], 'صنعاء');
        [$second, $secondHeaders] = $this->actor(22, ['support_agent'], 'ذمار');
        [$caseId, $task] = $this->report();
        $centerId = DB::table('support_teams')->where('code', 'general-support')->value('id');
        $this->assertSame((int) $centerId, (int) $task->support_team_id);
        $this->assertDatabaseCount('support_tasks', 1);

        $inbox = '/api/admin/workspace/tasks?scope=inbox&type=report';
        foreach ([$firstHeaders, $secondHeaders] as $headers) {
            $this->withHeaders($headers)->getJson($inbox)->assertOk()
                ->assertJsonPath('data.0.id', $task->id)->assertJsonMissingPath('data.0.support_team_name');
        }
        $claim = "/api/admin/workspace/tasks/{$task->id}/claim";
        $this->withHeaders($firstHeaders)->postJson($claim)->assertOk()->assertJsonPath('data.assigned_to_user_id', $first->id);
        $this->withHeaders($secondHeaders)->postJson($claim)->assertConflict();
        $this->withHeaders($secondHeaders)->getJson($inbox)->assertOk()->assertJsonCount(0, 'data');
        $this->withHeaders($secondHeaders)->getJson("/api/admin/workspace/tasks/{$task->id}/reports")->assertConflict();
        $this->assertDatabaseMissing('support_tasks', ['id' => $task->id, 'assigned_to_user_id' => $second->id]);
    }

    public function test_cutover_permanently_erases_the_manager_identity_and_releases_existing_work(): void
    {
        $role = Role::query()->create(['key' => 'support_manager', 'name_ar' => 'مدير دعم سابق', 'name_en' => 'Legacy manager']);
        [$former, $formerHeaders] = $this->actor(23, ['support_manager', 'support_agent']);
        [$worker, $workerHeaders] = $this->actor(24, ['support_agent']);
        [, $directorHeaders] = $this->actor(25, ['super_admin']);
        [$caseId, $task] = $this->report();
        $provinceTeam = DB::table('support_teams')->whereNotNull('governorate_id')->value('id');
        $task->forceFill(['support_team_id' => $provinceTeam, 'assigned_to_user_id' => $former->id,
            'assigned_to_name_snapshot' => $former->name, 'status' => 'in_progress', 'claimed_at' => now()])->save();
        DB::table('support_cases')->where('id', $caseId)->update([
            'assigned_to_user_id' => $former->id, 'assigned_to_name_snapshot' => $former->name, 'status' => 'in_progress',
        ]);
        DB::table('support_case_messages')->insert([
            'support_case_id' => $caseId, 'actor_user_id' => $former->id,
            'actor_name_snapshot' => $former->name, 'actor_role' => 'staff',
            'body' => 'رسالة سابقة في البلاغ', 'created_at' => now(),
        ]);
        DB::table('support_case_events')->insert([
            'support_case_id' => $caseId, 'actor_user_id' => $former->id,
            'actor_name_snapshot' => $former->name, 'event' => 'replied', 'created_at' => now(),
        ]);
        $listing = Property::query()->firstOrFail();
        $thread = $this->withHeaders($formerHeaders)->postJson("/api/properties/{$listing->id}/conversation")
            ->assertSuccessful()->json('data.id');
        $this->withHeaders($formerHeaders)->postJson("/api/messages/threads/$thread/messages", [
            'body' => 'رسالة محفوظة في المحادثة',
        ])->assertCreated();
        $this->withHeaders($formerHeaders)->postJson("/api/messages/threads/$thread/report", [
            'reason' => 'abuse', 'details' => 'ملاحظة تحتاج إلى مراجعة المحادثة.',
        ])->assertCreated();
        $complaint = \App\Models\ConversationReport::query()->sole()->id;
        $offer = ServiceOffering::query()->create([
            'code' => 'test_account_service', 'name_ar' => 'خدمة حساب', 'name_en' => 'Account service',
            'target_type' => 'account', 'duration_days' => 7, 'price_amount' => 100, 'currency' => 'YER', 'is_active' => true,
        ]);
        config(['digital_services.checkout_enabled'=>true]);
        $order = $this->withHeaders($formerHeaders)->postJson('/api/services/orders', ['offering_id' => $offer->id])
            ->assertCreated()->json('data.id');

        $migration = require database_path('migrations/2026_11_30_000000_unify_support_center.php');
        $migration->up();
        $migration->up();

        $this->assertDatabaseMissing('roles', ['id' => $role->id]);
        $this->assertDatabaseMissing('user_role', ['user_id' => $former->id]);
        $this->assertDatabaseMissing('api_tokens', ['user_id' => $former->id]);
        $this->assertDatabaseMissing('users', ['email' => $former->email]);
        $this->assertDatabaseHas('users', ['id' => $former->id, 'phone' => null, 'account_status' => User::STATUS_DELETED]);
        $this->assertDatabaseHas('support_cases', ['id' => $caseId, 'assigned_to_user_id' => null, 'status' => 'open']);
        $this->withHeaders($formerHeaders)->getJson('/api/auth/me')->assertUnauthorized();
        $this->withHeaders($directorHeaders)->getJson('/api/admin/access/users?search='.urlencode($former->name))
            ->assertOk()->assertJsonCount(0, 'data');
        $this->withHeaders($directorHeaders)->putJson("/api/admin/access/users/{$worker->id}/roles", ['role_keys' => ['support_manager']])
            ->assertUnprocessable();
        $this->withHeaders($workerHeaders)->postJson("/api/admin/workspace/tasks/{$task->id}/claim")
            ->assertOk()->assertJsonPath('data.assigned_to_user_id', $worker->id);
        $this->withHeaders($workerHeaders)->getJson("/api/admin/workspace/tasks/{$task->id}/reports")
            ->assertOk()->assertJsonMissing(['actor_name' => $former->name]);
        $this->withHeaders($workerHeaders)->postJson("/api/admin/workspace/tasks/{$task->id}/escalate", [
            'reason' => 'مراجعة المحادثة المرفقة.',
        ])->assertOk();
        $this->withHeaders($directorHeaders)->getJson("/api/admin/messages/reports/$complaint/content")->assertOk()
            ->assertJsonPath('data.report.reporter_name', 'مستخدم محذوف')
            ->assertJsonPath('data.messages.0.sender_name', null)
            ->assertJsonPath('data.messages.0.body', 'رسالة محفوظة في المحادثة')
            ->assertJsonMissing(['name' => $former->name]);
        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $listing->user_id, 'type' => 'message_received', 'entity_id' => $thread, 'title' => 'رسالة جديدة',
        ]);
        $this->getJson("/api/advertisers/{$former->id}/ratings/summary")->assertNotFound();
        $this->withHeaders($directorHeaders)->getJson("/api/admin/payments/orders/$order")->assertOk()
            ->assertJsonPath('data.user_name', null)->assertJsonPath('data.target_title', null)
            ->assertJsonPath('data.events.0.actor_name', null)->assertJsonPath('data.amount', '100.00');
        $this->assertDatabaseHas('payment_events', ['service_order_id' => $order, 'actor_name_snapshot' => $former->name]);
    }

    public function test_team_management_is_retired_and_staff_can_contact_each_other_directly(): void
    {
        [, $director] = $this->actor(26, ['super_admin']);
        [, $staff] = $this->actor(27, ['support_agent'], 'صنعاء');
        [$peer, $peerHeaders] = $this->actor(28, ['support_agent'], 'ذمار');

        $this->withHeaders($director)->getJson('/api/admin/workspace/teams')->assertNotFound();
        $this->withHeaders($director)->postJson('/api/admin/workspace/teams', ['name' => 'Legacy team'])->assertNotFound();
        $this->withHeaders($director)->getJson('/api/admin/workspace/general-manager/operations')
            ->assertOk()->assertJsonMissingPath('data.teams');
        $contacts = $this->withHeaders($staff)->getJson('/api/admin/workspace/staff-contacts')->assertOk();
        $contacts->assertJsonFragment(['user_id' => $peer->id, 'channel' => 'peer']);
        $contacts->assertJsonMissingPath('data.0.team_name');
        $this->withHeaders($staff)->postJson('/api/admin/workspace/staff-messages', ['channel' => 'team', 'member_id' => $peer->id])
            ->assertUnprocessable();
        $threadId = $this->withHeaders($staff)->postJson('/api/admin/workspace/staff-messages', ['channel' => 'peer', 'member_id' => $peer->id])
            ->assertOk()->json('data.id');
        $this->withHeaders($peerHeaders)->getJson("/api/admin/workspace/staff-messages/$threadId")->assertOk()
            ->assertJsonPath('data.id', $threadId);
    }

    private function report(): array
    {
        [$advertiser] = $this->actor(29, []);
        $listing = Property::query()->create([
            'user_id' => $advertiser->id, 'title' => 'إعلان اختبار', 'type' => 'apartment',
            'purpose' => 'sale', 'price' => 10000, 'latitude' => 15.36, 'longitude' => 44.19,
            'status' => 'published', 'review_status' => 'approved', 'published_at' => now(),
        ]);

        foreach (range(30, 35) as $suffix) {
            [, $reporter] = $this->actor($suffix, []);
            $this->withHeaders($reporter)->postJson('/api/reports', [
                'target_type' => 'listing', 'target_id' => $listing->id,
                'reason' => 'misleading', 'details' => 'تفاصيل الإعلان تحتاج مراجعة.',
            ])->assertCreated();
        }

        return [DB::table('support_cases')->min('id'), SupportTask::query()->where('source_type', 'report')->sole()];
    }

    private function actor(int $suffix, array $roles, ?string $governorate = null): array
    {
        $user = User::factory()->create([
            'name' => "Support fixture $suffix", 'phone' => '+9677412345'.$suffix,
            'phone_verified_at' => now(), 'profile_completed_at' => now(), 'account_status' => User::STATUS_ACTIVE,
            'marketplace_governorate' => $governorate,
        ]);
        $user->roles()->attach(Role::query()->whereIn('key', ['registered_user', ...$roles])->pluck('id'));
        $token = hash('sha512', 'unified-support-fixture-'.$suffix);
        $user->apiTokens()->create([
            'name' => 'unified-support', 'token_hash' => hash('sha256', $token),
            'token_prefix' => substr($token, 0, 12), 'expires_at' => now()->addHour(),
        ]);

        return [$user, ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json']];
    }
}
