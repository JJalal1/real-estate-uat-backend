<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class GeneralManagerDashboardController extends Controller
{
    public const CACHE_KEY = 'general-manager:insights:v5';

    public function refreshSummary(): void
    {
        Cache::put(self::CACHE_KEY, $this->build(), now()->addSeconds(30));
    }

    public function __invoke(Request $request): JsonResponse
    {
        /** @var User|null $actor */
        $actor = $request->user();
        if (! $actor || ! ($actor->is_platform_owner || $actor->hasRole('super_admin'))) {
            abort(403);
        }

        $data = app()->environment('testing')
            ? $this->build()
            : Cache::remember(self::CACHE_KEY, now()->addSeconds(30), fn () => $this->build());

        return response()->json(['data' => $data]);
    }

    private function build(): array
    {
        return DB::connection()->getDriverName() === 'pgsql'
            ? $this->buildPostgres()
            : $this->buildPortable();
    }

    private function buildPostgres(): array
    {
        $row = DB::selectOne(<<<'SQL'
WITH params AS (
    SELECT (date_trunc('day', CURRENT_TIMESTAMP AT TIME ZONE 'Asia/Aden') AT TIME ZONE 'Asia/Aden') AS today_start,
           (CURRENT_TIMESTAMP - INTERVAL '7 days') AS week_start,
           (CURRENT_TIMESTAMP - INTERVAL '30 days') AS month_start
), account_counts AS (
    SELECT COUNT(*) AS users_total,
           COUNT(*) FILTER (WHERE created_at >= today_start) AS users_new_today,
           COUNT(*) FILTER (WHERE created_at >= week_start) AS users_new_7d,
           COUNT(*) FILTER (WHERE created_at >= month_start) AS users_new_30d
    FROM users CROSS JOIN params WHERE account_status <> 'deleted'
), market_inventory AS (SELECT p.* FROM properties p JOIN users owner ON owner.id=p.user_id WHERE p.status='published' AND p.availability_status='available' AND owner.support_publication_hold_case_id IS NULL
  AND NOT EXISTS (SELECT 1 FROM support_moderation_actions m WHERE m.scope='account' AND m.user_id=p.user_id
    AND m.lifted_at IS NULL AND (m.expires_at IS NULL OR m.expires_at > CURRENT_TIMESTAMP))
  AND NOT EXISTS (SELECT 1 FROM support_moderation_actions m WHERE m.scope='listing' AND m.property_id=p.id
    AND m.lifted_at IS NULL AND (m.expires_at IS NULL OR m.expires_at > CURRENT_TIMESTAMP)))
SELECT
 account_counts.*,
 (SELECT COUNT(*) FROM support_tasks WHERE source_type NOT IN ('contact_followup','archived_correction','archived_report','report_contact') AND status IN ('new','in_progress','waiting_user','waiting_internal','needs_followup','escalated')) open_support_tasks,
 (SELECT COUNT(*) FROM support_tasks WHERE source_type NOT IN ('contact_followup','archived_correction','archived_report','report_contact') AND status IN ('new','in_progress','waiting_user','waiting_internal','needs_followup','escalated') AND sla_due_at IS NOT NULL AND sla_due_at <= CURRENT_TIMESTAMP) overdue_support_tasks,
 (SELECT COUNT(*) FROM support_tasks WHERE source_type NOT IN ('contact_followup','archived_correction','archived_report','report_contact') AND status='escalated') escalated_support_tasks,
 (SELECT COUNT(*) FROM support_tasks WHERE source_type NOT IN ('contact_followup','archived_correction','archived_report','report_contact') AND status IN ('new','in_progress','waiting_user','waiting_internal','needs_followup','escalated') AND source_type='report' AND severity='critical') critical_reports,
 (SELECT COUNT(*) FROM support_tasks
  WHERE source_type NOT IN ('contact_followup','archived_correction','archived_report','report_contact')
    AND status IN ('new','in_progress','waiting_user','waiting_internal','needs_followup','escalated')
    AND (sla_due_at <= CURRENT_TIMESTAMP OR status='escalated' OR (source_type='report' AND severity='critical'))
 ) support_intervention_count,
 (SELECT COUNT(*) FROM support_tasks WHERE source_type NOT IN ('contact_followup','archived_correction','archived_report','report_contact') AND created_at >= (SELECT today_start FROM params)) support_tasks_today,
 (SELECT COUNT(*) FROM support_tasks WHERE source_type NOT IN ('contact_followup','archived_correction','archived_report','report_contact') AND created_at >= (SELECT week_start FROM params)) support_tasks_7d,
 (SELECT COUNT(*) FROM support_tasks WHERE source_type NOT IN ('contact_followup','archived_correction','archived_report','report_contact') AND created_at >= (SELECT month_start FROM params)) support_tasks_30d,
 (SELECT COUNT(*) FROM properties) properties_total,
 (SELECT COUNT(*) FROM market_inventory) published_properties,
 (SELECT COUNT(*) FROM market_inventory WHERE purpose='sale') published_sale,
 (SELECT COUNT(*) FROM market_inventory WHERE purpose='rent') published_rent,
 (SELECT COUNT(*) FROM properties WHERE published_at >= (SELECT today_start FROM params)) published_today,
 (SELECT COUNT(*) FROM properties WHERE published_at >= (SELECT week_start FROM params)) published_7d,
 (SELECT COUNT(*) FROM properties WHERE published_at >= (SELECT month_start FROM params)) published_30d,
 (SELECT COUNT(*) FROM market_inventory WHERE geo_cell_id IS NULL) unmapped_published,
 (SELECT COUNT(*) FROM properties WHERE review_status IN ('submitted','under_review')) pending_listing_reviews,
 (SELECT COUNT(*) FROM account_verification_profiles WHERE status IN ('pending','needs_more_info')) pending_verifications,
 (SELECT COUNT(*) FROM account_verification_profiles WHERE type='broker' AND status='approved') approved_brokers,
 (SELECT COUNT(*) FROM account_verification_profiles WHERE type='office' AND status='approved') approved_offices,
 (SELECT COUNT(*) FROM account_verification_profiles WHERE type IN ('broker','office') AND status IN ('pending','needs_more_info')) pending_professional_verifications,
 (SELECT COUNT(DISTINCT ur.user_id) FROM user_role ur JOIN roles r ON r.id=ur.role_id JOIN users u ON u.id=ur.user_id WHERE r.key='support_agent' AND u.account_status='active') support_agents,
 (SELECT COUNT(*) FROM message_threads) conversations,
 (SELECT COUNT(*) FROM viewing_bookings) viewings,
 (SELECT COUNT(*) FROM property_agreements) agreements,
 (SELECT COUNT(*) FROM rental_contracts) rental_contracts,
 (SELECT COUNT(*) FROM governorates WHERE is_active) governorates_total,
 (SELECT COALESCE(jsonb_agg(jsonb_build_object('type',x.type,'total',x.total) ORDER BY x.total DESC),'[]'::jsonb) FROM (SELECT type,COUNT(*)::int total FROM market_inventory GROUP BY type)x) property_types,
 (SELECT COALESCE(jsonb_agg(jsonb_build_object('id',x.id,'name',x.name_ar,'total',x.total,'sale',x.sale,'rent',x.rent) ORDER BY x.total DESC),'[]'::jsonb) FROM (SELECT g.id,g.name_ar,COUNT(*)::int total,COUNT(*) FILTER(WHERE p.purpose='sale')::int sale,COUNT(*) FILTER(WHERE p.purpose='rent')::int rent FROM market_inventory p JOIN geo_cells c ON c.id=p.geo_cell_id JOIN governorates g ON g.id=c.governorate_id WHERE p.status='published' GROUP BY g.id,g.name_ar ORDER BY total DESC LIMIT 30)x) governorates
FROM account_counts
SQL);

        return $this->shape([
            'users_total'=>(int)$row->users_total,'users_new_today'=>(int)$row->users_new_today,'users_new_7d'=>(int)$row->users_new_7d,'users_new_30d'=>(int)$row->users_new_30d,
            'open_support_tasks'=>(int)$row->open_support_tasks,'overdue_support_tasks'=>(int)$row->overdue_support_tasks,'escalated_support_tasks'=>(int)$row->escalated_support_tasks,'critical_reports'=>(int)$row->critical_reports,
            'support_intervention_count'=>(int)$row->support_intervention_count,
            'support_tasks_today'=>(int)$row->support_tasks_today,'support_tasks_7d'=>(int)$row->support_tasks_7d,'support_tasks_30d'=>(int)$row->support_tasks_30d,
            'properties_total'=>(int)$row->properties_total,'published_properties'=>(int)$row->published_properties,'published_sale'=>(int)$row->published_sale,'published_rent'=>(int)$row->published_rent,
            'published_today'=>(int)$row->published_today,'published_7d'=>(int)$row->published_7d,'published_30d'=>(int)$row->published_30d,'unmapped_published'=>(int)$row->unmapped_published,
            'pending_listing_reviews'=>(int)$row->pending_listing_reviews,'pending_verifications'=>(int)$row->pending_verifications,'approved_brokers'=>(int)$row->approved_brokers,'approved_offices'=>(int)$row->approved_offices,
            'pending_professional_verifications'=>(int)$row->pending_professional_verifications,'support_agents'=>(int)$row->support_agents,
            'conversations'=>(int)$row->conversations,'viewings'=>(int)$row->viewings,'agreements'=>(int)$row->agreements,'rental_contracts'=>(int)$row->rental_contracts,'governorates_total'=>(int)$row->governorates_total,
            'by_type'=>$this->jsonArray($row->property_types ?? null),'by_governorate'=>$this->jsonArray($row->governorates ?? null),'map_properties'=>$this->mapProperties(),
        ]);
    }

    private function buildPortable(): array
    {
        $count = fn (string $table): ?int => Schema::hasTable($table) ? DB::table($table)->count() : null;
        $today = now('Asia/Aden')->startOfDay()->utc();
        $week = now()->subDays(7);
        $month = now()->subDays(30);
        $users = User::query()->where('account_status', '<>', User::STATUS_DELETED);
        $published = \App\Models\Property::query()->publiclyVisible();
        $tasks = DB::table('support_tasks')->whereNotIn('source_type',['contact_followup','archived_correction','archived_report','report_contact']);
        $active = (clone $tasks)->whereIn('status', ['new','in_progress','waiting_user','waiting_internal','needs_followup','escalated']);

        return $this->shape([
            'users_total'=>$users->count(), 'users_new_today'=>(clone $users)->where('created_at','>=',$today)->count(),
            'users_new_7d'=>(clone $users)->where('created_at','>=',$week)->count(), 'users_new_30d'=>(clone $users)->where('created_at','>=',$month)->count(),
            'open_support_tasks'=>(clone $active)->count(),'overdue_support_tasks'=>(clone $active)->whereNotNull('sla_due_at')->where('sla_due_at','<=',now())->count(),'escalated_support_tasks'=>(clone $active)->where('status','escalated')->count(),'critical_reports'=>(clone $active)->where('source_type','report')->where('severity','critical')->count(),
            'support_intervention_count' => (clone $active)->where(fn ($query) => $query
                ->where('sla_due_at', '<=', now())
                ->orWhere('status', 'escalated')
                ->orWhere(fn ($report) => $report->where('source_type', 'report')->where('severity', 'critical'))
            )->count(),
            'support_tasks_today'=>(clone $tasks)->where('created_at','>=',$today)->count(),'support_tasks_7d'=>(clone $tasks)->where('created_at','>=',$week)->count(),'support_tasks_30d'=>(clone $tasks)->where('created_at','>=',$month)->count(),
            'properties_total'=>DB::table('properties')->count(),'published_properties'=>(clone $published)->count(),'published_sale'=>(clone $published)->where('purpose','sale')->count(),'published_rent'=>(clone $published)->where('purpose','rent')->count(),'published_today'=>\App\Models\Property::query()->where('published_at','>=',$today)->count(),'published_7d'=>\App\Models\Property::query()->where('published_at','>=',$week)->count(),'published_30d'=>\App\Models\Property::query()->where('published_at','>=',$month)->count(),'unmapped_published'=>Schema::hasColumn('properties','geo_cell_id')?(clone $published)->whereNull('geo_cell_id')->count():0,
            'pending_listing_reviews'=>DB::table('properties')->whereIn('review_status',['submitted','under_review'])->count(),'pending_verifications'=>Schema::hasTable('account_verification_profiles')?DB::table('account_verification_profiles')->whereIn('status',['pending','needs_more_info'])->count():0,'approved_brokers'=>Schema::hasTable('account_verification_profiles')?DB::table('account_verification_profiles')->where('type','broker')->where('status','approved')->count():0,'approved_offices'=>Schema::hasTable('account_verification_profiles')?DB::table('account_verification_profiles')->where('type','office')->where('status','approved')->count():0,'pending_professional_verifications'=>Schema::hasTable('account_verification_profiles')?DB::table('account_verification_profiles')->whereIn('type',['broker','office'])->whereIn('status',['pending','needs_more_info'])->count():0,
            'support_agents'=>0,'conversations'=>$count('message_threads'),'viewings'=>$count('viewing_bookings'),'agreements'=>$count('property_agreements'),'rental_contracts'=>$count('rental_contracts'),'governorates_total'=>DB::table('governorates')->where('is_active',true)->count(),'by_type'=>[],'by_governorate'=>[],'map_properties'=>$this->mapProperties(),
        ]);
    }

    private function mapProperties(): array
    {
        return DB::table('properties as property')
            ->leftJoin('geo_cells as cell', 'cell.id', '=', 'property.geo_cell_id')
            ->leftJoin('support_tasks as review', function ($join): void {
                $join->on('review.source_id', '=', 'property.id')->where('review.source_type', 'listing_review');
            })
            ->whereIn('property.id', \App\Models\Property::query()->publiclyVisible()->select('id'))
            ->whereBetween('property.latitude', [-90, 90])->whereBetween('property.longitude', [-180, 180])
            ->where(fn ($query) => $query->where('property.latitude', '<>', 0)->orWhere('property.longitude', '<>', 0))
            ->orderByDesc('property.id')->limit(500)
            ->get(['property.id', 'property.title', 'property.purpose', 'property.type',
                'property.latitude', 'property.longitude',
                DB::raw('COALESCE(cell.governorate_id, review.governorate_id) AS governorate_id')])
            ->map(fn ($row) => (array) $row)->all();
    }

    private function shape(array $m): array
    {
        return [
            'mode'=>'general_manager',
            'overview'=>['users_total'=>$m['users_total'],'users_new_today'=>$m['users_new_today'],'open_support_tasks'=>$m['open_support_tasks'],'overdue_support_tasks'=>$m['overdue_support_tasks'],'escalated_support_tasks'=>$m['escalated_support_tasks'],'critical_reports'=>$m['critical_reports'],'support_intervention_count'=>$m['support_intervention_count'],'pending_listing_reviews'=>$m['pending_listing_reviews'],'pending_verifications'=>$m['pending_verifications']],
            'market'=>['properties_total'=>$m['properties_total'],'published_properties'=>$m['published_properties'],'published_sale'=>$m['published_sale'],'published_rent'=>$m['published_rent'],'published_today'=>$m['published_today'],'unmapped_published'=>$m['unmapped_published'],'governorates_total'=>$m['governorates_total'],'by_type'=>$m['by_type'],'by_governorate'=>$m['by_governorate'],'map_properties'=>$m['map_properties'],'approved_brokers'=>$m['approved_brokers'],'approved_offices'=>$m['approved_offices'],'pending_professional_verifications'=>$m['pending_professional_verifications']],
            'journey'=>['conversations'=>$m['conversations'],'viewings'=>$m['viewings'],'agreements'=>$m['agreements'],'rental_contracts'=>$m['rental_contracts']],
            'team'=>['support_agents'=>$m['support_agents']],
            'today'=>['new_users'=>$m['users_new_today'],'published_properties'=>$m['published_today'],'new_support_tasks'=>$m['support_tasks_today']],
            'periods'=>['day'=>['new_users'=>$m['users_new_today'],'published_properties'=>$m['published_today'],'new_support_tasks'=>$m['support_tasks_today']], '7d'=>['new_users'=>$m['users_new_7d'],'published_properties'=>$m['published_7d'],'new_support_tasks'=>$m['support_tasks_7d']], '30d'=>['new_users'=>$m['users_new_30d'],'published_properties'=>$m['published_30d'],'new_support_tasks'=>$m['support_tasks_30d']]],
        ];
    }

    private function jsonArray(mixed $value): array
    {
        if (is_array($value)) return $value;
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            return is_array($decoded) ? $decoded : [];
        }
        return [];
    }
}
