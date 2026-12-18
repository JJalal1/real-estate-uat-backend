<?php

namespace App\Services;

use App\Models\Property;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class GeneralManagerAssistant
{
    public const TOPICS = ['inventory', 'deals', 'finance', 'broker_activity', 'support', 'moderation', 'search_usage', 'operations'];

    public function __construct(
        private readonly ExecutiveMarketStatistics $market,
        private readonly SupportTeamStatistics $support,
        private readonly ReceivableFollowUpService $finance,
    ) {}

    public function answer(User $actor, string $question, ?string $topic, ?string $period, bool $compare): array
    {
        $text = ArabicListingNumber::normalize($question);
        $topic ??= $this->topic($text);
        $period ??= match (true) {
            (bool) preg_match('/شهر|30\s+يوم/u', $text) => '30d',
            (bool) preg_match('/اليوم|هذا\s+اليوم/u', $text) => 'day',
            default => '7d',
        };
        $days = match ($period) { 'day' => 1, '30d' => 30, default => 7 };
        $compare = $compare || preg_match('/مقارنه|قارن|الفتره\s+السابقه|الفرق\s+بين/u', $text) === 1;
        $zone = $topic === 'search_usage' ? 'UTC' : 'Asia/Aden';
        $end = CarbonImmutable::now($zone)->startOfDay()->addDay();
        $start = $end->subDays($days);

        $facts = $this->facts($actor, $topic, $start, $end);
        $comparison = [];
        if ($compare && collect($facts)->contains(fn ($item) => $item['scope'] === 'period')) {
            $previousStart = $start->subDays($days);
            $previous = array_column($this->facts($actor, $topic, $previousStart, $start), null, 'key');
            foreach ($facts as $item) {
                if ($item['scope'] !== 'period' || ! isset($previous[$item['key']])) continue;
                $old = $previous[$item['key']]['value'];
                $comparison[] = [
                    'key' => $item['key'], 'label' => $item['label'], 'unit' => $item['unit'],
                    'previous' => $old, 'current' => $item['value'], 'difference' => round($item['value'] - $old, 2),
                ];
            }
        }

        $observations = [];
        if ($facts === []) {
            $observations[] = 'لم أجد مصدرًا معتمدًا لهذا السؤال. جرّب السؤال عن العقارات أو الصفقات أو الدعم.';
        }
        if ($topic === 'search_usage') {
            $observations[] = 'هذه إحصاءات محاولات المزوّد المسجلة للبحث الذكي والدلالي. سجل البحث اليدوي غير متاح هنا.';
        }
        if ($topic === 'finance') {
            $observations[] = 'المتحصلات هي المدفوعات المؤكدة في النظام. المستحقات القائمة لقطة حالية، والعملات منفصلة.';
        }
        if ($compare && $comparison === [] && $facts !== []) {
            $observations[] = 'المؤشرات المتاحة هنا لقطة حالية أو لا تتوفر لها مقارنة مسجلة في الفترتين.';
        }

        return [
            'topic' => $topic, 'period' => $this->period($start, $end, $zone),
            'previous_period' => $compare ? $this->period($start->subDays($days), $start, $zone) : null,
            'facts' => $facts, 'comparison' => $comparison, 'observations' => $observations,
            'proposals' => match ($topic) {
                'operations', 'support' => ['راجع الحالات المتأخرة والتصعيدات في مساحة التشغيل.'],
                'finance' => ['راجع الدفعات المؤكدة والمستحقات بحسب عملة كل سجل.'],
                'moderation' => ['راجع ملخص البلاغات وحالات الانتظار في لوحة الرقابة.'],
                default => [],
            },
        ];
    }

    private function topic(string $text): ?string
    {
        return match (true) {
            (bool) preg_match('/كلمه\s+المرور|\bSQL\b|احذف|احظر|انشر\s+الاعلان|اعطني\s+المستند/iu', $text) => null,
            (bool) preg_match('/ايراد|مالي|مستحق|سداد|دفعات|محصل/u', $text) => 'finance',
            (bool) preg_match('/رقابه|بلاغ|حجب|محتوي/u', $text) => 'moderation',
            (bool) preg_match('/بحث|ذكاء/u', $text) => 'search_usage',
            (bool) preg_match('/تشغيل|استثناء|متاخر|يحتاج\s+متابعه/u', $text) => 'operations',
            (bool) preg_match('/دعم|مراجعه|مصعد/u', $text) => 'support',
            (bool) preg_match('/نشاط\s+(?:ال)?دلال|اداء\s+(?:ال)?دلال/u', $text) => 'broker_activity',
            (bool) preg_match('/صفق|اتفاق/u', $text) => 'deals',
            (bool) preg_match('/عقار|اعلان|مستخدم|دلال|وسيط|مكتب/u', $text) => 'inventory',
            default => null,
        };
    }

    private function period(CarbonImmutable $start, CarbonImmutable $end, string $zone): array
    {
        return ['from' => $start->toDateString(), 'to' => $end->subDay()->toDateString(), 'timezone' => $zone];
    }

    private function facts(User $actor, ?string $topic, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $facts = [];
        $add = static function (string $key, string $label, int|float $value, string $source,
            string $scope = 'period', ?string $unit = null) use (&$facts): void {
            $facts[] = compact('key', 'label', 'value', 'source', 'scope', 'unit');
        };
        $addCounts = static function (array $values, array $labels, string $source, string $scope = 'period') use ($add): void {
            foreach ($labels as $key => $label) {
                if (is_numeric($values[$key] ?? null)) $add($key, $label, (int) $values[$key], $source, $scope);
            }
        };
        $from = $start->utc();
        $until = $end->utc();

        switch ($topic) {
            case 'inventory':
            case 'deals':
                $market = $this->market->market($from, $until, null);
                if ($topic === 'deals') {
                    $addCounts($market['deals'], ['total' => 'الصفقات المؤكدة', 'sale' => 'صفقات البيع', 'rent' => 'صفقات الإيجار'],
                        'تقرير السوق · الصفقات المؤكدة');
                    break;
                }
                $addCounts($market, ['properties_total' => 'العقارات المسجلة', 'published_properties' => 'العقارات المنشورة والمتاحة',
                    'pending_listing_reviews' => 'الإعلانات قيد المراجعة', 'approved_brokers' => 'الدلالون المعتمدون',
                    'approved_offices' => 'المكاتب المعتمدة'], 'تقرير السوق · المخزون الحالي', 'snapshot');
                $add('users', 'المستخدمون المسجلون', User::query()->where('account_status', '<>', User::STATUS_DELETED)->count(),
                    'الحسابات · باستثناء الحسابات المحذوفة', 'snapshot');
                $add('new_users', 'المستخدمون المسجلون خلال الفترة', User::query()->where('account_status', '<>', User::STATUS_DELETED)
                    ->where('created_at', '>=', $from)->where('created_at', '<', $until)->count(), 'الحسابات · تاريخ التسجيل');
                $add('rejected', 'الإعلانات المرفوضة نهائيًا', Property::query()->where('status', 'rejected')->count(),
                    'حالة الإعلان الحالية', 'snapshot');
                $add('returned', 'الإعلانات المعادة للتصحيح', Property::query()
                    ->where('review_status', 'returned_for_correction')->count(), 'حالة المراجعة الحالية', 'snapshot');
                $add('completed', 'الإعلانات المباعة أو المؤجرة', Property::query()->completed()->count(),
                    'حالة توفر الإعلان الحالية', 'snapshot');
                break;
            case 'broker_activity':
                $addCounts($this->market->reports($from, $until, null), ['conversations' => 'المحادثات العقارية النشطة للدلالين',
                    'sale' => 'صفقات البيع المؤكدة', 'rent' => 'صفقات الإيجار المؤكدة'],
                    'تقرير أداء السوق · أعداد مجمعة');
                break;
            case 'finance':
                $totals = $this->finance->executiveTotals($from, $until);
                foreach ($totals['confirmed'] as $currency => $value) $add('paid_'.$currency, 'المتحصلات المؤكدة',
                    (float) $value, 'متابعة مستحقات المنصة · سجلات السداد المؤكدة', 'period', $currency);
                foreach ($totals['outstanding'] as $currency => $value) $add('due_'.$currency, 'المستحقات القائمة',
                    (float) $value, 'متابعة مستحقات المنصة · الرصيد المتبقي', 'snapshot', $currency);
                break;
            case 'support':
            case 'operations':
                $support = $this->support->forExecutive($actor, $start->toDateString(), $end->subDay()->toDateString(), null)['totals'];
                $addCounts($support, ['received' => 'مهام الدعم المستلمة', 'escalated' => 'المهام المصعّدة',
                    'completed' => 'مهام الدعم المكتملة', 'published' => 'الإعلانات المنشورة خلال الفترة'], 'إحصاءات فريق الدعم');
                $add('overdue', 'مهام الدعم المتأخرة الآن', $support['overdue'], 'إحصاءات فريق الدعم · المواعيد', 'snapshot');
                break;
            case 'moderation':
                $add('reports', 'بلاغات الدعم المستلمة', DB::table('support_tasks')->where('source_type', 'report')
                    ->where('created_at', '>=', $from)->where('created_at', '<', $until)->count(), 'بلاغات مركز الدعم');
                $counts = DB::table('content_moderation_events')->where('is_private', false)
                    ->where('created_at', '>=', $from)->where('created_at', '<', $until);
                $add('moderation_events', 'أحداث رقابة المحتوى العام المسجلة', (clone $counts)->count(), 'سجل رقابة المحتوى العام');
                $add('moderation_reviewed', 'أحداث الفترة ذات قرار بشري', $counts->whereNotNull('human_decision')->count(),
                    'سجل رقابة المحتوى العام · القرارات البشرية');
                break;
            case 'search_usage':
                $usage = DB::table('ai_task_usage')->where('day', '>=', $start->toDateString())->where('day', '<', $end->toDateString())
                    ->whereIn('task', ['search', 'embedding_query'])->groupBy('task')->selectRaw('task, SUM(requests) AS total')->pluck('total', 'task')->all();
                $addCounts($usage, ['search' => 'محاولات Gemini لفهم البحث', 'embedding_query' => 'محاولات التمثيل الدلالي للبحث'],
                    'عداد استخدام الذكاء الاصطناعي · UTC');
                break;
        }
        return $facts;
    }
}
