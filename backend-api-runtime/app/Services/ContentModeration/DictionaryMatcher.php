<?php

namespace App\Services\ContentModeration;

/** Aho-Corasick: O(dictionary bytes + input bytes + reported matches). */
final class DictionaryMatcher
{
    public const MAX_NODES = 32768;
    private array $nodes = [['next' => [], 'fail' => 0, 'out' => [], 'suffix' => 0]];
    private array $lengths = [];

    /** @param array<int, string> $patterns normalized UTF-8 literal patterns */
    public function __construct(array $patterns)
    {
        foreach ($patterns as $id => $pattern) {
            $state = 0;
            $this->lengths[$id] = strlen($pattern);
            for ($i = 0, $length = strlen($pattern); $i < $length; $i++) {
                $byte = ord($pattern[$i]);
                if (!isset($this->nodes[$state]['next'][$byte])) {
                    if (count($this->nodes) >= self::MAX_NODES) {
                        throw new \InvalidArgumentException('Dictionary node budget exceeded.');
                    }
                    $this->nodes[$state]['next'][$byte] = count($this->nodes);
                    $this->nodes[] = ['next' => [], 'fail' => 0, 'out' => [], 'suffix' => 0];
                }
                $state = $this->nodes[$state]['next'][$byte];
            }
            if ($pattern !== '') $this->nodes[$state]['out'][] = $id;
        }
        $queue = array_values($this->nodes[0]['next']);
        for ($head = 0; $head < count($queue); $head++) {
            $state = $queue[$head];
            foreach ($this->nodes[$state]['next'] as $byte => $child) {
                $failure = $this->nodes[$state]['fail'];
                while ($failure && !isset($this->nodes[$failure]['next'][$byte])) {
                    $failure = $this->nodes[$failure]['fail'];
                }
                $failure = $this->nodes[$failure]['next'][$byte] ?? 0;
                $this->nodes[$child]['fail'] = $failure;
                // Output links avoid copying every suffix into every trie node.
                $this->nodes[$child]['suffix'] = $this->nodes[$failure]['out'] !== []
                    ? $failure : $this->nodes[$failure]['suffix'];
                $queue[] = $child;
            }
        }
    }

    /** @return array{matches: array, exhausted: bool} No user text in the result. */
    public function search(string $text, int $budget = 2048): array
    {
        $state = 0; $matches = []; $visited = 0;
        for ($i = 0, $length = strlen($text); $i < $length; $i++) {
            $byte = ord($text[$i]);
            while ($state && !isset($this->nodes[$state]['next'][$byte])) {
                $state = $this->nodes[$state]['fail'];
            }
            $state = $this->nodes[$state]['next'][$byte] ?? 0;
            $output = $state;
            do {
                foreach ($this->nodes[$output]['out'] as $id) {
                    if (++$visited > $budget) return ['matches' => $matches, 'exhausted' => true];
                    $start = $i + 1 - $this->lengths[$id];
                    $end = $i + 1;
                    // UTF-8 byte offsets always begin/end at whole pattern boundaries.
                    if ($this->boundary($text, $start, $end)) {
                        $matches[] = ['id' => $id, 'start' => $start, 'end' => $end];
                    }
                }
                $output = $this->nodes[$output]['suffix'];
            } while ($output !== 0);
        }
        return ['matches' => $matches, 'exhausted' => false];
    }

    private function boundary(string $text, int $start, int $end): bool
    {
        // At most one UTF-8 codepoint either side; no O(n^2) prefix copies.
        $before = $start;
        if ($before > 0) {
            do { $before--; } while ($before > 0 && (ord($text[$before]) & 0xC0) === 0x80);
            if (preg_match('/[\p{L}\p{N}\p{M}_]/u', substr($text, $before, $start - $before))) return false;
        }
        if ($end < strlen($text)) {
            $after = $end + 1;
            while ($after < strlen($text) && (ord($text[$after]) & 0xC0) === 0x80) $after++;
            if (preg_match('/^[\p{L}\p{N}\p{M}_]/u', substr($text, $end, $after - $end))) return false;
        }
        return true;
    }
}
