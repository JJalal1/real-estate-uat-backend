# حالة الدوحة — قراءة فقط

المراجعة في 2027-01-01T21:52:24.469863+00:00 UTC. تطابقت وجهتا المرور وdigests مع خط ما قبل الجولة؛ لم يُنفذ أمر نشر أو استئناف أو إيقاف. المرشحات الجديدة لا تستقبل المرور.

| الخدمة | المراجعة | المرور % | الوسم | الصورة |
| --- | --- | --- | --- | --- |
| aqer-api | aqer-api-aq016-6f701d2-01 | 0 | review293 | me-central1-docker.pkg.dev/aqer-yemen/aqer-containers/aqari320-main@sha256:cba35a1767a38a4e5fbb0ebc8667345e8126d1c489f922f9e63e2686d7eb68ff |
| aqer-api | aqer-api-release320-8dff499-01 | 100 | — | me-central1-docker.pkg.dev/aqer-yemen/aqer-containers/aqari320-main@sha256:50f085c840793a28b4381537af7906ed31a787126f930b079c792513583a7e08 |
| aqari-android-api | aqari-android-api-release320-8dff499-01 | 100 | — | me-central1-docker.pkg.dev/aqer-yemen/aqer-containers/aqari320-android@sha256:d17d69a6516962330d7054b3be1b2574b86abf60bca1cd603591b8cbbe62dec1 |

| Cloud SQL instance | الإصدار | state | activationPolicy | Backup/PITR | آخر نسخة موصوفة |
| --- | --- | --- | --- | --- | --- |
| aqer-posttgres | POSTGRES_17 | RUNNABLE | ALWAYS | {"enabled":true,"pointInTimeRecoveryEnabled":true,"transactionLogRetentionDays":7,"backupRetentionSettings":{"retentionUnit":"COUNT","retainedBackups":7}} | [{"id":"1798808400000","status":"SUCCESSFUL","type":"AUTOMATED","endTime":"2027-01-01T15:47:24.808Z"}] |
| aqer-doha-load-pg | POSTGRES_17 | RUNNABLE | NEVER | {"enabled":false,"pointInTimeRecoveryEnabled":null,"transactionLogRetentionDays":7,"backupRetentionSettings":{"retentionUnit":"COUNT","retainedBackups":7}} | [{"id":"1797288743235","status":"SUCCESSFUL","type":"ON_DEMAND","endTime":"2026-12-14T22:53:44.298Z"}] |

قاعدة التجربة ذات NEVER لم تُبدأ ولم تُفتح جلسة SQL عليها. لا يُستخدم state وحده لإثبات تشغيل قاعدة متوقفة. نجاح وصف النسخة الاحتياطية لا يثبت تنفيذ استعادة.

| الطابور | الحالة | أقصى تزامن |
| --- | --- | --- |
| aqari-ai279-sql-stop | PAUSED | 1 |
| aqari-doha-video-events | PAUSED | 1 |
| aqari-prod-events | RUNNING | 2 |
| aqari-prod-video-events | RUNNING | 1 |
| aqer-doha-events | PAUSED | 2 |

Scheduler: aqer-doha-reminders = ENABLED / */5 * * * *. جُردت 8 خدمات Cloud Run قائمة؛ إعداداتها في SHARED_STATE_READONLY.json، دون افتراض أن min=0 أو غياب العملية تعطل خدمة عند الطلب. لا جديد من الموارد أو منح الصلاحيات.

ظهرت طلبات Dart GET للصورة الاصطناعية 3 بعد تثبيت 2344 ضمن نافذة السجل المحددة، بحالة 200 ومن مضيف الدوحة العام. لا أجسام طلبات أو هويات مستخدمين في الملخص. جرد GCS السابق أثبت وجود المشتقات المطلوبة قبل قراءتها.
