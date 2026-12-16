<?php
declare(strict_types=1);

namespace app\controller;

use app\BaseController;
use app\service\CsrfToken;
use app\service\InstallationException;
use app\service\WebInstaller;
use think\Response;
use Throwable;

final class Install extends BaseController
{
    public function __construct(\think\App $app, private readonly WebInstaller $installer, private readonly CsrfToken $csrf)
    {
        parent::__construct($app);
    }

    public function index(): Response
    {
        if ($this->installer->isInstalled()) return $this->installedResponse();
        return $this->form([], '', 200);
    }

    public function submit(): Response
    {
        if ($this->installer->isInstalled()) return $this->installedResponse();
        $values = array_merge($this->defaults(), $this->request->post());
        if (!$this->csrf->verify((string) ($values['_token'] ?? ''))) {
            return $this->form($values, '请求已过期，请刷新安装页后重试。', 419);
        }
        try {
            $result = $this->installer->install($values);
            return view('/install/success', [
                'result' => $result,
                'themeDownload' => $this->themeDownload(),
                'version' => (string) config('feifei.version'),
            ]);
        } catch (InstallationException $exception) {
            return $this->form($values, $exception->getMessage(), 422);
        } catch (Throwable $exception) {
            $reference = bin2hex(random_bytes(6));
            \think\facade\Log::error('安装异常 ' . $reference, [
                'type' => $exception::class, 'code' => $exception->getCode(),
                'source' => basename($exception->getFile()) . ':' . $exception->getLine(),
            ]);
            return $this->form($values, '安装出现异常，请检查数据库及目录权限，并查看服务器日志。参考编号 ' . $reference, 500);
        }
    }

    /** @param array<string, mixed> $values */
    private function form(array $values, string $error, int $status): Response
    {
        unset($values['db_pass'], $values['admin_password'], $values['admin_password_confirm'], $values['redis_password'], $values['meilisearch_key']);
        return view('/install/index', [
            'checks' => $this->installer->environmentChecks(),
            'ready' => $this->installer->environmentReady(),
            'csrf' => $this->csrf->get(),
            'error' => $error,
            'values' => array_merge($this->defaults(), $values),
            'version' => (string) config('feifei.version'),
        ], $status);
    }

    /** @return array<string, string> */
    private function defaults(): array
    {
        return [
            'site_name' => '飞飞影视', 'app_url' => $this->request->host() !== '' ? $this->request->domain() : '',
            'db_host' => '127.0.0.1', 'db_port' => '3306', 'db_name' => 'feifeicms', 'db_user' => 'feifeicms',
            'cache_driver' => 'file', 'redis_host' => '', 'redis_port' => '6379', 'redis_db' => '0',
            'search_driver' => 'mysql', 'meilisearch_host' => '', 'admin_username' => 'admin', 'admin_email' => '',
        ];
    }

    private function themeDownload(): string
    {
        return ff_theme_registry()->options() ? '' : \app\service\ReleaseCatalog::assetUrl(
            'v' . config('feifei.version_id'), 'feifeicms-mxone.zip'
        );
    }

    private function installedResponse(): Response
    {
        $removed = $this->installer->removeInstallerEntry();
        return view('/install/installed', ['version' => (string) config('feifei.version'), 'installerRemoved' => $removed, 'themeDownload' => $this->themeDownload()], 403);
    }
}
