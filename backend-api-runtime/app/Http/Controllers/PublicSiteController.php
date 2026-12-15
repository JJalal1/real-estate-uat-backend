<?php

namespace App\Http\Controllers;

use App\Services\AiInputPrivacy;
use App\Services\PublicSiteListings;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class PublicSiteController
{
    private const ORIGIN = 'https://aqariye.com';

    public function property(Request $request, string $property, PublicSiteListings $listings): Response
    {
        $listing = $listings->find($property);

        return response()->view('property-link', [
            'property' => $listing,
            'canonical' => self::ORIGIN.'/l/properties/'.$listing->id,
            'socialImage' => self::ORIGIN.'/assets/aqari-icon.png',
            'socialTitle' => AiInputPrivacy::publicText((string) $listing->title, 100) ?: 'إعلان عقاري',
            'socialDescription' => AiInputPrivacy::publicText((string) $listing->description, 150) ?: 'اطّلع على تفاصيل الإعلان في عقاري.',
            'summary' => AiInputPrivacy::publicText((string) $listing->description, 260),
            'governorate' => AiInputPrivacy::publicText((string) $listing->governorate, 120),
        ])->header('Cache-Control', 'no-store')
            ->header('X-Robots-Tag', $this->indexable($request) ? 'index, follow' : 'noindex, nofollow');
    }

    public function robots(Request $request): Response
    {
        $rules = $this->indexable($request)
            ? "Disallow: /api/\nDisallow: /account-deletion\nSitemap: ".self::ORIGIN."/sitemap.xml\n"
            : "Disallow: /\n";

        return response("User-agent: *\n".$rules)
            ->header('Content-Type', 'text/plain; charset=UTF-8')->header('Cache-Control', 'no-store');
    }

    public function index(Request $request, PublicSiteListings $listings): Response
    {
        abort_unless($this->indexable($request), 404);
        $entries = ['<sitemap><loc>'.self::ORIGIN.'/sitemaps/pages.xml</loc></sitemap>'];
        $pages = $listings->pageCount();
        for ($page = 1; $page <= $pages; $page++) {
            $entries[] = '<sitemap><loc>'.self::ORIGIN.'/sitemaps/properties/'.$page.'.xml</loc></sitemap>';
        }

        return $this->xml('sitemapindex', $entries);
    }

    public function pages(Request $request): Response
    {
        abort_unless($this->indexable($request), 404);

        return $this->urls(['/', '/legal']);
    }

    public function properties(Request $request, int $page, PublicSiteListings $listings): Response
    {
        abort_unless($this->indexable($request) && $page <= $listings->pageCount(), 404);
        $paths = array_map(static fn ($id) => '/l/properties/'.(int) $id, $listings->ids($page));

        return $this->urls($paths);
    }

    private function indexable(Request $request): bool
    {
        return config('release.public_indexing') === true && $request->getSchemeAndHttpHost() === self::ORIGIN;
    }

    private function urls(array $paths): Response
    {
        return $this->xml('urlset', array_map(static fn (string $path) => '<url><loc>'
            .htmlspecialchars(self::ORIGIN.$path, ENT_XML1 | ENT_QUOTES, 'UTF-8').'</loc></url>', $paths));
    }

    private function xml(string $tag, array $entries): Response
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?>'."\n"
            .'<'.$tag.' xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'."\n"
            .implode("\n", $entries)."\n</".$tag.">\n";

        return response($xml)->header('Content-Type', 'application/xml; charset=UTF-8')->header('Cache-Control', 'no-store');
    }
}
