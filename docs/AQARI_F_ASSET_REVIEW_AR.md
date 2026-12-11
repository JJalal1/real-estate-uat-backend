# الحزمة F · تدقيق 133 أصلًا مرشحًا

المرجع هو جرد `الأصول` من سجل التدقيق عند رأس #264. تبدأ المسارات من `mobile_app/`. طُوبقت أسماء الملفات والمسارات ومفاتيح `EbrokerImage` مع المنتج والاختبارات والأغلفة الأصلية. حلّلنا قيم المُصيّر في `EbrokerIcon` والتنقل والبطاقات وحالات الخطأ وقائمة الإنشاء. ينشئ المُصيّر مساره من قيم محلية، ولا يستقبل أسماء أصول من الخادم. تحفظ الملفات المستبعدة أصولها الأصلية في Git. تبقى أصول العلامة التجارية في الحزمة، وتبقى المطابقات الملتبسة محفوظة حتى يظهر دليل إضافي.

| الملف | قرار حزمة Flutter | دليل الإبقاء |
| --- | --- | --- |
| `assets/brand/aqer-monochrome.svg` | إبقاء | أصل هوية مقصود |
| `assets/brand/aqer-watermark.svg` | إبقاء | أصل هوية مقصود |
| `assets/ebroker/chat_background/doodle.png` | استبعاد من الحزمة | — |
| `assets/ebroker/svg/Fallback/homeLogo.svg` | استبعاد من الحزمة | — |
| `assets/ebroker/svg/Fallback/placeholder.svg` | استبعاد من الحزمة | — |
| `assets/ebroker/svg/Fallback/splash.svg` | استبعاد من الحزمة | — |
| `assets/ebroker/svg/MultiColorSvg/become_agent_under_review.svg` | استبعاد من الحزمة | — |
| `assets/ebroker/svg/MultiColorSvg/delete_illustrator.svg` | استبعاد من الحزمة | — |
| `assets/ebroker/svg/MultiColorSvg/logout_illustrator.svg` | استبعاد من الحزمة | — |
| `assets/ebroker/svg/MultiColorSvg/no_chat_found.svg` | استبعاد من الحزمة | — |
| `assets/ebroker/svg/MultiColorSvg/no_data_found_illustrator.svg` | إبقاء | `app_components.dart` |
| `assets/ebroker/svg/MultiColorSvg/no_internet_illustrator.svg` | استبعاد من الحزمة | — |
| `assets/ebroker/svg/MultiColorSvg/propertysubmited.svg` | استبعاد من الحزمة | — |
| `assets/ebroker/svg/MultiColorSvg/something_went_wrong.svg` | إبقاء | `app_components.dart` |
| `assets/ebroker/svg/add_shape.svg` | إبقاء | `ebroker_add_listing_button.dart` |
| `assets/ebroker/svg/advertise_feature.svg` | استبعاد من الحزمة | — |
| `assets/ebroker/svg/agent/agent-project.svg` | استبعاد من الحزمة | — |
| `assets/ebroker/svg/agent/becom_agent_icon.svg` | استبعاد من الحزمة | — |
| `assets/ebroker/svg/agent/chart.svg` | إبقاء | `ebroker_widgets.dart` |
| `assets/ebroker/svg/agent/dashboard.svg` | إبقاء | `ebroker_widgets.dart` |
| `assets/ebroker/svg/agent/shield-tick.svg` | إبقاء | `ebroker_widgets.dart` |
| `assets/ebroker/svg/agent/user-check.svg` | إبقاء | `ebroker_widgets.dart` |
| `assets/ebroker/svg/agent/user-plus.svg` | استبعاد من الحزمة | — |
| `assets/ebroker/svg/agent_badge.svg` | إبقاء | `ebroker_screen_sections.dart` |
| `assets/ebroker/svg/apple.svg` | استبعاد من الحزمة | — |
| `assets/ebroker/svg/appointment.svg` | استبعاد من الحزمة | — |
| `assets/ebroker/svg/area_convertor.svg` | استبعاد من الحزمة | — |
| `assets/ebroker/svg/arrow-right.svg` | استبعاد من الحزمة | — |
| `assets/ebroker/svg/arrow_left.svg` | إبقاء | `ebroker_widgets.dart` |
| `assets/ebroker/svg/arrow_right.svg` | إبقاء | `ebroker_widgets.dart` |
| `assets/ebroker/svg/article.svg` | إبقاء | `ebroker_widgets.dart` |
| `assets/ebroker/svg/bank.svg` | إبقاء | `listing_editor_screen.dart` |
| `assets/ebroker/svg/bin.svg` | إبقاء | `ebroker_widgets.dart` |
| `assets/ebroker/svg/bluelocation_Icon.svg` | استبعاد من الحزمة | — |
| `assets/ebroker/svg/bookings.svg` | إبقاء | `app_deep_links.dart` |
| `assets/ebroker/svg/calculator.svg` | استبعاد من الحزمة | — |
| `assets/ebroker/svg/calendar.svg` | إبقاء | `ebroker_widgets.dart` |
| `assets/ebroker/svg/calendar_filled.svg` | استبعاد من الحزمة | — |
| `assets/ebroker/svg/call.svg` | إبقاء | `ebroker_widgets.dart` |
| `assets/ebroker/svg/call_filled.svg` | استبعاد من الحزمة | — |
| `assets/ebroker/svg/cashfree.svg` | استبعاد من الحزمة | — |
| `assets/ebroker/svg/change_status.svg` | استبعاد من الحزمة | — |
| `assets/ebroker/svg/chat.svg` | إبقاء | `app_components.dart` |
| `assets/ebroker/svg/chat_active.svg` | إبقاء | `app_components.dart` |
| `assets/ebroker/svg/clock.svg` | إبقاء | `ebroker_widgets.dart` |
| `assets/ebroker/svg/close_circle.svg` | إبقاء | `ebroker_widgets.dart` |
| `assets/ebroker/svg/configuration.svg` | إبقاء | `ebroker_widgets.dart` |
| `assets/ebroker/svg/contact_us.svg` | استبعاد من الحزمة | — |
| `assets/ebroker/svg/dark_theme.svg` | استبعاد من الحزمة | — |
| `assets/ebroker/svg/defaultProfileIcon.svg` | إبقاء | `account_screen.dart` |
| `assets/ebroker/svg/delete_account.svg` | استبعاد من الحزمة | — |
| `assets/ebroker/svg/document_download.svg` | استبعاد من الحزمة | — |
| `assets/ebroker/svg/down_arrow.svg` | إبقاء | `ebroker_widgets.dart` |
| `assets/ebroker/svg/edit.svg` | إبقاء | `saved_searches_screen.dart` |
| `assets/ebroker/svg/email.svg` | إبقاء | `listing_review_models.dart` |
| `assets/ebroker/svg/eye.svg` | إبقاء | `ebroker_widgets.dart` |
| `assets/ebroker/svg/eye_slash.svg` | إبقاء | `ebroker_widgets.dart` |
| `assets/ebroker/svg/feature_available.svg` | استبعاد من الحزمة | — |
| `assets/ebroker/svg/feature_not_available.svg` | استبعاد من الحزمة | — |
| `assets/ebroker/svg/featured_bolt.svg` | استبعاد من الحزمة | — |
| `assets/ebroker/svg/filter.svg` | إبقاء | `app_router.dart` |
| `assets/ebroker/svg/flutterwave.svg` | استبعاد من الحزمة | — |
| `assets/ebroker/svg/following.svg` | إبقاء | `ebroker_screen_sections.dart` |
| `assets/ebroker/svg/for_rent.svg` | استبعاد من الحزمة | — |
| `assets/ebroker/svg/for_sale.svg` | استبعاد من الحزمة | — |
| `assets/ebroker/svg/gallery.svg` | إبقاء | `property_details_screen.dart` |
| `assets/ebroker/svg/google.svg` | استبعاد من الحزمة | — |
| `assets/ebroker/svg/heart.svg` | إبقاء | `ebroker_widgets.dart` |
| `assets/ebroker/svg/heart_filled.svg` | إبقاء | `ebroker_widgets.dart` |
| `assets/ebroker/svg/home.svg` | إبقاء | `listing_editor_screen.dart` |
| `assets/ebroker/svg/home_active.svg` | إبقاء | `app_components.dart` |
| `assets/ebroker/svg/icon_arrow_left.svg` | استبعاد من الحزمة | — |
| `assets/ebroker/svg/info.svg` | إبقاء | `ebroker_widgets.dart` |
| `assets/ebroker/svg/interested.svg` | استبعاد من الحزمة | — |
| `assets/ebroker/svg/interested_users.svg` | إبقاء | `ebroker_widgets.dart` |
| `assets/ebroker/svg/language.svg` | إبقاء | `content_moderation_forms.dart` |
| `assets/ebroker/svg/listing_feature.svg` | إبقاء | `ebroker_widgets.dart` |
| `assets/ebroker/svg/location.svg` | إبقاء | `map_screen.dart` |
| `assets/ebroker/svg/location_pin.svg` | إبقاء | `ebroker_widgets.dart` |
| `assets/ebroker/svg/location_round.svg` | استبعاد من الحزمة | — |
| `assets/ebroker/svg/lock.svg` | إبقاء | `ebroker_widgets.dart` |
| `assets/ebroker/svg/logout.svg` | إبقاء | `ebroker_widgets.dart` |
| `assets/ebroker/svg/magic.svg` | استبعاد من الحزمة | — |
| `assets/ebroker/svg/meeting.svg` | استبعاد من الحزمة | — |
| `assets/ebroker/svg/message.svg` | إبقاء | `phase23_native_callback_main.dart` |
| `assets/ebroker/svg/mic.svg` | استبعاد من الحزمة | — |
| `assets/ebroker/svg/midtrans.svg` | استبعاد من الحزمة | — |
| `assets/ebroker/svg/my_appointments.svg` | استبعاد من الحزمة | — |
| `assets/ebroker/svg/my_projects.svg` | استبعاد من الحزمة | — |
| `assets/ebroker/svg/notification.svg` | إبقاء | `marketplace_home_screen.dart` |
| `assets/ebroker/svg/paper_clip.svg` | استبعاد من الحزمة | — |
| `assets/ebroker/svg/paypal.svg` | استبعاد من الحزمة | — |
| `assets/ebroker/svg/paystack.svg` | استبعاد من الحزمة | — |
| `assets/ebroker/svg/phone.svg` | إبقاء | `listing_review_models.dart` |
| `assets/ebroker/svg/phonepe.svg` | استبعاد من الحزمة | — |
| `assets/ebroker/svg/plus_btn.svg` | إبقاء | `ebroker_add_listing_button.dart` |
| `assets/ebroker/svg/preferences.svg` | استبعاد من الحزمة | — |
| `assets/ebroker/svg/premium.svg` | استبعاد من الحزمة | — |
| `assets/ebroker/svg/privacypolicy.svg` | استبعاد من الحزمة | — |
| `assets/ebroker/svg/profile.svg` | إبقاء | `owner_secondary_privacy_layout_test.dart` |
| `assets/ebroker/svg/profile_active.svg` | إبقاء | `app_components.dart` |
| `assets/ebroker/svg/profile_outlined.svg` | إبقاء | `app_components.dart` |
| `assets/ebroker/svg/promoted.svg` | استبعاد من الحزمة | — |
| `assets/ebroker/svg/properties.svg` | إبقاء | `app_deep_links.dart` |
| `assets/ebroker/svg/properties_active.svg` | إبقاء | `app_components.dart` |
| `assets/ebroker/svg/properties_icon.svg` | إبقاء | `listing_creation_menu.dart` |
| `assets/ebroker/svg/propertymap.svg` | إبقاء | `listing_editor_screen.dart` |
| `assets/ebroker/svg/question_mark.svg` | استبعاد من الحزمة | — |
| `assets/ebroker/svg/rate_us.svg` | استبعاد من الحزمة | — |
| `assets/ebroker/svg/razorpay.svg` | استبعاد من الحزمة | — |
| `assets/ebroker/svg/report.svg` | إبقاء | `general_manager_operations_screen.dart` |
| `assets/ebroker/svg/report_dark.svg` | استبعاد من الحزمة | — |
| `assets/ebroker/svg/right.svg` | إبقاء | `ebroker_widgets.dart` |
| `assets/ebroker/svg/search.svg` | إبقاء | `phase23_native_callback_main.dart` |
| `assets/ebroker/svg/send.svg` | إبقاء | `ebroker_widgets.dart` |
| `assets/ebroker/svg/share.svg` | استبعاد من الحزمة | — |
| `assets/ebroker/svg/share_icon.svg` | إبقاء | `ebroker_widgets.dart` |
| `assets/ebroker/svg/sparkles.svg` | استبعاد من الحزمة | — |
| `assets/ebroker/svg/stripe.svg` | استبعاد من الحزمة | — |
| `assets/ebroker/svg/subscription.svg` | استبعاد من الحزمة | — |
| `assets/ebroker/svg/t_c.svg` | استبعاد من الحزمة | — |
| `assets/ebroker/svg/transaction.svg` | استبعاد من الحزمة | — |
| `assets/ebroker/svg/unfollow.svg` | استبعاد من الحزمة | — |
| `assets/ebroker/svg/upcoming_projects_icon.svg` | إبقاء | `listing_creation_menu.dart` |
| `assets/ebroker/svg/update.svg` | إبقاء | `property_details_screen.dart` |
| `assets/ebroker/svg/user_add.svg` | استبعاد من الحزمة | — |
| `assets/ebroker/svg/user_badge.svg` | استبعاد من الحزمة | — |
| `assets/ebroker/svg/v360.svg` | استبعاد من الحزمة | — |
| `assets/ebroker/svg/verified.svg` | إبقاء | `broker_models.dart` |
| `assets/ebroker/svg/video.svg` | استبعاد من الحزمة | — |
| `assets/ebroker/svg/warning.svg` | إبقاء | `manager_administration_widgets.dart` |
| `assets/ebroker/svg/watermark.svg` | استبعاد من الحزمة | — |
| `assets/ebroker/svg/whatsapp.svg` | إبقاء | `listing_editor_screen.dart` |
