# نقل مراجع المصدر أثناء نافذة القبول المعتمدة

الحالة: وصفة محفوظة فقط. لم تُشغّل ولم يتغير WIF أو IAM أو Secret Manager. لا تعني إضافة ملف سير العمل اعتماد نافذة تشغيل.

## الموجود والتحقق

المجمّع `aqer-github-doha` والمزوّد `doha-staging` قائمان. شرطهما الفعلي يجيز ملف `doha-staging.yml` على فرع التحقق القديم فقط؛ لا يجيز فرع #269 حاليًا. يجب حفظ الشرط وmapping والسياسات الحالية قبل أي تعديل وعدم استبدال ثقة المسار القديم.

المطابقة داخل الذاكرة في [التشغيل 49168911600](https://github.com/JJalal1/real-estate-uat-backend/actions/runs/49168911600) أثبتت أن المرجعين `NEW_SUPABASE_DB_URL` و`NEW_SUPABASE_SERVICE_KEY` يخصان مشروع فرانكفورت `ipxsgxsqzthpgthwvdno`. لم تتصل تلك المطابقة بقاعدة أو تنسخ بيانات. يفشل سير النقل إذا اختلف المصدر أو غاب أحد المرجعين؛ لا يستخدم `OLD_*` أو قاعدة iOS بديلًا.

## الإجراءات بعد اعتماد النافذة فقط

1. تجهيز المرجعين الإقليميين `aqari268-frankfurt-snapshot-url` و`aqari268-frankfurt-storage-reference` في `me-central1` دون قيمة مضمنة. تمنح هوية نشر GitHub القائمة `roles/secretmanager.secretVersionAdder` عليهما فقط. قراءة القيم لهوية تهيئة القبول المعزولة؛ لا تمنحها لهوية الإنتاج. لا أذونات إدارة أسرار على مستوى المشروع.
2. تجهيز التزام تشغيل محدد فوق الوصفة المراجعة قبل دفع الفرع إليه. يحفظ مرجع اعتماد المالك في متغير البيئة `AQARI268_SOURCE_RELAY_APPROVAL`، ويحفظ SHA ذلك الالتزام في `AQARI268_SOURCE_RELAY_SHA`. المتغيران ليسا أسرارًا. تضاف للبيئة قاعدة هذا الفرع فقط مع حفظ قيودها الأخرى. يضاف شرط OR ضيق إلى WIF الحالي يشترط:
   - `repository_owner_id=214177754` و`repository_id=1346677714`؛
   - الفرع `refs/heads/work/aqari-268-doha-private-20261214`؛
   - `workflow_ref` المطابق لهذا الفرع وملف `.github/workflows/aqari268-source-transfer.yml`؛
   - `environment=doha-staging` وحدث `push` المحدد و`assertion.sha` المطابق لالتزام التشغيل وحده.
3. دفع الالتزام المحدد برسالة تحمل `[approved-source-relay]`. هذا المسار لا يحتاج دمج كود المنتج في الفرع الافتراضي؛ GitHub يشترط وجود ملف `workflow_dispatch` على الفرع الافتراضي للتشغيل اليدوي. تبقى دفعات التجهيز العادية متخطاة، ويرفض الحارس أي اختلاف في SHA أو المالك أو أشجار #268 قبل المصادقة أو قراءة الاعتمادات. لا تنفّذ قيم الإدخال بوصفها نص أوامر.
4. يتحقق السكربت من هوية مصدري القاعدة والوسائط قبل أول طلب سحابي، ثم يضيف إصدارًا لكل مرجع عبر `secretmanager.me-central1.rep.googleapis.com`. يرفض redirect، ولا يطبع قيمة أو JWT أو URI، ولا ينشئ Artifact. لا يمنح حساب GitHub صلاحية قراءة الإصدارات. تصدير PostgreSQL والوسائط نفسه ينفّذ لاحقًا من مهمة الدوحة إلى الحاوية الخاصة في الدوحة، ولا يمر بملفات GitHub.
5. بعد نجاح النسخ وإغلاق النافذة، تسحب إضافة الثقة والصلاحية المؤقتتين ومتغيرا اعتماد التشغيل إذا لم يعودا مطلوبين. تعطّل إصدارات المصدر المؤقتة بعد التحقق من النسخة المحفوظة؛ لا تحذف موارد أو أسرار. أي تعديل متزامن في WIF أو البيئة يراجع قبل الاسترجاع، ولا يكتب فوقه.

الملفات: `.github/workflows/aqari268-source-transfer.yml` و`scripts/aqari268_relay_source_reference.py`. اختبارات الرفض محلية ولا تستخدم أسرارًا أو شبكة. لا تتحقق صلاحية كلمة مرور المصدر بمجرد مطابقة المرجع؛ تختبر القراءة الفعلية داخل النافذة قبل بدء عداد SQL إن أمكن.

المراجع: [تشغيل GitHub اليدوي والفرع الافتراضي](https://docs.github.com/en/actions/how-tos/manage-workflow-runs/manually-run-a-workflow)، [إضافة إصدار إلى سر إقليمي](https://docs.cloud.google.com/secret-manager/regional-secrets/add-secret-version-rs)، [نقاط النهاية الإقليمية](https://docs.cloud.google.com/docs/security/compliance/regional-service-endpoints).
