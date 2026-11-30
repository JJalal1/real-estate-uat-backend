<?php
namespace Tests\Feature;

use App\Models\Role;
use App\Models\SupportTask;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class UatSupportCompletedInboxFlowApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_waiting_user_is_not_returned_as_unassigned_inbox_work(): void
    {
        [$agent,$headers]=$this->user('inbox-agent@example.test','+967744420001',['support_agent']);
        $teamId=$this->putAgentInFallback($agent);
        $task=SupportTask::query()->create([
            'source_type'=>'account_verification','source_id'=>999,'subject'=>'تحقق حساب مالك','status'=>'waiting_user','priority'=>'normal',
            'support_team_id'=>$teamId,'assigned_to_user_id'=>$agent->id,'assigned_to_name_snapshot'=>$agent->name,'last_activity_at'=>now(),
        ]);
        $this->withHeaders($headers)->getJson('/api/admin/workspace/tasks?scope=inbox')->assertOk()->assertJsonPath('meta.total',0);
        $this->withHeaders($headers)->getJson('/api/admin/workspace/tasks?scope=mine')->assertOk()->assertJsonPath('data.0.id',$task->id);
    }

    public function test_completed_scope_keeps_executor_and_listing_return_result(): void
    {
        [$agent,$headers]=$this->user('completed-agent@example.test','+967744420002',['support_agent']);
        $teamId=$this->putAgentInFallback($agent);
        $task=SupportTask::query()->create([
            'source_type'=>'listing_review','source_id'=>123,'subject'=>'تحقق نشر إعلان: شقة','status'=>'completed','priority'=>'normal',
            'support_team_id'=>$teamId,'assigned_to_user_id'=>$agent->id,'assigned_to_name_snapshot'=>$agent->name,
            'claimed_at'=>now()->subMinutes(5),'completed_at'=>now(),'last_activity_at'=>now(),
            'metadata'=>['review_status'=>'returned_for_correction','resolution'=>'returned_for_correction'],
        ]);
        $this->withHeaders($headers)->getJson('/api/admin/workspace/tasks?scope=completed')->assertOk()
            ->assertJsonPath('data.0.id',$task->id)->assertJsonPath('data.0.assigned_to_user_id',$agent->id)
            ->assertJsonPath('data.0.metadata.resolution','returned_for_correction');
    }

    public function test_staff_assignment_uses_the_neutral_support_notification(): void
    {
        [$agent]=$this->user('assigned-agent@example.test','+967744420003',['support_agent']);
        [, $managerHeaders]=$this->user('assigned-manager@example.test','+967744420004',['platform_admin']);
        $teamId=$this->putAgentInFallback($agent);
        $task=SupportTask::query()->create([
            'source_type'=>'support_ticket','source_id'=>777,'subject'=>'تذكرة مسندة','status'=>'new','priority'=>'normal',
            'support_team_id'=>$teamId,'last_activity_at'=>now(),
        ]);
        $this->withHeaders($managerHeaders)->putJson('/api/admin/workspace/tasks/'.$task->id.'/assign',['user_id'=>$agent->id])
            ->assertOk()->assertJsonPath('data.assigned_to_user_id',$agent->id);
        $this->assertDatabaseHas('user_notifications',[
            'user_id'=>$agent->id,'type'=>'support_task_assigned','title'=>'تم إسناد مهمة لك',
        ]);
    }

    public function test_workspace_buckets_distinguish_assignment_from_pickup_and_preserve_case_dispatch(): void
    {
        [, $requester] = $this->user('workspace-requester@example.test', '+967744420005');
        [$agent, $worker] = $this->user('workspace-assigned@example.test', '+967744420006', ['support_agent']);
        [$other, $otherWorker] = $this->user('workspace-other@example.test', '+967744420007', ['support_agent']);
        [, $manager] = $this->user('workspace-manager@example.test', '+967744420008', ['platform_admin']);
        $team = $this->putAgentInFallback($agent);
        $this->putAgentInFallback($other);
        $this->travelTo(now()->startOfSecond());

        $caseId = $this->withHeaders($requester)->postJson('/api/support/interactions', [
            'channel' => 'human',
            'body' => 'أريد أكلم موظف. أحتاج مساعدة بخصوص الإعلان.',
            'client_key' => (string) \Illuminate\Support\Str::uuid(),
        ])->assertCreated()->json('data.id');
        $task = SupportTask::query()->where('source_type', 'support_ticket')->where('source_id', $caseId)->sole();
        $task->forceFill(['created_at' => now()->subMinutes(59)])->save();
        $this->withHeaders($worker)->getJson('/api/admin/workspace/tasks?scope=inbox')
            ->assertOk()->assertJsonPath('data.0.id', $task->id)
            ->assertJsonPath('data.0.last_message_preview', 'حوّلنا محادثتك إلى الدعم. بانتظار موظف الدعم.');
        SupportTask::query()->create([
            'source_type' => 'account_verification', 'source_id' => 987,
            'subject' => 'طلب تحقق قديم', 'status' => 'new', 'priority' => 'normal', 'support_team_id' => $team,
        ]);

        $this->withHeaders($manager)->putJson("/api/admin/workspace/tasks/{$task->id}/assign", ['user_id' => $agent->id])
            ->assertOk()->assertJsonPath('data.assignment_source', 'assigned')->assertJsonPath('data.claimed_at', null);
        $dashboard = '/api/admin/workspace/dashboard?workspace_v2=1';
        $this->withHeaders($worker)->getJson($dashboard)->assertOk()
            ->assertJsonPath('data.assigned', 1)->assertJsonPath('data.received', 0)
            ->assertJsonPath('data.inbox_new', 0)->assertJsonPath('data.unreceived_overdue', 0)
            ->assertJsonPath('data.open_tickets', 0);
        $task->forceFill(['created_at' => now()->subHour()])->save();
        $scope = '/api/admin/workspace/tasks?workspace_v2=1';
        $this->withHeaders($worker)->getJson($scope.'&scope=unreceived_overdue')
            ->assertOk()->assertJsonPath('data.0.id', $task->id)
            ->assertJsonPath('data.0.can_claim', true)->assertJsonPath('data.0.is_unreceived_overdue', true);
        $this->withHeaders($otherWorker)->getJson($scope.'&scope=unreceived_overdue')
            ->assertOk()->assertJsonPath('meta.total', 0);

        $this->withHeaders($worker)->getJson("/api/admin/support/cases/$caseId")->assertConflict();
        $this->withHeaders($worker)->postJson("/api/admin/workspace/tasks/{$task->id}/claim")
            ->assertOk()->assertJsonPath('data.assignment_source', 'assigned')
            ->assertJsonPath('data.is_unreceived_overdue', false)->assertJsonPath('data.can_claim', false);
        $this->withHeaders($worker)->patchJson("/api/admin/workspace/tasks/{$task->id}/classification", [
            'category' => 'support_question',
        ])->assertOk()->assertJsonPath('data.category', 'support_question')
            ->assertJsonPath('data.source_type', 'support_ticket');
        $this->withHeaders($worker)->getJson($scope.'&scope=open_tickets&category=support_question')
            ->assertOk()->assertJsonPath('data.0.source_id', $caseId);
        $this->withHeaders($worker)->getJson('/api/admin/workspace/support-messages')
            ->assertOk()->assertJsonPath('data.0.source_id', $caseId);
        $this->withHeaders($worker)->getJson($dashboard)->assertOk()
            ->assertJsonPath('data.assigned', 1)->assertJsonPath('data.open_tickets', 1)
            ->assertJsonPath('data.unreceived_overdue', 0);

        SupportTask::query()->create([
            'source_type' => 'report', 'source_id' => 988,
            'subject' => 'بلاغ قيد المعالجة', 'status' => 'in_progress', 'priority' => 'normal',
            'support_team_id' => $team, 'assigned_to_user_id' => $agent->id, 'claimed_at' => now(),
        ]);
        $this->withHeaders($worker)->getJson($dashboard)->assertOk()
            ->assertJsonPath('data.open_tickets', 1);
        $this->withHeaders($worker)->getJson($scope.'&scope=open_tickets')
            ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $task->id);

        $this->withHeaders($worker)->patchJson("/api/admin/support/cases/$caseId/status", [
            'status' => 'resolved',
        ])->assertOk();
        $this->withHeaders($worker)->getJson('/api/admin/workspace/support-messages')
            ->assertOk()->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.customer_case_id', $caseId)
            ->assertJsonPath('data.0.status', 'completed');
        $this->withHeaders($otherWorker)->getJson('/api/admin/workspace/support-messages')
            ->assertOk()->assertJsonPath('meta.total', 0);
    }

    private function putAgentInFallback(User $agent): int
    {
        $fallback=(int)DB::table('support_teams')->where('is_fallback',true)->value('id');
        DB::table('support_team_members')->updateOrInsert(
            ['support_team_id'=>$fallback,'user_id'=>$agent->id],
            ['member_role'=>'agent','is_available'=>true,'capacity'=>10,'joined_at'=>now(),'created_at'=>now(),'updated_at'=>now()],
        );
        return $fallback;
    }

    private function user(string $email,string $phone,array $roles=[]): array
    {
        $user=User::query()->create([
            'name'=>'Support Flow User','email'=>$email,'phone'=>$phone,'phone_verified_at'=>now(),
            'account_status'=>User::STATUS_ACTIVE,'password'=>Hash::make('StrongPass123!'),
        ]);
        $ids=[];
        foreach(array_unique(array_merge(['registered_user'],$roles)) as $key){
            $role=Role::query()->where('key',$key)->firstOrFail();
            $ids[$role->id]=['assigned_by_user_id'=>null,'created_at'=>now()];
        }
        $user->roles()->sync($ids);
        $plain='sf_'.substr(hash('sha512',$email),0,80);
        $user->apiTokens()->create([
            'name'=>'support-flow-test','token_hash'=>hash('sha256',$plain),'token_prefix'=>substr($plain,0,12),'expires_at'=>now()->addHour(),
        ]);
        return [$user->fresh(),['Authorization'=>'Bearer '.$plain,'Accept'=>'application/json']];
    }
}
