<?php
// Shared template tags stay with the private template packages, never in public/.
require_once __DIR__ . '/service/ThemeAssets.php';
require_once __DIR__ . '/service/ThemeExtensions.php';
require_once dirname(__DIR__) . '/view/shared/extensions/tags.php';

require_once __DIR__ . '/service/Legacy43Addon.php';
\app\service\Legacy43Addon::register();

if (!function_exists('ff_sitemap_url')) {
    function ff_sitemap_url(): string
    {
        return '/sitemap.xml';
    }
}

function ff_legacy43_installed(): bool
{
    return \app\service\Legacy43Addon::installed();
}
