import 'dart:async';
import 'dart:io';
import 'dart:typed_data';
import 'package:dio/dio.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import '../../../core/network/api_client.dart';
import '../../../core/network/ugc_policy.dart';
import '../../../core/local/listing_recovery_store.dart';
import '../../account/data/auth_repository.dart';
import '../../account/data/auth_controller.dart';
import '../domain/listing_account_draft.dart';
import 'resumable_listing_upload.dart';

final listingAccountDraftRepositoryProvider = Provider<ListingAccountDraftRepository>((ref) {
  ref.watch(authControllerProvider.select((state) => state.asData?.value?.id));
  return ListingAccountDraftRepository(ref.watch(dioProvider), ref.watch(authRepositoryProvider));
});

class ListingAccountDraftRepository {
  ListingAccountDraftRepository(this._dio, AuthRepository auth) : _options = auth.requiredAuthOptions();
  final Dio _dio;
  // Capture the originating session, so queued saves cannot move to another account.
  final Future<Options> _options;
  static const _base = '/listing-editor-drafts';
  bool supportsSafeRecovery = false;
  final _directDrafts = <String, ({String? checkpoint, Set<String> uploads})>{};
  final _resumable = ResumableListingUpload();

  Future<Options> _draftWriteOptions() async {
    final options = await _options;
    return options.copyWith(extra: {...?options.extra, ugcPolicyInlinePrompt: true});
  }

  ListingAccountDraft _draft(Response<dynamic> response) {
    final draft = ListingAccountDraft.fromJson(Map<String, dynamic>.from(response.data['data'] as Map));
    if (draft.directUploads) {
      _directDrafts[draft.key] = (
        checkpoint: draft.payload['checkpoint_key'] as String?,
        uploads: draft.uploads.keys.toSet(),
      );
    } else {
      _directDrafts.remove(draft.key);
    }
    return draft;
  }
  Future<List<ListingAccountDraft>> list() async {
    final rows = <ListingAccountDraft>[]; var page = 1;
    while (true) {
      final r = await _dio.get<dynamic>(_base, queryParameters: {'page': page}, options: await _options);
      if (page == 1) supportsSafeRecovery = (r.data['meta'] as Map?)?['recovery_contract'] == 1;
      rows.addAll((r.data['data'] as List).map((e) => ListingAccountDraft.fromJson(Map<String, dynamic>.from(e as Map))));
      if (page >= ((r.data['meta'] as Map?)?['last_page'] as num? ?? 1)) break;
      page++;
    }
    return rows;
  }
  Future<ListingAccountDraft> get(String key) async => _draft(await _dio.get<dynamic>('$_base/$key', options: await _options));
  Future<ListingAccountDraft> save(String key, Map<String, dynamic> payload, int revision, {int? propertyId}) async {
    final checkpoint = Map<String, dynamic>.of(payload);
    final firstSaved = checkpoint.remove('first_saved_at');
    return _draft(await _dio.put<dynamic>('$_base/$key', data: {
      'payload': checkpoint, 'expected_revision': revision,
      if (firstSaved != null) 'first_saved_at': firstSaved,
      if (propertyId != null) 'property_id': propertyId,
    }, options: await _draftWriteOptions()));
  }

  Future<void> restartAutomatic(String startedAt) async {
    await _dio.post<dynamic>('$_base/restart', data: {'started_at': startedAt}, options: await _options);
  }

  Future<void> syncRestart(int actor, ListingRecoveryStore store) async {
    final pending = await store.pendingRestart(actor);
    if (pending == null) return;
    await restartAutomatic(pending);
    await store.acknowledgeRestart(actor, pending);
  }
  Future<ListingAccountDraft> upload(String key, String imageKey, String path, int revision,
      {CancelToken? cancelToken, ProgressCallback? onSendProgress}) async {
    final token = cancelToken ?? CancelToken();
    if (_directDrafts.containsKey(key)) {
      return _uploadDirect(key, imageKey, File(path), token, onSendProgress, _directDrafts[key]?.checkpoint)
          .timeout(const Duration(seconds: 115), onTimeout: () {
        token.cancel('Upload deadline');
        throw TimeoutException('لم ينته رفع الصورة. أعد المحاولة لاستئنافه.');
      });
    }
    final request = _dio.post<dynamic>('$_base/$key/images/$imageKey', data: FormData.fromMap({
      'expected_revision': revision, 'image': await MultipartFile.fromFile(path)}),
      options: (await _draftWriteOptions()).copyWith(sendTimeout: const Duration(seconds:60), receiveTimeout: const Duration(seconds:90)),
      cancelToken:token, onSendProgress:onSendProgress);
    return _draft(await request.timeout(const Duration(minutes:2),onTimeout:() {
      token.cancel('Upload deadline'); throw TimeoutException('تعذر إكمال رفع الصورة. أعد محاولة هذه الصورة فقط.');
    }));
  }
  Future<ListingAccountDraft> _uploadDirect(String key, String imageKey, File file,
      CancelToken token, ProgressCallback? progress, String? checkpoint) async {
    final size = await file.length();
    if (size == 0 || size > 8 * 1024 * 1024) {
      throw const ListingUploadIssue('اختر صورة بحجم لا يتجاوز 8 ميغابايت.');
    }
    final mime = await ResumableListingUpload.imageMime(file, size);
    final hash = await ResumableListingUpload.fingerprint(file);
    final path = '$_base/$key/uploads/$imageKey';
    final options = (await _draftWriteOptions()).copyWith(
      receiveTimeout: const Duration(seconds: 18), sendTimeout: const Duration(seconds: 10));
    final issued = await _dio.post<dynamic>(path, data: {'sha256': hash, 'size': size, 'mime': mime},
      options: options, cancelToken: token);
    final data = issued.data['data'] as Map;
    if (data['status'] == 'issued') {
      final url = data['upload_url'];
      if (url is! String) throw const ListingUploadIssue('جلسة رفع الصورة غير متاحة.');
      await _resumable.send(url, file, size, mime, token, progress);
    }
    progress?.call(size, size);
    final confirmed = await _dio.post<dynamic>('$path/complete', options: options, cancelToken: token);
    _checkUploadState(confirmed.data['data'] as Map);
    for (var attempt = 0; attempt < 10; attempt++) {
      final response = await _dio.get<dynamic>('$_base/$key', options: options, cancelToken: token);
      final draft = _draft(response);
      if (draft.payload['checkpoint_key'] != checkpoint) {
        throw DioException.badResponse(statusCode: 409, requestOptions: response.requestOptions,
          response: Response(requestOptions: response.requestOptions, statusCode: 409,
            data: const {'code': 'draft_revision_conflict'}));
      }
      if (draft.images.containsKey(imageKey)) return draft;
      _checkUploadState(draft.uploads[imageKey] ?? const {});
      if (token.isCancelled) break;
      await Future<void>.delayed(Duration(milliseconds: 450 + attempt * 300));
    }
    throw const ListingUploadIssue('استلم الخادم الصورة وما زالت قيد المعالجة. تحقق من هذه الصورة مجددًا.');
  }

  void _checkUploadState(Map state) {
    if (const ['failed', 'expired', 'cancelled'].contains(state['status'])) {
      throw const ListingUploadIssue('تعذّر اعتماد الصورة. استبدلها أو أزلها من المسودة.');
    }
  }

  Future<ListingAccountDraft> removeImage(String key, String imageKey, int revision) async {
    if (_directDrafts[key]?.uploads.contains(imageKey) == true) {
      return _draft(await _dio.delete<dynamic>('$_base/$key/uploads/$imageKey', options: await _options));
    }
    return _draft(await _dio.delete<dynamic>('$_base/$key/images/$imageKey', data: {'expected_revision': revision}, options: await _options));
  }
  Future<void> delete(String key) async { await _dio.delete<dynamic>('$_base/$key', options: await _options); }
  Future<void> retireRecovery(String key, int revision) async {
    if (!supportsSafeRecovery) throw StateError('يلزم تحديث خدمة حفظ المسودات قبل حذف التقدم المؤقت. بياناتك محفوظة.');
    await _dio.delete<dynamic>('$_base/$key', data: {'recovery_only': true, 'expected_revision': revision}, options: await _options);
  }
  Future<Uint8List> photo(String url, {CancelToken? cancelToken}) async {
    final target=Uri.parse(url), base=Uri.parse(_dio.options.baseUrl);
    if (target.origin != base.origin || !(target.path.startsWith('${base.path}/listing-editor-drafts/') ||
        RegExp('^${RegExp.escape(base.path)}/property-media/[0-9]+\$').hasMatch(target.path))) {
      throw StateError('Invalid private image location');
    }
    final token=cancelToken ?? CancelToken();
    final r = await _dio.get<List<int>>(url, options: (await _options).copyWith(responseType: ResponseType.bytes),cancelToken:token)
      .timeout(const Duration(seconds:25),onTimeout:() { token.cancel('Image deadline'); throw TimeoutException('تعذر تحميل الصورة.'); });
    return Uint8List.fromList(r.data ?? const []);
  }
}
