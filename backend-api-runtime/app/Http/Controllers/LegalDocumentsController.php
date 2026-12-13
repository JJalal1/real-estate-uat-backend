<?php

namespace App\Http\Controllers;

use App\Services\LegalDocuments;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class LegalDocumentsController
{
    public function __construct(private readonly LegalDocuments $legal) {}

    public function links(Request $request): JsonResponse
    {
        $locale = $this->language($request);

        return response()->json(['data' => $this->legal->index($locale), 'archive' => $this->legal->archive($locale)])
            ->header('Cache-Control', 'no-store');
    }

    public function index(Request $request): Response
    {
        $locale = $this->language($request);

        return $this->page(['documents' => $this->legal->index($locale), 'archive' => $this->legal->archive($locale), 'locale' => $locale]);
    }

    public function current(Request $request, string $key): Response
    {
        $metadata = $this->legal->current($key, $this->language($request));
        abort_unless($metadata, 404);

        return $this->show($request, $key, $metadata['version']);
    }

    public function show(Request $request, string $key, string $version): Response
    {
        $locale = $this->language($request);
        $document = $this->legal->document($key, $version, $locale);
        abort_unless($document, 404);

        return $this->page(['document' => $document, 'locale' => $locale]);
    }

    public function read(Request $request, string $key, string $version): JsonResponse
    {
        $document = $this->legal->document($key, $version, $this->language($request));
        abort_unless($document, 404);

        return response()->json(['data' => $document])->header('Cache-Control', 'no-store');
    }

    private function language(Request $request): string
    {
        return $request->query('locale') === 'en' ? 'en' : 'ar';
    }

    private function page(array $content): Response
    {
        return response()->view('legal-documents', $content)
            ->header('Cache-Control', 'no-store')
            ->header('Content-Security-Policy', "default-src 'none'; style-src 'unsafe-inline'; base-uri 'none'; frame-ancestors 'none'");
    }
}
