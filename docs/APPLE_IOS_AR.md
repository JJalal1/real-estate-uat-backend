# بناء عقار للآيفون

يضم فرع `apple` مصدر أندرويد UAT 1868 عند `16e13f4` لتوحيد الشاشات العربية ورحلات الاستخدام وواجهة الخادم. تشمل المطابقة تحويل محادثة المساعد إلى الدعم بموافقة المستخدم، ومراجعة البلاغات وإشعارات الإيقاف المؤقت، واختيار المحافظة بالبحث. يوفّر مشروع `mobile_app/ios` واجهات iOS للوظائف الأصلية مثل تخزين الجلسة والتصوير والصوت والإشعارات.

## بناء التحقق

يعمل [مسار GitHub Actions](../.github/workflows/apple-ios.yml) عند الدفع إلى `apple` وعند فتح طلب دمج إليه. يستخدم macOS 26 وFlutter 3.38.10 وأدوات Xcode مع iOS SDK 26 أو أحدث. يطابق ملفات أندرويد ومسار بنائها الموقّع مع مرجع 1868، ويبني تطبيق iPhone غير موقّع يستهدف خادم الآيفون الاختباري. يشغّل تحليل Flutter واختبارات الخرائط والتحديث والإشعارات والاتصال الضعيف والصوت، إضافة إلى اختبارات اختيار المحافظة وتحويل المحادثة للدعم والبلاغات والإيقاف المؤقت. تتحقق اختبارات Laravel من توافق واجهة الخادم للمنصتين.

Flutter 3.38 يدعم Xcode 26 ويتضمن دعم دورة حياة `UIScene`. يستهدف المشروع iOS 15.5 لأجل اعتماد ML Kit. يتحقق مسار البناء من نسخة الجهاز لأن بعض إصدارات مكتبات ML Kit تحتاج جهاز iPhone لاختبارها على أجهزة Mac بمعالجات Apple Silicon. [إصدار Flutter 3.38](https://flutter.dev/blog/whats-new-in-flutter-3-38) · [متطلبات Apple](https://developer.apple.com/support/upcoming-requirements/) · [متطلبات ML Kit](https://developers.google.com/ml-kit/release-notes/)

## تجهيز UAT قبل عضوية Apple

يشغّل GitHub Actions قاعدة PostgreSQL مع PostGIS مؤقتة، ويطبّق عليها ترحيلات المشروع من الصفر. بعدها يشغّل API محليًا داخل المهمة ويتحقق عبر HTTP من صحة قاعدة البيانات، واستقلال نتيجة التحديث للآيفون، ونتيجة أندرويد الافتراضية، وخلو قائمة روابط Apple حتى ضبط الفريق. هذا الفحص يستخدم قاعدة مستقلة وبيانات اختبار.

خادم الآيفون الاختباري يعمل على `https://aqer-ios-uat-api-0f8y.onrender.com` من فرع `apple`. يصف [تعريف Render للآيفون](../render.apple-uat.yaml) بنية البيئة المستقلة مع Supabase وPostGIS وحاوية التخزين الخاصة `aqer-ios-uat`. تُضبط بيانات الاتصال والتخزين في إعدادات خدمة Render. [تعريفات Render](https://render.com/docs/blueprint-spec) · [إضافة PostGIS في Supabase](https://supabase.com/docs/guides/database/extensions/postgis)

سجّل تطبيق iOS في مشروع **Firebase الاختباري** بمعرّف `com.aqer.yemen.ios.uat`. نزّل ملف `GoogleService-Info.plist` للإعداد المحلي، وطابق مشروع Firebase مع `FCM_PROJECT_ID` عند تهيئة الخادم. إذا توفرت فوترة Google Maps في المشروع الاختباري، فعّل **Maps SDK for iOS** وقيّد المفتاح بمعرّف الحزمة وخدمة الخرائط. تسجيل تطبيق Firebase وتجهيز الخرائط ممكنان قبل إضافة مفتاح APNs. [تسجيل iOS في Firebase](https://firebase.google.com/docs/ios/setup) · [تهيئة Maps SDK for iOS](https://developers.google.com/maps/documentation/ios-sdk/config)

من جذر المستودع، افحص الملف والمفتاح محليًا بعد ضبط مسار الملف واسم مشروع Firebase في بيئتك. يطابق الفحص معرّف الحزمة واسم المشروع ويتحقق من صيغة مفتاح الخرائط. إعدادات الفوترة وتقييد المفتاح تتحقق منها في Google Cloud.

```bash
python3 scripts/check_ios_google_config.py \
  --firebase-plist "$AQER_IOS_FIREBASE_PLIST" \
  --bundle-id com.aqer.yemen.ios.uat \
  --expected-firebase-project "$FCM_PROJECT_ID" \
  --check-maps-key
```

احتفظ بملف Firebase والمفتاح في إعدادات الجهاز المحلية. بعد تفعيل عضوية Apple، أضف مفتاح APNs إلى Firebase، وأضف `Team ID` إلى خادم الآيفون لتفعيل روابط التطبيق. [تهيئة APNs في Firebase](https://firebase.google.com/docs/cloud-messaging/ios/client)

## إعداد نسخة UAT على جهاز

1. افتح `mobile_app/ios/Runner.xcworkspace` في Xcode بعد تنزيل الحزم. اختر فريق Apple ومعرّف حزمة UAT المسجّل في إعدادات Signing & Capabilities. معرّف التحقق الافتراضي هو `com.aqer.yemen.ios.uat`.
2. ضع إعدادات الجهاز في `mobile_app/ios/Flutter/Aqer.local.xcconfig`. الملف مخصّص للجهاز ومُستبعد من Git. يطابق معرّف الحزمة القيم المسجلة لدى Apple وGoogle وFirebase. نطاق الروابط يُكتب بلا بروتوكول، وتطابقه قيمة `APP_SHARE_BASE_URL` مع HTTPS.

   ```xcconfig
   AQER_IOS_BUNDLE_ID = com.aqer.yemen.ios.uat
   AQER_IOS_ASSOCIATED_DOMAIN = aqer-ios-uat-api-0f8y.onrender.com
   AQER_IOS_MAPS_API_KEY = REPLACE_WITH_IOS_RESTRICTED_KEY
   AQER_IOS_FIREBASE_PLIST = /absolute/path/to/GoogleService-Info.plist
   ```

3. شغّل Maps SDK for iOS بمفتاح مقيّد بمعرّف الحزمة. فعّل Push Notifications في ملف التوفير، وأضف مفتاح APNs إلى مشروع Firebase الخاص بالاختبار. استخدم إعداد Firebase المطابق للحزمة. [إعداد Google Maps على iOS](https://developers.google.com/maps/documentation/ios-sdk/config) · [إعداد Firebase وAPNs](https://firebase.google.com/docs/cloud-messaging/ios/client)
4. استخدم API منفصلًا لاختبار تغييرات iOS على الخادم. خصّص `IOS_APP_LINK_TEAM_ID` و`IOS_APP_LINK_BUNDLE_ID` لرابط التطبيق، وتحقق من استجابة HTTPS المباشرة لملف `/.well-known/apple-app-site-association`. يحتوي الملف على معرّف التطبيق المطابق لمسار `/l/properties/*`. اضبط `FCM_IOS_BUNDLE_ID` ومشروع FCM وحساب الخدمة والإعدادات القائمة لتسجيل الأجهزة وصف المهام على البيئة المعتمدة. [إعداد روابط Apple](https://developer.apple.com/documentation/xcode/supporting-associated-domains)

من مجلد `mobile_app` على Mac مع القيم الخاصة ببيئة UAT:

```bash
export AQER_IOS_API_BASE_URL=https://aqer-ios-uat-api-0f8y.onrender.com/api
export AQER_IOS_SHARE_BASE_URL=https://aqer-ios-uat-api-0f8y.onrender.com
cp ../docs/ui-transplant-v3/pubspec_overrides.yaml pubspec_overrides.yaml
flutter pub get
flutter run -d "$AQER_IOS_DEVICE_ID" \
  --dart-define=APP_ENVIRONMENT=uat \
  --dart-define=API_BASE_URL="$AQER_IOS_API_BASE_URL" \
  --dart-define=APP_SHARE_BASE_URL="$AQER_IOS_SHARE_BASE_URL" \
  --dart-define=AQER_GOOGLE_MAPS_IOS=true
```

## حزمة IPA وTestFlight

مسار GitHub ينتهي ببناء تحقق غير موقّع. بعد اعتماد فريق Apple وإعداد التوقيع، يُبنى الأرشيف على Mac مخوّل. اختر رقم بناء iOS جديدًا في App Store Connect، ومرّره أيضًا إلى `APP_BUILD_NUMBER` ليطابق فحص التحديث. ربط زر التحديث الرسمي يحتاج `APP_STORE_APP_ID` أو `APP_TESTFLIGHT_INVITE_CODE` عند اعتماد دعوة عامة. اضبط `IOS_MIN_SUPPORTED_BUILD` و`IOS_LATEST_BUILD` و`IOS_STORE_URL` و`IOS_UPDATE_MESSAGE` على البيئة المطابقة فقط.

```bash
flutter build ipa --release \
  --build-number="$AQER_IOS_BUILD_NUMBER" \
  --dart-define=APP_BUILD_NUMBER="$AQER_IOS_BUILD_NUMBER" \
  --dart-define=APP_ENVIRONMENT=uat \
  --dart-define=API_BASE_URL="$AQER_IOS_API_BASE_URL" \
  --dart-define=APP_SHARE_BASE_URL="$AQER_IOS_SHARE_BASE_URL" \
  --dart-define=AQER_GOOGLE_MAPS_IOS=true \
  --dart-define=APP_STORE_APP_ID="$AQER_IOS_STORE_APP_ID"
```

توجد الحزمة المحلية في `build/ios/ipa/`. عند اعتماد الرفع، راجع الأرشيف في Xcode Organizer واستخدم حساب App Store Connect المخوّل لإضافة البناء إلى مجموعة TestFlight الداخلية. [دليل إصدار Flutter على iOS](https://docs.flutter.dev/deployment/ios)

## قبول المطابقة على جهازين

قارن iPhone موقّعًا مع أندرويد 1868 باستخدام نفس عينة بيانات UAT والأدوار. سجّل حفظ المصدر ورقم البناء وإصدار النظام لكل جهاز.

| المسار | التحقق على iPhone |
| --- | --- |
| الواجهة العربية | الرئيسية والبحث والتفاصيل والتنقل، مع مقارنة الخط والتباعد وRTL وحالة لوحة المفاتيح. |
| الخرائط | إذن الموقع، حركة الخريطة، العلامات والنتائج والرسم، ثم العودة بدون تغيير خيارات البحث في الرئيسية. |
| الحساب والعمل دون اتصال | استعادة الجلسة، عزل بيانات الحساب بعد الخروج وتبديل المستخدم، استرجاع مسودة، وانتظار الرسالة في الطابور ثم تسليمها مرة واحدة بعد عودة الاتصال. |
| الكاميرا والملفات والصوت | التقاط السيلفي بالكاميرا، اختيار الصور والمستند وعرض PDF، طلب إذن الميكروفون، الإملاء العربي والعودة إلى التسجيل عند عدم توفره. |
| الإشعارات والروابط | رفض الإذن وقبوله وتحديث التسجيل، فتح الإعلان من Safari، ضغط إشعار متعلق بالحساب الحالي، ثم التحقق بعد تسجيل الخروج. تختبر إشعارات APNs على جهاز فعلي لأن iOS قد يؤخّر رسائل الخلفية أو يتجاوزها، خصوصًا بعد إغلاق التطبيق بالسحب. [إشعارات الخلفية](https://developer.apple.com/documentation/usernotifications/pushing-background-updates-to-your-app) |
| دعم 1868 | عرض التحويل من المساعد وقبول المستخدم، استلام الموظف للمحادثة الأصلية، مراجعة البلاغات، وعرض إشعار الإيقاف المؤقت ووقته بتوقيت اليمن. |
| الصلاحيات | النشر والمراجعة والمحادثة والمالية بأدوار المستخدم والدلال والدعم والإدارة، مع مقارنة النتائج والحدود المطبّقة من الخادم. |
