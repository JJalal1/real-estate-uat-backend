# عقاري: ملحق C04 للبناء وقبول المتجرين

هذا ملحق تحضيري لـ[الجرد](AQARI_DOHA_PRIVATE_PREPARATION_20261211_AR.md)، لا بديل لوصفة C04 المحفوظة ولا إذن بناء/نشر. المرفق الخاص بقي محليًا؛ المصفوفة التالية تلخص فقط التسليم المطلوب من البنية والبناء. المصدر `73e2c8ad149ab21d72fdca1998d1c414317f8c74` في #261، والاسم الظاهر المطلوب **عقاري** دون تغيير package/bundle المسجل.

تحديث13 ديسمبر: أُنجز البناء الشخصي المسموح دون متاجر في [إيصال التجربة الخاصة](AQARI_PRIVATE_PERSONAL_BUILDS_20261213_AR.md). حسابات المتاجر والتوزيع عبرها مؤجلة وليست مانعًا للقبول الخاص. نتائج هذا الملحق المؤرخة11 ديسمبر لا تُستعمل بدل metadata الثنائيات الأحدث؛ خصوصًا أن APK الفعلي مع Flutter3.38.10 يطلب minSdk24، لا23. يحتاج دعمAPI23 مراجعة Work قبل الإطلاق.

## ما ثبت وما بقي

أشجار المصدر: backend `4eaf92b511a05e401ca916d6da1f199aa5196313`، mobile `7d09ad435790b6e5a7f43cc61fda5086085b9389`، web `79fd9436f272f7c4d697e8fe9cabd61a99ff21f4`. تظل C04 القديمة مرجع تاريخي مصدره #250، بينما manifest الجديد يثبت ملفات #261. لا يُعد خلط SHA المصدر مع آخر APK أو نجاح Simulator دليل حزمة متجر موقعة.

مرجع Android المالك1868 محفوظ: فرع `release/alazzi-1868-support-handoff`، SHA `16e13f4406780c88290284095e3cb8d5bce42d80`، APK SHA256 `0ad54adef5d4ebc8834107660cedb825b2cf23de2136fbc04683aea6645904ca`؛ هويته `com.aqer.yemen.uat.offline`. إيصال1902 محفوظ في #248، ولا يثبت هوية متجر أو مصدر بناء نهائي جديد.

| المجال | الحالة من المصدر/الموارد | الدليل اللازم قبل وصفه مقبولًا | المسؤول/الاعتماد |
|---|---|---|---|
| Android SDK | compile/target36، حد Gradle الأدنى23 لكن الفعلي مع Flutter3.38.10 هو24؛ JDK17، AGP8.10.1، Gradle8.11.1، Kotlin1.8.22، NDK28.1.13356709، Build Tools36.0.0 | AAB manifest فعلي، versionCode/versionName بلا تراجع، dependency/native inventory؛ تسوية دعمAPI23 مع Work | نحن للبناء؛ Work لأي تعديل توافق |
| هوية Android | UAT offline وشهادته معروفتان؛ SHA256 `8d878aa972d1b101025b2f1b6b8c60c0783f5f80d901e1e57de97b718f6726f3` | production applicationId المسجل، شهادة upload، شهادة Play App Signing، أرقام آخر إصدار من الحساب | المالك يوفر المرجع/الصلاحية، لا مفاتيح جديدة |
| Android AAB/64-bit/16KB | إعداد NDK حديث وحده لا يكفي؛ لا AAB جديد في الجولة | `arm64-v8a`، ELF alignment لكل `.so` بما فيها Flutter/plugins، ZIP alignment/APK مولّد من AAB، تشغيل حقيقي على16KB وقبول كل المسارات الأصلية | نحن للتحقق؛ Work لإصلاح مكتبة غير متوافقة |
| Flutter/Dart | Android التاريخي3.27.3/3.6.1؛ iOS وWork3.38.10/3.10.9؛ SDK PATH محلي غير معتمد | اختيار موحد مرشح3.38.10/3.10.9، effective pubspec.lock معتمد، lock hash وتسجيل resolution/override، دون ترقية تلقائية | Work تعتمد الحسم، نحن ننفذ وصفة البناء |
| iOS toolchain | Podfile min15.5؛ وصفة device runner macos-26 موجودة، Simulator القديم Xcode16.4 غير دليل متجر | اختيار إصدار Xcode دقيق وSDK مثبتين وتسجيل `xcodebuild -version` وSDK build؛ الآن Xcode26+/iOS SDK26+، يعاد التحقق عند التنفيذ | نحن؛ لا macOS job الآن |
| iOS Archive/IPA | bundle القبول `com.aqer.yemen.ios.uat`؛ لا Team أو profile مثبتين من الاعتمادات الحالية | App ID المسجل، Team، distribution cert+private key قائم، provisioning مطابق، ExportOptions، codesign/entitlements والتحقق من صلاحية profile | صلاحية Apple من المالك؛ نحن للاستيراد المؤقت والبناء |
| iOS dependencies | Podfile موجود، لا Podfile.lock مثبت | Work تسلم lock الفعلي/حل الاعتماديات، hashes لـPods وSDKs، لا pod update صامت | Work ثم نحن |
| APNs/FCM | Firebase UAT registrations ومفتاح Maps iOS موجودان؛ APNs غير مثبت | `aps-environment` مطابق لمسار التوزيع، Team/bundle وFirebase plist مطابقان، token rotation، إشعار على iPhone فعلًا | المالك/عضو الاعتماديات؛ نحن للربط وإيصال الجهاز |
| Privacy manifests | Runner PrivacyInfo موجود؛ أسباب file timestamp `C617.1/3B52.1` وUserDefaults `CA92.1` مسجلة في المصدر | فحص aggregate archive وكل SDK، مشروعية Required Reason APIs، signatures للـSDKs المطلوبة، payload مع telemetry flags الفعلية | Work للمحتوى والـSDK؛ نحن للأرشيف والقياس |
| Firebase/Maps Android | Maps key مقيد offline وSHA1 `8716d831c2102bd72dd8c90b18b19b5acaa25ad4` | مطابقة signing النهائي وملف google-services للحزمة؛ استخدام package آخر يحتاج تسجيلًا معتمدًا، لا إلغاء القيود | نحن مع مرجع الهوية من المالك |
| روابط المشاركة | عناوين القبول/API الخاصة ليست نطاق مشاركة عامًا معتمدًا | assetlinks مع شهادة Play الفعلية وAASA مع Team+bundle تحت HTTPS المعتمد، deep-link cold/warm، Safari fallback | Work للعقد؛ المالك للنطاق لاحقًا؛ نحن للربط |
| اسم عقاري | يمكن حقن اسم UAT Gradle واسم iOS؛ اسم Android production ما زال ثابتًا قديمًا في build.gradle | تعديل Work للمصدر والموارد، فحص الاسم تحت الأيقونة وأذونات النظام والسجلات والمتجر، دون تبديل الهوية | Work الأولى؛ لا تعديل software من هذا الفرع |
| توقيع آمن/CI | signing importer وguard القديم محفوظان؛ لا workflow جديد | تشغيل يدوي من SHA allowlist، protected environment، مراجعة الصلاحيات، OIDC قصير العمر، استيراد ephemeral مع cleanup، pin actions/toolchain | نحن بعد اعتماد المصدر والنافذة |
| قبول الأجهزة | نتائج Android قديمة محفوظة، لا جهاز/IPA جديد على #261 | Android فعلي بما فيه16KB، iPhone فعلي، كاميرا/GPS/Maps/صور/مستندات وFCM/APNs، شبكات ضعيفة وخلفية/relaunch | نحن لاختبار البنية؛ Work لإصلاح السلوك |
| Safari | كود C02/session وWeb Push موجود، private HTTPS transport غير محسوم | أصل آمن، جلسة/CSRF/logout، منع cache للحساب، صورة عامة ومستند محمي، Safari/Web Push في وضعه المدعوم | Work+نحن بعد Sites/طريقة الوصول |
| سياسات المتجر | تقارير البرمجيات ليست قبول Console | روابط Privacy/deletion/support علنية عند تقديم المتجر، Data Safety/App Privacy توافق payload الفعلي، reviewer account عادي وقناة تحقق قابلة للاستخدام | Work للبرمجيات، المالك للسياسة والحساب، نحن لأدلة البناء |

المتطلبات الحالية تحققت من المصادر الرسمية: [Google Play API36](https://support.google.com/googleplay/android-developer/answer/11926878)، [Android16KB](https://developer.android.com/guide/practices/page-sizes)، [Apple المتطلبات الحالية](https://developer.apple.com/support/upcoming-requirements/). في أبريل2027 تنتقل Apple إلى SDK27 وtarget iOS15 على الأقل؛ min15.5 الحالي يتجاوز شرط OS، لكنه لا يعوض SDK قديمًا. [متطلبات التقديم القادمة](https://developer.apple.com/app-store/submitting/). فحص privacy يجب أن يشمل SDKs الفعلية لا Runner فقط. [متطلبات SDKs](https://developer.apple.com/support/third-party-SDK-requirements/).

## وصفة البناء المقترحة، لا أوامر منفذة

1. protected environment يثبت SHA المعتمد وAPI/SHARE origins المعتمدة. checkout exact SHA، `persist-credentials:false`، رفض fork/PR secrets، صلاحيات contents:read وid-token فقط عند الحاجة إلى GCP. لا تعديل تلقائي للمصدر أو lock.
2. تسجيل toolchain وcomponent trees وhashes قبل resolution. تثبيت Flutter/Dart المعتمدين، JDK/SDK/NDK أعلاه وCocoaPods/Ruby/Xcode برقم محدد؛ إثبات effective lock وPodfile.lock مع Work. لا استخدام Flutter من PATH لمجرد أنه أحدث.
3. استيراد signing القائم عبر السكربت المحفوظ وإثبات الشهادة، بملفات مؤقتة محمية. أي debug fallback=false. UAT وproduction وصفان منفصلان؛ لا نوقع production بمفتاح UAT أو نغير معرفًا مسجلًا.
4. نسخ Firebase config المطابق للهوية من المخزن، وحقن Maps المقيد. لا أسرار DB/Cloud Tasks/Gemini/SA في dart-defines أو التطبيق أو artifacts. Firebase client config ليس تصريح وصول للبيانات، لكنه يخضع لقيود الهوية/قواعد الخدمة.
5. بيانات defines غير سرية بعد إغلاق العوائق: `APP_ENVIRONMENT=uat`، `APP_BUILD_NUMBER` رقم معتمد، `APP_PACKAGE_ID` هوية ذلك التطبيق، `API_BASE_URL` الأصل الخاص الذي أثبتت وسيلة وصوله، و`APP_SHARE_BASE_URL` المعتمد. Maps Android/iOS وranked discovery تحفظ السلوك الموافق1868؛ tracing وFirebase telemetry/App Check flags تبقى false ما لم يعتمد اختبارها منفصلًا.
6. Android store recipe بعد توفر هوية المتجر: `flutter build appbundle --release --build-number=<approved> --dart-define-from-file=<reviewed-nonsecret-file>`، ثم فحص bundletool/manifest/native libs وتوقيع upload وشهادة Play. APK قبول منفصل بنفس المصدر مع الهوية المصرح بها، وليس بديل AAB.
7. iOS recipe على macOS المعتمد: `pod install --deployment` بعد تسليم lock؛ ثم `flutter build ipa --release --build-number=<approved> --export-options-plist=<approved-profile>` مع نفس defines/API. الاسم `AQER_IOS_APP_NAME=عقاري` وbundle/team/profile يؤخذان من الهوية الموجودة. Simulator `--simulator --no-codesign` إيصال مستقل لا يثبت Archive/IPA/APNs.
8. إيصال كل build: SHA كامل، trees، lock hashes، flags مع تنقيح غير العام، image digest إن وجد، package/bundle، versionCode/CFBundleVersion، cert fingerprints، SDK/runner/compiler، native inventory، SHA256 وحجم AAB/APK/IPA، اختبارات فعلية ورابط run. حذف keystore/profile/p12/Google config الخاص وexport logs الحساسة قبل artifacts؛ retention محدودة. فشل artifact upload لا يبرر نشره في مستودع عام أو GitHub Release بلا اعتماد.

الوصفة ليست قابلة للتنفيذ النهائي قبل إغلاق حقول null في manifest: API origin/نقل IAM الخاص، version/build number، effective locks، store IDs/Apple Team وتوقيع المتجر، Xcode الدقيق، image/base digests. لا توجد حزمة جديدة جاهزة للتنزيل من هذه الجولة ولا تشغيل GitHub أُطلق.

## التسليم إلى Work

- حفظ عقود #257–261؛ لا تغييرات API فرضناها. تزويدنا ببيان تغيير العقد عند كل SHA لاحق.
- حسم Flutter الموحد وlocks وPodfile.lock، والاسم الظاهر production، ومصدر كل native SDK وRequired Reason APIs.
- تصميم private HTTPS transport ومتطلبات session/CSRF/Service Worker مع الموقع؛ لا تضمين GCP credentials في العميل.
- حسم max deliveries5/8 وworker identity/OIDC/HMAC وbackward compatibility للمهاجرات/الأحداث، ثم نكمل الربط دون تعديل منطقها.
- تظل قرارات UGC والخصوصية والاسم والسياسات والمراجعة البشرية ومتطلبات المزودين ضمن Work والمالك؛ هذا الملحق لا يغلقها بمجرد بناء ناجح.
