# عقاري | تسليم مصدر المرحلة الأولى

يجمع فرع الإصدار رأس [مسودة ‎#285](https://github.com/JJalal1/real-estate-uat-backend/pull/285) `5bbf113f37ef221c734bce5b7db5f7d82f8c716f` ورأس `main` عند `4d1d16fdba5332157c90763c6cd40531fa137359`. رأس ‎#285 يتضمن سلسلة ‎#274–‎#284. والملف الوحيد الذي انفرد به `main` هو سير الدوحة اليدوي، وهو محفوظ ببصمته الأصلية. تتطابق أشجار Laravel والترحيلات ومصدر Android وiOS الأصلي مع ‎#285. [تكليف الإدارة](https://github.com/JJalal1/real-estate-uat-backend/pull/285#issuecomment-7852272255)

## إعداد الإصدار الموحّد

| المنصة | المدخلات التي يستخدمها البناء |
| --- | --- |
| الموقع | الأصل العام `https://aqariye.com`. عنوان API هو `https://aqariye.com/api`، وهو أيضًا القيمة عند تمرير `AQER_API_BASE` أو `meta[name="aqer-api-base"]`. الإصدار العام يرفض أصل API آخر. تُترك `AQER_LEGACY_MEDIA_ORIGINS` فارغة في إعداد الإصدار. |
| Flutter | يُمرر [قالب الإعدادات](../handoff/aqari-doha-release-defines.example.json) إلى `--dart-define-from-file` عند بناء `lib/main.dart` باستخدام Flutter 3.38.10 وDart 3.10.9. يستخدم Android وiPhone مسار API نفسه وأصل المشاركة والوثائق نفسه. يُمرر `APP_BUILD_NUMBER` من رقم الإصدار المعتمد ويُترك `APP_LEGACY_SHARE_ORIGINS` فارغًا في قالب الإصدار. |
| Laravel | قيم الربط المعتمدة `APP_URL=https://aqariye.com` و`AQARI_LEGAL_ORIGIN=https://aqariye.com`. يُقرأ الكتالوج من المسار الخارجي `AQARI_LEGAL_CATALOG_FILE`. تُطابق قيمة الإصدار وتاريخ السريان واللغة والمرجع في إعدادات `AQER_UGC_POLICY_*` مع صفّي `terms` و`ugc` الساريين. |
| جلسة الموقع | عند تفعيل الجلسة المعتمدة في نافذة القبول يستخدم الموقع `AQER_WEB_SESSION={enabled:true,siteOrigin:"https://aqariye.com",apiOrigin:"https://aqariye.com"}`. يطابقه الخادم عبر `AQER_WEB_SESSION_ENABLED` و`AQER_WEB_SESSION_ORIGINS`. |

تخص عناوين فرانكفورت الباقية أو مسارات الدخول القديمة أدوات UAT المعزولة ووصفات البناء السابقة. يبقى قالب الإصدار خاليًا من مفاتيح التوقيع وبيانات اعتماد الخادم.

## صلاحيات البناء والتوقيع لدى Codex

| المجال | المدخل أو المانع المثبت |
| --- | --- |
| GitHub Actions | بوابتا Flutter تستخدمان Flutter 3.38.10 وDart 3.10.9 وقفل المشروع. يبدأ فحص التنسيق لطلب الإصدار ‎#286 من الرأس الذي اعتمدته الإدارة بعد إثبات تسلسله في Git. يشمل الفحص كل تغيير لاحق، وتوثّق ملاحظات السلسلة الموروثة في [تدقيق الإدارة](https://github.com/JJalal1/real-estate-uat-backend/pull/286#issuecomment-7853050612). يستخدم بناء الدوحة اللاحق قالب الإصدار، ويخص تثبيت SDK عبر `sdkmanager` مرحلة بناء Android. |
| Android | SDK 36 وNDK `28.1.13356709`. يلزم تطابق `APP_PACKAGE_ID` مع `AQER_PRODUCTION_APPLICATION_ID`، وتمرير `AQER_APP_LINK_HOST=aqariye.com` وتهيئة `AQER_APP_LINK_AUTO_VERIFY` عند التحقق من `/.well-known/assetlinks.json`. يطابق Codex قيمة `ANDROID_APP_LINK_PACKAGE` وبصمات `ANDROID_APP_LINK_SHA256_CERT_FINGERPRINTS` مع ملف الإصدار الموقّع. مراجع التوقيع هي `AQER_RELEASE_STORE_FILE` و`AQER_RELEASE_STORE_PASSWORD` و`AQER_RELEASE_KEY_ALIAS` و`AQER_RELEASE_KEY_PASSWORD`. |
| iPhone | هدف iOS 15.5. يوفر `apple-ios.yml` بناء UAT بلا توقيع. يستكمل Codex قفل CocoaPods والبناء الموقّع ويمرر `AQER_IOS_BUNDLE_ID` و`AQER_IOS_ASSOCIATED_DOMAIN=aqariye.com` عبر `Aqer.local.xcconfig`. يتحقق من هوية التوقيع وملف التهيئة وAPNs وتطابق `IOS_APP_LINK_TEAM_ID` و`IOS_APP_LINK_BUNDLE_ID` مع AASA. يطابق `AQER_IOS_FIREBASE_PLIST` و`AQER_IOS_MAPS_API_KEY` مع معرف الحزمة، ويمرر `AQER_GOOGLE_MAPS_IOS` وفق إعداد الخرائط المعتمد. |

## الوثائق

اعتمدت الإدارة الصياغات الأربع ببصماتها. يضم [كتالوج التسليم](../handoff/legal/AQARI_LEGAL_CATALOG.json) الأرشيف المعتمد وصفوف `v1.0.1` بانتظار تحديد السريان التشغيلي. يبيّن [توثيق الاعتماد والفروق والبصمات](AQARI_DOHA_PHASE1_LEGAL_REVIEW_AR.md) كيفية مواءمة الشروط وقواعد النشر عند السريان. تغطي بوابة الكتالوج القراءة والأرشيف وقبول التسجيل والنشر وموافقات Gemini في SQLite المعزول.
