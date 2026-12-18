# عقاري · قبول الحزمة F مع Codex

المرجع للمقارنة هو `cb5f78cb48a110cdb0978d826934cdf9bd677376`. تؤخذ نسخة F من رأس [المسودة #265](https://github.com/JJalal1/real-estate-uat-backend/pull/265). ثبّت SHA لكل بناء وأرفق بصمة الحزمة ونسخ Flutter وDart والمحرك وAGP وSDK وNDK وXcode وPods. استخدم البيانات الاصطناعية وإعدادات الخادم والأعلام نفسها في المقارنتين.

## Android

| البوابة | دليل القبول المطلوب |
| --- | --- |
| ‏AAB إنتاج واحد | بناء `productionRelease` بالهوية والتوقيع المعتمدين. إثبات وجود `armeabi-v7a` و`arm64-v8a` وطبقة Flutter لكل منهما. راجع `x86_64` في جهاز الاختبار وفهرس Play بحسب الحزمة الفعلية. استخدم إعداد تغليف الإنتاج المعتمد، بما فيه إبقاء `AQER_UAT_COMPRESS_NATIVE_LIBS` خارج البناء. |
| الحد الأدنى 7+ | عيّن الحد الفعلي من Manifest لـAPK الناتج وافحص فهرس الأجهزة. مرجع المصدر Flutter 3.38.10 يضبط `minSdkVersion` عند 24، ويطلب المشروع أكبر القيمتين 23 وحد Flutter. جرّب جهاز Android 7 أو محاكي API 24 يدعم المسار وبنية ARM32 فعلية ضمن القبول. |
| 4 و16 KiB | افحص إعداد `PAGE_ALIGNMENT_16K` في AAB. افحص جميع مقاطع `PT_LOAD` لكل مكتبة 64 بت في المجموعة، مع محاذاة لا تقل عن 16384 وتطابق باقي قسمة موضع الملف والعنوان على 16384. افحص محاذاة ZIP لكل APK من bundletool ومن Play. احفظ قائمة المكتبات ومصدر AAR وبصماته. شغّل الرحلات على أجهزة 4 و16 KiB وسجّل `adb shell getconf PAGE_SIZE`. |
| تنزيل 25–35 MB | استخدم `bundletool get-size total` مع ملف مواصفات كل جهاز وسجّل بايتات التنزيل المقدرة. سجّل بعدها حجم التنزيل الأولي وحجم التثبيت والتحديث من Play Console لكل جهاز وABI وكثافة ولغة. 26.88 MB هي قيمة APK ‏1868 على ARM64. |
| الموارد والاعتماديات | استخرج جرد DEX والموارد لكل APK ذي صلة وأثبت وجود نموذج ML Kit المحلي والحروف والأيقونات والخرائط، واستبعاد `androidx.test` و`org.junit` وحزم اختبار Flutter وموارد fixtures. قارن `mapping.txt` وتقارير R8 بعد البناء واحفظ بايتات الأصول وDEX والمكتبات في أعمدة مستقلة. |
| الخرائط والصور | مرر مورد `aqer_google_maps_client_key` من آلية البناء المصرح بها إلى مورد `productionRelease` خارج ملفات المصدر المعتمدة. اربط صلاحية المفتاح بتوقيع Play ومعرف تطبيق الإنتاج. اختبر Google Maps والطبقات الثلاث، ثم Android بلا خدمات Google حتى يظهر MapLibre. اختبر فحص صورة ML Kit المضمّن مع وضع الطيران من أول تشغيل. |
| تحديث الهوية نفسها | تحقق من توقيع APK ومن App Links ومن استئناف مسودة ورفع معلّق ورسالة غير مرسلة بعد تحديث حزمة القبول السابقة. جرّب الكاميرا وGPS والميكروفون ورفض الإذن. |

أوامر جمع الأدلة على ملفات البناء المعتمدة في مساحة Codex. يحدّد Codex المسارات من بيئة البناء.

```sh
bundletool validate --bundle="$AQARI_F_AAB"
bundletool dump config --bundle="$AQARI_F_AAB"
bundletool get-device-spec --output="$AQARI_F_DEVICE_SPEC"
bundletool get-size total --apks="$AQARI_F_APK_SET" --device-spec="$AQARI_F_DEVICE_SPEC"
apksigner verify --verbose --print-certs "$AQARI_F_APK"
zipalign -c -P 16 -v 4 "$AQARI_F_APK"
apkanalyzer manifest min-sdk "$AQARI_F_BASE_APK"
apkanalyzer manifest target-sdk "$AQARI_F_BASE_APK"
apkanalyzer dex packages --defined-only "$AQARI_F_BASE_APK"
readelf -lW "$AQARI_F_NATIVE_LIBRARY"
adb shell getconf PAGE_SIZE
```

يولّد Codex مجموعات APK بتوقيع القبول المعتمد ويكرر اختبارات المحاذاة والتوقيع والجرد على كل split مناسب. راجع [دعم 16 KiB](https://developer.android.com/guide/practices/page-sizes) و[تقدير حجم التنزيل](https://developer.android.com/tools/bundletool) و[APK Analyzer](https://developer.android.com/tools/apkanalyzer).

## iOS

احفظ `Podfile.lock` بعد تثبيت Pods في بيئة iOS المعتمدة، وأثبت إعادة التثبيت بلا إعادة حل صامتة. ابنِ أرشيف arm64 بتوقيع Codex ومفتاح الخرائط المقيد في `AqerGoogleMapsAPIKey` مع `AQER_GOOGLE_MAPS_IOS=true`. قارن App Thinning Size Report لكل طراز مؤهل، ثم App File Sizes في App Store Connect عند توفر القبول. تحقق من الحد الفعلي في `MinimumOSVersion` مقابل إعداد المصدر 15.5 واختبر iPhone قديمًا مدعومًا وآخر حديثًا.

افحص تطابق ملفات الخصوصية والاعتماديات والأذونات والروابط، واستبعد أهداف `RunnerTests` من الأرشيف. اختبر الخرائط وAPNs والروابط بعد إنهاء العملية، والعربية وعودة الجلسة من Safari والتطبيق. مرجع القياس [حجم تنزيل iOS وتثبيته](https://developer.apple.com/documentation/xcode/reducing-your-app-s-size).

## القياس على الجهاز والخادم

| المسار | طريقة المقارنة على المرجع وF |
| --- | --- |
| البدء | استخدم بناءين مماثلين لكل جهاز. سجّل عينات باردة ودافئة وعودة من الخلفية. سجّل زمن أول إطار وزمن جاهزية الرئيسية وp50/p95 لكل فئة، بـ30 تشغيلًا حيث أمكن. اختبر بدءًا من رابط ومفتاح خرائط غائب وإشعار على جهاز القبول. |
| الذاكرة والبطارية | سجّل ذروة الذاكرة وبعد الرجوع من الرئيسية والخريطة والمعرض والمحادثة. كرر فتح الخريطة بالخيارين وإغلاقها، وتصفح المعرض ثم كبّر صوره. احسب وقت المعالج واستيقاظات التطبيق والبيانات عند الانتقال للخلفية، مع فصل القياس على 4 و16 KiB. |
| الشبكة الضعيفة | قارن عدد الطلبات والبايتات في تصفح القائمة والمشتقات. اختبر Wi‑Fi ضعيفًا وشبكة مقاسة وانقطاعًا أثناء رفع الصور. سجّل الجزء المستأنف وحجم الإعادة، وتأكد من استرداد المسودة والرسالة والملف النشط بعد الإغلاق وتبديل الحساب والعودة. لا يتضمن الإيصال عناوين رفع حساسة. |
| ‏gzip | أكد عند قبول الدوحة أن ملف Cloud Run ذي 20 عاملًا يستخدم تهيئة JSON من `5939118c`. على الاستجابة الاصطناعية نفسها قارن `identity` و`gzip` و`gzip;q=0`، وافحص `Content-Encoding` و`Vary` وتطابق الجسم بعد الفك وبايتات السلك. أعد فحص PNG وPDF وعقد الكاش. |
| مراقبة ما بعد القبول | بعد إذن المالك، دوّن مؤشرات البدء والتعطل من Android vitals وXcode Organizer مع SHA والطراز والشبكة. تبقى قياسات التطبيق الحالية ضمن إعداد الموافقة المعتمد. |

دليل gzip الموروث فحص حاوية محلي لرد JSON اصطناعي متكرر من 20,840 إلى 565 بايت. تحقّقنا من وجود التهيئة نفسها في المصدر المعتمد ومن سلامة صيغة shell. قياس تفاوض الدوحة الفعلي يحتاج نافذة القبول التي يملكها Codex. [تقرير الضغط والأداء السابق](DOHA_PHASE1_PERFORMANCE_AR.md).
