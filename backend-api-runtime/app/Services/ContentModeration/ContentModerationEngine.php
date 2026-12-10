<?php

namespace App\Services\ContentModeration;

/** Local, deterministic, side-effect-free candidate engine; no network/log/database access. */
final class ContentModerationEngine
{
    public const MAX_RULES = 5000;
    public const MAX_REGEX = 32;
    public const MAX_TEXT_BYTES = 80000;
    public const MAX_TOTAL_LITERAL_BYTES = 131072;
    private const ACTION_RANK = ['allow' => 0, 'review' => 1, 'hide' => 2, 'block' => 3];
    private DictionaryMatcher $matcher;
    private array $rules = [];
    private array $regexes = [];

    /** @param array<int, array> $rules Explicit dictionary, including Yemeni phrases. */
    public function __construct(array $rules, private readonly TextNormalizer $normalizer = new TextNormalizer(),
        private readonly BoundedRegex $regex = new BoundedRegex())
    {
        if (count($rules) > self::MAX_RULES) throw new \InvalidArgumentException('Too many moderation rules.');
        $literals = []; $ids = []; $literalBytes = 0;
        foreach ($rules as $index => $rule) {
            if (!is_array($rule)) throw new \InvalidArgumentException('Invalid moderation rule.');
            $id = $rule['id'] ?? null; $kind = $rule['kind'] ?? null; $action = $rule['action'] ?? null;
            $pattern = $rule['pattern'] ?? null; $language = $rule['language'] ?? null;
            if (!is_string($id) || !preg_match('/^[a-zA-Z0-9_-]{1,64}$/D', $id) || isset($ids[$id])
                || !in_array($kind, ['literal', 'exception', 'regex'], true)
                || !is_string($pattern) || $pattern === '' || strlen($pattern) > 256
                || !in_array($language, ['ar', 'ar-YE', 'en'], true)
                || !is_string($action) || !isset(self::ACTION_RANK[$action])
                || ($kind === 'exception' && $action !== 'allow')) {
                throw new \InvalidArgumentException('Invalid moderation rule.');
            }
            $ids[$id] = true; $this->rules[$index] = $rule;
            if ($kind === 'regex') {
                if (count($this->regexes) >= self::MAX_REGEX) throw new \InvalidArgumentException('Too many regular expressions.');
                $this->regexes[$index] = $this->regex->compile($pattern);
            } else {
                $normalized = $this->normalizer->normalize($pattern);
                if ($normalized === '') throw new \InvalidArgumentException('Empty normalized pattern.');
                $literalBytes += strlen($normalized);
                if ($literalBytes > self::MAX_TOTAL_LITERAL_BYTES) {
                    throw new \InvalidArgumentException('Dictionary byte budget exceeded.');
                }
                $literals[$index] = $normalized;
            }
        }
        $this->matcher = new DictionaryMatcher($literals);
    }

    public function evaluate(string $text): ModerationDecision
    {
        if (strlen($text) > self::MAX_TEXT_BYTES) return new ModerationDecision('review', needsReview: true, reason: 'text_limit');
        try { $normalized = $this->normalizer->normalize($text); }
        catch (\InvalidArgumentException) { return new ModerationDecision('review', needsReview: true, reason: 'invalid_encoding'); }
        if (strlen($normalized) > self::MAX_TEXT_BYTES) return new ModerationDecision('review', needsReview: true, reason: 'text_limit');
        $result = $this->matcher->search($normalized);
        // A truncated search may not have reached the end of an exception.
        // Never assert a violation from such a partial set of spans.
        if ($result['exhausted']) return new ModerationDecision('review', needsReview: true, reason: 'match_budget');
        $matches = $result['matches'];
        foreach ($this->regexes as $id => $pattern) {
            $found = $this->regex->search($pattern, $normalized);
            if ($found['exhausted']) return new ModerationDecision('review', needsReview: true, reason: 'match_budget');
            foreach ($found['matches'] as $match) $matches[] = ['id' => $id] + $match;
        }
        // Exceptions only protect their own span, never the rest of the message.
        $exceptions = array_filter($matches, fn ($m) => $this->rules[$m['id']]['kind'] === 'exception');
        $ids = []; $action = 'allow';
        foreach ($matches as $match) {
            $rule = $this->rules[$match['id']];
            if ($rule['kind'] === 'exception') continue;
            $protected = false;
            foreach ($exceptions as $exception) {
                if ($exception['start'] <= $match['start'] && $exception['end'] >= $match['end']) { $protected = true; break; }
            }
            if ($protected) continue;
            $ids[$rule['id']] = true;
            if (self::ACTION_RANK[$rule['action']] > self::ACTION_RANK[$action]) $action = $rule['action'];
        }
        $ruleIds = array_keys($ids); sort($ruleIds);
        return new ModerationDecision($action, $ruleIds, needsReview: in_array($action, ['review', 'hide'], true));
    }
}
