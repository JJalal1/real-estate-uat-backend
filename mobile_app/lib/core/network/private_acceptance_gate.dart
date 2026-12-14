import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../features/account/data/auth_controller.dart';
import 'private_acceptance.dart';

class PrivateAcceptanceGate extends StatelessWidget {
  const PrivateAcceptanceGate({
    super.key,
    required this.transport,
    required this.child,
  });

  final PrivateAcceptanceTransport transport;
  final Widget child;

  @override
  Widget build(BuildContext context) => ListenableBuilder(
    listenable: transport,
    builder: (context, _) => transport.ready
        ? _AccountFence(transport: transport, child: child)
        : MaterialApp(
            debugShowCheckedModeBanner: false,
            home: Directionality(
              textDirection: TextDirection.rtl,
              child: _AcceptancePrompt(transport: transport),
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
  const _AcceptancePrompt({required this.transport});
  final PrivateAcceptanceTransport transport;

  @override
  State<_AcceptancePrompt> createState() => _AcceptancePromptState();
}

class _AcceptancePromptState extends State<_AcceptancePrompt> {
  final _input = TextEditingController();
  bool _rejected = false;

  void _submit() {
    final accepted = widget.transport.accept(_input.text);
    _input.clear();
    if (!accepted) setState(() => _rejected = true);
  }

  @override
  void dispose() {
    _input.clear();
    _input.dispose();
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
            ),
          ),
        ),
      ),
    ),
  );
}
