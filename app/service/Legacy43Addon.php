<?php
declare(strict_types=1);

namespace app\service;

use Composer\Autoload\ClassLoader;

final class Legacy43Addon
{
    private const CLASSES = [
        \app\plugin\Legacy43\Legacy43Migrator::class => 'app/plugin/Legacy43/Legacy43Migrator.php',
        \app\plugin\Legacy43\Legacy43Source::class => 'app/plugin/Legacy43/Legacy43Source.php',
        \app\command\Legacy43Upgrade::class => 'app/command/Legacy43Upgrade.php',
        \app\controller\admin\LegacyUpgrade::class => 'app/controller/admin/LegacyUpgrade.php',
    ];

    public const FILES = [
        'app/plugin/Legacy43/manifest.php',
        ...self::CLASSES,
        'view/admin/tools/legacy_upgrade.tpl',
    ];

    public static function installed(): bool
    {
        foreach (self::FILES as $path) {
            if (!is_file(dirname(__DIR__, 2) . '/' . $path)) return false;
        }
        return true;
    }

    /** Support extraction after an authoritative Composer build, without running Composer on site. */
    public static function register(): void
    {
        if (!self::installed()) return;
        $root = dirname(__DIR__, 2) . '/';
        $loader = ClassLoader::getRegisteredLoaders()[realpath($root . 'vendor')] ?? null;
        $loader?->addClassMap(array_map(static fn (string $path): string => $root . $path, self::CLASSES));
    }
}
