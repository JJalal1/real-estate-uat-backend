<?php

namespace Tests\Feature;

use App\Models\Property;
use App\Services\AiProviderAccess;
use App\Services\AiVoiceInput;
use App\Services\GeminiClient;
use App\Services\PublicSiteListings;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PublicLaunchSoftwareTest extends TestCase
{
    public function test_browser_pcm_is_accepted_and_invalid_or_appended_data_is_rejected(): void
    {
        $pcm = self::pcm();
        self::assertSame('audio/wav', AiVoiceInput::providerMime('audio/x-wav', $pcm));
        foreach ([$pcm.'hidden', substr($pcm, 0, -1), substr_replace($pcm, pack('v', 2), 22, 2),
            substr_replace($pcm, pack('V', 96000), 24, 4)] as $malformed) {
            self::assertNull(AiVoiceInput::providerMime('audio/x-wav', $malformed));
        }
        self::assertNull(AiVoiceInput::providerMime('audio/ogg', $pcm));
        self::assertSame('audio/mp4', AiVoiceInput::providerMime('audio/x-m4a', "\0\0\0\x18ftypM4A "));
    }

    public function test_voice_route_passes_only_the_detected_audio_container_to_the_existing_client(): void
    {
        Http::preventStrayRequests();
        $pcm = self::pcm();
        $this->mock(GeminiClient::class)->shouldReceive('transcribe')->once()->with($pcm, 'audio/wav')->andReturn('نص اصطناعي');
        $this->post('/api/ai/transcribe', ['audio' => UploadedFile::fake()->createWithContent('voice.wav', $pcm)],
            ['Accept' => 'application/json'])->assertOk()->assertJsonPath('data.transcript', 'نص اصطناعي')
            ->assertJsonPath('data.complete', true);
        $this->post('/api/ai/transcribe', ['audio' => UploadedFile::fake()->createWithContent('voice.wav', $pcm.'tail')],
            ['Accept' => 'application/json'])->assertUnprocessable();
    }

    public function test_voice_uses_the_shared_consent_gate_before_any_provider_call(): void
    {
        Http::fake();
        config(['gemini.enabled' => true, 'gemini.key' => 'synthetic-local-test', 'gemini.model' => 'gemini-test']);
        $this->mock(AiProviderAccess::class)->shouldReceive('authorizeTransfer')->once()->with(['voice'], null)
            ->andThrow(new HttpResponseException(response()->json(['code' => 'ai_consent_required'], 428)));
        $this->post('/api/ai/transcribe', ['audio' => UploadedFile::fake()->createWithContent('voice.wav', self::pcm())],
            ['Accept' => 'application/json'])->assertStatus(428)->assertJsonPath('code', 'ai_consent_required');
        Http::assertNothingSent();
    }

    public function test_sitemap_and_robots_require_an_explicit_launch_flag_and_the_canonical_https_origin(): void
    {
        $origin = 'https://aqariye.com';
        $fixture = $this->mock(PublicSiteListings::class);
        config(['release.public_indexing' => false]);
        $this->get($origin.'/robots.txt')->assertOk()->assertSee('Disallow: /');
        $this->get($origin.'/sitemap.xml')->assertNotFound();
        config(['release.public_indexing' => true]);
        foreach (['http://aqariye.com', 'https://private.example.test', 'https://www.aqariye.com'] as $other) {
            $this->get($other.'/sitemap.xml')->assertNotFound();
            $this->get($other.'/robots.txt')->assertDontSee('Sitemap:');
        }
        $fixture->shouldReceive('pageCount')->twice()->andReturn(2);
        $fixture->shouldReceive('ids')->once()->with(2)->andReturn([42, 61]);
        $this->get($origin.'/robots.txt')->assertSee($origin.'/sitemap.xml');
        $this->get($origin.'/sitemap.xml')->assertOk()->assertSee($origin.'/sitemaps/pages.xml')
            ->assertSee($origin.'/sitemaps/properties/2.xml');
        $this->get($origin.'/sitemaps/pages.xml')->assertOk()->assertSee($origin.'/legal');
        $this->get($origin.'/sitemaps/properties/2.xml')->assertOk()->assertSee($origin.'/l/properties/42')
            ->assertDontSee('private.example.test');
    }

    public function test_listing_preview_uses_the_public_projection_and_never_canonicalizes_a_private_host(): void
    {
        $property = (new Property)->forceFill(['id' => 42, 'title' => 'عقار تجريبي', 'description' => 'مساحة واسعة +967700000099',
            'address' => 'الحي التجريبي', 'price' => 100000, 'currency' => 'YER']);
        $fixture = $this->mock(PublicSiteListings::class);
        $fixture->shouldReceive('find')->twice()->with('42')->andReturn($property);
        $fixture->shouldReceive('find')->once()->with('43')->andThrow(new \Illuminate\Database\Eloquent\ModelNotFoundException);
        config(['release.public_indexing' => true]);
        $this->get('https://aqariye.com/l/properties/42')->assertOk()->assertHeader('X-Robots-Tag', 'index, follow')
            ->assertSee('href="https://aqariye.com/l/properties/42"', false)->assertSee('href="/#live-property/42"', false)
            ->assertSee('realestate://app/properties/42');
        $this->get('https://private.example.test/l/properties/42')->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertDontSee('private.example.test')->assertDontSee('+967700000099')->assertDontSee('الحي التجريبي')
            ->assertSee('content="مساحة واسعة"', false);
        $this->get('https://aqariye.com/l/properties/43')->assertNotFound();
    }

    private static function pcm(): string
    {
        $samples = str_repeat("\x01\x00", 160);

        return 'RIFF'.pack('V', 36 + strlen($samples)).'WAVEfmt '.pack('VvvVVvv', 16, 1, 1, 16000, 32000, 2, 16)
            .'data'.pack('V', strlen($samples)).$samples;
    }
}
