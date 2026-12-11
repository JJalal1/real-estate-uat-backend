<?php

namespace App\Services;

use DateTimeImmutable;

final class LegalDocuments
{
    private const TITLES = [
        'privacy' => 'سياسة الخصوصية',
        'terms' => 'شروط الاستخدام',
        'ugc' => 'قواعد النشر والمحادثات',
        'reports' => 'البلاغات والحظر والإزالة والاستئناف',
        'intellectual-property' => 'الملكية الفكرية',
        'deletion' => 'حذف الحساب والاحتفاظ بالبيانات',
        'support' => 'الدعم والتواصل',
        'financial' => 'الإفصاحات المالية',
        'ai' => 'إفصاحات الذكاء الاصطناعي',
    ];

    public function origin(): ?string
    {
        $origin = rtrim((string) config('legal_documents.origin'), '/');

        return preg_match('#\Ahttps://[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?(?::[0-9]{1,5})?\z#i', $origin)
            && filter_var($origin, FILTER_VALIDATE_URL) ? $origin : null;
    }

    public function index(): array
    {
        $latest = [];
        foreach ($this->approved() as $document) {
            $key = $document['key'];
            if (!isset($latest[$key]) || $document['effective'] > $latest[$key]['effective']) {
                $latest[$key] = $document;
            }
        }

        return array_values(array_map($this->metadata(...), $latest));
    }

    public function document(string $key, string $version): ?array
    {
        $row = $this->approved()[$key.'/'.$version] ?? null;

        return $row ? $this->metadata($row) + ['text' => $row['text']] : null;
    }

    public function matchesUgc(string $key, array $policy, string $approval): ?array
    {
        $row = $this->approved()[$key.'/'.$policy['version']] ?? null;
        if (!$row || $row['locale'] !== $policy['locale'] || $row['effective_at'] !== $policy['effective_at']
            || $row['approval_reference'] !== $approval) {
            return null;
        }

        return $this->metadata($row);
    }

    private function approved(): array
    {
        $origin = $this->origin();
        $catalog = config('legal_documents.catalog');
        $rows = is_string($catalog) ? json_decode($catalog, true) : $catalog;
        if (!$origin || !is_array($rows) || !array_is_list($rows)) return [];

        $approved = [];
        $seen = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !is_string($row['key'] ?? null) || !is_string($row['version'] ?? null)) continue;
            $id = $row['key'].'/'.$row['version'];
            if (isset($seen[$id])) {
                unset($approved[$id]);
                continue;
            }
            $seen[$id] = true;
            if (!isset(self::TITLES[$row['key']]) || !preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9._-]{0,79}\z/', $row['version'])
                || !is_string($row['locale'] ?? null) || !preg_match('/\Aar(?:-[A-Z]{2})?\z/', $row['locale'])
                || !is_string($row['text'] ?? null) || trim($row['text']) === '' || strlen($row['text']) > 200000
                || preg_match('/\{\{|\}\}|\[(?:TODO|TBD)\]/i', $row['text'])
                || !is_string($row['sha256'] ?? null) || !hash_equals(hash('sha256', $row['text']), $row['sha256'])
                || !is_string($row['approval_reference'] ?? null) || trim($row['approval_reference']) === ''
                || !is_string($row['effective_at'] ?? null)) {
                continue;
            }
            $effective = DateTimeImmutable::createFromFormat(DATE_ATOM, $row['effective_at']);
            if (!$effective || $effective->format(DATE_ATOM) !== $row['effective_at'] || $effective > now()) continue;

            $approved[$id] = [
                'title' => self::TITLES[$row['key']],
                'url' => $origin.'/legal/'.$id,
                'effective' => $effective,
            ] + $row;
        }

        return $approved;
    }

    private function metadata(array $row): array
    {
        return array_intersect_key($row, array_flip([
            'key', 'version', 'title', 'url', 'locale', 'effective_at', 'sha256',
        ]));
    }
}
