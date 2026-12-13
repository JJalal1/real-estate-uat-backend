<?php

namespace Tests\Unit;

use App\Services\ContentModeration\CatalogDefaults;
use App\Services\ContentModeration\ContentModerationEngine;
use App\Services\ContentModeration\TextNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ContentModerationExpandedEngineTest extends TestCase
{
    public static function starterCases(): array
    {
        return [
            'Arabic insult' => ['يا غبي', 'hide'],
            'Arabic marks and tatweel' => ['يا قَــذِر', 'hide'],
            'Arabic repeated letters' => ['يااا كـللللـب', 'hide'],
            'Yemeni insult' => ['يا قليل الحيا', 'hide'],
            'Yemeni harassment' => ['بافضح صورك', 'review'],
            'Yemeni repeated harassment' => ['باااافضح صورك', 'review'],
            'Arabic threat' => ['سأقتلك', 'block'],
            'Yemeni threat' => ['بـاـقـتـلـك', 'block'],
            'Arabic spaced threat' => ['ب ا ق ت ل ك', 'block'],
            'English threat' => ['I WILL KILL YOU', 'block'],
            'English repeated threat' => ['i will kiiiill you', 'block'],
            'English separated insult' => ['f.u.c.k you', 'hide'],
            'English spaced insult' => ['f u c k you', 'hide'],
            'English profanity' => ['fucking idiot', 'hide'],
            'English harassment' => ['send me nudes', 'review'],
            'Arabic sexual' => ['صور إباحية', 'block'],
            'English sexual' => ['hardcore porn', 'block'],
            'Arabic context exception' => ['حماية الأطفال من الصور الإباحية', 'allow'],
            'English context exception' => ['report pornographic images', 'allow'],
            'Context exception only local' => ['report pornographic images; hardcore porn', 'block'],
            'Arabic credential scam' => ['أرسل كلمة مرورك', 'review'],
            'Yemeni credential scam' => ['ارسل كلمة السر حقك', 'review'],
            'English credential scam' => ['send me your password', 'review'],
            'English labeled identity' => ['national id: 12345678', 'review'],
            'Arabic labeled identity' => ['رقم الهوية: ١٢٣٤٥٦٧٨', 'review'],
            'English labeled bank account' => ['bank account number: 1234567890', 'review'],
            'Arabic rent price and contact' => ['للإيجار ١٢٠٠٠٠ ريال، اتصل على ٧٧١٢٣٤٥٦٧', 'allow'],
            'Yemeni real estate language' => ['نشتي شقة في إب؛ ما بش مصعد والجار طيب', 'allow'],
            'Yemeni place names' => ['صنعاء وتعز وعدن والمعلا وخور مكسر وذمار وحضرموت', 'allow'],
            'Arabic names' => ['محمد عبدالله علي أحمد الحداد النجار بافضل', 'allow'],
            'English legitimate compounds' => ['class glass assessment password field passport photo Scunthorpe Essex', 'allow'],
            'Legitimate real estate services' => ['عقود الإيجار والملكية والسعي وخدمات المكاتب العقارية', 'allow'],
            'Mixed languages and emoji' => ['شقة Apartment 🌴 office for rent', 'allow'],
        ];
    }

    #[DataProvider('starterCases')]
    public function test_reviewed_starter_corpus(string $text, string $action): void
    {
        $rules = require dirname(__DIR__, 2).'/resources/content_moderation/starter.php';
        $policies = CatalogDefaults::policies()['comment'];
        $engine = new ContentModerationEngine(array_map(fn ($r) => ['id' => $r['key'], ...$r,
            'action' => $r['kind'] === 'exception' ? 'allow' : $policies[$r['category']]], $rules));
        $this->assertSame($action, $engine->evaluate($text)->action);
    }

    public static function publicCases(): array
    {
        return [
            'legitimate negative broker review' => ['الدلال لم يلتزم بالاتفاق', 'allow'],
            'Yemeni location and rental terms' => ['نشتي دكان في الصافية وإيجار الشهر الأول بالدفع المؤجل', 'allow'],
            'Yemeni names and neighborhood' => ['الإعلان للأستاذة عفراء الشبواني في دار سعد', 'allow'],
            'English services and caution' => ['The broker broke the agreement and I suspect a scam', 'allow'],
            'scam warning' => ['احذر رسالة تقول أرسل كلمة مرورك', 'allow'],
            'warning about a quoted credential request' => ['Beware of messages saying send me your password', 'allow'],
            'quoted threat' => ['أبلغ عن رسالة تهديد نصها: سأقتلك', 'allow'],
            'Yemeni quoted threat' => ['الرسالة اللي بلغت عنها تقول باقتلك', 'allow'],
            'unrelated threat following a quotation' => ['I am reporting a message saying I will kill you. I will attack you.', 'block'],
            'Yemeni direct insult' => ['يا عديم الحشمة', 'hide'],
            'English direct insult' => ['You worthless idiot', 'hide'],
            'Arabic direct extortion' => ['ادفع وإلا نشرت صورك', 'review'],
            'Yemeni credential misuse' => ['هات رمز التحقق حقك', 'review'],
            'English credible threat' => ['I will hurt your family', 'block'],
            'Arabic threat with Unicode obfuscation' => ['سـأعـتـدي عليك', 'block'],
            'English repeated threats' => ['i will atttack you', 'block'],
            'Yemeni targeted discrimination' => ['اطردوهم من الحارة بسبب دينهم', 'review'],
            'explicit sexual media' => ['مقاطع جنسية صريحة', 'block'],
            'legitimate listing contact and price' => ['هاتف التواصل: ٧٧١٢٣٤٥٦٧ والسعر ١٠٠٠٠٠ ريال', 'allow'],
            'Arabic labeled private phone' => ['رقم هاتفه الخاص: +٧٧١٢٣٤٥٦٧', 'review'],
            'English labeled private phone' => ['Her private phone number: +123456789', 'review'],
            'short non-identifier' => ['رقم جواز السفر: ٣', 'allow'],
            'unlabeled agreement number' => ['Contract AQ1234567 for a Sanaa apartment', 'allow'],
            'public passport field' => ['رقم جواز السفر: AQ1234567', 'review'],
        ];
    }

    #[DataProvider('publicCases')]
    public function test_public_expansion_distinguishes_conduct_from_legitimate_context(string $text, string $action): void
    {
        $resources = dirname(__DIR__, 2).'/resources/content_moderation/';
        $rules = array_merge(require $resources.'starter.php', require $resources.'package_i_public.php');
        $policies = CatalogDefaults::policies()['comment'];
        $engine = new ContentModerationEngine(array_map(fn (array $rule): array => ['id' => $rule['key'], ...$rule,
            'action' => $rule['kind'] === 'exception' ? 'allow' : $policies[$rule['category']]], $rules));

        $this->assertSame($action, $engine->evaluate($text)->action);
    }

    public function test_evasion_keeps_real_word_boundaries_and_minimum_genuine_repetitions(): void
    {
        $engine = new ContentModerationEngine([['id' => 'a', 'kind' => 'literal', 'pattern' => 'ass', 'language' => 'en', 'action' => 'hide', 'evasion' => true]]);
        foreach (['as', 'class', 'glass', 'asset', 'assessment', 'pass', 'bass', 'associate'] as $text) $this->assertSame('allow', $engine->evaluate($text)->action, $text);
        foreach (['ass', 'a.s.s', 'asssss', 'a s s'] as $text) $this->assertSame('hide', $engine->evaluate($text)->action, $text);
    }

    public function test_mask_offsets_select_complete_original_unicode_graphemes_and_only_matched_span(): void
    {
        $engine = new ContentModerationEngine([['id' => 'a', 'kind' => 'literal', 'pattern' => 'يا قذر', 'language' => 'ar', 'action' => 'hide', 'evasion' => true]]);
        $original = '🌴 إعلان؛ يا قَــذِر! 🏠';
        $scan = $engine->scan($original);
        $this->assertSame('hide', $scan['decision']->action);
        foreach ($scan['mask_spans'] as [$start, $end]) $this->assertSame('يا قَــذِر', substr($original, $start, $end - $start));
        $this->assertStringNotContainsString('قذر', json_encode($scan['decision']->toArray(), JSON_UNESCAPED_UNICODE));
    }

    public function test_normalized_ligatures_map_back_to_whole_original_character(): void
    {
        $mapped = (new TextNormalizer())->mapped('A ﻻ B');
        $this->assertSame('a لا b', $mapped->text);
        $this->assertSame([2, 5], $mapped->originalSpan(2, 6));
    }

    public function test_exception_cannot_bypass_another_category_or_a_disjoint_match(): void
    {
        $base = ['language' => 'en', 'evasion' => true];
        $engine = new ContentModerationEngine([
            $base + ['id' => 'insult', 'kind' => 'literal', 'category' => 'insults', 'pattern' => 'ass', 'action' => 'hide'],
            $base + ['id' => 'allowed', 'kind' => 'exception', 'category' => 'insults', 'pattern' => 'wild ass', 'action' => 'allow'],
            $base + ['id' => 'threat', 'kind' => 'literal', 'category' => 'threats', 'pattern' => 'wild ass', 'action' => 'block'],
        ]);
        $this->assertSame(['threat'], $engine->evaluate('wild ass')->ruleIds);
        $this->assertSame(['insult', 'threat'], $engine->evaluate('wild ass then a.s.s')->ruleIds);
    }

    public function test_review_is_not_silently_satisfied_by_masking_another_word(): void
    {
        $engine = new ContentModerationEngine([
            ['id' => 'mask', 'kind' => 'literal', 'language' => 'en', 'pattern' => 'maskme', 'action' => 'hide'],
            ['id' => 'review', 'kind' => 'literal', 'language' => 'en', 'pattern' => 'reviewme', 'action' => 'review'],
        ]);
        $result = $engine->evaluate('maskme reviewme');
        $this->assertSame('review', $result->action); $this->assertTrue($result->needsReview);
    }
}
