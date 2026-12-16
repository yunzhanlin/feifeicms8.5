<?php
declare(strict_types=1);

namespace app\controller\admin;

use app\BaseController;
use app\service\AuditLogger;
use app\service\CsrfToken;
use app\service\LegacyRewriteRules;
use app\service\SiteSettings;
use app\service\SmtpMailer;
use app\service\ThemeRegistry;
use think\exception\HttpException;
use think\facade\Db;
use think\Response;

final class Settings extends BaseController
{
    public function __construct(
        \think\App $app,
        private readonly CsrfToken $csrf,
        private readonly AuditLogger $audit,
        private readonly LegacyRewriteRules $rewriteRules,
        private readonly ThemeRegistry $themes,
        private readonly SiteSettings $siteSettings,
        private readonly SmtpMailer $mailer,
    )
    {
        parent::__construct($app);
    }

    public function index(string $section): Response
    {
        $definition = $this->runtimeDefinition($section);
        $values = [];
        foreach ($definition['groups'] as $fields) {
            foreach ($fields as $key => $field) {
                $stored = Db::table('ffx_site_settings')->where('setting_key', 'admin.' . $section . '.' . $key)->value('setting_value');
                if ($section === 'rewrite' && $key === 'url_html_suffix' && $stored === null) {
                    $stored = Db::table('ffx_site_settings')->where('setting_key', 'admin.rewrite.html_suffix')->value('setting_value');
                }
                $decoded = is_string($stored) ? json_decode($stored, true) : $stored;
                $value = is_scalar($decoded) ? (string) $decoded : (string) $field['default'];
                // An empty search endpoint means "use the .env/config value";
                // show that effective value in the panel instead of presenting
                // a blank field that later becomes an invalid SDK URI.
                if ($section === 'cache' && $key === 'search_host' && trim($value) === '') {
                    $value = (string) $field['default'];
                }
                if ($section === 'base' && $key === 'usage_reporting' && !\app\service\UsageReporting::enabled()) $value = '0';
                if ($section === 'rewrite' && $key === 'url_html_suffix' && $value !== '' && !str_starts_with($value, '.')) $value = '.' . $value;
                $values[$key] = !empty($field['secret']) && $value !== '' ? '••••••••' : $value;
            }
        }
        return $this->render($section, $definition, $values);
    }

    public function previewRewrite(): Response
    {
        $this->csrf->requirePost($this->request);
        $definition = $this->runtimeDefinition('rewrite');
        $values = [];
        foreach ($definition['groups'] as $fields) foreach ($fields as $key => $field) {
            $values[$key] = mb_substr(trim((string) $this->request->post($key, $field['default'])), 0, $key === 'rewrite_route' ? 20000 : 2000);
        }
        $test = ['action' => trim((string) $this->request->post('test_action', '')), 'path' => trim((string) $this->request->post('test_path', '')), 'rewrite' => '', 'resolve' => ''];
        try {
            $preview = $this->rewriteRules->preview($values['rewrite_route'] ?? '');
            if ($test['action'] !== '') $test['rewrite'] = $this->rewriteRules->rewrite($test['action'], $values['rewrite_route'] ?? '') ?? '未匹配';
            if ($test['path'] !== '') $test['resolve'] = $this->rewriteRules->resolve($test['path'], $values['rewrite_route'] ?? '') ?? '未匹配';
            return $this->render('rewrite', $definition, $values, $preview, $test);
        } catch (\InvalidArgumentException $exception) {
            return $this->render('rewrite', $definition, $values, [], $test, $exception->getMessage());
        }
    }

    /** @param array<string,mixed> $definition @param array<string,string> $values @param list<array<string,mixed>> $rewritePreview @param array<string,string> $rewriteTest */
    private function render(string $section, array $definition, array $values, array $rewritePreview = [], array $rewriteTest = [], string $previewError = ''): Response
    {
        $settingGroups = [];
        foreach ($definition['groups'] as $label => $fields) {
            $settingGroups[] = ['id' => 'settings-group-' . (count($settingGroups) + 1), 'label' => $label, 'fields' => $fields];
        }
        return view('/admin/settings/index', [
            'section' => $section, 'definition' => $definition, 'values' => $values,
            'settingGroups' => $settingGroups,
            'sections' => $this->sections(), 'csrf' => $this->csrf->get(),
            'saved' => (string) $this->request->get('saved', '') === '1',
            'tested' => (string) $this->request->get('tested', '') === '1',
            'error' => $previewError !== '' ? mb_substr($previewError, 0, 300) : mb_substr(trim((string) $this->request->get('error', '')), 0, 300),
            'rewritePreview' => $rewritePreview, 'rewriteTest' => $rewriteTest,
        ]);
    }

    public function update(string $section): Response
    {
        $this->csrf->requirePost($this->request);
        $definition = $this->runtimeDefinition($section);
        $compiledRewrite = null;
        $forceRouterOff = false;
        if ($section === 'cache') {
            try {
                $this->app->make(\app\service\RuntimeCacheSettings::class)->validate([
                    'driver' => trim((string) $this->request->post('driver', config('cache.default', 'file'))),
                    'prefix' => trim((string) $this->request->post('prefix', $definition['groups']['缓存驱动']['prefix']['default'])),
                    'ttl' => (string) max(0, (int) $this->request->post('ttl', 3600)),
                ]);
            } catch (\Throwable $exception) {
                return redirect('/admin/settings/cache?error=' . rawurlencode('缓存配置未保存：连接或读写校验失败，请检查 Redis 地址、端口、密码与缓存前缀。'));
            }
        }
        if ($section === 'rewrite') {
            $forceRouterOff = trim((string) $this->request->post('rewrite_route', '')) === '';
            try {
                $compiledRewrite = $this->rewriteRules->compiled(trim((string) $this->request->post('rewrite_route', '')));
            } catch (\InvalidArgumentException $exception) {
                return redirect('/admin/settings/rewrite?error=' . rawurlencode($exception->getMessage()));
            }
        }
        Db::transaction(function () use ($section, $definition, $compiledRewrite, $forceRouterOff): void {
            $before = [];
            $after = [];
            foreach ($definition['groups'] as $fields) {
                foreach ($fields as $key => $field) {
                    if ($field['type'] === 'readonly') continue;
                    if ($section === 'base' && $key === 'usage_reporting' && $this->request->post($key) === null) continue;
                    $settingKey = 'admin.' . $section . '.' . $key;
                    $stored = Db::table('ffx_site_settings')->where('setting_key', $settingKey)->value('setting_value');
                    $before[$key] = !empty($field['secret']) ? '[redacted]' : $stored;
                    $value = trim((string) $this->request->post($key, $field['default']));
                    if ($section === 'rewrite' && $key === 'url_router_on' && $forceRouterOff) $value = '0';
                    if (!empty($field['secret']) && ($value === '' || $value === '••••••••')) continue;
                    if ($field['type'] === 'boolean') {
                        $value = $value === '1' ? '1' : '0';
                    } elseif ($field['type'] === 'number') {
                        $value = (string) max(0, (int) $value);
                    } elseif (in_array($field['type'], ['select', 'radio'], true) && !array_key_exists($value, (array) ($field['options'] ?? []))) {
                        $value = (string) $field['default'];
                    } else {
                        $value = mb_substr($value, 0, $field['type'] === 'textarea' ? 20000 : 2000);
                    }
                    $after[$key] = !empty($field['secret']) ? '[updated]' : $value;
                    $payload = [
                        'setting_value' => json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                        'is_public' => !empty($field['public']) ? 1 : 0,
                        'updated_at' => gmdate('Y-m-d H:i:s'),
                    ];
                    Db::table('ffx_site_settings')->duplicate($payload)->insert(['setting_key' => $settingKey] + $payload);
                }
            }
            if ($section === 'rewrite' && is_array($compiledRewrite)) {
                foreach (['url_rewrite_rules' => $compiledRewrite['rewrite_rules'], 'url_route_rules' => $compiledRewrite['route_rules']] as $key => $value) {
                    $settingKey = 'admin.rewrite.' . $key;
                    $payload = [
                        'setting_value' => json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                        'is_public' => 0,
                        'updated_at' => gmdate('Y-m-d H:i:s'),
                    ];
                    Db::table('ffx_site_settings')->duplicate($payload)->insert(['setting_key' => $settingKey] + $payload);
                }
            }
            $this->audit->record('settings.update', 'settings', $section, $before, $after);
        });
        $this->siteSettings->forget();
        if ($section === 'cache') {
            $this->app->make(\app\service\RuntimeCacheSettings::class)->apply();
            // Expire settings in both stores, including a previously used target.
            $this->siteSettings->forget();
        }
        return redirect('/admin/settings/' . $section . '?saved=1');
    }

    public function testEmail(): Response
    {
        $this->csrf->requirePost($this->request);
        $recipient = trim((string) $this->request->post('recipient', ''));
        try {
            $this->mailer->sendTest($this->siteSettings->section('email'), $recipient);
        } catch (\Throwable $exception) {
            return redirect('/admin/settings/email?error=' . rawurlencode(mb_substr($exception->getMessage(), 0, 260)));
        }
        $this->audit->record('settings.email_test', 'settings', 'email', null, ['recipient' => $recipient]);
        return redirect('/admin/settings/email?tested=1');
    }

    private function definition(string $section): array
    {
        $sections = $this->sections();
        if (!isset($sections[$section])) {
            throw new HttpException(404, '配置分组不存在');
        }
        return $sections[$section];
    }

    private function runtimeDefinition(string $section): array
    {
        $definition = $this->definition($section);
        if ($section === 'collection') {
            $definition['groups']['TMDB'] = [
                'tmdb_api_key' => [
                    'label' => 'TMDB API 密钥或读取访问令牌', 'type' => 'password', 'default' => '',
                    'secret' => true, 'help' => '用于采集分集剧情、演员和角色。此密钥只发给 TMDB。',
                ],
            ];
        }
        if ($section === 'cache') {
            $prefix = (string) config('cache.stores.redis.prefix', '');
            if ($prefix !== '') $definition['groups']['缓存驱动']['prefix']['default'] = $prefix;
        }
        if ($section !== 'base') return $definition;
        $definition['groups']['安装统计'] = [
            'usage_reporting' => [
                'label' => '发送安装统计', 'type' => 'boolean', 'default' => '1',
                'help' => '默认开启统计',
            ],
        ];
        $options = $this->themes->options();
        if ($options === []) $options = ['mxone' => '未安装前台模板，请解压 feifeicms-mxone.zip 到程序根目录'];
        foreach (['default_theme', 'default_theme_m'] as $key) {
            $definition['groups']['基本配置'][$key]['options'] = $options;
        }
        return $definition;
    }

    private function sections(): array
    {
        $sections = config('admin_settings');
        return is_array($sections) ? $sections : [];
    }
}
