<?php

namespace App\Services;

/** Request-local counters only. Never retain SQL, bindings, URLs or credentials. */
final class RequestPerformance
{
    public const ATTRIBUTE = 'aqer_request_performance';

    public int $queries = 0;
    public float $databaseMs = 0;
    public int $storageRequests = 0;
    public float $storageMs = 0;
    /** Only fixed query-family names and numeric aggregates are retained. */
    public array $queryGroups = [];

    public function __construct(private readonly bool $profileQueries = false) {}

    public function query(float $milliseconds, string $sql = ''): void
    {
        $this->queries++;
        $this->databaseMs += $milliseconds;
        if (! $this->profileQueries) return;

        $sql = strtolower($sql);
        $group = match (true) {
            str_contains($sql, '"cache_locks"') => 'cache_lock',
            str_contains($sql, '"cache"') => 'cache_entry',
            str_contains($sql, '"market_inventory_state"') => 'inventory_version',
            str_contains($sql, '"broker_deal_outcomes"') => 'broker_ranking',
            str_contains($sql, '"property_images"') => 'images',
            str_contains($sql, '"property_sai_terms"'), str_contains($sql, '"property_sai_attestations"') => 'sai',
            str_contains($sql, 'count(*) over ()') => 'page_window_count',
            str_contains($sql, '"properties"') && (str_contains($sql, 'translate(') || str_contains($sql, 'replace(')) =>
                str_starts_with($sql, 'select count(') ? 'text_count' : 'text_results',
            str_contains($sql, '"properties"') && str_contains($sql, '"spotlight_until" >') => 'spotlight',
            str_contains($sql, '"properties"') && str_contains($sql, '"purpose" =') => 'purpose_listings',
            str_contains($sql, '"properties"') && str_starts_with($sql, 'select count(') => 'listing_count',
            str_contains($sql, '"properties"') => 'listings',
            str_contains($sql, '"support_moderation_actions"') => 'moderation_count',
            str_contains($sql, '"users"') => 'users',
            default => 'other',
        };
        $current = $this->queryGroups[$group] ?? ['count' => 0, 'total_ms' => 0.0, 'max_ms' => 0.0];
        $this->queryGroups[$group] = [
            'count' => $current['count'] + 1,
            'total_ms' => round($current['total_ms'] + $milliseconds, 3),
            'max_ms' => round(max($current['max_ms'], $milliseconds), 3),
        ];
    }

    public function storage(float $seconds): void
    {
        $this->storageRequests++;
        $this->storageMs += $seconds * 1000;
    }
}
