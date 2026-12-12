<?php

namespace App\Services;

use RuntimeException;

final class ListingVideoProcessingPolicy
{
    public const VIDEO_CODECS = ['h264', 'hevc', 'mpeg4', 'vp8', 'vp9'];
    public const AUDIO_CODECS = ['aac', 'mp3', 'pcm_s16le', 'opus', 'vorbis'];

    public function inspect(array $probe): array
    {
        $streams = $probe['streams'] ?? [];
        $duration = $probe['format']['duration'] ?? null;
        if (! is_numeric($duration) || ! is_finite((float) $duration)
            || (float) $duration < 0.25 || (float) $duration > config('listing_video.max_seconds') + .05
            || ! is_array($streams) || count($streams) > 5) {
            throw new RuntimeException('invalid_video_duration_or_streams');
        }

        $video = null;
        $hasAudio = false;
        foreach ($streams as $stream) {
            if (! is_array($stream)) throw new RuntimeException('invalid_video_stream');
            $codec = $stream['codec_name'] ?? '';
            $kind = $stream['codec_type'] ?? '';
            if ($kind === 'video' && $video === null && in_array($codec, self::VIDEO_CODECS, true)
                && empty($stream['disposition']['attached_pic'])) {
                $video = $stream;
            } elseif ($kind === 'audio' && in_array($codec, self::AUDIO_CODECS, true)) {
                $hasAudio = true;
            } else {
                throw new RuntimeException('unsupported_video_stream');
            }
        }
        $width = filter_var($video['width'] ?? null, FILTER_VALIDATE_INT);
        $height = filter_var($video['height'] ?? null, FILTER_VALIDATE_INT);
        if (! $width || ! $height || min($width, $height) < 16 || min($width, $height) > 2160
            || max($width, $height) > 3840) {
            throw new RuntimeException('invalid_video_dimensions');
        }
        foreach ($video['side_data_list'] ?? [] as $data) {
            if (abs((int) ($data['rotation'] ?? 0)) % 180 === 90) {
                [$width, $height] = [$height, $width];
                break;
            }
        }

        return [
            'duration_ms'=>(int) round((float) $duration * 1000),
            'width'=>$width,
            'height'=>$height,
            'codec'=>$video['codec_name'],
            'audio'=>$hasAudio,
        ];
    }
}
