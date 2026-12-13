<?php

namespace App\Services\ContentModeration;

use App\Models\ContentModerationCatalog;
use App\Models\ContentModerationRule;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** One revision probe per inspection, never one query per dictionary entry. */
final class ModerationCatalog
{
    private const CACHE_KEY = 'aqer-content-moderation:catalog:v1';

    public function snapshot(): array
    {
        $revision = (int) ContentModerationCatalog::query()->whereKey(1)->value('revision');
        if ($revision < 1) throw new \RuntimeException('Moderation catalog is not installed.');
        $cached = Cache::get(self::CACHE_KEY);
        if (is_array($cached) && ($cached['revision'] ?? null) === $revision) return $cached;
        // Reader and writers lock the same singleton: a snapshot cannot contain a
        // new dictionary together with old policies, even across Cloud Run nodes.
        $snapshot = DB::transaction(function (): array {
            $catalog = ContentModerationCatalog::query()->whereKey(1)->sharedLock()->firstOrFail();
            return $this->readCatalog($catalog);
        });
        Cache::put(self::CACHE_KEY, $snapshot, max(1, (int) config('content_moderation.catalog_cache_seconds', 300)));
        return $snapshot;
    }

    /** The caller holds a lock on the catalog row. This never reads or writes cache. */
    public function readCatalog(ContentModerationCatalog $catalog): array
    {
        return [
            'revision' => $catalog->revision, 'surfaces' => $catalog->surfaces, 'policies' => $catalog->policies,
            'rules' => ContentModerationRule::query()->whereNull('archived_at')->where('enabled', true)->orderBy('id')->get()
                ->map(fn (ContentModerationRule $rule): array => [
                    'id' => $rule->key, 'kind' => $rule->kind, 'category' => $rule->category,
                    'pattern' => $rule->pattern, 'language' => $rule->language,
                    'surfaces' => $rule->surfaces, 'evasion' => $rule->evasion,
                ])->all(),
        ];
    }

    public function rulesFor(array $snapshot, string $surface): array
    {
        $rules = [];
        foreach ($snapshot['rules'] as $rule) {
            if ($rule['surfaces'] !== [] && !in_array($surface, $rule['surfaces'], true)) continue;
            $rules[] = $rule + ['action' => $rule['kind'] === 'exception' ? 'allow'
                : ($snapshot['policies'][$surface][$rule['category']] ?? 'review')];
        }
        return $rules;
    }

    public function invalidate(): void { Cache::forget(self::CACHE_KEY); }

    /** Validate the whole candidate, including global budgets and every surface. */
    public function validateCandidate(array $snapshot): void
    {
        if (count($snapshot['rules']) > ContentModerationEngine::MAX_RULES) throw new \InvalidArgumentException('Too many rules.');
        foreach (array_keys(CatalogDefaults::LABELS) as $surface) new ContentModerationEngine($this->rulesFor($snapshot, $surface));
    }
}
