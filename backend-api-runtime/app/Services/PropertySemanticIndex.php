<?php

namespace App\Services;

use App\Models\CloudTaskEvent;
use App\Models\Property;
use Carbon\CarbonInterface;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PropertySemanticIndex
{
    public const REFRESH = 'semantic.property.refresh';
    public const VISIBILITY = 'semantic.visibility.reconcile';
    private const VERSION = 'public-ar-consent-v2';

    public function __construct(
        private readonly GeminiClient $gemini,
        private readonly CloudEventOutbox $events,
        private readonly AiProviderAccess $access,
    ) {}

    public function text(Property $property): string
    {
        // Use public descriptions only. Contact fields, address, price,
        // coordinates, attachments and ownership data are excluded.
        $parts = array_filter([
            AiInputPrivacy::publicText((string) $property->title, 180),
            AiInputPrivacy::publicText((string) $property->description, 850),
        ]);

        return implode("\n", $parts);
    }

    public function fingerprint(string $text, int $consentId): string
    {
        return hash('sha256', self::VERSION."\n".GeminiClient::EMBEDDING_MODEL."\n".$consentId."\n".$text);
    }

    private function candidate(int $propertyId): ?Property
    {
        return Property::query()->publiclyVisible()
            ->joinSub($this->access->listingIndexGrants(), 'grant', 'grant.user_id', '=', 'properties.user_id')
            ->select('properties.id', 'properties.user_id', 'properties.title', 'properties.description',
                'grant.id as semantic_consent_id')
            ->whereKey($propertyId)->first();
    }

    public function queue(int $propertyId, bool $retry = false): bool
    {
        if (! config('ai_semantic.enabled')) return false;

        return DB::transaction(function () use ($propertyId, $retry): bool {
            if (! $this->lockProperty($propertyId)) return false;
            $listing = $this->candidate($propertyId);
            $document = $listing ? $this->text($listing) : '';
            $row = DB::table('property_search_embeddings')->where('property_id', $propertyId);
            if ($document === '') {
                if ($row->delete()) $this->events->cancelFor(self::REFRESH, 'property_id', [$propertyId]);
                return false;
            }

            $consentId = (int) $listing->semantic_consent_id;
            $fingerprint = $this->fingerprint($document, $consentId);
            $existing = $row->first();
            if ($existing && (int) $existing->consent_decision_id === $consentId && $existing->fingerprint === $fingerprint
                && (! $retry || $existing->embedding !== null || $this->pending($existing->revision))) return false;

            $revision = (string) Str::uuid();
            if ($existing) $this->events->cancelFor(self::REFRESH, 'property_id', [$propertyId]);
            DB::table('property_search_embeddings')->updateOrInsert(['property_id' => $propertyId], [
                'revision' => $revision, 'model' => GeminiClient::EMBEDDING_MODEL, 'fingerprint' => $fingerprint,
                'consent_decision_id' => $consentId, 'embedding' => null, 'updated_at' => now(),
            ]);
            $this->events->record(self::REFRESH, $revision, ['property_id' => $propertyId, 'revision' => $revision], immediate: false);

            return true;
        });
    }

    private function pending(string $revision): bool
    {
        return CloudTaskEvent::query()->where('event_key', hash('sha256', self::REFRESH.':'.$revision))
            ->whereIn('state', ['pending', 'running'])->exists();
    }

    private function lockProperty(int $propertyId): bool
    {
        // Keep projection reads restricted. The existing base-table lock grant
        // and RLS apply to this ID-only lock without granting UPDATE on the view.
        $table = DB::getDriverName() === 'pgsql' ? 'public.properties' : 'properties';

        return DB::table($table)->where('id', $propertyId)->lockForUpdate()->first(['id']) !== null;
    }

    public function refresh(CloudTaskEvent $event): void
    {
        if (! config('ai_semantic.enabled')) return;
        $propertyId = (int) $event->payload['property_id'];
        $revision = $event->payload['revision'];
        $row = DB::table('property_search_embeddings')->where('property_id', $propertyId)->where('revision', $revision);
        $entry = $row->first();
        if (! $entry || $entry->embedding !== null) return;
        $listing = $this->candidate($propertyId);
        $document = $listing ? $this->text($listing) : '';
        if (! $this->hasCurrentSource($listing, $document, $entry)) {
            $this->queue($propertyId);
            return;
        }

        try {
            $vector = $this->gemini->forSubjects([(int) $listing->user_id],
                fn () => $this->gemini->embed($document, false));
        } catch (HttpResponseException $error) {
            $response = $error->getResponse();
            if ($response->getStatusCode() === 429) {
                throw new CloudEventRetryAfter(max(2, min(86400, (int) ($response->headers->get('Retry-After') ?: 60))));
            }
            if ($response->getStatusCode() !== 428 && ($response->getData(true)['code'] ?? null) !== 'ai_policy_unavailable') throw $error;
            $row->delete();
            return;
        }
        DB::transaction(function () use ($row, $propertyId, $entry, $vector): void {
            if (! $this->lockProperty($propertyId)) return;
            $latest = $this->candidate($propertyId);
            if (! $this->hasCurrentSource($latest, $latest ? $this->text($latest) : '', $entry)) {
                $this->queue($propertyId);
                return;
            }
            $row->whereNull('embedding')->update(['embedding' => json_encode($vector, JSON_THROW_ON_ERROR), 'updated_at' => now()]);
        });
    }

    private function hasCurrentSource(?Property $property, string $document, object $entry): bool
    {
        return $property && $document !== '' && (int) $property->semantic_consent_id === (int) $entry->consent_decision_id
            && $entry->fingerprint === $this->fingerprint($document, (int) $property->semantic_consent_id);
    }

    public function cancelProperty(int $propertyId): void
    {
        $this->events->cancelFor(self::REFRESH, 'property_id', [$propertyId]);
        $this->events->cancelFor(self::VISIBILITY, 'property_id', [$propertyId]);
    }

    public function queueOwner(int $userId, int $after = 0, ?CarbonInterface $due = null): void
    {
        if (! config('ai_semantic.enabled')) return;
        $this->events->record(self::VISIBILITY, (string) Str::uuid(),
            ['user_id' => $userId, 'after_property_id' => $after], $due, immediate: false);
    }

    public function forgetOwner(int $userId): void
    {
        $this->events->cancelFor(self::VISIBILITY, 'user_id', [$userId]);
        DB::table('properties')->where('user_id', $userId)->select('id')->chunkById(100, function ($rows): void {
            $ids = $rows->pluck('id')->all();
            DB::table('property_search_embeddings')->whereIn('property_id', $ids)->delete();
            $this->events->cancelFor(self::REFRESH, 'property_id', $ids);
            $this->events->cancelFor(self::VISIBILITY, 'property_id', $ids);
        });
    }

    public function queueVisibility(int $id, CarbonInterface $due): void
    {
        if (! config('ai_semantic.enabled')) return;
        $this->events->record(self::VISIBILITY, (string) Str::uuid(), ['property_id' => $id], $due, immediate: false);
    }

    public function reconcileVisibility(CloudTaskEvent $event): void
    {
        if (! config('ai_semantic.enabled')) return;
        if (isset($event->payload['property_id'])) {
            $this->queue((int) $event->payload['property_id']);
            return;
        }
        $owner = (int) $event->payload['user_id'];
        $after = (int) $event->payload['after_property_id'];
        $ids = Property::withoutGlobalScopes()->where('user_id', $owner)->where('id', '>', $after)
            ->orderBy('id')->limit(100)->pluck('id');
        foreach ($ids as $id) $this->queue((int) $id);
        if ($ids->count() === 100) $this->queueOwner($owner, (int) $ids->last());
    }
}
