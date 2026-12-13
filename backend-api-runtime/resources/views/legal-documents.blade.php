@php
    $english = str_starts_with($document['locale'] ?? $locale, 'en');
    $indexUrl = '/legal'.($locale === 'en' ? '?locale=en' : '');
    $pagePath = isset($document) ? '/legal/'.$document['key'].'/'.$document['version'] : '/legal';
@endphp
<!doctype html>
<html lang="{{ $english ? 'en' : 'ar' }}" dir="{{ $english ? 'ltr' : 'rtl' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light dark">
    <title>{{ $document['title'] ?? ($english ? 'Policies and support' : 'السياسات والدعم') }} | {{ $english ? 'Aqari' : 'عقاري' }}</title>
    <style>
        body { margin: 0; color: #142f2b; background: #f8faf9; font: 1rem/1.8 system-ui, sans-serif; }
        main { max-width: 48rem; margin-inline: auto; padding: clamp(1rem, 4vw, 2rem); }
        a { color: #126249; text-underline-offset: .2em; } a:focus-visible { outline: 2px solid; outline-offset: 4px; }
        article p { white-space: pre-wrap; overflow-wrap: anywhere; }
        h1, h2 { line-height: 1.4; } li { margin-block: .45rem; }
        nav ul { padding-inline-start: 1.5rem; } section { scroll-margin-block-start: 1rem; }
        @media (prefers-color-scheme: dark) {
            body { color: #edf6f3; background: #101c1a; } a { color: #88dfbb; }
        }
    </style>
</head>
<body>
<main>
    <nav aria-label="{{ $english ? 'Language' : 'اللغة' }}">
        @if($locale === 'en')
            <a href="{{ $pagePath }}" lang="ar" hreflang="ar">العربية</a>
        @else
            <a href="{{ $pagePath }}?locale=en" lang="en" hreflang="en">English</a>
        @endif
    </nav>
    @isset($document)
        <nav aria-label="{{ $english ? 'Policies' : 'السياسات' }}"><a href="{{ $indexUrl }}">{{ $english ? 'Policies and support' : 'السياسات والدعم' }}</a></nav>
        <h1>{{ $document['title'] }}</h1>
        <p>{{ $english ? 'Version' : 'الإصدار' }} <bdi>{{ $document['version'] }}</bdi> · {{ $english ? 'Effective' : 'ساري منذ' }} <time datetime="{{ $document['effective_at'] }}" dir="ltr">{{ substr($document['effective_at'], 0, 10) }}</time></p>
        @isset($document['updated_at'])
            <p>{{ $english ? 'Last updated' : 'آخر تحديث' }} <time datetime="{{ $document['updated_at'] }}" dir="ltr">{{ substr($document['updated_at'], 0, 10) }}</time></p>
        @endisset
        @if(collect($document['sections'])->whereNotNull('id')->isNotEmpty())
            <details>
                <summary>{{ $english ? 'Contents' : 'فهرس الوثيقة' }}</summary>
                <nav aria-label="{{ $english ? 'Document contents' : 'فهرس الوثيقة' }}">
                    <ul>
                        @foreach($document['sections'] as $section)
                            @if($section['id'])<li><a href="#{{ $section['id'] }}">{{ $section['title'] }}</a></li>@endif
                        @endforeach
                    </ul>
                </nav>
            </details>
        @endif
        <article>
            @foreach($document['sections'] as $section)
                @if($section['id'])<section id="{{ $section['id'] }}"><h2>{{ $section['title'] }}</h2>@endif
                @foreach($section['paragraphs'] as $paragraph)
                    <p><?php foreach ($paragraph as $run): ?><?php if (isset($run['url'])): ?><a href="{{ $run['url'] }}">{{ $run['text'] }}</a><?php else: ?>{{ $run['text'] }}<?php endif; ?><?php endforeach; ?></p>
                @endforeach
                @if($section['id'])</section>@endif
            @endforeach
        </article>
    @else
        <h1>{{ $english ? 'Aqari policies and support' : 'السياسات والدعم في عقاري' }}</h1>
        <ul>
            @foreach($documents as $item)
                <li id="{{ $item['key'] }}"><a href="{{ $item['url'] }}" lang="{{ $item['locale'] }}">{{ $item['title'] }}</a></li>
            @endforeach
            <li><a href="/account-deletion">{{ $english ? 'Request account deletion' : 'طلب حذف الحساب' }}</a></li>
        </ul>
        @if(count($archive) > count($documents))
            <details>
                <summary>{{ $english ? 'Approved version archive' : 'أرشيف الإصدارات المعتمدة' }}</summary>
                <ul>
                    @foreach($archive as $item)
                        <li><a href="{{ $item['url'] }}" lang="{{ $item['locale'] }}">{{ $item['title'] }} · <bdi>{{ $item['version'] }}</bdi></a></li>
                    @endforeach
                </ul>
            </details>
        @endif
    @endisset
</main>
</body>
</html>
