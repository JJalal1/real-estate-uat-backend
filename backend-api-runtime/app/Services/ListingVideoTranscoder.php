<?php

namespace App\Services;

use RuntimeException;
use Symfony\Component\Process\Process;

/** Bounded, local-file-only encoder. Used solely by the isolated video role. */
final class ListingVideoTranscoder
{
    private const READ_OPTIONS = [
        '-protocol_whitelist', 'file,pipe', '-format_whitelist', 'mov,matroska,webm',
        '-max_alloc', '134217728', '-probesize', '8388608',
    ];

    public function __construct(private readonly ListingVideoProcessingPolicy $policy) {}

    public function transcode(string $input, string $directory): array
    {
        $source = $this->probe($input);
        $low = $this->rendition($input, $directory.'/economy.mp4', $source, 640, 360, '600k');
        $large = max($source['width'], $source['height']) > 640 || min($source['width'], $source['height']) > 360;
        $high = $large ? $this->rendition($input, $directory.'/standard.mp4', $source, 1280, 720, '1500k') : null;
        $poster = $directory.'/poster.jpg';
        $this->run([
            'ffmpeg', '-nostdin', '-loglevel', 'error', ...self::READ_OPTIONS,
            '-ss', '0', '-i', $low['file'], '-map', '0:v:0', '-frames:v', '1',
            '-filter_threads', '1', '-threads', '1',
            '-vf', $this->scale(640, 360), '-map_metadata', '-1', '-q:v', '5', $poster,
        ], 20);
        if (! is_file($poster) || filesize($poster) < 1 || filesize($poster) > 512 * 1024) {
            throw new RuntimeException('invalid_video_poster');
        }

        return ['duration_ms'=>$low['duration_ms'], 'economy'=>$low, 'standard'=>$high, 'poster'=>$poster];
    }

    private function rendition(string $input, string $file, array $source, int $long, int $short, string $bitrate): array
    {
        $this->run([
            'ffmpeg', '-nostdin', '-loglevel', 'error', ...self::READ_OPTIONS,
            '-threads', '1', '-i', $input, '-map', '0:v:0', '-map', '0:a:0?',
            '-vf', $this->scale($long, $short).",fps='min(source_fps,30)'",
            '-threads', '1', '-filter_threads', '1',
            '-c:v', 'libx264', '-preset', 'veryfast', '-crf', '25',
            '-maxrate', $bitrate, '-bufsize', $bitrate, '-pix_fmt', 'yuv420p',
            '-c:a', 'aac', '-b:a', '64k', '-ac', '2', '-movflags', '+faststart',
            '-map_metadata', '-1', '-map_chapters', '-1',
            '-t', (string) (config('listing_video.max_seconds') + .05),
            '-fs', (string) (32 * 1024 * 1024), $file,
        ], 170);
        if (! is_file($file) || filesize($file) < 1 || filesize($file) > 32 * 1024 * 1024) {
            throw new RuntimeException('invalid_video_rendition');
        }
        $output = $this->probe($file);
        if ($output['codec'] !== 'h264' || $output['audio'] !== $source['audio']
            || $output['width'] > $source['width'] || $output['height'] > $source['height']
            || max($output['width'], $output['height']) > $long || min($output['width'], $output['height']) > $short
            || abs($output['duration_ms'] - $source['duration_ms']) > 350) {
            throw new RuntimeException('invalid_video_rendition_facts');
        }

        return $output + ['file'=>$file, 'bytes'=>filesize($file)];
    }

    private function scale(int $long, int $short): string
    {
        return "scale=w='min(iw,if(gte(iw,ih),$long,$short))':h='min(ih,if(gte(iw,ih),$short,$long))'"
            .':force_original_aspect_ratio=decrease:force_divisible_by=2';
    }

    private function probe(string $input): array
    {
        $output = $this->run([
            'ffprobe', '-v', 'error', ...self::READ_OPTIONS,
            '-show_entries', 'format=duration:stream=codec_type,codec_name,width,height:stream_disposition=attached_pic:stream_side_data=rotation',
            '-of', 'json', $input,
        ], 15);
        $json = strlen($output) <= 32768 ? json_decode($output, true) : null;
        if (! is_array($json)) throw new RuntimeException('invalid_video_probe_json');

        return $this->policy->inspect($json);
    }

    private function run(array $arguments, int $seconds): string
    {
        $process = new Process($arguments);
        $process->setTimeout($seconds);
        $process->run();
        if (! $process->isSuccessful()) throw new RuntimeException('video_tool_failed');

        return $process->getOutput();
    }
}
