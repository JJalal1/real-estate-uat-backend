# عقاري | تسليم دخول Google وفحوص Firebase للقبول الخاص

المصدر الأساس هو رأس ‎[#270](https://github.com/JJalal1/real-estate-uat-backend/pull/270) المثبّت `b40abcc1af2b291a2e0c3a8c7688fe8647ca8c74`. تقتصر الإضافة على تطبيقَي Flutter وجسرَي Firebase وتوثيق التسليم. يبقى دخول الموقع عبر جلسة IAP في المتصفح وفق [عقد ‎#270](AQARI_268_PRIVATE_ACCEPTANCE_TRANSPORT_AR.md).

## وصفة دخول المالك

يستخدم البناء الجانبي `lib/main.dart` وتعريفات `APP_ENVIRONMENT=uat` و`API_BASE_URL` و`AQARI_PRIVATE_IAP=true` و`AQARI_PRIVATE_IAP_ORIGIN` و`AQARI_PRIVATE_IAP_AUDIENCE` وفق العقد السابق. فعّل `AQARI_PRIVATE_IAP_GOOGLE=true` في بناء المالك. اتركه غائبًا في بناء الهندسة لإظهار الإدخال اليدوي، وفي التشغيل العادي يظل ناقل القبول بأكمله معطلًا. مصدر الاعتماد في بناء المالك هو Google Sign-In الرسمي.

| موضع التهيئة | المطلوب من Codex |
|---|---|
| IAP | استخدم معرّف عميل OAuth المعتمد للجمهور في `AQARI_PRIVATE_IAP_AUDIENCE`. راجع عملاء المنصات وقائمة الوصول البرمجي في IAP وعضوية حسابَي المالك والمراجع في IAM. يتحقق IAP من التوقيع والسماح، ويطبّق Laravel صلاحيات عقاري بعده. |
| Android | طابق عميل OAuth القائم مع معرّف حزمة بناء القبول وبصمة SHA-1 لشهادة ذلك البناء. يُمرّر الجمهور إلى Credential Manager عبر `serverClientId` مباشرة. |
| iPhone | أضف `GIDClientID` العام والـ URL scheme المعكوس لعميل iOS المعتمد إلى `Info.plist` عبر وصفة البناء. حافظ على بقية URL schemes وهويّة الحزمة والتوقيع. الجمهور يأتي من تعريف Dart عبر `serverClientId`. |
| الاعتماديات | استخدم Flutter `3.38.10` وقفل Pub لهذه الإضافة. يثبت القفل `google_sign_in 7.1.1` وAndroid `7.0.3` وiOS `6.3.5`. اختيار إصدار Android يبقي توافق وصفة Gradle القائمة، من دون ترقية AGP أو رفع حدود Android 7 / API 24 وiOS 15.5. |

ينقل التطبيق Google ID token في `Proxy-Authorization` حصريًا إلى أصل HTTPS المعتمد، وتبقى `Authorization` لـLaravel. يحتفظ الناقل بالاعتماد في الذاكرة. يتولى SDK جلسة Google على الجهاز وتجديدها. يجرب التجديد قبيل الانتهاء ويجمع الطلبات المتزامنة في محاولة واحدة إذا لزم التجديد عند الانتهاء. قد تعرض آلية Google في Android اختيار الحساب، وتعود شاشة الدخول عند تعذر التجديد. يبقى معرض الصور والمستندات وقناة الفيديو بنطاقات `Range` على الناقل نفسه. يظل الرفع المباشر إلى GCS مستقلًا.

عند فتح جلسة Google جديدة بعد بدء عملية التطبيق، تُفرغ جلسة Laravel المحلية السابقة قبل فتح البوابة حتى لا تُستعاد تحت شخص مختلف. يستمر حساب Laravel نفسه أثناء تجديد Google لنفس المعرّف في العملية الجارية. الخروج من Laravel أو تبديل الحساب يقفل الناقل ويلغي الطلبات ويمسح بيانات القبول. رفض IAP يعيد المستخدم إلى بوابة الدخول. يستدعي التبديل من تلك البوابة تنظيف جلسة Laravel أولًا، وتظهر إمكانية التبديل كذلك للضيف في صفحة الحساب. تظل نسخة المالك 1868 على هويتها المنفصلة.

## وصفة App Check والقياس

| الوظيفة | إعداد بناء القبول الجانبي |
|---|---|
| App Check الرسمي للأجهزة المدعومة | المسار الحالي في الجسرين تحت `AQER_FIREBASE_APP_CHECK=true` وراية المنصة التي تضبطها وصفة Codex. Android يستخدم Play Integrity وiOS يستخدم App Attest مع DeviceCheck. |
| App Check للمحاكي أو الاختبار المعزول | أضف `AQER_FIREBASE_APP_CHECK=true` و`AQER_FIREBASE_APP_CHECK_DEBUG=true`. اقتصر على تطبيق Firebase للقبول ذي الإعداد المطابق لهويّة البناء. اترك راية إثبات المنصة الأصلية مطفأة في وصفة هذا البناء حتى يختار طبقة التصحيح وحدها. |
| إشارات اصطناعية اختيارية | أضف `AQER_FIREBASE_TELEMETRY=true` و`AQER_FIREBASE_ACCEPTANCE_SMOKE=true` وفعّل `aqer_firebase_diagnostics` على Android أو `AqerFirebaseDiagnostics` على iPhone، مع مكتبات Analytics وCrashlytics وPerformance المثبّتة في وصفة Codex. أبقِ القياس الآلي لمسارات الشبكة خارج هذه الوصفة. |

يوفّر Codex إعداد Firebase المطابق للتطبيق والإعدادات العامة اللازمة لمكتباته الاختيارية. على Android يمر الجسر الحالي عبر إعداد `PushFirebase`، لذا تحتاج الوصفة `AQER_PUSH_ENABLED` وبيانات تطبيق Firebase المطابقة. يظل تسجيل FCM تحت عقده الحالي وإذن المستخدم. تظل إعدادات الواجهة الخلفية وإدارة Firebase من مسؤولية Codex. استخدم `observe` في القبول عند اعتماد نافذة التحقق. المسار الموجود `POST /api/app-check/verify` يتطلب جلسة Laravel ويعيد حالة إثبات فقط. يبقى عملاء الإصدارات القديمة على عقدهم السابق.

في بوابة القبول، يُدخل المشغّل سر App Check المسجل مسبقًا عبر الحقل المقنّع «تهيئة App Check للاختبار». يحصل عليه المشغّل عبر قناة خاصة. لا يُضاف إلى وصفة البناء ولا إلى Git أو إيصالات القبول. مسار التصحيح يستدعي عملية Firebase الرسمية `exchangeDebugToken` عبر اتصال TLS مباشر إلى `firebaseappcheck.googleapis.com`. يحتفظ بالسر والإثبات في الذاكرة، ويفصلهما عن اعتمادي Google IAP وLaravel. يتلقى مسار Laravel المحدد الإثبات قصير العمر وحده. يُمسح السر والإثبات عند انتهاء نطاق الحساب أو إغلاق العملية. من صفحة الحساب بعد دخول Laravel، يختبر زر «فحص App Check للقبول» المسار الموجود. سجّل حالة الخادم `valid` أو `missing` مع هوية نسخة الاختبار ووقت القياس، دون قيم الترويسات.

زر «تسجيل إشارات Firebase اختبارية» في الحساب يمرر الاسم الثابت `aqer_uat_smoke` إلى Analytics، واستثناءً اصطناعيًا غير قاتل إلى Crashlytics، وقياسًا ثابتًا إلى Performance. لا يمرر حساب Laravel أو Google أو رقم عقار أو مرفقًا أو جسم طلب أو استثناءً التقط من المستخدم. تظل بيانات تشغيل SDK المعتادة على مشروع Firebase المعزول. نجاح الزر يعني أن الجسر استدعى كل SDK، ويُستكمل إثبات الوصول بمشاهدة الإشارات الثلاث في مشروع القبول. لا تستدعي الأزرار إرسال إشعار.

المراجع الرسمية. [IAP للمحمول](https://docs.cloud.google.com/iap/docs/authentication-howto) · [Google Sign-In لـFlutter](https://pub.dev/packages/google_sign_in/versions/7.1.1) · [تهيئة Google Sign-In لـiOS](https://developers.google.com/identity/sign-in/ios/start-integrating) · [عملية App Check لتبادل سر التصحيح](https://firebase.google.com/docs/reference/appcheck/rest/v1/projects.apps/exchangeDebugToken) · [سلوك موفر التصحيح الافتراضي](https://firebase.google.com/docs/app-check/android/debug-provider).

## التحقق

- نجح 17 اختبارًا محليًا في `private_acceptance_transport_test.dart` و`firebase_debug_app_check_test.dart` و`firebase_signals_test.dart` على HTTPS حلقي وإجابات Google وFirebase اصطناعية. نجحت ثلاثة اختبارات Firebase عند تفعيل الرايات أيضًا، و117 اختبارًا للموقع وستة لإعداد Firebase.
- مرّ 1,784 اختبار Flutter في تشغيل الانحدار العام وتُخطّي 14. ظهرت ثلاثة إخفاقات في وضع `local` وأعدنا إنتاجها على `b40abcc1`. نجحت الحالات الثلاث، بالإضافة إلى ثلاث حالات مرتبطة، عند تشغيل ملفات `deep_link_origin_guard_test.dart` و`launch_readiness_wave4_test.dart` و`uat_compiled_environment_test.dart` بتعريفي UAT وHTTPS المعتمدين في الاختبار. مرّ تحليل Dart للملفات المتأثرة مع ملاحظتي إهمال API موجودتين سابقًا في صفحة الحساب.
- عند اعتماد نافذة الدوحة، يثبت Codex على Android وiPhone الحقيقيين دخول المالك والمراجع، رفض الحساب خارج صلاحيات IAP، تجديد الاعتماد والخروج وتبديل الحساب، والصور والمستندات والفيديو مع التقديم `206` ونهاية المدى `416`. يجرب أيضًا وضع الهندسة على بناء منفصل.
- على محاكٍ وبناء اختبار ذي إعداد Firebase الموافق، يثبت Codex إعادة `valid` في وضع المراقبة، ثم `missing` من عميل بلا إثبات. يتأكد من وصول إشارات Firebase الثلاث واستبعاد الأسرار ومعرّفات الحساب من الإيصالات. تبقى اختبارات الاتصال بالدوحة وإشارات Firebase الفعلية وبناء الأجهزة ضمن جولة Codex.
