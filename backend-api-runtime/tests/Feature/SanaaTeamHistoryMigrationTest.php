<?php

namespace Tests\Feature;

use App\Models\Governorate;
use App\Models\SupportTask;
use App\Models\SupportTeam;
use App\Models\User;
use App\Services\SanaaRegion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class SanaaTeamHistoryMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_existing_merge_keeps_threads_tasks_and_canonical_membership_decisions(): void
    {
        $legacy = Governorate::query()->updateOrCreate(
            ['code' => SanaaRegion::LEGACY_CODE],
            ['name_ar' => 'أمانة العاصمة', 'is_active' => true],
        );
        $canonical = Governorate::query()->updateOrCreate(
            ['code' => 'SANAA'],
            ['name_ar' => 'صنعاء', 'is_active' => true],
        );
        $manager = User::factory()->create();
        $agent = User::factory()->create();
        $muted = User::factory()->create();
        $target = SupportTeam::query()->updateOrCreate(
            ['code' => 'gov-SANAA'],
            ['governorate_id' => $canonical->id, 'name_ar' => 'دعم صنعاء', 'is_active' => true],
        );
        $former = SupportTeam::query()->updateOrCreate(
            ['code' => 'gov-'.SanaaRegion::LEGACY_CODE],
            ['governorate_id' => $legacy->id, 'manager_user_id' => $manager->id,
                'name_ar' => 'دعم أمانة العاصمة', 'is_active' => true],
        );
        foreach ([$agent, $muted] as $member) {
            DB::table('support_team_members')->insert([
                'support_team_id' => $former->id, 'user_id' => $member->id,
                'member_role' => 'agent', 'review_payments' => false,
            ]);
        }
        $task = SupportTask::query()->create([
            'source_type' => 'report', 'source_id' => 12345, 'subject' => 'مهمة تاريخية',
            'status' => 'in_progress', 'assigned_to_user_id' => $agent->id,
            'support_team_id' => $former->id, 'governorate_id' => $legacy->id,
        ]);
        $thread = DB::table('support_staff_threads')->insertGetId([
            'support_team_id' => $former->id, 'manager_user_id' => $manager->id,
            'recipient_user_id' => $agent->id, 'channel' => 'team',
        ]);
        $message = DB::table('support_staff_messages')->insertGetId([
            'support_staff_thread_id' => $thread, 'sender_user_id' => $manager->id,
            'support_task_id' => $task->id, 'client_key' => (string) Str::uuid(),
            'body' => 'رسالة تاريخية مرتبطة بالمهمة', 'created_at' => now(),
        ]);

        (require database_path('migrations/2026_11_29_000000_unify_sanaa_market.php'))->up();
        DB::table('support_team_members')->where('support_team_id', $target->id)
            ->where('user_id', $muted->id)->delete();
        (require database_path('migrations/2026_11_29_030000_preserve_sanaa_team_history.php'))->up();

        $this->assertSame(1, SupportTeam::query()->where('governorate_id', $canonical->id)
            ->where('is_active', true)->where('is_fallback', false)->count());
        $this->assertDatabaseHas('support_teams', [
            'id' => $former->id, 'archived_into_team_id' => $target->id, 'is_active' => false,
        ]);
        $this->assertDatabaseHas('support_tasks', [
            'id' => $task->id, 'support_team_id' => $target->id, 'governorate_id' => $canonical->id,
            'assigned_to_user_id' => $agent->id, 'status' => 'in_progress',
        ]);
        $this->assertDatabaseHas('support_staff_threads', [
            'id' => $thread, 'support_team_id' => $former->id,
            'manager_user_id' => $manager->id, 'recipient_user_id' => $agent->id,
        ]);
        $this->assertDatabaseHas('support_staff_messages', [
            'id' => $message, 'support_staff_thread_id' => $thread, 'support_task_id' => $task->id,
        ]);
        $this->assertDatabaseHas('support_team_members', [
            'support_team_id' => $target->id, 'user_id' => $agent->id, 'review_payments' => false,
        ]);
        $this->assertDatabaseMissing('support_team_members', [
            'support_team_id' => $target->id, 'user_id' => $muted->id,
        ]);
    }

    public function test_legacy_only_sanaa_keeps_physical_ids_when_canonicalized(): void
    {
        $canonical = Governorate::query()->where('code', 'SANAA')->firstOrFail();
        SupportTeam::query()->where('governorate_id', $canonical->id)->delete();
        $canonical->delete();
        $region = Governorate::query()->updateOrCreate(['code' => SanaaRegion::LEGACY_CODE], [
            'name_ar' => 'أمانة العاصمة', 'is_active' => true,
        ]);
        $team = SupportTeam::query()->create([
            'code' => 'gov-'.SanaaRegion::LEGACY_CODE, 'name_ar' => 'دعم أمانة العاصمة',
            'governorate_id' => $region->id, 'is_active' => true,
        ]);

        (require database_path('migrations/2026_11_29_000000_unify_sanaa_market.php'))->up();
        (require database_path('migrations/2026_11_29_030000_preserve_sanaa_team_history.php'))->up();

        $this->assertDatabaseHas('governorates', ['id' => $region->id, 'code' => 'SANAA', 'name_ar' => 'صنعاء']);
        $this->assertDatabaseHas('support_teams', [
            'id' => $team->id, 'governorate_id' => $region->id, 'code' => 'gov-SANAA',
            'name_ar' => 'دعم صنعاء', 'is_active' => true, 'archived_into_team_id' => null,
        ]);
    }
}
