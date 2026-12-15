<?php

namespace App\Services;

final class AiVoiceInput
{
    public static function providerMime(string $detectedMime, string $bytes): ?string
    {
        if (in_array($detectedMime, ['audio/mp4', 'audio/x-m4a', 'video/mp4'], true)) {
            return str_contains(substr($bytes, 0, 64), 'ftyp') ? 'audio/mp4' : null;
        }
        if (! in_array($detectedMime, ['audio/wav', 'audio/x-wav', 'audio/vnd.wave'], true)
            || strlen($bytes) < 46 || substr($bytes, 0, 4) !== 'RIFF'
            || substr($bytes, 8, 8) !== 'WAVEfmt ' || substr($bytes, 36, 4) !== 'data') {
            return null;
        }

        // The browser emits a single bounded PCM chunk with no metadata.
        $header = unpack('VformatSize/vformat/vchannels/Vrate/VbyteRate/vframeSize/vbits', $bytes, 16);
        if ($header === false) {
            return null;
        }
        $riffSize = unpack('V', $bytes, 4)[1];
        $dataSize = unpack('V', $bytes, 40)[1];
        $rate = $header['rate'];

        return $riffSize === strlen($bytes) - 8 && $dataSize === strlen($bytes) - 44
            && $header['formatSize'] === 16 && $header['format'] === 1 && $header['channels'] === 1
            && $rate >= 8000 && $rate <= 48000 && $header['byteRate'] === $rate * 2
            && $header['frameSize'] === 2 && $header['bits'] === 16
            && $dataSize % 2 === 0 && $dataSize <= $rate * 2 * 30 ? 'audio/wav' : null;
    }
}
