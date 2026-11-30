<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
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

        foreach ([$city, $outer] as $unlinked) {
            $this->assertNull($unlinked->geo_cell_id);
            $this->assertDatabaseMissing('support_tasks', ['source_type' => 'listing_review', 'source_id' => $unlinked->id]);
        }

        $base = '/api/admin/workspace/general-manager';
        $response = $this->withHeaders($headers)->getJson("$base/market")
            ->assertOk()->assertJsonPath('data.published_properties', 4)
            ->assertJsonPath('data.published_sale', 3)->assertJsonPath('data.published_rent', 1)
            ->assertJsonPath('data.by_type.0.total', 4);
        $rows = collect($response->json('data.by_governorate'));
        $this->assertSame(4, $rows->sum('total'));
        $this->assertSame(1, $rows->where('name', 'صنعاء')->count());
        $this->assertSame(['id' => $sanaa, 'name' => 'صنعاء', 'total' => 3, 'sale' => 2, 'rent' => 1], $rows->firstWhere('id', $sanaa));
        $this->assertSame(1, $rows->firstWhere('id', null)['total']);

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
    }

    public function test_executive_activity_is_grounded_in_the_audit_log(): void
    {
        [$actor, $headers] = $this->user('gm-audit@example.test', '+967733301025', ['super_admin']);
        $audit = app(AuditLogService::class);
        $audit->record($actor, 'support_team.delegation_updated', metadata: ['manager' => true], targetUserId: $actor->id);
        $audit->record($actor, 'finance.payment_reviewed', metadata: ['status' => 'rejected']);
        $payment = $audit->record($actor, 'finance.payment_reviewed', metadata: ['status' => 'confirmed']);

        $this->withHeaders($headers)->getJson('/api/admin/workspace/general-manager/activity')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $payment->id)
            ->assertJsonPath('data.0.day_in_yemen', now('Asia/Aden')->format('Y-m-d H:i'))
            ->assertJsonMissingPath('data.0.manager_appointed');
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
