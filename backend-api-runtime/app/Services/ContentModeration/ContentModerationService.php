<?php

namespace App\Services\ContentModeration;

use App\Models\ContentModerationEvent;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Explicit text surfaces only. Passwords, OTPs, tokens and technical payloads are never enumerated. */
final class ContentModerationService
{
    public const SURFACES = [
        'listing' => ['title', 'description', 'address', 'rental_conditions',
            'rental_conditions.0.text', 'rental_conditions.1.text', 'rental_conditions.2.text', 'rental_conditions.3.text',
            'rental_conditions.4.text', 'rental_conditions.5.text', 'rental_conditions.6.text', 'rental_conditions.7.text'],
        'comment' => ['body'],
        'rating' => ['comment'],
        'private_message' => ['body'],
        'public_name' => ['name', 'display_name', 'office_name'],
        'public_text' => ['title', 'body', 'description', 'text', 'bio'],
    ];
    private const ACTION_RANK = ['allow' => 0, 'hide' => 1, 'review' => 2, 'block' => 3];
    private ?ContentModerationEngine $engine = null;
    private ?string $rulesHash = null;
    private array $compiled = [];

    public function __construct(private readonly ModerationCatalog $catalog = new ModerationCatalog()) {}

    /** Production entry point: the database catalog, not per-instance config rules. */
    public function inspect(string $surface, array $input): ModerationInspection
    {
        if (!array_key_exists($surface, self::SURFACES)) throw new \InvalidArgumentException('Unknown moderation surface.');
        $fields = array_filter(array_intersect_key($input, array_flip(self::SURFACES[$surface])), 'is_string');
        if (!config('content_moderation.enabled', false)) {
            return new ModerationInspection($surface, new ModerationDecision('allow', reason: 'disabled'), humanFields: $fields);
        }
        try {
            $snapshot = $this->catalog->snapshot();
            if (!($snapshot['surfaces'][$surface] ?? false)) {
                return new ModerationInspection($surface, new ModerationDecision('allow', reason: 'surface_disabled'), $snapshot['revision'], humanFields: $fields);
            }
            $key = $snapshot['revision'].':'.$surface;
            if (!isset($this->compiled[$key])) {
                // Bound resident compiled state; a long-lived worker must not retain
                // every historical dictionary or carry a stale revision indefinitely.
                if (count($this->compiled) >= count(self::SURFACES)) $this->compiled = [];
                // Persist only the plain catalog arrays. Laravel deliberately
                // disables object deserialization in file/database caches;
                // compiled automata stay in this bounded application instance.
                $this->compiled[$key] = new ContentModerationEngine($this->catalog->rulesFor($snapshot, $surface));
            }
            $engine = $this->compiled[$key];
        } catch (\Throwable) {
            // No exception context, payload or secret is emitted to logs.
            return new ModerationInspection($surface, new ModerationDecision('review', needsReview: true, reason: 'catalog_unavailable'), humanFields: $fields);
        }
        $ids = []; $flagged = []; $action = 'allow'; $needsReview = false; $reason = null; $masked = [];
        foreach ($fields as $field => $text) {
            $scan = $engine->scan($text); $result = $scan['decision'];
            if ($result->action !== 'allow') $flagged[] = $field;
            $ids = array_merge($ids, $result->ruleIds); $needsReview = $needsReview || $result->needsReview; $reason ??= $result->reason;
            if (self::ACTION_RANK[$result->action] > self::ACTION_RANK[$action]) $action = $result->action;
            if ($scan['mask_spans'] !== []) $masked[$field] = $this->mask($text, $scan['mask_spans']);
        }
        if ($needsReview && $action !== 'block') $action = 'review';
        $ids = array_values(array_unique($ids)); sort($ids); $categories = [];
        foreach ($snapshot['rules'] as $rule) if (in_array($rule['id'], $ids, true)) $categories[] = $rule['category'];
        $categories = array_values(array_unique($categories)); sort($categories);
        return new ModerationInspection($surface, new ModerationDecision($action, $ids, $flagged, $action === 'review', $reason),
            $snapshot['revision'], $categories, $fields, $masked);
    }

    public function fingerprint(array $fields): string
    {
        $sort = function (array $value) use (&$sort): array {
            if (!array_is_list($value)) ksort($value);
            foreach ($value as &$item) if (is_array($item)) $item = $sort($item);
            return $value;
        };
        return hash_hmac('sha256', json_encode($sort($fields), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR),
            (string) config('app.key'));
    }

    public function record(?User $actor, ModerationInspection $inspection, array $context = []): ?ContentModerationEvent
    {
        if (in_array($inspection->decision->reason, ['disabled', 'surface_disabled'], true)) return null;
        $private = $inspection->surface === 'private_message';
        $action = $inspection->decision->action;
        $status = $private && $action === 'review' ? 'private_held' : ($context['status'] ?? match ($action) {
            'block' => 'blocked', 'review' => 'pending', default => 'applied',
        });
        if (!in_array($status, ['pending', 'approved', 'rejected', 'applied', 'blocked', 'private_held'], true)) throw new \InvalidArgumentException('Invalid moderation status.');
        $type = $context['subject_type'] ?? null;
        if ($type !== null && !in_array($type, ['property', 'comment', 'rating', 'user', 'public_text', 'developer', 'development', 'development_unit'], true)) {
            throw new \InvalidArgumentException('Invalid moderation target.');
        }
        $pending = $inspection->pendingFields();
        return ContentModerationEvent::query()->create([
            'actor_user_id' => $private ? null : $actor?->id, 'surface' => $inspection->surface,
            'action' => $action, 'status' => $status, 'is_private' => $private,
            'rule_ids' => $inspection->decision->ruleIds, 'categories' => $inspection->categories,
            'fields' => $inspection->decision->fields, 'reason' => $inspection->decision->reason,
            'catalog_revision' => $inspection->catalogRevision, 'revision' => 1,
            'ugc_policy_version' => $private ? null : ViolationLedger::currentUgcVersion(),
            'subject_type' => $private ? null : $type, 'subject_id' => $private ? null : ($context['subject_id'] ?? null),
            'expected_subject_hash' => $private ? null : ($context['expected_subject_hash'] ?? null),
            'input_hash' => $private ? null : $this->fingerprint($pending),
            'pending_fields' => !$private && $status === 'pending' ? $pending : null,
            'resolved_at' => in_array($status, ['applied', 'blocked', 'private_held'], true) ? now() : null,
        ]);
    }

    public function markApplied(ContentModerationEvent $event, array $context = []): void
    {
        DB::transaction(function () use ($event, $context): void {
            $current = ContentModerationEvent::query()->lockForUpdate()->findOrFail($event->id);
            if ($current->is_private || !in_array($current->status, ['approved', 'applied'], true) || $current->human_decision !== 'approve') {
                throw new \InvalidArgumentException('Only an approved public review can be applied.');
            }
            $current->forceFill(['status' => 'applied', 'pending_fields' => null, 'resolved_at' => now(),
                'revision' => $current->revision + 1] + array_intersect_key($context, array_flip(['subject_type', 'subject_id', 'expected_subject_hash'])))->save();
            $event->setRawAttributes($current->getAttributes(), true);
        });
    }

    private function mask(string $text, array $spans): string
    {
        usort($spans, fn ($a, $b) => $a[0] <=> $b[0]); $merged = [];
        foreach ($spans as $span) {
            $last = array_key_last($merged);
            if ($last !== null && $span[0] <= $merged[$last][1]) $merged[$last][1] = max($merged[$last][1], $span[1]);
            else $merged[] = $span;
        }
        for ($i = count($merged) - 1; $i >= 0; $i--) {
            [$start, $end] = $merged[$i];
            $fragment = substr($text, $start, $end - $start);
            preg_match_all('/\X/u', $fragment, $characters);
            $text = substr_replace($text, str_repeat('*', max(1, count($characters[0]))), $start, $end - $start);
        }
        return $text;
    }

    public function evaluate(string $surface, array $input): ModerationDecision
    {
        if (!array_key_exists($surface, self::SURFACES)) throw new \InvalidArgumentException('Unknown moderation surface.');
        if (!config('content_moderation.enabled', false)) return new ModerationDecision('allow', reason: 'disabled');
        $rules = config('content_moderation.rules', []);
        if (!is_array($rules)) return new ModerationDecision('review', needsReview: true, reason: 'invalid_configuration');
        $hash = hash('sha256', json_encode($rules, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
        try {
            if ($this->rulesHash !== $hash) {
                $this->engine = new ContentModerationEngine($rules);
                $this->rulesHash = $hash;
            }
        } catch (\InvalidArgumentException) {
            return new ModerationDecision('review', needsReview: true, reason: 'invalid_configuration');
        }
        $ids = []; $fields = []; $action = 'allow'; $needsReview = false; $reason = null;
        foreach (self::SURFACES[$surface] as $field) {
            if (!isset($input[$field]) || !is_string($input[$field])) continue;
            $result = $this->engine->evaluate($input[$field]);
            if ($result->action !== 'allow') $fields[] = $field;
            $ids = array_merge($ids, $result->ruleIds);
            $needsReview = $needsReview || $result->needsReview;
            $reason ??= $result->reason;
            if (self::ACTION_RANK[$result->action] > self::ACTION_RANK[$action]) $action = $result->action;
        }
        $ids = array_values(array_unique($ids)); sort($ids);
        return new ModerationDecision($action, $ids, $fields, $needsReview, $reason);
    }
}
