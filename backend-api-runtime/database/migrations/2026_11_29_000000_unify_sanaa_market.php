<?php

use App\Services\SanaaRegion;
use App\Services\SavedPropertySearchService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function (): void {
            $regions = DB::table('governorates')->whereIn('code', ['SANAA', SanaaRegion::LEGACY_CODE])
                ->orderBy('id')->lockForUpdate()->pluck('id', 'code');
            $old = $regions->get(SanaaRegion::LEGACY_CODE);
            $new = $regions->get('SANAA');
            if (!$new && $old) {
                DB::table('governorates')->where('id', $old)->update(['code'=>'SANAA','name_ar'=>'صنعاء','name_en'=>'Sanaa','is_active'=>true]);
                $new = $old;
                $old = null;
            }
            if ($old) {
                DB::table('governorates')->where('id', $old)->update(['is_active' => false, 'name_ar' => 'صنعاء', 'name_en' => 'Sanaa']);
                foreach (['geo_cells', 'developments', 'support_tasks'] as $table) {
                    DB::table($table)->where('governorate_id', $old)->update(['governorate_id' => $new]);
                }
                $target = DB::table('support_teams')->where('governorate_id', $new)
                    ->where('is_active', true)->where('is_fallback', false)->orderBy('id')->value('id');
                foreach (DB::table('support_teams')->where('governorate_id', $old)->orderBy('id')->get() as $team) {
                    if (!$target) {
                        DB::table('support_teams')->where('id', $team->id)->update(['governorate_id' => $new, 'name_ar' => 'دعم صنعاء', 'is_active' => true]);
                        $target = $team->id;
                        continue;
                    }
                    // Retain historical memberships and staff conversations on their original team.
                    foreach (DB::table('support_team_members')->where('support_team_id', $team->id)->where('member_role', 'agent')->get() as $member) {
                        $fields = (array) $member;
                        unset($fields['id']);
                        $fields['support_team_id'] = $target;
                        DB::table('support_team_members')->insertOrIgnore($fields);
                    }
                    DB::table('support_teams')->where('id', $team->id)->update(['is_active' => false, 'name_ar' => 'دعم صنعاء', 'governorate_id' => $new]);
                    DB::table('support_tasks')->where('support_team_id', $team->id)->orderBy('id')
                        ->chunkById(200, function ($rows) use ($team, $target, $new): void {
                            foreach ($rows as $row) {
                                DB::table('support_tasks')->where('id', $row->id)->update(['support_team_id' => $target, 'governorate_id' => $new]);
                                DB::table('support_task_events')->insert(['support_task_id' => $row->id, 'event' => 'region_merged',
                                    'created_at' => now(), 'metadata' => json_encode(['previous_team_id' => $team->id, 'team_id' => $target])]);
                            }
                        });
                }
            }
            foreach ([
                'properties' => ['address'], 'users' => ['marketplace_governorate'],
                'geo_cells' => ['name_ar','name_en'], 'developments' => ['address'],
                'account_verification_profiles' => ['details'], 'listing_editor_drafts' => ['payload'],
                'support_tasks' => ['metadata'], 'saved_property_searches' => ['filters'],
            ] as $table => $columns) {
                foreach ($columns as $column) {
                    if (!Schema::hasColumn($table, $column)) continue;
                    DB::table($table)->select(['id', $column])->whereNotNull($column)->orderBy('id')
                        ->chunkById(300, function ($rows) use ($table, $column, $new, $old): void {
                            foreach ($rows as $row) {
                                $value = $row->$column;
                                $structured = in_array($column, ['details', 'payload', 'metadata', 'filters'], true);
                                if ($structured) {
                                    $before = json_decode($value, true, flags: JSON_THROW_ON_ERROR);
                                    if (!is_array($before)) continue;
                                    $after = SanaaRegion::fields($before);
                                    if ($old && isset($after['governorate_id']) && (int)$after['governorate_id'] === (int)$old) $after['governorate_id'] = $new;
                                    if ($before === $after) continue;
                                    $value = json_encode($after, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                                } else {
                                    $value = SanaaRegion::text($value);
                                    if ($value === $row->$column) continue;
                                }
                                $changes = [$column => $value];
                                if ($table === 'saved_property_searches') {
                                    $fingerprint = app(SavedPropertySearchService::class)->fingerprint($after);
                                    $owner = DB::table($table)->where('id', $row->id)->value('user_id');
                                    $same = DB::table($table)->where('user_id', $owner)->where('fingerprint', $fingerprint)->where('id', '<>', $row->id)->exists();
                                    if (!$same) $changes['fingerprint'] = $fingerprint;
                                    else $changes['alert_frequency'] = 'off';
                                }
                                DB::table($table)->where('id', $row->id)->update($changes);
                            }
                        });
                }
            }
        });
    }

    public function down(): void
    {
        // Re-separating an operational market requires an explicit geographic and assignment migration.
    }
};
