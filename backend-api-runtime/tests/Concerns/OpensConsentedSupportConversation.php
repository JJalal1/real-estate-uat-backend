<?php

namespace Tests\Concerns;

use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

trait OpensConsentedSupportConversation
{
    protected function openConsentedSupportConversation(array $headers, string $context): TestResponse
    {
        $caseId = $this->postJson('/api/support/interactions', [
            'channel' => 'assistant',
            'body' => 'كيف أبلغ عن إعلان فيه احتيال؟ '.$context,
            'client_key' => (string) Str::uuid(),
        ], $headers)->assertCreated()->assertJsonPath('data.channel', 'assistant')->json('data.id');

        $offer = $this->postJson("/api/support/cases/$caseId/messages", [
            'body' => 'أرسلت البلاغ لكن الإعلان ما زال منشورًا.',
        ], $headers)->assertOk()->assertJsonPath('data.assistant_handoff_state', 'offered');

        return $this->postJson("/api/support/cases/$caseId/handoff", [
            'offer_message_id' => $offer->json('data.assistant_handoff_offer_message_id'),
            'accepted' => true,
        ], $headers)->assertOk()->assertJsonPath('data.assistant_handoff_state', 'waiting');
    }
}
