# عقاري: دليل نافذة القبول الخاص المقترحة

حالة الدليل: **تحضير فقط، غير معتمد للتشغيل**. المصدر #261 عند `73e2c8ad149ab21d72fdca1998d1c414317f8c74`. [البيان](../infra/doha/aqari-private-acceptance-20261211.json) يبقي كل أذونات التنفيذ false. [الفحص المحلي](../scripts/check_aqari_private_preparation.py) ليس مربوطًا بـworkflow نشر، ونجاحه لا يفتح نافذة ولا يفعل موردًا.

## الفصل بين النوافذ

| النافذة | المدة المقترحة | النطاق | الاعتماد والتكلفة |
|---|---:|---|---|
| تحضير الصورة/النسخ | قبل تشغيل SQL، حسب البناء | image مثبتة بالبصمة، APK/Simulator عند اعتماد SDK والهوية، CI preflight من source allowlist | موافقة بناء ودقائق الحساب أولًا؛ Cloud Build احتياطي حتى$1 تقديري، لا اشتراك |
| A: قاعدة وAPI ووسائط | أقصاها60 دقيقة SQL | إعادة استخدام testSQL والpreview والحاوية؛ لقطة/restore واحدة، migration/roles، functional acceptance محدود | موافقة نافذة ونسخ وIAM ضرورية؛ $1–3 تقديري قبل الاستخدام غير المتوقع |
| B: worker والمزودون | نافذة منفصلة أقصاها60 دقيقة | Cloud Tasks/OIDC/HMAC، replay/dedup، availability، push/OTP sandbox وGemini synthetic | موافقة الإرسال/الحصص والسر اللازم؛ نفس مقاسات الموارد، تعرفة المزود يحددها تقريره |
| C: أجهزة وSafari | 30–60 دقيقة فعلية بعد حل الوصول | Android/iPhone/Browser، sign-in/camera/GPS/push/private document/session | موافقة تشغيل SQL إذا لزم، حسابات/جهاز وصلاحيات قائمة؛ لا جهاز أو حساب مدفوع يُشترى |
| أداء مؤجل | غير معتمدة | gzip وp95 والمقارنة المشتركة لاحقًا بعد اكتمال المصدر | لا ضغط أو مراحل2,000/5,000 في هذه الجولة |

التقدير ليس hard cap. تنبيه250 دولار لا يوقف الفوترة. نضبط ساعة نهاية واضحة ومشغل مسؤول قبل Start؛ مهلة النافذة لا تتحول إلى إذن تلقائي لتمديدها. لا تُشغَّل B أوC تحت موافقة A وحدها.

## شروط البدء بعد موافقة المالك

- المصدر وimage digest والـtoolchain مقبولة، وملفات القفل ثابتة؛ لا بناء طويل داخل ساعة SQL.
- تحفظ وصفات الخدمات وIAM/queue/scheduler قبل أي تغيير مع تنقيح الأسرار. جميع الأهداف `aqer-doha-load-pg`/`aqer_doha_handset_test` والحاوية التجريبية، مع assertions تمنع `aqer-posttgres` وmedia الرئيسية.
- خدمة preview وworker خاصتان، min0، لا تحويل للعنوان العام أو لمستخدمي Render، ولا تغيير DNS. IAM للـHTTP worker والـAPI مختلف حسب الدور؛ لا مشروع-wide Editor جديد.
- حل واضح للوصول الخاص؛ headless harness يستخدم Google ID token قصير العمر منفصلًا عن Laravel bearer. أجهزة/موقع لا يُدّعى قبولها إن لم يدعما هذا المسار. لا تجاوز TLS أو أسرار ثابتة بالعميل.
- قرار اعتماد نسخ بيانات تجريبية ووسائط المصدر إلى القبول، دون إيقاف كتابة مصدر فرانكفورت؛ توثيق وقت اللقطة. نسخ iOS مستقل للحفظ إذا اعتمد؛ لا دمج فارغ أو إسقاط تاريخ دون مقارنة.
- الأسرار من local hidden input أو Secret Manager فقط. لا DB_URL في shell history أو command output أو artifact. لا قراءة payload لمجرد الجرد. لا fallback إذا غاب سر.
- تحميل إعدادات الدورين/مهاجر schema، APP_KEY الملائم للبيانات المشفرة، وmapping دور المالك/المراجع. استخدام مصدر APP_KEY عند الحاجة لفك بيانات منسوخة قرار صريح معزول، لا استبدال عشوائي أو طباعة. إذا تعذر فك بيانات قديمة، نوقف ذلك المسار ونسجل السبب.

## A: النسخ والترحيلات والقبول الأساسي

1. تثبيت بدء/نهاية النافذة. Start لمثيل الاختبارات وحده بعد اعتماد التكلفة، والتحقق من RUNNABLE. لا تشغيل المثيل الرئيسي أو تغيير مقاسه.
2. حفظ لقطة اختبار قابلة للاستعادة قبل استبدال بيانات الاختبار الحالية؛ ربط checksum/backup ID مع الإيصال، دون موارد دائمة جديدة. التحقق من اكتمال اللقطة لا يكفي دون اختبار restore داخل المعزول إذا سمحت النافذة.
3. snapshot متسق من المصدر Android read-only بعميل PG17 مناسب، تسجيل versions/encoding/extensions/schema/migrations/counts/sequences وRLS/owners/grants. الاحتفاظ بملف المصدر الخاص مشفرًا خارج Git. لا `DROP` على المصدر أو وظيفة fixture-loader القديمة.
4. الاستعادة داخل **قاعدة الاختبار الموجودة فقط** بخطة الصلاحيات المحفوظة. Supabase managed/auth/storage schemas لا تُنقل عميانيًا كامتيازات platform؛ تُراجع dependencies مع وصفة الاستعادة السابقة. PostGIS مطلوب، `vector` يراجع توفره وتثبيته في هذه القاعدة فقط بعد اعتماد الحاجة.
5. مقارنة قيود PK/FK وcounts ومجموعات IDs وsequences والبيانات المكانية وحالات المسودات/الصور/المستندات؛ لا اعتماد total count وحده. fingerprint لمجموعات بيانات بدون نشر row data.
6. نقل delta الوسائط إلى test bucket بmanifest `key,size,checksum,generation`، مطابقة مراجع DB ومشتقات الصور؛ لا حذف تلقائي لما لا يظهر في المصدر، ولا تغيير public ACL. تخزين Supabase وGCS خاصان؛ روابط GCS الموقعة تحمل صلاحية قصيرة.
7. مراجعة الثماني migrations الأحدث وقائمة pending الفعلية؛ dry plan ثم migration بهوية منفصلة، بدون seed تلقائي أو تشغيل ترحيلات عند boot. إبقاء RLS مفعّلًا وتعيين صلاحيات minimal للـAPI/worker على الجداول والـsequences الجديدة. API ليس owner ولا BYPASSRLS، وmigrator لا يُركب على خدمة الطلبات.
8. تسجيل `max_connections` وreserved/admin/role limits. حسبة8×20 هي ميزانية نظرية160 API؛ مع worker/rollout/ops222. لا تثبيت دور32 كحل إنتاج ولا زيادة مقاس. فتح20 طلبًا وظيفيًا فقط عندما تكون الموافقة تشمل هذا الفحص؛ لا stress/load مؤجل.
9. نشر المراجعة الخاصة المثبتة بالبصمة دون نسب مستخدمين/خدمة جديدة، min0/max8 وApache20 وc20، على testSQL. flags/providers/schedule off أولًا؛ بعد تحقق الأهداف فقط يُسمح بوظائف اصطناعية محددة حسب الموافقة.
10. توثيق نتيجة كل رحلة التالية برابط run/revision/request trace منزوع tokens، وهوية بيئة الاختبار وIDs اصطناعية لا أسرار.

| رحلة القبول | معيار النجاح |
|---|---|
| health/list/market/search/map | health200، النتائج/الفلاتر/الفرز محفوظة، read لا ينفذ reminder writes، geo/PostGIS صحيح؛ لا claims p95 جديدة بلا قياس معتمد |
| تسجيل الدخول/الجلسة | حساب اختبار معروف، فصل Google IAM وLaravel auth، logout/expiry/account switch، OTP من قناة اختبار معتمدة فقط؛ رفض الضيف للكتابة |
| مسودة/إعلان | create/save/reopen، upload/complete، submit→review→approve→published، traces وDB على الاختبار وحده |
| الصور/عقاراتي | الأصل والمشتقات، card بعد النشر وبعد restart، invalid media رفض، صورة عامة عبر صلاحية التطبيق دون كشف document |
| المستند | **نفس المستند** من واجهة المالك ثم المراجع، رفض حساب آخر وطلب مجهول؛ no-cache وعدم التسرب بعد account switch أو مشاركة URL |
| سلامة المصدر | لا أخطاء/تغييرات إعدادات في Render/Supabase أو mainSQL، لا كتابة اختبار إلى العنوان/الـsocket/الحاوية الرئيسية |

## B: الخدمات، بعد اعتماد مستقل

- **Cloud Tasks:** إعادة تخصيص handset للـHTTP worker فقط بعد اعتماد؛ OIDC audience هو أصل العامل/التوقيع المتفق، invoker على العامل وحده؛ HMAC منفصل32+بايت وactAs محدود. معالجة الحدث204، تكرار نفس id/lease، 503/retry/poison/expired، transaction after-commit، استرداد outbox flush، no double delivery. اختبار maxAttempts5/8 بعد حسمه مع Work. توازي العامل2 وحده max1 أولًا.
- **GCS resumable:** CORS لأصل HTTPS معتمد فقط. بدء session ثم مقاطع1MiB و308/offset/resume/retry/cancel؛ complete202، validate image bytes/dimensions/mime/hash، max8MiB/24MP، output safe derivatives، cleanup/expires في الاختبار. لا إرسال app bearer لـGCS، ولا تسريب session URLs أو المستند في cache.
- **التذكيرات:** بيانات زمنية اصطناعية rent/sale وdue7/14days طبق عقد Work، clock/duplicate/retry/cancel؛ dispatch path واحد؛ لا تشغيل cron القديم على الرئيسي. عند تفعيل مؤقت داخل النافذة يجب إيقافه في finally، مع عدّ delayed tasks وحفظها أو إلغائها وفق نطاق الاختبار المعتمد.
- **الإشعارات:** register/rotate/rebind/unregister لكل platform، account switch، foreground/background/terminated، notification opens listing owned/authorized. FCM metadata identity/APNs فعلي بإذن الإرسال ولأجهزة allowlist فقط؛ provider success منفرد لا يثبت الوصول. Telemetry/AppCheck observe لهما قبول مستقل، لا فرضهما على1868.
- **OTP/WhatsApp/mail:** اختبار sandbox ورقم اختبار allowlist، حد المحاولات والمدة وthrottle؛ لا إرسال بيانات لمستخدم غير اختبار، ولا كود في logs/report. تفعيل أي provider يحتاج تقرير العضو المسؤول وموافقة الكلفة.
- **Gemini/semantic:** false حتى اعتماد؛ المفتاح الموجود يُعاد استخدامه عبر مخزن مناسب، quota صغير وتسجيل usage دون prompt خاص. query synthetic/locale/semantic fallback/RLS/visibility/delete consistency، vector dimensions/model/filtered EXPLAIN ثم index comparison فقط عند اعتماد؛ لا فهرس قبل القياس، ولا bulk embeddings100k.
- **Monitoring:** scope مرشح القبول والعامل، CPU/memory/container start/request queue/connect waits/SQL timings/outbox age/retry وفشل المستند؛ structured logs بلا JWT/OTP/session URLs. اختبار delivery للبريد بإذن محدد؛ لا alert مزيف يرسل إلى المالك دون اعتماد الاختبار.

## C: الأجهزة والموقع

نفس SHA وAPI وtestDB وbucket. Android موقّع بالهوية الحالية، iPhone بتوقيع/Provisioning قائمين، Safari تحت HTTPS الخاص الذي قبلته Work. يتتبع الإيصال request/revision/client-build دون تثبيت tokens في العميل. اختبار الكاميرا/المكتبة/الموقع/Permissions/RTL/Maps/الإشعارات وإعادة التشغيل/شبكة ضعيفة. Simulator وAPI curl لا يغلقان قبول iPhone/APNs/Safari.

## نهاية النافذة والرجوع

توقف فوري إذا ظهر هدف mainSQL/وسائط رئيسية، فقد RLS، تعارض writer، تسرب secret، إرسال خارج allowlist، أو قرب انتهاء المهلة دون وقت للإغلاق. نوقف الاختبار المعني ونكمل مسارًا مستقلًا فقط ضمن الوقت والاعتماد.

في finally سواء نجح القبول أو لا: تعطيل مزودي الاختبار/dispatch/receive، PAUSE queue/scheduler إن فُعلا، فحص وحفظ حالة الأحداث المؤجلة، تأكيد min0 وكل tagged revisions، ثم Stop testSQL بـactivationPolicy NEVER والتحقق SDK STOPPED/NEVER. فشل أي خطوة إغلاق يُصعّد للمالك فورًا ولا يُخفى في تقرير النجاح.

الرجوع التشغيلي: الصورة السابقة مثبتة بالبصمة، دون تغيير traffic للمصدر. migrations توسعية تدعم الصورة السابقة؛ إذا لم تدعمها لا يكفي rollback صورة: restore snapshot المعزول مع توثيق فقد/حفظ كتابات الاختبار وتحقق counts/media. Render وSupabase لم يتغيرا أصلًا ولا يتطلبان redeploy للتعافي من قبول خاص.

## التسليم للإصدارات اللاحقة والإنتاج لاحقًا

تحديثات Work تتطلب SHA جديدًا معتمدًا وإيصال migrations/contract وملفات lock، لا dump/restore متكررًا. schema expand→deploy→accept→contract لاحقًا باعتماد، events version-compatible. القاعدة والوسائط ثابتتان داخل القبول؛ لا تعودان للمصدر بعد كل build.

النقل النهائي يحتاج خطة منفصلة: نافذة مصدر بلا كتابة، آخر dump/delta، مطابقة كاملة، migration/grants launch، API production TLS/public access المعتمد، نسخ التطبيقات القديمة1868 التي لا يتغير عنوانها تلقائيًا، توافق proxy/تحديثها أو منع الكتابة القديمة، smoke ثم فتح writer واحد، مراقبة وrollback بشروط وخطة reconciliation لكتابات الدوحة. لا يدخل ذلك في موافقة القبول الخاصة.
