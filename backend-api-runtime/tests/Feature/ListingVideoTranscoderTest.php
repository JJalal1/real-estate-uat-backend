<?php

namespace Tests\Feature;

use App\Services\ListingVideoTranscoder;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class ListingVideoTranscoderTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();
        $tools = new ExecutableFinder;
        if (! $tools->find('ffmpeg') || ! $tools->find('ffprobe')) {
            $this->markTestSkipped('The isolated worker codecs are unavailable.');
        }
        $this->directory = sys_get_temp_dir().'/aqari-video-test-'.bin2hex(random_bytes(8));
        mkdir($this->directory, 0700);
    }

    protected function tearDown(): void
    {
        if (isset($this->directory)) File::deleteDirectory($this->directory);
        parent::tearDown();
    }

    public function test_tall_video_and_audio_produce_bounded_fast_start_variants_and_a_poster(): void
    {
        $input = $this->fixture('720x1280', true);
        $result = app(ListingVideoTranscoder::class)->transcode($input, $this->directory);
        $this->assertSame([360, 640], [$result['economy']['width'], $result['economy']['height']]);
        $this->assertSame([720, 1280], [$result['standard']['width'], $result['standard']['height']]);
        $this->assertTrue($result['economy']['audio']);
        $this->assertSame('image/jpeg', mime_content_type($result['poster']));
        foreach (['economy', 'standard'] as $quality) {
            $bytes = file_get_contents($result[$quality]['file']);
            $this->assertLessThan(strpos($bytes, 'mdat'), strpos($bytes, 'moov'));
            $this->assertStringNotContainsString('private-fixture-location', $bytes);
        }
    }

    public function test_small_silent_video_keeps_its_dimensions_and_uses_one_rendition(): void
    {
        $result = app(ListingVideoTranscoder::class)->transcode($this->fixture('320x180'), $this->directory);
        $this->assertSame([320, 180], [$result['economy']['width'], $result['economy']['height']]);
        $this->assertFalse($result['economy']['audio']);
        $this->assertNull($result['standard']);
    }

    public function test_a_truncated_input_cannot_produce_a_publishable_output(): void
    {
        $file = $this->directory.'/broken.mp4';
        file_put_contents($file, 'not a clip');
        $this->expectException(RuntimeException::class);
        app(ListingVideoTranscoder::class)->transcode($file, $this->directory);
    }

    private function fixture(string $dimensions, bool $audio = false): string
    {
        $path = $this->directory.'/input.mp4';
        (new Process([
            'ffmpeg', '-nostdin', '-loglevel', 'error', '-f', 'lavfi',
            '-i', "testsrc2=size=$dimensions:rate=12",
            ...($audio ? ['-f', 'lavfi', '-i', 'sine=frequency=500', '-c:a', 'aac'] : []),
            '-t', '2', '-threads', '1', '-c:v', 'libx264', '-preset', 'ultrafast',
            '-metadata', 'comment=private-fixture-location', $path,
        ]))->mustRun();

        return $path;
    }
}
