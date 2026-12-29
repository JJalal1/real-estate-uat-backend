# إصلاح اعتماديات بناء الدوحة فوق #320

المصدر المقبول `d6abda85a04d2e39c356997d6b956e7ccddf5fdc` اجتاز 98 اختبارًا و1,346 تحققًا في Cloud Build `a1412555-67a5-4390-a2f7-75ec87d0d353`. توقف البناء قبل إنتاج صورة التشغيل عند Composer audit: سبعة تحذيرات في أربع حزم. لا تُتجاهل هذه البوابة ولا تُستبدل الاعتماديات خارج ملف القفل.

التعديل المحدود يحدث `composer.lock` فقط داخل Laravel: email-validator إلى 4.0.7، commonmark إلى 2.12.1، Carbon إلى 3.17.0، nette/utils إلى 4.1.7. يتطلب email-validator الجديد doctrine/lexer ^3.0.3، لذلك يُحدّث من 3.0.1 إلى 3.0.3 كذلك. تبقى قيود composer.json وجميع حزم التطوير وبقية حزم التشغيل محفوظة.

تظل واجهة Work #315 مساوية لشجرتها المقبولة، وتظل جميع ملفات تطبيق Laravel والعقد #316 مساوية للمصدر الأصلي باستثناء ملف قفل الحزم. تتحقق وصفة التجهيز من هذه الحدود ومن الإصدارات الخمسة بالتحديد قبل إنشاء البيان. تتضمن الاختبارات رفض أي حزمة إضافية أو تغيير لقيود المشروع أو حزم التطوير. لا ترحيل ولا GRANT ولا تغيير RLS أو إعداد الدخول أو النطاق.

مراجع إصلاحات المنبع:

كشف بناء صورة التشغيل أيضًا تحويل نهايات الأسطر إلى CRLF في `infra/doha/web-public/entrypoint.sh` أثناء تجهيز السياق على Windows. يثبت التصحيح LF لهذا الملف وحده عبر .gitattributes دون تغيير أوامره، ويضيف فحصًا لبايتات الملف الملتزم والملف المجهز فعليًا. لا يدخل أي تعديل آخر إلى إعداد تشغيل الخدمة.

يثبت Dockerfile مدخل أندرويد أمر بدء Laravel الأصلي `/var/www/html/docker/uat-entrypoint.sh` صراحةً. بذلك لا يرث مغلف حقن HTML الخاص بالموقع الذي يشترط `APP_URL=https://aqariye.com`، ويبقى عنوان API المعتمد لأندرويد كما هو. تظل بوابة المسارات وفحص الإنتاج وعدم تشغيل الترحيلات محفوظة، ولا تتغير إعدادات Cloud Run لهذا الغرض.

- https://github.com/egulias/EmailValidator/security/advisories/GHSA-gqww-hx7q-rvqm
- https://github.com/egulias/EmailValidator/security/advisories/GHSA-8fc8-4g95-gg3h
- https://github.com/egulias/EmailValidator/security/advisories/GHSA-9h5m-6mj8-8r36
- https://github.com/thephpleague/commonmark/security/advisories/GHSA-5gh6-chcf-gvwv
- https://github.com/CarbonPHP/carbon/security/advisories/GHSA-5cvh-686p-h46c
- https://github.com/CarbonPHP/carbon/security/advisories/GHSA-3hfg-7jjg-93f8
- https://github.com/nette/utils/security/advisories/GHSA-hccp-p4jh-xqp3

بناء المدخل العام لأندرويد يجب أن يمتد من digest الصورة الرئيسية الناتجة نفسه، مع شجرة Laravel واحدة في الصورتين. إثبات الاختبارات الحية وأرقام المراجعات يوضع في حزمة تشغيل منفصلة، ولا تعني هذه الوثيقة أن المرور حُوّل أو أن الإدارة أصدرت قبولًا نهائيًا.
