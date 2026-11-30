<?php

namespace App\Services;

use App\Models\Property;
use App\Models\SupportCase;
use App\Models\SupportCaseMessage;
use App\Models\User;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;

class SupportHelpService
{
    private const CLARIFY = 'وضّح لي الخطوة التي تحاول إكمالها وما الذي ظهر لك، حتى أقدر أساعدك.';
    private const ASK_AMOUNT = 'كم مبلغ العملية الذي تريد حساب النسبة منه؟';
    private const ASK_RATE = 'كم النسبة المئوية التي تريد حسابها؟ اكتبها مثل 4%.';
    private const ASK_VALUES = 'أرسل مبلغ العملية والنسبة المئوية، مثل 4% من 6 ملايين.';
    private const ASK_LISTING = 'اذكر رقم الإعلان كما يظهر في «إعلاناتي» عشان أقدر أراجع حالته.';
    private const ASK_PURPOSE = 'هل تقصد السعي في صفقة بيع أم إيجار؟';

    private const FAQ = [
        'publish' => ['كيف أنشر إعلانًا؟', 'افتح إضافة عقار، وأكمل بيانات الإعلان والصور والموقع، ثم أرسله للمراجعة. تقدر تتابع حالته من إعلاناتك.', null],
        'review' => ['أين أتابع حالة إعلاني؟', 'افتح إعلاناتك واختر الإعلان. إذا أُعيد للتصحيح، يظهر سبب الإرجاع في الإشعارات ويمكنك تعديل الإعلان وإرساله مجددًا.', '/notifications'],
        'payments' => ['أين أشوف مستحقات المنصة؟', 'من حساب الدلال افتح الحساب المالي ثم المستحقات. اختر مستحقًا لعرض المبلغ وطرق الدفع ورفع الإيصال.', '/broker/finance'],
        'reports' => ['كيف أبلغ؟', 'افتح الملف الشخصي أو الإعلان أو المحادثة واختر إبلاغ. اختر السبب واكتب التفاصيل. يكفي إرسال البلاغ، وإذا احتجنا توضيحًا سيتواصل معك مركز الدعم.', null],
        'login' => ['كيف أسجل الدخول أو أستعيد حسابي؟', 'أدخل رقم واتساب المسجّل في حسابك، ثم اكتب رمز التحقق في التطبيق. إذا تعذّر وصوله، تأكد من الرقم وانتظر انتهاء مهلة إعادة الإرسال. حافظ على سرية الرمز.', null],
        'identity' => ['كيف أوثّق حسابي أو أرقيه إلى دلال؟', 'افتح حسابي ثم التوثيق أو الترقية إلى دلال بحسب حالة حسابك. تعرض الشاشة البيانات والمستندات المطلوبة. تابع قرار المراجعة من حسابك والإشعارات.', null],
        'own_listings' => ['كيف أعدّل إعلانًا أو أغيّر توفره؟', 'افتح إعلاناتي واختر الإعلان. تظهر الإجراءات المتاحة بحسب حالته، ومنها التعديل وتأكيد التوفر وتسجيل انتهاء العرض. راجع أي طلب تصحيح قبل إعادة الإرسال.', null],
        'favorites' => ['كيف أحفظ إعلانًا؟', 'اضغط علامة القلب على الإعلان لعرضه لاحقًا من المفضلة. إذا انتهى عرضه أو أُوقف، قد يتعذّر فتحه من صفحة العقارات.', null],
        'regions' => ['كيف أغيّر المحافظة المعروضة؟', 'اضغط اسم المحافظة أعلى الرئيسية واختر المحافظة. يعرض قسم أفضل الدلالين الدلالين المطابقين للمحافظة المحددة.', null],
        'messages' => ['كيف أتواصل مع المعلن أو أطلب معاينة؟', 'افتح الإعلان المتاح واختر وسيلة التواصل من الإعلان. إذا كان طلب المعاينة متاحًا اختر الموعد وأرسله للمعلن، وتابع طلبك من الشاشة المخصصة والمحادثة.', null],
        'sai' => ['كيف يُحتسب السعي؟', 'يُحسب سعي النسبة على سعر البيع أو إيجار شهر واحد بحسب نوع الصفقة. يعرض التطبيق الخيارات المسموح بها للإعلان حسب سياسته ونوع الصفقة.', null],
        'finance_rules' => ['هل أدفع مقابل نشر إعلان؟', 'تصفح العقارات ونشر الإعلانات متاحان بدون رسوم نشر. التفاصيل المالية المرتبطة بالصفقة أو السعي تظهر في حسابك ومراجعة العملية إن انطبقت.', null],
        'private_data' => ['من يشوف مستندات التوثيق؟', 'تُرفع مستندات التوثيق داخل حسابك للمراجعة وتبقى خاصة. يظهر للجمهور ما يعرضه التطبيق في الملف العام مثل نوع الحساب وحالة التوثيق.', null],
        'restrictions' => ['أين أشوف سبب إيقاف حسابي أو إعلاني؟', 'يوصل سبب الإجراء في إشعار الدعم. عند إيقاف الحساب يظهر السبب بعد التحقق من هويتك عند تسجيل الدخول. يعرض الإيقاف المؤقت موعد انتهائه.', null],
        'map' => ['كيف أحدد موقع العقار؟', 'من خطوة الموقع في نموذج الإعلان افتح الخريطة، وحرّك الدبوس إلى مكان العقار، ثم أكّد النقطة قبل إرسال الإعلان.', null],
        'support' => ['كيف أكلم موظف الدعم؟', 'من حسابي افتح الدعم واختر «التواصل مع الدعم». يبدأ المساعد الذكي معك. إذا احتجت موظفًا اكتب «أبغى أكلم موظف» وتنتقل المحادثة نفسها إلى مركز الدعم.', '/support?view=cases'],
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

    public function tryAnswer(User $user, string $question, ?string $previousCalculation = null): ?array
    {
        $normalized = ArabicListingNumber::normalize($question);
        if ($this->requestsStaff($normalized) || $this->reportsUnresolved($normalized)) return null;

        if (preg_match('/السعي|(?:^|\s)سعي|العموله/u', $normalized)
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
            (bool) preg_match('/كيف.*(احدد|أحدد).*(الموقع|موقع|الخريط)/u', $question) => 'map',
            (bool) preg_match('/(?:كيف|وين|اين).*(?:اكلم|اتحدث|اتواصل).*(?:موظف|الدعم)/u', $normalized) => 'support',
            default => null,
        };
        if (!isset(self::FAQ[$faq])) return null;

        return ['body' => self::FAQ[$faq][1], 'destination' => self::FAQ[$faq][2]];
    }

    private function percentageAnswer(string $question, ?string $previous): ?string
    {
        $ratePattern = '(?<![\d.\-−])(\d{1,3}(?:\.\d{1,2})?|\.\d{1,2})\s*(?:%|٪|بالمئه|بالميه|في\s+المئه|في\s+الميه)';
        $rateChoices = preg_match_all('/'.$ratePattern.'/u', $question, $rates);
        $sai = (bool) preg_match('/السعي|(?:^|\s)سعي|العموله/u', $question);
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

    private function singleAmount(string $text): ?float
    {
        if (preg_match('/%|٪|[-−]\s*\d|(?:^|\s)(?:سالب|ناقص)\s+\d/u', $text)) return null;
        preg_match_all('/(?<![\p{L}\d.\-−])('.$this->numbers->pattern().')(?![\p{L}\d.])/u', $text, $matches);
        $amount = count($matches[1]) === 1 ? $this->numbers->parse($matches[1][0], allowZero: true) : null;

        return $amount !== null && round($amount, 2) === $amount ? $amount : null;
    }

    private function requestsStaff(string $text): bool
    {
        return (bool) preg_match('/^\s*(?:لو سمحت\s+)?(?:(?:اريد|ابغى|ابغي|ابغا|اشتي|اكلم|احتاج)\s+(?:اكلم\s+)?(?:موظف|انسان)|(?:حولني|وصلني)\s+(?:الي\s+|مع\s+)?(?:الدعم|موظف)|موظف الان)/u', $text);
    }

    private function reportsUnresolved(string $text): bool
    {
        return (bool) preg_match('/^\s*(?:ما\s*انحل(?:ت)?|ما زالت المشكله|لم تحل المشكله|لس[ها] المشكله)/u', $text);
    }

    public function respond(SupportCase $case, User $user): SupportCase
    {
        if ($case->channel !== 'assistant') return $case;
        $question = $case->messages()->reorder()->where('actor_role', 'requester')->latest('id')->first();
        if (!$question) return $case;
        $lastAnswer = $case->messages()->reorder()->where('actor_role', 'assistant')->latest('id')->first(['id', 'body']);
        if ($lastAnswer && $lastAnswer->id > $question->id) return $case;
        $previousCalculation = in_array($lastAnswer?->body, [self::ASK_AMOUNT, self::ASK_RATE, self::ASK_VALUES], true)
            ? $case->messages()->reorder()->where('actor_role', 'requester')->where('id', '<', $question->id)->latest('id')->value('body')
            : null;
        $normalized = ArabicListingNumber::normalize($question->body);
        $questionText = match (true) {
            $lastAnswer?->body === self::ASK_PURPOSE && preg_match('/^\s*(?:بيع|ايجار)\s*[؟?]?\s*$/u', $normalized) => 'خيارات السعي المسموح في '.$normalized,
            $lastAnswer?->body === self::ASK_LISTING && preg_match('/^\s*(?:رقم\s*)?(\d{1,12})\s*[؟?]?\s*$/u', $normalized, $listingId) => 'ما حالة إعلان رقم '.$listingId[1],
            default => $question->body,
        };
        $answer = null;
        if (preg_match('/^\s*(?:انحلت|تم الحل|تمام|شكرا|تسلم)\s*[!.؟?]?\s*$/u', $normalized)) {
            $answer = ['body' => 'حياك. أنا هنا إذا احتجت مساعدة ثانية.', 'destination' => null];
        } elseif (!$this->requestsStaff($normalized) && !$this->reportsUnresolved($normalized)) {
            $attached = DB::table('support_case_files')->where('support_case_message_id', $question->id)->exists();
            $answer = $attached ? null : $this->tryAnswer($user, $questionText, $previousCalculation);
            $answer ??= $this->modelAnswer($case, $question, $user, $attached);
            $answer ??= ['body' => self::CLARIFY, 'destination' => null, 'clarify' => true];
        }

        return DB::transaction(function () use ($case, $question, $answer): SupportCase {
            $locked = SupportCase::query()->lockForUpdate()->findOrFail($case->id);
            if ($locked->channel !== 'assistant' || (int) $locked->messages()->max('id') !== (int) $question->id) return $locked;
            if ($answer === null) return $this->transferLocked($locked);
            $needsMore = ($answer['clarify'] ?? false) || in_array($answer['body'],
                [self::ASK_AMOUNT, self::ASK_RATE, self::ASK_VALUES, self::ASK_LISTING, self::ASK_PURPOSE], true);
            $unresolved = $needsMore ? (int) $locked->assistant_unresolved_turns + 1 : 0;
            if ($unresolved > 1) return $this->transferLocked($locked);

            $this->addAssistantMessage($locked, $answer['body'], $answer['destination']);
            $locked->forceFill(['last_activity_at' => now(), 'assistant_unresolved_turns' => $unresolved])->save();

            return $locked;
        });
    }

    private function modelAnswer(SupportCase $case, SupportCaseMessage $question, User $user, bool $attached): ?array
    {
        if (!$this->gemini->available()) return null;
        $image = $attached ? $this->files->assistantImage($question) : null;
        if ($attached && !$image) return null;

        $context = $case->messages()->reorder()->where('id', '<', $question->id)
            ->whereIn('actor_role', ['requester', 'assistant'])->where('is_internal', false)
            ->latest('id')->limit(5)->get(['actor_role', 'body'])->reverse()
            ->map(fn (SupportCaseMessage $message) => [$message->actor_role, mb_substr($message->body, 0, 380)])
            ->values()->all();
        $input = [
            'question' => mb_substr($question->body, 0, 1400), 'conversation' => $context,
            'knowledge' => array_map(fn (array $topic) => $topic[1], self::FAQ),
            'sai_percent_options' => [
                'sale' => $this->sai->policy($user, 'sale', 2)['allowed_rate_percents'],
                'rent' => $this->sai->policy($user, 'rent', 2)['allowed_rate_percents'],
            ],
        ];
        $schema = ['type' => 'object', 'properties' => [
            'state' => ['type' => 'string', 'enum' => ['answer', 'clarify', 'unresolved']],
            'body' => ['type' => 'string'],
            'topic' => ['type' => 'string', 'enum' => [...array_keys(self::FAQ), 'none']],
        ], 'required' => ['state', 'body', 'topic']];
        $instruction = <<<'INSTRUCTION'
You provide concise Arabic customer support for Aqer Yemen. The supplied knowledge and rates are authoritative.
If a screenshot is attached, read visible app labels or error text and use it to identify the user's step. Do not quote personal information or verification codes.
Answer how to carry out the step when the verified facts suffice. Ask one targeted clarification if a relevant detail is missing. Mark unresolved for unknown procedures, failed troubleshooting, disputes, requests for support staff, or actions requiring account access.
Do not guess rules, deadlines, costs, or account state, promise decisions, or include URLs. Choose an applicable knowledge topic for navigation, or none.
INSTRUCTION;
        try {
            $result = $image
                ? $this->gemini->objectWithImage($instruction, $input, $schema, $image)
                : $this->gemini->object($instruction, $input, $schema);
        } catch (HttpResponseException) {
            return null;
        }
        $state = $result['state'] ?? null;
        $body = is_string($result['body'] ?? null) ? trim($result['body']) : '';
        $topic = $result['topic'] ?? 'none';
        if (!in_array($state, ['answer', 'clarify'], true) || $body === '' || mb_strlen($body) > 1900 || !is_string($topic)) return null;

        return ['body' => $body, 'destination' => self::FAQ[$topic][2] ?? null, 'clarify' => $state === 'clarify'];
    }

    public function handoff(SupportCase $case, User $user): SupportCase
    {
        abort_unless((int) $case->requester_user_id === (int) $user->id && $case->visibleToRequester(), 404);

        return DB::transaction(function () use ($case): SupportCase {
            $locked = SupportCase::query()->lockForUpdate()->findOrFail($case->id);
            if ($locked->channel !== 'assistant') return $locked;

            return $this->transferLocked($locked);
        });
    }

    private function transferLocked(SupportCase $case): SupportCase
    {
        $case->forceFill([
            'channel' => 'human',
            'sla_due_at' => now()->addHours((int) $this->settings->get('support.sla_hours', 48)),
            'last_activity_at' => now(),
        ])->save();
        $this->addAssistantMessage($case, 'حوّلنا محادثتك إلى الدعم. بانتظار موظف الدعم.');
        $this->tasks->projectSupportCase($case);

        return $case;
    }

    private function addAssistantMessage(SupportCase $case, string $body, ?string $actionPath = null): void
    {
        SupportCaseMessage::query()->create([
            'support_case_id' => $case->id, 'actor_role' => 'assistant', 'actor_name_snapshot' => 'المساعد الذكي',
            'is_internal' => false, 'body' => $body, 'action_path' => $actionPath, 'created_at' => now(),
        ]);
    }
}
