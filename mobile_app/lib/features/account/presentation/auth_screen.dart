import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_svg/flutter_svg.dart';
import 'package:go_router/go_router.dart';

import '../../../core/branding/aqer_brand.dart';
import '../../../core/network/api_error_message.dart';
import '../../../core/widgets/public_policy_links.dart';
import '../data/auth_controller.dart';
import '../data/auth_repository.dart';
import '../domain/registration_terms.dart';

class AuthScreen extends ConsumerStatefulWidget {
  const AuthScreen({super.key, this.startWithRegister = false});
  final bool startWithRegister;
  @override
  ConsumerState<AuthScreen> createState() => _AuthScreenState();
}

class _AuthScreenState extends ConsumerState<AuthScreen> {
  final _phone = TextEditingController(text: '+967');
  final _name = TextEditingController();
  final _email = TextEditingController();
  late bool _register;
  bool _useEmail = false;
  bool _busy = false;
  String? _agreedTermsId;
  bool _ageConfirmed = false;
  String? _error;
  @override
  void initState() { super.initState(); _register = widget.startWithRegister; }
  @override
  void dispose() { _phone.dispose(); _name.dispose(); _email.dispose(); super.dispose(); }

  void _leave() {
    if (context.canPop()) {
      context.pop();
    } else {
      context.go('/');
    }
  }

  InputDecoration _decoration(IconData icon, {String? hint}) {
    final scheme = Theme.of(context).colorScheme;
    final border = OutlineInputBorder(
      borderRadius: BorderRadius.circular(16),
      borderSide: BorderSide(color: scheme.outlineVariant),
    );
    return InputDecoration(
      hintText: hint,
      hintTextDirection: TextDirection.ltr,
      hintStyle: TextStyle(color: scheme.onSurfaceVariant),
      prefixIcon: Icon(icon, color: scheme.primary),
      filled: true,
      fillColor: Color.alphaBlend(
        scheme.primary.withValues(alpha: .05),
        scheme.surface,
      ),
      contentPadding: const EdgeInsets.symmetric(horizontal: 18, vertical: 20),
      border: border,
      enabledBorder: border,
      disabledBorder: border,
      focusedBorder: border.copyWith(
        borderSide: BorderSide(color: scheme.primary, width: 1.5),
      ),
    );
  }

  Widget _labeledField(String label, Widget field) => Column(
    crossAxisAlignment: CrossAxisAlignment.stretch,
    children: [
      ExcludeSemantics(
        child: Text(label, style: Theme.of(context).textTheme.titleSmall),
      ),
      const SizedBox(height: 8),
      Semantics(label: label, child: field),
    ],
  );

  Widget _channelPicker(ThemeData theme) {
    final scheme = theme.colorScheme;
    final radius = BorderRadius.circular(15);
    Widget choice({required bool email}) {
      final selected = _useEmail == email;
      final color = selected ? scheme.onPrimary : scheme.onSurface;
      return ChoiceChip(
        key: ValueKey(email ? 'auth-channel-email' : 'auth-channel-whatsapp'),
        selected: selected,
        onSelected: _busy ? null : (_) => setState(() {
          _useEmail = email;
          _error = null;
        }),
        label: Row(
          mainAxisAlignment: MainAxisAlignment.center,
          children: [
            if (email)
              Icon(Icons.mail_outline_rounded, color: color, size: 21)
            else
              SvgPicture.asset(
                'assets/ebroker/svg/whatsapp.svg',
                width: 22,
                height: 22,
                colorFilter: ColorFilter.mode(color, BlendMode.srcIn),
                excludeFromSemantics: true,
              ),
            const SizedBox(width: 8),
            Flexible(child: Text(email ? 'البريد الإلكتروني' : 'واتساب')),
          ],
        ),
        labelStyle: theme.textTheme.labelLarge?.copyWith(
          color: color,
          fontWeight: FontWeight.w700,
        ),
        showCheckmark: false,
        selectedColor: scheme.primary,
        backgroundColor: Colors.transparent,
        disabledColor: selected ? scheme.primary : Colors.transparent,
        padding: const EdgeInsets.symmetric(horizontal: 4, vertical: 10),
        shape: RoundedRectangleBorder(borderRadius: radius),
        side: BorderSide.none,
        materialTapTargetSize: MaterialTapTargetSize.shrinkWrap,
      );
    }

    return DecoratedBox(
      decoration: BoxDecoration(
        color: scheme.surfaceContainerLow,
        border: Border.all(color: scheme.outlineVariant),
        borderRadius: BorderRadius.circular(20),
      ),
      child: Padding(
        padding: const EdgeInsets.all(4),
        child: LayoutBuilder(builder: (context, constraints) {
          final whatsapp = choice(email: false);
          final email = choice(email: true);
          final labelScale = MediaQuery.textScalerOf(context).scale(14) / 14;
          if (constraints.maxWidth < 288 * labelScale) {
            return Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [whatsapp, email],
            );
          }
          return Row(children: [Expanded(child: whatsapp), Expanded(child: email)]);
        }),
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final registration = _register ? ref.watch(registrationTermsProvider) : null;
    return Directionality(
      textDirection: TextDirection.rtl,
      child: Scaffold(
        backgroundColor: scheme.surface,
        body: DecoratedBox(
          decoration: BoxDecoration(
            gradient: LinearGradient(
              begin: Alignment.topRight,
              end: Alignment.bottomLeft,
              colors: [Color.lerp(scheme.primaryContainer, scheme.surface, .45)!, scheme.surface],
            ),
          ),
          child: SafeArea(
            child: SingleChildScrollView(
              keyboardDismissBehavior: ScrollViewKeyboardDismissBehavior.onDrag,
              child: Center(
                child: ConstrainedBox(
                  constraints: const BoxConstraints(maxWidth: 520),
                  child: Padding(
                    padding: const EdgeInsets.fromLTRB(20, 12, 20, 28),
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.stretch,
                      children: [
                        Row(children: [
                          IconButton(
                            tooltip: 'رجوع',
                            onPressed: _leave,
                            icon: const Icon(Icons.arrow_back_rounded),
                            color: scheme.onSurface,
                          ),
                          const Spacer(),
                          const AqerBrandWordmark(width: 148),
                        ]),
                        const SizedBox(height: 28),
                        Semantics(
                          header: true,
                          child: Text(
                            _register ? 'أنشئ حسابك' : 'مرحبًا بك في عقاري',
                            key: const ValueKey('auth-heading'),
                            style: theme.textTheme.headlineLarge?.copyWith(
                              color: scheme.onSurface,
                              fontSize: 30,
                              fontWeight: FontWeight.w800,
                              height: 1.5,
                            ),
                          ),
                        ),
                        const SizedBox(height: 8),
                        Text(
                          _register
                            ? 'احفظ عقاراتك المفضلة وتواصل مع المعلنين.'
                            : 'سجّل دخولك لحفظ العقارات والتواصل مع المعلنين.',
                          style: theme.textTheme.bodyMedium?.copyWith(
                            color: scheme.onSurfaceVariant, height: 1.7,
                          ),
                        ),
                        const SizedBox(height: 28),
                        AutofillGroup(
                          child: Column(
                            key: const ValueKey('auth-form-card'),
                            crossAxisAlignment: CrossAxisAlignment.stretch,
                            children: [
                              _channelPicker(theme),
                              const SizedBox(height: 24),
                              if (_register) ...[
                                _labeledField('الاسم الرباعي', TextField(
                                  key: const ValueKey('auth-name'),
                                  controller: _name,
                                  enabled: !_busy,
                                  autofillHints: const [AutofillHints.name],
                                  textInputAction: TextInputAction.next,
                                  style: TextStyle(color: scheme.onSurface),
                                  decoration: _decoration(Icons.person_outline_rounded),
                                )),
                                const SizedBox(height: 16),
                              ],
                              if (_useEmail)
                                _labeledField('البريد الإلكتروني', TextField(
                                  key: const ValueKey('auth-email'),
                                  controller: _email,
                                  keyboardType: TextInputType.emailAddress,
                                  autofillHints: const [AutofillHints.email],
                                  enabled: !_busy,
                                  textDirection: TextDirection.ltr,
                                  textInputAction: TextInputAction.done,
                                  onSubmitted: _busy ? null : (_) => _submit(),
                                  style: TextStyle(color: scheme.onSurface),
                                  decoration: _decoration(Icons.mail_outline_rounded, hint: 'name@example.com'),
                                ))
                              else
                                _labeledField('رقم واتساب', TextField(
                                  key: const ValueKey('auth-phone'),
                                  controller: _phone,
                                  keyboardType: TextInputType.phone,
                                  enabled: !_busy,
                                  autofillHints: const [AutofillHints.telephoneNumber],
                                  textInputAction: TextInputAction.done,
                                  onSubmitted: _busy ? null : (_) => _submit(),
                                  textDirection: TextDirection.ltr,
                                  style: TextStyle(color: scheme.onSurface, fontSize: 18),
                                  decoration: _decoration(Icons.phone_outlined, hint: '+9677xxxxxxxx'),
                                )),
                              const SizedBox(height: 12),
                              Text(
                                _useEmail
                                  ? 'نرسل لك رمز تحقق من 6 أرقام إلى بريدك.'
                                  : 'نرسل لك رمز تحقق من 6 أرقام عبر واتساب.',
                                style: theme.textTheme.bodySmall?.copyWith(
                                  color: scheme.onSurfaceVariant, height: 1.7,
                                ),
                              ),
                              if (registration?.isLoading == true)
                                const LinearProgressIndicator()
                              else if (registration?.hasError == true)
                                TextButton(
                                  onPressed: () => ref.invalidate(registrationTermsProvider),
                                  child: const Text('تعذّر تحميل شروط التسجيل. أعد المحاولة.'),
                                )
                              else if (registration?.asData?.value case final terms?)
                                _registrationConsent(terms),
                              if (_error != null)
                                Padding(
                                  padding: const EdgeInsets.only(top: 12),
                                  child: Semantics(liveRegion: true,
                                    child: Text(_error!, style: TextStyle(
                                      color: theme.colorScheme.error, height: 1.7,
                                    )),
                                  ),
                                ),
                              const SizedBox(height: 24),
                              FilledButton(
                                key: const ValueKey('auth-submit'),
                                onPressed: _busy ? null : _submit,
                                style: FilledButton.styleFrom(
                                  backgroundColor: scheme.primary,
                                  foregroundColor: scheme.onPrimary,
                                  disabledBackgroundColor: scheme.primary,
                                  disabledForegroundColor: scheme.onPrimary,
                                  padding: const EdgeInsets.symmetric(horizontal: 20, vertical: 18),
                                  textStyle: theme.textTheme.titleSmall?.copyWith(fontWeight: FontWeight.w700),
                                  shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(16)),
                                ),
                                child: _busy
                                  ? Semantics(
                                      liveRegion: true,
                                      label: 'جارٍ إرسال رمز التحقق',
                                      child: SizedBox.square(dimension: 24,
                                        child: CircularProgressIndicator(strokeWidth: 2, color: scheme.onPrimary)),
                                    )
                                  : Text(_useEmail ? 'إرسال رمز البريد' : 'إرسال رمز واتساب', textAlign: TextAlign.center),
                              ),
                              const SizedBox(height: 16),
                              TextButton(
                                key: ValueKey(_register ? 'auth-mode-login' : 'auth-mode-register'),
                                onPressed: _busy ? null : () => setState(() {
                                  _register = !_register; _error = null;
                                  _agreedTermsId = null;
                                  _ageConfirmed = false;
                                }),
                                style: TextButton.styleFrom(
                                  foregroundColor: scheme.primary,
                                  padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 14),
                                ),
                                child: Text(_register ? 'لديك حساب؟ تسجيل الدخول' : 'إنشاء حساب جديد',
                                  textAlign: TextAlign.center),
                              ),
                              if (_register) ...[
                                const SizedBox(height: 8),
                                Text('نحفظ اسمك بعد التحقق. توثيق الجوال مطلوب للنشر والتواصل.',
                                  textAlign: TextAlign.center,
                                  style: theme.textTheme.bodySmall?.copyWith(color: scheme.onSurfaceVariant, height: 1.7)),
                              ],
                              if (_useEmail && !_register) ...[
                                const SizedBox(height: 8),
                                Text('لحساب واتساب، استخدم البريد الذي أكّدته من ملفك الشخصي.',
                                  textAlign: TextAlign.center,
                                  style: theme.textTheme.bodySmall?.copyWith(color: scheme.onSurfaceVariant, height: 1.7)),
                              ],
                            ],
                          ),
                        ),
                        const SizedBox(height: 20),
                        Row(children: [
                          const Expanded(child: Divider()),
                          Padding(padding: const EdgeInsets.symmetric(horizontal: 16),
                            child: Text('أو', style: theme.textTheme.bodySmall?.copyWith(color: scheme.onSurfaceVariant))),
                          const Expanded(child: Divider()),
                        ]),
                        const SizedBox(height: 20),
                        OutlinedButton(
                          key: const ValueKey('auth-browse'),
                          onPressed: _leave,
                          style: OutlinedButton.styleFrom(
                            foregroundColor: scheme.primary,
                            side: BorderSide(color: scheme.primary),
                            padding: const EdgeInsets.symmetric(horizontal: 20, vertical: 16),
                            shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(16)),
                          ),
                          child: const Text('متابعة التصفح', textAlign: TextAlign.center),
                        ),
                        const SizedBox(height: 16),
                        const PublicPolicyLinks(),
                        if (!_register) ...[
                          const SizedBox(height: 8),
                          ShaderMask(
                            blendMode: BlendMode.dstIn,
                            shaderCallback: (bounds) => const LinearGradient(
                              begin: Alignment.topCenter,
                              end: Alignment.bottomCenter,
                              colors: [Colors.transparent, Colors.black],
                              stops: [0, .45],
                            ).createShader(bounds),
                            child: Image.asset(
                              'assets/brand/login-property.jpg',
                              height: 156,
                              fit: BoxFit.cover,
                              excludeFromSemantics: true,
                            ),
                          ),
                        ],
                      ],
                    ),
                  ),
                ),
              ),
            ),
          ),
        ),
      ),
    );
  }

  Widget _registrationConsent(RegistrationTerms terms) => Column(
    children: [
      Wrap(spacing: 8, children: [
        TextButton(onPressed: () => PublicPolicyLinks.open(context, terms.url),
          child: Text('${terms.title} (${terms.version})')),
        TextButton(onPressed: () => PublicPolicyLinks.open(context, terms.privacyUrl),
          child: const Text('اقرأ سياسة الخصوصية')),
      ]),
      CheckboxListTile(
        key: const ValueKey('auth-terms-accepted'),
        contentPadding: EdgeInsets.zero,
        value: _agreedTermsId == terms.id,
        onChanged: _busy ? null : (checked) => setState(() {
          _agreedTermsId = checked == true ? terms.id : null;
          _error = null;
        }),
        title: const Text('قرأت شروط الاستخدام وأوافق عليها'),
      ),
      CheckboxListTile(
        key: const ValueKey('auth-age-confirmed'),
        contentPadding: EdgeInsets.zero,
        value: _ageConfirmed,
        onChanged: _busy ? null : (checked) => setState(() {
          _ageConfirmed = checked == true;
          _error = null;
        }),
        title: const Text('أؤكد أن عمري 18 عامًا أو أكثر'),
      ),
    ],
  );

  Future<void> _submit() async {
    if (_busy) return;
    FocusScope.of(context).unfocus();
    if (_register && _name.text.trim().split(RegExp(r'\s+')).length != 4) {
      setState(() => _error = 'أدخل الاسم الرباعي كما هو في وثيقة الهوية.'); return;
    }
    final registration = _register ? ref.read(registrationTermsProvider) : null;
    if (registration != null && (registration.isLoading || registration.hasError)) {
      setState(() => _error = 'انتظر تحميل شروط التسجيل ثم أعد المحاولة.');
      return;
    }
    final terms = registration?.asData?.value;
    if (terms != null && (_agreedTermsId != terms.id || !_ageConfirmed)) {
      setState(() => _error = 'وافق على الشروط الحالية وأكد بلوغ السن المطلوبة للمتابعة.');
      return;
    }
    setState(() { _busy = true; _error = null; });
    try {
      final auth = ref.read(authControllerProvider.notifier);
      final name = _register ? _name.text.trim() : null;
      if (_useEmail) {
        await auth.startEmail(email: _email.text, name: name, registrationTerms: terms);
      } else {
        await auth.startWhatsApp(phone: _phone.text, name: name, registrationTerms: terms);
      }
      if (mounted) context.push('/verify-phone');
    } catch (error) {
      if (mounted && needsCurrentRegistrationTerms(error)) {
        ref.invalidate(registrationTermsProvider);
        setState(() {
          _agreedTermsId = null;
          _ageConfirmed = false;
          _error = 'راجع شروط الاستخدام الحالية ثم أعد تأكيد موافقتك.';
        });
      } else if (mounted) {
        setState(() => _error = friendlyApiError(error));
      }
    } finally { if (mounted) setState(() => _busy = false); }
  }
}

