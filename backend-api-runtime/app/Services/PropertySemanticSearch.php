<?php

namespace App\Services;

use App\Models\Property;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;

class PropertySemanticSearch
{
    private const LIMIT = 12;
    private const PORTABLE_CANDIDATES = 500;

    public function __construct(
        private readonly PropertyDiscoveryFilterService $filters,
        private readonly PropertySemanticIndex $index,
        private readonly GeminiClient $gemini,
        private readonly AiProviderAccess $access,
    ) {}

    public function search(string $text, array $filters, string $mode, array $excluded): array
    {
        $this->filters->validateGeometry($filters);
        $base = $this->filters->publicQuery()->whereIntegerNotInRaw('properties.id', $excluded);
        $this->filters->apply($base, $filters);
        $this->filters->applyGeometry($base, $filters);

        $rows = [];
        if ($mode !== 'semantic') {
            $exact = clone $base;
            $this->filters->apply($exact, ['search' => $text]);
            $this->filters->applySearchOrdering($exact, ['search' => $text], 'latest');
            foreach ($exact->with('images')->orderByDesc('properties.id')->limit(self::LIMIT)->get() as $property) {
                $rows[] = [$property, 'lexical'];
                $excluded[] = $property->id;
            }
        }

        $limited = false;
        $provider = 'not_requested';
        if ($mode !== 'lexical' && count($rows) < self::LIMIT) {
            $safe = AiInputPrivacy::publicText($text, 240);
            if ($safe === '') return ['rows' => $rows, 'vector_status' => 'unavailable', 'limited' => false];
            $useVector = config('ai_semantic.driver') === 'pgvector' && DB::getDriverName() === 'pgsql';
            try {
                $query = (clone $base)->whereIntegerNotInRaw('properties.id', $excluded)
                    ->join('property_search_embeddings as stored', 'stored.property_id', '=', 'properties.id')
                    ->joinSub($this->access->listingIndexGrants(), 'grant', 'grant.user_id', '=', 'properties.user_id')
                    ->where('stored.model', GeminiClient::EMBEDDING_MODEL)->whereNotNull('stored.embedding')
                    ->whereColumn('stored.consent_decision_id', 'grant.id')
                    ->select('properties.*', 'stored.fingerprint as semantic_fingerprint', 'grant.id as semantic_consent_id');
                if ((clone $query)->exists()) {
                    if ($useVector && ! DB::table('pg_extension')->where('extname', 'vector')->exists()) {
                        $this->gemini->unavailable();
                    }
                    $vector = $this->gemini->embed($safe, true);
                    [$ranked, $limited] = $this->rank($query, $vector, self::LIMIT - count($rows), $useVector);
                    foreach ($ranked as $property) $rows[] = [$property, 'semantic'];
                    $provider = 'ready';
                } else {
                    $provider = 'empty';
                }
            } catch (AiFeatureQuotaException $error) {
                if ($mode === 'semantic') throw $error;
                $notice = $error->getResponse()->getData(true);
                return ['rows' => $rows, 'vector_status' => 'unavailable', 'limited' => false,
                    'ai_notice' => array_intersect_key($notice, array_flip(['code', 'message', 'feature', 'resets_at']))];
            } catch (HttpResponseException $error) {
                // Suggestion panels keep their existing lexical results and need the normal consent/Retry-After contract.
                if ($mode === 'semantic' && in_array($error->getResponse()->getStatusCode(), [428, 429], true)) throw $error;
                $provider = 'unavailable';
            } catch (QueryException) {
                $provider = 'unavailable';
            }
        }

        return ['rows' => $rows, 'vector_status' => $provider, 'limited' => $limited];
    }

    private function fresh(Property $property): bool
    {
        return $property->semantic_fingerprint === $this->index->fingerprint($this->index->text($property),
            (int) $property->semantic_consent_id);
    }

    private function rank(Builder $query, array $vector, int $limit, bool $useVector): array
    {
        $min = (float) config('ai_semantic.min_similarity');
        if ($useVector) {
            $distance = '(stored.embedding::vector(768) <=> cast(? as vector(768)))';
            $values = json_encode($vector, JSON_THROW_ON_ERROR);
            $items = $query->with('images')->whereRaw($distance.' <= ?', [$values, 1 - $min])
                ->orderByRaw($distance.' ASC', [$values])->orderByDesc('properties.id')->limit($limit * 3)->get();
            return [$items->filter(fn (Property $p) => $this->fresh($p))->take($limit)->values()->all(), false];
        }

        $scored = [];
        $count = 0;
        foreach ((clone $query)->addSelect('stored.embedding as semantic_vector')->orderByDesc('properties.id')
            ->limit(self::PORTABLE_CANDIDATES + 1)->cursor() as $candidate) {
            if (++$count > self::PORTABLE_CANDIDATES) break;
            if (! $this->fresh($candidate)) continue;
            $values = json_decode($candidate->semantic_vector, true);
            if (! is_array($values) || count($values) !== count($vector)) continue;
            $score = 0.0; // Both vectors are normalized at intake.
            foreach ($vector as $key => $value) $score += $value * $values[$key];
            if ($score >= $min) $scored[$candidate->id] = $score;
        }
        arsort($scored);
        $ids = array_slice(array_keys($scored), 0, $limit);
        // Reapply hard filters and visibility after scoring and skip changed text.
        $models = $query->with('images')->whereIntegerInRaw('properties.id', $ids)->get()
            ->filter(fn (Property $property) => $this->fresh($property))->keyBy('id');
        return [collect($ids)->map(fn ($id) => $models->get($id))->filter()->values()->all(), $count > self::PORTABLE_CANDIDATES];
    }
}
