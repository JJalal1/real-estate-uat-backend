<?php

namespace Tests\Unit;

use App\Services\FcmPushSender;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ApprovedAndroidBetaPushPolicyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance('env', 'production');
        config([
            'push.fcm.project_id' => 'aqer-yemen',
            'push.fcm.metadata_identity' => true,
            'push.fcm.android_package' => 'com.aqer.yemen.uat',
            'push.fcm.ios_bundle_id' => '',
            'push.fcm.allow_aqer_yemen_in_production' => true,
            'push.fcm.allow_android_beta_in_production' => false,
        ]);
        Http::preventStrayRequests();
        Http::fake();
    }

    public function test_exact_android_beta_requires_explicit_opt_in(): void
    {
        $this->assertRejected();
        config(['push.fcm.allow_android_beta_in_production' => true]);
        app(FcmPushSender::class)->validateConfiguration();
        Http::assertNothingSent();
    }

    public function test_beta_opt_in_does_not_replace_project_approval(): void
    {
        config(['push.fcm.allow_android_beta_in_production' => true,
            'push.fcm.allow_aqer_yemen_in_production' => false]);
        $this->assertRejected();
    }

    public function test_beta_opt_in_does_not_allow_another_project(): void
    {
        config(['push.fcm.allow_android_beta_in_production' => true,
            'push.fcm.project_id' => 'synthetic-other-project']);
        $this->assertRejected();
    }

    public function test_other_uat_android_packages_stay_rejected(): void
    {
        config(['push.fcm.allow_android_beta_in_production' => true]);
        foreach (['com.aqer.yemen.uat.offline', 'com.aqer.yemen.uat.doha',
            'com.aqer.yemen.uat.unapproved'] as $package) {
            config(['push.fcm.android_package' => $package]);
            $this->assertRejected();
        }
    }

    public function test_android_exception_does_not_enable_the_same_identity_for_ios(): void
    {
        config(['push.fcm.allow_android_beta_in_production' => true,
            'push.fcm.ios_bundle_id' => 'com.aqer.yemen.uat']);
        $this->assertFalse(app(FcmPushSender::class)->supportsIos());
        app(FcmPushSender::class)->validateConfiguration();
        Http::assertNothingSent();
    }

    public function test_android_beta_flag_does_not_change_valid_web_push_configuration(): void
    {
        config([
            'push.enabled' => true, 'background.registration' => true,
            'push.web.enabled' => true, 'push.web.origin' => 'https://aqariye.com',
            'push.web.app_id' => '1:982331876719:web:deadbeef',
            'push.web.api_key' => str_repeat('A', 39),
            'push.web.vapid_public_key' => str_repeat('A', 87),
        ]);
        $sender = app(FcmPushSender::class);
        $before = $sender->webConfiguration('https://aqariye.com');
        $this->assertNotNull($before);
        config(['push.fcm.allow_android_beta_in_production' => true]);
        $this->assertSame($before, $sender->webConfiguration('https://aqariye.com'));
        $this->assertNull($sender->webConfiguration('https://unapproved.example.test'));
        Http::assertNothingSent();
    }

    private function assertRejected(): void
    {
        try {
            app(FcmPushSender::class)->validateConfiguration();
            $this->fail('Unapproved production identity must fail closed');
        } catch (\RuntimeException $error) {
            $this->assertStringContainsString('forbidden in production', $error->getMessage());
        }
        Http::assertNothingSent();
    }
}
