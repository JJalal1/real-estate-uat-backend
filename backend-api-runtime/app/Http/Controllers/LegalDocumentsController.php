<?php

namespace App\Http\Controllers;

use App\Services\LegalDocuments;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

final class LegalDocumentsController
{
    public function __construct(private readonly LegalDocuments $legal) {}

    public function links(): JsonResponse
    {
        return response()->json(['data' => $this->legal->index()])->header('Cache-Control', 'no-store');
    }

    public function index(): Response
    {
        return $this->page(['documents' => $this->legal->index()]);
    }

    public function show(string $key, string $version): Response
    {
        $document = $this->legal->document($key, $version);
        abort_unless($document, 404);

        return $this->page(['document' => $document]);
    }

    private function page(array $content): Response
    {
        return response()->view('legal-documents', $content)
            ->header('Cache-Control', 'no-store')
            ->header('Content-Security-Policy', "default-src 'none'; style-src 'unsafe-inline'; base-uri 'none'; frame-ancestors 'none'");
    }
}
