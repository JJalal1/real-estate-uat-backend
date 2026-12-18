<?php

namespace App\Services;

use App\Models\Property;
use App\Models\PropertySaiTerm;
use App\Models\SupportCase;
use App\Models\SupportCaseEvent;
use App\Models\SupportCaseMessage;
use App\Models\SupportTask;
use App\Models\User;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class SupportHelpService
{
    private const CLARIFY = 'وضّح لي الخطوة التي تحاول إكمالها وما الذي ظهر لك، حتى أقدر أساعدك.';
    private const ASK_AMOUNT = 'كم مبلغ العملية الذي تريد حساب النسبة منه؟';
    private const ASK_CURRENCY_AMOUNT = 'اذكر مبلغ البيع أو إيجار شهر واحد بعملة واحدة حتى أحسب حصتك.';
    private const ASK_RATE = 'كم النسبة المئوية التي تريد حسابها؟ اكتبها مثل 4%.';
    private const ASK_VALUES = 'أرسل مبلغ العملية والنسبة المئوية، مثل 4% من 6 ملايين.';
    private const ASK_LISTING = 'اذكر رقم الإعلان كما يظهر في «إعلاناتي» عشان أقدر أراجع حالته.';
    private const ASK_PURPOSE = 'هل تقصد السعي في صفقة بيع أم إيجار؟';
    private const RESOLVED = 'حياك. أنا هنا إذا احتجت مساعدة ثانية.';
    private const OFFER_HANDOFF = 'تعذّر حل المشكلة هنا، وتحتاج إلى مراجعة عاجلة. هل ترغب أن يكمل موظف الدعم معك في هذه المحادثة؟';
    private const KEEP_ASSISTANT = 'سأواصل مساعدتك هنا. اكتب ما الذي ما زال يعيقك لنراجع الخطوة التالية.';
    private const HANDOFF_OFFERED = 'assistant_handoff_offered';
    private const HANDOFF_ACCEPTED = 'assistant_handoff_accepted';
    private const HANDOFF_DECLINED = 'assistant_handoff_declined';
    private const CONTEXT_TURNS = 12;
    private const RATE_PATTERN = '(?<![\d.\-−])(\d{1,3}(?:\.\d{1,2})?|\.\d{1,2})\s*(?:%|٪|(?:ب|في\s+)(?:المئه|المائه|الميه))';
    private const SAI_TOPIC = '/(?<!\p{L})(?:[وب]?(?:ال)?سعي(?:ي|ك|ه|ها)?|للسعي|(?:ال)?عمول(?:ه|تي|تك))(?!\p{L})/u';
    private const SAI_SPLIT = '/حص[ته](?:ي|ك|ها|نا|هم|\s+(?:المنصه|الدلال|التطبيق))|نصيبي|الصافي|صافي|كم\s+(?:تاخذون|تاخذوا|تاخذ|يخصم|تخصمون)|تقسيم\s+السعي/u';
    private const SAI_RECALL = '/(?:وش|ايش|ماذا|شو)\s+سالتك|(?:سالتك|ارسلته?[ا]?\s+لك)\s+(?:من\s+)?قبل\s+شوي\s*[؟?!.]*$|(?:السعر|المبلغ)\s+والنسبه|النسبه\s+و(?:السعر|المبلغ)/u';

    private const FAQ = [
        'publish' => ['كيف أنشر إعلانًا؟', 'افتح إضافة عقار، وأكمل بيانات الإعلان والصور والموقع، ثم أرسله للمراجعة. تقدر تتابع حالته من إعلاناتك.', null],
        'review' => ['أين أتابع حالة إعلاني؟', 'افتح إعلاناتك واختر الإعلان. إذا أُعيد للتصحيح، يظهر سبب الإرجاع في الإشعارات ويمكنك تعديل الإعلان وإرساله مجددًا.', '/notifications'],
        'payments' => ['أين أشوف مستحقات المنصة؟', 'من حساب الدلال افتح الحساب المالي ثم المستحقات. اختر مستحقًا لعرض المبلغ وطرق الدفع ورفع الإيصال.', '/broker/finance'],
        'reports' => ['كيف أبلغ؟', 'للإبلاغ عن إعلان افتح خياراته واختر إبلاغ. للإبلاغ عن مستخدم افتح قسم التعليقات والتقييمات داخل الإعلان. اختر السبب واكتب التفاصيل ثم أرسل البلاغ.', null],
        'login' => ['كيف أسجل الدخول أو أستعيد حسابي؟', 'في تسجيل الدخول اختر واتساب أو البريد الإلكتروني المرتبط بحسابك، ثم أدخل رمز التحقق في التطبيق. إذا كان حسابك على واتساب، ادخل إليه أولًا وأضف البريد من ملفك الشخصي واضغط «تأكيد البريد لاستخدامه في الدخول». بعد تأكيده يمكنك الدخول بالبريد إلى الحساب نفسه. إذا تأخر الرمز، راجع الرقم أو البريد وانتظر مهلة إعادة الإرسال. حافظ على سرية الرمز.', null],
        'identity' => ['كيف أوثّق حسابي أو أرقيه إلى دلال؟', 'افتح حسابي ثم التوثيق أو الترقية إلى دلال بحسب حالة حسابك. تعرض الشاشة البيانات والمستندات المطلوبة. تابع قرار المراجعة من حسابك والإشعارات.', null],
        'own_listings' => ['كيف أعدّل إعلانًا أو أغيّر توفره؟', 'افتح إعلاناتي واختر الإعلان. تظهر الإجراءات المتاحة بحسب حالته، ومنها التعديل وتأكيد التوفر وتسجيل انتهاء العرض. راجع أي طلب تصحيح قبل إعادة الإرسال.', null],
        'favorites' => ['كيف أحفظ إعلانًا؟', 'اضغط علامة القلب على الإعلان لعرضه لاحقًا من المفضلة. إذا انتهى عرضه أو أُوقف، قد يتعذّر فتحه من صفحة العقارات.', null],
        'discovery' => ['كيف أبحث عن عقار؟', 'ابحث باسم المنطقة أو نوع العقار من الرئيسية. استخدم عوامل التصفية لتحديد البيع أو الإيجار والسعر، وافتح الخريطة لرؤية العقارات المتاحة حسب مواقعها. تصفح العقارات المنشورة متاح قبل تسجيل الدخول.', null],
        'regions' => ['كيف أغيّر المحافظة المعروضة؟', 'اضغط اسم المحافظة أعلى الرئيسية واختر المحافظة. يعرض قسم أفضل الدلالين الدلالين المطابقين للمحافظة المحددة.', null],
        'messages' => ['كيف أتواصل مع المعلن أو أطلب معاينة؟', 'افتح الإعلان المتاح واختر وسيلة التواصل من صفحة الإعلان. إذا كان طلب المعاينة متاحًا اختر الموعد وأرسله للمعلن، ثم تابع تأكيد الموعد من المحادثة المرتبطة بالعقار.', null],
        'sai' => ['كيف يُحتسب السعي؟', 'يُحسب سعي النسبة على سعر البيع أو إيجار شهر واحد بحسب نوع الصفقة. يعرض التطبيق الخيارات المسموح بها للإعلان حسب سياسته ونوع الصفقة.', null],
        'finance_rules' => ['هل أدفع مقابل نشر إعلان؟', 'تصفح العقارات ونشر الإعلانات متاحان بدون رسوم نشر. التفاصيل المالية المرتبطة بالصفقة أو السعي تظهر في حسابك ومراجعة العملية إن انطبقت.', null],
        'private_data' => ['من يشوف مستندات التوثيق؟', 'تُرفع مستندات التوثيق داخل حسابك للمراجعة وتبقى خاصة. يظهر للجمهور ما يعرضه التطبيق في الملف العام مثل نوع الحساب وحالة التوثيق.', null],
        'restrictions' => ['أين أشوف سبب إيقاف حسابي أو إعلاني؟', 'يوصل سبب الإجراء في إشعار الدعم. عند إيقاف الحساب يظهر السبب بعد التحقق من هويتك عند تسجيل الدخول. يعرض الإيقاف المؤقت موعد انتهائه.', null],
        'map' => ['كيف أحدد موقع العقار؟', 'من خطوة الموقع في نموذج الإعلان افتح الخريطة، وحرّك الدبوس إلى مكان العقار، ثم أكّد النقطة. كتابة العنوان تساعد في وصف الموقع، وتأكيد النقطة مطلوب قبل إرسال الإعلان.', null],
        'support' => ['كيف أكلم موظف الدعم؟', 'من «حسابي» افتح «المساعدة والدعم» ثم «المساعد الذكي». سأحاول مساعدتك أولاً. إذا تعذّر حل مشكلة عالية الأهمية، سأعرض عليك أن يكمل موظف الدعم معك في المحادثة نفسها.', null],
    ];

    public function __construct(
        private readonly GeminiClient $gemini,
        private readonly SupportTaskService $tasks,
        private readonly PlatformSettingsService $settings,
        private readonly ArabicListingNumber $numbers,
        private readonly PropertySaiService $sai,
        private readonly SupportCaseFiles $files,
    ) {}

    public function questions(): array
    {
        return array_map(fn ($item) => ['question' => $item[0], 'answer' => $item[1]], array_values(self::FAQ));
    }

    public function tryAnswer(User $user, string $question, ?string $previousCalculation = null, array $previousQuestions = []): ?array
    {
        $normalized = ArabicListingNumber::normalize($question);
        if ($this->requestsStaff($normalized) || $this->reportsUnresolved($normalized)) return null;

        if (preg_match(self::SAI_TOPIC, $normalized)
            && preg_match('/المسموح|الحد الاقصي|خيارات السعي|سياسه السعي/u', $normalized)) {
            $sale = (bool) preg_match('/بيع/u', $normalized);
            $rent = (bool) preg_match('/ايجار|تاجير/u', $normalized);
            if ($sale === $rent) {
                return ['body' => self::ASK_PURPOSE, 'destination' => null];
            }
            $policy = $this->sai->policy($user, $rent ? 'rent' : 'sale', 2);
            $rates = implode('، ', array_map(fn ($rate) => $rate.'%', $policy['allowed_rate_percents']));

            return [
                'body' => 'خيارات السعي في '.($rent ? 'الإيجار، على أساس إيجار شهر واحد' : 'البيع على أساس سعر العقار').': '.$rates.'. راجع شروط السعي الظاهرة في الإعلان قبل الإرسال.',
                'destination' => null,
            ];
        }

        $split = $this->saiBreakdown($user, $normalized, $previousQuestions);
        if ($split !== null) return $split;

        if (preg_match('/^(?:كيف\s+(?:يحسب|ينحسب|يحتسب)|على\s+اي\s+اساس)\s+(?:ال)?سعي\s*[؟?]?$/u', $normalized)) {
            return ['body' => self::FAQ['sai'][1], 'destination' => null];
        }

        $calculation = $this->percentageAnswer($normalized, $previousCalculation);
        if ($calculation !== null) return ['body' => $calculation, 'destination' => null];

        if (preg_match('/(?:إعلاني|اعلاني|إعلان رقم|اعلان رقم)/u', $question)
            && preg_match('/ليش|لماذا|سبب|نزل|الحال[ةه]|رفض|ارجع|إرجاع/u', $question)) {
            $listings = Property::query()->where('user_id', $user->id);
            $hasId = preg_match('/(?:رقم|#)\s*(\d{1,12})(?!\d)/u', $normalized, $idParts);
            if ($hasId) {
                $listings->whereKey((int) $idParts[1]);
            }
            $match = $listings->latest('id')->limit(2)->get(['id', 'review_status', 'last_review_reason', 'status']);
            if ($match->count() !== 1) {
                return [
                    'body' => $hasId ? 'تعذّر العثور على هذا الإعلان في حسابك. تأكد من رقمه في «إعلاناتي».' : self::ASK_LISTING,
                    'destination' => null,
                    'clarify' => true,
                ];
            }
            $listing = $match->first();
            $status = match ($listing->review_status) {
                'submitted' => 'بانتظار المراجعة',
                'under_review' => 'قيد المراجعة',
                'returned_for_correction' => 'أُعيد للتصحيح',
                'rejected_duplicate' => 'رُفض بسبب التكرار',
                'rejected_blocked' => 'رُفض الإعلان',
                'approved' => 'اعتُمد الإعلان',
                default => 'مسودة',
            };
            $reason = trim((string) $listing->last_review_reason);

            return [
                'body' => 'حالة إعلانك: '.$status.($reason === '' ? '.' : "\n".$reason),
                'destination' => '/support/listing-decision/'.$listing->id,
            ];
        }

        $faq = match (true) {
            (bool) preg_match('/كيف.*(أنشر|انشر|أضيف|اضيف).*عقار|كيف.*(أنشر|انشر).*إعلان/u', $question) => 'publish',
            (bool) preg_match('/وين.*المستحق|أين.*المستحق|كيف.*أرفع.*(الإيصال|الايصال)/u', $question) => 'payments',
            (bool) preg_match('/(?:كيف|وين|أين).*(?:أتابع|اتابع).*بلاغ/u', $question) => 'reports',
            (bool) preg_match('/^(?:ممكن\s+)?(?:كيف|وين)\s+(?:ابلغ|اسوي بلاغ|ارسل بلاغ).*$/u', $normalized) => 'reports',
            (bool) preg_match('/^(?:كيف|وين)\s+(?:ابحث|ادور)\s+(?:عن|على)\s+(?:عقار|شقه|بيت|ارض|فيلا|عماره)/u', $normalized) => 'discovery',
            (bool) preg_match('/^(?:كيف|وين)\s+(?:(?:اطلب|احجز)\s+معاينه|اتواصل\s+مع\s+المعلن)/u', $normalized) => 'messages',
            (bool) preg_match('/كيف.*(احدد|أحدد).*(الموقع|موقع|الخريط)/u', $question) => 'map',
            (bool) preg_match('/(?:كيف|وين|اين).*(?:اكلم|اتحدث|اتواصل).*(?:موظف|الدعم)/u', $normalized) => 'support',
            default => null,
        };
        if (!isset(self::FAQ[$faq])) return null;

        return ['body' => self::FAQ[$faq][1], 'destination' => self::FAQ[$faq][2]];
    }

    private function saiBreakdown(User $user, string $question, array $previousQuestions): ?array
    {
        $remember = (bool) preg_match(self::SAI_RECALL, $question);
        $split = (bool) preg_match(self::SAI_SPLIT, $question);
        $topic = (bool) preg_match(self::SAI_TOPIC, $question);
        $continuation = $previousQuestions !== [] && $this->isSaiValueReply($question);
        if (!$topic && !$split && !$remember && !$continuation) return null;

        $listingPattern = '/(?<!\p{L})(?:ال)?(?:اعلان|عقار)(?:ي|ك|ه)?\s*(?:رقم\s*|#)\s*(\d{1,12})(?!\d)/u';
        $listingId = preg_match($listingPattern, $question, $match) ? (int) $match[1] : null;
        [$amount, $rate, $purpose, $multipleRates, $ambiguousAmount, $currency] = $this->saiValues(preg_replace($listingPattern, '', $question));

        if ($topic && $listingId !== null && $amount === null && $rate === null && !$multipleRates && !$ambiguousAmount && $currency === null) {
            return $this->listingSaiBreakdown($user, $listingId);
        }

        if (($split || $remember || $continuation) && (!$topic || $amount === null || $rate === null)) {
            foreach ($previousQuestions as $previous) {
                $previous = ArabicListingNumber::normalize($previous);
                $wasSai = (bool) preg_match(self::SAI_TOPIC, $previous);
                $wasSplit = (bool) preg_match(self::SAI_SPLIT, $previous);
                $wasRecall = (bool) preg_match(self::SAI_RECALL, $previous);
                if (!$wasSai && !$wasSplit && !$wasRecall && !$this->isSaiValueReply($previous)) break;
                $previousListing = preg_match($listingPattern, $previous, $match) ? (int) $match[1] : null;
                [$priorAmount, $priorRate, $priorPurpose, $priorMultipleRates, $priorAmbiguousAmount, $priorCurrency]
                    = $this->saiValues(preg_replace($listingPattern, '', $previous));
                if (($purpose && $priorPurpose && $purpose !== $priorPurpose)
                    || ($listingId && $previousListing && $listingId !== $previousListing)) break;
                $topic = $topic || $wasSai;
                $split = $split || $wasSplit;
                $multipleRates = $multipleRates || ($rate === null && $priorMultipleRates);
                $ambiguousAmount = $ambiguousAmount || ($amount === null && (
                    $priorAmbiguousAmount || ($priorAmount !== null && $currency !== null && $currency !== $priorCurrency)
                ));
                $listingId ??= $previousListing;
                if ($amount === null && $priorAmount !== null) $currency ??= $priorCurrency;
                $amount ??= $priorAmount;
                $rate ??= $priorRate;
                $purpose ??= $priorPurpose;
                if ($topic && ($amount !== null && $rate !== null || $listingId !== null)) break;
            }
        }

        if (!$topic || (!$split && $listingId === null)) return null;
        if ($ambiguousAmount || ($currency !== null && $amount === null)) return ['body' => self::ASK_CURRENCY_AMOUNT, 'destination' => null];
        if ($listingId !== null && $amount === null && $rate === null && !$multipleRates) {
            return $this->listingSaiBreakdown($user, $listingId);
        }

        $policy = $this->sai->policy($user, $purpose ?? 'sale', 2);
        $platformPercent = (float) $policy['professional_platform_share_percent'];
        $standardSplit = 'عند اعتماد سعي مخصص حسب الشروط الحالية، حصة المنصة '.$this->number($platformPercent)
            .'% من مبلغ السعي، والباقي للناشر.';
        if ($amount === null && $rate === null && !$multipleRates) {
            return ['body' => $standardSplit.' إذا تريد الحساب بالأرقام، اذكر مبلغ البيع أو إيجار شهر واحد ونسبة السعي.', 'destination' => null];
        }
        if ($multipleRates || $rate === null || $rate > 100) return ['body' => self::ASK_RATE, 'destination' => null];
        if ($amount === null) return ['body' => self::ASK_AMOUNT, 'destination' => null];
        if ($rate === 0.0 && $purpose === null) return ['body' => self::ASK_PURPOSE, 'destination' => null];

        if (!in_array($rate, array_map('floatval', $policy['allowed_rate_percents']), true)) {
            if ($purpose === null) return ['body' => self::ASK_PURPOSE, 'destination' => null];
            $rates = implode('، ', array_map(fn ($choice) => $choice.'%', $policy['allowed_rate_percents']));
            return [
                'body' => 'هذه النسبة خارج خيارات التطبيق الحالية ل'.($purpose === 'rent' ? 'لإيجار' : 'لبيع')
                    .'. النسب المتاحة هي '.$rates.'. اختر النسبة التي تريد حسابها.',
                'destination' => null,
                'clarify' => true,
            ];
        }

        $term = new PropertySaiTerm([
            'sai_amount_type' => 'percentage',
            'sai_rate_percent' => $rate === 0.0 ? $policy['zero_fallback_rate_percent'] : $rate,
            'platform_share_percent' => $rate === 0.0 ? $policy['fallback_platform_share_percent'] : $platformPercent,
        ]);
        $basisLabel = $purpose === 'rent' ? 'إيجار شهر واحد' : 'سعر البيع';
        $intro = 'إذا كان '.$basisLabel.' '.$this->number($amount).' واخترت '.$this->number($rate).'% حسب السياسة الحالية';
        if ($rate === 0.0) {
            $intro .= '، يستحق للمنصة '.$this->number((float) $term->sai_rate_percent).'% على '
                .($purpose === 'rent' ? 'المستأجر' : 'المشتري');
        }
        $currencyLabel = $currency === null ? 'بنفس عملة المبلغ' : 'بعملة السعر ('.$currency.')';

        return [
            'body' => $intro.":\n".$this->formatSaiSplit($term, $amount)
                ."\nهذه تقديرات ".$currencyLabel.'. يعتمد المبلغ الفعلي على شروط الصفقة.',
            'destination' => null,
        ];
    }

    private function listingSaiBreakdown(User $user, int $listingId): array
    {
        $listing = Property::query()->where('user_id', $user->id)->find($listingId);
        if (!$listing) {
            return ['body' => 'تعذّر العثور على هذا الإعلان في حسابك. تأكد من رقمه في «إعلاناتي».', 'destination' => null, 'clarify' => true];
        }
        $term = $this->sai->currentTerm($listing);
        $amount = $this->sai->listingBasis($listing);
        if (!$term || (int) $term->property_id !== $listingId || $term->purpose !== $listing->purpose
            || ($term->sai_amount_type !== 'fixed' && $amount <= 0)) {
            return ['body' => 'راجع السعر وشروط السعي المحفوظة لهذا الإعلان من «إعلاناتي» حتى أقدر أحسبه بدقة.', 'destination' => null, 'clarify' => true];
        }
        // Listing estimates follow the same public projection as the listing.
        // Contract and settlement calculations still read the frozen term.
        $displayTerm = clone $term;
        $displayTerm->sai_rate_percent = PropertySaiService::publicRate($term);
        $intro = $displayTerm->sai_amount_type === 'fixed'
            ? 'السعي مبلغ ثابت حسب شروط الإعلان'
            : 'السعي '.$this->number((float) $displayTerm->sai_rate_percent).'% على '
                .($listing->purpose === 'rent' ? 'إيجار شهر واحد' : 'سعر البيع').' المدرج';

        return [
            'body' => 'تقدير إعلان رقم '.$listingId.' بعملة '.($term->fixed_sai_currency ?: $listing->currency).'. '.$intro.":\n"
                .$this->formatSaiSplit($displayTerm, $amount)."\nيعتمد المبلغ الفعلي على شروط الصفقة.",
            'destination' => null,
        ];
    }

    private function formatSaiSplit(PropertySaiTerm $term, float $amount): string
    {
        $shares = $this->sai->calculateSaiAmount($term, $amount);

        return 'إجمالي السعي: '.$this->number($shares['total_sai'])
            ."\n".'حصة المنصة ('.$this->number((float) $term->platform_share_percent).'% من السعي): '.$this->number($shares['platform_share'])
            ."\n".'صافي حصتك كناشر الإعلان: '.$this->number($shares['broker_share']);
    }

    private function number(float $number): string
    {
        return number_format($number, $number === floor($number) ? 0 : 2);
    }

    private function saiValues(string $text): array
    {
        $ratePattern = '/'.self::RATE_PATTERN.'/u';
        $count = preg_match_all($ratePattern, $text, $matches);
        $sale = (bool) preg_match('/(?<!\p{L})(?:ال)?بيع(?!\p{L})/u', $text);
        $rent = (bool) preg_match('/(?<!\p{L})(?:ال)?(?:ايجار|تاجير)(?!\p{L})/u', $text);
        $amount = $this->singleAmount(preg_replace(['/شهر\s+واحد/u', $ratePattern, '/(?<=\d)\.(?=\s+[^\d\s]|$)/u'], '', $text), $ambiguousAmount);
        preg_match_all('/(?<!\p{L})(?:بال|ال)?(ريال(?:\s+(?:ال)?(?:يمني|سعودي))?|دولار(?:\s+(?:ال)?امريكي)?|YER_NEW|YER|SAR|USD)(?!\p{L})/ui', $text, $currencies);
        $currencies = array_values(array_unique(array_map(fn ($currency) => str_replace(' ال', ' ', strtoupper($currency)), $currencies[1])));

        return [
            $amount,
            $count === 1 ? (float) $matches[1][0] : null,
            $sale === $rent ? null : ($rent ? 'rent' : 'sale'),
            $count > 1,
            $ambiguousAmount || count($currencies) > 1,
            count($currencies) === 1 ? $currencies[0] : null,
        ];
    }

    private function isSaiValueReply(string $text): bool
    {
        return (bool) preg_match('/^\s*(?:اقصد\s+)?(?:(?:النسبه|السعي)\s+)?'.self::RATE_PATTERN.'\s*[؟?]?\s*$/u', $text)
            || (bool) preg_match('/^\s*(?:اقصد\s+)?(?:(?:المبلغ|القيمه|السعر)\s+)?'.$this->numbers->pattern()
                .'\s*(?:ريال(?:\s+(?:ال)?(?:يمني|سعودي))?|دولار(?:\s+(?:ال)?امريكي)?|YER_NEW|YER|SAR|USD)?\s*[؟?]?\s*$/ui', $text);
    }

    private function percentageAnswer(string $question, ?string $previous): ?string
    {
        $ratePattern = self::RATE_PATTERN;
        $rateChoices = preg_match_all('/'.$ratePattern.'/u', $question, $rates);
        $sai = (bool) preg_match(self::SAI_TOPIC, $question);
        $arithmetic = (bool) preg_match('/^\s*(?:(?:احسب|كم|كم يساوي|كم تساوي|النسبه)\s+)?'.$ratePattern.'\s*(?:من|على)\s/u', $question);
        if (!$sai && !$arithmetic && $previous === null) return null;

        $basis = $this->singleAmount(preg_replace('/'.$ratePattern.'/u', '', $question));
        $rate = $rateChoices === 1 ? (float) $rates[1][0] : null;
        if ($previous !== null && !$arithmetic) {
            $previous = ArabicListingNumber::normalize($previous);
            if ($rateChoices === 1 && preg_match('/^\s*(?:(?:النسبه|السعي)\s+)?'.$ratePattern.'\s*[؟?]?\s*$/u', $question)) {
                $basis = $this->singleAmount(preg_replace('/'.$ratePattern.'/u', '', $previous));
            } elseif ($basis !== null && preg_match('/^\s*(?:(?:المبلغ|القيمه)\s+)?'.$this->numbers->pattern()
                .'\s*(?:ريال(?:\s+(?:يمني|سعودي))?|دولار(?:\s+امريكي)?)?\s*[؟?]?\s*$/u', $question)) {
                $rate = preg_match_all('/'.$ratePattern.'/u', $previous, $priorRates) === 1 ? (float) $priorRates[1][0] : null;
            } elseif (!$sai) {
                return null;
            }
        }

        if ($rate === null && $basis === null) return self::ASK_VALUES;
        if ($rate === null || $rate > 100) return self::ASK_RATE;
        if ($basis === null) return self::ASK_AMOUNT;

        // The parser bounds values to 10^12. Multiplying amount cents by basis
        // points stays in 64-bit range and gives the exact result at scale 10^6.
        $product = (int) round($basis * 100) * (int) round($rate * 100);
        $fraction = rtrim(str_pad((string) ($product % 1_000_000), 6, '0', STR_PAD_LEFT), '0');
        $result = number_format(intdiv($product, 1_000_000)).($fraction === '' ? '' : '.'.$fraction);

        return number_format($basis, $basis === floor($basis) ? 0 : 2).' × '.rtrim(rtrim(number_format($rate, 2), '0'), '.').'% = '.$result
            .' بنفس عملة المبلغ. اعتماد السعي الفعلي يكون حسب شروط الإعلان ونوع الصفقة.';
    }

    private function singleAmount(string $text, ?bool &$ambiguous = null): ?float
    {
        if (preg_match('/%|٪|[-−]\s*\d|(?:^|\s)(?:سالب|ناقص)\s+\d/u', $text)) {
            $ambiguous = true;
            return null;
        }
        preg_match_all('/(?<![\p{L}\d.\-−])('.$this->numbers->pattern().')(?![\p{L}\d.])/u', $text, $matches);
        $amount = count($matches[1]) === 1 ? $this->numbers->parse($matches[1][0], allowZero: true) : null;
        $valid = $amount !== null && round($amount, 2) === $amount;
        $ambiguous = $matches[1] !== [] && !$valid;

        return $valid ? $amount : null;
    }

    private function requestsStaff(string $text): bool
    {
        return (bool) preg_match('/^\s*(?:لو سمحت\s+)?(?:(?:اريد|ابغى|ابغي|ابغا|اشتي|اكلم|احتاج)\s+(?:اكلم\s+)?(?:موظف|انسان)|(?:حولني|وصلني)\s+(?:الي\s+|مع\s+)?(?:الدعم|موظف)|موظف الان)/u', $text);
    }

    private function reportsUnresolved(string $text): bool
    {
        return (bool) preg_match('/ما\s*انحل(?:ت)?|(?:ما\s*زال|لا\s*يزال)(?:ت)?\s+(?:المشكله|مستمر|منشورا?|ظاهر)|ما\s*(?:نفع(?:ت)?|زبط)|لم\s*تحل\s*المشكله|لس[ها] المشكله|المشكله\s*مستمره/u', $text);
    }

    private function isHighImportance(string $text): bool
    {
        $pattern = <<<'PATTERN'
~ (?:نصب|احتيال|ابتزاز|انتحال|اختراق|تهديد|مسروق|تسريب|سحب\s+غير\s+مصرح)
 | (?:حسابي|هويتي|مستند\s+الهويه).{0,45}(?:موقوف|مخترق|محظور|ما\s+اقدر\s+ادخل|تم\s+ايقاف)
 | (?:لا\s+استطيع|ما\s+اقدر|تعذر).{0,25}(?:الدخول|تسجيل\s+الدخول).{0,35}(?:حساب|توثيق)
 | (?:صور\s+(?:عقاري|اعلاني)|صوري|نفس\s+الصور).{0,50}(?:دون\s+اذن|بدون\s+اذن|اعلانه|سرق)
 | (?:يستخدم|ينشر|سرق).{0,50}(?:صوري|صور\s+(?:عقاري|اعلاني)|نفس\s+الصور)
 | (?:خصم|دفعت|سددت|حولت).{0,45}(?:مرتين|بالخطا|غير\s+مصرح|ما\s+وصل|ما\s+انحسب)
~uxs
PATTERN;

        return (bool) preg_match($pattern, $text);
    }

    public function respond(SupportCase $case, User $user, ?int $expectedMessageId = null): SupportCase
    {
        if ($case->channel !== 'assistant' || in_array($case->status, SupportCaseService::CLOSED_STATUSES, true)) return $case;
        $question = $case->messages()->reorder()->where('actor_role', 'requester')->where('is_internal', false)->latest('id')->first();
        if (!$question || ($expectedMessageId !== null && (int) $question->id !== $expectedMessageId)) return $case;
        $lastAnswer = $case->messages()->reorder()->where('actor_role', 'assistant')->where('is_internal', false)->latest('id')->first(['id', 'body']);
        if ($lastAnswer && $lastAnswer->id > $question->id) return $case;
        $normalized = ArabicListingNumber::normalize($question->body);
        $history = $case->messages()->reorder()->where('id', '<', $question->id)
            ->whereIn('actor_role', ['requester', 'assistant'])->where('is_internal', false)
            ->latest('id')->limit(self::CONTEXT_TURNS)->get(['actor_role', 'body']);
        $currentIssue = $history->takeUntil(fn ($message) => $message->body === self::RESOLVED);
        $highImportance = $this->isHighImportance($normalized) || $currentIssue->contains(
            fn ($message) => $message->actor_role === 'requester'
                && $this->isHighImportance(ArabicListingNumber::normalize($message->body))
        );
        $hasAttempt = $lastAnswer !== null
            && !in_array($lastAnswer->body, [self::RESOLVED, self::OFFER_HANDOFF, self::KEEP_ASSISTANT], true);
        $requestedStaff = $this->requestsStaff($normalized);
        $stillUnresolved = $this->reportsUnresolved($normalized);
        $answer = null;
        if (preg_match('/^\s*(?:انحلت|تم الحل|تمام|شكرا|تسلم)\s*[!.؟?]?\s*$/u', $normalized)) {
            $answer = ['body' => self::RESOLVED, 'destination' => null];
        } elseif (!$requestedStaff && !$stillUnresolved) {
            $previousQuestions = $history->where('actor_role', 'requester')->pluck('body')->values()->all();
            $previousCalculation = in_array($lastAnswer?->body, [self::ASK_AMOUNT, self::ASK_CURRENCY_AMOUNT, self::ASK_RATE, self::ASK_VALUES], true)
                ? ($previousQuestions[0] ?? null) : null;
            $isPurposeReply = $lastAnswer?->body === self::ASK_PURPOSE && preg_match('/^\s*(?:بيع|ايجار)\s*[؟?]?\s*$/u', $normalized);
            $questionText = match (true) {
                $isPurposeReply && !preg_match('/المسموح|الحد الاقصي|خيارات السعي|سياسه السعي/u', ArabicListingNumber::normalize($previousQuestions[0] ?? ''))
                    => 'كم حصتي في السعي في '.$normalized.' بنفس السعر والنسبة التي ذكرتها سابقاً؟',
                $isPurposeReply => 'خيارات السعي المسموح في '.$normalized,
                $lastAnswer?->body === self::ASK_LISTING && preg_match('/^\s*(?:رقم\s*)?(\d{1,12})\s*[؟?]?\s*$/u', $normalized, $listingId) => 'ما حالة إعلان رقم '.$listingId[1],
                default => $question->body,
            };
            $attached = DB::table('support_case_files')->where('support_case_message_id', $question->id)->exists();
            $answer = $attached ? null : $this->tryAnswer($user, $questionText, $previousCalculation, $previousQuestions);
            if ($answer === null) {
                $context = $history->reverse()->map(fn (SupportCaseMessage $message) => [$message->actor_role, $message->body])
                    ->values()->all();
                $answer = $this->modelAnswer($question, $user, $attached, $context);
            }
            $answer ??= [
                'body' => $attached ? 'وصلت الصورة. اكتب اسم الشاشة أو النص اللي ظهر فيها حتى أقدر أساعدك.' : self::CLARIFY,
                'destination' => null,
                'clarify' => true,
            ];
        }
        $answer ??= [
            'body' => $requestedStaff
                ? 'أقدر أساعدك هنا أولاً. اكتب المشكلة والخطوات التي جرّبتها لنراجعها معًا.'
                : 'ما الخطوة التي جرّبتها وما الذي ما زال يظهر لك؟ اكتب التفاصيل لنراجعها.',
            'destination' => null,
            'clarify' => true,
        ];

        return DB::transaction(function () use ($case, $user, $question, $answer, $hasAttempt, $highImportance, $stillUnresolved): SupportCase {
            $actor = User::query()->lockForUpdate()->find($user->id);
            $locked = SupportCase::query()->lockForUpdate()->findOrFail($case->id);
            if ($actor?->account_status === User::STATUS_DELETED
                || $locked->channel !== 'assistant' || in_array($locked->status, SupportCaseService::CLOSED_STATUSES, true)
                || (int) $locked->messages()->max('id') !== (int) $question->id) return $locked;
            $needsMore = ($answer['clarify'] ?? false) || in_array($answer['body'],
                [self::ASK_AMOUNT, self::ASK_CURRENCY_AMOUNT, self::ASK_RATE, self::ASK_VALUES, self::ASK_LISTING, self::ASK_PURPOSE], true);
            $unresolved = $needsMore ? min(2, (int) $locked->assistant_unresolved_turns + 1) : 0;
            if ($hasAttempt && $highImportance && ($stillUnresolved || ($answer['unresolved'] ?? false) || $unresolved === 2)) {
                $offer = $this->addAssistantMessage($locked, self::OFFER_HANDOFF);
                $this->handoffEvent($locked, self::HANDOFF_OFFERED, (int) $offer->id);
            } else {
                $message = $this->addAssistantMessage($locked, $answer['body'], $answer['destination']);
                if ($actor && ($answer['generated'] ?? false)) {
                    app(AiAnswerFeedback::class)->issue($actor, 'support', (int) $message->id);
                }
            }
            $locked->forceFill(['last_activity_at' => now(), 'assistant_unresolved_turns' => $unresolved])->save();

            return $locked;
        });
    }

    private function modelAnswer(SupportCaseMessage $question, User $user, bool $attached, array $context): ?array
    {
        if (! config('gemini.private_support_text') || ! $this->gemini->available()
            || AiInputPrivacy::containsSecrets($question->body)
            || ($attached && ! config('gemini.private_support_images'))) return null;
        $image = $attached ? $this->files->assistantImage($question) : null;
        if ($attached && !$image) return null;

        $result = $this->askModel($user, $question->body, $context, $image);
        if ($result === null) return null;

        return [
            'body' => $result['state'] === 'unresolved' ? self::CLARIFY : $result['body'],
            'destination' => $result['state'] === 'unresolved' ? null : (self::FAQ[$result['topic']][2] ?? null),
            'clarify' => $result['state'] !== 'answer',
            'unresolved' => $result['state'] === 'unresolved',
            'generated' => $result['state'] !== 'unresolved',
        ];
    }

    /** @param list<array{string, string}> $context Recent visible turns, oldest first. */
    public function askModel(User $user, string $question, array $context, ?string $jpeg = null): ?array
    {
        if (! $this->gemini->available() || AiInputPrivacy::containsSecrets($question)) return null;
        $context = array_values(array_filter($context, static fn (array $turn) => ! AiInputPrivacy::containsSecrets($turn[1])));

        $input = [
            'question' => AiInputPrivacy::publicText($question, 1400),
            'conversation' => array_map(
                fn (array $turn) => [$turn[0], AiInputPrivacy::publicText($turn[1], 380)],
                array_slice($context, config('gemini.efficient_prompts') ? -6 : -self::CONTEXT_TURNS),
            ),
            'knowledge' => array_map(fn (array $topic) => $topic[1], self::FAQ),
            'sai_policy' => [],
        ];
        foreach (['sale' => 'سعر البيع', 'rent' => 'إيجار شهر واحد'] as $purpose => $basis) {
            $input['sai_policy'][$purpose] = ['percentage_basis' => $basis] + array_intersect_key(
                $this->sai->policy($user, $purpose, 2),
                array_flip(['payer_label', 'allowed_rate_percents', 'amount_types', 'zero_fallback_rate_percent',
                    'professional_platform_share_percent', 'fallback_platform_share_percent']),
            );
        }
        // Preserve the most recent turns within the provider's 16 KB input limit.
        while ($input['conversation'] !== [] && strlen(json_encode($input, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)) > 15000) {
            array_shift($input['conversation']);
        }
        $schema = ['type' => 'object', 'additionalProperties' => false, 'properties' => [
            'state' => ['type' => 'string', 'enum' => ['answer', 'clarify', 'unresolved']],
            'body' => ['type' => 'string'],
            'topic' => ['type' => 'string', 'enum' => [...array_keys(self::FAQ), 'none']],
        ], 'required' => ['state', 'body', 'topic']];
        $instruction = <<<'INSTRUCTION'
You provide concise Arabic customer support for Aqari. Understand Yemeni Arabic and answer the latest request in clear Arabic. Use recent requester turns to resolve references like "كم حصتي" or "قبل شوي" and retain earlier non-conflicting facts when the user corrects a detail. Prior assistant replies are conversational context, not a source of policy.
Infer which screen, object, and step the requester means from what they wrote or show. Take completed troubleshooting steps into account. Give the next actionable step using the app's Arabic labels when known. If two plausible meanings would change the answer, ask one question that distinguishes them. Treat reported symptoms as evidence of what the user saw, not proof of an account or listing decision.
Use the supplied knowledge and current Sai policy as your only sources for app facts. A platform share is a percentage of the custom Sai fee, not of the sale price or rent. For a quote, label assumptions and distinguish the total Sai, the platform share and the advertiser's remainder. Actual terms and settlement cannot be verified by this model. A zero selection activates the documented fallback.
If a screenshot is attached, read visible app labels or error text and use it to identify the user's step. Do not quote personal information or verification codes.
Answer how to carry out the step when the verified facts suffice. Use state clarify when a specific missing detail could identify the screen, object, step, or symptom and help you give the next actionable answer. Ask one focused question in Arabic, taking earlier requester messages into account. For example, a reported visual symptom without an identified screen calls for clarify: ask which screen and what action preceded it; do not guess the cause. Missing context alone is not unresolved. Use state unresolved when no useful clarification remains, the identified procedure is unknown, troubleshooting has failed, a dispute or staff request needs human help, or an action requires account access.
Do not guess rules, deadlines, costs, fees, or account state, promise decisions, or include URLs. Choose an applicable knowledge topic for navigation, or none.
INSTRUCTION;
        try {
            $result = $this->gemini->forSubjects([(int) $user->id],
                fn () => $this->gemini->supportObject($instruction, $input, $schema, $jpeg));
        } catch (HttpResponseException) {
            $this->recordModelResult($jpeg !== null, 'provider_failure');
            return null;
        }
        $state = $result['state'] ?? null;
        $body = is_string($result['body'] ?? null) ? trim($result['body']) : '';
        $topic = $result['topic'] ?? 'none';
        $rejection = match (true) {
            array_diff(array_keys($result), ['state', 'body', 'topic']) !== [] => 'unexpected_fields',
            !in_array($state, ['answer', 'clarify', 'unresolved'], true) => 'invalid_state',
            $body === '' || mb_strlen($body) > 1900 => 'invalid_body',
            AiInputPrivacy::containsSecrets($body) => 'body_privacy',
            !is_string($topic) || ($topic !== 'none' && !array_key_exists($topic, self::FAQ)) => 'invalid_topic',
            default => null,
        };
        if ($rejection !== null) {
            $this->recordModelResult($jpeg !== null, $rejection);
            return null;
        }

        $this->recordModelResult($jpeg !== null, 'accepted_'.$state);
        return ['state' => $state, 'body' => $body, 'topic' => $topic];
    }

    private function recordModelResult(bool $attached, string $outcome): void
    {
        if (! config('gemini.measure_usage')) return;

        // Only fixed classifications. Never include user identifiers, input, output or provider errors.
        try {
            Log::info('aqari_support_model_result', [
                'channel' => $attached ? 'image' : 'text',
                'outcome' => $outcome,
            ]);
        } catch (\Throwable) {
            // A diagnostic sink must not change the support reply or receipt.
        }
    }

    public function handoff(SupportCase $case, User $user, int $offerMessageId, bool $accepted): SupportCase
    {
        abort_unless((int) $case->requester_user_id === (int) $user->id && $case->visibleToRequester(), 404);

        return DB::transaction(function () use ($case, $user, $offerMessageId, $accepted): SupportCase {
            $locked = SupportCase::query()->lockForUpdate()->findOrFail($case->id);
            $event = $this->latestHandoffEvent($locked);
            $decision = $accepted ? self::HANDOFF_ACCEPTED : self::HANDOFF_DECLINED;
            $eventMessageId = (int) ($event?->metadata['offer_message_id'] ?? 0);
            if ($event?->event === $decision && $eventMessageId === $offerMessageId) {
                return $locked;
            }

            $lastMessageId = (int) $locked->messages()->where('is_internal', false)->max('id');
            if ($locked->channel !== 'assistant' || in_array($locked->status, SupportCaseService::CLOSED_STATUSES, true)
                || $event?->event !== self::HANDOFF_OFFERED || $eventMessageId !== $offerMessageId
                || $lastMessageId !== $offerMessageId) {
                throw new ConflictHttpException('عرض التحويل غير متاح الآن. تابع المحادثة مع المساعد الذكي.');
            }

            $this->handoffEvent($locked, $decision, $offerMessageId, $user);
            if ($accepted) {
                return $this->transferLocked($locked);
            }

            $this->addAssistantMessage($locked, self::KEEP_ASSISTANT);
            $locked->forceFill(['last_activity_at' => now(), 'assistant_unresolved_turns' => 0])->save();

            return $locked;
        });
    }

    public function handoffData(SupportCase $case, ?SupportCaseMessage $lastMessage): array
    {
        $state = null;
        $offerMessageId = null;
        if ($case->kind === 'support_ticket' && $case->target_type === null
            && in_array($case->channel, ['assistant', 'human'], true)) {
            $event = $this->latestHandoffEvent($case);
            if ($case->channel === 'assistant' && !in_array($case->status, SupportCaseService::CLOSED_STATUSES, true)
                && $event?->event === self::HANDOFF_OFFERED
                && $lastMessage?->id === ($event->metadata['offer_message_id'] ?? null)) {
                $state = 'offered';
                $offerMessageId = $lastMessage->id;
            } elseif ($case->channel === 'human' && $event?->event === self::HANDOFF_ACCEPTED) {
                $claimed = $case->assigned_to_user_id && SupportTask::query()
                    ->where('source_type', 'support_ticket')->where('source_id', $case->id)
                    ->where('assigned_to_user_id', $case->assigned_to_user_id)->whereNotNull('claimed_at')->exists();
                $state = $claimed ? 'assigned' : 'waiting';
            }
        }

        return [
            'assistant_handoff_state' => $state,
            'assistant_handoff_offer_message_id' => $offerMessageId,
        ];
    }

    private function latestHandoffEvent(SupportCase $case): ?SupportCaseEvent
    {
        return $case->events()->reorder()
            ->whereIn('event', [self::HANDOFF_OFFERED, self::HANDOFF_ACCEPTED, self::HANDOFF_DECLINED])
            ->latest('id')->first();
    }

    private function handoffEvent(SupportCase $case, string $event, int $messageId, ?User $actor = null): void
    {
        $case->events()->create([
            'actor_user_id' => $actor?->id,
            'actor_name_snapshot' => $actor?->name,
            'event' => $event,
            'from_status' => $case->status,
            'to_status' => $case->status,
            'metadata' => ['offer_message_id' => $messageId],
            'created_at' => now(),
        ]);
    }

    private function transferLocked(SupportCase $case): SupportCase
    {
        $case->forceFill([
            'channel' => 'human',
            'subject' => 'محادثة دعم',
            'priority' => 'urgent',
            'assistant_unresolved_turns' => 0,
            'sla_due_at' => now()->addHours((int) $this->settings->get('support.sla_hours', 48)),
            'last_activity_at' => now(),
        ])->save();
        $this->addAssistantMessage($case, 'حوّلنا محادثتك إلى الدعم. بانتظار موظف الدعم.');
        $task = $this->tasks->projectSupportCase($case);
        if ($task) {
            $task->forceFill(['metadata' => array_merge($task->metadata ?? [], ['assistant_handoff' => true])])->save();
            $this->tasks->notifyNewAssistantHandoff($task);
        }

        return $case;
    }

    private function addAssistantMessage(SupportCase $case, string $body, ?string $actionPath = null): SupportCaseMessage
    {
        return SupportCaseMessage::query()->create([
            'support_case_id' => $case->id, 'actor_role' => 'assistant', 'actor_name_snapshot' => 'المساعد الذكي',
            'is_internal' => false, 'body' => $body, 'action_path' => $actionPath, 'created_at' => now(),
        ]);
    }
}
