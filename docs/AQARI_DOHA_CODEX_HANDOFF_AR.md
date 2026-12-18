# عقاري | تسليم البرمجيات إلى Codex للدوحة

## المصدر

يتسلم Codex مسودة #264 فوق رأس #262 المعتمد. توثق المسودة الرأس بالسجل النهائي. جرى الرجوع إلى عقد #263 عند `25dd56e9ecbb7b15bb1d6d67e11415db2bcf5db1`، وإلى ملف C04 في #254، وإلى حزم الرفع والإشعارات والخرائط والذكاء الاصطناعي #258–#261. [مسودة المصدر](https://github.com/JJalal1/real-estate-uat-backend/pull/264) · [تقرير التحضير](https://github.com/JJalal1/real-estate-uat-backend/pull/263)

يتولى Codex تهيئة خادم القبول والبناء والتوقيع والربط والتحقق من الاستلام. يتولى عضو التحقق المصدر وتوفير قنوات OTP والبريد وواتساب والحسابات الاصطناعية. قبل قبول التكامل النهائي، يثبت SHA عضو التحقق في Git وتراجع ملفات `AuthController` و`VerificationCodeService` و`EmailVerificationSender` و`WhatsAppVerificationSender` لإبقاء أغراض التحقق وحدود المحاولات وفصل الهوية عن النقل. التغيير البرمجي للحذف يخص غرض `account_deletion` والتحقق من ملكية الوسيلة الحالية، وتحسين عنوان البريد يخص النص المرئي.

## البناء والملفات

| المجال | عقد التسليم |
|---|---|
| Flutter | Flutter 3.38.10 وDart 3.10.9. يجري التحقق من `pubspec.lock` الفعلي باستخدام `flutter pub get --enforce-lockfile`. |
| Android | Gradle يحدد SDK 36 وNDK 28.1. يمرر Codex `AQER_APP_LINK_HOST` والأصل المطلوب للبناء. يطابق مفاتيح التوقيع والعماريات ومحاذاة 16 KB من الحزمة الناتجة. |
| iOS | الهدف 15.5. يستكمل Codex `Podfile.lock` في بيئة macOS المعتمدة، ويربط `AQER_IOS_ASSOCIATED_DOMAIN` وAPNs وAASA وفق معرف iOS المعتمد. |
| Laravel | `composer.lock` القائم اجتاز التحقق. يُستخدم حساب ترحيل يملك DDL ودور منفصل للتشغيل لكل من API والعامل، مع فحص سياسة الوصول الفعلية والسجلات المالية المحمية. |
| الموقع | يقرأ عنوان API من إعداد `AQER_API_BASE` أو meta، ويمكن استضافة التطبيق والـAPI على أصل HTTPS واحد. قائمة الانتقال `AQER_LEGACY_MEDIA_ORIGINS` تقبل أصولًا قديمة محددة فقط. لا توضع أسرار أو رموز خدمة داخل الويب. |

يحدد البناء `APP_ENVIRONMENT` و`API_BASE_URL` و`APP_SHARE_BASE_URL` و`APP_LEGACY_SHARE_ORIGINS` عند الحاجة. عنوان iOS وAndroid الافتراضي للروابط المرتبطة قيمة غير قابلة للتوجيه قبل اعتماد النطاق. تستعمل النسخة القديمة جهة اتصالها الموثقة إلى نافذة النقل المعتمدة.

## الترحيلات والمخطط

| الترحيل | الأثر |
|---|---|
| `2026_12_11_090000_create_account_erasure_receipts_and_holds.php` | إيصالات الاستعادة وأوامر الحفظ. |
| `2026_12_11_091000_create_ai_access_records.php` | مجموعة أهلية القبول، قرارات النقل حسب الغرض والإصدار، وإيصالات البلاغات. |
| `2026_12_11_092000_require_rls_after_managed_migrations.php` | تفعيل RLS على جداول التطبيق وإلغاء منح PUBLIC وanon وauthenticated. تبقى جداول الامتداد خارج حلقة التطبيق. |
| `2026_09_06_000000_harden_supabase_public_schema.php` | توافق تثبيت event trigger مع دور إدارة محدود. تحقق الترحيل اللاحق من حماية الجداول الموجودة حتى عندما يتعذر تثبيت trigger. |

يشغل Codex `php artisan doha:check-database --scope=migration` بعد الترحيلات ثم `--scope=api` و`--scope=worker` من هوية كل خدمة. خيار `--vector` خاص بقبول تجربته. يرفض الفاحص دور تشغيل يملك DDL أو صلاحيات عليا، ويتحقق من حدود جداول العامل. تُعتمد منح وسياسات RLS الفعلية وفق دور كل خدمة. تتطلب جولة القبول قراءة وكتابة Laravel بعينات اصطناعية كدليل على فعالية منح الدور ووجود الصفوف المسموح بها.

## الأعلام وسلامة الربط

| المسار | إعدادات الربط والإثبات |
|---|---|
| الجلسات | `AQER_WEB_SESSION_ENABLED` و`AQER_WEB_SESSION_ORIGINS` و`AQER_WEB_SESSION_SITE_DOMAIN` عند مضيفين على موقع أول موثوق. يستعمل `HttpOnly` و`Secure` و`SameSite=Strict` وإثبات CSRF. اختبر Safari على المدخل المقترح واستخدم مسار الحساب العادي إذا تعذر دعم جلسة الويب. |
| IAM | API والعامل بمدخلين وصلاحيتين مستقلتين. يحمي IAM/OIDC طلب Google إلى Cloud Run. إذا وُجد وكيل معتمد يفصل `X-Serverless-Authorization` عن Bearer Laravel. |
| Cloud Tasks | `AQER_CLOUD_EVENTS_DISPATCH` و`AQER_CLOUD_EVENTS_WORKER_ONLY` و`AQER_CLOUD_EVENTS_RECEIVE` و`AQER_CLOUD_TASKS_MAX_ATTEMPTS` عند 5 للطابور الحالي. مرجع توقيع `AQER_CLOUD_TASKS_SIGNING_KEY` مستقل. يرتبط الاستقبال بمسار العامل فقط. |
| وسائط وتذكير | `AQER_GCS_DRAFT_UPLOADS` و`AQER_GCS_UPLOAD_ORIGINS` وأعلام الجدولة. يتشارك API والعامل مرجع تشفير البيئة المعزولة ويستخدمان صلاحيات وسائط محددة. يختبر offset وcomplete وcancel والـretry ببيانات اصطناعية. |
| Push | تهيئة FCM وAPNs وWeb Push وApp Check والقياسات في بيئة مقيدة. قياس الإيصال على الجهاز وSafari في النطاق المعتمد شرط لتقييم القبول. |
| AI | `GEMINI_ENABLED` و`AQARI_AI_PRIVATE_ENABLED` و`AQARI_AI_ELIGIBILITY_APPROVAL` و`AQARI_AI_APPROVED_REGIONS` وسياسة AI معتمدة وقرارات الرضا حسب الغرض. `AQER_SEMANTIC_EXPERIMENT` و`AQER_SEMANTIC_DRIVER` مع إثبات pgvector. |
| الحذف والقانونية | `AQARI_LEGAL_ORIGIN` و`AQARI_LEGAL_CATALOG` و`AQARI_LEGAL_USE_FOR_UGC` و`AQARI_RETENTION_APPROVAL_REFERENCE` و`AQARI_RETENTION_RULES`. توثيق نسخة السياسة وإيصالات الاستعادة شرط تشغيل. |

تهيئة المستعرض وعينة البيانات تعتمد على موافقة الإدارة. يسبق تهيئة مرور الويب ضبط الموثوقية وCORS وTLS، ويُعاد اختبار إدارة حسابين والحماية من التحول إلى جلسة قديمة. مراجعة [معلمات Cloud Tasks](https://docs.cloud.google.com/tasks/docs/reference/rest/v2/RetryConfig) · [مرجع Cloud SQL](https://docs.cloud.google.com/solutions/setting-up-cloud-sql-for-postgresql-for-production)

## ترتيب القبول

1. يثبت Codex رأس المصدر المدقق وقفل macOS وعينة البيانات الاصطناعية. يجهز عضو التحقق الحسابات عبر مسارات الدخول المعتادة بعد اعتماد القنوات.
2. يثبت Codex صورة Laravel واحدة للـAPI والعامل، مع هوية خدمة لكل منهما. يطبق الترحيلات ويثبت فحوص أدوار القبول وPostGIS والوسائط.
3. يختبر الحذف والقبول الوثائقي والحقوق المحفوظة وتكرار الإرسال واستعادة اتصال ضعيف، ثم يثبت أداء وإتاحة AI وPush والخرائط من القنوات المرخصة.
4. يقبل المالك على Android وiPhone والموقع. يحدد Codex وإدارة المنتج نافذة النقل الأحادي، ويفحص المعاينة قبل مرور العملاء، ويستعمل `privacy:verify-restored-erasure` مع إيصالات حفظت خارج النسخة المستعادة.
5. يكتب Codex تقرير قبول السحابة ونتائج بناء الأجهزة والتوقيع. يحفظ أعضاء المشروع قرارات النصوص القانونية وإفصاحات المتجرين وعقود التحقق والقبول الفعلي في مراجعها.
