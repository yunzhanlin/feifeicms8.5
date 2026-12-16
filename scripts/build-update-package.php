<?php
declare(strict_types=1);

/** Build only program files; secrets, uploads, runtime data and tests stay out. */
$root = dirname(__DIR__);
$release = require $root . '/config/version.php';
$tag = (string) ($argv[1] ?? '');
if ($tag !== 'v' . $release['version']) throw new RuntimeException('发布标签与 config/version.php 不一致');
$target = (string) ($argv[2] ?? $root . '/feifeicms-update.zip');
$mode = (string) ($argv[3] ?? 'update');
require_once $root . '/app/service/Legacy43Addon.php';
$addon = \app\service\Legacy43Addon::FILES;
$installing = $mode === 'install';
$theme = $mode === 'mxone';
$program = $installing || $mode === 'update';
if (!$program && !$theme) throw new RuntimeException('无效构建类型');
$updating = $mode === 'update';
$installed = json_decode((string) @file_get_contents($root . '/vendor/composer/installed.json'), true);
if (!is_array($installed) || ($installed['dev'] ?? null) !== false || ($installed['dev-package-names'] ?? []) !== []) {
    throw new RuntimeException('发布包必须先执行 composer install --no-dev --classmap-authoritative，不能打包开发依赖');
}
// A stale vendor tree must never be published alongside a newer lock file.
$locked = json_decode(file_get_contents($root . '/composer.lock'), true, 512, JSON_THROW_ON_ERROR);
$versions = static function (array $packages): array {
    $result = [];
    foreach ($packages as $package) {
        $result[$package['name']] = [$package['version'], $package['source']['reference'] ?? $package['dist']['reference'] ?? null];
    }
    ksort($result);
    return $result;
};
if (empty($locked['packages']) || $versions($locked['packages']) !== $versions($installed['packages'] ?? [])) {
    throw new RuntimeException('生产依赖与 composer.lock 不一致，请先运行 composer install --no-dev --classmap-authoritative');
}
// Compared with both supported dependency baselines, only Guzzle and Predis changed.
// Ship all libraries again if the lock changes, until the new differences are verified.
$patchLock = '07ca6926ee388b3b1fc261e9d3f43a78d2f3698e32455b2a300174401f281dd3';
$partialVendor = $updating && hash_file('sha256', $root . '/composer.lock') === $patchLock;
$compatibleSchema = 17;
$roots = ['app', 'database/migrations', 'extend', 'route', 'vendor'];
// Backend views and scripts that must ship with their controllers.
$adminProgramFiles = [
    'view/admin/content/index.tpl', 'public/theme-assets/admin/js/admin.js',
    'view/admin/vod/index.tpl', 'view/admin/vod/edit.tpl', 'public/theme-assets/admin/css/admin.css',
    'view/admin/vod_tools/douban.tpl',
    'view/admin/layout/header.tpl', 'view/admin/login.tpl',
    'view/admin/collections/index.tpl', 'view/admin/collections/jobs.tpl', 'view/admin/collections/progress.tpl',
    'view/admin/collections/resource.tpl', 'public/theme-assets/admin/js/collection-progress.js',
];
$single = ['think', 'composer.json', 'composer.lock', 'config/version.php', 'public/index.php', 'public/router.php'];
if ($installing) {
    // An install also needs its default settings, templates and public assets.
    $roots = array_merge($roots, ['config', 'view/admin', 'view/install', 'view/shared',
        'public/theme-assets/admin', 'public/theme-assets/install']);
    $single = array_merge($single, ['.htaccess', 'public/.htaccess', 'public/favicon.ico', 'public/robots.txt',
        'public/install.php', 'database/schema-v2.sql', 'deploy/baota/thinkphp.conf',
        'deploy/apache/feifeicms.conf', 'LICENSE.txt', 'NOTICE']);
}
if ($theme) {
    $roots = ['view/mxone', 'public/theme-assets/mxone', 'public/theme-assets/shared/player',
        'public/theme-assets/shared/images'];
    $single = [];
    $adminProgramFiles = [];
}
$files = [];
$sources = [];
$contents = [];
foreach ($roots as $directory) {
    if (!is_dir($root . '/' . $directory)) continue;
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $directory, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        if (!$file->isFile() || $file->isLink()) continue;
        $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
        if (in_array($relative, $addon, true) || str_starts_with($relative, 'app/plugin/Legacy43/')
            || str_starts_with($relative, 'public/theme-assets/shared/legacy/')) continue;
        if (preg_match('~(?:^|/)docs?(?:/|$)~i', $relative)) continue;
        if (preg_match('~(?:^|/)(?:\.DS_Store|Thumbs\.db|\.env(?:\.[^/]+)?)$~i', $relative)) continue;
        if (str_starts_with($relative, 'view/') && preg_match('~(?:^|/)(?:tests?|docs?|examples?|\.git)(?:/|$)~i', $relative)) continue;
        if (str_starts_with($relative, 'view/')) {
            $extension = strtolower($file->getExtension());
            if (str_contains($relative, '/extensions/')) {
                if ($extension !== 'php') continue;
            } elseif (str_contains($relative, '/assets/')) continue;
            elseif ($extension !== 'tpl') continue;
        }
        if (str_starts_with($relative, 'public/theme-assets/')) {
            $asset = explode('/', substr($relative, strlen('public/theme-assets/')), 2)[1] ?? '';
            if (!preg_match('~^[\pL\pN_@-][\pL\pN_.@-]*(?:/[\pL\pN_@-][\pL\pN_.@-]*)*$~uD', $asset)
                || preg_match('~\.(?:php[0-9]*|phtml|phar|tpl|html?|ini|env)(?:[./]|$)~i', $asset)
                || !in_array(strtolower($file->getExtension()), ['css','js','png','jpg','jpeg','gif','webp','avif','svg','ico','woff','woff2','ttf','eot'], true)) {
                throw new RuntimeException('公开主题目录只能包含静态资源：' . $relative);
            }
        }
        // Local-only theme assets must not leak into an otherwise shared asset root.
        if (preg_match('~(?:^|/)(?:qinxin|qingxin)(?:[./_-]|$)~i', $relative)) continue;
        if ($updating && preg_match('~^database/migrations/(\d{3})_.*\.sql$~', $relative, $migration)
            && (int) $migration[1] <= $compatibleSchema) continue;
        if (str_starts_with($relative, 'vendor/')) {
            // Authoritative class maps must be refreshed even when libraries are reused.
            if ($partialVendor && !preg_match('~^vendor/(?:composer|guzzlehttp/(?:guzzle|promises|psr7)|predis/predis)/~', $relative)
                && !in_array($relative, ['vendor/autoload.php', 'vendor/services.php'], true)) continue;
            if (in_array($relative, ['vendor/topthink/framework/logo.png', 'vendor/meilisearch/meilisearch-php/docker-compose.yml',
                'vendor/meilisearch/meilisearch-php/.yamllint.yml'], true)) continue;
            if (preg_match('~/(?:tests?|docs?|examples?|benchmarks?|\.phpdoc|\.github)(?:/|$)~i', $relative)) continue;
            if (preg_match('~/(?:phpunit|phpstan|phpcs|psalm|rector)(?:[.-]|$)|/(?:\.travis\.yml|\.gitignore|\.gitattributes|\.editorconfig)$~i', $relative)) continue;
            // Preserve dependency licenses/notices, not upstream developer prose.
            if (in_array(strtolower($file->getExtension()), ['md', 'rst'], true)
                && !preg_match('~/(?:licen[cs]e|copying|notice)(?:[.-]|$)~i', $relative)) continue;
        }
        $files[$relative] = hash_file('sha256', $file->getPathname());
        $sources[$relative] = $file->getPathname();
    }
}
foreach (array_merge($single, $adminProgramFiles) as $relative) {
    if (preg_match('~(?:^|/)docs?(?:/|$)~i', $relative)) continue;
    if (is_file($root . '/' . $relative) && !is_link($root . '/' . $relative)) {
        $files[$relative] = hash_file('sha256', $root . '/' . $relative);
        $sources[$relative] = $root . '/' . $relative;
    }
}
if ($installing) {
    $guide = $root . '/docs/安装说明.md';
    if (!is_file($guide) || is_link($guide)) throw new RuntimeException('完整安装包缺少安装说明');
    $onlineDocs = 'https://github.com/yunzhanlin/feifeicms8.5/blob/main/docs/';
    $contents['README.md'] = str_replace(['(../deploy/', '(模板标签.md)'],
        ['(deploy/', '(' . $onlineDocs . '模板标签.md)'], (string) file_get_contents($guide));
    $files['README.md'] = hash('sha256', $contents['README.md']);
    foreach (['public/install.php', 'database/schema-v2.sql', 'deploy/baota/thinkphp.conf'] as $required) {
        if (!isset($files[$required])) throw new RuntimeException('完整安装包缺少文件：' . $required);
    }
}
ksort($files, SORT_STRING);
if ($program) {
    if (array_intersect($addon, array_keys($files)) || preg_grep('~^(?:view/mxone|public/theme-assets/(?:mxone|shared))/~', array_keys($files))) {
        throw new RuntimeException('主程序不得包含前台模板或 4.3 迁移工具');
    }
    $requiredFiles = ['think', 'composer.json', 'composer.lock', 'config/version.php', 'public/index.php', 'public/router.php', 'app/service/ProgramUpdater.php',
        'app/service/ReleaseCatalog.php', 'app/service/Legacy43Addon.php', 'app/admin_views/drama_metadata.tpl', 'app/admin_views/drama_metadata.js',
        'vendor/autoload.php', 'vendor/composer/autoload_classmap.php', 'vendor/composer/autoload_static.php', ...$adminProgramFiles];
    if ($installing) {
        array_push($requiredFiles, 'public/theme-assets/install/css/install.css', 'view/install/index.tpl',
            'view/install/success.tpl', 'view/shared/extensions/tags.php');
    }
    array_push($requiredFiles, 'vendor/guzzlehttp/guzzle/src/Client.php', 'vendor/guzzlehttp/psr7/src/Uri.php',
        'vendor/guzzlehttp/promises/src/Promise.php', 'vendor/predis/predis/src/Client.php');
    if (!$partialVendor) {
        array_push($requiredFiles, 'vendor/overtrue/pinyin/src/Pinyin.php', 'vendor/overtrue/pinyin/data/chars.php',
            'vendor/overtrue/pinyin/data/surnames.php');
        for ($i = 0; $i < 10; ++$i) $requiredFiles[] = "vendor/overtrue/pinyin/data/words-$i.php";
    }
} else {
    $requiredFiles = ['view/mxone/common/head.tpl', 'view/mxone/index/index.tpl', 'view/mxone/vod/detail.tpl',
        'view/mxone/vod/play.tpl', 'public/theme-assets/mxone/css/system.css', 'public/theme-assets/mxone/js/app.js',
        'view/mxone/extensions/functions.php', 'public/theme-assets/shared/player/player.js',
        'public/theme-assets/shared/player/vendor/artplayer.js', 'public/theme-assets/shared/player/vendor/hls.min.js',
        'public/theme-assets/shared/player/vendor/artplayer-plugin-danmuku.js'];
}
foreach ($requiredFiles as $required) {
    if (!isset($files[$required])) throw new RuntimeException("构建 $mode 缺少文件：" . $required);
}
if ($updating) {
    // Ship only the explicitly selected backend files alongside the program.
    foreach (array_keys($files) as $path) {
        if (in_array($path, $adminProgramFiles, true)) continue;
        if (str_starts_with($path, 'view/') || (str_starts_with($path, 'public/') && !in_array($path, ['public/index.php', 'public/router.php'], true))
            || (str_starts_with($path, 'config/') && $path !== 'config/version.php')
            || preg_match('~\.(?:tpl|html?|css|js|map|json|ya?ml|ini|env|png|jpe?g|gif|svg|webp|woff2?|ttf|eot|ico)$~i', $path)
                && !str_starts_with($path, 'vendor/') && !in_array($path, ['composer.json', 'app/admin_views/drama_metadata.tpl', 'app/admin_views/drama_metadata.js'], true)) {
            throw new RuntimeException('更新包含模板、样式或网站配置：' . $path);
        }
    }
}
$zip = new ZipArchive();
if ($zip->open($target, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) throw new RuntimeException('无法创建更新包');
if ($installing) {
    $zip->addEmptyDir('runtime');
    $zip->addEmptyDir('public/uploads');
}
foreach ($files as $relative => $_) {
    $added = isset($contents[$relative]) ? $zip->addFromString($relative, $contents[$relative]) : $zip->addFile($sources[$relative], $relative);
    if (!$added || !$zip->setCompressionName($relative, ZipArchive::CM_DEFLATE, 9)) throw new RuntimeException('无法加入文件：' . $relative);
}
// Optional packages overlay a site without overwriting its installation manifest.
if ($program) {
    $manifest = ['format' => 1, 'version' => $release['version'], 'files' => $files];
    if ($updating) $manifest['package_type'] = 'full-update';
    $zip->addFromString('manifest.json', json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
}
if (!$zip->close()) throw new RuntimeException('无法完成更新包');
file_put_contents($target . '.sha256', hash_file('sha256', $target) . '  ' . basename($target) . "\n", LOCK_EX);
echo sprintf("[OK] %s: %d files, %d bytes\n", $target, count($files), filesize($target));
