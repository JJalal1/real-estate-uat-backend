<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Property;
use App\Models\PropertySaiTerm;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DohaPriceReductionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public'); Storage::fake('local');
        config(['background.reminders_via_scheduler'=>true, 'ai_semantic.enabled'=>false]);
    }

    public function test_quote_and_confirm_are_owner_scoped_and_preview_is_read_only(): void
    {
        [$owner,$headers] = $this->actor('owner'); [, $other] = $this->actor('outsider');
        $property = $this->listing($owner);
        $url = $this->url($property);
        $this->getJson($url.'/quote')->assertStatus(405);
        $this->postJson($url.'/quote',['new_price'=>'90000.00'])->assertUnauthorized();
        $this->withHeaders($other)->postJson($url.'/quote',['new_price'=>'90000.00'])->assertForbidden()
            ->assertJsonPath('code','PRICE_REDUCTION_FORBIDDEN');
        $term = $property->currentSaiTerm->getAttributes();
        $quote = $this->withHeaders($headers)->postJson($url.'/quote',['new_price'=>'90000.00'])
            ->assertOk()->assertHeader('Cache-Control','no-store, private')
            ->assertJsonPath('data.current_price',100000)->assertJsonPath('data.before.total_sai',5000)
            ->assertJsonPath('data.before.platform_share',500)->assertJsonPath('data.after.total_sai',4500)
            ->assertJsonPath('data.after.platform_share',450)->json('data');
        $this->assertSame(100000.0,$property->fresh()->price);
        $this->assertSame(0,AuditLog::where('action',Property::PRICE_REDUCED)->count());
        $this->withHeaders($other)->patchJson($url,['preview_id'=>$quote['preview_id']])->assertForbidden()
            ->assertJsonPath('code','PRICE_REDUCTION_FORBIDDEN');
        $this->withHeaders($headers)->patchJson($url,['preview_id'=>$quote['preview_id']])
            ->assertOk()->assertJsonPath('data.saved',true)->assertJsonPath('data.replayed',false)
            ->assertJsonPath('data.operation_id',$quote['operation_id'])->assertJsonPath('data.property.is_owner',true)
            ->assertJsonPath('data.property.price',90000)->assertJsonPath('data.property.previous_price',100000)
            ->assertJsonPath('data.property.previous_display_price',100000);
        $this->assertSame($term,$property->currentSaiTerm->fresh()->getAttributes());
        $this->assertDatabaseCount('property_platform_receivables',0);
        $this->assertDatabaseCount('property_sai_settlements',0);
        $this->withHeaders($headers)->getJson('/api/properties/'.$property->id)->assertOk()
            ->assertJsonPath('data.can_reduce_price',true);
    }

    public static function rentVersions(): array { return ['historical advance'=>[1,300000], 'current monthly'=>[6,100000]]; }

    #[DataProvider('rentVersions')]
    public function test_monthly_rent_and_previous_price_keep_the_advance(int $version,int $stored): void
    {
        [$owner,$h]=$this->actor('rent'.$version); $p=$this->listing($owner,'rent');
        $p->forceFill(['listing_input_version'=>$version,'price'=>$stored,'advance_months'=>3])->saveQuietly();
        foreach ([[100000,90000],[90000,80000]] as [$before,$after]) {
            $q=$this->withHeaders($h)->postJson($this->url($p).'/quote',['new_price'=>$after])->assertOk()
                ->assertJsonPath('data.current_price',$before)->json('data.preview_id');
            $this->withHeaders($h)->patchJson($this->url($p),['preview_id'=>$q])->assertOk()
                ->assertJsonPath('data.property.monthly_rent',$after)->assertJsonPath('data.property.display_price',$after)
                ->assertJsonPath('data.property.previous_display_price',$before);
        }
        $this->assertSame($version<6?240000.0:80000.0,$p->fresh()->price);
        $this->assertSame(3,$p->fresh()->advance_months);
    }

    public function test_two_devices_conflict_but_a_lost_response_retries_the_same_operation_once(): void
    {
        [$u,$h]=$this->actor('two-devices');$p=$this->listing($u);$url=$this->url($p);
        $a=$this->withHeaders($h)->postJson($url.'/quote',['new_price'=>'90000.00'])->json('data');
        $b=$this->withHeaders($h)->postJson($url.'/quote',['new_price'=>'80000.00'])->json('data');
        $this->withHeaders($h)->patchJson($url,['preview_id'=>$a['preview_id']])->assertOk();
        $this->withHeaders($h)->patchJson($url,['preview_id'=>$b['preview_id']])->assertConflict()->assertJsonPath('code','PRICE_PREVIEW_STALE');
        $this->travel(11)->minutes();
        $this->withHeaders($h)->patchJson($url,['preview_id'=>$a['preview_id']])->assertOk()
            ->assertJsonPath('data.replayed',true)->assertJsonPath('data.operation_id',$a['operation_id']);
        $this->assertSame(90000.0,$p->fresh()->price);
        $this->assertSame(1,AuditLog::where('action',Property::PRICE_REDUCED)->count());
        $log=AuditLog::where('action',Property::PRICE_REDUCED)->sole();
        $this->assertStringNotContainsString($a['preview_id'],json_encode($log->metadata));
    }

    public function test_unrelated_views_do_not_invalidate_a_financially_unchanged_preview(): void
    {
        [$u,$h]=$this->actor('view-counter');$p=$this->listing($u);
        $q=$this->withHeaders($h)->postJson($this->url($p).'/quote',['new_price'=>'90000.00'])
            ->assertOk()->json('data.preview_id');
        $this->travel(2)->seconds();
        $p->forceFill(['view_count'=>20,'updated_at'=>now()])->saveQuietly();
        $this->withHeaders($h)->patchJson($this->url($p),['preview_id'=>$q])->assertOk()
            ->assertJsonPath('data.saved',true)->assertJsonPath('data.property.price',90000);
        $this->assertSame(20,$p->fresh()->view_count);
        $this->assertSame(1,AuditLog::where('action',Property::PRICE_REDUCED)->count());
    }

    public function test_old_receipt_does_not_undo_a_later_reduction(): void
    {
        [$u,$h]=$this->actor('later');$p=$this->listing($u);$url=$this->url($p);
        $a=$this->withHeaders($h)->postJson($url.'/quote',['new_price'=>90000])->json('data.preview_id');
        $this->withHeaders($h)->patchJson($url,['preview_id'=>$a])->assertOk();
        $b=$this->withHeaders($h)->postJson($url.'/quote',['new_price'=>80000])->json('data.preview_id');
        $this->withHeaders($h)->patchJson($url,['preview_id'=>$b])->assertOk();
        $this->withHeaders($h)->patchJson($url,['preview_id'=>$a])->assertOk()->assertJsonPath('data.replayed',true)
            ->assertJsonPath('data.applied_price',90000)->assertJsonPath('data.property.price',80000);
        $this->assertSame(2,AuditLog::where('action',Property::PRICE_REDUCED)->count());
    }

    public function test_missing_sai_is_not_a_zero_sai_choice(): void
    {
        [$u,$h]=$this->actor('missing');$p=$this->listing($u);$p->forceFill(['current_sai_term_id'=>null])->saveQuietly();
        $this->withHeaders($h)->getJson('/api/properties/'.$p->id)->assertOk()->assertJsonPath('data.can_reduce_price',false);
        $this->withHeaders($h)->postJson($this->url($p).'/quote',['new_price'=>90000])->assertConflict()->assertJsonPath('code','SAI_TERMS_MISSING');
        $this->assertSame(1,PropertySaiTerm::count());
        $this->assertSame(100000.0,$p->fresh()->price);
    }

    public function test_preview_is_bound_to_the_listing_and_foreign_sai_terms_are_rejected(): void
    {
        [$u,$h]=$this->actor('scope');$a=$this->listing($u);$b=$this->listing($u);
        $quote=$this->withHeaders($h)->postJson($this->url($a).'/quote',['new_price'=>90000])->assertOk()->json('data.preview_id');
        $this->withHeaders($h)->patchJson($this->url($b),['preview_id'=>$quote])->assertForbidden()
            ->assertJsonPath('code','PRICE_REDUCTION_FORBIDDEN');
        $a->forceFill(['current_sai_term_id'=>$b->current_sai_term_id])->saveQuietly();
        $this->withHeaders($h)->postJson($this->url($a).'/quote',['new_price'=>90000])->assertConflict()
            ->assertJsonPath('code','SAI_TERMS_INVALID');
        $this->assertSame(100000.0,$a->fresh()->price);
        $this->assertSame(0,AuditLog::where('action',Property::PRICE_REDUCED)->count());
    }

    public function test_current_policy_selection_and_immutable_term_history_survive_reductions(): void
    {
        foreach (['sale','rent'] as $purpose) {
            [$u,$h]=$this->actor('v2-'.$purpose);$p=$this->listing($u,$purpose);
            $t=$p->currentSaiTerm->replicate();$t->fill(['version'=>2,'sai_policy_version'=>2,
                'selection_amount_type'=>'percentage','selection_currency'=>'YER','selection_basis_amount'=>100000,
                'sai_rate_percent'=>$purpose==='rent'?25:5,'requested_broker_rate_percent'=>$purpose==='rent'?25:5])->save();
            $p->forceFill(['current_sai_term_id'=>$t->id,'sai_policy_version'=>2,'listing_input_version'=>6])->saveQuietly();
            $snapshot=$t->fresh()->getAttributes();$count=PropertySaiTerm::count();
            foreach ([90000,80000] as $price) {
                $quote=$this->withHeaders($h)->postJson($this->url($p).'/quote',['new_price'=>$price])->assertOk()
                    ->assertJsonPath('data.sai_term_id',$t->id)->json('data.preview_id');
                $this->withHeaders($h)->patchJson($this->url($p),['preview_id'=>$quote])->assertOk()
                    ->assertJsonPath('data.saved',true);
                $this->assertSame($t->id,$p->fresh()->current_sai_term_id);
            }
            $this->assertSame($snapshot,$t->fresh()->getAttributes());
            $this->assertSame($count,PropertySaiTerm::count());
            $this->assertSame(100000.0,$t->fresh()->selection_basis_amount);
            $this->assertDatabaseCount('property_platform_receivables',0);
        }
    }

    public static function charges(): array
    {
        return ['sale percentage'=>['sale','broker_custom','percentage',5,null,5000,4500,500,450],
            'rent percentage'=>['rent','broker_custom','percentage',20,null,20000,18000,2000,1800],
            'historical owner sale'=>['sale','owner_fixed','percentage',1,null,1000,900,1000,900],
            'historical owner rent'=>['rent','owner_fixed','percentage',20,null,20000,18000,20000,18000],
            'sale fixed'=>['sale','broker_custom','fixed',0,1000,1000,1000,100,100],
            'rent fixed'=>['rent','broker_custom','fixed',0,1000,1000,1000,100,100],
            'explicit zero sale'=>['sale','platform_fallback','percentage',0,null,500,450,500,450],
            'explicit zero rent'=>['rent','platform_fallback','percentage',0,null,20000,18000,20000,18000]];
    }

    public static function fixedZeroDisplays(): array
    {
        return ['sale'=>['sale',500,450], 'monthly rent'=>['rent',20000,18000]];
    }

    #[DataProvider('fixedZeroDisplays')]
    public function test_fixed_zero_display_tracks_current_price_without_rewriting_the_saved_selection(string $purpose,int $before,int $after): void
    {
        [$u,$h]=$this->actor('fixed-zero-display-'.$purpose);$p=$this->listing($u,$purpose);
        $p->forceFill(['listing_input_version'=>9,'sai_policy_version'=>2])->saveQuietly();
        $t=$p->currentSaiTerm->replicate();$t->fill(['version'=>2,'sai_policy_version'=>2,
            'selection_amount_type'=>'fixed','selection_basis_amount'=>100000,'selection_currency'=>'YER',
            'source_mode'=>'platform_fallback','sai_amount_type'=>'percentage','requested_broker_rate_percent'=>0,
            'sai_rate_percent'=>$purpose==='rent'?20:0.5,'fixed_sai_amount'=>null,'fixed_sai_currency'=>null,
            'platform_share_percent'=>100,'broker_share_percent'=>0])->save();
        $p->forceFill(['current_sai_term_id'=>$t->id])->saveQuietly();$snapshot=$t->fresh()->getAttributes();
        $this->withHeaders($h)->getJson('/api/properties/'.$p->id)->assertOk()
            ->assertJsonPath('data.sai.amount_type','fixed')->assertJsonPath('data.sai.amount',$before);
        $quote=$this->postJson($this->url($p).'/quote',['new_price'=>90000])->assertOk()
            ->assertJsonPath('data.after.total_sai',$after)->json('data.preview_id');
        $this->patchJson($this->url($p),['preview_id'=>$quote])->assertOk()
            ->assertJsonPath('data.property.sai.amount',$after);
        $this->getJson('/api/properties?per_page=10')->assertOk()->assertJsonPath('data.0.sai.amount',$after);
        $this->getJson('/api/properties/'.$p->id.'/sai')->assertOk()->assertJsonPath('data.sai.fixed_amount',$after);
        $this->assertEquals($before,\App\Services\PropertySaiService::publicFixedSai($t)['amount']);
        $this->assertSame($snapshot,$t->fresh()->getAttributes());
        $this->assertDatabaseCount('property_platform_receivables',0);
        $this->assertDatabaseCount('property_sai_settlements',0);
    }

    public function test_genuine_fixed_sai_amount_stays_fixed_after_a_price_reduction(): void
    {
        [$u,$h]=$this->actor('genuine-fixed-display');$p=$this->listing($u);
        $t=$p->currentSaiTerm->replicate();$t->fill(['version'=>2,'sai_amount_type'=>'fixed',
            'requested_broker_rate_percent'=>null,'sai_rate_percent'=>0,'fixed_sai_amount'=>1000,
            'fixed_sai_currency'=>'YER'])->save();
        $p->forceFill(['current_sai_term_id'=>$t->id])->saveQuietly();$snapshot=$t->fresh()->getAttributes();
        $quote=$this->withHeaders($h)->postJson($this->url($p).'/quote',['new_price'=>90000])->assertOk()
            ->assertJsonPath('data.after.total_sai',1000)->json('data.preview_id');
        $this->patchJson($this->url($p),['preview_id'=>$quote])->assertOk()
            ->assertJsonPath('data.property.sai.amount',1000);
        $this->assertSame($snapshot,$t->fresh()->getAttributes());
    }

    #[DataProvider('charges')]
    public function test_saved_sai_rules_and_platform_estimates_are_preserved(string $purpose,string $source,string $mode,int $rate,?int $fixed,int $before,int $after,int $platformBefore,int $platformAfter): void
    {
        [$u,$h]=$this->actor($purpose.$source.$mode);$p=$this->listing($u,$purpose);
        $t=$p->currentSaiTerm->replicate();$t->fill(['version'=>2,'source_mode'=>$source,'sai_amount_type'=>$mode,
            'advertiser_type'=>$source==='owner_fixed'?'owner':'broker',
            'platform_share_percent'=>$source==='owner_fixed'?100:10,'broker_share_percent'=>$source==='owner_fixed'?0:90,
            'sai_rate_percent'=>$rate,'requested_broker_rate_percent'=>$mode==='fixed'?null:$rate,'fixed_sai_amount'=>$fixed,
            'fixed_sai_currency'=>$mode==='fixed'?'YER':null])->save();
        $p->forceFill(['current_sai_term_id'=>$t->id])->saveQuietly();
        $this->withHeaders($h)->postJson($this->url($p).'/quote',['new_price'=>90000])->assertOk()
            ->assertJsonPath('data.before.total_sai',$before)->assertJsonPath('data.after.total_sai',$after)
            ->assertJsonPath('data.before.platform_share',$platformBefore)->assertJsonPath('data.after.platform_share',$platformAfter);
        $this->assertDatabaseCount('property_platform_receivables',0);
    }

    public function test_invalid_amounts_fixed_sai_limit_and_expired_or_tampered_preview_are_denied(): void
    {
        [$u,$h]=$this->actor('invalid');$p=$this->listing($u);$url=$this->url($p);
        foreach ([null,-1,0,100000,110000,'invalid','95000.001','1e3'] as $bad) {
            $this->withHeaders($h)->postJson($url.'/quote',['new_price'=>$bad])->assertUnprocessable();
        }
        $a=$this->withHeaders($h)->postJson($url.'/quote',['new_price'=>90000])->json('data.preview_id');
        $this->withHeaders($h)->patchJson($url,['preview_id'=>'changed'.$a])->assertUnprocessable()->assertJsonPath('code','PRICE_PREVIEW_INVALID');
        $this->withHeaders($h)->patchJson($url,['preview_id'=>$a,'new_price'=>70000])->assertUnprocessable();
        $this->travel(11)->minutes();
        $this->withHeaders($h)->patchJson($url,['preview_id'=>$a])->assertStatus(410)->assertJsonPath('code','PRICE_PREVIEW_EXPIRED');
        $term=$p->currentSaiTerm->replicate();$term->fill(['version'=>2,'sai_amount_type'=>'fixed',
            'requested_broker_rate_percent'=>null,'sai_rate_percent'=>0,'fixed_sai_amount'=>5000,'fixed_sai_currency'=>'YER'])->save();
        $p->forceFill(['current_sai_term_id'=>$term->id])->saveQuietly();
        $this->withHeaders($h)->postJson($url.'/quote',['new_price'=>90000])->assertUnprocessable()->assertJsonValidationErrors('new_price');
    }

    public function test_term_change_or_an_aba_price_edit_invalidates_the_preview(): void
    {
        [$u,$h]=$this->actor('aba');$p=$this->listing($u);$url=$this->url($p);
        $a=$this->withHeaders($h)->postJson($url.'/quote',['new_price'=>90000])->json('data.preview_id');
        $p->price=95000;$p->save();$p->price=100000;$p->save();
        $this->withHeaders($h)->patchJson($url,['preview_id'=>$a])->assertConflict()->assertJsonPath('code','PRICE_PREVIEW_STALE');
        $a=$this->withHeaders($h)->postJson($url.'/quote',['new_price'=>90000])->json('data.preview_id');
        $term=$p->currentSaiTerm->replicate();$term->fill(['version'=>2])->save();
        $p->forceFill(['current_sai_term_id'=>$term->id])->saveQuietly();
        $this->withHeaders($h)->patchJson($url,['preview_id'=>$a])->assertConflict()->assertJsonPath('code','PRICE_PREVIEW_STALE');
    }

    public function test_non_public_status_and_suspended_owner_cannot_reduce(): void
    {
        [$u,$h]=$this->actor('state');$p=$this->listing($u);$url=$this->url($p);
        $q=$this->withHeaders($h)->postJson($url.'/quote',['new_price'=>90000])->json('data.preview_id');
        $p->forceFill(['availability_status'=>'sold'])->saveQuietly();
        $this->withHeaders($h)->patchJson($url,['preview_id'=>$q])->assertConflict()->assertJsonPath('code','LISTING_NOT_REDUCIBLE');
        $u->forceFill(['account_status'=>'suspended'])->saveQuietly();
        $this->withHeaders($h)->postJson($url.'/quote',['new_price'=>90000])->assertForbidden();
    }

    public function test_price_history_is_public_safe_and_an_ordinary_edit_cannot_resurrect_it(): void
    {
        [$u,$h]=$this->actor('history');$p=$this->listing($u);$url=$this->url($p);
        $q=$this->withHeaders($h)->postJson($url.'/quote',['new_price'=>90000])->json('data.preview_id');
        $this->withHeaders($h)->patchJson($url,['preview_id'=>$q])->assertOk();
        $this->withHeaders(['Authorization'=>''])->getJson('/api/properties/'.$p->id)->assertOk()
            ->assertJsonPath('data.previous_price',100000)->assertJsonMissingPath('data.latest_price_event')
            ->assertJsonMissingPath('data.can_reduce_price');
        $this->getJson('/api/properties?per_page=10')->assertOk()->assertJsonPath('data.0.previous_price',100000);
        $this->withHeaders($h)->putJson('/api/properties/'.$p->id.'/favorite')->assertOk();
        $this->getJson('/api/favorites')->assertOk()->assertJsonPath('data.0.property.previous_price',100000);
        $p->refresh();$p->price=95000;$p->save();$p->price=90000;$p->save();
        $this->getJson('/api/properties/'.$p->id)->assertOk()->assertJsonPath('data.previous_price',null);
    }

    private function url(Property $p): string { return '/api/properties/'.$p->id.'/price-reduction'; }

    private function actor(string $key): array
    {
        $u=User::create(['name'=>'Synthetic '.$key,'email'=>$key.'@price.test','email_verified_at'=>now(),
            'phone'=>null,'phone_verified_at'=>null,'profile_completed_at'=>now(),'account_status'=>'active','password'=>Hash::make('local-test-only')]);
        // Email verification is intentionally not mass assignable by public account writes.
        $u->forceFill(['email_verified_at'=>now()])->saveQuietly();
        $u->roles()->attach(Role::where('key','registered_user')->value('id'));
        $plain='local-price-'.hash('sha256',$key);
        $u->apiTokens()->create(['name'=>'local-price','token_hash'=>hash('sha256',$plain),'token_prefix'=>substr($plain,0,12),'expires_at'=>now()->addYear()]);
        return [$u,['Authorization'=>'Bearer '.$plain,'Accept'=>'application/json']];
    }

    private function listing(User $u,string $purpose='sale'): Property
    {
        $p=Property::create(['user_id'=>$u->id,'title'=>'Synthetic price listing','description'=>'اختبار محلي',
            'purpose'=>$purpose,'type'=>'apartment','price'=>100000,'monthly_rent'=>$purpose==='rent'?100000:null,
            'currency'=>'YER','price_display_mode'=>'excludes_sai','area_m2'=>100,'bedrooms'=>3,'bathrooms'=>2,
            'address'=>'عنوان اختباري','latitude'=>15.35,'longitude'=>44.2,'status'=>'published','review_status'=>'approved','published_at'=>now()]);
        $term=PropertySaiTerm::create(['property_id'=>$p->id,'version'=>1,'advertiser_type'=>'broker','purpose'=>$purpose,
            'source_mode'=>'broker_custom','requested_broker_rate_percent'=>5,'sai_rate_percent'=>5,'payer'=>$purpose==='rent'?'tenant':'buyer',
            'calculation_basis'=>$purpose==='rent'?'first_month_rent':'final_sale_value','platform_share_percent'=>10,'broker_share_percent'=>90,
            'platform_terms_status'=>'accepted','platform_terms_accepted_at'=>now(),'created_by_user_id'=>$u->id]);
        $p->forceFill(['current_sai_term_id'=>$term->id])->saveQuietly();
        return $p;
    }
}
