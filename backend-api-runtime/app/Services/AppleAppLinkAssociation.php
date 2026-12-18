<?php

namespace App\Services;

class AppleAppLinkAssociation
{
    public function details(): array
    {
        $teamId = config('app_links.ios.team_id');
        $bundleId = config('app_links.ios.bundle_id');

        if (! is_string($teamId) || ! preg_match('/^[A-Z0-9]{10}$/D', $teamId)
            || ! is_string($bundleId) || strlen($bundleId) > 255
            || ! preg_match('/^[a-zA-Z0-9-]+(?:\.[a-zA-Z0-9-]+)+$/D', $bundleId)) {
            return [];
        }

        return [[
            'appIDs' => ["{$teamId}.{$bundleId}"],
            'components' => [['/' => '/l/properties/*'], ['/' => '/legal'], ['/' => '/legal/*']],
        ]];
    }
}
