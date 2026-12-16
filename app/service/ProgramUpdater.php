<?php
declare(strict_types=1);

namespace app\service;

use GuzzleHttp\Client;
use think\facade\Db;

/** Performs one administrator-approved update in a CLI or finished FPM request. */
final class ProgramUpdater
{
    private const MAX_ARCHIVE = 100_000_000;
    private const MAX_UNPACKED = 300_000_000;
    /** @var array{self,string}|null */
    private static ?array $deferred = null;
    private ?string $runningJobId = null;

    public static function supportsWebWorker(): bool
    {
        return PHP_SAPI === 'fpm-fcgi' && function_exists('fastcgi_finish_request')
            && function_exists('ignore_user_abort') && function_exists('set_time_limit');
    }

    /** The entrypoint runs this only after response/session handling and lease release. */
    public function defer(string $id): void
    {
        if (!self::supportsWebWorker()) throw new \RuntimeException('服务器无法启动 CLI，也不支持 PHP-FPM 后台更新；请使用服务器计划任务或手动升级');
        if (!preg_match('/^[a-f0-9]{24}$/D', $id) || self::$deferred !== null) throw new \RuntimeException('后台更新任务无效或已启动');
        ignore_user_abort(true);
        if (!set_time_limit(0)) throw new \RuntimeException('无法调整后台更新执行时限，请使用服务器计划任务或手动升级');
        self::$deferred = [$this, $id];
    }

    /** No shell execution, public worker endpoint or database credentials in a URL. */
    public static function runDeferred(): void
    {
        if (self::$deferred === null) return;
        [$updater, $id] = self::$deferred;
        self::$deferred = null;
        // ThinkPHP Response::send() may already have finished this request.
        // A second call returns false in that case, not an update failure.
        fastcgi_finish_request();
        register_shutdown_function(static function () use ($updater, $id): void {
            // A fatal error may bypass run()'s catch/finally. Keep maintenance
            // intact, but do not leave the browser polling "running" forever.
            if ($updater->runningJobId !== $id) return;
            try {
                $job = $updater->state();
                if (($job['id'] ?? '') === $id && ($job['status'] ?? '') === 'running') {
                    $job['status'] = 'failed';
                    $updater->progress($job, 'PHP 后台更新意外结束，请检查服务器日志及 runtime/updates 中的备份');
                }
            } catch (\Throwable) { /* preserve the original fatal error */ }
        });
        try { $updater->run($id); }
        catch (\Throwable $error) {
            try { trace('后台更新失败：' . mb_substr($error->getMessage(), 0, 300), 'error'); }
            catch (\Throwable) { /* run() already records the failure */ }
        }
    }

    public function directory(): string
    {
        $path = runtime_path() . 'updates';
        if (!is_dir($path) && !mkdir($path, 0700, true) && !is_dir($path)) throw new \RuntimeException('无法创建更新工作目录');
        return $path;
    }

    public function state(): ?array
    {
        $path = $this->directory() . '/job.json';
        if (!is_file($path)) return null;
        $value = json_decode((string) file_get_contents($path), true);
        return is_array($value) ? $value : null;
    }

    /** @param array{tag:string,version:string,title:string,url:string,available:bool} $release */
    public function queue(array $release): array
    {
        if (!$release['available'] || version_compare($release['version'], (string) config('feifei.version_id'), '<=')) throw new \RuntimeException('没有可安装的新版本');
        ReleaseCatalog::assetUrl($release['tag'], ReleaseCatalog::PACKAGE);
        foreach (['', 'app', 'config', 'database/migrations', 'route', 'view', 'vendor', 'public'] as $directory) {
            $path = root_path() . $directory;
            if (is_dir($path) && !is_writable($path)) throw new \RuntimeException('自动更新需要站点 PHP 用户可写程序目录：' . ($directory ?: '.'));
        }
        $lock = fopen($this->directory() . '/update.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) throw new \RuntimeException('另一项更新正在排队或执行');
        try {
            $previous = $this->state();
            if (in_array((string) ($previous['status'] ?? ''), ['queued', 'running'], true)) throw new \RuntimeException('已有更新任务正在运行');
            $job = ['id' => bin2hex(random_bytes(12)), 'tag' => $release['tag'], 'version' => $release['version'],
                'title' => $release['title'], 'status' => 'queued', 'message' => '等待安装', 'updated_at' => gmdate('c')];
            $this->save($job);
            return $job;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public function failQueued(string $id, string $reason): void
    {
        $lock = fopen($this->directory() . '/update.lock', 'c');
        if ($lock === false) return;
        try {
            // A worker that already acquired the execution lock owns the state.
            // A late launcher error must not overwrite its running progress.
            if (!flock($lock, LOCK_EX | LOCK_NB)) return;
            $job = $this->state();
            if ($job === null || ($job['id'] ?? '') !== $id || ($job['status'] ?? '') !== 'queued') return;
            $job['status'] = 'failed';
            $this->progress($job, $reason);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public function run(string $id): void
    {
        $dir = $this->directory();
        $lock = fopen($dir . '/update.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) throw new \RuntimeException('另一项更新正在执行');
        try {
            $job = $this->state();
            if ($job === null || $job['id'] !== $id || $job['status'] !== 'queued') throw new \RuntimeException('更新任务不存在或已执行');
            $this->runningJobId = $id;
            $job['status'] = 'running';
            $work = $dir . '/' . $id;
            if (!mkdir($work, 0700) && !is_dir($work)) throw new \RuntimeException('无法创建更新暂存目录');
            $this->progress($job, '正在下载 GitHub Release 安装包');
            $archive = $work . '/package.zip';
            $client = new Client(['connect_timeout' => 5, 'timeout' => 180, 'http_errors' => true]);
            $client->get(ReleaseCatalog::assetUrl($job['tag'], ReleaseCatalog::PACKAGE), [
                'sink' => $archive, 'decode_content' => false,
                'progress' => self::downloadLimit(self::MAX_ARCHIVE),
            ]);
            if (!is_file($archive) || filesize($archive) < 100 || filesize($archive) > self::MAX_ARCHIVE) throw new \RuntimeException('更新包大小无效');
            $checksum = (string) $client->get(ReleaseCatalog::assetUrl($job['tag'], ReleaseCatalog::PACKAGE . '.sha256'), [
                'progress' => self::downloadLimit(4096), 'decode_content' => false,
            ])->getBody();
            if (!preg_match('/^([a-f0-9]{64})\s+feifeicms-update\.zip\s*$/i', trim($checksum), $m)
                || !hash_equals(strtolower($m[1]), hash_file('sha256', $archive))) throw new \RuntimeException('更新包 SHA-256 校验失败');
            $this->progress($job, '正在检查版本和文件清单');
            $stage = $work . '/stage';
            mkdir($stage, 0700);
            $manifest = $this->unpack($archive, $stage, $job['version']);
            $this->progress($job, '正在备份程序和数据库');
            $backup = $work . '/backup';
            mkdir($backup, 0700);
            $lease = UpdateMaintenance::begin(root_path(), $id);
            $consistent = true;
            try {
                $this->backupDatabase($backup . '/database.sql');
                $this->install($stage, $backup, array_keys($manifest['files']), $job, $consistent);
            } finally {
                UpdateMaintenance::finish(root_path(), $lease, $consistent);
            }
            $job['status'] = 'succeeded';
            $this->progress($job, '程序已更新到 ' . $job['version'] . '，请重新登录后台');
        } catch (\Throwable $e) {
            if (isset($job) && is_array($job)) {
                $job['status'] = 'failed';
                $this->progress($job, mb_substr($e->getMessage(), 0, 300));
            }
            throw $e;
        } finally {
            $this->runningJobId = null;
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private static function downloadLimit(int $limit): \Closure
    {
        return static function (float $total, float $received) use ($limit): void {
            if ($total > $limit || $received > $limit) throw new \RuntimeException('更新附件超过大小限制');
        };
    }

    /** @return array{format:int,version:string,files:array<string,string>} */
    public function unpack(string $archive, string $stage, string $expectedVersion): array
    {
        $zip = new \ZipArchive();
        if ($zip->open($archive) !== true) throw new \RuntimeException('更新包不是有效 ZIP');
        try {
            $manifestInfo = $zip->statName('manifest.json');
            if (!$manifestInfo || $manifestInfo['size'] > 8 * 1024 * 1024 || $zip->numFiles > 20_001) {
                throw new \RuntimeException('更新包清单缺失或过大');
            }
            $raw = $zip->getFromName('manifest.json');
            $manifest = is_string($raw) ? json_decode($raw, true) : null;
            if (!is_array($manifest) || ($manifest['format'] ?? null) !== 1 || ($manifest['version'] ?? null) !== $expectedVersion || !is_array($manifest['files'] ?? null)) throw new \RuntimeException('更新包清单或版本不匹配');
            $files = $manifest['files'];
            if (count($files) < 10 || count($files) > 20_000 || !isset($files['config/version.php'], $files['vendor/autoload.php'], $files['app/service/ProgramUpdater.php'])) throw new \RuntimeException('更新包缺少核心文件');
            $total = 0;
            $seenManifest = false;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                $name = (string) ($stat['name'] ?? '');
                if ($name === 'manifest.json') {
                    if ($seenManifest) throw new \RuntimeException('更新包清单重复');
                    $seenManifest = true;
                    continue;
                }
                if (!isset($files[$name]) || !$this->allowed($name) || !preg_match('/^[a-f0-9]{64}$/', (string) $files[$name])) throw new \RuntimeException('更新包含非法文件：' . $name);
                $total += (int) ($stat['size'] ?? 0);
                if ($total > self::MAX_UNPACKED) throw new \RuntimeException('更新包解压后过大');
                $opsys = $attributes = 0;
                $zip->getExternalAttributesIndex($i, $opsys, $attributes);
                if ((($attributes >> 16) & 0170000) === 0120000) throw new \RuntimeException('更新包不能包含软链接');
                $target = $stage . '/' . $name;
                if (!is_dir(dirname($target))) mkdir(dirname($target), 0700, true);
                $source = $zip->getStream($name);
                if ($source === false) throw new \RuntimeException('无法读取更新文件：' . $name);
                $output = null;
                try {
                    $output = @fopen($target, 'xb');
                    if (!$output || stream_copy_to_stream($source, $output, $stat['size'] + 1) !== $stat['size'] || !fflush($output)) {
                        throw new \RuntimeException('更新暂存文件写入失败：' . $name);
                    }
                } finally {
                    fclose($source);
                    if (is_resource($output)) fclose($output);
                }
                if (!hash_equals((string) $files[$name], hash_file('sha256', $target))) throw new \RuntimeException('更新文件校验失败：' . $name);
                unset($files[$name]);
            }
            if ($files !== []) throw new \RuntimeException('更新包缺少清单中的文件');
            $identity = require $stage . '/config/version.php';
            if (($identity['version'] ?? null) !== $expectedVersion) throw new \RuntimeException('版本文件与发布版本不一致');
            return $manifest;
        } finally { $zip->close(); }
    }

    private function allowed(string $path): bool
    {
        if ($path === '' || str_contains($path, '\\') || str_contains($path, "\0") || str_starts_with($path, '/') || preg_match('~(^|/)\.\.?(/|$)~', $path)) return false;
        if (str_starts_with($path, 'public/theme-assets/')) {
            $parts = explode('/', substr($path, strlen('public/theme-assets/')), 2);
            return count($parts) === 2 && preg_match('/^[A-Za-z0-9_-]+$/D', $parts[0]) === 1 && ThemeAssets::isAllowedPath($parts[1]);
        }
        if (in_array($path, ['think','.htaccess','composer.json','composer.lock','public/index.php','public/install.php','public/router.php','public/.htaccess','public/favicon.ico','public/robots.txt'], true)) return true;
        foreach (['app/','config/','database/migrations/','extend/','route/','view/','vendor/','public/static/','public/legacy/','public/mxstatic/','public/player/'] as $prefix) if (str_starts_with($path, $prefix)) return true;
        return false;
    }

    /** @param list<string> $files */
    private function install(string $stage, string $backup, array $files, array &$job, bool &$consistent = true): void
    {
        $root = rtrim(root_path(), '/');
        $planned = $changed = [];
        $migrationStarted = false;
        try {
            foreach ($files as $relative) {
                $target = $root . '/' . $relative;
                for ($parent = dirname($target); str_starts_with($parent, $root . '/'); $parent = dirname($parent)) {
                    if (is_link($parent)) throw new \RuntimeException('目标目录包含软链接：' . $relative);
                }
                if (is_link($target)) throw new \RuntimeException('目标文件是软链接：' . $relative);
                if (file_exists($target) && !is_file($target)) throw new \RuntimeException('更新目标不是普通文件：' . $relative);
                $mode = null;
                if (is_file($target)) {
                    $mode = fileperms($target) & 0777;
                    $save = $backup . '/' . $relative;
                    if (!is_dir(dirname($save))) mkdir(dirname($save), 0700, true);
                    if (!copy($target, $save)) throw new \RuntimeException('程序备份失败：' . $relative);
                }
                // Replacement uses a same-directory rename. Check each actual parent before changing any file.
                $parent = dirname($target);
                while ($parent !== $root && !is_dir($parent)) {
                    if (file_exists($parent)) throw new \RuntimeException('更新路径存在同名文件：' . $relative);
                    $parent = dirname($parent);
                }
                if (!is_writable($parent)) {
                    throw new \RuntimeException('更新已停止，PHP 用户无法写入目录：' . ($parent === $root ? '.' : substr($parent, strlen($root) + 1)));
                }
                $planned[$relative] = $mode;
            }
            $this->progress($job, '正在安装程序文件');
            foreach ($planned as $relative => $mode) {
                $target = $root . '/' . $relative;
                if (!is_dir(dirname($target))) mkdir(dirname($target), 0755, true);
                $this->replaceFile($stage . '/' . $relative, $target, is_executable($target) || $relative === 'think' ? 0755 : 0644);
                $changed[$relative] = $mode;
            }
            $this->progress($job, '正在升级数据库结构');
            $current = (int) Db::table('ffx_schema_versions')->max('version');
            $schemaLock = (int) (Db::query("SELECT GET_LOCK('feifeicms_schema_upgrade', 0) AS acquired")[0]['acquired'] ?? 0) === 1;
            if (!$schemaLock) throw new \RuntimeException('另一项数据库升级正在执行');
            try {
                foreach (glob($root . '/database/migrations/[0-9][0-9][0-9]_*.sql') ?: [] as $migration) {
                    if (!preg_match('~/(\d{3})_~', $migration, $m) || (int) $m[1] <= $current) continue;
                    $migrationStarted = true;
                    $apply = function () use ($migration): void {
                        foreach ((new SqlStatementStream())->fromFile($migration) as $sql) {
                            if (preg_match('/^UPDATE\s+`?ffx_media`?\b/i', $sql)) (new SearchConsistency())->requireRebuild();
                            Db::execute($sql);
                        }
                    };
                    $connection = Db::connect();
                    if ($connection instanceof \app\db\Mysql) $connection->withoutSearchJournal($apply);
                    else $apply();
                    $recorded = (int) Db::table('ffx_schema_versions')->where('version', (int) $m[1])->count();
                    if ($recorded !== 1) throw new \RuntimeException('迁移未记录版本：' . basename($migration));
                    $current = (int) $m[1];
                }
            } finally {
                Db::query("SELECT RELEASE_LOCK('feifeicms_schema_upgrade')");
            }
            RetiredStaticFiles::retire($root);
            if (!(new WebInstaller(new PasswordHasher(), new SqlStatementStream()))->removeInstallerEntry()) {
                trace('安装入口未能自动删除，安装锁仍有效，请检查 public/install.php 权限', 'warning');
            }
            if (function_exists('opcache_reset')) opcache_reset();
            clearstatcache(true);
            (new ResilientCache())->clear();
            app(SiteSettings::class)->forget();
        } catch (\Throwable $e) {
            $consistent = !$migrationStarted;
            // MySQL DDL implicitly commits. Once any migration has begun, a
            // file-only rollback would leave old PHP against a newer schema.
            if (!$migrationStarted) {
                $failed = [];
                foreach (array_reverse($changed, true) as $relative => $mode) {
                    $target = $root . '/' . $relative;
                    try {
                        if ($mode !== null) $this->replaceFile($backup . '/' . $relative, $target, $mode);
                        elseif (is_file($target) && !unlink($target)) $failed[] = $relative;
                    } catch (\Throwable) {
                        $failed[] = $relative;
                    }
                }
                if ($failed !== []) {
                    $consistent = false;
                    throw new \RuntimeException('回滚未完成，已保留维护状态，请检查 ' . $failed[0] . '。更新失败原因：' . $e->getMessage(), 0, $e);
                }
            }
            if (function_exists('opcache_reset')) opcache_reset();
            if ($migrationStarted) throw new \RuntimeException('数据库迁移失败，程序文件已保留；请查看更新备份并修复迁移：' . $e->getMessage(), 0, $e);
            throw $e;
        }
    }

    private function replaceFile(string $source, string $target, int $mode): void
    {
        $temporary = $target . '.feifei-update-' . bin2hex(random_bytes(12));
        try {
            if (!copy($source, $temporary) || !chmod($temporary, $mode) || !rename($temporary, $target)) {
                throw new \RuntimeException('无法替换程序文件：' . basename($target));
            }
        } finally {
            if (is_file($temporary)) @unlink($temporary);
        }
    }

    private function backupDatabase(string $path): void
    {
        // ThinkPHP opens PDO lazily; getPdo() is false before the first query.
        $tables = Db::query("SELECT table_name FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name LIKE 'ffx\\_%' AND table_type='BASE TABLE' ORDER BY table_name");
        $pdo = Db::connect()->getPdo();
        if (!$pdo instanceof \PDO) throw new \RuntimeException('无法连接数据库进行备份');
        $out = fopen($path, 'xb');
        if ($out === false) throw new \RuntimeException('无法建立数据库备份');
        $complete = false;
        try {
            if (!chmod($path, 0600)) throw new \RuntimeException('无法保护数据库备份');
            $names = array_map(static fn (array $row): string => (string) ($row['table_name'] ?? $row['TABLE_NAME'] ?? ''), $tables);
            (new MySqlBackup())->dump($pdo, $out, $names);
            if (!fflush($out)) throw new \RuntimeException('数据库备份未完整写入');
            $complete = true;
        } finally {
            fclose($out);
            if (!$complete && is_file($path)) @unlink($path);
        }
    }

    private function progress(array &$job, string $message): void
    {
        $job['message'] = $message;
        $job['updated_at'] = gmdate('c');
        $this->save($job);
    }

    private function save(array $job): void
    {
        $path = $this->directory() . '/job.json';
        $temporary = $path . '.' . bin2hex(random_bytes(8)) . '.tmp';
        try {
            if (file_put_contents($temporary, json_encode($job, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), LOCK_EX) === false || !rename($temporary, $path)) throw new \RuntimeException('无法保存更新任务状态');
        } finally {
            if (is_file($temporary)) @unlink($temporary);
        }
        chmod($path, 0600);
    }
}
