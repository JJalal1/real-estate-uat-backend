<?php

use App\Services\SanaaRegion;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('support_teams', 'archived_into_team_id')) {
            Schema::table('support_teams', function (Blueprint $table): void {
                $table->foreignId('archived_into_team_id')->nullable()->index()
                    ->constrained('support_teams')->nullOnDelete();
            });
        }

        DB::transaction(function (): void {
            $regions = DB::table('governorates')->whereIn('code', ['SANAA', SanaaRegion::LEGACY_CODE])
                ->orderBy('id')->lockForUpdate()->pluck('id', 'code');
            $canonical = $regions->get('SANAA');
            if ($canonical === null) {
                return;
            }
            DB::table('governorates')->where('id', $canonical)
                ->update(['name_ar' => 'صنعاء', 'name_en' => 'Sanaa', 'is_active' => true]);

            $teams = DB::table('support_teams')->whereIn('governorate_id', $regions->values())
                ->where('is_fallback', false)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $target = $teams->first(fn ($team) => $team->is_active && (int) $team->governorate_id === (int) $canonical);
            if ($target === null) {
                return;
            }

            // The first migration left thread IDs on retired teams. Record their
            // successor without moving participants or rewriting notification links.
            $mergedTeamIds = [];
            DB::table('support_task_events')->where('event', 'region_merged')
                ->chunkById(200, function ($events) use ($teams, &$mergedTeamIds): void {
                    foreach ($events as $event) {
                        $metadata = json_decode($event->metadata ?? '{}', true);
                        $old = (int) ($metadata['previous_team_id'] ?? 0);
                        $new = (int) ($metadata['team_id'] ?? 0);
                        if ($old !== $new && $teams->has($old) && $teams->has($new)) {
                            $mergedTeamIds[$old] = true;
                        }
                    }
                });

            $archive = $teams->filter(fn ($team) => (int) $team->id !== (int) $target->id
                && ($team->is_active || isset($mergedTeamIds[$team->id])
                    || ($team->code === 'gov-'.SanaaRegion::LEGACY_CODE && (int) $team->governorate_id === (int) $canonical)));
            $changes = ['name_ar' => 'دعم صنعاء', 'archived_into_team_id' => null];
            if ($target->code === 'gov-'.SanaaRegion::LEGACY_CODE
                && DB::table('support_teams')->where('code', 'gov-SANAA')->doesntExist()) {
                $changes['code'] = 'gov-SANAA';
            }

            // A vacant canonical team can retain an unambiguous existing manager.
            // When teams have different managers, preserve the current assignment.
            $managers = $archive->filter(fn ($team) => $team->is_active)
                ->pluck('manager_user_id')->filter()->unique()->values();
            if ($target->manager_user_id === null && $managers->count() === 1
                && DB::table('users as u')->join('user_role as ur', 'ur.user_id', '=', 'u.id')
                    ->join('roles as r', 'r.id', '=', 'ur.role_id')->where('u.id', $managers->first())
                    ->where('u.account_status', 'active')->whereNotNull('u.phone_verified_at')
                    ->where('r.key', 'support_manager')->exists()) {
                $changes['manager_user_id'] = $managers->first();
            }
            DB::table('support_teams')->where('id', $target->id)->update($changes);

            foreach ($archive as $team) {
                if ($team->is_active) {
                    foreach (DB::table('support_team_members')->where('support_team_id', $team->id)
                        ->where('member_role', 'agent')->orderBy('id')->cursor() as $member) {
                        $values = (array) $member;
                        unset($values['id']);
                        $values['support_team_id'] = $target->id;
                        // Existing canonical membership restrictions take precedence.
                        DB::table('support_team_members')->insertOrIgnore($values);
                    }
                }
                DB::table('support_tasks')->where('support_team_id', $team->id)
                    ->select('id')->lockForUpdate()->chunkById(200, function ($tasks) use ($team, $target, $canonical): void {
                        DB::table('support_tasks')->whereIn('id', $tasks->pluck('id'))
                            ->update(['support_team_id' => $target->id, 'governorate_id' => $canonical]);
                        DB::table('support_task_events')->insert($tasks->map(fn ($task) => [
                            'support_task_id' => $task->id,
                            'event' => 'region_merged',
                            'created_at' => now(),
                            'metadata' => json_encode(['previous_team_id' => $team->id, 'team_id' => $target->id], JSON_THROW_ON_ERROR),
                        ])->all());
                    });
                DB::table('support_teams')->where('id', $team->id)->update([
                    'governorate_id' => $canonical,
                    'is_active' => false,
                    'archived_into_team_id' => $target->id,
                ]);
            }
        });
    }

    public function down(): void
    {
        Schema::table('support_teams', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('archived_into_team_id');
        });
    }
};
