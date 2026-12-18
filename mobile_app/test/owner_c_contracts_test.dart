import 'dart:async';

import 'package:dio/dio.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:real_estate_mobile/core/local/stage6_secure_session_store.dart';
import 'package:real_estate_mobile/features/account/data/account_request_scope.dart';
import 'package:real_estate_mobile/features/account/data/auth_repository.dart';
import 'package:real_estate_mobile/features/broker/data/broker_repository.dart';
import 'package:real_estate_mobile/features/properties/data/property_repository.dart';
import 'package:real_estate_mobile/features/properties/domain/property_details.dart';

class _Auth implements AuthRepository {
  Completer<Options>? waiting;
  @override
  Future<Options> requiredAuthOptions() async {
    if (waiting != null) return waiting!.future;
    return Options(headers: {'Authorization': 'Bearer synthetic-owner-c-only'});
  }

  @override
  dynamic noSuchMethod(Invocation invocation) =>
      throw UnimplementedError('$invocation');
}

Dio _wire(
  Future<Map<String, dynamic>> Function(RequestOptions request) respond,
) {
  final dio = Dio(BaseOptions(baseUrl: 'https://synthetic.invalid/api'));
  dio.interceptors.add(
    InterceptorsWrapper(
      onRequest: (request, handler) async {
        handler.resolve(
          Response<Map<String, dynamic>>(
            requestOptions: request,
            statusCode: 200,
            data: await respond(request),
          ),
        );
      },
    ),
  );
  addTearDown(() => dio.close(force: true));
  return dio;
}

Map<String, dynamic> _property(int id, String completion) => {
      'id': id,
      'title': 'عقار اختبار $id',
      'availability_status': completion,
      'review_status': 'approved',
      'status': 'published',
      'can_edit': false,
      'can_delete': false,
      'is_owner': true,
      'images': [],
    };
Map<String, dynamic> _page(
  List<Map<String, dynamic>> items, {
  int page = 1,
  int last = 1,
}) =>
    {
      'data': items,
      'meta': <String, dynamic>{
        'current_page': page,
        'last_page': last,
        'total': items.length
      },
    };
Map<String, dynamic> _inquiry() => {
      'thread_id': 8,
      'property_id': 4,
      'message_id': 19,
      'property_title': 'منزل تجريبي',
      'customer_name': 'عميل تجريبي',
      'body': 'هل ما زال العقار متوفرًا؟',
      'created_at': '2026-12-10T05:00:00Z',
    };

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  for (final completion in ['all', 'sold', 'rented']) {
    test(
      'completed property request keeps server filter, page and account authentication ($completion)',
      () async {
        final requests = <RequestOptions>[];
        final dio = _wire((request) async {
          requests.add(request);
          final body = _page(
            [_property(17, completion == 'rented' ? 'rented' : 'sold')],
            page: 2,
            last: 3,
          );
          (body['meta'] as Map<String, dynamic>)
              .addAll({'collection': 'completed', 'completion': completion});
          return body;
        });
        final repo = PropertyRepository(dio, _Auth());
        final page = await repo.completedListingsPage(
          completion: completion,
          page: 2,
        );
        expect(requests.single.path, '/properties/mine/list');
        expect(requests.single.queryParameters, {
          'page': 2,
          'per_page': 50,
          'view': 'workspace',
          'collection': 'completed',
          'completion': completion,
        });
        expect(
          requests.single.headers['Authorization'],
          'Bearer synthetic-owner-c-only',
        );
        expect(page.items.single.id, 17);
        expect(page.items.single.isCompleted, isTrue);
        expect(page.currentPage, 2);
        expect(page.hasMore, isTrue);
        expect(page.items.single.canEdit, isFalse);
        expect(page.items.single.canDelete, isFalse);
      },
    );
  }

  test(
    'full owner lookup explicitly retains historical listings for existing draft recovery',
    () async {
      final dio = _wire((request) async {
        expect(request.queryParameters['collection'], 'all');
        return _page([_property(1, 'sold')]);
      });
      expect(
        (await PropertyRepository(dio, _Auth()).myListings()).single.id,
        1,
      );
    },
  );

  test(
    'completed property requests reject unknown filters before accessing credentials',
    () async {
      var calls = 0;
      final dio = _wire((_) async {
        calls++;
        return _page([]);
      });
      final repo = PropertyRepository(dio, _Auth());
      await expectLater(
        repo.completedListingsPage(completion: 'published'),
        throwsArgumentError,
      );
      await expectLater(
        repo.completedListingsPage(page: 0),
        throwsArgumentError,
      );
      expect(calls, 0);
    },
  );

  test(
    'completed properties reject a server that ignores the collection or filter',
    () async {
      for (final mismatch in [
        'missing_collection',
        'active_row',
        'wrong_completion'
      ]) {
        final dio = _wire((_) async {
          final body = _page([
            _property(5, mismatch == 'active_row' ? 'available' : 'rented'),
          ]);
          if (mismatch != 'missing_collection') {
            (body['meta'] as Map<String, dynamic>).addAll({
              'collection': 'completed',
              'completion': 'sold',
            });
          }
          return body;
        });
        await expectLater(
          PropertyRepository(dio, _Auth())
              .completedListingsPage(completion: 'sold'),
          mismatch == 'missing_collection'
              ? throwsStateError
              : throwsFormatException,
        );
      }
    },
  );

  test(
    'completed properties reject a late response after the account changes',
    () async {
      final pending = Completer<Map<String, dynamic>>();
      final started = Completer<void>();
      final dio = _wire((_) {
        started.complete();
        return pending.future;
      });
      final operation = PropertyRepository(
        dio,
        _Auth(),
      ).completedListingsPage();
      final expectation = expectLater(operation, throwsStateError);
      await started.future;
      Stage6SecureSessionStore.instance.beginSessionChange();
      pending.complete(_page([_property(7, 'sold')]));
      await expectation;
    },
  );

  test(
    'completed properties cannot acquire another account credential while secure storage waits',
    () async {
      final auth = _Auth()..waiting = Completer<Options>();
      var sent = false;
      var current = true;
      final dio = _wire((_) async {
        sent = true;
        return _page([]);
      });
      final scope = AccountRequestScope(auth, isCurrent: () => current);
      final expectation = expectLater(
        PropertyRepository(
          dio,
          auth,
        ).completedListingsPage(requestScope: scope),
        throwsStateError,
      );
      current = false;
      auth.waiting!.complete(
        Options(headers: {'Authorization': 'Bearer second-synthetic-account'}),
      );
      await expectation;
      expect(sent, isFalse);
    },
  );

  test(
    'server edit and delete capabilities are independent and missing delete capability is denied',
    () {
      expect(PropertyDetails.fromJson({'can_edit': true}).canDelete, isFalse);
      final protected = PropertyDetails.fromJson({
        'can_edit': false,
        'can_delete': false,
      });
      expect(protected.canEdit, isFalse);
      expect(protected.canDelete, isFalse);
      final correction = PropertyDetails.fromJson({
        'can_edit': true,
        'can_delete': true,
      });
      expect(correction.canEdit, isTrue);
      expect(correction.canDelete, isTrue);
    },
  );

  test(
    'ratings and period inquiries use authenticated owner contracts and real references',
    () async {
      final dio = _wire((request) async {
        expect(
          request.headers['Authorization'],
          'Bearer synthetic-owner-c-only',
        );
        if (request.path.endsWith('/ratings')) {
          return {
            'data': {
              'average': 4.5,
              'count': 2,
              'latest': [
                {
                  'id': 31,
                  'rating': 5,
                  'comment': 'تعامل ممتاز',
                  'rater_name': 'عميل',
                },
              ],
            },
          };
        }
        expect(request.path, '/broker/achievements/inquiries');
        expect(request.queryParameters, {'page': 2, 'month': '2026-12'});
        return {
          'data': [_inquiry()],
          'meta': {
            'month': '2026-12',
            'timezone': 'Asia/Aden',
            'period_basis': 'first_customer_inquiry',
            'current_page': 2,
            'last_page': 3,
            'total': 25,
          },
        };
      });
      final repo = BrokerRepository(dio, _Auth());
      final ratings = await repo.achievementRatings();
      expect(ratings.average, 4.5);
      expect(ratings.count, 2);
      expect(ratings.latest.single.comment, 'تعامل ممتاز');
      final inquiries = await repo.achievementInquiries(
        month: '2026-12',
        page: 2,
      );
      expect(inquiries.month, '2026-12');
      expect(inquiries.hasMore, isTrue);
      expect(inquiries.items.single.threadId, 8);
      expect(inquiries.items.single.messageId, 19);
    },
  );

  test(
    'inquiry contract refuses another period and invalid thread references',
    () async {
      var response = {
        'data': [_inquiry()],
        'meta': {'month': '2026-11', 'current_page': 1, 'last_page': 1},
      };
      final dio = _wire((_) async => response);
      final repo = BrokerRepository(dio, _Auth());
      await expectLater(
        repo.achievementInquiries(month: '2026-12'),
        throwsFormatException,
      );
      response = {
        'data': [
          {..._inquiry(), 'thread_id': 0},
        ],
        'meta': {'month': '2026-12', 'current_page': 1, 'last_page': 1},
      };
      await expectLater(
        repo.achievementInquiries(month: '2026-12'),
        throwsFormatException,
      );
      await expectLater(
        repo.achievementInquiries(month: '2026-13'),
        throwsArgumentError,
      );
    },
  );

  for (final ratings in [false, true]) {
    test(
      'late ${ratings ? 'rating' : 'inquiry'} data is discarded after account switch',
      () async {
        final started = Completer<void>();
        final pending = Completer<Map<String, dynamic>>();
        final dio = _wire((_) {
          started.complete();
          return pending.future;
        });
        final repo = BrokerRepository(dio, _Auth());
        final operation =
            ratings ? repo.achievementRatings() : repo.achievementInquiries();
        final expectation = expectLater(operation, throwsStateError);
        await started.future;
        Stage6SecureSessionStore.instance.beginSessionChange();
        pending.complete(
          ratings
              ? {
                  'data': {'average': 5, 'count': 1, 'latest': []},
                }
              : {
                  'data': [_inquiry()],
                  'meta': {
                    'month': '2026-12',
                    'current_page': 1,
                    'last_page': 1,
                  },
                },
        );
        await expectation;
      },
    );
  }
}
