<?php

use App\Services\CloudAssetStorageService;
use App\Services\SupportCaseService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

Schedule::command('infrastructure:sync')->everySixHours()->withoutOverlapping(15)
    ->when(fn () => (bool) config('infrastructure.sync_enabled',false));

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('support:escalate-overdue', function (SupportCaseService $support, \App\Services\SupportReportGroups $reports) {
    $count=$support->escalateOverdue();
    $this->info("Escalated {$count} overdue support case(s).");
    $this->info('Flagged '.$reports->flagOverdue().' overdue report review task(s).');
})->purpose('Escalate overdue support cases and prioritize overdue report reviews.');


Artisan::command('uat:video-storage-probe', function (CloudAssetStorageService $storage): int {
    if (! app()->environment('staging') || ! $storage->cloudEnabled()) {
        $this->error('Private media probe requires the Cloud UAT environment.');
        return 1;
    }
    try {
        $storage->probePrivateVideoStorage();
        $this->info('Private UAT video storage canary passed: streamed upload, exact range and full download.');
        return 0;
    } catch (\Throwable) {
        // Do not echo storage URLs, response bodies or provider credentials.
        $this->error('Private UAT video storage canary failed.');
        return 1;
    }
})->purpose('Probe private Supabase Storage video protocol using disposable synthetic bytes.');

Artisan::command('uat:cloud-check {--skip-storage-probe}', function (): int {
    return $this->call('cloud:check', [
        '--skip-storage-probe' => $this->option('skip-storage-probe'),
    ]);
})->purpose('Verify Cloud UAT environment without printing secrets.');

Artisan::command('cloud:check {--production} {--skip-storage-probe}', function (CloudAssetStorageService $storage): int {
    $production = $this->option('production');
    $expectedEnv = $production ? 'production' : 'staging';
    $environment = $production ? 'Cloud Run production' : 'Cloud UAT';
    $errors = [];

    if (! app()->environment($expectedEnv)) {
        $errors[] = "APP_ENV must be {$expectedEnv} for {$environment}.";
    }
    if ($production && config('app.debug')) {
        $errors[] = 'APP_DEBUG must be false for production.';
    }

    $appUrl = rtrim((string) config('app.url'), '/');
    if (! str_starts_with($appUrl, 'https://') || str_contains($appUrl, 'localhost') || str_contains($appUrl, '127.0.0.1')) {
        $errors[] = 'APP_URL must be the deployed HTTPS service URL.';
    }

    if (config('database.default') !== 'pgsql') {
        $errors[] = 'DB_CONNECTION must resolve to pgsql.';
    }

    if (trim((string) config('app.key')) === '') {
        $errors[] = 'APP_KEY is missing.';
    }

    if (! (bool) config('services.supabase_storage.enabled', false)) {
        $errors[] = $production ? 'ASSET_STORAGE_ENABLED must be true.' : 'UAT_CLOUD_STORAGE_ENABLED must be true.';
    }
    $provider = config('services.uat_storage_provider');
    if ($production && $provider !== 'gcs') {
        $errors[] = 'ASSET_STORAGE_PROVIDER must be gcs for this Cloud Run deployment.';
    }
    $storageName = $provider === 'gcs' ? 'Google Cloud Storage' : 'Supabase Storage';
    if ($provider === 'gcs') {
        if (! preg_match('/^[a-z0-9][a-z0-9._-]{1,220}[a-z0-9]$/D', (string) config('services.google_cloud_storage.bucket'))) {
            $errors[] = 'GCS_BUCKET must be a valid Cloud Storage bucket name.';
        }
    } elseif ($provider === 'supabase' && ! $production) {
        if (trim((string) config('services.supabase_storage.url')) === '') {
            $errors[] = 'SUPABASE_URL is missing.';
        }
        if (trim((string) config('services.supabase_storage.server_key')) === '') {
            $errors[] = 'SUPABASE_STORAGE_SERVER_KEY is missing.';
        }
        if (trim((string) config('services.supabase_storage.bucket')) === '') {
            $errors[] = 'SUPABASE_STORAGE_BUCKET is missing.';
        }
    } elseif (! $production) {
        $errors[] = 'UAT_STORAGE_PROVIDER must be supabase or gcs.';
    }

    $otp = (array) config('services.whatsapp.uat_test_otp', []);
    if ($production && ($otp['enabled'] ?? false)) {
        $errors[] = 'UAT_TEST_OTP_ENABLED must be false for production.';
    } elseif ((bool) ($otp['enabled'] ?? false)) {
        if (! preg_match('/^\d{6}$/', (string) ($otp['code'] ?? ''))) {
            $errors[] = 'UAT_TEST_OTP_CODE must contain exactly 6 digits while UAT test OTP is enabled.';
        }
        if (count((array) ($otp['phone_numbers'] ?? [])) === 0) {
            $errors[] = 'UAT_TEST_PHONE_NUMBERS is empty while UAT test OTP is enabled.';
        }
    }

    if ($errors === []) {
        try {
            DB::select('select 1');
            $extension = DB::selectOne(
                "select n.nspname as schema_name from pg_extension e join pg_namespace n on n.oid = e.extnamespace where e.extname = 'postgis' limit 1"
            );
            $schema = trim((string) ($extension->schema_name ?? ''));

            if ($schema === '') {
                $errors[] = 'PostGIS is not enabled in the configured database.';
            } else {
                $searchPath = array_values(array_filter(array_map(
                    static fn (string $value): string => trim($value, " \t\n\r\0\x0B\""),
                    explode(',', (string) config('database.connections.pgsql.search_path', 'public'))
                )));
                if (! in_array($schema, $searchPath, true)) {
                    $errors[] = 'DB_SEARCH_PATH does not include the PostGIS schema.';
                }
            }
        } catch (\Throwable) {
            $errors[] = 'PostgreSQL connection or PostGIS verification failed.';
        }
    }

    if ($errors === [] && ! $this->option('skip-storage-probe')) {
        try {
            $storage->probe();
        } catch (\Throwable) {
            $errors[] = "{$storageName} connectivity check failed.";
        }
    }

    if ($errors !== []) {
        foreach ($errors as $error) {
            $this->error($error);
        }
        return 1;
    }

    $storageResult = $this->option('skip-storage-probe')
        ? "{$storageName} configuration is ready; remote Storage was not probed."
        : "{$storageName} connectivity check passed.";
    $this->info("{$environment} check passed: HTTPS and PostgreSQL/PostGIS verified. {$storageResult}");
    return 0;
})->purpose('Verify the selected cloud runtime environment without printing secrets.');

Artisan::command('uat:doha-capacity', function (CloudAssetStorageService $storage): int {
    if (! app()->environment('staging') || getenv('CLOUD_RUN_JOB') !== 'aqer-doha-bootstrap'
        || getenv('AQER_DOHA_CAPACITY') !== 'true'
        || config('database.default') !== 'pgsql'
        || config('database.connections.pgsql.database') !== 'aqer_capacity'
        || ! str_starts_with((string) config('database.connections.pgsql.host'), '/cloudsql/')
        || config('database.connections.pgsql.url') || ! $storage->cloudEnabled()
        || config('services.uat_storage_provider') !== 'gcs') {
        $this->error('The disposable Doha job is required.');
        return 1;
    }

    DB::unprepared(<<<'SQL'
DO $$
BEGIN
    IF NOT EXISTS (SELECT FROM pg_roles WHERE rolname = 'anon') THEN
        CREATE ROLE anon NOLOGIN;
    END IF;
    IF NOT EXISTS (SELECT FROM pg_roles WHERE rolname = 'authenticated') THEN
        CREATE ROLE authenticated NOLOGIN;
    END IF;
END $$;
SQL);
    if ($this->call('migrate', ['--force' => true]) !== 0 || $this->call('uat:cloud-check') !== 0
        || $this->call('uat:video-storage-probe') !== 0) {
        return 1;
    }

    $facts = app(\Database\Seeders\DohaCapacityFixture::class)->seed();
    $this->info("Prepared {$facts['properties']} synthetic listings and verified Google Cloud Storage.");
    return 0;
})->purpose('Prepare an isolated, synthetic Google Cloud load-test fixture.');

Schedule::command('support:escalate-overdue')->hourly();
Schedule::command('moderation:reconcile-enforcement')->everyFiveMinutes()
    ->when(fn () => !config('cloud_events.worker_only') && !config('listing_video.worker_only'))->withoutOverlapping();
Schedule::command('listings:expire-drafts')->hourly()->withoutOverlapping();
Schedule::command('privacy:purge-erased')->everyFiveMinutes()
    ->when(fn () => config('privacy_retention.cleanup_enabled'))->withoutOverlapping();

Artisan::command('cloud-events:flush {--limit=25}', function (\App\Services\CloudEventOutbox $outbox): void {
    $this->info('Cloud events reconciled: '.$outbox->flush(max(1,min(250,(int)$this->option('limit')))));
});
Artisan::command('cloud-events:retry {id}', function (\App\Services\CloudEventOutbox $outbox): int {
    $id = (string) $this->argument('id');
    if (!\Illuminate\Support\Str::isUuid($id) || !$outbox->retry($id)) return 1;
    $this->info('Cloud event marked for retry.');
    return 0;
});
Artisan::command('listings:reconcile-videos {--limit=100}', function (\App\Services\ListingVideoIntake $videos): void {
    $this->info('Listing video pointers inspected: '.$videos->reconcile(max(1, min(250, (int) $this->option('limit')))));
});
Schedule::command('listings:reconcile-videos')->hourly()
    ->when(fn () => config('cloud_events.dispatch') && app(\App\Services\CloudTaskTransport::class)->hasSigningKey(true))
    ->withoutOverlapping();
Schedule::command('cloud-events:flush')->hourly()->when(fn () => config('cloud_events.dispatch'))->withoutOverlapping();
Artisan::command('push:reconcile', function (\App\Services\CloudEventOutbox $outbox): void {
    $outbox->flush(25,'push.deliver');
});
Schedule::command('push:reconcile')->everyFiveMinutes()
    ->when(fn () => config('cloud_events.dispatch') && config('cloud_events.push'))->withoutOverlapping();
Artisan::command('uat:ai-check', function (\App\Services\GeminiClient $client): int {
    if (! app()->environment('uat', 'staging')) { $this->error('AI connectivity probe is UAT-only.'); return 1; }
    if (! $client->available()) { $this->warn('Gemini server configuration is unavailable; manual workflows remain available.'); return 1; }
    try {
        $result = $client->object('Return the exact JSON probe value ok. No other output.', ['probe' => 'connection'],
            ['type' => 'object', 'properties' => ['probe' => ['type' => 'string', 'enum' => ['ok']]], 'required' => ['probe']]);
        if (($result['probe'] ?? null) !== 'ok') { $this->warn('Gemini connectivity probe did not match.'); return 1; }
        $this->info('Gemini UAT connection probe passed; key remains server-only.');
        return 0;
    } catch (\Throwable) { $this->warn('Gemini UAT connection probe unavailable ('.$client->probeFailure().'); manual workflows remain available.'); return 1; }
})->purpose('Check Gemini from UAT without logging keys, prompts, or provider error details.');


\Illuminate\Support\Facades\Artisan::command('broker:refresh-availability', function (): void {
    app(\App\Services\BrokerAvailabilityService::class)->requestSweep(500);
    $this->info('Availability reminders refreshed.');
});
\Illuminate\Support\Facades\Schedule::command('broker:refresh-availability')->hourly()->withoutOverlapping();

\Illuminate\Support\Facades\Artisan::command('broker:process-followups', function (): void {
    $sent=app(\App\Services\BrokerCustomerFollowupService::class)->sweep(500);
    $this->info("Private customer reminders: {$sent}.");
});
\Illuminate\Support\Facades\Schedule::command('broker:process-followups')->everyMinute()->withoutOverlapping();

Artisan::command('broker:remind-pending-deal-prices', function (): void {
    $sent = app(\App\Services\BrokerDealService::class)->remindSupportOfPendingPrices(500);
    $this->info("Pending deal confirmations reminded: {$sent}.");
});
Schedule::command('broker:remind-pending-deal-prices')->everyMinute()->withoutOverlapping();
Artisan::command('finance:remind-outstanding', function (): void {
    app(\App\Services\DeadlineReminderService::class)->receivables();
});
Schedule::command('finance:remind-outstanding')->everyMinute()->withoutOverlapping();

Artisan::command('uat:signed-tus-storage-probe', function (CloudAssetStorageService $storage): int {
    if (! app()->environment('staging') || ! $storage->cloudEnabled()) {
        $this->error('This test requires private UAT storage.');
        return 1;
    }
    try {
        $storage->probePrivateSignedTusStorage();
        $this->info('Private UAT signed TUS canary passed: rejected forged token, resumed verified bytes and cleanup.');
        return 0;
    } catch (\Throwable $error) {
        report($error);
        $this->error('Private UAT signed TUS canary did not pass; inspect protected application logs.');
        return 1;
    }
})->purpose('Opt-in signed TUS test; synthetic private bytes only.');

Artisan::command('aqer:ai-prune-feature-usage', function (\App\Services\AiFeatureUsageStore $usage): void {
    $this->info((string) $usage->prune());
})->purpose('Remove one batch of expired AI feature usage scopes');

Artisan::command('aqer:semantic:queue {--after=0} {--limit=100} {--retry}', function (\App\Services\PropertySemanticIndex $index): int {
    if (! config('ai_semantic.enabled')) return 1;
    $after = max(0, (int) $this->option('after'));
    $limit = max(1, min(500, (int) $this->option('limit')));
    $public = \App\Models\Property::query()->publiclyVisible()->select('properties.id');
    $ids = \App\Models\Property::withoutGlobalScopes()->where('id', '>', $after)
        ->where(fn ($query) => $query->whereIn('id', $public)->orWhereIn(
            'id', \Illuminate\Support\Facades\DB::table('property_search_embeddings')->select('property_id'),
        ))->orderBy('id')->limit($limit)->pluck('id');
    $count = $ids->filter(fn ($id) => $index->queue((int) $id, (bool) $this->option('retry')))->count();
    $this->info(json_encode(['queued' => $count, 'scanned' => $ids->count(), 'next_after' => $ids->last()]));

    return 0;
})->purpose('Queue one bounded batch of public listing embeddings or purge ineligible entries.');
