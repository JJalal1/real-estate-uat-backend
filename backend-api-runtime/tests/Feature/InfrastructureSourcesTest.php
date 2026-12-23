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
    private function prepareBillingExport(array $meta,array $dry): void
    {
        $this->mock(GoogleCloudServiceAccount::class,fn($mock)=>$mock->shouldReceive('token')->once()->andReturn('synthetic-token'));
        config(['infrastructure.google.billing_table'=>'aqer-yemen.aqari_billing_export.gcp_billing_export_v1_test','infrastructure.google.gemini_project'=>'gen-lang-client-0180534846']);
        Http::preventStrayRequests();
        Http::fake(['bigquery.googleapis.com/bigquery/v2/projects/aqer-yemen/datasets/*'=>Http::response($meta),
            'bigquery.googleapis.com/bigquery/v2/projects/aqer-yemen/queries'=>Http::response($dry),'*'=>Http::response([])]);
    }
    public function test_empty_export_is_pending_without_query_or_zero_cost(): void
    {
        $this->prepareBillingExport(['location'=>'me-central1','numRows'=>'0'],[]);
        $r=app(InfrastructureSources::class)->collect('google-cloud','2026-12-01','2026-12-22');
        $this->assertSame('BILLING_EXPORT_PENDING',$r['code']);$this->assertSame([],$r['records']);
        Http::assertNotSent(fn($r)=>str_ends_with($r->url(),'/queries'));
    }
    public function test_missing_or_oversize_estimate_never_executes_query(): void
    {
        foreach ([[],['totalBytesProcessed'=>'10485761']] as $dry) {
            $this->prepareBillingExport(['location'=>'me-central1','numRows'=>'1'],$dry);
            $r=app(InfrastructureSources::class)->collect('google-cloud','2026-12-01','2026-12-22');
            $this->assertSame('BILLING_QUERY_PERMISSION_OR_BUDGET_REQUIRED',$r['code']);
            Http::assertNotSent(fn($r)=>str_ends_with($r->url(),'/queries') && empty($r['dryRun']));
        }
    }
    public function test_query_pins_doha_projects_partition_and_ten_mib(): void
    {
        $this->prepareBillingExport(['location'=>'me-central1','numRows'=>'1','timePartitioning'=>['type'=>'DAY']],['totalBytesProcessed'=>'10485760','jobComplete'=>true,'schema'=>['fields'=>[]],'rows'=>[]]);
        app(InfrastructureSources::class)->collect('google-cloud','2026-12-01','2026-12-22');
        Http::assertSent(fn($r)=>!empty($r['dryRun']) && $r['location']==='me-central1' && $r['maximumBytesBilled']==='10485760'
            && str_contains($r['query'],'_PARTITIONTIME') && $r['queryParameters'][0]['parameterValue']['arrayValues']===[['value'=>'aqer-yemen'],['value'=>'gen-lang-client-0180534846']]);
    }
    public function test_wrong_export_location_fails_before_query(): void
    {
        $this->prepareBillingExport(['location'=>'US','numRows'=>'1'],[]);
        $r=app(InfrastructureSources::class)->collect('google-cloud','2026-12-01','2026-12-22');
        $this->assertSame('BILLING_EXPORT_LOCATION_REJECTED',$r['code']);Http::assertNotSent(fn($r)=>str_ends_with($r->url(),'/queries'));
    }
}
