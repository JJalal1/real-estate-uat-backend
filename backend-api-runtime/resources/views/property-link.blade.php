<!doctype html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title>{{ $socialTitle }} | عقاري</title>
    <link rel="canonical" href="{{ $canonical }}">
    <meta name="description" content="{{ $socialDescription }}">
    <meta property="og:title" content="{{ $socialTitle }} | عقاري">
    <meta property="og:description" content="{{ $socialDescription }}">
    <meta property="og:type" content="website">
    <meta property="og:site_name" content="عقاري">
    <meta property="og:url" content="{{ $canonical }}">
    <meta property="og:image" content="{{ $socialImage }}">
    <meta name="twitter:card" content="summary">
    <style>
        body{font-family:system-ui,-apple-system,sans-serif;background:#f5f7fa;color:#192f48;margin:0}
        main{max-width:640px;margin:0 auto;padding:40px 20px}
        .card{background:#fff;border:1px solid #e3eaf1;border-radius:20px;padding:24px}
        .brand{color:#087c7c;font-weight:800;font-size:22px}.muted{color:#64748b}
        a.button{display:inline-block;background:#087c7c;color:#fff;text-decoration:none;padding:13px 20px;border-radius:12px;font-weight:700}
    </style>
</head>
<body>
<main>
    <div class="card">
        <div class="brand">عقاري | Aqari</div>
        <h1>{{ $socialTitle }}</h1>
        @if ($governorate !== '')
            <p class="muted">{{ $governorate }}</p>
        @endif
        @if ($summary !== '')
            <p>{{ $summary }}</p>
        @endif
        <p><strong>{{ number_format((float) $property->price) }} {{ $property->currency }}</strong></p>
        <a class="button" href="realestate://app/properties/{{ $property->id }}">فتح في تطبيق عقاري</a>
        <a class="button" href="/#live-property/{{ $property->id }}">عرض الإعلان في المتصفح</a>
    </div>
</main>
</body>
</html>
