import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_svg/flutter_svg.dart';

import '../../features/account/data/auth_controller.dart';
import '../local/stage6_secure_session_store.dart';
import 'private_acceptance.dart';

class PrivateAcceptanceGate extends ConsumerStatefulWidget {
  const PrivateAcceptanceGate({
    super.key,
    required this.transport,
    required this.child,
  });

  final PrivateAcceptanceTransport transport;
  final Widget child;

  @override
  ConsumerState<PrivateAcceptanceGate> createState() =>
      _PrivateAcceptanceGateState();
}

class _PrivateAcceptanceGateState extends ConsumerState<PrivateAcceptanceGate> {
  late final AppLifecycleListener _lifecycle;

  @override
  void initState() {
    super.initState();
    _lifecycle = AppLifecycleListener(onStateChange: _lifecycleChanged);
    final state = WidgetsBinding.instance.lifecycleState;
    if (state != null) _lifecycleChanged(state);
  }

  void _lifecycleChanged(AppLifecycleState state) {
    // Transient interruptions (including the Google account picker) do not
    // count as leaving the foreground.
    if (state != AppLifecycleState.inactive) {
      widget.transport.setGoogleForeground(state == AppLifecycleState.resumed);
    }
  }

  Future<bool> _endLaravelSession() async {
    try {
      await ref
          .read(authControllerProvider.notifier)
          .preparePrivateAcceptanceSession();
    } on DioException {
      // A concurrent online logout can fail at the gateway after it has
      // cleared the token. The local check below still has to succeed.
    } on PlatformException {
      throw PrivateAcceptanceIssue.laravelStoreUnavailable;
    } on MissingPluginException {
      throw PrivateAcceptanceIssue.laravelStoreUnavailable;
    } catch (_) {
      throw PrivateAcceptanceIssue.laravelCleanupFailed;
    }
    try {
      return await Stage6SecureSessionStore.instance.readToken() == null;
    } catch (_) {
      throw PrivateAcceptanceIssue.laravelStoreUnavailable;
    }
  }

  @override
  void dispose() {
    _lifecycle.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) => ListenableBuilder(
    listenable: widget.transport,
    builder: (context, _) {
      final transport = widget.transport;
      final showApp = transport.showApp;
      final content = showApp
          ? widget.child
          : MaterialApp(
              debugShowCheckedModeBanner: false,
              home: Directionality(
                textDirection: TextDirection.rtl,
                child: _AcceptancePrompt(
                  transport: transport,
                  endLaravelSession: _endLaravelSession,
                ),
              ),
            );
      // An online Laravel logout may finish after the gate has closed.
      return showApp || transport.hasGoogleSession
          ? _AccountFence(transport: transport, child: content)
          : content;
    },
  );
}

class _AccountFence extends ConsumerStatefulWidget {
  const _AccountFence({required this.transport, required this.child});
  final PrivateAcceptanceTransport transport;
  final Widget child;

  @override
  ConsumerState<_AccountFence> createState() => _AccountFenceState();
}

class _AccountFenceState extends ConsumerState<_AccountFence> {
  int? _actor;

  @override
  Widget build(BuildContext context) {
    _actor ??= ref.read(authControllerProvider).valueOrNull?.id;
    ref.listen(authControllerProvider, (_, next) {
      final settled = next.asData;
      if (settled == null) return;
      final previous = _actor;
      _actor = settled.value?.id;
      if (previous != null && previous != _actor) {
        widget.transport.accountEnded();
      }
    });
    return widget.child;
  }
}

class _AcceptancePrompt extends StatefulWidget {
  const _AcceptancePrompt({
    required this.transport,
    required this.endLaravelSession,
  });
  final PrivateAcceptanceTransport transport;
  final Future<bool> Function() endLaravelSession;

  @override
  State<_AcceptancePrompt> createState() => _AcceptancePromptState();
}

class _AcceptancePromptState extends State<_AcceptancePrompt> {
  final _input = TextEditingController();
  final _debugSecret = TextEditingController();
  bool _rejected = false;
  bool _busy = false;
  String? _debugStatus;

  void _submit() {
    final accepted = widget.transport.accept(_input.text);
    _input.clear();
    if (!accepted) setState(() => _rejected = true);
  }

  Future<void> _google({required bool switching}) async {
    setState(() {
      _busy = true;
      _rejected = false;
    });
    final transport = widget.transport;
    final accepted = switching
        ? await transport.switchGoogleAccount(widget.endLaravelSession)
        : await transport.signInGoogle(widget.endLaravelSession);
    if (!mounted) return;
    setState(() {
      _busy = false;
      _rejected = !accepted;
      if (switching) _debugStatus = null;
    });
  }

  void _configureDebug() {
    final accepted =
        widget.transport.debugAppCheck?.configure(_debugSecret.text) == true;
    _debugSecret.clear();
    setState(
      () => _debugStatus = accepted
          ? 'حُفظ للقبول في هذه الجلسة'
          : 'أدخل رمز اختبار App Check المعتمد',
    );
  }

  @override
  void dispose() {
    _input.clear();
    _input.dispose();
    _debugSecret.clear();
    _debugSecret.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) => Scaffold(
    appBar: AppBar(title: const Text('دخول اختبار عقاري')),
    body: SafeArea(
      child: Center(
        child: SingleChildScrollView(
          padding: const EdgeInsets.all(24),
          child: ConstrainedBox(
            constraints: const BoxConstraints(maxWidth: 440),
            child: Column(
              mainAxisSize: MainAxisSize.min,
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                if (widget.transport.usesGoogle) ...[
                  OutlinedButton.icon(
                    onPressed: _busy ? null : () => _google(switching: false),
                    icon: SvgPicture.asset(
                      'assets/ebroker/svg/google.svg',
                      width: 20,
                      height: 20,
                      excludeFromSemantics: true,
                    ),
                    label: const Text('متابعة مع جوجل'),
                  ),
                  if (widget.transport.hasGoogleSession)
                    TextButton(
                      onPressed: _busy ? null : () => _google(switching: true),
                      child: const Text('تبديل حساب Google'),
                    ),
                  if (!_busy &&
                      (_rejected || widget.transport.diagnosticCode != null))
                    const Text('تعذر إكمال دخول Google للقبول الخاص.'),
                  if (widget.transport.diagnosticCode case final code?
                      when !_busy)
                    Text(code, textDirection: TextDirection.ltr),
                ] else ...[
                  TextField(
                    controller: _input,
                    obscureText: true,
                    autocorrect: false,
                    keyboardType: TextInputType.visiblePassword,
                    enableSuggestions: false,
                    enableIMEPersonalizedLearning: false,
                    textDirection: TextDirection.ltr,
                    maxLength: 8192,
                    onSubmitted: (_) => _submit(),
                    decoration: InputDecoration(
                      labelText: 'اعتماد الوصول الخاص',
                      counterText: '',
                      errorText: _rejected
                          ? 'استخدم اعتمادًا صالحًا من حساب الاختبار المعتمد.'
                          : null,
                    ),
                  ),
                  const SizedBox(height: 16),
                  FilledButton(
                    onPressed: _submit,
                    child: const Text('متابعة الاختبار'),
                  ),
                ],
                if (widget.transport.debugAppCheck != null)
                  ExpansionTile(
                    title: const Text('تهيئة App Check للاختبار'),
                    children: [
                      TextField(
                        controller: _debugSecret,
                        obscureText: true,
                        autocorrect: false,
                        enableSuggestions: false,
                        enableIMEPersonalizedLearning: false,
                        keyboardType: TextInputType.visiblePassword,
                        textDirection: TextDirection.ltr,
                        maxLength: 36,
                        decoration: const InputDecoration(
                          labelText: 'سر اختبار App Check',
                          counterText: '',
                        ),
                        onSubmitted: (_) => _configureDebug(),
                      ),
                      TextButton(
                        onPressed: _configureDebug,
                        child: const Text('تهيئة الجلسة'),
                      ),
                      if (_debugStatus != null) Text(_debugStatus!),
                    ],
                  ),
              ],
            ),
          ),
        ),
      ),
    ),
  );
}
