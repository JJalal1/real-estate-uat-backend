<?php

namespace Tests\Postgres;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class UatDuesWakePostgresTest extends TestCase
{
    public function test_wake_only_for_due_work_and_retry_until_laravel_records_delivery(): void
    {
        $this->assertSame('pgsql', DB::getDriverName());
        $this->assertSame('testing', app()->environment());
        $this->assertSame('real_estate_audit', DB::connection()->getDatabaseName());
        $source = file_get_contents(dirname(__DIR__, 3).'/scripts/configure_frankfurt_dues_reminders.sql');
        $this->assertSame(1, preg_match('/\\$wake\\$(.*?)\\$wake\\$/s', $source, $matches));
        $this->assertStringContainsString("SET LOCAL http.curlopt_timeout_ms TO '55000';", $matches[1]);
        $this->assertStringContainsString('SET LOCAL search_path TO pg_catalog, aqer_dues_wake, pg_temp;', $matches[1]);
        $this->assertSame(1, preg_match('/SELECT \(aqer_dues_wake\.http_get[^;]+;/s', $matches[1], $statement));
        $sql = str_replace(['aqer_dues_wake.http_get(', 'public.property_platform_receivables', 'public.property_payments'],
            ['pg_temp.record_wake(', 'pg_temp.dues', 'pg_temp.payments'], $statement[0], $replacements);
        $this->assertSame(3, $replacements);

        DB::beginTransaction();
        try {
            DB::unprepared(<<<'SQL'
                CREATE TEMP TABLE dues (status text, amount_paid numeric, amount_total numeric,
                    due_at timestamptz, last_reminded_at timestamptz,
                    debtor_role text, deal_financial_term_id bigint);
                CREATE TEMP TABLE payments (deal_financial_term_id bigint, mode text, status text);
                CREATE TEMP TABLE observed_wakes (url text);
                CREATE TYPE pg_temp.response AS (status integer);
                CREATE FUNCTION pg_temp.record_wake(url text) RETURNS pg_temp.response
                LANGUAGE sql VOLATILE AS $function$
                    INSERT INTO pg_temp.observed_wakes VALUES (url) RETURNING ROW(200)::pg_temp.response
                $function$;
                SQL);
            $this->assertCount(0, DB::select($sql));
            DB::unprepared(<<<'SQL'
                INSERT INTO pg_temp.dues VALUES
                    ('paid', 100, 100, now() - interval '1 day', NULL, 'broker', 1),
                    ('open', 100, 100, now() - interval '1 day', NULL, NULL, 2),
                    ('open', 0, 100, now() + interval '1 second', NULL, 'broker', 3),
                    ('open', 0, 100, now(), now() - interval '23 hours 59 minutes 59 seconds', 'broker', 4),
                    ('overdue', 0, 100, now(), NULL, 'buyer', 5),
                    ('open', 0, 100, now(), NULL, 'renter', 6),
                    ('under_review', 0, 100, now(), now() - interval '24 hours', 'broker', 7),
                    ('disputed', 1, 100, now(), NULL, 'broker', 8),
                    ('open', 0, 100, now(), NULL, 'broker', 9),
                    ('overdue', 0, 100, now(), NULL, NULL, 10);
                INSERT INTO pg_temp.payments VALUES
                    (9, 'platform_receivable', 'under_review'),
                    (10, 'platform_receivable', 'proof_submitted');
                SQL);
            $this->assertCount(0, DB::select($sql));
            DB::unprepared(<<<'SQL'
                INSERT INTO pg_temp.dues VALUES
                    ('overdue', 2, 100, now(), NULL, NULL, 11);
                SQL);
            $this->assertCount(1, DB::select($sql));
            $this->assertCount(1, DB::select($sql)); // First request failed, no delivery yet.
            DB::update('UPDATE pg_temp.dues SET last_reminded_at = CURRENT_TIMESTAMP');
            $this->assertCount(0, DB::select($sql));
            $wakes = DB::select('SELECT * FROM pg_temp.observed_wakes');
            $this->assertCount(2, $wakes);
            $this->assertSame('https://real-estate-uat-api-frankfurt.onrender.com/up', $wakes[0]->url);
        } finally {
            DB::rollBack();
        }
    }
}
