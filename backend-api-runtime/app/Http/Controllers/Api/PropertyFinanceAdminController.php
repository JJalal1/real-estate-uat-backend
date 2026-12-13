<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PropertyPaymentMethod;
use App\Models\PropertyPlatformReceivable;
use App\Models\User;
use App\Services\AuditLogService;
use App\Services\CurrencyTotals;
use App\Services\PostErasureFinancialRights;
use App\Services\PropertyGovernorates;
use App\Services\ReceivableFollowUpService;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class PropertyFinanceAdminController extends Controller
{
    private const PROPERTY_TYPES = ['apartment', 'floor', 'building', 'house', 'villa', 'land', 'shop', 'office', 'farm'];
    private const RECEIPT_STATUSES = ['proof_submitted', 'under_review', 'confirmed', 'correction_required', 'rejected'];

    public function __construct(
        private readonly AuditLogService $audit,
        private readonly ReceivableFollowUpService $followUp,
        private readonly PropertyGovernorates $governorates,
    ) {}

    public function summary(Request $request): JsonResponse
    {
        $this->assertView($request->user());
        $filters=$this->filters($request);
        $terms=$this->termsQuery($filters);
        $termIds=(clone $terms)->select('d.id');
        $advertiserIds=(clone $terms)->select('d.advertiser_user_id');

        $matchingTermIds = $this->termsQuery($filters, false)->select('d.id');
        $receivables=DB::table('property_platform_receivables as r')->whereIn('r.deal_financial_term_id',$matchingTermIds);
        $openReceivables=(clone $receivables)->whereIn('r.status',['open','under_review','overdue','disputed'])->whereColumn('r.amount_paid','<','r.amount_total');
        $payouts=DB::table('property_payouts as po')->whereIn('po.deal_financial_term_id',$termIds);
        $payments=$this->receiptQuery($filters, $matchingTermIds);
        $confirmedPayments = DB::table('property_payments as pay')->whereIn('pay.deal_financial_term_id', $matchingTermIds)
            ->where('pay.status', 'confirmed')
            ->when($this->periodStart($filters), fn (Builder $q, Carbon $since) => $q->whereRaw('COALESCE(pay.confirmed_at, pay.created_at) >= ?', [$since]));

        $refunds = DB::table('property_refunds as rf')
            ->join('property_payments as pay', 'pay.id', '=', 'rf.property_payment_id')
            ->whereIn('pay.deal_financial_term_id', $termIds)->where('rf.status', 'pending');
        $overdue = (clone $openReceivables)->where('r.due_at', '<=', now());
        $transactionValue = CurrencyTotals::sum($terms, 'd.base_amount', 'd.currency');
        foreach (CurrencyTotals::sum($this->completedOutcomesWithoutTerms($filters), 'o.basis_amount', 'o.currency') as $currency => $amount) {
            $transactionValue[$currency] = round(($transactionValue[$currency] ?? 0.0) + $amount, 2);
        }

        $data = CurrencyTotals::summary([
            'gross_transaction_value' => $transactionValue,
            'total_sai_amount' => CurrencyTotals::sum($terms, 'd.sai_total_amount', 'd.currency'),
            'platform_entitlement_amount' => CurrencyTotals::sum($terms, 'd.platform_share_amount', 'd.currency'),
            'advertiser_sai_entitlement_amount' => CurrencyTotals::sum($terms, 'd.advertiser_sai_share_amount', 'd.currency'),
            'confirmed_payments_amount' => CurrencyTotals::sum($confirmedPayments, 'pay.required_amount', 'pay.currency'),
            'open_receivables_amount' => CurrencyTotals::sum($openReceivables, 'r.amount_total-r.amount_paid', 'r.currency'),
            'overdue_receivables_amount' => CurrencyTotals::sum($overdue, 'r.amount_total-r.amount_paid', 'r.currency'),
            'pending_payouts_amount' => CurrencyTotals::sum((clone $payouts)->where('po.status', 'pending'), 'po.amount', 'po.currency'),
            'paid_payouts_amount' => CurrencyTotals::sum((clone $payouts)->where('po.status', 'paid'), 'po.amount', 'po.currency'),
            'pending_refunds_amount' => CurrencyTotals::sum($refunds, 'rf.amount', 'rf.currency'),
        ]) + [
            'payments_waiting_review' => (clone $payments)->whereIn('pay.status', ['proof_submitted', 'under_review'])->count(),
            'overdue_accounts' => $overdue->distinct()->count(DB::raw('COALESCE(r.debtor_user_id, r.advertiser_user_id)')),
            'open_disputes' => DB::table('property_financial_disputes')->whereIn('deal_financial_term_id', $termIds)->where('status', 'open')->count(),
            'active_financial_holds' => DB::table('property_financial_holds')->whereIn('user_id', $advertiserIds)->whereNull('released_at')->count(),
            'hidden_published_listings' => DB::table('properties')->whereIn('user_id', $advertiserIds)->where('status', 'published')->whereNotNull('financial_hold_at')->count(),
        ];
        return response()->json(['data'=>$data]);
    }

    public function workspace(Request $request): JsonResponse
    {
        $this->assertView($request->user());
        $filters=$this->filters($request);
        $terms=$this->termsQuery($filters);
        $matchingTerms = $this->termsQuery($filters, false);
        $matchingTermIds = (clone $matchingTerms)->select('d.id');
        $advertiserIds = (clone $matchingTerms)->select('d.advertiser_user_id');
        $since = $this->periodStart($filters);

        $deals=(clone $terms)
            ->leftJoinSub($this->governorates->query(), 'region', 'region.id', '=', 'p.id')
            ->leftJoin('governorates as g', 'g.id', '=', 'region.governorate_id')
            ->leftJoin('users as buyer','buyer.id','=','d.buyer_user_id')
            ->leftJoin('users as advertiser','advertiser.id','=','d.advertiser_user_id')
            ->leftJoin('property_platform_receivables as r','r.deal_financial_term_id','=','d.id')
            ->leftJoin('users as debtor','debtor.id','=','r.debtor_user_id')
            ->select(['d.id','d.id as deal_financial_term_id','d.property_agreement_id','d.broker_deal_outcome_id','d.property_id','p.title as property_title','p.type as property_type','d.transaction_type','d.advertiser_type','d.currency','d.base_amount','d.sai_total_amount','d.sai_payer','d.platform_share_amount','d.advertiser_sai_share_amount','d.frozen_at','d.snapshot','buyer.name as buyer_name','advertiser.name as advertiser_name','g.name_ar as governorate_name','r.id as receivable_id'])
            ->selectRaw("COALESCE(r.debtor_user_id, r.advertiser_user_id) AS debtor_id, CASE WHEN r.id IS NULL THEN NULL ELSE COALESCE(r.debtor_role, 'broker') END AS debtor_role, CASE WHEN r.id IS NULL THEN NULL ELSE COALESCE(debtor.name, advertiser.name) END AS debtor_name")
            ->orderByDesc('d.frozen_at')->orderByDesc('d.id')->limit(250)->get();

        $completedWithoutTerms = $this->completedOutcomesWithoutTerms($filters)
            ->leftJoinSub($this->governorates->query(), 'region', 'region.id', '=', 'p.id')
            ->leftJoin('governorates as g', 'g.id', '=', 'region.governorate_id')
            ->leftJoin('users as buyer', 'buyer.id', '=', 'o.customer_user_id')
            ->leftJoin('users as advertiser', 'advertiser.id', '=', 'o.advertiser_user_id')
            ->select(['o.id','o.id as broker_deal_outcome_id','o.property_id','p.title as property_title','p.type as property_type','o.transaction_type','s.advertiser_type','o.currency','o.basis_amount as base_amount','o.confirmed_at as frozen_at','o.snapshot','buyer.name as buyer_name','advertiser.name as advertiser_name','g.name_ar as governorate_name'])
            ->selectRaw('NULL AS deal_financial_term_id, NULL AS property_agreement_id, NULL AS sai_total_amount, NULL AS sai_payer, NULL AS platform_share_amount, NULL AS advertiser_sai_share_amount, NULL AS receivable_id, NULL AS debtor_id, NULL AS debtor_role, NULL AS debtor_name')
            ->orderByDesc('o.confirmed_at')->orderByDesc('o.id')->limit(250)->get();

        $deals = $deals->concat($completedWithoutTerms)->sortBy([['frozen_at','desc'], ['id','desc']])->take(250)->values()
            ->map(fn (object $deal) => $this->dealSnapshot($deal));

        $payments=$this->receiptQuery($filters, $matchingTermIds, $filters['payment_status'] ?? 'all')
            ->leftJoin('property_payment_methods as m','m.id','=','pay.payment_method_id')
            ->leftJoin('properties as p','p.id','=','pay.property_id')
            ->leftJoin('users as payer','payer.id','=','pay.payer_user_id')
            ->leftJoin('property_platform_receivables as r', fn ($join) => $join
                ->on('r.deal_financial_term_id','=','pay.deal_financial_term_id')->where('pay.mode','platform_receivable'))
            ->select(['pay.id','pay.reference','pay.property_id','p.title as property_title','p.type as property_type','pay.mode','pay.status','pay.required_amount','pay.currency','m.name_ar as payment_method','pay.submitted_at','pay.reviewed_at','pay.confirmed_at','pay.created_at','pay.payer_user_id','payer.name as payer_name','r.id as receivable_id','r.debtor_role'])
            ->orderByRaw('COALESCE(pay.submitted_at, pay.created_at) DESC')->orderByDesc('pay.id')->limit(250)->get()
            ->map(fn (object $payment) => $this->numericAmounts($payment, 'required_amount'));

        $receivables=DB::table('property_platform_receivables as r')
            ->leftJoin('users as u','u.id','=','r.advertiser_user_id')
            ->leftJoin('users as debtor','debtor.id','=','r.debtor_user_id')
            ->leftJoin('properties as p','p.id','=','r.property_id')
            ->whereIn('r.deal_financial_term_id',$matchingTermIds)
            ->selectRaw("r.id,r.reference,r.deal_financial_term_id,r.property_id,p.title property_title,p.type property_type,r.advertiser_user_id,u.name advertiser_name,COALESCE(r.debtor_user_id,r.advertiser_user_id) debtor_id,COALESCE(debtor.name,u.name) debtor_name,COALESCE(debtor.account_status,u.account_status) debtor_account_status,COALESCE(r.debtor_role,'broker') debtor_role,r.amount_total,r.amount_paid,(r.amount_total-r.amount_paid) remaining_amount,r.currency,r.status,r.confirmed_direct_at,r.due_at,r.paid_at,r.created_at")
            ->orderByDesc('r.id')->limit(250)->get()
            ->map(fn (object $receivable) => $this->numericAmounts($receivable, 'amount_total', 'amount_paid', 'remaining_amount'));

        $overdue=$receivables->filter(fn($r)=>$r->remaining_amount>0 && $r->due_at && Carbon::parse($r->due_at)->lte(now()))->values();

        $holds=DB::table('property_financial_holds as h')
            ->leftJoin('users as u','u.id','=','h.user_id')
            ->whereIn('h.user_id',$advertiserIds)
            ->when($since, fn (Builder $q) => $q->where('h.created_at','>=',$since))
            ->select(['h.id','h.user_id','u.name as advertiser_name','h.reason','h.source_type','h.source_id','h.started_at','h.released_at','h.release_reason','h.created_at'])
            ->orderByDesc('h.id')->limit(250)->get();

        $refunds=DB::table('property_refunds as rf')
            ->join('property_payments as pay','pay.id','=','rf.property_payment_id')
            ->leftJoin('users as u','u.id','=','rf.beneficiary_user_id')
            ->whereIn('pay.deal_financial_term_id',$matchingTermIds)
            ->when($since, fn (Builder $q) => $q->where('rf.created_at','>=',$since))
            ->select(['rf.id','rf.reference','rf.property_payment_id','rf.beneficiary_user_id','u.name as beneficiary_name','rf.amount','rf.currency','rf.status','rf.reason','rf.refunded_at','rf.created_at'])
            ->orderByDesc('rf.id')->limit(250)->get()
            ->map(fn (object $refund) => $this->numericAmounts($refund, 'amount'));

        $manageDisputes = $request->user()->hasPermission('finance.manage');
        $disputes=DB::table('property_financial_disputes as fd')
            ->leftJoin('users as u','u.id','=','fd.opened_by_user_id')
            ->whereIn('fd.deal_financial_term_id',$matchingTermIds)
            ->when($since, fn (Builder $q) => $q->where('fd.created_at','>=',$since))
            ->select(['fd.id','fd.reference','fd.deal_financial_term_id','fd.opened_by_user_id','u.name as opened_by_name','fd.status','fd.reason','fd.resolution','fd.resolved_at','fd.created_at'])
            ->selectRaw('CASE WHEN EXISTS (SELECT 1 FROM post_erasure_financial_claims claim WHERE claim.dispute_id = fd.id) THEN 1 ELSE 0 END as post_erasure')
            ->orderByDesc('fd.id')->limit(250)->get()
            ->map(function (object $row) use ($manageDisputes): object {
                $row->post_erasure = (bool) $row->post_erasure;
                $row->can_resolve = $row->post_erasure && $row->status === 'open' && $manageDisputes;

                return $row;
            });

        $audit=DB::table('audit_logs as a')->leftJoin('users as u','u.id','=','a.actor_user_id')
            ->where(function(Builder $q):void{$q->where('a.action','like','finance.%')->orWhereIn('a.action',['listing.sai_attested','listing.financial_config_updated']);})
            ->when($since, fn (Builder $q) => $q->where('a.created_at','>=',$since))
            ->select(['a.id','a.actor_user_id','u.name as actor_name','a.action','a.subject_type','a.subject_id','a.metadata','a.created_at'])
            ->orderByDesc('a.id')->limit(250)->get();

        return response()->json(['data'=>[
            'filters'=>$filters,
            'summary'=>$this->summary($request)->getData(true)['data'],
            'collection'=>$this->followUp->workspace($request->user(), $filters),
            'deals'=>$deals,'payments'=>$payments,'receivables'=>$receivables,'overdue'=>$overdue,
            'holds'=>$holds,'refunds'=>$refunds,'disputes'=>$disputes,'audit_log'=>$audit,
        ]]);
    }

    public function receivableFollowUp(Request $request, PropertyPlatformReceivable $receivable): JsonResponse
    {
        return response()->json(['data' => $this->followUp->detail($request->user(), $receivable)]);
    }

    public function resolvePostErasureDispute(Request $request, int $dispute, PostErasureFinancialRights $rights): JsonResponse
    {
        $values = $request->validate([
            'decision' => ['required', 'in:resolved,dismissed'],
            'resolution' => ['required', 'string', 'min:3', 'max:1000'],
        ]);

        return response()->json(['data' => $rights->resolveDispute($dispute, $request->user(), $values['decision'], $values['resolution'], $request)])
            ->header('Cache-Control', 'private, no-store');
    }

    public function postErasureDispute(Request $request, int $dispute): JsonResponse
    {
        $this->assertView($request->user());
        $row = DB::table('property_financial_disputes as fd')->where('fd.id', $dispute)
            ->whereExists(fn (Builder $claim) => $claim->selectRaw('1')->from('post_erasure_financial_claims')
                ->whereColumn('dispute_id', 'fd.id'))
            ->first(['fd.reference', 'fd.status', 'fd.reason', 'fd.resolution', 'fd.created_at', 'fd.resolved_at']);
        abort_unless($row, 404);
        $row->can_resolve = $row->status === 'open' && $request->user()->hasPermission('finance.manage');

        return response()->json(['data' => $row])->header('Cache-Control', 'private, no-store');
    }

    public function assignReceivableFollowUp(Request $request, PropertyPlatformReceivable $receivable): JsonResponse
    {
        $validated = $request->validate(['employee_id' => ['required', 'integer', 'min:1']]);

        return response()->json(['data' => $this->followUp->assign(
            $request->user(), $receivable, (int) $validated['employee_id'], $request,
        )]);
    }

    public function paymentMethods(Request $request): JsonResponse
    {
        $this->assertManage($request->user());
        return response()->json(['data'=>PropertyPaymentMethod::query()->orderBy('sort_order')->get()->map(fn(PropertyPaymentMethod $m)=>$this->methodData($m))->values()]);
    }

    public function updatePaymentMethod(Request $request, PropertyPaymentMethod $method): JsonResponse
    {
        /** @var User $actor */$actor=$request->user();$this->assertManage($actor);
        $validated=$request->validate([
            'name_ar'=>['sometimes','string','max:80'],'beneficiary_name'=>['sometimes','string','max:160'],
            'destination_label'=>['sometimes','string','max:80'],'destination_value'=>['sometimes','string','max:120'],
            'currency'=>['sometimes','string','regex:/^(?:[A-Za-z]{3}|YER_NEW)$/D'],'min_amount'=>['nullable','numeric','min:0'],'max_amount'=>['nullable','numeric','min:0'],
            'allows_full_payment'=>['sometimes','boolean'],'allows_sai_only'=>['sometimes','boolean'],
            'instructions_ar'=>['nullable','string','max:2000'],'requires_sender_phone'=>['sometimes','boolean'],
            'is_enabled'=>['sometimes','boolean'],'sort_order'=>['sometimes','integer','min:0','max:1000'],
        ]);
        if(isset($validated['currency']))$validated['currency']=strtoupper($validated['currency']);
        if(isset($validated['min_amount'],$validated['max_amount']) && $validated['max_amount']!==null && (float)$validated['max_amount']<(float)$validated['min_amount']){
            return response()->json(['message'=>'الحد الأعلى يجب أن يكون أكبر من أو يساوي الحد الأدنى.','errors'=>['max_amount'=>['الحد الأعلى غير صالح.']]],422);
        }
        $before=$this->methodData($method);
        $method->fill($validated)->save();
        $this->audit->record($actor,'finance.payment_method_updated',$method,['before'=>$before,'changed_fields'=>array_keys($validated)],$request);
        return response()->json(['message'=>'تم تحديث طريقة الدفع.','data'=>$this->methodData($method->fresh())]);
    }

    private function filters(Request $request): array
    {
        return $request->validate([
            'period'=>['nullable',Rule::in(['day','7d','30d','all'])],
            'transaction_type'=>['nullable',Rule::in(['sale','rent'])],
            'advertiser_type'=>['nullable',Rule::in(['owner','broker','office'])],
            'governorate_id'=>['nullable','integer','exists:governorates,id'],
            'property_type'=>['nullable',Rule::in(self::PROPERTY_TYPES)],
            'payment_status'=>['nullable',Rule::in(['all', ...self::RECEIPT_STATUSES])],
            'debtor_group'=>['nullable',Rule::in(['broker','user'])],
            'receivable_status'=>['nullable',Rule::in(['open','under_review','overdue','disputed'])],
        ]) + ['period'=>$request->input('period','30d')];
    }

    private function termsQuery(array $filters, bool $withPeriod = true): Builder
    {
        $q=DB::table('property_deal_financial_terms as d')
            ->join('properties as p','p.id','=','d.property_id');
        if ($withPeriod && ($since = $this->periodStart($filters))) $q->where('d.frozen_at','>=',$since);
        if(!empty($filters['transaction_type']))$q->where('d.transaction_type',$filters['transaction_type']);
        if(!empty($filters['advertiser_type']))$q->where('d.advertiser_type',$filters['advertiser_type']);
        return $this->filterDealProperty($q, $filters, 'd');
    }

    private function completedOutcomesWithoutTerms(array $filters): Builder
    {
        $q = DB::table('broker_deal_outcomes as o')->join('properties as p','p.id','=','o.property_id')
            ->leftJoin('property_deal_financial_terms as d','d.broker_deal_outcome_id','=','o.id')
            ->leftJoin('property_sai_terms as s','s.id','=','o.sai_term_id')
            ->where('o.status','confirmed')->whereNull('d.id')
            ->when($this->periodStart($filters), fn (Builder $query, Carbon $since) => $query->where('o.confirmed_at','>=',$since));
        if (!empty($filters['transaction_type'])) $q->where('o.transaction_type', $filters['transaction_type']);
        if (!empty($filters['advertiser_type'])) $q->where('s.advertiser_type', $filters['advertiser_type']);
        return $this->filterDealProperty($q, $filters, 'o');
    }

    private function filterDealProperty(Builder $q, array $filters, string $dealAlias): Builder
    {
        if (!empty($filters['property_type'])) {
            $type = $filters['property_type'];
            $propertyType = $dealAlias.'.snapshot->property_type';
            $q->where(fn (Builder $types) => $types->where($propertyType, $type)
                ->orWhere(fn (Builder $historical) => $historical->whereNull($propertyType)->where('p.type', $type)));
        }
        if (isset($filters['governorate_id'])) {
            $q->whereIn($dealAlias.'.property_id', $this->governorates->ids([(int) $filters['governorate_id']]));
        }
        return $q;
    }

    private function dealSnapshot(object $deal): object
    {
        $snapshot = $deal->snapshot === null ? [] : json_decode($deal->snapshot, true);
        $deal->listing_price = $snapshot['listing_price'] ?? null;
        $deal->listing_currency = $snapshot['listing_currency'] ?? null;
        $deal->property_type = $snapshot['property_type'] ?? $deal->property_type;
        $deal->property_title = $snapshot['property_title'] ?? $deal->property_title;
        unset($deal->snapshot);
        return $this->numericAmounts($deal, 'listing_price', 'base_amount', 'sai_total_amount', 'platform_share_amount', 'advertiser_sai_share_amount');
    }

    private function numericAmounts(object $row, string ...$fields): object
    {
        foreach ($fields as $field) {
            if ($row->$field !== null) {
                $row->$field = (float) $row->$field;
            }
        }

        return $row;
    }

    private function receiptQuery(array $filters, Builder $termIds, string $status = 'all'): Builder
    {
        $statuses = match ($status) {
            'all' => self::RECEIPT_STATUSES,
            'under_review' => ['proof_submitted', 'under_review'],
            default => [$status],
        };

        return DB::table('property_payments as pay')->whereIn('pay.deal_financial_term_id',$termIds)
            ->whereIn('pay.status',$statuses)
            ->when($this->periodStart($filters), fn (Builder $q, Carbon $since) => $q->whereRaw('COALESCE(pay.submitted_at, pay.created_at) >= ?', [$since]));
    }

    private function periodStart(array $filters): ?Carbon
    {
        $yemenTime = Carbon::now('Asia/Aden');

        return match ($filters['period'] ?? '30d') {
            'day' => $yemenTime->startOfDay()->utc(),
            '7d' => $yemenTime->subDays(7)->utc(),
            '30d' => $yemenTime->subDays(30)->utc(),
            default => null,
        };
    }

    private function methodData(PropertyPaymentMethod $m): array
    {
        return [
            'id'=>$m->id,'key'=>$m->key,'name_ar'=>$m->name_ar,'asset_key'=>$m->asset_key,
            'beneficiary_name'=>$m->beneficiary_name,'destination_label'=>$m->destination_label,'destination_value'=>$m->destination_value,
            'currency'=>$m->currency,'min_amount'=>$m->min_amount,'max_amount'=>$m->max_amount,
            'allows_full_payment'=>$m->allows_full_payment,'allows_sai_only'=>$m->allows_sai_only,
            'instructions_ar'=>$m->instructions_ar,'requires_sender_phone'=>$m->requires_sender_phone,
            'requires_provider_reference'=>false,'is_enabled'=>$m->is_enabled,'sort_order'=>$m->sort_order,
        ];
    }

    private function assertView(?User $actor): void
    {
        abort_unless($actor && ($actor->is_platform_owner||$actor->hasRole('super_admin')||$actor->hasPermission('finance.view')||$actor->hasPermission('finance.manage')),403);
    }

    private function assertManage(?User $actor): void
    {
        abort_unless($actor && ($actor->is_platform_owner||$actor->hasRole('super_admin')||$actor->hasPermission('finance.manage')),403);
    }
}
