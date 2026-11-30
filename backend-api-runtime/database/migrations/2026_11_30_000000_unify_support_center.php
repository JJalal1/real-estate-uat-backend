<?php

use App\Models\SupportTask;
use App\Models\User;
use App\Services\AccountErasureService;
use App\Services\SupportTeamRoutingService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function (): void {
            $centerId = DB::table('support_teams')->where('code', 'general-support')->value('id');
            if ($centerId === null) {
                throw new RuntimeException('The support center row is missing.');
            }

            $retiredRole = DB::table('roles')->where('key', 'support_manager')->lockForUpdate()->value('id');
            if ($retiredRole !== null) {
                $accounts = User::query()->whereHas('roles', fn ($roles) => $roles->where('roles.id', $retiredRole));
                if ((clone $accounts)->where('is_platform_owner', true)->exists()) {
                    throw new RuntimeException('The platform owner has a retired role. Resolve that assignment before erasing support manager accounts.');
                }
                $accounts->eachById(fn (User $user) => app(AccountErasureService::class)->eraseSupportManager($user));
                DB::table('roles')->where('id', $retiredRole)->delete();
            }

            DB::table('support_teams')->where('id', '<>', $centerId)
                ->update(['is_active' => false, 'is_fallback' => false, 'manager_user_id' => null]);
            DB::table('support_teams')->where('id', $centerId)->update([
                'name_ar' => 'مركز الدعم', 'governorate_id' => null, 'manager_user_id' => null,
                'is_active' => true, 'is_fallback' => true,
            ]);
            $agents = DB::table('user_role')->join('roles', 'roles.id', '=', 'user_role.role_id')
                ->where('roles.key', 'support_agent')->select('user_role.user_id');
            DB::table('support_team_members')->where('support_team_id', $centerId)->whereIn('user_id', $agents)
                ->update(['member_role' => 'agent', 'review_reports' => null, 'review_listings' => null, 'review_payments' => null]);
            User::query()->whereHas('roles', fn ($roles) => $roles->where('roles.key', 'support_agent'))
                ->eachById(fn (User $user) => app(SupportTeamRoutingService::class)->ensureSupportAgent($user));
            DB::table('permissions')->where('key', 'support.view_team_metrics')
                ->update(['name_ar' => 'عرض إحصائيات الدعم', 'name_en' => 'View support statistics']);

            DB::table('support_tasks')->update(['support_team_id' => $centerId]);
            $retiredThreads = DB::table('support_staff_threads')->whereIn('channel', ['team', 'executive'])->select('id');
            DB::table('user_notifications')->where('entity_type', 'support_staff_thread')
                ->whereIn('entity_id', $retiredThreads)->delete();
            DB::table('user_notifications')->where('type', 'support_task_assigned')
                ->where('title', 'قام مدير الدعم بإسناد مهمة لك')->update(['title' => 'تم إسناد مهمة لك']);
            DB::table('user_notifications')->where('type', 'support_staff_message')
                ->where('title', 'رسالة جديدة من فريق الدعم')->update(['title' => 'رسالة جديدة من الدعم']);
            SupportTask::query()->where('status', 'escalated')->eachById(function (SupportTask $task): void {
                $metadata = $task->metadata ?? [];
                $handoff = $metadata['executive_escalation'] ?? [
                    'reason' => $task->escalation_reason,
                    'requested_at' => $task->escalated_at?->toIso8601String(),
                ];
                unset($handoff['manager_id']);
                $metadata['executive_escalation'] = $handoff;
                $task->forceFill(['metadata' => $metadata])->save();
            });
        });
    }

    public function down(): void
    {
        // Account erasure is permanent. No schema is changed by this migration.
    }
};
