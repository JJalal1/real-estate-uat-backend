<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Property;
use App\Models\PropertyAgreement;
use App\Models\PropertyDealFinancialTerm;
use App\Models\PropertyPayment;
use App\Models\PropertyPaymentMethod;
use App\Models\PropertyPlatformReceivable;
use App\Models\SupportTask;
use App\Models\User;
use App\Services\AuditLogService;
use App\Services\CloudAssetStorageService;
use App\Services\PropertyFinancialService;
use App\Services\PropertySaiService;
use App\Services\SupportTaskService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class PropertyFinancialController extends Controller
{
    public function __construct(
        private readonly PropertyFinancialService $finance,
        private readonly CloudAssetStorageService $storage,
        private readonly SupportTaskService $supportTasks,
        private readonly AuditLogService $audit,
    ) {}

    public function deal(Request $request, PropertyAgreement $agreement): JsonResponse
    {
        /** @var User $user */ $user=$request->user();
        $this->assertAgreementParty($user,$agreement);
        $term=$this->finance->ensureFinancialTerm($agreement);
        return response()->json(['data'=>$this->dealData($term,$user,true)]);
    }

    public function createPayment(Request $request, PropertyAgreement $agreement): JsonResponse
    {
        /** @var User $user */ $user=$request->user();$this->assertAgreementParty($user,$agreement);
        $validated=$request->validate([
            'mode'=>['required',Rule::in(['platform_full','platform_sai_only'])],
            'payment_method_id'=>['required','integer','exists:property_payment_methods,id'],
        ]);
        $term=$this->finance->ensureFinancialTerm($agreement);
        $method=PropertyPaymentMethod::query()->findOrFail((int)$validated['payment_method_id']);
        $payment=$this->finance->createPayment($term,$user,$validated['mode'],$method,$request);
        return response()->json(['message'=>'تم إنشاء عملية الدفع.','data'=>$this->paymentData($payment,$user)],201);
    }

    public function receivable(Request $request, PropertyPlatformReceivable $receivable): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($receivable->debtorId() === (int) $user->id, 403);
        $term = PropertyDealFinancialTerm::query()->findOrFail($receivable->deal_financial_term_id);
        $payments = PropertyPayment::query()->with(['method', 'financialTerm', 'property'])
            ->where('deal_financial_term_id', $term->id)
            ->where('payer_user_id', $user->id)
            ->where('mode', 'platform_receivable')
            ->latest('id')->limit(50)->get();

        $data = $this->dealData($term, $user, false);
        $data['receivable'] = $this->receivableData($receivable);
        $remaining = $data['receivable']['remaining_amount'];
        $amount = $request->validate(['amount'=>['sometimes','numeric','min:0.01','decimal:0,2','max:'.$remaining]])['amount'] ?? $remaining;
        $data['payment_methods'] = $remaining > 0 && $receivable->status !== 'paid'
            ? $this->finance->paymentMethods((float) $amount, $receivable->currency, 'platform_receivable')
            : [];
        $data['payments'] = $payments->map(fn (PropertyPayment $payment) => $this->paymentData($payment, $user))->values();
        $data['can_pay_full'] = false;
        $data['can_pay_sai_only'] = false;

        return response()->json(['data' => $data]);
    }

    public function createReceivablePayment(Request $request, PropertyPlatformReceivable $receivable): JsonResponse
    {
        /** @var User $user */ $user=$request->user();
        abort_unless($receivable->debtorId()===(int)$user->id,403);
        $validated=$request->validate([
            'payment_method_id'=>['required','integer','exists:property_payment_methods,id'],
            'amount'=>['sometimes','numeric','min:0.01','decimal:0,2'],
        ]);
        $term=PropertyDealFinancialTerm::query()->findOrFail($receivable->deal_financial_term_id);
        $method=PropertyPaymentMethod::query()->findOrFail((int)$validated['payment_method_id']);
        $payment=$this->finance->createPayment($term,$user,'platform_receivable',$method,$request,
            isset($validated['amount']) ? (float) $validated['amount'] : null);
        return response()->json(['message'=>'تم إنشاء عملية تسديد المستحق.','data'=>$this->paymentData($payment,$user)],201);
    }

    public function submitProof(Request $request, PropertyPayment $payment): JsonResponse
    {
        /** @var User $user */ $user=$request->user();
        abort_unless((int)$payment->payer_user_id===(int)$user->id,403);
        $method=PropertyPaymentMethod::query()->findOrFail($payment->payment_method_id);
        $requiresSenderPhone = $payment->mode !== 'platform_receivable' && $method->requires_sender_phone;
        $rules=[
            'proof'=>['required','file','image','mimes:jpg,jpeg,png,webp','max:10240'],
            'sender_name'=>['nullable','string','max:160'],
            'sender_phone'=>[$requiresSenderPhone?'required':'nullable','string','max:40'],
        ];
        $validated=$request->validate($rules);$file=$request->file('proof');
        $fingerprint=hash_file('sha256',$file->getPathname());
        $path=$this->storage->storePrivate($file,'financial/payment-proofs/'.$payment->id);
        try {
            $updated = DB::transaction(function () use ($payment,$user,$validated,$file,$path,$fingerprint,$request): PropertyPayment {
                // Keep the task-before-payment order used by review and inbox projection.
                $task = SupportTask::query()->where('source_type', 'payment_review')->where('source_id', $payment->id)
                    ->lockForUpdate()->first();
                $result = $this->finance->submitProof($payment,$user,[
                    'sender_name'=>$validated['sender_name']??null,'sender_phone'=>$validated['sender_phone']??null,
                    'proof_path'=>$path,'proof_original_name'=>$file->getClientOriginalName(),
                    'proof_mime_type'=>$file->getMimeType(),'proof_size_bytes'=>$file->getSize(),'proof_sha256'=>$fingerprint,
                ],$request);
                if (! $task || $result->proof_path === $path) {
                    $this->supportTasks->projectPayment($result);
                }
                return $result;
            }, 3);
        } catch (\Throwable $e) {
            $this->storage->deletePrivate($path);throw $e;
        }
        if ($updated->proof_path !== $path) $this->storage->deletePrivate($path);
        return response()->json(['message'=>'تم استلام إثبات الدفع وهو الآن بانتظار التحقق.','data'=>$this->paymentData($updated,$user)]);
    }

    public function proof(Request $request, PropertyPayment $payment): Response
    {
        /** @var User $user */ $user=$request->user();
        $this->assertPaymentEvidenceAccess($request,$payment,$user);
        abort_unless($payment->proof_path,404);
        return $this->storage->responsePrivate($payment->proof_path,$payment->proof_original_name ?: 'payment-proof');
    }

    public function paymentsMine(Request $request): JsonResponse
    {
        /** @var User $user */ $user=$request->user();
        $rows=PropertyPayment::query()->with(['method','financialTerm','property'])->where('payer_user_id',$user->id)->latest('id')->limit(250)->get();
        return response()->json(['data'=>$rows->map(fn(PropertyPayment $p)=>$this->paymentData($p,$user))->values()]);
    }

    public function financialAccount(Request $request): JsonResponse
    {
        /** @var User $user */ $user=$request->user();
        $owned = PropertyPlatformReceivable::query()->owedBy((int) $user->id)->with(['debtor','advertiser','financialTerm.property']);
        if ($restriction = $user->paymentOnlyRestriction()) {
            $receivable = $owned->findOrFail($restriction->financial_receivable_id);

            return response()->json(['data'=>[
                'summary'=>$this->finance->financialSummaryFor($user, (int) $receivable->id),
                'receivables'=>[$this->receivableData($receivable)],'payouts'=>[],'deals'=>[],
            ]]);
        }

        $receivables=$owned->latest('id')->limit(250)->get();
        $payouts=DB::table('property_payouts')->where('advertiser_user_id',$user->id)->latest('id')->limit(250)->get();
        $deals=PropertyDealFinancialTerm::query()->with('property')->where(fn ($q) => $q->where('advertiser_user_id',$user->id)
            ->orWhereIn('id',$receivables->pluck('deal_financial_term_id')))->latest('id')->limit(250)->get();
        return response()->json(['data'=>[
            'summary'=>$this->finance->financialSummaryFor($user),
            'receivables'=>$receivables->map(fn($r)=>$this->receivableData($r))->values(),
            'payouts'=>$payouts->map(fn($p)=>['id'=>$p->id,'reference'=>$p->reference,'amount'=>(float)$p->amount,'currency'=>$p->currency,'status'=>$p->status,'paid_at'=>$p->paid_at])->values(),
            'deals'=>$deals->map(fn(PropertyDealFinancialTerm $t)=>$this->dealData($t,$user,false))->values(),
        ]]);
    }

    public function configureListing(Request $request, Property $property): JsonResponse
    {
        /** @var User $user */ $user=$request->user();
        abort_unless((int)$property->user_id===(int)$user->id,403);
        $property = DB::transaction(function () use ($request, $property, $user) {
            $property = Property::query()->lockForUpdate()->findOrFail($property->id);
            if($property->status==='published'||in_array($property->review_status,['submitted','under_review','approved','rejected_blocked'],true)){
                throw new ConflictHttpException('عدّل البيانات المالية أثناء المسودة أو بعد إعادتها للتصحيح.');
            }
            if ((int) $property->listing_input_version >= 6) throw new ConflictHttpException('عدّل السعر وشروط الإيجار من محرر الإعلان؛ عرض السعر والسعي تلقائي.');
            $validated=$request->validate([
                'price_display_mode'=>['nullable',Rule::in(['includes_sai','excludes_sai'])],
                'monthly_rent'=>['nullable','numeric','gt:0','max:9999999999999'],
                'rental_term_months'=>['nullable','integer','min:1','max:24'],
                'advance_months'=>['nullable','integer','min:1','max:24'],
            ]);
            if($property->purpose==='rent'){
                $monthly=(float)($validated['monthly_rent']??$property->monthly_rent??0);
                $term=(int)($validated['rental_term_months']??$property->rental_term_months??0);
                $advance=(int)($validated['advance_months']??$property->advance_months??0);
                if($monthly<=0||$term<1||$term>24||$advance<1||$advance>24){
                    throw ValidationException::withMessages(['financial'=>['أكمل الإيجار الشهري ومدة التأجير وأشهر المقدم.']]);
                }
                if($advance>$term)throw ValidationException::withMessages(['advance_months'=>['عدد أشهر المقدم لا يمكن أن يتجاوز مدة التأجير.']]);
                $property->monthly_rent=$monthly;$property->rental_term_months=$term;$property->advance_months=$advance;$property->price=round($monthly*$advance,2);
            }else{
                $property->monthly_rent=null;$property->rental_term_months=null;$property->advance_months=null;
            }
            if($request->exists('price_display_mode'))$property->price_display_mode=$validated['price_display_mode']??null;
            app(PropertySaiService::class)->detachInvalidDraftTerm($property);
            $property->saveQuietly();
            if ($property->wasChanged(Property::PRICE_FIELDS) && $property->latestPriceEvent?->action === Property::PRICE_REDUCED) {
                $this->audit->record($user, Property::PRICE_EDITED, $property, [], $request, $user->id);
            }
            $this->audit->record($user,'listing.financial_config_updated',$property,[
                'price_display_mode'=>$property->price_display_mode,'monthly_rent'=>$property->monthly_rent,
                'rental_term_months'=>$property->rental_term_months,'advance_months'=>$property->advance_months,
            ],$request,$user->id);
            return $property;
        });
        return response()->json(['message'=>'تم تحديث بيانات السعر والتسوية.','data'=>[
            'property_id'=>$property->id,'price'=>(float)$property->price,'price_display_mode'=>$property->price_display_mode,
            'monthly_rent'=>$property->monthly_rent!==null?(float)$property->monthly_rent:null,
            'rental_term_months'=>$property->rental_term_months,'advance_months'=>$property->advance_months,
        ]]);
    }

    public function pendingSaiAttestations(Request $request): JsonResponse
    {
        /** @var User $user */ $user=$request->user();
        $rows=Property::query()->withoutGlobalScopes()->where('user_id',$user->id)->where('status','published')->whereNotNull('current_sai_term_id')
            ->whereNotExists(function($q):void{$q->selectRaw('1')->from('property_sai_attestations as a')->whereColumn('a.property_id','properties.id')->whereColumn('a.sai_term_id','properties.current_sai_term_id');})
            ->latest('published_at')->limit(100)->get(['id','title','current_sai_term_id','listing_input_version']);
        return response()->json(['data'=>$rows->map(fn(Property $p)=>[
            'property_id'=>$p->id,'property_title'=>$p->title,'sai_term_id'=>(int)$p->current_sai_term_id,
            'text'=>$this->finance->attestationText($p),
        ])->values()]);
    }

    public function confirmDirect(Request $request, PropertyAgreement $agreement): JsonResponse
    {
        /** @var User $user */ $user=$request->user();$this->assertAgreementParty($user,$agreement);
        $validated=$request->validate(['decision'=>['required',Rule::in(['confirmed','disputed'])],'note'=>['nullable','string','max:2000']]);
        $term=$this->finance->ensureFinancialTerm($agreement);
        $result=$this->finance->confirmDirectPayment($term,$user,$validated['decision'],$validated['note']??null,$request);
        return response()->json(['message'=>$result['disputed']?'تم تسجيل الاعتراض للمراجعة.':($result['completed']?'تم تأكيد الصفقة المباشرة من الطرفين.':'تم تسجيل تأكيدك وبانتظار الطرف الآخر.'),'data'=>[
            'completed'=>$result['completed'],'disputed'=>$result['disputed'],'receivable'=>$result['receivable']?$this->receivableData($result['receivable']):null,
        ]]);
    }

    public function attestSai(Request $request, Property $property): JsonResponse
    {
        /** @var User $user */ $user=$request->user();
        $request->validate(['accepted'=>['required','accepted'],'sai_term_id'=>['nullable','integer','min:1']]);
        $this->finance->attestSai($property,$user,$request,$request->integer('sai_term_id') ?: null);
        return response()->json(['message'=>'تم تسجيل إقرار السعي.']);
    }

    public function adminPayment(Request $request, PropertyPayment $payment): JsonResponse
    {
        /** @var User $actor */ $actor=$request->user();
        $this->assertAssignedPaymentReviewer($request,$payment,$actor);
        $data = $this->paymentData($payment, $actor);
        $data['receivable_reference'] = $payment->mode === 'platform_receivable'
            ? PropertyPlatformReceivable::query()->where('deal_financial_term_id', $payment->deal_financial_term_id)->value('reference')
            : null;

        return response()->json(['data' => $data]);
    }

    public function review(Request $request, PropertyPayment $payment): JsonResponse
    {
        /** @var User $actor */ $actor=$request->user();
        $validated=$request->validate(['decision'=>['required',Rule::in(['confirm','correction','reject'])],'note'=>['nullable','string','max:2000'],'acting_as_agent'=>['nullable','boolean']]);
        abort_unless($actor->hasPermission('payments.review'),403);
        if(in_array($validated['decision'],['correction','reject'],true)&&mb_strlen(trim((string)($validated['note']??'')))<3){
            throw ValidationException::withMessages(['note'=>['اكتب سببًا واضحًا عند طلب التصحيح أو رفض الإثبات.']]);
        }
        $updated = DB::transaction(function () use ($request, $payment, $actor, $validated): PropertyPayment {
            $task = SupportTask::query()->where('source_type', 'payment_review')->where('source_id', $payment->id)
                ->lockForUpdate()->firstOrFail();
            $this->assertAssignedPaymentReviewer($request, $payment, $actor, $task);
            $updated = $this->finance->reviewPayment($payment, $actor, $validated['decision'], $validated['note'] ?? null, $request);
            $this->supportTasks->projectPayment($updated);

            return $updated;
        }, 3);
        return response()->json(['message'=>'تم تحديث مراجعة الدفع.','data'=>$this->paymentData($updated,$actor)]);
    }

    public function adminSummary(Request $request): JsonResponse
    {
        /** @var User $actor */ $actor=$request->user();abort_unless($actor->hasPermission('finance.view')||$actor->hasPermission('finance.manage'),403);
        $open=PropertyPlatformReceivable::query()->whereIn('status',['open','under_review','overdue','disputed'])->whereColumn('amount_paid','<','amount_total');
        $data=[
            'payments_waiting_review'=>PropertyPayment::query()->whereIn('status',['proof_submitted','under_review'])->count(),
            'confirmed_payments_amount'=>(float)PropertyPayment::query()->where('status','confirmed')->sum('required_amount'),
            'open_receivables_amount'=>(float)(clone $open)->selectRaw('COALESCE(SUM(amount_total-amount_paid),0) total')->value('total'),
            'overdue_receivables_amount'=>(float)(clone $open)->where('due_at','<=',now())->selectRaw('COALESCE(SUM(amount_total-amount_paid),0) total')->value('total'),
            'overdue_accounts'=>(clone $open)->where('due_at','<=',now())->distinct('advertiser_user_id')->count('advertiser_user_id'),
            'pending_payouts_amount'=>(float)DB::table('property_payouts')->where('status','pending')->sum('amount'),
            'open_disputes'=>DB::table('property_financial_disputes')->where('status','open')->count(),
        ];
        return response()->json(['data'=>$data]);
    }

    public function adminPaymentMethods(Request $request): JsonResponse
    {
        /** @var User $actor */ $actor=$request->user();abort_unless($actor->hasPermission('finance.manage'),403);
        return response()->json(['data'=>PropertyPaymentMethod::query()->orderBy('sort_order')->get()]);
    }

    public function updatePaymentMethod(Request $request, PropertyPaymentMethod $method): JsonResponse
    {
        /** @var User $actor */ $actor=$request->user();abort_unless($actor->hasPermission('finance.manage'),403);
        $validated=$request->validate([
            'name_ar'=>['sometimes','string','max:80'],'beneficiary_name'=>['sometimes','string','max:160'],
            'destination_label'=>['sometimes','string','max:80'],'destination_value'=>['sometimes','string','max:120'],
            'currency'=>['sometimes','string','regex:/^(?:[A-Za-z]{3}|YER_NEW)$/D'],'min_amount'=>['nullable','numeric','min:0'],'max_amount'=>['nullable','numeric','min:0'],
            'instructions_ar'=>['nullable','string','max:2000'],'is_enabled'=>['sometimes','boolean'],'sort_order'=>['sometimes','integer','min:0','max:1000'],
        ]);
        if(isset($validated['currency']))$validated['currency']=strtoupper($validated['currency']);
        $method->fill($validated)->save();
        $this->audit->record($actor,'finance.payment_method_updated',$method,['changed_fields'=>array_keys($validated)],$request);
        return response()->json(['message'=>'تم تحديث طريقة الدفع.','data'=>$method->fresh()]);
    }

    public function recordPayout(Request $request, int $payout): JsonResponse
    {
        /** @var User $actor */ $actor=$request->user();abort_unless($actor->hasPermission('finance.manage'),403);
        $validated=$request->validate(['external_reference'=>['nullable','string','max:120'],'note'=>['nullable','string','max:2000']]);
        $row=DB::table('property_payouts')->where('id',$payout)->lockForUpdate()->first();abort_unless($row,404);
        if($row->status!=='pending')throw new ConflictHttpException('التحويل ليس بانتظار التنفيذ.');
        DB::transaction(function()use($row,$actor,$validated):void{
            DB::table('property_payouts')->where('id',$row->id)->update(['status'=>'paid','external_reference'=>$validated['external_reference']??null,'note'=>$validated['note']??null,'recorded_by_user_id'=>$actor->id,'paid_at'=>now(),'updated_at'=>now()]);
            $this->finance->postLedger('payout_paid','property_payout',$row->id,$actor->id,'تحويل مستحق صاحب الإعلان',[
                ['account_code'=>'advertiser_payable','user_id'=>$row->advertiser_user_id,'direction'=>'debit','amount'=>(float)$row->amount,'currency'=>$row->currency],
                ['account_code'=>'payment_clearing','user_id'=>null,'direction'=>'credit','amount'=>(float)$row->amount,'currency'=>$row->currency],
            ]);
        });
        return response()->json(['message'=>'تم تسجيل التحويل للمستفيد.']);
    }

    private function assertAgreementParty(User $user, PropertyAgreement $agreement): void
    {
        abort_unless(in_array((int)$user->id,[(int)$agreement->requester_user_id,(int)$agreement->advertiser_user_id],true),403);
        abort_unless($agreement->status==='accepted',409,'يجب اعتماد الاتفاق من الطرفين قبل بدء التسوية المالية.');
    }

    private function dealData(PropertyDealFinancialTerm $term, User $viewer, bool $includeMethods): array
    {
        $term->loadMissing('property');
        $buyerPays=in_array($term->sai_payer,['buyer','tenant'],true);
        $isBuyer=(int)$viewer->id===(int)$term->buyer_user_id;
        $isAdvertiser=(int)$viewer->id===(int)$term->advertiser_user_id;
        $fullRequired=round((float)$term->base_amount+($buyerPays?(float)$term->sai_total_amount:0),2);
        $saiRequired=0.0;
        if($buyerPays&&$isBuyer)$saiRequired=round((float)$term->sai_total_amount,2);
        elseif(!$buyerPays&&$isAdvertiser)$saiRequired=round((float)$term->platform_share_amount,2);
        $canPayFull=$isBuyer&&$fullRequired>0;
        $canPaySaiOnly=$saiRequired>0;
        $data=[
            'id'=>$term->id,'agreement_id'=>$term->property_agreement_id,'property_id'=>$term->property_id,
            'property_title'=>$term->property?->title ?: 'العقار','transaction_type'=>$term->transaction_type,
            'listing_price'=>$term->snapshot['listing_price'] ?? null,'listing_currency'=>$term->snapshot['listing_currency'] ?? null,
            'advertiser_type'=>$term->advertiser_type,'currency'=>$term->currency,'base_amount'=>(float)$term->base_amount,
            'monthly_rent'=>$term->monthly_basis_amount!==null?(float)$term->monthly_basis_amount:null,'rental_term_months'=>$term->rental_term_months,
            'advance_months'=>$term->advance_months,'sai_payer'=>$term->sai_payer,'sai_total_amount'=>(float)$term->sai_total_amount,
            'required_full_payment'=>$fullRequired,'required_sai_payment'=>$saiRequired,'can_pay_full'=>$canPayFull,'can_pay_sai_only'=>$canPaySaiOnly,
            'price_display_mode'=>$term->price_display_mode,'is_buyer'=>$isBuyer,'is_advertiser'=>$isAdvertiser,'frozen_at'=>$term->frozen_at?->toIso8601String(),
        ];
        if($isAdvertiser){
            $data['platform_share_amount']=(float)$term->platform_share_amount;$data['advertiser_sai_share_amount']=(float)$term->advertiser_sai_share_amount;
        }
        if($includeMethods){
            $methodAmount=$canPayFull?$fullRequired:$saiRequired;
            $data['payment_methods']=$methodAmount>0?$this->finance->paymentMethods($methodAmount,$term->currency):[];
            $payments=PropertyPayment::query()->with(['method','financialTerm','property'])->where('deal_financial_term_id',$term->id)->latest('id')->limit(50)->get();
            $data['payments']=$payments->map(fn(PropertyPayment $p)=>$this->paymentData($p,$viewer))->values();
            $receivable=PropertyPlatformReceivable::query()->where('deal_financial_term_id',$term->id)
                ->owedBy((int) $viewer->id)->latest('id')->first();
            $data['receivable']=$receivable?$this->receivableData($receivable):null;
        }
        return $data;
    }

    private function paymentData(PropertyPayment $payment, User $viewer): array
    {
        $payment->loadMissing(['method','financialTerm','property']);
        $canSeeEvidence=(int)$payment->payer_user_id===(int)$viewer->id||$viewer->is_platform_owner||$viewer->hasRole('super_admin')||$viewer->hasPermission('finance.manage')||$viewer->hasPermission('payments.review');
        return [
            'id'=>$payment->id,'reference'=>$payment->reference,'agreement_id'=>$payment->financialTerm?->property_agreement_id,
            'property_id'=>$payment->property_id,'property_title'=>$payment->property?->title,'mode'=>$payment->mode,'status'=>$payment->status,
            'required_amount'=>(float)$payment->required_amount,'currency'=>$payment->currency,'payment_method'=>$payment->method?[
                'id'=>$payment->method->id,'key'=>$payment->method->key,'name_ar'=>$payment->method->name_ar,'asset_key'=>$payment->method->asset_key,
                'beneficiary_name'=>$payment->method->beneficiary_name,'destination_label'=>$payment->method->destination_label,'destination_value'=>$payment->method->destination_value,
                'instructions_ar'=>$payment->method->instructions_ar,'requires_sender_phone'=>$payment->method->requires_sender_phone,
                'requires_provider_reference'=>false,
            ]:null,'provider_reference'=>null,'sender_name'=>$canSeeEvidence?$payment->sender_name:null,'sender_phone'=>$canSeeEvidence?$payment->sender_phone:null,
            'has_proof'=>$payment->proof_path!==null,'proof_url'=>$canSeeEvidence&&$payment->proof_path?'/api/finance/payments/'.$payment->id.'/proof':null,
            'review_note'=>$payment->review_note,'created_at'=>$payment->created_at?->toIso8601String(),'submitted_at'=>$payment->submitted_at?->toIso8601String(),'confirmed_at'=>$payment->confirmed_at?->toIso8601String(),
        ];
    }

    private function assertPaymentEvidenceAccess(Request $request, PropertyPayment $payment, User $actor): void
    {
        if((int)$payment->payer_user_id===(int)$actor->id||$actor->is_platform_owner||$actor->hasRole('super_admin')||$actor->hasPermission('finance.manage'))return;
        $this->assertAssignedPaymentReviewer($request,$payment,$actor);
    }

    private function assertAssignedPaymentReviewer(Request $request, PropertyPayment $payment, User $actor, ?SupportTask $task = null): void
    {
        abort_unless($actor->hasPermission('payments.review'),403);
        if($actor->is_platform_owner||$actor->hasRole('super_admin'))return;
        $task ??= SupportTask::query()->where('source_type', 'payment_review')->where('source_id', $payment->id)->first();
        abort_unless($task && (int) $task->assigned_to_user_id === (int) $actor->id && $task->claimed_at, 403, 'يجب استلام مهمة التحقق أولاً.');
        $this->supportTasks->assertTaskExecution($actor, $task, $request->boolean('acting_as_agent'));
    }

    private function receivableData(PropertyPlatformReceivable $r): array
    {
        $remaining=round(max(0,(float)$r->amount_total-(float)$r->amount_paid),2);
        $r->loadMissing(['debtor','advertiser','financialTerm.property']);
        $term = $r->financialTerm;
        return ['id'=>$r->id,'reference'=>$r->reference,'property_id'=>$r->property_id,
            'property_title'=>$term?->snapshot['property_title'] ?? $term?->property?->title,'transaction_type'=>$term?->transaction_type,
            'basis_amount'=>$term?->base_amount,'broker_deal_outcome_id'=>$term?->broker_deal_outcome_id,
            'advertiser_user_id'=>$r->advertiser_user_id,'advertiser_name'=>$term?->snapshot['advertiser_name'] ?? $r->advertiser?->name,
            'debtor_id'=>$r->debtorId(),'debtor_name'=>($r->debtor ?? $r->advertiser)?->name,'debtor_role'=>$r->debtorRole(),
            'amount_total'=>(float)$r->amount_total,'amount_paid'=>(float)$r->amount_paid,'remaining_amount'=>$remaining,'currency'=>$r->currency,'status'=>$r->status,'confirmed_direct_at'=>$r->confirmed_direct_at?->toIso8601String(),'due_at'=>$r->due_at?->toIso8601String(),'overdue'=>$remaining>0&&$r->due_at&&now()->gte($r->due_at)];
    }
}
