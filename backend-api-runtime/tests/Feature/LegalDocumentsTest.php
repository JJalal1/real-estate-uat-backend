<?php

namespace Tests\Feature;

use App\Services\UgcPolicy;
use Illuminate\Support\Env;
use Tests\TestCase;

class LegalDocumentsTest extends TestCase
{
    public function test_guest_can_read_an_approved_archive_and_invalid_bodies_are_withheld(): void
    {
        $good = $this->document('privacy', 'v1', 'نص اصطناعي <script>alert(1)</script>');
        config(['legal_documents.catalog' => [
            $good,
            $this->document('terms', 'v1', '{{O04}}'),
            array_replace($this->document('ai', 'v2', 'مستقبل'), ['effective_at' => '2099-01-01T00:00:00+03:00']),
            array_replace($this->document('support', 'v1', 'متغير'), ['sha256' => str_repeat('0', 64)]),
        ]]);
        $this->get('/legal')->assertOk()->assertSee('سياسة الخصوصية');
        $this->get('/legal/privacy/v1')->assertOk()->assertSee($good['text'])->assertDontSee('<script>', false);
        $this->getJson('/api/legal-documents')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.url', 'https://example.test/legal/privacy/v1')
            ->assertJsonMissingPath('data.0.text')->assertJsonMissingPath('data.0.approval_reference');
        $this->get('/legal/terms/v1')->assertNotFound();
        config(['legal_documents.catalog' => [$good, $this->document('privacy', 'v1', 'غير مطابق')]]);
        $this->get('/legal/privacy/v1')->assertNotFound();
    }

    public function test_ugc_receipt_uses_the_approved_version_and_binds_the_two_document_digests(): void
    {
        config([
            'legal_documents.use_for_ugc' => true,
            'legal_documents.catalog' => [$this->document('terms', 'v1', 'الشروط'), $this->document('ugc', 'v1', 'القواعد')],
            'ugc_policy.enabled' => true, 'ugc_policy.version' => 'v1', 'ugc_policy.locale' => 'ar',
            'ugc_policy.effective_at' => '2026-01-01T00:00:00+03:00', 'ugc_policy.approval_reference' => 'synthetic-review',
        ]);
        $before = app(UgcPolicy::class)->current();
        $this->assertSame('https://example.test/legal/terms/v1', $before['terms_url']);
        $this->assertSame(hash('sha256', 'القواعد'), $before['rules_sha256']);
        config(['legal_documents.catalog' => [$this->document('terms', 'v1', 'الشروط')]]);
        $this->getJson('/api/ugc-policy')->assertServiceUnavailable();
    }

    public function test_configured_catalog_file_preserves_versions_and_failure_does_not_expose_the_inline_catalog(): void
    {
        $env = Env::getRepository();
        $inline = 'AQARI_LEGAL_CATALOG';
        $source = 'AQARI_LEGAL_CATALOG_FILE';
        $previous = [$inline => $env->get($inline), $source => $env->get($source)];
        $file = tempnam(storage_path('framework'), 'aqari-legal-');
        $origin = 'https://example.test';
        $archived = $this->document('terms', 'v1', 'الإصدار السابق');
        $current = $this->document('terms', 'v2', str_repeat('الإصدار الحالي. ', 2300));
        $privacy = $this->document('privacy', 'v2', 'سياسة الخصوصية');
        $configure = static function () use ($origin): void {
            config(['legal_documents' => ['origin' => $origin, 'registration_required' => true]
                + require config_path('legal_documents.php')]);
        };

        try {
            $env->set($inline, json_encode([$archived], JSON_THROW_ON_ERROR));
            $env->clear($source);
            $configure();
            $this->get('/legal/terms')->assertOk()->assertSee('v1');

            $this->assertGreaterThan(32768, file_put_contents($file, json_encode(
                [$archived, $current, $privacy], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
            )));
            $env->set($source, $file);
            $configure();
            $this->getJson('/api/legal-documents')->assertOk()->assertJsonCount(3, 'archive');
            $this->get('/legal/terms/v1')->assertOk()->assertSee('الإصدار السابق');
            $this->getJson('/api/auth/registration-terms')->assertOk()->assertJsonPath('data.sha256', $current['sha256']);

            $env->set($source, $file.'.missing');
            $configure();
            $this->get('/legal/terms')->assertNotFound();
            $this->getJson('/api/auth/registration-terms')->assertServiceUnavailable();
        } finally {
            unlink($file);
            foreach ($previous as $name => $value) {
                if ($value === null) {
                    $env->clear($name);
                } else {
                    $env->set($name, $value);
                }
            }
        }
    }

    public function test_retired_hosts_are_never_emitted_as_public_policy_links(): void
    {
        $document = $this->document('privacy', 'v1', 'نص اصطناعي.');
        config(['legal_documents.catalog' => [$document]]);
        foreach (['https://retired.onrender.com', 'https://retired.supabase.co'] as $host) {
            config(['legal_documents.origin' => $host]);
            $this->getJson('/api/legal-documents')->assertOk()->assertJsonPath('data', []);
            $this->get('/legal/privacy/v1')->assertNotFound();
        }
    }

    public function test_arabic_legal_center_links_the_three_documents_with_their_approved_versions(): void
    {
        $legalRows = [
            $this->document('terms', 'v2', '[سياسة استخدام الذكاء الاصطناعي](/legal/ai)'),
            $this->document('privacy', 'v2', '[المعالجة الذكية](/legal/ai#sharing)'),
            $this->document('ai', 'v2', "## مشاركة البيانات {#sharing}\n\n[سياسة الخصوصية](/legal/privacy)"),
        ];
        config([
            'legal_documents.registration_required' => true,
            'legal_documents.catalog' => array_map(
                static fn (array $row): array => $row + ['format' => 'aqari-markdown-v1'],
                $legalRows,
            ),
        ]);

        $this->get('/legal')->assertOk()->assertSee('سياسة استخدام الذكاء الاصطناعي')
            ->assertSee('href="https://example.test/legal/ai/v2"', false);
        $this->get('/legal/terms')->assertOk()->assertSee('href="/legal/ai"', false);
        $this->get('/legal/privacy')->assertOk()->assertSee('href="/legal/ai#sharing"', false);
        $this->get('/legal/ai')->assertOk()->assertSee('lang="ar" dir="rtl"', false)
            ->assertSee('<bdi>v2</bdi>', false)->assertSee('href="/legal/privacy"', false);
        foreach ($legalRows as $row) {
            $this->getJson("/api/legal-documents/{$row['key']}/v2")->assertOk()
                ->assertJsonPath('data.version', 'v2')->assertJsonPath('data.sha256', $row['sha256']);
        }
        $this->getJson('/api/auth/registration-terms')->assertOk()->assertJsonPath('data.key', 'terms')
            ->assertJsonPath('data.privacy_url', 'https://example.test/legal/privacy/v2');

        config(['legal_documents.catalog.2.text' => 'نص مختلف عن البصمة المعتمدة']);
        $this->get('/legal/ai')->assertNotFound();
        $this->getJson('/api/legal-documents/ai/v2')->assertNotFound();
    }

    public function test_current_and_archived_documents_share_bilingual_anchors_and_safe_links_with_clients(): void
    {
        $ar = $this->document('privacy', 'v2', "## حقوق المستخدم {#rights}\n\nنص اصطناعي.");
        $en = array_replace($this->document('privacy', 'v2', "## Your rights {#rights}\n\nSynthetic text."), ['locale' => 'en']);
        $terms = $this->document('terms', 'v2', "## The terms {#summary}\n\n[Your privacy rights](privacy.md#rights) and [deletion](/account-deletion). [Unsafe](javascript:alert)");
        $config = [
            $this->document('privacy', 'v1', 'الإصدار السابق'),
            ...array_map(static fn (array $row): array => $row + ['format' => 'aqari-markdown-v1'], [$ar, $en,
                array_replace($terms, ['locale' => 'en']), $this->document('terms', 'v2', "## ملخص {#summary}\n\nنص اصطناعي.")]),
        ];
        config(['legal_documents.catalog' => $config]);

        $this->get('/legal/terms?locale=en')->assertOk()
            ->assertSee('href="/legal/privacy?locale=en#rights"', false)->assertSee('href="/account-deletion"', false)
            ->assertDontSee('javascript:', false)->assertSee('id="summary"', false);
        $this->get('/legal/privacy/v1')->assertOk()->assertSee('الإصدار السابق');
        $this->getJson('/api/legal-documents?locale=en')->assertOk()->assertJsonCount(2, 'data')->assertJsonCount(3, 'archive');
        $this->getJson('/api/legal-documents/privacy/v2?locale=en')->assertOk()
            ->assertJsonPath('data.sha256', $en['sha256'])->assertJsonPath('data.locale', 'en')
            ->assertJsonPath('data.sections.0.id', 'rights')->assertJsonPath('data.sections.0.paragraphs.0.0.text', 'Synthetic text.');
        $this->getJson('/api/legal-documents/terms/v2?locale=en')->assertOk()
            ->assertJsonPath('data.sections.0.paragraphs.0.0.url', '/legal/privacy?locale=en#rights');
    }

    private function document(string $key, string $version, string $text): array
    {
        config(['legal_documents.origin' => 'https://example.test']);

        return [
            'key' => $key, 'version' => $version, 'locale' => 'ar',
            'effective_at' => $version === 'v2' ? '2026-02-01T00:00:00+03:00' : '2026-01-01T00:00:00+03:00',
            'approval_reference' => 'synthetic-review', 'text' => $text, 'sha256' => hash('sha256', $text),
        ];
    }
}
