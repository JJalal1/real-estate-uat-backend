<?php

namespace Tests\Feature;

use App\Services\UgcPolicy;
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

    private function document(string $key, string $version, string $text): array
    {
        config(['legal_documents.origin' => 'https://example.test']);

        return [
            'key' => $key, 'version' => $version, 'locale' => 'ar',
            'effective_at' => '2026-01-01T00:00:00+03:00',
            'approval_reference' => 'synthetic-review', 'text' => $text, 'sha256' => hash('sha256', $text),
        ];
    }
}
