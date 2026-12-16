import 'dart:async';
import 'package:flutter/widgets.dart';
import 'voice_input.dart';

enum VoicePhase { idle, preparing, listening, processing }

class VoiceCaptureController extends ChangeNotifier with WidgetsBindingObserver {
  VoiceCaptureController(this.input, {this.silenceTimeout}) {
    WidgetsBinding.instance.addObserver(this);
  }
  VoiceCaptureController.withSilenceStop(VoiceInput input)
      : this(input, silenceTimeout: const Duration(seconds: 3));

  final VoiceInput input;
  final Duration? silenceTimeout;
  VoicePhase phase = VoicePhase.idle;
  String transcript = '';
  String preview = '';
  String stablePreview = '';
  bool _awaitingLiveSegment = false;
  bool _speechEndAwaitingResult = false;
  bool liveDictation = false;
  String? error;
  bool permissionDenied = false;
  double level = 0;
  VoiceRecording? _recording;
  StreamSubscription<VoiceEvent>? _subscription;
  Timer? _timeout;
  Timer? _clock;
  Timer? _maximum, _segmentWait;
  Timer? _silence;
  bool _speaking = false;
  Duration elapsed = Duration.zero;
  Completer<String?>? _completion;
  bool _disposed = false;
  int _generation = 0;
  bool _stopRequested = false;
  bool get active => phase != VoicePhase.idle;
  bool get canRetry => !active && _recording is RetryableVoiceRecording && (_recording! as RetryableVoiceRecording).canRetry;

  Future<String?> start({bool wholeRecording = false}) {
    if (active || _disposed) return Future.value();
    if (canRetry) cancel();
    final generation = ++_generation;
    final completion = Completer<String?>();
    _completion = completion;
    _stopRequested = false; _awaitingLiveSegment = false; _speaking = false;
    _speechEndAwaitingResult = false; stablePreview = '';
    phase = VoicePhase.preparing; transcript = ''; preview = ''; liveDictation = false; error = null; permissionDenied=false; level = 0;
    elapsed = Duration.zero;
    notifyListeners();
    try {
      _recording = wholeRecording && input is SystemVoiceInput ? (input as SystemVoiceInput).startWholeRecording() : input.start();
      _subscription = _recording!.events.listen((event) {
        if (_disposed || generation != _generation || !active) return;
        switch (event.type) {
          case 'ready':
            if (phase != VoicePhase.processing) {
              phase = VoicePhase.listening;
              _maximum ??= Timer(const Duration(minutes: 3), () => _failCapture('SPEECH_TOO_LONG'));
              _clock ??= Timer.periodic(const Duration(seconds: 1), (timer) {
                if (!_disposed && phase == VoicePhase.listening) { elapsed = Duration(seconds: timer.tick); notifyListeners(); }
              });
              _armSilenceTimeout(generation);
            }
          case 'level': if (phase == VoicePhase.listening) level = event.level.clamp(0, 1).toDouble();
          case 'mode': liveDictation = event.code == 'dictation';
          case 'speech_start':
            if (phase != VoicePhase.listening || _stopRequested) return;
            _markSpeech();
            _awaitingLiveSegment = true;
            _speechEndAwaitingResult = false;
            _segmentWait?.cancel(); _segmentWait = null;
          case 'speech_end':
            if (phase == VoicePhase.listening && !_stopRequested) {
              _speaking = false;
              _armSilenceTimeout(generation);
            }
            // A normal pause ends a recognition segment, not the user's session.
            if (phase != VoicePhase.listening || _stopRequested ||
                !liveDictation || !_awaitingLiveSegment || _speechEndAwaitingResult) {
              return;
            }
            _speechEndAwaitingResult = true;
            _armSegmentWait();
          case 'segment':
            if (phase != VoicePhase.listening || _stopRequested) return;
            if (event.text.length > 5000) { _failCapture('SPEECH_TOO_LONG'); return; }
            _segmentWait?.cancel(); _segmentWait = null;
            _awaitingLiveSegment = false;
            _speechEndAwaitingResult = false;
            stablePreview = event.text; preview = event.text;
          case 'partial':
            if (phase != VoicePhase.listening || _stopRequested) return;
            if (event.text.length > 5000) {
              error = _message('SPEECH_TOO_LONG');
              final recording = _recording; _finish(null); unawaited(recording?.cancel() ?? Future.value()); return;
            }
            preview = event.text;
            // A hypothesis can start a segment even if Android omits speech_start.
            // A late hypothesis must not extend its pending result deadline.
            if (event.text.trim().isNotEmpty && !_speechEndAwaitingResult) {
              // Partial callbacks also contain the previous, confirmed words.
              // Repeating those words alone does not interrupt the silence.
              if (event.text.trim() != stablePreview.trim()) _markSpeech();
              _awaitingLiveSegment = true;
            }
          case 'processing': if (!_stopRequested) return; phase = VoicePhase.processing; level = 0;
          case 'final':
            if (!_stopRequested) return;
            transcript = event.text.trim();
            if (transcript.length > 5000) { error = _message('SPEECH_TOO_LONG'); _finish(null); return; }
            _finish(transcript.isEmpty ? null : transcript); return;
          case 'error':
            permissionDenied = event.code.startsWith('SPEECH_PERMISSION');
            error = event.code == 'SPEECH_QUOTA' && event.text.isNotEmpty ? event.text : _message(event.code);
            _finish(null);
            return;
          case 'retryable_error':
            error = 'تعذّر تفريغ الصوت. التسجيل محفوظ؛ أعد محاولة التفريغ.';
            _finish(null, retainRecording: true); return;
          case 'cancelled': transcript = ''; preview = ''; _finish(null); return;
        }
        notifyListeners();
      }, onError: (_) { if (generation == _generation && active) { error = _message(''); _finish(null); } },
      onDone: () { if (generation == _generation && active) { error = _message(''); _finish(null); } });
    } catch (_) { error = _message(''); _finish(null); }
    return completion.future;
  }

  void _markSpeech() {
    _speaking = true;
    _silence?.cancel();
    _silence = null;
  }

  void _armSilenceTimeout(int generation) {
    final timeout = silenceTimeout;
    // Native recognizers can report ready and speech_end again for the same pause.
    if (timeout == null || _speaking || _silence != null) return;
    _silence = Timer(timeout, () {
      _silence = null;
      if (!_disposed && _generation == generation) stop();
    });
  }

  String _message(String code) => switch (code) {
    'SPEECH_RESULT_TIMEOUT' => 'لم يؤكد محرك الصوت النص الظاهر. حاول مجدداً أو اكتبه بنفسك.',
    'SPEECH_PERMISSION' || 'SPEECH_PERMISSION_PERMANENT' => 'اسمح باستخدام الميكروفون من إعدادات التطبيق، أو اكتب طلبك هنا.',
    'SPEECH_NO_MATCH' => 'لم نلتقط كلامًا واضحًا. حاول مرة أخرى أو اكتب طلبك.',
    'SPEECH_NETWORK' => 'تعذّر تفريغ الصوت. تحقق من الاتصال أو اكتب طلبك.',
    'SPEECH_TOO_LARGE' || 'SPEECH_TOO_LONG' => 'التسجيل أطول من الحد الذي يمكن معالجته. لم ننفذ جزءًا منه؛ اختصر الطلب وأعد التسجيل.',
    'SPEECH_AUDIO_FOCUS' => 'تعذر إيقاف الصوت الآخر مؤقتًا. أوقفه ثم أعد الإملاء، أو اكتب التفاصيل.',
    'SPEECH_BUSY' => 'الميكروفون مشغول الآن. حاول مرة أخرى بعد قليل.',
    _ => 'الصوت غير متاح الآن. يمكنك كتابة طلبك هنا.',
  };

  void _armSegmentWait() {
    _segmentWait?.cancel();
    _segmentWait = Timer(const Duration(seconds: 12), () {
      _segmentWait = null;
      if (phase == VoicePhase.listening && liveDictation && _awaitingLiveSegment) {
        _failCapture('SPEECH_RESULT_TIMEOUT');
      }
    });
  }

  void _failCapture(String code) {
    if (!active || _disposed) return;
    error = _message(code);
    final recording = _recording; _finish(null); unawaited(recording?.cancel() ?? Future.value());
  }

  void _finish(String? result, {bool retainRecording = false}) {
    phase = VoicePhase.idle; level = 0;
    _speechEndAwaitingResult = false;
    _maximum?.cancel(); _maximum = null;
    _silence?.cancel(); _silence = null;
    _segmentWait?.cancel(); _segmentWait = null;
    _timeout?.cancel(); _timeout = null;
    _clock?.cancel(); _clock = null;
    final completion = _completion; _completion = null;
    if (!retainRecording) {
      _recording = null;
      unawaited(_subscription?.cancel() ?? Future.value()); _subscription = null;
    }
    if (completion != null && !completion.isCompleted) completion.complete(result);
    if (!_disposed) notifyListeners();
  }

  void cancel() {
    if (!active && !canRetry) return;
    ++_generation;
    final recording = _recording;
    transcript = ''; preview = ''; stablePreview = ''; error = null; _finish(null);
    unawaited(recording?.cancel() ?? Future.value());
  }

  void stop() {
    if (phase != VoicePhase.listening || _stopRequested) return;
    _stopRequested = true;
    _speechEndAwaitingResult = false;
    _maximum?.cancel(); _maximum = null;
    _silence?.cancel(); _silence = null;
    _segmentWait?.cancel(); _segmentWait = null;
    phase = VoicePhase.processing; level = 0;
    _clock?.cancel(); _clock = null;
    _armTimeout();
    notifyListeners();
    unawaited(_recording?.stop() ?? Future.value());
  }

  void _armTimeout() {
    _timeout?.cancel();
    _timeout = Timer(const Duration(minutes: 3), () {
      if (!active) return;
      final saved = _recording;
      if (saved is RetryableVoiceRecording && saved.canRetry) {
        saved.interruptTranscription();
        error = 'استغرق التفريغ وقتًا طويلًا. التسجيل محفوظ؛ أعد المحاولة.';
        _finish(null, retainRecording: true); return;
      }
      error = 'تعذّر إكمال تفريغ التسجيل. لم تُطبّق أي معلومات؛ يمكنك إعادة التسجيل أو كتابة التفاصيل.';
      final recording = _recording; _finish(null); unawaited(recording?.cancel() ?? Future.value());
    });
  }

  Future<String?> retryTranscription() {
    if (!canRetry || _disposed) return Future.value();
    final recording = _recording! as RetryableVoiceRecording;
    final completion = Completer<String?>();
    _completion = completion; _stopRequested = true;
    _speechEndAwaitingResult = false;
    _maximum?.cancel(); _maximum = null;
    _segmentWait?.cancel(); _segmentWait = null;
    phase = VoicePhase.processing; error = null; level = 0;
    _armTimeout(); notifyListeners();
    unawaited(recording.retryTranscription());
    return completion.future;
  }
  void clearError() { error = null; if (!_disposed) notifyListeners(); }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    if (const [AppLifecycleState.paused, AppLifecycleState.hidden, AppLifecycleState.detached].contains(state) && phase != VoicePhase.preparing) cancel();
  }

  @override
  void dispose() {
    _disposed = true; cancel(); _timeout?.cancel(); _clock?.cancel();
    WidgetsBinding.instance.removeObserver(this); super.dispose();
  }
}
