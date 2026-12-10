<?php

namespace App\Services\ContentModeration;

/** Internal offsets only; never serialized to audit, API or logs. */
final readonly class MappedText
{
    public function __construct(public string $text, private array $segments) {}

    public function originalSpan(int $start, int $end): array
    {
        $first = $this->segmentAt($start);
        $last = $this->segmentAt(max($start, $end - 1));
        return [$this->segments[$first][2] ?? 0, $this->segments[$last][3] ?? 0];
    }

    private function segmentAt(int $offset): int
    {
        $lo = 0; $hi = count($this->segments) - 1;
        while ($lo <= $hi) {
            $mid = ($lo + $hi) >> 1;
            if ($offset < $this->segments[$mid][0]) $hi = $mid - 1;
            elseif ($offset >= $this->segments[$mid][1]) $lo = $mid + 1;
            else return $mid;
        }
        return max(0, min($lo, count($this->segments) - 1));
    }
}
