<?php

use App\Models\SupportCase;
use App\Services\SupportReportGroups;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('support_report_groups', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('reported_user_id')->constrained('users');
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();
            $table->index(['reported_user_id', 'closed_at']);
        });
        DB::statement('CREATE UNIQUE INDEX support_one_open_report_group ON support_report_groups (reported_user_id) WHERE closed_at IS NULL');
        Schema::table('support_cases', function (Blueprint $table): void {
            $table->foreignId('report_group_id')->nullable()->constrained('support_report_groups');
            $table->timestamp('report_contacted_at')->nullable();
            $table->unsignedTinyInteger('assistant_unresolved_turns')->default(0);
            $table->index(['report_group_id', 'requester_user_id']);
        });
        Schema::create('support_moderation_actions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('task_id')->constrained('support_tasks');
            $table->foreignId('actor_user_id')->constrained('users');
            $table->foreignId('user_id')->constrained('users');
            $table->foreignId('property_id')->nullable()->constrained('properties')->nullOnDelete();
            $table->string('scope', 12);
            $table->text('reason');
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('lifted_at')->nullable();
            $table->foreignId('lifted_by_user_id')->nullable()->constrained('users');
            $table->timestamps();
            $table->index('expires_at');
            $table->index(['user_id', 'scope', 'lifted_at', 'expires_at']);
            $table->index(['property_id', 'scope', 'lifted_at', 'expires_at']);
        });

        if (DB::getDriverName() === 'pgsql') {
            foreach (['support_report_groups', 'support_moderation_actions'] as $table) {
                DB::statement("ALTER TABLE $table ENABLE ROW LEVEL SECURITY");
                DB::statement("REVOKE ALL ON TABLE $table FROM PUBLIC");
                foreach (['anon', 'authenticated'] as $role) {
                    if (DB::table('pg_roles')->where('rolname', $role)->exists()) {
                        DB::statement("REVOKE ALL ON TABLE $table FROM $role");
                    }
                }
            }
        }

        $permission = DB::table('permissions')->insertGetId([
            'key' => 'support.moderate_reported_accounts', 'scope' => 'support',
            'name_ar' => 'حظر أو إيقاف الحساب ضمن بلاغات مستلمة', 'name_en' => 'Restrict an account in a claimed report group',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('role_permission')->insert([
            'role_id' => DB::table('roles')->where('key', 'support_agent')->value('id'), 'permission_id' => $permission,
        ]);

        $firstContact = DB::table('support_case_events')->selectRaw('min(created_at)')
            ->whereColumn('support_case_id', 'support_cases.id')
            ->whereIn('event', ['staff_replied', 'replied']);
        DB::table('support_cases')->where('kind', 'report')->update(['report_contacted_at' => $firstContact]);
        $oldTasks = DB::table('support_tasks')->where('source_type', 'report');
        $contacted = DB::table('support_cases')->whereNotNull('report_contacted_at')->select('id');
        (clone $oldTasks)->whereIn('source_id', $contacted)->update(['source_type' => 'report_contact']);
        $archives = (clone $oldTasks)->select('id');
        DB::table('user_notifications')->whereIn('entity_type', ['support_task', 'executive_support_task'])
            ->whereIn('entity_id', $archives)->delete();
        DB::table('user_notifications')->where('type', 'conversation_report_closed')->delete();
        DB::table('user_notifications')->where('entity_type', 'support_case')->where('type', 'support_status')
            ->whereIn('entity_id', DB::table('support_cases')->where('kind', 'report')->whereNull('report_contacted_at')->select('id'))
            ->delete();
        $oldTasks->update(['source_type' => 'archived_report']);

        $reports = app(SupportReportGroups::class);
        SupportCase::query()->where('kind', 'report')->whereIn('status', ['open', 'in_progress', 'waiting_requester'])
            ->eachById(fn (SupportCase $case) => $reports->backfill($case));
    }

    public function down(): void
    {
        throw new RuntimeException('Report review history must be preserved.');
    }
};
