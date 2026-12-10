<?php

namespace Tests\Unit;

use App\Services\ContentModeration\BoundedRegex;
use App\Services\ContentModeration\ContentModerationEngine;
use App\Services\ContentModeration\DictionaryMatcher;
use App\Services\ContentModeration\TextNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ContentModerationEngineTest extends TestCase
{
    private function rule(string $id, string $pattern, string $action = 'block', string $kind = 'literal', string $language = 'ar'): array
    {
        return compact('id', 'pattern', 'action', 'kind', 'language');
    }

    public static function normalizationCases(): array
    {
        return [
            ['إِيجَار  في صَنْعَاء', 'ايجار في صنعاء'],
            ['للإيـجـار', 'للايجار'],
            ["ت\u{200D}ج\u{200C}ربة", 'تجربة'],
            ['۱۲۳ ٤٥٦', '123 456'],
            ['Apartment OFFICE', 'apartment office'],
            ['أرض ذماري ١٠ لبن، ما بش مصعد', 'ارض ذماري 10 لبن، ما بش مصعد'],
            ['شقة مؤجرة', 'شقة موجرة'],
            ['ﻋﻘﺎﺭ ﻟﻺﻳﺠﺎﺭ', 'عقار للايجار'],
        ];
    }

    #[DataProvider('normalizationCases')]
    public function test_normalizes_arabic_unicode_and_english_without_mutating_source(string $input, string $expected): void
    {
        $source = $input;
        $this->assertSame($expected, (new TextNormalizer())->normalize($input));
        $this->assertSame($source, $input);
    }

    public static function qualityCases(): array
    {
        return [
            ['هذا قليل أدب', 'block'], ['هذا قَليل أَدب', 'block'],
            ['قـلـيـل ادب', 'block'], ["قليل أ\u{200B}دب", 'block'],
            ['بيوتٌ قليلة أدبية التصميم', 'allow'],
            ['ما بش ماء اليوم، نشتي شقة في إب', 'allow'],
            ['شقة في صنعاء، المعلا، خور مكسر، تعز وذمار', 'allow'],
            ['class classic glass assessment password passport', 'allow'],
            ['Scunthorpe and Essex', 'allow'],
            ['SCAM', 'block'], ['scammer', 'allow'], ['scam9', 'allow'],
            ['scamشقة', 'allow'], ['شقةscam', 'allow'], ['scam!شقة', 'block'],
            ['some ass', 'review'], ['new class', 'allow'], ['حمار وحشي', 'allow'],
            ['حمار وحشي ثم حمار', 'block'], ['حمارًا', 'allow'],
            ['نص فيه تحقق اختباري', 'hide'], ['نص مسموح', 'allow'],
        ];
    }

    #[DataProvider('qualityCases')]
    public function test_bounded_quality_corpus_includes_benign_real_estate_and_yemeni_phrases(string $text, string $expected): void
    {
        $engine = new ContentModerationEngine([
            $this->rule('yemeni_insult', 'قليل أدب', language: 'ar-YE'),
            $this->rule('english_scam', 'scam', language: 'en'),
            $this->rule('english_context', 'ass', 'review', language: 'en'),
            $this->rule('arabic_context', 'حمار'),
            $this->rule('animal_exception', 'حمار وحشي', 'allow', 'exception'),
            $this->rule('synthetic_hold', 'تحقق اختباري', 'hide'),
        ]);
        $this->assertSame($expected, $engine->evaluate($text)->action);
    }

    public function test_exception_is_local_to_its_span_and_does_not_whitelist_the_entire_text(): void
    {
        $engine = new ContentModerationEngine([
            $this->rule('word', 'اختبار'), $this->rule('benign', 'نص اختبار سليم', 'allow', 'exception'),
        ]);
        $this->assertSame('allow', $engine->evaluate('نص اختبار سليم')->action);
        $this->assertSame(['word'], $engine->evaluate('نص اختبار سليم ثم اختبار آخر')->ruleIds);
    }

    public function test_most_restrictive_content_action_wins_without_an_account_action(): void
    {
        $engine = new ContentModerationEngine([
            $this->rule('review', 'فحص', 'review'), $this->rule('hide', 'إخفاء', 'hide'),
            $this->rule('block', 'منع', 'block'), $this->rule('allow', 'سليم', 'allow'),
        ]);
        $result = $engine->evaluate('سليم فحص إخفاء منع')->toArray();
        $this->assertSame('block', $result['action']);
        $this->assertSame(['allow', 'block', 'hide', 'review'], $result['rule_ids']);
        $this->assertArrayNotHasKey('account_action', $result);
        $this->assertArrayNotHasKey('text', $result);
        $this->assertArrayNotHasKey('matched_text', $result);
    }

    public function test_dictionary_finds_suffix_patterns_and_all_disjoint_matches(): void
    {
        $matcher = new DictionaryMatcher([1 => 'one two', 2 => 'two', 3 => 'three']);
        $result = $matcher->search('one two three');
        $this->assertFalse($result['exhausted']);
        $this->assertSame([1, 2, 3], array_column($result['matches'], 'id'));
        $this->assertSame([0, 4, 8], array_column($result['matches'], 'start'));
    }

    public function test_regex_is_optional_and_can_catch_explicit_evasion_without_returning_user_text(): void
    {
        $engine = new ContentModerationEngine([
            $this->rule('evasion', '\\bsc[a@]m\\b', 'review', 'regex', 'en'),
        ]);
        $result = $engine->evaluate('SC@M')->toArray();
        $this->assertSame('review', $result['action']);
        $this->assertSame(['evasion'], $result['rule_ids']);
        $this->assertStringNotContainsString('SC@M', json_encode($result));
    }

    public static function invalidPatterns(): array
    {
        return [[''], ['['], ['a*'], ['(?R)'], ['(a\\g<1>?b)'], ["(a\\g'1'?b)"],
            ['a~e'], ['(*LIMIT_MATCH=9999999)a'], ['\\C'], [str_repeat('a', 257)]];
    }

    #[DataProvider('invalidPatterns')]
    public function test_rejects_unbounded_or_invalid_regex_configuration(string $pattern): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new BoundedRegex())->compile($pattern);
    }

    public function test_regex_exhaustion_is_human_review_not_a_false_clean_result(): void
    {
        $engine = new ContentModerationEngine([$this->rule('bounded', '(a+)+$', 'block', 'regex', 'en')]);
        $result = $engine->evaluate(str_repeat('a', 1000) . '!');
        $this->assertTrue($result->needsReview);
        $this->assertSame('match_budget', $result->reason);
        $this->assertSame('review', $result->action);
    }

    public function test_oversized_and_invalid_utf8_are_explicit_review_results(): void
    {
        $engine = new ContentModerationEngine([]);
        $this->assertSame('text_limit', $engine->evaluate(str_repeat('x', ContentModerationEngine::MAX_TEXT_BYTES + 1))->reason);
        $this->assertSame('invalid_encoding', $engine->evaluate("\xC3\x28")->reason);
    }

    public function test_exhausted_dictionary_match_budget_never_silently_allows_text(): void
    {
        $engine = new ContentModerationEngine([$this->rule('counted', 'test', 'review', language: 'en')]);
        $result = $engine->evaluate(str_repeat('test ', 2100));
        $this->assertTrue($result->needsReview);
        $this->assertSame('match_budget', $result->reason);
    }

    public function test_incomplete_exceptions_never_turn_allowed_phrases_into_an_asserted_violation(): void
    {
        $engine = new ContentModerationEngine([
            $this->rule('blocked_one', 'bad', language: 'en'),
            $this->rule('blocked_two', 'awful', language: 'en'),
            $this->rule('allowed_phrase', 'bad awful estate', 'allow', 'exception', 'en'),
        ]);
        $this->assertSame('allow', $engine->evaluate(str_repeat('bad awful estate ', 682))->action);
        $result = $engine->evaluate(str_repeat('bad awful estate ', 683));
        $this->assertSame('review', $result->action);
        $this->assertSame([], $result->ruleIds);
        $this->assertSame('match_budget', $result->reason);
        $this->assertTrue($result->needsReview);
    }

    public function test_incomplete_regex_discards_partial_rule_ids_and_requests_review(): void
    {
        $engine = new ContentModerationEngine([
            $this->rule('first', 'test', language: 'en'),
            $this->rule('limited', 'test', 'block', 'regex', 'en'),
        ]);
        $result = $engine->evaluate(str_repeat('test ', 257));
        $this->assertSame('review', $result->action);
        $this->assertSame([], $result->ruleIds);
        $this->assertSame('match_budget', $result->reason);
    }

    public function test_no_dictionary_is_invented_or_loaded_implicitly(): void
    {
        $this->assertSame('allow', (new ContentModerationEngine([]))->evaluate('any text أي نص')->action);
    }

    public function test_dictionary_limit_and_duplicate_identifiers_are_enforced(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new ContentModerationEngine([$this->rule('same', 'واحد'), $this->rule('same', 'اثنان')]);
    }

    public function test_rule_count_limit_is_enforced_before_compiling(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new ContentModerationEngine(array_fill(0, ContentModerationEngine::MAX_RULES + 1, []));
    }

    public function test_regex_count_limit_is_enforced(): void
    {
        $rules = [];
        for ($i = 0; $i <= ContentModerationEngine::MAX_REGEX; $i++) $rules[] = $this->rule('r' . $i, 'test' . $i, 'review', 'regex', 'en');
        $this->expectException(\InvalidArgumentException::class);
        new ContentModerationEngine($rules);
    }

    public function test_total_dictionary_bytes_are_bounded_even_with_shared_prefixes(): void
    {
        $rules = [];
        for ($i = 0; $i < 1024; $i++) $rules[] = $this->rule('word' . $i, str_repeat('a', 140) . $i, language: 'en');
        $this->expectException(\InvalidArgumentException::class);
        new ContentModerationEngine($rules);
    }

    public function test_trie_node_budget_bounds_distinct_prefix_memory(): void
    {
        $patterns = [];
        for ($i = 0; $i < 160; $i++) $patterns[$i] = hash('sha256', (string) $i) . str_repeat('a', 192);
        $this->expectException(\InvalidArgumentException::class);
        new DictionaryMatcher($patterns);
    }

    public function test_normalization_expansion_cannot_bypass_the_text_size_budget(): void
    {
        // U+FDFA expands to an Arabic phrase under NFKC.
        $text = str_repeat("\u{FDFA}", 3000);
        $this->assertLessThan(ContentModerationEngine::MAX_TEXT_BYTES, strlen($text));
        $this->assertSame('text_limit', (new ContentModerationEngine([]))->evaluate($text)->reason);
    }
}
