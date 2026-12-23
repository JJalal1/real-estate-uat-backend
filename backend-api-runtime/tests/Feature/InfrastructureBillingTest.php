<?php
namespace Tests\Feature;

use App\Models\ApiToken;
use App\Models\InfrastructureProvider;
use App\Models\InfrastructureRecord;
use App\Models\Role;
use App\Models\User;
use App\Services\ApiTokenService;
use App\Services\InfrastructureStore;
use App\Services\WebSessionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class InfrastructureBillingTest extends TestCase
{
    use RefreshDatabase;
    private const ORIGIN='https://app.example.test';
    protected function setUp(): void
    {
        parent::setUp(); Http::preventStrayRequests();
        config(['infrastructure.enabled'=>true,'web_session.enabled'=>true,'web_session.origins'=>[self::ORIGIN],
            'web_session.site_domain'=>'example.test','app.key'=>'base64:'.base64_encode(str_repeat('x',32))]);
        app(InfrastructureStore::class)->providers();
    }
    private function user(bool $owner=false,string $role='registered_user'): User
    {
        $u=User::factory()->create(['phone'=>'711000'.random_int(100,999),'phone_verified_at'=>now(),'account_status'=>'active','is_platform_owner'=>$owner]);
        $u->roles()->attach(Role::where('key',$owner?'super_admin':$role)->value('id'),['created_at'=>now()]); return $u;
    }
    private function credential(User $u,string $name='web-session'): array
    {
        $plain=app(ApiTokenService::class)->issue($u,Request::create(self::ORIGIN),$name)['plain_text_token'];
        $token=ApiToken::where('token_hash',hash('sha256',$plain))->firstOrFail();
        return [$plain,app(WebSessionService::class)->cookie($plain,$token)->getValue()];
    }
    private function browser(string $path,?string $cookie=null,array $headers=[])
    {
        $this->flushHeaders(); $this->defaultCookies=[]; $this->unencryptedCookies=[];
        if($cookie!==null)$this->withUnencryptedCookie(WebSessionService::COOKIE_NAME,$cookie);
        return $this->withCredentials()->getJson(self::ORIGIN.'/api/admin/infrastructure'.$path,['Origin'=>self::ORIGIN]+$headers);
    }
    private function row(string $key,string $external,array $extra=[]): InfrastructureRecord
    {
        $p=InfrastructureProvider::where('key',$key)->firstOrFail();
        app(InfrastructureStore::class)->records($p,[array_merge(['kind'=>'cost','external_id'=>$external,'title'=>'Synthetic operating cost','source'=>'synthetic official export fixture',
            'environment'=>'doha','platform'=>'shared','period_start'=>'2026-12-01','period_end'=>'2026-12-01','currency'=>'USD','cost'=>'1.25','credit'=>'-0.25'],$extra)]);
        return InfrastructureRecord::where('provider_id',$p->id)->where('external_id',$external)->firstOrFail();
    }
    public function test_owner_cookie_reads_cached_data_without_provider_calls(): void
    {
        [, $cookie]=$this->credential($this->user(true)); $this->row('google-cloud','one');
        $response=$this->browser('?from=2026-12-01&until=2026-12-22',$cookie)->assertOk()->assertJsonPath('data.totals.0.cost','1.25000000');
        $this->assertStringContainsString('no-store',$response->headers->get('Cache-Control')); Http::assertNothingSent();
    }
    public function test_support_regular_and_guest_are_rejected(): void
    {
        foreach(['support_agent','registered_user'] as $role){[, $cookie]=$this->credential($this->user(false,$role));$this->browser('',$cookie)->assertForbidden();}
        $this->browser('')->assertUnauthorized();
    }
    public function test_native_bearer_cannot_read_even_for_owner(): void
    {
        [$token]=$this->credential($this->user(true),'ios');
        $this->browser('',null,['Authorization'=>'Bearer '.$token])->assertForbidden();
    }
    public function test_public_entry_requires_signed_iap_even_for_an_owner_cookie(): void
    {
        config(['infrastructure.iap_required'=>true,
            'infrastructure.iap_audience'=>'/projects/982331876719/global/backendServices/6009233418557877852']);
        [, $cookie]=$this->credential($this->user(true));
        $this->browser('',$cookie)->assertUnauthorized();
        Http::fake(['www.gstatic.com/*'=>Http::response(['keys'=>[]])]);
        $this->browser('',$cookie,['X-Goog-IAP-JWT-Assertion'=>'unsigned.proof.invalid',
            'X-Goog-Authenticated-User-Email'=>'accounts.google.com:synthetic@example.test'])->assertUnauthorized();
    }
    public function test_mobile_browser_does_not_receive_console_data(): void
    {
        [, $cookie]=$this->credential($this->user(true));
        $this->browser('',$cookie,['User-Agent'=>'iPhone Mobile'])->assertForbidden();
    }
    public function test_shared_google_cost_is_counted_once_and_unknown_remains_unknown(): void
    {
        [, $cookie]=$this->credential($this->user(true));$this->row('google-cloud','a');
        $this->row('google-cloud','invoice',['kind'=>'invoice','cost'=>'25','invoice_due'=>'10','credit'=>null]);
        $data=$this->browser('?from=2026-12-01&until=2026-12-22',$cookie)->assertOk();
        $data->assertJsonPath('data.totals.0.cost','1.25000000')->assertJsonPath('data.items.2.billing_parent','google-cloud');
        $this->assertSame('google-cloud',InfrastructureProvider::where('key','gemini')->value('billing_parent'));
        $this->browser('/providers/cloudflare?from=2026-12-01&until=2026-12-22',$cookie)->assertJsonPath('data.totals',[]);
        $this->expectException(\Illuminate\Validation\ValidationException::class);$this->row('firebase','duplicate');
    }
    public function test_platform_environment_period_and_currency_are_not_merged(): void
    {
        [, $cookie]=$this->credential($this->user(true));
        $this->row('google-cloud','shared');$this->row('google-cloud','web',['platform'=>'web','cost'=>'2']);
        $this->row('google-cloud','old',['environment'=>'frankfurt','platform'=>'web','cost'=>'5']);
        $this->row('google-cloud','yer',['platform'=>'web','currency'=>'YER','cost'=>'100']);
        $data=$this->browser('?from=2026-12-01&until=2026-12-22&platform=web&environment=doha',$cookie)->assertOk()->json('data.totals');
        $this->assertCount(2,$data);$map=array_column($data,'cost','currency');$this->assertSame('2.00000000',$map['USD']);$this->assertSame('100.00000000',$map['YER']);
        $this->browser('?from=2027-01-01&until=2027-01-02',$cookie)->assertJsonPath('data.totals',[]);
    }
    public function test_overview_ranks_costs_and_keeps_document_totals_in_scope(): void
    {
        [, $cookie]=$this->credential($this->user(true));
        $this->row('google-cloud','run',['title'=>'Cloud Run','service_key'=>'run','platform'=>'web','cost'=>'8']);
        $this->row('google-cloud','sql',['title'=>'Cloud SQL','service_key'=>'sql','platform'=>'web','cost'=>'12']);
        $this->row('google-cloud','shared-sql',['service_key'=>'sql','cost'=>'100']);
        $this->row('cloudflare','bill',['kind'=>'invoice','platform'=>'web','cost'=>'20','invoice_due'=>'7','status'=>'open']);
        $this->row('cloudflare','older-bill',['kind'=>'invoice','platform'=>'web','cost'=>'30','invoice_due'=>null,'status'=>'paid']);
        $payment=$this->row('cloudflare','settlement',['kind'=>'payment','platform'=>'web','cost'=>null,'paid'=>'4','occurred_at'=>'2026-12-02T08:00:00Z']);
        $this->row('cloudflare','yer',['kind'=>'payment','platform'=>'web','currency'=>'YER','paid'=>'500']);
        $this->row('cloudflare','shared-payment',['kind'=>'payment','paid'=>'80','occurred_at'=>'2026-12-03T08:00:00Z']);

        $response=$this->browser('?from=2026-12-01&until=2026-12-22&platform=web',$cookie)->assertOk();
        $response->assertJsonPath('data.totals.0.cost','20.00000000')
            ->assertJsonPath('data.overview.daily_costs.0.cost','20.00000000')
            ->assertJsonPath('data.overview.top_services.0.title','Cloud SQL')
            ->assertJsonPath('data.overview.top_services.1.title','Cloud Run')
            ->assertJsonPath('data.overview.document_totals.0.currency','USD')
            ->assertJsonPath('data.overview.document_totals.0.invoice_due','7.00000000')
            ->assertJsonPath('data.overview.document_totals.0.paid','4.00000000')
            ->assertJsonPath('data.overview.document_totals.1.invoice_due',null)
            ->assertJsonPath('data.overview.document_totals.1.paid','500.00000000')
            ->assertJsonPath('data.overview.latest_payment.id',$payment->id);
    }
    public function test_provider_documents_include_both_document_kinds_without_other_providers(): void
    {
        [, $cookie]=$this->credential($this->user(true));
        $invoice=$this->row('cloudflare','invoice',['kind'=>'invoice']);
        $payment=$this->row('cloudflare','payment',['kind'=>'payment','paid'=>'2']);
        $this->row('cloudflare','subscription',['kind'=>'subscription']);
        $this->row('google-cloud','other-payment',['kind'=>'payment','paid'=>'9']);

        $items=$this->browser('/providers/cloudflare?from=2026-12-01&until=2026-12-22&kind=documents',$cookie)
            ->assertOk()->assertJsonPath('meta.total',2)->json('data.items');
        $this->assertSame([$payment->id,$invoice->id],array_column($items,'id'));
    }
    public function test_reconciliation_updates_same_source_line_without_duplication(): void
    {
        $one=$this->row('google-cloud','late');$two=$this->row('google-cloud','late',['cost'=>'3']);
        $this->assertSame($one->id,$two->id);$this->assertSame(1,InfrastructureRecord::count());$this->assertSame('3.00000000',$two->cost);
    }
    public function test_late_older_snapshot_cannot_replace_a_corrected_source_line(): void
    {
        $current=$this->row('google-cloud','late',['cost'=>'3','source_updated_at'=>'2026-12-22T10:00:00Z']);
        $this->row('google-cloud','late',['cost'=>'1','source_updated_at'=>'2026-12-21T10:00:00Z']);
        $this->row('google-cloud','late',['cost'=>'0','source_updated_at'=>null]);
        $this->assertSame('3.00000000',$current->fresh()->cost);
        $this->assertSame(1,InfrastructureRecord::count());
        $this->row('google-cloud','late',['cost'=>'4','source_updated_at'=>'2026-12-22T11:00:00Z']);
        $this->assertSame('4.00000000',$current->fresh()->cost);
    }
    public function test_receipt_is_private_and_other_provider_id_is_not_a_bypass(): void
    {
        Storage::fake('local');[, $cookie]=$this->credential($this->user(true));
        $record=$this->row('cloudflare','invoice',['kind'=>'invoice']);
        $path='infrastructure/'.$record->provider_id.'/receipts/11111111-1111-4111-8111-111111111111';
        Storage::disk('local')->put($path,"%PDF-1.4\nSynthetic receipt");
        $record->update(['receipt_disk'=>'asset-private','receipt_path'=>$path,'receipt_mime'=>'application/pdf','receipt_sha256'=>hash('sha256',"%PDF-1.4\nSynthetic receipt")]);
        $this->browser('/providers/cloudflare/records/'.$record->id.'/receipt',$cookie)->assertOk()->assertHeader('X-Content-Type-Options','nosniff');
        $this->browser('/providers/google-cloud/records/'.$record->id.'/receipt',$cookie)->assertNotFound();
        [, $support]=$this->credential($this->user(false,'support_agent'));
        $this->browser('/providers/cloudflare/records/'.$record->id.'/receipt',$support)->assertForbidden();
    }
    public function test_invalid_filters_and_unsafe_receipt_paths_are_rejected(): void
    {
        [, $cookie]=$this->credential($this->user(true));
        $this->browser('?platform=other',$cookie)->assertUnprocessable();
        $this->browser('?from=2025-01-01&until=2026-12-01',$cookie)->assertUnprocessable();
        $record=$this->row('cloudflare','unsafe',['kind'=>'invoice']);$record->update(['receipt_disk'=>'local','receipt_path'=>'../.env']);
        $this->browser('/providers/cloudflare/records/'.$record->id.'/receipt',$cookie)->assertNotFound();
    }
    public function test_unknown_money_is_not_reported_as_a_payment_or_zero(): void
    {
        [, $cookie]=$this->credential($this->user(true));
        $row=$this->row('cloudflare','paid-label',['kind'=>'subscription','status'=>'Paid','cost'=>null,'credit'=>null]);
        $this->browser('/providers/cloudflare/records/'.$row->id,$cookie)->assertOk()->assertJsonPath('data.record.paid',null)->assertJsonPath('data.record.cost',null);
    }
    public function test_cloudflare_lowercase_currency_syncs_official_records_idempotently(): void
    {
        config(['infrastructure.sync_enabled'=>true,'infrastructure.cloudflare.account_id'=>str_repeat('a',32),
            'infrastructure.cloudflare.token'=>'synthetic-read-only']);
        Http::fake([
            'api.cloudflare.com/client/v4/zones*'=>Http::response(['result'=>[['id'=>'synthetic-zone','name'=>'aqariye.com',
                'account'=>['id'=>str_repeat('a',32)],'status'=>'active','plan'=>['name'=>'Free']]]]),
            'api.cloudflare.com/client/v4/accounts/*/subscriptions*'=>Http::response(['result'=>[['id'=>'synthetic-subscription',
                'zone'=>['id'=>'synthetic-zone'],'state'=>'active','currency'=>'usd','price'=>2,'frequency'=>'monthly']]]),
            'api.cloudflare.com/client/v4/accounts/*/billing/history*'=>Http::response(['result'=>[
                ['id'=>'synthetic-invoice','occurred_at'=>'2026-12-02T12:00:00Z','type'=>'charge','status'=>'paid','amount'=>3,'currency'=>'usd'],
                ['id'=>'synthetic-payment','occurred_at'=>'2026-12-02T12:01:00Z','type'=>'payment','status'=>'paid','receipt_id'=>'synthetic-receipt','amount'=>3,'currency'=>'usd'],
            ]]),
            'api.cloudflare.com/*'=>Http::response(['result'=>[]]),
        ]);
        for ($i=0;$i<2;$i++) {
            $this->artisan('infrastructure:sync',['--provider'=>'cloudflare','--from'=>'2026-12-01','--until'=>'2026-12-22'])->assertExitCode(0);
        }
        $this->assertDatabaseCount('infrastructure_records',4);
        $this->assertSame(['USD'],InfrastructureRecord::whereNotNull('currency')->distinct()->pluck('currency')->all());
        $this->assertSame('3.00000000',InfrastructureRecord::where('external_id','synthetic-payment')->value('paid'));
        $this->assertNull(InfrastructureRecord::where('external_id','synthetic-invoice')->value('paid'));
        $provider=InfrastructureProvider::where('key','cloudflare')->firstOrFail();
        $this->assertSame('ok',$provider->sync_status);
        $this->assertSame([],app(InfrastructureStore::class)->totals(InfrastructureRecord::where('provider_id',$provider->id)));
    }
}
