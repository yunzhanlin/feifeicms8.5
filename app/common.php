<?php
// Shared template tags stay with the private template packages, never in public/.
require_once __DIR__ . '/service/ThemeAssets.php';
require_once __DIR__ . '/service/ThemeExtensions.php';
require_once dirname(__DIR__) . '/view/shared/extensions/tags.php';

if (!function_exists('ff_sitemap_url')) {
    function ff_sitemap_url(): string
    {
        return '/sitemap.xml';
    }
}
