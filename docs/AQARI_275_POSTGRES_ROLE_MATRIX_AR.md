# عقاري | مصفوفة صلاحيات PostgreSQL للإنتاج

مرجع المراجعة الأساسي هو [‎#275](https://github.com/JJalal1/real-estate-uat-backend/pull/275) عند `29d315caa0c390b298c62fa2c04f65eff5e3f5bd`. تغطي المصفوفة 118 جدولًا تنشئها هجرات عقاري بعد إضافة `ai_feature_usage`، وجدول `migrations` الذي ينشئه Laravel. تُراجع الصلاحيات على المخطط الناتج عن الهجرات، مع استبعاد كائنات الامتدادات من منح جداول التطبيق. حالة حسابات الإنتاج أدناه مأخوذة من إيصال تجهيز Codex بتاريخ 16 ديسمبر 2026، والمصفوفة عقد يمنح بعد الاعتماد. [عقد الحصص والقياس](AQARI_276_AI_FEATURE_QUOTAS_AR.md)

## أدوار الاتصال والملكية

| الدور | حد الاتصال في إيصال Codex | النطاق |
| --- | ---: | --- |
| `aqari_prod_api` | 180 | Laravel العام والإداري بتفويض التطبيق، ومنها الدخول والتوثيق والمحادثات والمالية والحذف والإشعارات. |
| `aqari_prod_worker` | 4 | استقبال الأحداث العامة الموقّعة لمعالجة الصور والإشعارات والفهرسة الدلالية بحسب المسار المفعّل. |
| `aqari_prod_video` | 2 | الاستقبال الموقّع للفيديو والمعالجة والتنظيف المحمي. |
| `aqari_prod_reminders` | 2 | أوامر التذكيرات الأربعة المحددة أدناه. |
| `aqari_prod_migrator` | 2 | نافذة الهجرات، وتسجيلها في `migrations`، وملكية جداول التطبيق وتسلسلاتها ودوالها وسياساتها حيث يلزم DDL. |

أدوار التشغيل الأربعة مستقلة عن بعضها وعن مالك المخطط، بصلاحية `CONNECT` على قاعدة عقاري و`USAGE` على المخططات المقصودة. يستخدم الجميع `NOSUPERUSER NOBYPASSRLS NOCREATEROLE NOCREATEDB NOREPLICATION`. تبقى الأدوار `NOLOGIN` خارج التفعيل المعتمد، ولا تُمنح أدوار التشغيل عضوية المالك أو حق اتخاذ دوره أو منح الصلاحيات. يحجب `CREATE` على القاعدة والمخططات و`TEMP` عن أدوار التشغيل، بما في ذلك المنح الموروثة من `PUBLIC`. يبقى `DB_PERSISTENT=false`.

دور الهجرات يملك فقط كائنات عقاري اللازمة لتنفيذ الهجرات على `public`، ويمسك بإذن `CREATE` في ذلك المخطط خلال النافذة. يحتاج سجل `migrations` إلى قراءة وإدراج وحذف سجلات الهجرات واستخدام `migrations_id_seq`. الوصول إلى بقية جداول التطبيق لهذا الدور يكون بصفته مالك الكائنات اللازمة لـDDL والتهيئة التي تنص عليها الهجرة. لا يعمل به خادم أو عامل. تثبَّت PostGIS وpgvector في `extensions` بهوية DBA المعتمدة، ولا يُمنح أي عامل ملكية الامتداد أو صلاحية إنشائه. تُحفظ وظائف الامتدادات اللازمة للاستعلام عبر `USAGE` على مخططها و`EXECUTE` للدوال اللازمة في مساري الجغرافيا والمتجهات. وظائف trigger التطبيقية تبقى تحت ملكية الهجرات وبمنحها القائمة. المالك يتجاوز RLS افتراضيًا، لذا يقتصر امتيازه على نافذة الهجرات وينفصل عن أدوار الخدمة. [سياسات الصفوف في PostgreSQL 17](https://www.postgresql.org/docs/17/ddl-rowsecurity.html) · [دليل GRANT](https://www.postgresql.org/docs/17/sql-grant.html)

## كيفية تطبيق المصفوفة

- `S` تعني `SELECT`، و`I` تعني `INSERT`، و`U` تعني `UPDATE`، و`D` تعني `DELETE`. العملية المتبوعة بأعمدة تُمنح على تلك الأعمدة فقط. العملية المجردة تخص مستوى الجدول في العقد الحالي، ومن أمثلتها تحميل Eloquent للنموذج الكامل، وإدراج النماذج المميزة بتفويض Laravel، ومتطلبات الفاحص الحالي لبعض جداول API. احجب جميع العمليات الخالية. يبقى `TRUNCATE` و`REFERENCES` و`TRIGGER` و`MAINTAIN` ومنح التفويض خارج أدوار التشغيل. تنطبق حدود الجداول على المنح المباشرة والموروثة، بما فيها منح العمود.
- `LOCK(id)` رخصة `UPDATE(id)` للقفل وحده مع سياسة `FOR UPDATE USING (شرط الرؤية) WITH CHECK (false)`. عند وجود كتابة حقيقية للدور على الجدول نفسه، تكفي إحدى رخص التحديث المقررة ويسقط منح تحديث المعرف. ينطبق ذلك على العقارات عند تفعيل `DUE` وعلى المستخدمين عند تفعيل `MOD`. يحتاج قفل الصف إلى رخصة قراءة إضافة إلى رخصة تحديث عمود على الأقل، وإلى توافر سياسات القراءة والقفل. [عقد الصلاحيات وأمر SELECT](https://www.postgresql.org/docs/17/sql-select.html) · [سياسات الصفوف](https://www.postgresql.org/docs/17/sql-createpolicy.html)
- `USAGE` للتسلسل المحدد يلزم فقط للدور الذي يُدرج صفًا بمعرف مولّد وضمن العلم نفسه. طابق الاسم على المخطط بـ`pg_get_serial_sequence` قبل المنح. يدخل هنا `INSERT … ON CONFLICT` إن كانت قيمة المعرف تُولّد قبل كشف التعارض. يسمح `USAGE` بـ`nextval` دون حق `setval`. لا يحتاج مستهلك الفيديو إلى تسلسل. تبقى تسلسلات العامل والتذكيرات، مع الإشعارات التي ينشئانها، مسماة في الجدول. [دوال التسلسلات](https://www.postgresql.org/docs/17/functions-sequence.html)
- `A` لمسارات Gemini المصرح بها وحقول التضمين عند تشغيل التجربة. يشترط إدراج قياسات `ai_task_usage` تفعيل `GEMINI_MEASURE_USAGE`. تبقى قرارات الموافقة وإزالة بيانات حساب محذوف صالحة خارج نافذة Gemini. `P` لمسار FCM عبر الطابور عند `AQER_CLOUD_PUSH` و`PUSH_NOTIFICATIONS_ENABLED`، ويقرأ دور التذكيرات معرّفات التسجيل فقط عند إنتاج Push المصرح به. `DUE` لأحداث توفر الإعلان، و`MOD` لأحداث مهل الرقابة المعتمدة. `E` لإنتاج وإرسال Cloud Tasks، و`V` لإنشاء تسجيلات فيديو جديدة، و`R` لاستعادة Android المعتمدة.
- `C` عند اختيار `CACHE_STORE=database`، مع مفاتيح مشتركة بين API والعامل. `SESS` عند اختيار مدير الجلسات بقاعدة البيانات، بينما يبقى حذف جلسة الحساب من صلاحيات API الأساسية. `Q` للصفوف القديمة عند اختيار طابور قاعدة البيانات وتشغيل المستهلك المحدد. توزيع Cloud Tasks في هذه المصفوفة يستخدم عمود العامل، وتشغيل `background:work` لمسار قديم يحتاج بيان القناة المعتمدة بدل جمع منح جميع الصفوف. `L` لعمليات الخدمات الرقمية القديمة عند اعتمادها، وتبقى قراءة السجلات التاريخية من واجهاتها الحالية. لا يُفعّل أي علم من هذه المصفوفة.
- `D⁴` في `ai_answer_receipts` يقتصر على الإيصال بلا حالة `support_case_id IS NULL`. `Dˢ` في `listing_media_uploads` يقتصر على إيصال حساب محذوف خارج حالات الرفع والمعالجة الجارية، بعد شرط الاحتفاظ في Laravel. يحتفظ API بمسار الحذف والحقوق، ويشغّل تنظيف الاحتفاظ المؤجل بالعلم والمرجع المعتمد لهذا المسار. إجراء CLI لوضع أمر احتفاظ أو رفعه يبقى في نافذة الإدارة المعتمدة. تحتاج الخدمات إلى قراءة أوامر الاحتفاظ.

## الأعمدة الدقيقة للمسارات المقيدة

| المجموعة المستعملة في الجدول | الأعمدة |
| --- | --- |
| `event_new` | `id,event_key,kind,payload,due_at,dispatch_after,created_at,updated_at` |
| `event_cancel` | `state,last_failure,lease_until,run_token,finished_at,updated_at` |
| `event_dispatch` | أعمدة `event_cancel` مع `delivery,sent_at,dispatch_after,attempts`. تخص الاستدراك والحجز الذي ينفذه المنتج أيضًا. |
| `event_run` | `state,attempts,lease_until,run_token,finished_at,last_failure,due_at,dispatch_after,updated_at` |
| `video_event_run` | `state,attempts,lease_until,run_token,finished_at,last_failure,updated_at` |
| `video_processing` | `state,attempt,work_token,work_until,renditions,duration_ms,session_uri,cleaned_at,updated_at` |
| `video_api` | `state,generation,property_id,active,review,reviewed_by,reviewed_at,retired_at,session_uri,cleaned_at,work_until,work_token,updated_at` لخدمة الرفع والمراجعة والاستدراك والاحتفاظ القائمة. |
| `eligibility` | `user_id,region_code,approval_reference,adult_verified_at,expires_at` |
| `decision` | `id,user_id,purpose,decision,version,document_sha256,decided_at`. يقرأ العامل أحدث إصدار وموافقة المالك فقط من مسار التضمين. قرار السحب أو الرفض ينشأ صفًا لدى API. |
| `usage_metrics` | `requests,metered_requests,input_tokens,output_tokens,thinking_tokens,audio_input_tokens,first_chunks,first_chunk_ms,duration_ms`. أعمدة المفتاح التي تُقرأ وتُدرج هي `day,task,model,outcome`. |
| `embedding_fields` | `revision,model,fingerprint,consent_decision_id,embedding,updated_at`. مفتاح القراءة والإدراج هو `property_id`، ومعه هذه الحقول. |
| `user_video` | `id,account_status,phone_verified_at,identity_policy_version,profile_completed_at,support_publication_hold_case_id` |
| `user_worker` | أعمدة `user_video`، و`is_platform_owner,updated_at` عند تشغيل مهل الرقابة. يحتاج فحص Gemini الأساسي `id,account_status` فقط. |
| `user_reminders` | `id,name,email,account_status,phone_verified_at,is_platform_owner,broker_enrolled_at,account_type,broker_verification_status,broker_verified_at,support_publication_hold_case_id,marketplace_governorate` وفق عرض التذكيرات الموروث. |
| `profile` | `user_id,type,status,reviewed_at` |
| `property_worker` | `id,user_id,title,description,status,review_status,availability_status,availability_notified_at,availability_due_at,availability_confirmed_at,availability_event_id,purpose,property_asset_id,created_at,published_at,updated_at,draft_expires_at`. يعتمد نطاق Laravel العام على انتهاء المسودة حتى في الاستعلام الذي ينتقي عنوان الإعلان ووصفه فقط. |
| `property_video` | `id,user_id,status,review_status,availability_status,draft_expires_at`. يشترط مسار حجز الفيديو بقاء المسودة متاحة وفق نطاق Laravel العام. |
| `availability_worker` و`availability_reminder` | `availability_status,availability_confirmed_at,availability_due_at,availability_notified_at,updated_at`. يضيف التذكير `availability_event_id` عند تشغيل جدولة كل عقار عبر Cloud Tasks. |
| `moderation_read` | `id,user_id,scope,property_id,restriction_kind,lifted_at,expires_at` |
| `moderation_video_read` | `id,user_id,scope,listing_video_id,restriction_kind,lifted_at,expires_at` |
| `moderation_action_deadline` | `lifted_at,lifted_automatically,lift_reason,updated_at` |
| `moderation_action_api` | أعمدة `moderation_action_deadline` ومعها `lifted_by_user_id,verified_violation_id`. يظل سبب الدليل والمنشئ المقيّد محفوظين. |
| `violation_deadline` | `id,user_id,points,expires_at,voided_at,enforcement_review_pending_at` |
| `sanction_deadline` | `id,user_id,violation_id,support_moderation_action_id,threshold,basis_violation_ids,expires_at,basis_expires_at,ended_at` |
| `moderation_review` | `status,human_decision,revision,subject_type,subject_id,expected_subject_hash,pending_fields,resolved_at,updated_at`. تبقى بيانات الإثبات تحت حماية trigger. |
| `confirm_payment` | `party_role,decision,amount,currency,note,confirmed_at,created_at,updated_at`. يقرأ أو يدرج أيضًا `deal_financial_term_id,user_id` لاتفاق التأكيد. |
| `receivable_state` | `id,debtor_user_id,advertiser_user_id,deal_financial_term_id,status,due_at,amount_paid,amount_total`. يستخدم العامل هذه الحقول لفحص استمرار استحقاق الإشعار، وصلاحية تعديل المستحق لدى API والتذكيرات وفق المصفوفة. |

`cache` يستخدم `key,value,expiration` وتضمّن حزمة Laravel المثبّتة `key` في أعمدة التحديث عند `upsert`. يستخدم `cache_locks` الحقول `key,owner,expiration`. الحساب المؤهل نفسه يُقيّم لدى API والعامل عبر حقول الموافقة. لا تسلسل للحصة والقياس والأقفال و`property_search_embeddings`. يعمل سجل الحصة على `scope_key,operations,expires_at` لدى API. يسجّل `ai_daily_usage` قياس الاتصال بواسطة `day,request_count` لدى API والعامل. يغطي منح API `DELETE` في `ai_review_eligibilities` إزالة أهلية الحساب بعد حذفه. تبقى كتابة أهلية جديدة أو تغيير إثباتها في المسار الإداري المعتمد. [مصدر DatabaseStore المثبّت](https://github.com/laravel/framework/blob/7129f8a374a0fa604800440050edb827a3d9113e/src/Illuminate/Cache/DatabaseStore.php)

تحتاج بعض استعلامات القراءة إلى أسماء النماذج الأصلية مع `SELECT *` أو `EXISTS`. لمنح أعمدة فقط دون كشف بقية الحقول، اتّبع نمط عرض التذكيرات الموجود في المستودع. تُنشأ لكل خدمة مخططات إسقاط مملوكة لدور الهجرات عند اعتماد الإعداد وتسبق `public,extensions` في `DB_SEARCH_PATH` لتلك الخدمة وحدها. تعرض فيها الأعمدة المعتمدة من الصف المطابق في `public` باستخدام `security_invoker=true`. يمنح الدور `USAGE` على مخطط العرض ورخصة العملية على العرض والأعمدة المقابلة في الجدول الأساسي. يُستخدم العرض في القراءات اللازمة مثل `users` للعامل والتذكيرات، و`account_verification_profiles` و`support_cases` و`privacy_retention_holds` للفيديو، وإسقاطات القراءة المقيدة في مصفوفة العامل. لا تغير هذه الإسقاطات طريق قراءة API. يُستخدم الجدول الأساسي مباشرةً حيث يُدرج التطبيق أو يستعمل `ON CONFLICT` على مفتاحه. [نمط عرض التذكيرات المعزول](../infra/google-cloud/doha-reminder-job-role.sql) · [عروض PostgreSQL 17](https://www.postgresql.org/docs/17/sql-createview.html)

إضافة إغلاق ملاحظتي `ROLE-SEMANTIC-01` و`ROLE-VIDEO-02` فوق ‎#277 تمنح `SELECT(draft_expires_at)` فقط على الجدول الأساسي لكل من العامل والفيديو، وتضيف العمود إلى عرض `properties` الذي يحلّه مسار كل دور. يحافظ [ملف التصحيح](../infra/google-cloud/doha-ai-property-projections.sql) على ترتيب الأعمدة والمنح القائمة، بما فيه ترتيب Codex الأبجدي، ويتحقق من العرض المقيد وRLS قبل التغيير. يحتاج الملف اسمي مخططي الإسقاط القائمين، ويُطبق بعد الاعتماد بهوية مالكهما. [العقد البرمجي](../backend-api-runtime/app/Services/DohaPropertyReadContract.php)

## سياسات RLS حسب المسار

تبقى جميع جداول التطبيق تحت `ENABLE ROW LEVEL SECURITY` وسياسة الرفض الافتراضي. يصدر المنح لكل دور ولكل عملية مستقلة عبر `USING` للقراءة والحذف والتحديث و`WITH CHECK` للإدراج والتحديث. يُستخدم `TO aqari_prod_…` المقصود لكل سياسة، وتبقى `PUBLIC` و`anon` و`authenticated` خارج منح الجداول والأعمدة والتسلسلات والعروض. إذن على الجدول لا يُضيق بحذف إذن عمود. ينبغي فحص السياسات الموروثة والاستثناءات المسموح بها، إذ يكفي اجتماع سياسة سماح إضافية لتوسيع الرؤية. [PostgreSQL GRANT](https://www.postgresql.org/docs/17/sql-grant.html) · [PostgreSQL RLS](https://www.postgresql.org/docs/17/ddl-rowsecurity.html)

| المسار | حصر الصفوف المسموح بها |
| --- | --- |
| API العام والإداري | دور Laravel يستخدم عدة هويات تطبيقية ضمن اتصال قاعدة مشترك. جداول البحث والدعم والمالية التي تعبر المستخدمين تحتاج سياسات دور صريحة لكل عملية نشطة. يظل تفويض ملكية الإعلان أو الحالة أو السجل من Laravel. تُحجب عمليات تحديث وحذف السجلات الملحقة فقط، وتطبق سياسات أشد في السطور أدناه. |
| أهلية Gemini والإيصالات | قراءة API للموافقة والأهلية محددة بالمسار، والعامل يقرأ للاستخدام المؤهل. حق الحذف في أهلية API لحساب حُوّل إلى `deleted`، وفي إيصال الجواب لحالة `support_case_id IS NULL`. الموافقة والإيصالات المبلّغ عنها وسجل المراجعة تبقى للتدقيق. |
| الحصة والقياس والكاش | القراءة والإدراج والتحديث للحصص لدى API فقط، والحذف تحت `USING (expires_at <= CURRENT_TIMESTAMP)` لصيانة السجل. سياسات القياس لدى API والعامل وفق المصفوفة، وسياسات العمليات الأربع لمساحة الكاش والأقفال المشتركة في البيئة نفسها. لا مشاركة مع قاعدة مختلفة أو عملاء مباشرين. |
| التضمين | تُتاح لأدوار API والعامل عمليات الفهرس المحددة. لا تحجب سياسة حذف المتجه صفًا لمجرد أن العقار اختفى أو سُحبت موافقته، كي تتمكن الصيانة من الإزالة. يمنع `PropertySemanticIndex` نقل نص غير مؤهل ويمنع `PropertySemanticSearch` استخدام صف بلا موافقة سارية. يقرأ العامل حالة المالك والعقار وقيود الحساب والعقار، ويقفل العقار عند الحاجة ولو لإزالة متجه غير صالح. |
| عامل الأحداث والفيديو | قراءة وكتابة `cloud_task_events` للعامل العام على `media.prepare` و`media.cleanup` و`media.expire` و`push.deliver` و`availability.sweep` و`availability.due` و`semantic.property.refresh` و`semantic.visibility.reconcile` و`moderation.deadline` حسب مسارها المُفعّل. الفيديو على `video.process` و`video.cleanup` و`video.expire` فقط. على أدوار المنتج إدراج أنواع عملياتها المعتمدة. في كل حالة يبقى معرّف الحدث وتوقيعه وحجزه تحت قواعد مستقبل Laravel. |
| بيانات الفيديو | قراءة مالك التسجيل ومسودة الفيديو وحالة التوثيق وقيود الحساب والعقار. من الحجز الاحتفاظي تقرأ الأوامر النشطة لفئات `R04,R05,R07,R14`. تقرأ من حالات الدعم ما ارتبط بالفيديو أو باعتراض له عبر `listing_video_id`، ومن سجل الإجراءات ما يلزم للتحقق من القيود أو علاقة الفيديو. حق تحديث سجل الفيديو للأعمدة المحددة ومراحل المعالجة والتنظيف. يحفظ الفحص صفوف التسجيل المنتهي وغير النشط التي يحتاجها التنظيف، ولا يمنح مستندات أو معاملات أو رسائل. |
| بيانات Push للعامل | `api_tokens` يمنح `SELECT(id,user_id,expires_at)` للتسجيل النشط المرتبط بالتوكن والحساب. في `private_messages` يقتصر `SELECT` على `id,thread_id,sender_user_id` برسالة مرتبطة بإشعار `message_received` حديث ومطابق للمحادثة ومعرّف الرسالة داخل بيانات الإشعار. لا يطّلع العامل على نص الرسالة أو تجزئة اعتماد Laravel، ولا يمنح SQL لقراءة ملفات الدعم أو إثبات السداد أو مستندات الهوية. لا يحتاج مُنشئ إشعار التذكير إلى رمز الجهاز أو انتهاء جلسة Laravel. |
| مدخل الفهرسة للعامل | المالك مأخوذ من حدث Laravel الذي تحقق توقيعه. لا يمر اعتماد Cloud Tasks عبر مخزن جلسات المستخدم. عند غياب المالك الصريح أو غياب الموافقة يفشل النقل بأمان. [توثيق OIDC في Cloud Tasks](https://docs.cloud.google.com/tasks/docs/reference/rest/v2/projects.locations.queues.tasks#HttpRequest) |
| صور العامل والرقابة | للعامل قراءة وتحديث نوايا الصور وأعمدة الصور ومراجعة المسودة. يحصر حذف الإيصال في الصف المستحق وفق الحالة ومالك محذوف مع فحص الحجز. تتاح أعمدة عتبة وانتهاء العقوبة القائمة فقط في ملف `MOD`. لا تُمنح للعامل صلاحية إدراج مخالفات أو عقوبات أو تعديل سياسة الرقابة. تظل حالات الأهلية والمخالفات المحققة بيد مسارات API القائمة. |
| التذكيرات | يظل `broker:refresh-availability` و`broker:process-followups` و`broker:remind-pending-deal-prices` و`finance:remind-outstanding` فقط ضمن هذا الدور. تُحصر إشعاراته في `broker_availability_due,broker_customer_followup_due,platform_receivable_reminder,support_deal_confirmation_reminder`. تُقرأ المستحقات المستوفية `debtor_role='broker' OR debtor_role IS NULL`، وتقتصر كتابة المستحق على تحويل المفتوح أو المتأخر إلى `overdue` وتوقيت تذكيره. خيار Push يقرأ معرّفات التسجيل غير المعطلة ويستعمل صف `push.deliver` للإرسال. |
| محادثة التذكير | تُقرأ حالات `broker_deal_outcome` و`receivable_followup` ومهام `support_ticket` و`receivable_followup` اللازمة. الإدراج في حالات التذكيرات من `receivable_followup` ورسالة نظام غير داخلية وحدث إنشاء، ويُربط صف الحدث بالمهمة/الحالة المصرح بها. عند تحديث إشعار التوفر يقتصر الشرط على نوعه نفسه. يُمنح قفل حالة صفقة قائمة عبر `UPDATE(updated_at)` مع `WITH CHECK(false)`. لا يستخدم دور التذكيرات `schedule:run` لتشغيل أعمال الإزالة والترحيل وملفات الفريق. [وصفة التذكيرات القائمة في القبول](../infra/google-cloud/doha-reminder-job-role.sql) |

يستدرك مضيف المنتج الذي يملك صلاحياته عادةً `cloud-events:flush` و`listings:reconcile-videos`. جدولة توفر كل عقار تختلف عن الفحص القديم: يحتاج `broker:refresh-availability` إلى `availability_event_id` وقراءة وتحديث وإرسال `availability.due`، مع السماح بمسح المؤشر القديم عند فقد الأهلية. ابدأ من سياسة التذكيرات المقيدة المثبتة، وافصل صلاحية التحديث التي لا تغير السعر أو الطرف المالي عن رخص القراءة. يحافظ فحص الإخطار على عناصر الحجب المالي في `property_payments` للصفوف من نمط `platform_receivable`.

## مصفوفة الجداول والتسلسلات

دور الهجرات يملك كائنات عقاري اللازمة على هذا المخطط. يبين العمود الأخير هوية التشغيل التي تحتاج `USAGE` عند تفعيل إدراجها. الرمز — يعني عدم منح صلاحية التشغيل.

| الجدول في `public` | API | العامل | الفيديو | التذكيرات | تسلسل التشغيل `USAGE` |
| --- | --- | --- | --- | --- | --- |
| `account_erasure_receipts` | `S,I` | — | — | — | — |
| `account_verification_documents` | `S,I,D` | — | — | — | `account_verification_documents_id_seq` · API |
| `account_verification_profiles` | `S,I,U,D` | `S(profile)` | `S(user_id,status,reviewed_at)` | `S` | `account_verification_profiles_id_seq` · API |
| `advertiser_ratings` | `S,I,U,D` | — | — | — | `advertiser_ratings_id_seq` · API |
| `ai_answer_receipts` | `S,I,U(support_case_id),D⁴` | — | — | — | `ai_answer_receipts_id_seq` · API |
| `ai_daily_usage` | `A·S(day,request_count),I(day,request_count),U(request_count)` | `A·S(day,request_count),I(day,request_count),U(request_count)` | — | — | — |
| `ai_feature_usage` | `A·S(scope_key,operations,expires_at),I(scope_key,operations,expires_at),U(operations,expires_at),D` وفق قيد انتهاء الصلاحية | — | — | — | — |
| `ai_review_eligibilities` | `S,D` | `A·S(eligibility)` | — | — | — |
| `ai_task_usage` | `S / A·I,U(usage_metrics)` | `A·S,I,U(usage_metrics)` | — | — | — |
| `ai_transfer_decisions` | `S,I` | `A·S(decision)` | — | — | `ai_transfer_decisions_id_seq` · API |
| `android_restore_credentials` | `R·S,I,U,D` | — | — | — | — |
| `api_tokens` | `S,I,U(last_used_at,updated_at),D` | `P·S(id,user_id,expires_at)` | — | — | `api_tokens_id_seq` · API |
| `audit_logs` | `S,I` | — | — | — | `audit_logs_id_seq` · API |
| `background_receipts` | `Q·S,I,D` | `P·S,I(event_key,expires_at)` | — | — | — |
| `background_workers` | `Q·S,I,U` | — | — | — | — |
| `broker_cell_assignments` | `S,I,U` | — | — | — | `broker_cell_assignments_id_seq` · API |
| `broker_customer_followups` | `S,I,U,D` | `P·S(user_id,message_thread_id,remind_at)` | — | `S,U(reminded_at,updated_at)` | `broker_customer_followups_id_seq` · API |
| `broker_deal_outcomes` | `S,I,U` | — | — | `S,U(snapshot,updated_at)` | `broker_deal_outcomes_id_seq` · API |
| `broker_verification_documents` | `S,D` | — | — | — | — |
| `cache` | `C·S,I,U(key,value,expiration),D` | `C·S,I,U(key,value,expiration),D` | — | `C·S,I,U(key,value,expiration),D` | — |
| `cache_locks` | `C·S,I,U(owner,expiration),D` | `C·S,I,U(owner,expiration),D` | — | `C·S,I,U(owner,expiration),D` | — |
| `cloud_task_events` | `S,U(event_cancel) / E·I(event_new),U(event_dispatch)` | `S,I(event_new),U(event_dispatch,event_run)` | `S,U(video_event_run)` | `E·S,I(event_new),U(event_dispatch)` | — |
| `content_moderation_catalogs` | `S,U(revision,surfaces,policies,updated_at)` | — | — | — | — |
| `content_moderation_events` | `S,I,U(moderation_review)` | — | — | — | `content_moderation_events_id_seq` · API |
| `content_moderation_review_decisions` | `S,I` | — | — | — | `content_moderation_review_decisions_id_seq` · API |
| `content_moderation_rules` | `S,I,U` | — | — | — | `content_moderation_rules_id_seq` · API |
| `conversation_reports` | `S,I,U` | — | — | — | `conversation_reports_id_seq` · API |
| `developers` | `S,I,U` | — | — | — | `developers_id_seq` · API |
| `development_units` | `S,I,U,D` | — | — | — | `development_units_id_seq` · API |
| `developments` | `S,I,U` | — | — | — | `developments_id_seq` · API |
| `failed_jobs` | `Q·I` | — | — | — | `failed_jobs_id_seq` · API |
| `geo_cells` | `S,I,U` | — | — | `S` | `geo_cells_id_seq` · API |
| `governorates` | `S,I,U` | — | — | `S` | `governorates_id_seq` · API |
| `job_batches` | — | — | — | — | — |
| `jobs` | `Q·S,I,U(attempts,reserved_at),D` | — | — | — | `jobs_id_seq` · API |
| `listing_broker_verifications` | `S,I,U` | — | — | — | `listing_broker_verifications_id_seq` · API |
| `listing_comments` | `S,I,U,D` | — | — | — | `listing_comments_id_seq` · API |
| `listing_documents` | `S,I,D` | — | — | — | `listing_documents_id_seq` · API |
| `listing_editor_drafts` | `S,I,U,D` | `S(id,user_id,property_id,created_at,first_saved_us,payload,images,revision),U(images,revision,updated_at)` | `S(id,user_id,created_at,payload)` | — | `listing_editor_drafts_id_seq` · API |
| `listing_media_uploads` | `S,I,U,D` | `S,U(state,failure,original_path,session_uri,updated_at),Dˢ` | — | — | — |
| `listing_reviews` | `S,I` | — | — | — | `listing_reviews_id_seq` · API |
| `listing_videos` | `S,U(video_api) / V·I` | — | `S,U(video_processing)` | — | — |
| `market_inventory_state` | `S,U(revision)` | `DUE/MOD·S(id,revision),U(revision)` | — | `S(id,revision),U(revision)` | — |
| `message_thread_participants` | `S,I,U(last_read_message_id,last_read_at,user_name_snapshot,updated_at)` | — | — | `S` | `message_thread_participants_id_seq` · API |
| `message_threads` | `S,I,U` | — | — | `S` | `message_threads_id_seq` · API |
| `migrations` | — | — | — | — | — |
| `moderation_enforcement_controls` | `S,U` | — | — | — | — |
| `moderation_enforcement_policies` | `S,I` | — | — | — | — |
| `moderation_enforcement_sanctions` | `S,I,U` | `MOD·S(sanction_deadline),U(basis_expires_at,ended_at,end_reason)` | — | — | `moderation_enforcement_sanctions_id_seq` · API |
| `moderation_violations` | `S,I,U` | `MOD·S(violation_deadline),U(enforcement_review_pending_at)` | — | — | `moderation_violations_id_seq` · API |
| `password_reset_tokens` | `S(email),D` | — | — | — | — |
| `payment_events` | `S / L·I` | — | — | — | `payment_events_id_seq` · API |
| `permissions` | `S` | — | — | `S` | — |
| `platform_settings` | `S,I,U` | — | — | — | `platform_settings_id_seq` · API |
| `post_erasure_financial_claims` | `S,I,U` | — | — | — | — |
| `privacy_erasure_cleanup_work` | `S,I,U` | — | — | — | `privacy_erasure_cleanup_work_id_seq` · API |
| `privacy_retention_holds` | `S` | `S(user_id,category,released_at)` | `S(user_id,category,released_at)` | — | — |
| `private_message_access_events` | `S,I` | — | — | — | `private_message_access_events_id_seq` · API |
| `private_messages` | `S,I,U(sender_name_snapshot)` | `P·S(id,thread_id,sender_user_id)` | — | — | `private_messages_id_seq` · API |
| `properties` | `S,I,U,D` | `S(property_worker), A·LOCK(id) / DUE·U(availability_worker)` | `S(property_video)` | `S,U(availability_reminder)` | `properties_id_seq` · API |
| `property_agreement_acceptances` | `S,I` | — | — | — | `property_agreement_acceptances_id_seq` · API |
| `property_agreement_revisions` | `S,I,U` | — | — | — | `property_agreement_revisions_id_seq` · API |
| `property_agreements` | `S,I,U` | — | — | — | `property_agreements_id_seq` · API |
| `property_assets` | `S,I,U` | — | — | — | `property_assets_id_seq` · API |
| `property_deal_financial_terms` | `S,I,U` | — | — | — | `property_deal_financial_terms_id_seq` · API |
| `property_favorites` | `S,I,U,D` | — | — | — | `property_favorites_id_seq` · API |
| `property_financial_disputes` | `S,I,U` | — | — | — | `property_financial_disputes_id_seq` · API |
| `property_financial_holds` | `S,I,U(released_at,released_by_user_id,release_reason,updated_at)` | — | — | — | `property_financial_holds_id_seq` · API |
| `property_financial_ledger_entries` | `S,I` | — | — | — | `property_financial_ledger_entries_id_seq` · API |
| `property_financial_ledger_lines` | `S,I` | — | — | — | `property_financial_ledger_lines_id_seq` · API |
| `property_identity_checks` | `S,I` | — | — | — | `property_identity_checks_id_seq` · API |
| `property_images` | `S,I,U,D` | `S(property_id,path)` | — | — | `property_images_id_seq` · API |
| `property_listing_views` | `S,I` | — | — | — | `property_listing_views_id_seq` · API |
| `property_manual_payment_confirmations` | `S,I,U(confirm_payment)` | — | — | — | `property_manual_payment_confirmations_id_seq` · API |
| `property_payment_allocations` | `S,I` | — | — | — | `property_payment_allocations_id_seq` · API |
| `property_payment_methods` | `S,I,U` | — | — | — | `property_payment_methods_id_seq` · API |
| `property_payments` | `S,I,U` | `P·S(deal_financial_term_id,mode,status)` | — | `S(deal_financial_term_id,mode,status)` | `property_payments_id_seq` · API |
| `property_payouts` | `S,I,U` | — | — | — | `property_payouts_id_seq` · API |
| `property_platform_receivables` | `S,I,U` | `P·S(receivable_state)` | — | `S,U(last_reminded_at,status,updated_at)` | `property_platform_receivables_id_seq` · API |
| `property_publication_blocks` | `S,I,U` | `DUE·S(property_asset_id,purpose,is_active)` | — | `S(property_asset_id,purpose,is_active)` | `property_publication_blocks_id_seq` · API |
| `property_refunds` | `S,I,U` | — | — | — | `property_refunds_id_seq` · API |
| `property_representation_claims` | `S,I,U` | — | — | — | `property_representation_claims_id_seq` · API |
| `property_sai_attestations` | `S,I` | — | — | — | `property_sai_attestations_id_seq` · API |
| `property_sai_settlements` | `S,I` | — | — | — | `property_sai_settlements_id_seq` · API |
| `property_sai_terms` | `S,I` | — | — | — | `property_sai_terms_id_seq` · API |
| `property_search_embeddings` | `S,D / A·I,U(embedding_fields)` | `A·S,I,U(embedding_fields),D` | — | — | — |
| `rental_contract_acceptances` | `S,I` | — | — | — | `rental_contract_acceptances_id_seq` · API |
| `rental_contract_revisions` | `S,I,U` | — | — | — | `rental_contract_revisions_id_seq` · API |
| `rental_contracts` | `S,I,U` | — | — | — | `rental_contracts_id_seq` · API |
| `role_permission` | `S` | — | — | `S` | — |
| `roles` | `S` | `MOD·S(id,key)` | — | `S` | — |
| `saved_property_searches` | `S,I,U,D` | — | — | — | `saved_property_searches_id_seq` · API |
| `service_entitlements` | `S / L·I,U` | `P·S(service_order_id,user_id,status,revoked_at,ends_at)` | — | — | `service_entitlements_id_seq` · API |
| `service_offerings` | `S / L·I,U` | — | — | — | `service_offerings_id_seq` · API |
| `service_orders` | `S / L·I,U` | — | — | — | `service_orders_id_seq` · API |
| `sessions` | `S(user_id),D / SESS·S,I,U,D` | — | — | — | — |
| `support_case_events` | `S,I` | — | — | `S,I` | `support_case_events_id_seq` · API, التذكيرات |
| `support_case_files` | `S,I,D` | — | — | — | `support_case_files_id_seq` · API |
| `support_case_messages` | `S,I` | — | — | `S,I` | `support_case_messages_id_seq` · API, التذكيرات |
| `support_cases` | `S,I,U` | — | `S(id,listing_video_id,target_type,target_id,status,resolved_at)` | `S,I,U(updated_at)` | `support_cases_id_seq` · API, التذكيرات |
| `support_moderation_actions` | `S,I,U(moderation_action_api)` | `S(moderation_read) / MOD·U(moderation_action_deadline)` | `S(moderation_video_read)` | `S` | `support_moderation_actions_id_seq` · API |
| `support_report_groups` | `S,I,U` | — | — | `S(id,reported_user_id)` | `support_report_groups_id_seq` · API |
| `support_staff_messages` | `S,I` | — | — | — | `support_staff_messages_id_seq` · API |
| `support_staff_threads` | `S,I,U` | — | — | — | `support_staff_threads_id_seq` · API |
| `support_task_events` | `S,I,U(actor_name_snapshot)` | — | — | `S,I` | `support_task_events_id_seq` · API, التذكيرات |
| `support_tasks` | `S,I,U` | — | — | `S,I,U(metadata,updated_at)` | `support_tasks_id_seq` · API, التذكيرات |
| `support_team_members` | `S,I,U,D` | — | — | `S,I` | `support_team_members_id_seq` · API, التذكيرات |
| `support_teams` | `S,I,U` | — | — | `S` | `support_teams_id_seq` · API |
| `ugc_policy_acceptances` | `S,I` | — | — | — | — |
| `user_messaging_blocks` | `S,I,D` | `P·S(user_id,blocked_user_id)` | — | — | `user_messaging_blocks_id_seq` · API |
| `user_notification_preferences` | `S,I,U,D` | `P/DUE/MOD·S` | — | `S` | — |
| `user_notifications` | `S,I,U,D` | `P/DUE·S / MOD·S(id) / DUE/MOD·I / DUE·U(title,body,data)` | — | `S,I,U(title,body,data)` | `user_notifications_id_seq` · API, العامل, التذكيرات |
| `user_permission_overrides` | `S,I,U,D` | — | — | `S` | `user_permission_overrides_id_seq` · API |
| `user_push_devices` | `S,I,U,D` | `P·S,U(last_seen_at,disabled_at,updated_at)` | — | `P·S(id,user_id,disabled_at)` | `user_push_devices_id_seq` · API |
| `user_role` | `S,I,D` | `MOD·S(user_id,role_id)` | — | `S` | — |
| `users` | `S,I,U` | `S(user_worker), LOCK(id) / MOD·U(updated_at)` | `S(user_video)` | `S(user_reminders), LOCK(id)` | `users_id_seq` · API |
| `verification_challenges` | `S,I,U(consumed_at,attempts,updated_at),D` | — | — | — | `verification_challenges_id_seq` · API |
| `viewing_booking_events` | `S` | — | — | — | — |
| `viewing_bookings` | `S` | — | — | — | — |

## أدلة القبول قبل التطبيق

1. طابق إصدار PostgreSQL 17 وامتدادي PostGIS وpgvector وسجل الهجرات في قاعدة معزولة. شغّل `doha:check-database --scope=migration --vector` ثم الفاحص بدور كل خدمة وفق نوعها. تراجع المنح الفعلية والجداول والمخططات والملكية في الكتالوج. `has_table_privilege` وحده لا يكشف منح عمود حساس، لذا يُراجع أيضًا `has_column_privilege` و`has_sequence_privilege` و`pg_policies` والعضويات الفعلية.
2. اختبر استعلامات Laravel من الأدوار المقيدة، وليس من مالك الجداول. أثبت إيجابًا حجز Gemini والقياس والقفل المشترك والفهرسة، وفحص صلاحية ربط جهاز Push وحدّ القراءة عند تبدل الحساب، ومعالجة الفيديو عند إخفائه أو سحب صلاحية صاحبه، وأوامر التذكيرات الأربعة. تحقق من أن صفًا صحيحًا مرّ بالفعل حيث تتطلب العملية كتابة، فالرفض الصامت بالـRLS قد يظهر في بعض الاستعلامات على هيئة صفر صفوف.
3. اختبر رفض الوصول عبر أدوار التشغيل إلى الحقول غير الممنوحة، ونص الرسالة وتجزئة التوكن للعامل، وسجلات التمويل والمستندات للفيديو والتذكيرات، وتحديث السعر والتسلسل خارج النطاق. اختبر سياسات القفل المخصصة بمحاولة تعديل القيم للتأكد من رفضها. تحقق أن الجداول تعرض البيانات الصحيحة بعد إعادة تهيئة مخطط الاختبار وتجربة ترحيل ‎#275. يبقى التنفيذ الفعلي محصورًا بالبيئة المعزولة حتى اعتماد النسخة.
