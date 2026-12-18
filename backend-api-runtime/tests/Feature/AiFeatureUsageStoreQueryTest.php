<?php

namespace Tests\Feature;

use App\Services\AiFeatureUsageStore;
use Illuminate\Database\PostgresConnection;
use Illuminate\Support\Facades\DB;
use Mockery;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class AiFeatureUsageStoreQueryTest extends TestCase
{
    #[TestWith([false])]
    #[TestWith([true])]
    public function test_scoped_update_has_no_ctid_or_read_limit_and_keeps_the_read_transaction(bool $renew): void
    {
        $scope = str_repeat('a', 64);
        $transaction = false;
        $expires = $renew ? now('UTC')->addDay() : null;
        $connection = Mockery::mock(PostgresConnection::class)->makePartial();
        $connection->__construct(
            static fn () => throw new \LogicException('No SQL connection is permitted in this compiler regression.'),
            'synthetic_compiler', '', [],
        );
        DB::shouldReceive('table')->with('ai_feature_usage')->andReturnUsing(fn () => $connection->table('ai_feature_usage'));
        DB::shouldReceive('transaction')->once()->with(Mockery::type(\Closure::class), 3)
            ->andReturnUsing(function ($action) use (&$transaction) {
                $transaction = true;
                try {
                    return $action();
                } finally {
                    $transaction = false;
                }
            });
        if ($renew) $connection->shouldReceive('affectingStatement')->once()->andReturn(0);
        $connection->shouldReceive('select')->once()->andReturnUsing(function ($sql, $bindings) use ($scope, &$transaction) {
            $this->assertTrue($transaction);
            $this->assertSame('select "operations" from "ai_feature_usage" where "scope_key" = ? limit 1 for update', $sql);
            $this->assertSame([$scope], $bindings);
            return [(object) ['operations' => '[]']];
        });
        $connection->shouldReceive('update')->once()->andReturnUsing(function ($sql, $bindings) use ($scope, $renew, &$transaction) {
            $this->assertTrue($transaction);
            $this->assertStringNotContainsString('ctid', $sql);
            $this->assertStringNotContainsString('limit', $sql);
            $this->assertStringNotContainsString('for update', $sql);
            $this->assertSame($renew
                ? 'update "ai_feature_usage" set "operations" = ?, "expires_at" = ? where "scope_key" = ?'
                : 'update "ai_feature_usage" set "operations" = ? where "scope_key" = ?', $sql);
            $this->assertSame($scope, $bindings[array_key_last($bindings)]);
            $this->assertSame('{"synthetic":"complete"}', $bindings[0]);
            return 1;
        });
        $this->assertTrue(app(AiFeatureUsageStore::class)->change($scope,
            function (array $operations) use (&$transaction): array {
                $this->assertTrue($transaction);
                $this->assertSame([], $operations);
                return ['synthetic' => 'complete'];
            }, $expires));
        $this->assertFalse($transaction);
    }
}
