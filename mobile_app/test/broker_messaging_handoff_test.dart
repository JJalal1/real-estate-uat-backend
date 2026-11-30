import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:go_router/go_router.dart';
import 'package:real_estate_mobile/core/offline/offline_connection.dart';
import 'package:real_estate_mobile/core/offline/offline_store.dart';
import 'package:real_estate_mobile/core/theme/app_theme.dart';
import 'package:real_estate_mobile/features/account/data/auth_controller.dart';
import 'package:real_estate_mobile/features/account/domain/auth_user.dart';
import 'package:real_estate_mobile/features/broker/data/broker_repository.dart';
import 'package:real_estate_mobile/features/messages/data/message_repository.dart';
import 'package:real_estate_mobile/features/messages/data/message_typing_repository.dart';
import 'package:real_estate_mobile/features/messages/domain/message_models.dart';
import 'package:real_estate_mobile/features/messages/presentation/conversation_screen.dart';

const _threadId = 19;
const _operationalId = 27;
const _propertyId = 37;
const _otherParty = 'عميل الاختبار';

final _property = find.byKey(const ValueKey('conversation-property-37'));
final _classification =
    find.byKey(const ValueKey('conversation-classification'));
final _actions = find.byKey(const ValueKey('conversation-actions'));
final _noteAction = find.byKey(const ValueKey('conversation-note'));
final _reminderAction = find.byKey(const ValueKey('conversation-reminder'));

Future<void> openActions(WidgetTester tester) async {
  await tester.tap(_actions);
  await tester.pumpAndSettle();
}
final _send = find.byKey(const ValueKey('broker-conversation-send'));
final _indicator = find.byKey(const ValueKey('conversation-peer-typing'));

class _Session extends AuthController {
  @override
  Future<AuthUser?> build() async => AuthUser.fromJson({
        'id': 1,
        'name': 'الدلال',
        'account_status': 'active',
        'phone_verified_at': '2026-11-10T00:00:00Z',
        'profile_completed_at': '2026-11-10T00:00:00Z',
        'verification_profile': {'type': 'broker', 'status': 'approved'},
      });
}

class _Broker implements BrokerRepository {
  String stage = 'new';
  String note = 'ملاحظة محفوظة';
  DateTime? reminder;
  final updated = <int>[];

  @override
  Future<void> updateCustomer(int threadId, String stage) async {
    expectSync(threadId, _operationalId);
    updated.add(threadId);
    this.stage = stage;
  }

  @override
  Future<Map<String, dynamic>> followup(int threadId) async {
    expectSync(threadId, _operationalId);
    return {'private_note': note, 'remind_at': reminder?.toIso8601String()};
  }

  @override
  Future<void> saveFollowup(int threadId,
      {String? note, DateTime? remindAt, bool updateReminder = true}) async {
    expectSync(threadId, _operationalId);
    if (note != null) this.note = note;
    if (updateReminder) reminder = remindAt;
  }

  @override
  dynamic noSuchMethod(Invocation invocation) => super.noSuchMethod(invocation);
}

class _Messages implements MessageRepository {
  _Messages(this.broker, {this.propertyStatus = 'published', this.canManageCustomer = true});
  final _Broker broker;
  final String propertyStatus;
  final sent = <String>[];
  final reports = <({int threadId, int? messageId, String details})>[];
  final incoming = <Map<String, dynamic>>[];
  final bool canManageCustomer;
  int detailLoads = 0;

  @override
  Future<MessageThreadDetails> details(int threadId, {int? beforeId, int? propertyId}) async {
    expectSync(threadId, _threadId);
    detailLoads++;
    return MessageThreadDetails.fromJson({
      'thread': {
        'id': _threadId,
        'context_thread_id': _operationalId,
        'property_id': _propertyId,
        'property_title': 'عنوان الإعلان القديم',
        'property_status': propertyStatus,
        'can_manage_customer': canManageCustomer,
        'lead_stage': broker.stage,
        'customer_stage_classification_v2': true,
        'other_user': {'id': 2, 'name': _otherParty},
      },
      'messages': [
        {
          'id': 1,
          'sender_user_id': 2,
          'sender_name': _otherParty,
          'body': 'هل يتاح الموقع؟',
          if (propertyStatus == 'published')
            'listing_preview': {'id': _propertyId, 'title': 'إعلان ضمن الرسالة', 'excerpt': 'قريب من الحديقة'},
          'created_at': '2026-11-12T06:00:00Z'
        },
        {
          'id': 2,
          'sender_user_id': 1,
          'sender_name': 'الدلال',
          'body': 'سأرسل التفاصيل',
          'is_mine': true
        },
        ...incoming,
      ],
    });
  }

  @override
  Future<PrivateMessageItem> send(int threadId, String body,
      {String? clientMessageId, int? propertyId}) async {
    expectSync(threadId, _threadId);
    sent.add(body);
    return PrivateMessageItem(
        id: 3,
        senderUserId: 1,
        senderName: 'الدلال',
        body: body,
        isMine: true,
        clientMessageId: clientMessageId);
  }

  @override
  Future<bool> report(
    int threadId, {
    required String reason,
    required String details,
    String? attachment,
    int? messageId,
  }) async {
    reports.add((threadId: threadId, messageId: messageId, details: details));
    return false;
  }

  @override
  dynamic noSuchMethod(Invocation invocation) => super.noSuchMethod(invocation);
}

class _PagedMessages extends _Messages {
  _PagedMessages(super.broker);
  bool received = false;

  @override
  Future<MessageThreadDetails> details(int threadId, {int? beforeId, int? propertyId}) async {
    final ids = beforeId != null ? [1] : (received ? [12, 13] : [11, 12]);
    return MessageThreadDetails(
      thread: const MessageThreadSummary(id: _threadId, otherUserId: 2, otherUserName: _otherParty, unreadCount: 0),
      messages: [for (final id in ids) PrivateMessageItem(id: id, senderUserId: 2,
        senderName: _otherParty, body: 'رسالة $id', isMine: false)],
      hasMore: beforeId == null, nextBeforeId: beforeId == null ? ids.first : null,
    );
  }
}

class _Typing implements MessageTypingRepository {
  bool peer = false;
  int polls = 0;
  int? lastMessageId;
  final writes = <bool>[];

  @override
  Future<({bool typing, int? lastMessageId})> read(int threadId) async {
    expectSync(threadId, _threadId);
    polls++;
    return (typing: peer, lastMessageId: lastMessageId);
  }

  @override
  Future<void> setTyping(int threadId, bool typing) async {
    expectSync(threadId, _threadId);
    writes.add(typing);
  }
}

class _OutboxStore extends OfflineStore {
  Map<String, dynamic>? _data;

  @override
  Future<Map<String, dynamic>?> read(String space, String identity,
          {bool private = false, bool strict = false}) async =>
      _data;

  @override
  Future<void> write(String space, String identity, Map<String, dynamic> data,
      {bool private = false, bool Function()? current}) async {
    if (current?.call() != false) _data = Map.of(data);
  }
}

Future<GoRouter> _mount(
  WidgetTester tester,
  _Broker broker, {
  bool dark = false,
  double scale = 1,
  double width = 390,
  _Typing? typing,
  _Messages? messages,
}) async {
  tester.view.physicalSize = Size(width, 820);
  tester.view.devicePixelRatio = 1;
  addTearDown(tester.view.resetPhysicalSize);
  addTearDown(tester.view.resetDevicePixelRatio);
  final router = GoRouter(routes: [
    GoRoute(
        path: '/',
        builder: (_, __) => const ConversationScreen(threadId: _threadId)),
    GoRoute(
        path: '/properties/:id',
        builder: (_, state) =>
            Scaffold(body: Text('property-${state.pathParameters['id']}'))),
  ]);
  addTearDown(router.dispose);
  await tester.pumpWidget(ProviderScope(
      overrides: [
        authControllerProvider.overrideWith(_Session.new),
        brokerRepositoryProvider.overrideWithValue(broker),
        brokerThreadDealProvider.overrideWith((_, __) async => null),
        messageRepositoryProvider
            .overrideWithValue(messages ?? _Messages(broker)),
        offlineStoreProvider.overrideWithValue(_OutboxStore()),
        if (typing != null) ...[
          messageTypingRepositoryProvider.overrideWithValue(typing),
          offlineConnectionProvider
              .overrideWith((_) => OfflineConnectionController()..online()),
        ],
      ],
      child: MaterialApp.router(
        routerConfig: router,
        theme: dark ? AppTheme.dark : AppTheme.light,
        builder: (context, child) => MediaQuery(
          data: MediaQuery.of(context)
              .copyWith(textScaler: TextScaler.linear(scale)),
          child: child!,
        ),
      )));
  await tester.pumpAndSettle();
  return router;
}

void main() {
  testWidgets('report a delivered incoming message from its own listing context',
      (tester) async {
    final broker = _Broker();
    final messages = _Messages(broker);
    await _mount(tester, broker, messages: messages);

    final reportMessage = find.text('الإبلاغ عن هذه الرسالة');
    await tester.longPress(find.text('سأرسل التفاصيل'));
    await tester.pumpAndSettle();
    expect(reportMessage, findsNothing);

    await tester.longPress(find.text('هل يتاح الموقع؟'));
    await tester.pumpAndSettle();
    expect(find.text('نسخ'), findsOneWidget);
    await tester.tap(reportMessage);
    await tester.pumpAndSettle();

    final dialog = find.byType(AlertDialog);
    expect(find.text('بلاغ عن رسالة'), findsOneWidget);
    expect(find.text('الرسالة المحددة'), findsOneWidget);
    expect(find.descendant(of: dialog, matching: find.text('هل يتاح الموقع؟')),
        findsOneWidget);
    expect(find.descendant(of: dialog, matching: find.text('إعلان ضمن الرسالة')),
        findsOneWidget);
    expect(find.descendant(of: dialog, matching: find.text('عنوان الإعلان القديم')),
        findsNothing);
    await tester.enterText(find.descendant(of: dialog, matching: find.byType(TextField)),
        'تفاصيل بلاغ عن الرسالة');
    final submit = find.text('إرسال البلاغ');
    await tester.ensureVisible(submit);
    await tester.tap(submit);
    await tester.pumpAndSettle();
    expect(messages.reports, [
      (threadId: _threadId, messageId: 1, details: 'تفاصيل بلاغ عن الرسالة'),
    ]);
    expect(find.text('وصل بلاغك'), findsOneWidget);
    expect(find.byType(AlertDialog), findsNothing);

    await tester.tap(find.byTooltip('أمان المحادثة'));
    await tester.pumpAndSettle();
    expect(find.text('إبلاغ عن المحادثة'), findsOneWidget);
    expect(find.text('إبلاغ عن الحساب'), findsOneWidget);
    expect(find.text('حظر الحساب'), findsOneWidget);
    await tester.tap(find.text('إبلاغ عن المحادثة'));
    await tester.pumpAndSettle();
    await tester.enterText(find.descendant(of: dialog, matching: find.byType(TextField)),
        'تفاصيل بلاغ عن المحادثة');
    await tester.ensureVisible(submit);
    await tester.tap(submit);
    await tester.pumpAndSettle();
    expect(messages.reports.last,
        (threadId: _operationalId, messageId: null, details: 'تفاصيل بلاغ عن المحادثة'));
  });

  for (final dark in [false, true]) {
    testWidgets(
        'broker conversation uses the RTL action row, clean bubbles and round send in ${dark ? 'dark' : 'light'} mode',
        (tester) async {
      final broker = _Broker();
      final router =
          await _mount(tester, broker, dark: dark, width: 320, scale: 2.4);
      expect(_classification, findsNothing);
      expect(_property, findsOneWidget);
      expect(find.text('عرض الإعلان'), findsOneWidget);
      expect(find.text('قريب من الحديقة'), findsOneWidget);
      expect(find.text('عنوان الإعلان القديم'), findsNothing);
      expect(find.text('غير متاح'), findsNothing);
      expect(find.text('إدارة العميل'), findsNothing);
      expect(find.text(_otherParty), findsOneWidget);
      expect(find.text('الدلال'), findsNothing);
      expect(find.text('هل يتاح الموقع؟'), findsOneWidget);
      expect(find.text('سأرسل التفاصيل'), findsOneWidget);
      final send = tester.widget<IconButton>(_send);
      expect(send.style!.shape!.resolve({}), isA<CircleBorder>());
      final colors = (dark ? AppTheme.dark : AppTheme.light).colorScheme;
      expect(send.style!.foregroundColor!.resolve({}), colors.onPrimary);
      expect(send.style!.backgroundColor!.resolve({}), colors.primary);
      final icon = send.icon as Icon;
      expect(icon.icon, Icons.send_rounded);
      expect(icon.textDirection, TextDirection.rtl);
      await tester.tap(find.text('عرض الإعلان'));
      await tester.pumpAndSettle();
      expect(find.text('property-$_propertyId'), findsOneWidget);
      router.pop();
      await tester.pumpAndSettle();
      await openActions(tester);
      final labels = ['تسجيل نتيجة الصفقة', 'تصنيف العميل', 'ملاحظة', 'تذكير'];
      for (var i = 1; i < labels.length; i++) {
        expect(tester.getCenter(find.text(labels[i])).dy, greaterThan(tester.getCenter(find.text(labels[i - 1])).dy));
      }
      await tester.tap(_classification);
      await tester.pumpAndSettle();
      await tester.tap(find.byKey(const ValueKey('customer-stage-reserved')));
      await tester.pumpAndSettle();
      expect(broker.stage, 'reserved');
      expect(broker.updated, [_operationalId]);
      expect(tester.takeException(), isNull);
    });
  }

  testWidgets('ordinary counterpart cannot perform any broker operations', (tester) async {
    final broker = _Broker();
    await _mount(tester, broker, messages: _Messages(broker, canManageCustomer: false));
    await openActions(tester);
    final rows = tester.widgetList<PopupMenuItem<String>>(find.byType(PopupMenuItem<String>));
    expect(rows.length, 4);
    expect(rows.every((row) => !row.enabled), isTrue);
    expect(broker.updated, isEmpty);
  });

  testWidgets('closed broker thread keeps chat history and hides the listing action',
      (tester) async {
    final broker = _Broker();
    await _mount(tester, broker, messages: _Messages(broker, propertyStatus: 'unavailable'));
    expect(_property, findsNothing);
    expect(find.text('غير متاح'), findsNothing);
    expect(find.text('سأرسل التفاصيل'), findsOneWidget);
    await openActions(tester);
    expect(_classification, findsOneWidget);
    expect(_noteAction, findsOneWidget);
  });

  testWidgets('private followup restores the note and both reminder choices',
      (tester) async {
    final broker = _Broker();
    await _mount(tester, broker);
    await openActions(tester);
    await tester.tap(_noteAction);
    await tester.pumpAndSettle();
    final note = find.byKey(const ValueKey('broker-private-note'));
    expect(tester.widget<TextField>(note).maxLength, 1500);
    expect(tester.widget<TextField>(note).controller!.text, 'ملاحظة محفوظة');
    await tester.enterText(note, 'موعد خاص بالدلال');
    expect(find.text('ذكّرني غدًا'), findsNothing);
    await tester.tap(find.text('حفظ المتابعة'));
    await tester.pumpAndSettle();
    expect(broker.note, 'موعد خاص بالدلال');
    expect(broker.reminder, isNull);
    await openActions(tester);
    await tester.tap(_reminderAction);
    await tester.pumpAndSettle();
    expect(note, findsNothing);
    await tester.tap(find.text('ذكّرني غدًا'));
    await tester.tap(find.text('حفظ المتابعة'));
    await tester.pumpAndSettle();
    expect(broker.reminder?.hour, 9);
    expect(broker.note, 'موعد خاص بالدلال');
    await openActions(tester);
    await tester.tap(_reminderAction);
    await tester.pumpAndSettle();
    expect(note, findsNothing);
    expect(find.textContaining('موعد المتابعة'), findsOneWidget);
    await tester.tap(find.text('اختيار موعد'));
    await tester.pumpAndSettle();
    final calendar = find.byType(DatePickerDialog);
    expect(calendar, findsOneWidget);
    await tester.tap(find.text(
        MaterialLocalizations.of(tester.element(calendar)).okButtonLabel));
    await tester.pumpAndSettle();
    final clock = find.byType(TimePickerDialog);
    expect(clock, findsOneWidget);
    await tester.tap(find
        .text(MaterialLocalizations.of(tester.element(clock)).okButtonLabel));
    await tester.pumpAndSettle();
    await tester.tap(find.text('حفظ المتابعة'));
    await tester.pumpAndSettle();
    expect(broker.reminder, isNotNull);
    expect(tester.takeException(), isNull);
  });

  testWidgets('arrival of a new message preserves previously opened history', (tester) async {
    tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.resumed);
    final typing = _Typing();
    final broker = _Broker();
    final messages = _PagedMessages(broker);
    await _mount(tester, broker, typing: typing, messages: messages);
    await tester.tap(find.text('تحميل رسائل أقدم'));
    await tester.pumpAndSettle();
    expect(find.text('رسالة 1'), findsOneWidget);
    messages.received = true;
    typing.lastMessageId = 13;
    await tester.pump(const Duration(milliseconds: 1250));
    await tester.pump();
    for (final id in [1, 11, 12, 13]) {
      expect(find.text('رسالة $id'), findsOneWidget);
    }
    expect(find.text('تحميل رسائل أقدم'), findsNothing);
    await tester.pumpWidget(const SizedBox.shrink());
    tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.paused);
  });

  testWidgets('an older typing response still refreshes the open conversation', (tester) async {
    tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.resumed);
    final broker = _Broker();
    final typing = _Typing()..peer = true;
    final messages = _Messages(broker);
    await _mount(tester, broker, typing: typing, messages: messages);
    final before = messages.detailLoads;
    await tester.enterText(find.byType(TextField), 'نص قيد الكتابة');
    await tester.pump(const Duration(milliseconds: 1250));
    await tester.pump();
    expect(_indicator, findsOneWidget);
    messages.incoming.add({'id': 9, 'body': 'رسالة من الخادم السابق', 'sender_user_id': 2});
    typing.peer = false;

    for (var poll = 0; poll < 3; poll++) {
      await tester.pump(const Duration(milliseconds: 1250));
      await tester.pump();
    }
    expect(_indicator, findsNothing);
    expect(find.text('رسالة من الخادم السابق'), findsOneWidget);
    expect(find.text('هل يتاح الموقع؟'), findsOneWidget);
    expect(find.text('نص قيد الكتابة'), findsOneWidget);
    expect(messages.detailLoads, before + 1);
    await tester.pumpWidget(const SizedBox.shrink());
    tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.paused);
  });

  testWidgets(
      'peer typing animates above the composer and clears on idle, send and route loss',
      (tester) async {
    tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.resumed);
    final typing = _Typing();
    final broker = _Broker();
    final messages = _Messages(broker);
    await _mount(tester, broker, typing: typing, messages: messages);
    final field = find.byType(TextField);
    final initialLoads = messages.detailLoads;
    messages.incoming.add({'id': 9, 'body': 'وصلت الآن', 'sender_user_id': 2,
      'listing_preview': {'id': 88, 'title': 'الإعلان الثاني', 'excerpt': 'قرب السوق'}});
    typing.lastMessageId = 9;
    await tester.enterText(field, 'مسودة لم أرسلها');
    await tester.pump(const Duration(milliseconds: 1250));
    await tester.pump();
    expect(find.text('وصلت الآن'), findsOneWidget);
    expect(find.text('الإعلان الثاني'), findsOneWidget);
    expect(find.text('مسودة لم أرسلها'), findsOneWidget);
    expect(messages.detailLoads, initialLoads + 1);
    await tester.pump(const Duration(seconds: 2));
    typing.writes.clear();
    typing.peer = true;
    await tester.pump(const Duration(milliseconds: 1250));
    await tester.pump();
    expect(_indicator, findsOneWidget);
    expect(tester.getCenter(_indicator).dx,
        greaterThan(tester.getCenter(field).dx));
    expect(
        tester.getCenter(_indicator).dy, lessThan(tester.getCenter(field).dy));
    typing.peer = false;
    await tester.pump(const Duration(milliseconds: 1250));
    await tester.pump();
    expect(_indicator, findsNothing);
    await tester.enterText(field, 'رسالة');
    await tester.enterText(field, 'رسالة جديدة');
    await tester.pump();
    expect(typing.writes, [true]);
    await tester.pump(const Duration(seconds: 2));
    expect(typing.writes, [true, false]);
    await tester.enterText(field, 'نص مرسل');
    await tester.pump();
    await tester.tap(_send);
    await tester.pumpAndSettle();
    expect(typing.writes, [true, false, true, false]);
    expect(messages.sent, ['نص مرسل']);
    await tester.enterText(field, 'لم أرسل هذه الرسالة');
    await tester.pump(const Duration(milliseconds: 1900));
    expect(typing.writes.last, isTrue);
    final secondListingAction = find.descendant(
      of: find.byKey(const ValueKey('conversation-property-88')),
      matching: find.text('عرض الإعلان'),
    );
    await tester.tap(secondListingAction);
    await tester.pumpAndSettle();
    expect(find.text('property-88'), findsOneWidget);
    expect(typing.writes.last, isFalse);
    final polls = typing.polls;
    await tester.pump(const Duration(seconds: 5));
    expect(typing.polls, polls);
    await tester.pumpWidget(const SizedBox.shrink());
    tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.paused);
  });
}
