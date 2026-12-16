<?php
declare(strict_types=1);

namespace app\controller\admin;

use app\BaseController;
use app\service\AdminAuthenticator;
use app\service\CsrfToken;
use app\service\SiteSettings;
use app\service\RequestRateLimiter;
use think\facade\Session;
use think\Response;

final class Login extends BaseController
{
    public function __construct(
        \think\App $app,
        private readonly AdminAuthenticator $authenticator,
        private readonly CsrfToken $csrf,
        private readonly SiteSettings $settings,
        private readonly RequestRateLimiter $limiter,
    ) {
        parent::__construct($app);
    }

    public function index(): Response
    {
        if (\app\service\AdminSession::id() > 0) {
            return redirect('/admin');
        }
        return $this->form('');
    }

    public function submit(): Response
    {
        if (!$this->csrf->verify($this->request->post('_token'))) {
            return $this->form('请求已过期，请重新提交。', 419);
        }

        $ip = (string) $this->request->ip();
        $rateKey = 'rate:admin-login:' . hash('sha256', $ip);
        $attempts = $this->limiter->attempts($rateKey);
        if ($attempts >= 8) {
            return $this->form('尝试次数过多，请 15 分钟后再试。', 429);
        }

        $username = trim((string) $this->request->post('username', ''));
        $password = (string) $this->request->post('password', '');
        $admin = mb_strlen($username) <= 80 ? $this->authenticator->attempt($username, $password, $ip) : null;
        if ($admin === null) {
            $this->limiter->hit($rateKey, 900);
            return $this->form('用户名或密码不正确。', 422);
        }

        \app\service\AdminSession::establish($admin->getData());
        Session::set('update_notice_pending', true);
        Session::set('adminFeedback', '登录成功');
        $this->limiter->clear($rateKey);
        if ($this->request->isAjax()) return json(['ok' => true]);
        return redirect('/admin');
    }

    public function logout(): Response
    {
        if (!$this->csrf->verify($this->request->post('_token'))) {
            return response('请求已过期', 419);
        }
        Session::destroy();
        return redirect('/admin.php');
    }

    private function form(string $error, int $code = 200): Response
    {
        if ($this->request->isAjax() && $code >= 400) {
            return json(['ok' => false, 'message' => $error, 'csrf' => $this->csrf->get()], $code);
        }
        return view('/admin/login', [
            'csrf' => $this->csrf->get(), 'error' => $error,
            'adminFeedback' => Session::pull('adminFeedback', ''),
            'siteName' => $this->settings->string('admin.base.site_name', (string) config('feifei.site_name')),
        ], $code)->header(['Cache-Control' => 'no-store']);
    }
}
