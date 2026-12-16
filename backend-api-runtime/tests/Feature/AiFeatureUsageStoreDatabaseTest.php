<?php

namespace Tests\Feature;

use App\Services\AiFeatureUsageStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AiFeatureUsageStoreDatabaseTest extends TestCase
{
    use RefreshDatabase;

    public function test_persisted_ledger_transitions_and_cleanup_use_the_current_scope_only(): void
    {
        $this->travelTo(Carbon::parse('2026-12-16T21:00:00Z'));
        $store = app(AiFeatureUsageStore::class);
        $current = str_repeat('a', 64);
        $other = str_repeat('b', 64);
        $op = str_repeat('c', 64);
        $expires = now('UTC')->addDay();

        self::assertTrue($store->change($current, fn (array $rows) => $rows + [$op => ['fixture' => 'pending']], $expires));
        self::assertTrue($store->change($other, fn (array $rows) => $rows, now('UTC')->subSecond()));
        self::assertFalse($store->change($current, fn () => null));
        self::assertTrue($store->change($current, function (array $rows) use ($op): array {
            self::assertSame('pending', $rows[$op]['fixture']);
            return [$op => ['fixture' => 'completed']];
        }));
        self::assertSame(1, $store->prune());
        self::assertSame([$op => ['fixture' => 'completed']], json_decode(
            DB::table('ai_feature_usage')->where('scope_key', $current)->value('operations'), true, flags: JSON_THROW_ON_ERROR));
        $this->assertDatabaseMissing('ai_feature_usage', ['scope_key' => $other]);
    }
}
