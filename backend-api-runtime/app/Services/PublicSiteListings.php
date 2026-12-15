<?php

namespace App\Services;

use App\Models\Property;

class PublicSiteListings
{
    public const PAGE_SIZE = 1000;

    public function find(string $id): Property
    {
        return Property::query()->publiclyVisible()->findOrFail($id);
    }

    public function pageCount(): int
    {
        return (int) ceil(Property::query()->publiclyVisible()->count() / self::PAGE_SIZE);
    }

    public function ids(int $page): array
    {
        return Property::query()->publiclyVisible()->orderBy('id')->forPage($page, self::PAGE_SIZE)
            ->pluck('id')->all();
    }
}
