# عقاري | إغلاق ملاحظات Codex على ‎#275

16 ديسمبر 2026 بتوقيت عدن. مصدر هذا الفرع هو [‎#275](https://github.com/JJalal1/real-estate-uat-backend/pull/275) عند `29d315caa0c390b298c62fa2c04f65eff5e3f5bd`. المرجع الفني هو حزمة `AQARI_275_AI_ISOLATED_CLOSURE_20261216.zip`، خصوصًا تقرير Work ونتائج PostgreSQL ووصف الصلاحيات المرفقة بها. [تسليم الذكاء الاصطناعي لـ‎#275](AQARI_274_AI_CLOSURE_AR.md)

## التغييرات

| الملاحظة | التعديل |
| --- | --- |
| فشل اختبارات المعنى الأربعة قبل التأكيدات | تنشئ `SyntheticGeminiAccess` المحاكاة الجزئية عبر المنشئ الحقيقي وتحقن `LegalDocuments`، ثم تربطها بحاوية الاختبار. المحاكاة تغطي `authorizeTransfer` وحدها. يستمر تنفيذ `listingIndexGrants` وفحص الوثيقة وتبقى تأكيدات `PropertySemanticSearchTest` الأربعة كما كانت. |
| إعادة إنشاء مخطط PostgreSQL الاختباري | يستخدم إنشاء دوال trigger الأربعة `CREATE OR REPLACE FUNCTION`. يزيل `migrate:fresh` الجداول وtriggers التابعة لها، وتبقى الدوال المستقلة. الصيغة الجديدة تسمح لمالك الاختبار نفسه بتركيب التعريف المطابق مرة أخرى. احتفظت الدوال بتواقيعها وأجسامها و`search_path` ومنحها، وبقيت أوامر أسفل الهجرات وضوابط الاحتفاظ كما هي. الهجرات المسجلة في الإنتاج لا يعاد تشغيلها عبر `migrate`. تستخدم `migrate:fresh` فقط في القاعدة الاختبارية المؤقتة. [DROP TABLE](https://www.postgresql.org/docs/17/sql-droptable.html) · [CREATE FUNCTION](https://www.postgresql.org/docs/17/sql-createfunction.html) |
| اعتماد العامل وصلاحيات الدفع | يمنع `AiProviderAccess` تفسير اعتماد OIDC في عملية العامل على أنه توكن Laravel، ويفحص أهلية المالك الصريح الذي يحمله الحدث فقط. يقرأ معرّف المستخدم وحالته عند فحص الأهلية. أُضيف اختبار يثبت عدم استدعاء مصادقة Laravel من عملية العامل، مع السماح للمالك المصرح له ورفض عدم تحديد صاحب بيانات. يتوقع الفاحص من عامل Push قراءة حقول الربط وانتهاء الجلسة ومعرّفات الرسالة فقط، ويبقى نص الرسالة وتجزئة التوكن خارج منحه. [Cloud Tasks HTTP](https://docs.cloud.google.com/tasks/docs/reference/rest/v2/projects.locations.queues.tasks#HttpRequest) |
| قفل الفيديو دون توسيع التحديث | يقبل `doha:check-database` منح تعديل الأعمدة التي يحتاجها تسجيل معالجة الفيديو وحجز المهمة. تدقيق عدم ملكية أدوار التشغيل للجداول وغياب `BYPASSRLS` قائم. |

يغطّي [بيان PostgreSQL ومصفوفة الجداول والأعمدة](AQARI_275_POSTGRES_ROLE_MATRIX_AR.md) واجهة API والعامل والفيديو والتذكيرات والهجرات. يتضمن قواعد RLS، وأعمدة القفل والكتابة، و`USAGE` للتسلسلات المطلوبة، وحصر الجلسات وبيانات Push والبيانات المالية، وطريقة تشغيل فاحص الأدوار في القبول المعزول. المصفوفة للتطبيق عند اعتماد Codex، ولم تُعدّل إعدادات إنتاج أو منح فعلية في هذه الجولة.

## الأدلة

| المجموعة | النتيجة |
| --- | --- |
| قبل الإصلاح، Codex على رأس ‎#275 | 30 من 34 اختبارًا أصليًا نجحت. توقفت اختبارات `PropertySemanticSearchTest` الأربعة عند تهيئة المنشئ. نجحت الأربعة بعد ربط المنشئ خارجيًا من Codex، بإجمالي 79 تحققًا، ونجحت خمس حالات إضافية لدورة الفهرسة بإجمالي 45 تحققًا. |
| فحص المصدر في هذا الفرع | طابق الجرد 118 جدولًا من الهجرات وسجل Laravel. راجعت 93 تعريف تسلسل مستنتجًا من المخطط، وطابقت أسماء التسلسلات المذكورة في المصفوفة. تطابقت أجسام دوال الرقابة الأربع وترويسات الأمان والـtriggers والمنح مع المصدر عند استبعاد تركيب `OR REPLACE` والتعليق التوضيحي. |
| محاكاة المنشئ في PHP بلا قاعدة | أعاد Mockery 1.6.12 من قفل المشروع إنتاج خطأ الخاصية غير المهيأة مع الأسلوب القديم. شُغّل `SyntheticGeminiAccess` المصحح بحاوية اختبار بسيطة، ونجحت قراءة الوثيقة عبر الدالة الحقيقية مع بقاء محاكاة `authorizeTransfer` ومنع اتصالات HTTP الخارجة. |
| PHP | اجتاز 104 ملفات فحص التركيب بواسطة PHP 8.4.28. الاختبارات التي تتطلب SQL، ومنها المجموعة الدلالية ومراجعة تشغيل المنح و`migrate:fresh` المكرر، بقيت معلّقة بعد رفض المراجعة الآلية تجهيز PostgreSQL وPDO استنادًا إلى قيد تشغيل SQL السابق. تحتاج قاعدة اختبار مؤقتة مصرحًا بها وبيانات اصطناعية. |
| الويب | 119 اختبار Node ناجحًا. |
| Android وiOS والموقع | أشجار Flutter وملفات الويب الموزعة مطابقة لـ‎#275. التغيير في Laravel وتوثيق التسليم فقط. |

| المكوّن | بصمة شجرة Git |
| --- | --- |
| Laravel | `1ffa861144d98b9654b7c2bf21ddedf08279f7f7` |
| Flutter | `2af3a3ccbf06c2daf86d97603c5d130b109e4775` |
| ملفات الموقع `dist` | `78ea7dc448eee28c3979402d13a9bc8f5785c7d4` |

## مجموعة إعادة الاختبار بعد إذن القاعدة المعزولة

أعد تشغيل مجموعة Codex الأصلية مباشرةً من هذا المصدر على PostgreSQL 17 وPostGIS وpgvector، مع PostgreSQL على مقبس محلي أو loopback ومجموعة بيانات تركيبية. تستخدم الاختبارات بدائل HTTP الخاصة بها، ويظل مفتاح Gemini الحقيقي خارج البيئة. تضم هذه المجموعة اختبار العملية الجديدة ضمن `AiProviderAccessTest`.

```sh
php artisan test tests/Feature/AiClosureIsolatedTest.php tests/Feature/AiProviderAccessTest.php \
  tests/Feature/GeminiEfficiencyTest.php tests/Feature/GeneralManagerAssistantTest.php \
  tests/Feature/PropertySemanticSearchTest.php tests/Feature/Wave3AiAssistantTest.php
php artisan test tests/Postgres/ContentModerationSchemaTest.php tests/Postgres/UatSchemaAuditTest.php \
  tests/Feature/ContentModerationAdminTest.php tests/Feature/ModerationEnforcementPipelineTest.php
```

في قاعدة مؤقتة ثانية خاضعة لنفس الدور المحلي، نفذ `migrate:fresh` مرتين بعد تجهيز الامتدادات. افحص بقاء دوال الرقابة وتفعيل triggers، واختبر تغيير سجل مراجعة أو سياسة أو واقعة مخالفة محمية وتحقق من بقاء الرفض. يعاد بعد ذلك تدقيق المصفوفة من هويات التشغيل المقيدة، بما في ذلك حجز الحصص تحت التزامن وسياسة `UPDATE(id)` للقفل فقط ورفض قراءة نص رسالة من عامل Push. يبقى قبول Gemini الحقيقي والاتصال بالدوحة ضمن نافذة التشغيل المستقلة.
