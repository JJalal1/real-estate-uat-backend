<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use App\Models\AccountVerificationProfile;
use App\Models\Property;
use App\Models\SupportTask;
use App\Models\BrokerDealOutcome;
use App\Services\AuditLogService;
use App\Services\SanaaRegion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class UatGeneralManagerInsightsApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_super_admin_gets_executive_insights(): void
    {
        [, $headers] = $this->user('gm-owner@example.test', '+967733301001', ['super_admin']);

        $this->withHeaders($headers)
            ->getJson('/api/admin/workspace/general-manager/insights')
            ->assertOk()
            ->assertJsonPath('data.mode', 'general_manager')
            ->assertJsonStructure(['data' => [
                'overview' => [
                    'users_total', 'users_new_today', 'open_support_tasks',
                    'overdue_support_tasks', 'escalated_support_tasks',
                    'critical_reports', 'pending_listing_reviews', 'pending_verifications',
                ],
                'market' => [
                    'properties_total', 'published_properties', 'published_sale',
                    'published_rent', 'published_today', 'unmapped_published',
                    'governorates_total', 'by_type', 'by_governorate', 'map_properties',
                    'approved_brokers', 'approved_offices', 'pending_professional_verifications',
                ],
                'journey',
                'team' => ['support_agents'],
                'today',
                'periods' => ['day', '7d', '30d'],
            ]]);
    }

    public function test_super_admin_sees_support_staff_without_team_management(): void
    {
        [, $headers] = $this->user('gm-staff-owner@example.test', '+967733301011', ['super_admin']);
        [$agent] = $this->user('gm-staff-agent@example.test', '+967733301013', ['support_agent']);

        $this->withHeaders($headers)->getJson('/api/admin/workspace/staff')
            ->assertOk()->assertJsonFragment(['id' => $agent->id, 'role' => 'support_agent']);
        $this->withHeaders($headers)->getJson('/api/admin/workspace/general-manager/team')->assertNotFound();
    }

    public function test_erased_accounts_drop_out_of_user_totals_and_recent_registration_counts(): void
    {
        [, $headers] = $this->user('dashboard-counts@example.test', '+967733302001', ['super_admin']);
        $former = User::factory()->create(['account_status' => User::STATUS_ACTIVE]);
        $counters = [
            '/api/admin/workspace/general-manager/insights' => [
                'data.overview.users_total', 'data.today.new_users',
                'data.periods.7d.new_users', 'data.periods.30d.new_users',
            ],
            '/api/admin/workspace/dashboard' => ['data.users', 'data.today.new_users'],
            '/api/admin/dashboard' => ['data.users.total'],
        ];
        $before = [];
        foreach ($counters as $url => $paths) {
            $response = $this->withHeaders($headers)->getJson($url)->assertOk();
            foreach ($paths as $path) $before[$url][$path] = $response->json($path);
        }

        $former->forceFill(['account_status' => User::STATUS_DELETED])->save();
        foreach ($before as $url => $values) {
            $response = $this->withHeaders($headers)->getJson($url)->assertOk();
            foreach ($values as $path => $value) $response->assertJsonPath($path, $value - 1);
        }
    }

    public function test_market_counts_public_listings_once_under_the_canonical_region(): void
    {
        [, $headers] = $this->user('gm-market@example.test', '+967733301020', ['super_admin']);
        [$advertiser] = $this->user('gm-listings@example.test', '+967733301021');
        $legacy = $this->province(SanaaRegion::LEGACY_CODE, 'أمانة العاصمة');
        $sanaa = $this->province('SANAA', 'صنعاء');
        $legacyLinked = $this->listing($advertiser, 'sale', [0.0, 0.0], $legacy);
        $city = $this->listing($advertiser, 'sale', [15.3694, 44.191]);
        $outer = $this->listing($advertiser, 'rent', [15.46, 44.36]);
        $this->listing($advertiser, 'sale', [24.7, 46.7], $legacy);
        $this->listing($advertiser, 'sale', [15.3694, 44.191])->forceFill([
            'availability_status' => 'sold', 'published_at' => now()->subDays(2),
        ])->save();
        $pending = $this->listing($advertiser, 'rent', [15.3694, 44.191]);
        DB::table('properties')->where('id', $pending->id)->update([
            'status' => 'pending', 'review_status' => 'under_review', 'published_at' => null, 'submitted_at' => now()->subDays(14),
        ]);

        foreach ([$city, $outer] as $unlinked) {
            $this->assertNull($unlinked->geo_cell_id);
            $this->assertDatabaseMissing('support_tasks', ['source_type' => 'listing_review', 'source_id' => $unlinked->id]);
        }

        $base = '/api/admin/workspace/general-manager';
        $response = $this->withHeaders($headers)->getJson("$base/market")
            ->assertOk()->assertJsonPath('data.published_properties', 4)
            ->assertJsonPath('data.published_sale', 3)->assertJsonPath('data.published_rent', 1)
            ->assertJsonPath('data.pending_listing_reviews', 1)
            ->assertJsonPath('data.by_type.0.total', 4);
        $rows = collect($response->json('data.by_governorate'));
        $this->assertSame(4, $rows->sum('total'));
        $this->assertSame(1, $rows->where('name', 'صنعاء')->count());
        $this->assertSame(['id' => $sanaa, 'name' => 'صنعاء', 'total' => 3, 'sale' => 2, 'rent' => 1], $rows->firstWhere('id', $sanaa));
        $this->assertSame(1, $rows->firstWhere('id', null)['total']);
        $this->withHeaders($headers)->getJson("$base/market?period=day&governorate_id=$legacy")
            ->assertOk()->assertJsonPath('data.period', 'day')->assertJsonPath('data.governorate_id', $sanaa)
            ->assertJsonPath('data.published_properties', 3)->assertJsonPath('data.pending_listing_reviews', 1)
            ->assertJsonCount(1, 'data.by_governorate');

        $this->withHeaders($headers)->getJson("$base/operations?period=day&governorate_id=$sanaa")
            ->assertOk()->assertJsonPath('data.totals.published', 3)
            ->assertJsonMissingPath('data.teams');

        $ids = [$legacyLinked->id, $city->id, $outer->id];
        foreach (['market_properties', 'published'] as $metric) {
            $records = $this->withHeaders($headers)->getJson("$base/records?metric=$metric&period=day&governorate_id=$legacy")
                ->assertOk()->assertJsonPath('meta.total', 3)->json('data');
            $this->assertEqualsCanonicalizing($ids, array_column($records, 'id'));
        }
    }

    public function test_executive_reports_attribute_a_unified_broker_conversation_once_before_filtering(): void
    {
        $this->travelTo(now('Asia/Aden')->setTime(14, 0));
        [, $headers] = $this->user('gm-reports@example.test', '+967733301022', ['super_admin']);
        [$buyer] = $this->user('gm-report-buyer@example.test', '+967733301023');
        [$broker] = $this->user('gm-report-broker@example.test', '+967733301024');
        [$tenant] = $this->user('gm-report-tenant@example.test', '+967733301026');
        $broker->forceFill(['broker_enrolled_at' => now()])->save();
        $sanaa = $this->province('SANAA', 'صنعاء');
        $dhamar = $this->province('DHAMAR', 'ذمار');
        $sale = $this->listing($broker, 'sale', [15.46, 44.36]);
        $rentalDiscussion = $this->listing($broker, 'rent', [14.55, 44.4], $dhamar);
        $rent = $this->listing($broker, 'rent', [15.3694, 44.191]);
        $contexts = [];
        foreach ([[$sale, $buyer], [$rentalDiscussion, $buyer], [$rent, $tenant]] as $i => [$property, $customer]) {
            $key = "listing:{$property->id}:{$customer->id}:{$broker->id}";
            $thread = DB::table('message_threads')->insertGetId([
                'conversation_key' => $key,
                'property_id' => $property->id,
                'started_by_user_id' => $customer->id,
                'direct_thread_id' => $i === 1 ? $contexts[0] : null,
                'created_at' => now()->utc()->subDays(3),
            ]);
            $contexts[] = $thread;
            foreach ([$customer, $broker] as $participant) {
                DB::table('message_thread_participants')->insert([
                    'thread_id' => $thread,
                    'user_id' => $participant->id,
                    'user_name_snapshot' => $participant->name,
                ]);
            }
            DB::table('private_messages')->insert([
                'thread_id' => $thread, 'sender_user_id' => $customer->id,
                'body' => 'اختبار تقرير تنفيذي', 'created_at' => now()->utc()->subMinutes(10 - $i),
            ]);
        }
        foreach ([[$sale, $buyer, $contexts[0]], [$rent, $tenant, $contexts[2]]] as [$property, $customer, $thread]) {
            BrokerDealOutcome::query()->create([
                'reference' => 'DEAL-EXECUTIVE-REPORT-'.$property->purpose, 'property_id' => $property->id,
                'message_thread_id' => $thread, 'advertiser_user_id' => $broker->id,
                'customer_user_id' => $customer->id, 'transaction_type' => $property->purpose, 'status' => 'confirmed',
                'basis_amount' => 10000, 'currency' => 'YER', 'snapshot' => [],
                'advertiser_confirmed_at' => now()->utc(), 'confirmed_at' => now()->utc(),
            ]);
        }

        $url = '/api/admin/workspace/general-manager/operations?period=day';
        $this->withHeaders($headers)->getJson($url)->assertOk()
            ->assertJsonPath('data.market_report.conversations', 2)->assertJsonPath('data.market_report.sale', 1)
            ->assertJsonPath('data.market_report.rent', 1);
        $this->withHeaders($headers)->getJson($url . "&governorate_id=$dhamar")->assertOk()
            ->assertJsonPath('data.market_report.conversations', 1)->assertJsonPath('data.market_report.sale', 0)
            ->assertJsonPath('data.market_report.rent', 0);
        $this->withHeaders($headers)->getJson($url . "&governorate_id=$sanaa")->assertOk()
            ->assertJsonPath('data.market_report.conversations', 1)->assertJsonPath('data.market_report.sale', 1)
            ->assertJsonPath('data.market_report.rent', 1);

        BrokerDealOutcome::query()->where('transaction_type', 'rent')->update(['confirmed_at' => now()->utc()->subDays(3)]);
        $market = '/api/admin/workspace/general-manager/market';
        $this->withHeaders($headers)->getJson("$market?period=day&governorate_id=$sanaa")
            ->assertOk()->assertJsonPath('data.deals.total', 1)
            ->assertJsonPath('data.deals.by_governorate.0', ['id' => $sanaa, 'name' => 'صنعاء', 'total' => 1, 'sale' => 1, 'rent' => 0]);
        $this->withHeaders($headers)->getJson("$market?period=7d&governorate_id=$sanaa")
            ->assertOk()->assertJsonPath('data.deals.total', 2)
            ->assertJsonPath('data.deals.sale', 1)->assertJsonPath('data.deals.rent', 1);
        $this->withHeaders($headers)->getJson("$market?period=7d&governorate_id=$dhamar")
            ->assertOk()->assertJsonPath('data.deals.total', 0);
    }

    public function test_market_registration_dates_and_professional_review_filters_use_canonical_provinces(): void
    {
        $this->travelTo(now('Asia/Aden')->setTime(14, 0));
        [, $headers] = $this->user('gm-registration@example.test', '+967733301028', ['super_admin']);
        [$regular] = $this->user('gm-new-registrant@example.test', '+967733301029');
        [$broker] = $this->user('gm-new-broker@example.test', '+967733301030');
        [$office] = $this->user('gm-new-office@example.test', '+967733301031');
        [$other] = $this->user('gm-review-office@example.test', '+967733301032');
        $sanaa = $this->province('SANAA', 'صنعاء');
        $legacy = $this->province(SanaaRegion::LEGACY_CODE, 'أمانة العاصمة');
        $dhamar = $this->province('DHAMAR', 'ذمار');
        $regular->forceFill(['marketplace_governorate' => 'أمانة العاصمة'])->save();
        $broker->forceFill([
            'created_at' => now()->subDays(40), 'broker_enrolled_at' => now(), 'marketplace_governorate' => 'محافظة صنعاء',
        ])->save();
        $office->forceFill(['created_at' => now()->subDays(40)])->save();
        $brokerProfile = AccountVerificationProfile::query()->create([
            'user_id' => $broker->id, 'type' => 'broker', 'status' => 'needs_more_info', 'details' => ['governorate' => 'أمانة العاصمة'],
        ]);
        AccountVerificationProfile::query()->create([
            'user_id' => $office->id, 'type' => 'office', 'status' => 'approved', 'details' => ['governorate' => 'ذمار'],
            'reviewed_at' => now()->subDays(2),
        ]);
        AccountVerificationProfile::query()->create([
            'user_id' => $other->id, 'type' => 'office', 'status' => 'pending',
            'details' => ['governorate' => 'ذمار', 'office_name' => 'مكتب الآفاق'],
        ]);
        $base = '/api/admin/workspace/general-manager';
        $this->withHeaders($headers)->getJson("$base/market?period=day&governorate_id=$legacy")->assertOk()
            ->assertJsonPath('data.registrations.by_governorate.0', [
                'id' => $sanaa, 'name' => 'صنعاء', 'users' => 1, 'brokers' => 1, 'offices' => 0,
            ])->assertJsonPath('data.pending_professional_verifications', 1);
        $this->withHeaders($headers)->getJson("$base/market?period=day&governorate_id=$dhamar")->assertOk()
            ->assertJsonPath('data.registrations.offices', 0);
        $this->withHeaders($headers)->getJson("$base/market?period=7d&governorate_id=$dhamar")->assertOk()
            ->assertJsonPath('data.registrations.offices', 1)
            ->assertJsonPath('data.registrations.brokers', 0);
        $search = strtr((string) $brokerProfile->id, ['0' => '٠', '1' => '١', '2' => '٢', '3' => '٣', '4' => '٤',
            '5' => '٥', '6' => '٦', '7' => '٧', '8' => '٨', '9' => '٩']);
        $this->withHeaders($headers)->getJson("$base/records?metric=verifications&state=needs_more_info&governorate_id=$legacy&search=".urlencode($search))
            ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $brokerProfile->id)
            ->assertJsonPath('data.0.type', 'broker');
        $this->withHeaders($headers)->getJson("$base/records?metric=verifications&state=pending&governorate_id=$legacy")
            ->assertOk()->assertJsonPath('meta.total', 0);
        $this->withHeaders($headers)->getJson("$base/records?metric=verifications&state=pending&governorate_id=$dhamar&search=".urlencode('الآفاق'))
            ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.title', 'مكتب الآفاق');
    }

    public function test_executive_activity_is_grounded_in_the_audit_log(): void
    {
        $this->travelTo(now('Asia/Aden')->setTime(14, 0)->subDays(2));
        [$actor, $headers] = $this->user('gm-audit@example.test', '+967733301025', ['super_admin']);
        [$target] = $this->user('gm-audit-target@example.test', '+967733301027');
        $audit = app(AuditLogService::class);
        $prior = $audit->record($actor, 'account.status_changed', $target, ['before' => 'active', 'after' => 'suspended'], targetUserId: $target->id);
        $this->travel(2)->days();
        $actor->apiTokens()->update(['expires_at' => now()->addHour()]);
        $audit->record($actor, 'support_team.delegation_updated', metadata: ['manager' => true], targetUserId: $actor->id);
        $audit->record($actor, 'finance.payment_reviewed', metadata: ['status' => 'rejected']);
        $audit->record($actor, 'finance.payment_reviewed', metadata: ['status' => 'confirmed']);
        $change = $audit->record($actor, 'access.roles_changed', $target, ['before' => ['registered_user'], 'after' => ['broker']], targetUserId: $target->id);

        $url = '/api/admin/workspace/general-manager/activity';
        $this->withHeaders($headers)->getJson("$url?per_page=1")->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $change->id)
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.0.actor_user_id', $actor->id)
            ->assertJsonPath('data.0.target_name', $target->name)
            ->assertJsonPath('data.0.before', ['registered_user'])
            ->assertJsonPath('data.0.after', ['broker'])
            ->assertJsonPath('data.0.day_in_yemen', now('Asia/Aden')->format('Y-m-d H:i'))
            ->assertJsonMissingPath('data.0.metadata');
        $this->withHeaders($headers)->getJson("$url?period=day&target_user_id={$target->id}")->assertOk()
            ->assertJsonPath('meta.total', 1);
        $this->withHeaders($headers)->getJson("$url?period=7d&action=account.status_changed&actor_user_id={$actor->id}")->assertOk()
            ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $prior->id);
    }

    public function test_account_access_filters_use_account_categories_and_status(): void
    {
        [$actor, $headers] = $this->user('gm-category-admin@example.test', '+967733301033', ['super_admin']);
        [$regular] = $this->user('gm-category-regular@example.test', '+967733301034', ['broker']);
        [$broker] = $this->user('gm-category-broker@example.test', '+967733301035');
        [$office] = $this->user('gm-category-office@example.test', '+967733301036');
        $broker->forceFill(['broker_enrolled_at' => now()])->save();
        $office->forceFill(['broker_enrolled_at' => now(), 'marketplace_is_office' => true, 'account_status' => User::STATUS_SUSPENDED])->save();

        $url = '/api/admin/access/users?search=gm-category';
        foreach (['user' => $regular, 'broker' => $broker, 'office' => $office] as $category => $account) {
            $this->withHeaders($headers)->getJson("$url&type=$category")->assertOk()->assertJsonPath('meta.total', 1)
                ->assertJsonPath('data.0.id', $account->id)->assertJsonPath('data.0.account_category', $category);
        }
        $this->withHeaders($headers)->getJson("$url&type=office&status=active")->assertOk()->assertJsonPath('meta.total', 0);
        $this->withHeaders($headers)->getJson("$url&user_id={$office->id}&status=suspended")->assertOk()
            ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $office->id);

        $restriction = $broker->moderationActions()->create([
            'actor_user_id' => $actor->id, 'scope' => 'account', 'restriction_kind' => 'account_temporary',
            'reason' => 'مدة محددة', 'expires_at' => now()->addDay(),
        ]);
        $regular->moderationActions()->create([
            'actor_user_id' => $actor->id, 'scope' => 'publication', 'restriction_kind' => 'publication', 'reason' => 'النشر موقوف',
        ]);
        $this->withHeaders($headers)->getJson("$url&type=broker&status=suspended")->assertOk()
            ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.account_status', 'active')
            ->assertJsonPath('data.0.effective_account_status', 'suspended');
        $this->withHeaders($headers)->getJson("$url&type=user&status=active")->assertOk()
            ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.effective_account_status', 'active');
        $restriction->forceFill(['lifted_at' => now()])->save();
        $broker->moderationActions()->create([
            'actor_user_id' => $actor->id, 'scope' => 'account', 'restriction_kind' => 'permanent', 'reason' => 'قيد دائم',
        ]);
        $this->withHeaders($headers)->getJson("$url&type=broker&status=banned")->assertOk()
            ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.account_status', 'active')
            ->assertJsonPath('data.0.effective_account_status', 'banned');
    }

    public function test_place_search_requires_a_real_query(): void
    {
        [, $headers] = $this->user('gm-place-owner@example.test', '+967733301014', ['super_admin']);

        $this->withHeaders($headers)
            ->getJson('/api/admin/workspace/general-manager/place-search?q=x')
            ->assertUnprocessable();
    }

    public function test_platform_admin_support_agent_and_regular_cannot_open_general_manager_apis(): void
    {
        [, $managerHeaders] = $this->user('gm-support-manager@example.test', '+967733301002', ['platform_admin']);
        [, $agentHeaders] = $this->user('gm-support-agent@example.test', '+967733301003', ['support_agent']);
        [, $regularHeaders] = $this->user('gm-regular@example.test', '+967733301004');

        foreach ([$managerHeaders, $agentHeaders, $regularHeaders] as $headers) {
            $this->withHeaders($headers)->getJson('/api/admin/workspace/general-manager/insights')->assertForbidden();
            $this->withHeaders($headers)->getJson('/api/admin/workspace/general-manager/place-search?q=صنعاء')->assertForbidden();
            $this->withHeaders($headers)->getJson('/api/admin/workspace/general-manager/market')->assertForbidden();
            $this->withHeaders($headers)->getJson('/api/admin/workspace/general-manager/activity')->assertForbidden();
        }
    }

    public function test_existing_support_dashboards_keep_their_roles(): void
    {
        [, $managerHeaders] = $this->user('gm-manager-regression@example.test', '+967733301005', ['platform_admin']);
        [, $agentHeaders] = $this->user('gm-agent-regression@example.test', '+967733301006', ['support_agent']);

        $this->withHeaders($managerHeaders)
            ->getJson('/api/admin/workspace/dashboard')
            ->assertOk()
            ->assertJsonPath('data.mode', 'manager');

        $this->withHeaders($agentHeaders)
            ->getJson('/api/admin/workspace/dashboard')
            ->assertOk()
            ->assertJsonPath('data.mode', 'agent');
    }

    private function province(string $code, string $name): int
    {
        return (int) (DB::table('governorates')->where('code', $code)->value('id')
            ?? DB::table('governorates')->insertGetId(['code' => $code, 'name_ar' => $name, 'is_active' => true]));
    }

    private function listing(User $advertiser, string $purpose, array $coordinates, ?int $province = null): Property
    {
        $property = Property::query()->create([
            'user_id' => $advertiser->id, 'title' => 'عقار للتقرير التنفيذي', 'type' => 'house',
            'purpose' => $purpose, 'price' => 10000, 'currency' => 'YER',
            'latitude' => $coordinates[0], 'longitude' => $coordinates[1], 'status' => 'published',
            'review_status' => 'approved', 'published_at' => now(),
        ]);
        if ($province !== null) {
            SupportTask::query()->create([
                'source_type' => 'listing_review', 'source_id' => $property->id,
                'subject' => $property->title, 'status' => 'completed', 'priority' => 'normal',
                'governorate_id' => $province, 'completed_at' => now(), 'last_activity_at' => now(),
            ]);
        }

        return $property;
    }

    private function user(string $email, string $phone, array $roles = []): array
    {
        $user = User::query()->create([
            'name' => 'UAT General Manager Test',
            'email' => $email,
            'phone' => $phone,
            'phone_verified_at' => now(),
            'account_status' => User::STATUS_ACTIVE,
            'password' => Hash::make('StrongPass123!'),
        ]);

        $ids = [];
        foreach (array_unique(array_merge(['registered_user'], $roles)) as $key) {
            $role = Role::query()->where('key', $key)->firstOrFail();
            $ids[$role->id] = ['assigned_by_user_id' => null, 'created_at' => now()];
        }
        $user->roles()->sync($ids);

        $plain = 'gm_' . substr(hash('sha512', $email), 0, 80);
        $user->apiTokens()->create([
            'name' => 'general-manager-insights-test',
            'token_hash' => hash('sha256', $plain),
            'token_prefix' => substr($plain, 0, 12),
            'expires_at' => now()->addHour(),
        ]);

        return [$user->fresh(), [
            'Authorization' => 'Bearer ' . $plain,
            'Accept' => 'application/json',
        ]];
    }
}
