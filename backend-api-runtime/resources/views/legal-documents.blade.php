<!doctype html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $document['title'] ?? 'السياسات والدعم' }} | عقاري</title>
    <style>
        body { margin: 0; color: #142f2b; background: #f8faf9; font: 1rem/1.8 system-ui, sans-serif; }
        main { max-width: 48rem; margin-inline: auto; padding: 1.5rem; }
        a { color: #126249; } a:focus-visible { outline: 2px solid; outline-offset: 4px; }
        article { white-space: pre-wrap; overflow-wrap: anywhere; }
        h1 { line-height: 1.4; } li { margin-block: .65rem; }
    </style>
</head>
<body>
<main>
    @isset($document)
        <nav aria-label="السياسات"><a href="/legal">السياسات والدعم</a></nav>
        <h1>{{ $document['title'] }}</h1>
        <p>الإصدار <bdi>{{ $document['version'] }}</bdi> · ساري منذ <bdi>{{ substr($document['effective_at'], 0, 10) }}</bdi></p>
        <article>{{ $document['text'] }}</article>
    @else
        <h1>السياسات والدعم في عقاري</h1>
        <ul>
            @foreach($documents as $item)
                <li id="{{ $item['key'] }}"><a href="{{ $item['url'] }}">{{ $item['title'] }}</a></li>
            @endforeach
            <li><a href="/account-deletion">طلب حذف الحساب</a></li>
        </ul>
    @endisset
</main>
</body>
</html>
