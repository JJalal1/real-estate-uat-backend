import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../features/account/data/auth_controller.dart';
import '../local/stage6_secure_session_store.dart';
import 'private_acceptance.dart';

class PrivateAcceptanceGate extends ConsumerWidget {
  const PrivateAcceptanceGate({
    super.key,
    required this.transport,
    required this.child,
  });

  final PrivateAcceptanceTransport transport;
  final Widget child;

  Future<bool> _endLaravelSession(WidgetRef ref) async {
    try {
      await ref.read(authControllerProvider.notifier).logout();
    } catch (_) {
      // A closed gateway cannot deliver the remote logout. The secure store
      // must still be empty before Google access can open a new session.
    }
    try {
      return await Stage6SecureSessionStore.instance.readToken() == null;
    } catch (_) {
      return false;
    }
  }

  @override
  Widget build(BuildContext context, WidgetRef ref) => ListenableBuilder(
    listenable: transport,
    builder: (context, _) => transport.showApp
        ? _AccountFence(transport: transport, child: child)
        : MaterialApp(
            debugShowCheckedModeBanner: false,
            home: Directionality(
              textDirection: TextDirection.rtl,
              child: _AcceptancePrompt(
                transport: transport,
                endLaravelSession: () => _endLaravelSession(ref),
              ),
            ),
          ),
  );
}

class _AccountFence extends ConsumerWidget {
  const _AccountFence({required this.transport, required this.child});
  final PrivateAcceptanceTransport transport;
  final Widget child;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    ref.listen(
      authControllerProvider.select((state) => state.asData?.value?.id),
      (previous, next) {
        if (previous != null && previous != next) transport.accountEnded();
      },
    );
    return child;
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
        ? await widget.endLaravelSession()
        : await transport.signInGoogle(widget.endLaravelSession);
    if (switching && accepted) transport.accountEnded();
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
                  FilledButton(
                    onPressed: _busy ? null : () => _google(switching: false),
                    child: const Text('الدخول باستخدام Google'),
                  ),
                  if (widget.transport.hasGoogleSession)
                    TextButton(
                      onPressed: _busy ? null : () => _google(switching: true),
                      child: const Text('تبديل حساب Google'),
                    ),
                  if (_rejected)
                    const Text(
                      'تعذر الدخول. اختر حساب Google المخوّل للاختبار.',
                    ),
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
