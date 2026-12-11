<?php

namespace App\Services;

use App\Models\CloudTaskEvent;
use App\Models\Property;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PropertySemanticIndex
{
    public const REFRESH = 'semantic.property.refresh';
    public const VISIBILITY = 'semantic.visibility.reconcile';
    private const VERSION = 'public-ar-v1';

    public function __construct(
        private readonly GeminiClient $gemini,
        private readonly CloudEventOutbox $events,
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

    public function fingerprint(string $text): string
    {
        return hash('sha256', self::VERSION."\n".GeminiClient::EMBEDDING_MODEL."\n".$text);
    }

    public function queue(int $propertyId, bool $retry = false): bool
    {
        if (! config('ai_semantic.enabled')) return false;

        return DB::transaction(function () use ($propertyId, $retry): bool {
            if (! Property::withoutGlobalScopes()->lockForUpdate()->find($propertyId, ['id'])) return false;
            $listing = Property::query()->publiclyVisible()->find($propertyId, ['id', 'title', 'description']);
            $document = $listing ? $this->text($listing) : '';
            $row = DB::table('property_search_embeddings')->where('property_id', $propertyId);
            if ($document === '') {
                $row->delete();
                return false;
            }

            $fingerprint = $this->fingerprint($document);
            $existing = $row->first();
            if ($existing && $existing->fingerprint === $fingerprint
                && (! $retry || $existing->embedding !== null)) return false;

            $revision = (string) Str::uuid();
            DB::table('property_search_embeddings')->updateOrInsert(['property_id' => $propertyId], [
                'revision' => $revision, 'model' => GeminiClient::EMBEDDING_MODEL, 'fingerprint' => $fingerprint,
                'embedding' => null, 'updated_at' => now(),
            ]);
            $this->events->record(self::REFRESH, $revision, ['property_id' => $propertyId, 'revision' => $revision], immediate: false);

            return true;
        });
    }

    public function refresh(CloudTaskEvent $event): void
    {
        if (! config('ai_semantic.enabled')) return;
        $propertyId = (int) $event->payload['property_id'];
        $revision = $event->payload['revision'];
        $row = DB::table('property_search_embeddings')->where('property_id', $propertyId)->where('revision', $revision);
        $entry = $row->first();
        if (! $entry || $entry->embedding !== null) return;
        $listing = Property::query()->publiclyVisible()->find($propertyId, ['id', 'user_id', 'title', 'description']);
        $document = $listing ? $this->text($listing) : '';
        if ($document === '' || $entry->fingerprint !== $this->fingerprint($document)) {
            $this->queue($propertyId);
            return;
        }

        try {
            $vector = $this->gemini->forSubjects([(int) $listing->user_id],
                fn () => $this->gemini->embed($document, false));
        } catch (\Illuminate\Http\Exceptions\HttpResponseException $error) {
            if ($error->getResponse()->getStatusCode() !== 428 && $error->getResponse()->getData(true)['code'] !== 'ai_policy_unavailable') {
                throw $error;
            }
            $row->delete();
            return;
        }
        DB::transaction(function () use ($row, $propertyId, $entry, $vector): void {
            if (! Property::withoutGlobalScopes()->lockForUpdate()->find($propertyId, ['id'])) return;
            $latest = Property::query()->publiclyVisible()->find($propertyId, ['id', 'title', 'description']);
            if (! $latest || $this->fingerprint($this->text($latest)) !== $entry->fingerprint) {
                $this->queue($propertyId);
                return;
            }
            $row->whereNull('embedding')->update(['embedding' => json_encode($vector, JSON_THROW_ON_ERROR), 'updated_at' => now()]);
        });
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
