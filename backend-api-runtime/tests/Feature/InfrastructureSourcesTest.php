<?php
namespace Tests\Feature;

use App\Services\GoogleCloudServiceAccount;
use App\Services\InfrastructureSources;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class InfrastructureSourcesTest extends TestCase
{
    public function test_cloudflare_permission_failure_preserves_zone_without_inventing_cost_or_invoice(): void
    {
        config(['infrastructure.cloudflare.account_id'=>str_repeat('a',32),'infrastructure.cloudflare.token'=>'synthetic-read-only']);
        Http::preventStrayRequests();Http::fake(['api.cloudflare.com/client/v4/zones*'=>Http::response(['result'=>[['id'=>'synthetic-zone','name'=>'aqariye.com','account'=>['id'=>str_repeat('a',32)],'status'=>'active','plan'=>['name'=>'Free Website']]]]),
            'api.cloudflare.com/client/v4/accounts/*'=>Http::response(['success'=>false],403)]);
        $result=app(InfrastructureSources::class)->collect('cloudflare','2026-12-01','2026-12-22');
        $this->assertSame('partial',$result['status']);$this->assertCount(1,$result['records']);$this->assertSame('free',$result['records'][0]['billing_method']);
        $this->assertArrayNotHasKey('cost',$result['records'][0]);$this->assertArrayNotHasKey('paid',$result['records'][0]);
    }
    public function test_cloudflare_payment_requires_explicit_receipt_and_payment_type(): void
    {
        config(['infrastructure.cloudflare.account_id'=>str_repeat('a',32),'infrastructure.cloudflare.token'=>'synthetic-read-only']);
        Http::fake(['api.cloudflare.com/client/v4/accounts/*/billing/history*'=>Http::response(['result'=>[
            ['id'=>'one','occurred_at'=>'2026-12-02T12:00:00Z','type'=>'subscription','status'=>'Paid','amount'=>20,'amount_to_pay'=>0,'currency'=>'USD'],
            ['id'=>'two','occurred_at'=>'2026-12-02T12:01:00Z','type'=>'payment','status'=>'paid','receipt_id'=>'synthetic-receipt','amount'=>20,'currency'=>'USD'],
        ]]),'api.cloudflare.com/*'=>Http::response(['result'=>[]])]);
        $rows=app(InfrastructureSources::class)->collect('cloudflare','2026-12-01','2026-12-22')['records'];
        $this->assertSame('invoice',$rows[0]['kind']);$this->assertNull($rows[0]['paid']);$this->assertSame('payment',$rows[1]['kind']);$this->assertSame(20.0,$rows[1]['paid']);
    }
    public function test_missing_credentials_never_send_provider_requests(): void
    {
        Http::preventStrayRequests();config(['infrastructure.cloudflare.token'=>'']);
        $result=app(InfrastructureSources::class)->collect('cloudflare','2026-12-01','2026-12-22');
        $this->assertSame('CLOUDFLARE_READ_CREDENTIAL_REQUIRED',$result['code']);Http::assertNothingSent();
    }
    public function test_google_without_existing_export_reports_missing_cost_not_zero(): void
    {
        $this->mock(GoogleCloudServiceAccount::class,fn($mock)=>$mock->shouldReceive('token')->once()->andReturn('synthetic-token'));
        config(['infrastructure.google.billing_table'=>'']);Http::fake(['*'=>Http::response([])]);
        $result=app(InfrastructureSources::class)->collect('google-cloud','2026-12-01','2026-12-22');
        $this->assertSame('BILLING_EXPORT_REFERENCE_REQUIRED',$result['code']);$this->assertSame([],$result['records']);
    }
    public function test_google_operational_counts_are_project_scoped_and_not_invented_costs(): void
    {
        $this->mock(GoogleCloudServiceAccount::class,fn($mock)=>$mock->shouldReceive('token')->once()->andReturn('synthetic-token'));
        config(['infrastructure.google.billing_table'=>'']);
        Http::preventStrayRequests();Http::fake(['monitoring.googleapis.com/*'=>Http::response(['timeSeries'=>[
            ['resource'=>['labels'=>['service_name'=>'aqer-api']],'points'=>[
                ['interval'=>['endTime'=>'2026-12-22T00:00:00Z'],'value'=>['int64Value'=>'42']],
            ]],
        ]]),'*'=>Http::response([])]);
        $result=app(InfrastructureSources::class)->collect('google-cloud','2026-12-01','2026-12-22');
        $this->assertCount(1,$result['records']);$row=$result['records'][0];
        $this->assertSame('usage',$row['kind']);$this->assertSame('42',$row['quantity']);
        $this->assertSame('2026-12-21',$row['period_start']);$this->assertSame('shared',$row['platform']);
        $this->assertArrayNotHasKey('cost',$row);
        Http::assertSent(fn($r)=>str_contains($r->url(),'monitoring.googleapis.com')
            && str_contains($r['filter'],'project = "aqer-yemen"') && $r['aggregation.crossSeriesReducer']==='REDUCE_SUM');
    }
}
