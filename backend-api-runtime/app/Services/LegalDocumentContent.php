<?php

namespace App\Services;

final class LegalDocumentContent
{
    public const FORMAT = 'aqari-markdown-v1';

    private const HEADING = '/\A## ([^\n]+) \{#([a-z][a-z0-9-]{0,63})}\z/u';

    public function hasSection(array $document, string $anchor): bool
    {
        if (($document['format'] ?? 'plain') !== self::FORMAT) return false;

        foreach (preg_split('/\R/u', $document['text']) as $line) {
            if (preg_match(self::HEADING, $line, $match) && $match[2] === $anchor) return true;
        }

        return false;
    }

    public function sections(array $document, callable $documentUrl): array
    {
        if (($document['format'] ?? 'plain') !== self::FORMAT) {
            return [['id' => null, 'title' => null, 'paragraphs' => [[['text' => $document['text']]]]]];
        }

        $sections = [['id' => null, 'title' => null, 'paragraphs' => []]];
        $paragraph = [];
        $seen = [];
        $flush = function () use (&$sections, &$paragraph, $document, $documentUrl): void {
            if ($paragraph === []) return;
            $sections[array_key_last($sections)]['paragraphs'][] = $this->runs(implode("\n", $paragraph), $document, $documentUrl);
            $paragraph = [];
        };

        foreach (preg_split('/\R/u', $document['text']) as $line) {
            if ($line === '' || str_starts_with($line, '# ')) {
                $flush();
            } elseif (preg_match(self::HEADING, $line, $match) && !isset($seen[$match[2]])) {
                $flush();
                $seen[$match[2]] = true;
                $sections[] = ['id' => $match[2], 'title' => $match[1], 'paragraphs' => []];
            } else {
                $paragraph[] = $line;
            }
        }
        $flush();

        return array_values(array_filter($sections, static fn (array $section): bool => $section['id'] !== null || $section['paragraphs'] !== []));
    }

    private function runs(string $paragraph, array $document, callable $documentUrl): array
    {
        $parts = preg_split('/(\[[^\]\n]+\]\([^\s()]+\))/u', $paragraph, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);

        return array_map(function (string $part) use ($document, $documentUrl): array {
            if (!preg_match('/\A\[([^\]\n]+)\]\(([^\s()]+)\)\z/u', $part, $match)) return ['text' => $part];

            $run = ['text' => $match[1]];
            $target = $match[2];
            if ($target === '/account-deletion' || $target === '/legal') {
                return $run + ['url' => $target];
            }
            if (preg_match('/\A#([a-z][a-z0-9-]{0,63})\z/', $target, $anchor) && $this->hasSection($document, $anchor[1])) {
                return $run + ['url' => $target];
            }
            if (preg_match('~\A(?:/legal/([a-z-]+)|([a-z-]+)\.md)(?:#([a-z][a-z0-9-]{0,63}))?\z~', $target, $route)) {
                $url = $documentUrl($route[1] !== '' ? $route[1] : $route[2], $route[3] ?? null);
                if ($url !== null) return $run + ['url' => $url];
            }

            return $run;
        }, $parts);
    }
}
