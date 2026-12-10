<?php

namespace App\Services\ContentModeration;

/** Explicit text surfaces only. Passwords, OTPs, tokens and technical payloads are never enumerated. */
final class ContentModerationService
{
    public const SURFACES = [
        'listing' => ['title', 'description'],
        'comment' => ['body'],
        'rating' => ['comment'],
        'private_message' => ['body'],
    ];
    private const ACTION_RANK = ['allow' => 0, 'review' => 1, 'hide' => 2, 'block' => 3];
    private ?ContentModerationEngine $engine = null;
    private ?string $rulesHash = null;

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
