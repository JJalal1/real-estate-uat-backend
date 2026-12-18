<?php

namespace App\Services\ContentModeration;

/** Local, deterministic, side-effect-free candidate engine; no network/log/database access. */
final class ContentModerationEngine
{
    public const MAX_RULES = 5000;
    public const MAX_REGEX = 32;
    public const MAX_TEXT_BYTES = 80000;
    public const MAX_TOTAL_LITERAL_BYTES = 131072;
    private const ACTION_RANK = ['allow' => 0, 'hide' => 1, 'review' => 2, 'block' => 3];
    private DictionaryMatcher $matcher;
    private DictionaryMatcher $evasionMatcher;
    private array $rules = [];
    private array $regexes = [];
    private array $evasionPatterns = [];

    /** @param array<int, array> $rules Explicit dictionary, including Yemeni phrases. */
    public function __construct(array $rules, private readonly TextNormalizer $normalizer = new TextNormalizer(),
        private readonly BoundedRegex $regex = new BoundedRegex())
    {
        if (count($rules) > self::MAX_RULES) throw new \InvalidArgumentException('Too many moderation rules.');
        $literals = []; $evasionLiterals = []; $ids = []; $literalBytes = 0;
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
                if (($rule['evasion'] ?? false) === true) {
                    $evasionLiterals[$index] = $this->normalizer->mapped($pattern, true)->text;
                    $this->evasionPatterns[$index] = $normalized;
                }
            }
        }
        $this->matcher = new DictionaryMatcher($literals);
        $this->evasionMatcher = new DictionaryMatcher($evasionLiterals);
    }

    public function evaluate(string $text): ModerationDecision
    {
        return $this->scan($text)['decision'];
    }

    /** Internal result contains offsets, never matched text. */
    public function scan(string $text): array
    {
        $review = fn ($reason) => ['decision' => new ModerationDecision('review', needsReview: true, reason: $reason), 'mask_spans' => []];
        if (strlen($text) > self::MAX_TEXT_BYTES) return $review('text_limit');
        try { $mapped = $this->normalizer->mapped($text); }
        catch (\InvalidArgumentException) { return $review('invalid_encoding'); }
        $normalized = $mapped->text;
        if (strlen($normalized) > self::MAX_TEXT_BYTES) return $review('text_limit');
        $result = $this->matcher->search($normalized);
        // A truncated search may not have reached the end of an exception.
        // Never assert a violation from such a partial set of spans.
        if ($result['exhausted']) return $review('match_budget');
        $matches = $this->originalMatches($result['matches'], $mapped);
        foreach ($this->regexes as $id => $pattern) {
            $found = $this->regex->search($pattern, $normalized);
            if ($found['exhausted']) return $review('match_budget');
            foreach ($this->originalMatches($found['matches'], $mapped) as $match) $matches[] = ['id' => $id] + $match;
        }
        if ($this->evasionPatterns !== []) {
            $evasion = $this->normalizer->mapped($text, true);
            $found = $this->evasionMatcher->search($evasion->text);
            if ($found['exhausted']) return $review('match_budget');
            foreach ($this->originalMatches($found['matches'], $evasion) as $match) {
                $fragment = substr($text, $match['start'], $match['end'] - $match['start']);
                $valid = $this->validEvasion($this->evasionPatterns[$match['id']], $fragment);
                if ($valid === null) return $review('match_budget');
                if ($valid) $matches[] = $match;
            }
        }
        // Exceptions only protect their own span, never the rest of the message.
        $exceptions = array_filter($matches, fn ($m) => $this->rules[$m['id']]['kind'] === 'exception');
        $ids = []; $action = 'allow'; $maskSpans = [];
        foreach ($matches as $match) {
            $rule = $this->rules[$match['id']];
            if ($rule['kind'] === 'exception') continue;
            $protected = false;
            foreach ($exceptions as $exception) {
                $exceptionRule = $this->rules[$exception['id']];
                if (isset($exceptionRule['category'], $rule['category']) && $exceptionRule['category'] !== $rule['category']) continue;
                if ($exception['start'] <= $match['start'] && $exception['end'] >= $match['end']) { $protected = true; break; }
            }
            if ($protected) continue;
            $ids[$rule['id']] = true;
            if ($rule['action'] === 'hide') $maskSpans[] = [$match['start'], $match['end']];
            if (self::ACTION_RANK[$rule['action']] > self::ACTION_RANK[$action]) $action = $rule['action'];
        }
        $ruleIds = array_keys($ids); sort($ruleIds);
        return ['decision' => new ModerationDecision($action, $ruleIds, needsReview: $action === 'review'), 'mask_spans' => $maskSpans];
    }

    private function originalMatches(array $matches, MappedText $text): array
    {
        foreach ($matches as &$match) [$match['start'], $match['end']] = $text->originalSpan($match['start'], $match['end']);
        return $matches;
    }

    private function validEvasion(string $pattern, string $fragment): ?bool
    {
        // Repeated genuine letters must not disappear: "ass" must never match "as".
        // Generated regex is quoted literal text, bounded independently of custom regex.
        $quoted = '';
        preg_match_all('/(.)\1*/us', $pattern, $runs);
        foreach ($runs[0] as $run) {
            $character = mb_substr($run, 0, 1, 'UTF-8');
            if ($character === ' ') $quoted .= '\s+';
            else $quoted .= '(?:'.preg_quote($character, '~').'[\p{P}\p{S}\s]*){'.mb_strlen($run, 'UTF-8').',}';
        }
        $result = @preg_match('~(*LIMIT_MATCH=10000)(*LIMIT_DEPTH=100)^'.$quoted.'$~u', $this->normalizer->normalize($fragment));
        return $result === false ? null : $result === 1;
    }
}
