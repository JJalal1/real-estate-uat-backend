<?php

namespace App\Services;

use DateTimeImmutable;

final class LegalDocuments
{
    private const TITLES = [
        'privacy' => 'سياسة الخصوصية',
        'terms' => 'شروط الاستخدام',
        'ugc' => 'قواعد نشر الإعلانات والمحتوى',
        'reports' => 'سياسة البلاغات والحظر والعقوبات',
        'intellectual-property' => 'الملكية الفكرية',
        'deletion' => 'حذف الحساب والاحتفاظ بالبيانات',
        'support' => 'الدعم والتواصل',
        'financial' => 'سياسة السعي والرسوم',
        'ai' => 'سياسة استخدام الذكاء الاصطناعي',
        'about' => 'عن عقاري',
    ];

    private const ENGLISH_TITLES = [
        'privacy' => 'Privacy Policy',
        'terms' => 'Terms of Use',
        'ugc' => 'Listing and Content Rules',
        'reports' => 'Reports, Blocking and Enforcement',
        'intellectual-property' => 'Intellectual Property',
        'deletion' => 'Account Deletion and Data Retention',
        'support' => 'Support and Complaints',
        'financial' => 'Brokerage Fees and Financial Obligations',
        'ai' => 'Artificial Intelligence Policy',
        'about' => 'About Aqari',
    ];

    public function origin(): ?string
    {
        $origin = rtrim((string) config('legal_documents.origin'), '/');

        return preg_match('#\Ahttps://[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?(?::[0-9]{1,5})?\z#i', $origin)
            && filter_var($origin, FILTER_VALIDATE_URL)
            && !preg_match('/(?:^|\.)(?:onrender\.com|supabase\.co)\.?$/i', (string) parse_url($origin, PHP_URL_HOST))
            ? $origin : null;
    }

    public function index(string $language = 'ar'): array
    {
        $latest = [];
        $conflicted = [];
        foreach ($this->localized($language) as $document) {
            $key = $document['key'];
            if (!isset($latest[$key]) || $document['effective'] > $latest[$key]['effective']) {
                $latest[$key] = $document;
                unset($conflicted[$key]);
            } elseif ($document['effective'] == $latest[$key]['effective']) {
                $conflicted[$key] = true;
            }
        }

        return array_values(array_map($this->metadata(...), array_diff_key($latest, $conflicted)));
    }

    public function archive(string $language = 'ar'): array
    {
        $rows = $this->localized($language);
        uasort($rows, static fn (array $a, array $b): int => $b['effective'] <=> $a['effective']);

        return array_values(array_map($this->metadata(...), $rows));
    }

    public function current(string $key, string $language = 'ar'): ?array
    {
        foreach ($this->index($language) as $document) {
            if ($document['key'] === $key) return $document;
        }

        return null;
    }

    public function document(string $key, string $version, string $language = 'ar'): ?array
    {
        $row = $this->localized($language)[$key.'/'.$version] ?? null;
        if (!$row) return null;

        $content = app(LegalDocumentContent::class);
        $current = array_column($this->index($language), 'version', 'key');
        $rows = $this->localized($language);
        $sections = $content->sections($row, static function (string $key, ?string $anchor) use ($rows, $current, $language, $content): ?string {
            $version = $current[$key] ?? null;
            $target = $rows[$key.'/'.$version] ?? null;
            if (!$target || ($anchor !== null && !$content->hasSection($target, $anchor))) return null;

            return '/legal/'.$key.($language === 'en' ? '?locale=en' : '').($anchor !== null ? '#'.$anchor : '');
        });

        return $this->metadata($row) + ['text' => $row['text'], 'sections' => $sections];
    }

    public function matchesUgc(string $key, array $policy, string $approval): ?array
    {
        $language = substr($policy['locale'], 0, 2);
        $row = $this->localized($language)[$key.'/'.$policy['version']] ?? null;
        if (!$row || ($this->current($key, $language)['version'] ?? null) !== $policy['version']
            || $row['locale'] !== $policy['locale'] || $row['effective_at'] !== $policy['effective_at']
            || $row['approval_reference'] !== $approval) {
            return null;
        }

        return $this->metadata($row);
    }

    private function localized(string $language): array
    {
        $variants = $this->approved();
        $documents = [];
        foreach ($variants as $id => $translations) {
            $original = $translations['ar'] ?? null;
            if (!$original) continue;

            $translated = $language === 'en' ? ($translations['en'] ?? null) : null;
            if ($translated && $translated['effective_at'] === $original['effective_at']
                && $translated['approval_reference'] === $original['approval_reference']) {
                $documents[$id] = $translated;
            } else {
                $documents[$id] = $original;
            }
        }

        return $documents;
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
            if (!is_array($row) || !is_string($row['key'] ?? null) || !is_string($row['version'] ?? null)
                || !is_string($row['locale'] ?? null) || !preg_match('/\A(?:ar|en)(?:-[A-Z]{2})?\z/', $row['locale'])) continue;
            $id = $row['key'].'/'.$row['version'];
            $language = substr($row['locale'], 0, 2);
            if (isset($seen[$id][$language])) {
                unset($approved[$id][$language]);
                continue;
            }
            $seen[$id][$language] = true;
            if (!isset(self::TITLES[$row['key']]) || !preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9._-]{0,79}\z/', $row['version'])
                || !is_string($row['text'] ?? null) || trim($row['text']) === '' || strlen($row['text']) > 200000
                || !mb_check_encoding($row['text'], 'UTF-8')
                || preg_match('/\{\{|\}\}|\[(?:TODO|TBD|DRAFT)\]/i', $row['text'])
                || !is_string($row['sha256'] ?? null) || !hash_equals(hash('sha256', $row['text']), $row['sha256'])
                || !is_string($row['approval_reference'] ?? null) || trim($row['approval_reference']) === ''
                || !in_array($row['format'] ?? 'plain', ['plain', LegalDocumentContent::FORMAT], true)
                || !is_string($row['effective_at'] ?? null)) {
                continue;
            }
            $effective = DateTimeImmutable::createFromFormat(DATE_ATOM, $row['effective_at']);
            if (!$effective || $effective->format(DATE_ATOM) !== $row['effective_at'] || $effective > now()) continue;
            if (isset($row['updated_at'])) {
                $updated = is_string($row['updated_at']) ? DateTimeImmutable::createFromFormat(DATE_ATOM, $row['updated_at']) : false;
                if (!$updated || $updated->format(DATE_ATOM) !== $row['updated_at'] || $updated > now()) continue;
            }

            $approved[$id][$language] = [
                'title' => $language === 'en' ? self::ENGLISH_TITLES[$row['key']] : self::TITLES[$row['key']],
                'url' => $origin.'/legal/'.$id.($language === 'en' ? '?locale=en' : ''),
                'effective' => $effective,
            ] + $row;
        }

        return $approved;
    }

    private function metadata(array $row): array
    {
        return array_intersect_key($row, array_flip([
            'key', 'version', 'title', 'url', 'locale', 'effective_at', 'updated_at', 'sha256',
        ]));
    }
}
