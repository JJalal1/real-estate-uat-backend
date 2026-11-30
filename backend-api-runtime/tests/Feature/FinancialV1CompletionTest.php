<?php

namespace Tests\Feature;

use App\Models\Property;
use App\Models\PropertyPaymentMethod;
use App\Models\Role;
use App\Models\User;
use App\Services\PropertyFinancialService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class FinancialV1CompletionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['broker_experience.legacy_contract_creation'=>true]);
    }

    public function test_general_manager_finance_workspace_and_method_configuration_are_authoritative(): void
    {
        [$owner, $headers] = $this->adminUser();

        $this->withHeaders($headers)
            ->getJson('/api/admin/finance/workspace?period=30d&transaction_type=sale&advertiser_type=owner')
            ->assertOk()
            ->assertJsonStructure(['data'=>[
                'filters','summary','deals','payments','receivables','overdue','holds','refunds','disputes','audit_log',
            ]])
            ->assertJsonMissingPath('data.payouts')
            ->assertJsonPath('data.filters.period', '30d')
            ->assertJsonPath('data.filters.transaction_type', 'sale')
            ->assertJsonPath('data.filters.advertiser_type', 'owner');

        $method = PropertyPaymentMethod::query()->where('key', 'jeeb')->firstOrFail();
        $this->withHeaders($headers)
            ->patchJson('/api/admin/finance/payment-methods/'.$method->id, [
                'is_enabled'=>true,
                'allows_full_payment'=>false,
                'allows_sai_only'=>true,
                'min_amount'=>100,
                'max_amount'=>500000,
            ])
            ->assertOk()
            ->assertJsonPath('data.allows_full_payment', false)
            ->assertJsonPath('data.allows_sai_only', true)
            ->assertJsonPath('data.min_amount', 100)
            ->assertJsonPath('data.max_amount', 500000);

        $this->assertDatabaseHas('audit_logs', [
            'actor_user_id'=>$owner->id,
            'action'=>'finance.payment_method_updated',
        ]);

        $methods = app(PropertyFinancialService::class)->paymentMethods(1000, 'YER', 'platform_full');
        $jeeb = collect($methods)->firstWhere('key', 'jeeb');
        $this->assertNotNull($jeeb);
        $this->assertFalse((bool) $jeeb['available']);
        $this->assertSame('هذه الوسيلة غير مفعلة للدفع الكامل للصفقة.', $jeeb['unavailable_reason']);

        $saiMethods = app(PropertyFinancialService::class)->paymentMethods(1000, 'YER', 'platform_sai_only');
        $jeebSai = collect($saiMethods)->firstWhere('key', 'jeeb');
        $this->assertTrue((bool) $jeebSai['available']);
    }

    public function test_non_finance_user_cannot_access_general_manager_financial_configuration(): void
    {
        [, $headers] = $this->regularUser();

        $this->withHeaders($headers)->getJson('/api/admin/finance/workspace')->assertForbidden();
        $this->withHeaders($headers)->getJson('/api/admin/finance/payment-methods')->assertForbidden();
    }

    public function test_financial_audit_filters_event_dates_independently_of_the_deal_date(): void
    {
        [$reviewer, $headers] = $this->adminUser();
        [$account] = $this->regularUser();
        $property = Property::query()->create([
            'user_id'=>$account->id,'title'=>'Finance audit listing','type'=>'apartment','purpose'=>'sale',
            'price'=>100000,'currency'=>'YER','latitude'=>15.35,'longitude'=>44.2,
        ]);
        $old = now()->subMonths(2);
        $termId = DB::table('property_deal_financial_terms')->insertGetId([
            'property_id'=>$property->id,'buyer_user_id'=>$reviewer->id,'advertiser_user_id'=>$account->id,
            'transaction_type'=>'sale','advertiser_type'=>'broker','sai_payer'=>'buyer','currency'=>'YER',
            'base_amount'=>100000,'sai_total_amount'=>1000,'platform_share_amount'=>100,'advertiser_sai_share_amount'=>900,
            'frozen_at'=>$old,
        ]);
        $paymentId = DB::table('property_payments')->insertGetId([
            'reference'=>'PAY-AUDIT-DATE','deal_financial_term_id'=>$termId,'property_id'=>$property->id,
            'payer_user_id'=>$account->id,'advertiser_user_id'=>$account->id,'mode'=>'platform_receivable',
            'status'=>'confirmed','required_amount'=>100,'currency'=>'YER','created_at'=>$old,'confirmed_at'=>$old,
        ]);

        $recentIds = [];
        foreach (['OLD'=>$old, 'RECENT'=>now()] as $label=>$date) {
            $shared = ['created_at'=>$date,'updated_at'=>$date];
            $ids = [
                'holds'=>DB::table('property_financial_holds')->insertGetId($shared + [
                    'user_id'=>$account->id,'reason'=>"AUDIT-$label",'started_at'=>$date,
                ]),
                'refunds'=>DB::table('property_refunds')->insertGetId($shared + [
                    'reference'=>"RF-AUDIT-$label",'property_payment_id'=>$paymentId,'beneficiary_user_id'=>$account->id,
                    'amount'=>10.5,'currency'=>'YER','reason'=>'Audit fixture',
                ]),
                'disputes'=>DB::table('property_financial_disputes')->insertGetId($shared + [
                    'reference'=>"FD-AUDIT-$label",'deal_financial_term_id'=>$termId,'opened_by_user_id'=>$account->id,
                    'reason'=>'Audit fixture',
                ]),
                'audit_log'=>DB::table('audit_logs')->insertGetId([
                    'action'=>'finance.payment_reviewed','actor_user_id'=>$reviewer->id,'subject_id'=>$paymentId,'created_at'=>$date,
                ]),
            ];
            if ($label === 'RECENT') $recentIds = $ids;
        }

        $response = $this->withHeaders($headers)->getJson('/api/admin/finance/workspace?period=7d&property_type=apartment')
            ->assertOk()->assertJsonCount(0, 'data.deals');
        foreach ($recentIds as $category=>$id) {
            $response->assertJsonCount(1, 'data.'.$category)->assertJsonPath('data.'.$category.'.0.id', $id);
        }
        $response->assertJsonPath('data.refunds.0.amount', 10.5);
    }

    private function adminUser(): array
    {
        return $this->user('financial-completion-admin@example.test', '+967772000091', ['super_admin']);
    }

    private function regularUser(): array
    {
        return $this->user('financial-completion-user@example.test', '+967772000092', []);
    }

    private function user(string $email, string $phone, array $roles): array
    {
        $user = User::query()->create([
            'name'=>'Financial V1 Completion User',
            'email'=>$email,
            'phone'=>$phone,
            'phone_verified_at'=>now(),
            'profile_completed_at'=>now(),
            'account_status'=>User::STATUS_ACTIVE,
            'password'=>Hash::make('financial-v1-completion-password'),
        ]);

        $roleIds=[];
        foreach(array_unique(array_merge(['registered_user'],$roles)) as $key){
            $role=Role::query()->where('key',$key)->firstOrFail();
            $roleIds[$role->id]=['assigned_by_user_id'=>null,'created_at'=>now()];
        }
        $user->roles()->sync($roleIds);
        $plain='finv1complete_'.substr(hash('sha512',$email),0,64);
        $user->apiTokens()->create([
            'name'=>'financial-v1-completion',
            'token_hash'=>hash('sha256',$plain),
            'token_prefix'=>substr($plain,0,12),
            'expires_at'=>now()->addHour(),
        ]);
        return [$user,['Authorization'=>'Bearer '.$plain,'Accept'=>'application/json']];
    }
}
