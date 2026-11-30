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
    public function __construct(private readonly PropertyGovernorates $propertyGovernorates) {}

    public function market(CarbonImmutable $start, CarbonImmutable $end, ?int $province): array
    {
        $inventory = Property::query()
            ->when($province !== null, fn ($query) => $query->whereIn('properties.id', $this->propertyGovernorates->ids([$province])));
        $public = (clone $inventory)->publiclyVisible()->select('properties.id', 'purpose', 'type');
        $counts = DB::query()->fromSub($public, 'listing')
            ->leftJoinSub($this->propertyGovernorates->query(), 'region', 'region.id', '=', 'listing.id')
            ->groupBy('region.governorate_id', 'listing.type', 'listing.purpose')
            ->get(['region.governorate_id', 'listing.type', 'listing.purpose', DB::raw('count(*) AS total')]);
        $profiles = DB::table('account_verification_profiles as vp')
            ->join('users as account', 'account.id', '=', 'vp.user_id')
            ->where('account.account_status', '<>', User::STATUS_DELETED);
        if ($province !== null) {
            $this->filterVerificationGovernorate($profiles, $province);
        }
        $deals = $this->provinceRows($this->confirmedDeals($start, $end), function (Collection $rows): array {
            $sale = (int) $rows->sum('sale');
            $rent = (int) $rows->sum('rent');

            return ['total' => $sale + $rent, 'sale' => $sale, 'rent' => $rent];
        }, $province);

        return [
            'properties_total' => (clone $inventory)->withoutGlobalScopes()->count(),
            'published_properties' => (int) $counts->sum('total'),
            'published_sale' => (int) $counts->where('purpose', 'sale')->sum('total'),
            'published_rent' => (int) $counts->where('purpose', 'rent')->sum('total'),
            'pending_listing_reviews' => (clone $inventory)->whereIn('review_status', ['submitted', 'under_review'])->count(),
            'by_type' => $counts->groupBy('type')->map(fn (Collection $rows, string $type) => [
                'type' => $type, 'total' => (int) $rows->sum('total'),
            ])->sortByDesc('total')->values()->all(),
            'by_governorate' => $this->provinceRows($counts, function (Collection $rows): array {
                return [
                    'total' => (int) $rows->sum('total'),
                    'sale' => (int) $rows->where('purpose', 'sale')->sum('total'),
                    'rent' => (int) $rows->where('purpose', 'rent')->sum('total'),
                ];
            }, $province)->all(),
            'deals' => [
                'total' => $deals->sum('total'),
                'sale' => $deals->sum('sale'),
                'rent' => $deals->sum('rent'),
                'by_governorate' => $deals->all(),
            ],
            'registrations' => $this->registrations($start, $end, $province),
            'approved_brokers' => (clone $profiles)->where('vp.type', 'broker')->where('vp.status', 'approved')->count(),
            'approved_offices' => (clone $profiles)->where('vp.type', 'office')->where('vp.status', 'approved')->count(),
            'pending_professional_verifications' => (clone $profiles)->whereIn('vp.type', ['broker', 'office'])
                ->whereIn('vp.status', ['pending', 'needs_more_info'])->count(),
        ];
    }

    public function reports(CarbonImmutable $start, CarbonImmutable $end, ?int $province): array
    {
        $activity = DB::table('private_messages')->select('thread_id')
            ->where('created_at', '>=', $start)->where('created_at', '<', $end)
            ->selectRaw('MAX(created_at) AS last_activity')->groupBy('thread_id');
        $eligible = DB::table('message_threads as thread')
            ->joinSub($activity, 'activity', 'activity.thread_id', '=', 'thread.id')
            ->leftJoinSub($this->propertyGovernorates->query(), 'region', 'region.id', '=', 'thread.property_id')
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

        $rows = $this->provinceRows($conversations->concat($this->confirmedDeals($start, $end)), fn (Collection $rows) => [
            'conversations' => (int) $rows->sum('conversations'),
            'sale' => (int) $rows->sum('sale'),
            'rent' => (int) $rows->sum('rent'),
        ], $province);

        return [
            'conversations' => $rows->sum('conversations'),
            'sale' => $rows->sum('sale'),
            'rent' => $rows->sum('rent'),
            'by_governorate' => $rows->all(),
        ];
    }

    private function confirmedDeals(CarbonImmutable $start, CarbonImmutable $end): Collection
    {
        return DB::table('broker_deal_outcomes as deal')
            ->leftJoinSub($this->propertyGovernorates->query(), 'region', 'region.id', '=', 'deal.property_id')
            ->where('deal.status', 'confirmed')
            ->where('deal.confirmed_at', '>=', $start)->where('deal.confirmed_at', '<', $end)
            ->groupBy('region.governorate_id')
            ->get(['region.governorate_id',
                DB::raw("SUM(CASE WHEN deal.transaction_type = 'sale' THEN 1 ELSE 0 END) AS sale"),
                DB::raw("SUM(CASE WHEN deal.transaction_type = 'rent' THEN 1 ELSE 0 END) AS rent")]);
    }

    private function registrations(CarbonImmutable $start, CarbonImmutable $end, ?int $province): array
    {
        $profiles = DB::table('account_verification_profiles')->where('status', 'approved')
            ->select('user_id', 'type', 'reviewed_at', 'details->governorate as governorate');
        // Enrollment is recorded once. Legacy professionals have an approval
        // timestamp instead, while office identity and location can change later.
        $registrations = DB::table('users as account')
            ->leftJoinSub($profiles, 'profile', 'profile.user_id', '=', 'account.id')
            ->where('account.account_status', '<>', User::STATUS_DELETED)
            ->where('account.email', '<>', 'stage5-owner@local.invalid')
            ->select('account.created_at')
            ->selectRaw("COALESCE(NULLIF(account.marketplace_governorate, ''), profile.governorate) AS location")
            ->selectRaw("COALESCE(account.broker_enrolled_at,
                CASE WHEN profile.type IN ('broker', 'office') THEN profile.reviewed_at
                    WHEN profile.type IS NULL AND account.account_type = ? AND account.broker_verification_status = ?
                        THEN account.broker_verified_at END) AS enrolled_at", [
                User::ACCOUNT_TYPE_BROKER, User::BROKER_VERIFICATION_APPROVED,
            ])
            ->selectRaw("COALESCE(account.marketplace_is_office, profile.type = 'office', false) AS is_office");
        $counts = DB::query()->fromSub($registrations, 'registration')
            ->where(fn (Builder $date) => $date->where(fn (Builder $created) => $created
                ->where('created_at', '>=', $start)->where('created_at', '<', $end))
                ->orWhere(fn (Builder $enrolled) => $enrolled
                    ->where('enrolled_at', '>=', $start)->where('enrolled_at', '<', $end)))
            ->select('location')
            ->selectRaw('SUM(CASE WHEN created_at >= ? AND created_at < ? THEN 1 ELSE 0 END) AS users', [$start, $end])
            ->selectRaw('SUM(CASE WHEN enrolled_at >= ? AND enrolled_at < ? AND NOT is_office THEN 1 ELSE 0 END) AS brokers', [$start, $end])
            ->selectRaw('SUM(CASE WHEN enrolled_at >= ? AND enrolled_at < ? AND is_office THEN 1 ELSE 0 END) AS offices', [$start, $end])
            ->groupBy('location')->get();
        $locations = $this->governorateNames();
        foreach ($counts as $row) {
            $name = $this->normalizeGovernorateName((string) $row->location);
            $row->governorate_id = $locations[$name] ?? null;
        }
        $rows = $this->provinceRows($counts, fn (Collection $rows) => [
            'users' => (int) $rows->sum('users'),
            'brokers' => (int) $rows->sum('brokers'),
            'offices' => (int) $rows->sum('offices'),
        ], $province);

        return [
            'users' => $rows->sum('users'),
            'brokers' => $rows->sum('brokers'),
            'offices' => $rows->sum('offices'),
            'by_governorate' => $rows->all(),
        ];
    }

    private function normalizeGovernorateName(string $name): string
    {
        if (SanaaRegion::matchesGovernorateName($name)) {
            return 'صنعاء';
        }

        return mb_strtolower(preg_replace('/^محافظ[ةه]\s+/u', '', trim($name)) ?? $name);
    }

    public function canonicalGovernorateId(?int $id): ?int
    {
        return $this->propertyGovernorates->canonicalId($id);
    }

    public function filterVerificationGovernorate(Builder $query, int $province): void
    {
        $locations = $this->governorateNames();
        $names = (clone $query)->distinct()->get(['vp.details->governorate as governorate'])
            ->pluck('governorate')->filter(fn ($name) =>
                is_string($name) && ($locations[$this->normalizeGovernorateName($name)] ?? null) === $province);
        $query->whereIn('vp.details->governorate', $names);
    }

    private function governorateNames(): array
    {
        $names = [];
        $regions = DB::table('governorates')->where('is_active', true)->get(['id', 'code', 'name_ar', 'name_en']);
        foreach ($regions as $region) {
            foreach ([$region->name_ar, $region->name_en, $region->code] as $name) {
                $normalized = $this->normalizeGovernorateName((string) $name);
                if ($normalized !== '') {
                    $names[$normalized] = (int) $region->id;
                }
            }
        }
        $sanaa = $regions->firstWhere('code', SanaaRegion::CODE) ?? $regions->firstWhere('code', SanaaRegion::LEGACY_CODE);
        if ($sanaa) {
            $names['صنعاء'] = (int) $sanaa->id;
        }
        $socotra = $regions->firstWhere('code', 'SOCOTRA');
        if ($socotra) {
            $names['سقطرى'] = (int) $socotra->id;
        }

        return $names;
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

    private function provinceRows(Collection $counts, callable $totals, ?int $province): Collection
    {
        $grouped = $counts->groupBy(fn ($row) => $row->governorate_id ?? 'unknown');
        $rows = collect($this->governorates())
            ->map(fn (array $region) => [...$region, ...$totals($grouped->get($region['id'], collect()))]);
        if ($grouped->has('unknown')) {
            $rows->push(['id' => null, 'name' => 'غير محدد', ...$totals($grouped->get('unknown'))]);
        }

        return $province === null ? $rows : $rows->where('id', $province)->values();
    }
}
