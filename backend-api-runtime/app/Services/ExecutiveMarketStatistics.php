<?php

namespace App\Services;

use App\Models\Property;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class ExecutiveMarketStatistics
{
    public function market(): array
    {
        $public = Property::query()->publiclyVisible()->select('properties.id', 'purpose', 'type');
        $counts = DB::query()->fromSub($public, 'listing')
            ->leftJoinSub($this->propertyProvinces(), 'region', 'region.id', '=', 'listing.id')
            ->groupBy('region.governorate_id', 'listing.type', 'listing.purpose')
            ->get(['region.governorate_id', 'listing.type', 'listing.purpose', DB::raw('count(*) AS total')]);
        $profiles = DB::table('account_verification_profiles');

        return [
            'properties_total' => DB::table('properties')->count(),
            'published_properties' => (int) $counts->sum('total'),
            'published_sale' => (int) $counts->where('purpose', 'sale')->sum('total'),
            'published_rent' => (int) $counts->where('purpose', 'rent')->sum('total'),
            'by_type' => $counts->groupBy('type')->map(fn (Collection $rows, string $type) => [
                'type' => $type, 'total' => (int) $rows->sum('total'),
            ])->sortByDesc('total')->values()->all(),
            'by_governorate' => $this->provinceRows($counts, function (Collection $rows): array {
                return [
                    'total' => (int) $rows->sum('total'),
                    'sale' => (int) $rows->where('purpose', 'sale')->sum('total'),
                    'rent' => (int) $rows->where('purpose', 'rent')->sum('total'),
                ];
            }),
            'approved_brokers' => (clone $profiles)->where('type', 'broker')->where('status', 'approved')->count(),
            'approved_offices' => (clone $profiles)->where('type', 'office')->where('status', 'approved')->count(),
            'pending_professional_verifications' => (clone $profiles)->whereIn('type', ['broker', 'office'])
                ->whereIn('status', ['pending', 'needs_more_info'])->count(),
        ];
    }

    public function reports(CarbonImmutable $start, CarbonImmutable $end, ?int $province): array
    {
        $activity = DB::table('private_messages')->select('thread_id')
            ->where('created_at', '>=', $start)->where('created_at', '<', $end)
            ->selectRaw('MAX(created_at) AS last_activity')->groupBy('thread_id');
        $eligible = DB::table('message_threads as thread')
            ->joinSub($activity, 'activity', 'activity.thread_id', '=', 'thread.id')
            ->leftJoinSub($this->propertyProvinces(), 'region', 'region.id', '=', 'thread.property_id')
            ->leftJoin('property_sai_terms as sai', 'sai.id', '=', 'thread.sai_term_id')
            ->where(fn ($query) => $query->where('thread.conversation_key', 'like', 'listing:%')
                ->orWhere('thread.conversation_key', 'like', 'broker:%'))
            ->where(fn ($query) => $query->whereIn('sai.advertiser_type', ['broker', 'office'])
                ->orWhereExists(fn ($member) => $member->selectRaw('1')
                    ->from('message_thread_participants as participant')
                    ->join('users as account', 'account.id', '=', 'participant.user_id')
                    ->whereColumn('participant.thread_id', 'thread.id')
                    ->where(fn ($account) => $account->whereNotNull('account.broker_enrolled_at')
                        ->orWhere('account.account_type', User::ACCOUNT_TYPE_BROKER)
                        ->orWhereExists(fn ($profile) => $profile->selectRaw('1')->from('account_verification_profiles')
                            ->whereColumn('user_id', 'account.id')->whereIn('type', ['broker', 'office'])
                            ->where('status', 'approved')))))
            ->select('region.governorate_id')
            // Use the same conversation identity as the inbox. Prefer the most recent
            // eligible property context with a known province before applying the filter.
            ->selectRaw('ROW_NUMBER() OVER (PARTITION BY COALESCE(thread.direct_thread_id, thread.id)
                ORDER BY CASE WHEN region.governorate_id IS NULL THEN 1 ELSE 0 END,
                    activity.last_activity DESC, thread.id DESC) AS position');
        $conversations = DB::query()->fromSub($eligible, 'conversation')->where('position', 1)
            ->groupBy('governorate_id')
            ->get(['governorate_id', DB::raw('count(*) AS conversations')]);

        $deals = DB::table('broker_deal_outcomes as deal')
            ->leftJoinSub($this->propertyProvinces(), 'region', 'region.id', '=', 'deal.property_id')
            ->where('deal.status', 'confirmed')
            ->where('deal.confirmed_at', '>=', $start)->where('deal.confirmed_at', '<', $end)
            ->groupBy('region.governorate_id')
            ->get(['region.governorate_id',
                DB::raw("SUM(CASE WHEN deal.transaction_type = 'sale' THEN 1 ELSE 0 END) AS sale"),
                DB::raw("SUM(CASE WHEN deal.transaction_type = 'rent' THEN 1 ELSE 0 END) AS rent")]);
        $rows = collect($this->provinceRows($conversations->concat($deals), fn (Collection $rows) => [
            'conversations' => (int) $rows->sum('conversations'),
            'sale' => (int) $rows->sum('sale'),
            'rent' => (int) $rows->sum('rent'),
        ]));
        if ($province !== null) {
            $rows = $rows->where('id', $province)->values();
        }

        return [
            'conversations' => $rows->sum('conversations'),
            'sale' => $rows->sum('sale'),
            'rent' => $rows->sum('rent'),
            'by_governorate' => $rows->all(),
        ];
    }

    public function governorates(): array
    {
        $rows = DB::table('governorates')->where('is_active', true)->orderBy('name_ar')
            ->get(['id', 'code', 'name_ar']);
        $sanaa = $rows->firstWhere('code', 'SANAA') ?? $rows->firstWhere('code', SanaaRegion::LEGACY_CODE);

        return $rows->reject(fn ($region) => $region->code === SanaaRegion::LEGACY_CODE && $region->id !== $sanaa?->id)
            ->map(fn ($region) => [
                'id' => (int) $region->id,
                'name' => SanaaRegion::code($region->code) === 'SANAA' ? 'صنعاء' : $region->name_ar,
            ])->values()->all();
    }

    private function propertyProvinces(): Builder
    {
        $sanaa = DB::table('governorates')->where('is_active', true)
            ->whereIn('code', ['SANAA', SanaaRegion::LEGACY_CODE])
            ->orderByRaw("CASE WHEN code = 'SANAA' THEN 0 ELSE 1 END")->value('id');

        return DB::table('properties as property')
            ->leftJoin('geo_cells as cell', 'cell.id', '=', 'property.geo_cell_id')
            ->leftJoin('support_tasks as review', fn ($join) => $join
                ->on('review.source_id', '=', 'property.id')->where('review.source_type', 'listing_review'))
            ->leftJoin('governorates as province', 'province.id', '=', DB::raw('COALESCE(cell.governorate_id, review.governorate_id)'))
            ->select('property.id')
            ->selectRaw('CASE WHEN province.code IN (?, ?) THEN ?
                WHEN province.is_active THEN province.id ELSE NULL END AS governorate_id',
                ['SANAA', SanaaRegion::LEGACY_CODE, $sanaa === null ? null : (int) $sanaa]);
    }

    private function provinceRows(Collection $counts, callable $totals): array
    {
        $grouped = $counts->groupBy(fn ($row) => $row->governorate_id ?? 'unknown');
        $rows = collect($this->governorates())
            ->map(fn (array $region) => [...$region, ...$totals($grouped->get($region['id'], collect()))]);
        if ($grouped->has('unknown')) {
            $rows->push(['id' => null, 'name' => 'غير محدد', ...$totals($grouped->get('unknown'))]);
        }

        return $rows->all();
    }
}
