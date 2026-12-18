<!doctype html>
<html lang="ar" dir="rtl">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <meta name="robots" content="noindex">
  <title>حذف حساب عقاري | Aqari</title>
  <style>
    body{font-family:system-ui,-apple-system,sans-serif;background:#f4f7f8;color:#172b3a;margin:0}
    main{max-width:680px;margin:0 auto;padding:32px 18px 60px}
    .card{background:white;border:1px solid #dce6e9;border-radius:20px;padding:24px;margin-bottom:16px}
    h1{margin-top:0}.brand{color:#0d8a87;font-weight:800}.note{color:#52636f;line-height:1.8}
    label{display:block;font-weight:700;margin:14px 0 6px}input{width:100%;box-sizing:border-box;padding:13px;border:1px solid #b7c6cc;border-radius:10px;font:inherit}
    button{margin-top:16px;background:#0d8a87;color:white;border:0;border-radius:10px;padding:13px 18px;font:inherit;font-weight:700;cursor:pointer}
    .danger{background:#9f2d2d}.status{padding:12px;border-radius:10px;background:#eaf7f6}.error{color:#9f2d2d}
    bdi{overflow-wrap:anywhere}nav a{display:inline-block;margin-inline-end:1rem}
    @media(prefers-color-scheme:dark){body{background:#142127;color:#ecf4f5}.card,input{background:#1f3037;color:#ecf4f5;border-color:#526973}
      .brand,a{color:#8ce0d9}.note{color:#c6d8df}.status{background:#284449}.error{color:#ffc8c8}}
  </style>
</head>
<body>
<main>
  <div class="card">
    <div class="brand">عقاري | Aqari</div>
    <h1>حذف الحساب والبيانات</h1>
    <p class="note">يمكنك حذف حسابك في عقاري من داخل التطبيق أو من هذه الصفحة.</p>
    <p class="note">عند الحذف نلغي الوصول ونزيل بيانات الهوية من الحساب ونخفي الإعلانات من العرض. قد تبقى سجلات العقود والحقوق المالية والأدلة اللازمة وفق سياسة الاحتفاظ.</p>
    <p class="note">يظل لك حق متابعة المستحقات والدفعات والاعتراض عليها. يمكنك حذف الحساب مجانًا حتى مع وجود مبالغ مستحقة.</p>
    @if($deletionPolicyUrl)<p><a href="{{ $deletionPolicyUrl }}">سياسة حذف الحساب والاحتفاظ بالبيانات</a></p>@endif
    <p><a href="{{ url('/legal') }}">السياسات المعتمدة ووسائل التواصل</a></p>
  </div>

  @if($receipt)
    <div class="card"><div class="status" role="status">
      تم حذف الحساب ومسح بيانات الهوية الشخصية من حسابك.<br>
      مرجع الحذف <bdi>{{ $receipt }}</bdi>
    </div></div>
  @else
    @if(session('status'))<div class="card"><div class="status">{{ session('status') }}</div></div>@endif
    @if($errors->any())<div class="card error">{{ $errors->first() }}</div>@endif

    @if($overview === null)
    <div class="card">
      <form method="post" action="{{ route('account-deletion.start') }}">
        @csrf
        <label for="login">البريد المؤكد أو رقم واتساب المسجل</label>
        <input id="login" name="login" autocomplete="username" required maxlength="190" value="{{ old('login') }}">
        <button type="submit">إرسال رمز التحقق</button>
      </form>
    </div>
    @endif

    @if($supportUrl)
    <div class="card">
      <p>إذا فقدت وسيلة التحقق المسجّلة، اطلب مساعدة الفريق المختص بإثبات ملكية الحساب.</p>
      <a href="{{ $supportUrl }}">وسائل التواصل المعتمدة</a>
    </div>
    @endif

    @if($overview !== null)
    <div class="card">
      <h2>وضعك المالي قبل الحذف</h2>
      @forelse($overview['outstanding_by_currency'] as $currency => $amount)
        <p>إجمالي المتبقي للمنصة <bdi>{{ $amount }} {{ $currency }}</bdi></p>
      @empty
        <p>لا توجد مبالغ متبقية للمنصة على حسابك.</p>
      @endforelse
      @foreach($overview['pending_payouts_by_currency'] as $currency => $amount)
        <p>دفعات مستحقة لك قيد التسوية <bdi>{{ $amount }} {{ $currency }}</bdi></p>
      @endforeach
      @if($overview['receivables'])
        <ul>
          @foreach($overview['receivables'] as $due)
            <li>
              <p><bdi>{{ $due['reference'] }}</bdi> · {{ $due['reason'] }} · <bdi>{{ $due['remaining_amount'] }} {{ $due['currency'] }}</bdi></p>
              <p>{{ match($due['status']) { 'disputed' => 'قيد النزاع', 'under_review' => 'قيد المراجعة', 'overdue' => 'متأخر', default => 'مفتوح' } }}
                @if($due['proof_under_review']) · إثبات سداد قيد المراجعة @endif
                @if($due['due_at']) · موعد السداد <time datetime="{{ $due['due_at'] }}">{{ \Illuminate\Support\Carbon::parse($due['due_at'])->setTimezone('Asia/Aden')->format('Y-m-d H:i') }}</time> بتوقيت اليمن @endif
              </p>
            </li>
          @endforeach
        </ul>
      @endif
      <nav aria-label="صفحات المستحقات">
        @if($overview['page'] > 1)<a href="{{ route('account-deletion.show', ['page' => $overview['page'] - 1]) }}">المستحقات السابقة</a>@endif
        @if($overview['has_more'])<a href="{{ route('account-deletion.show', ['page' => $overview['page'] + 1]) }}">المزيد من المستحقات</a>@endif
      </nav>
      <p class="note">يمكنك مراجعة تفاصيل السداد عبر حسابك قبل الحذف. بعد الحذف، استخدم قناة الدعم المعتمدة واتبع إجراءات إثبات هويتك عند توفرها.</p>
      @if($financialPolicyUrl)<p><a href="{{ $financialPolicyUrl }}">سياسة السعي والرسوم</a></p>@endif
      <form method="post" action="{{ route('account-deletion.confirm') }}">
        @csrf
        <label for="confirm_phrase">للتأكيد اكتب «حذف حسابي نهائيًا»</label>
        <input id="confirm_phrase" name="confirm_phrase" autocomplete="off" required>
        <button class="danger" type="submit">حذف الحساب نهائيًا</button>
      </form>
    </div>
    @elseif($otpStarted)
    <div class="card">
      <form method="post" action="{{ route('account-deletion.verify') }}">
        @csrf
        <label for="code">رمز التحقق</label>
        <input id="code" name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6" required>
        <button type="submit">تحقق وتابع</button>
      </form>
    </div>
    @endif
  @endif
</main>
</body>
</html>
