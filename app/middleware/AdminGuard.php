<?php
declare(strict_types=1);

namespace app\middleware;

use Closure;
use think\Request;
use think\Response;
use think\facade\Session;
use think\response\Redirect;
use think\response\View;

final class AdminGuard
{
    public function __construct(private readonly \app\service\AdminAuthorization $authorization) {}

    public function handle(Request $request, Closure $next): Response
    {
        $adminId = \app\service\AdminSession::id();
        if ($adminId < 1) {
            if ($request->isPost()) {
                if ($request->isAjax() || $request->isJson()) return json(['ok' => false, 'message' => '登录已过期，请重新登录'], 401);
                return redirect('/admin.php', 303)->with('adminFeedback', '登录已过期，请重新登录');
            }
            return redirect('/admin.php');
        }
        if (!$this->authorization->allows($adminId, $request->controller())) {
            $response = response('没有权限执行此操作，请联系超级管理员分配角色', 403);
        } else {
            $response = $next($request);
        }
        if (!$request->isPost()) {
            if ($response instanceof View) $response->assign('adminFeedback', Session::pull('adminFeedback', ''));
            return $response;
        }
        if ($response instanceof Redirect) {
            // A browser must load the target with GET, without replaying the form.
            if ($response->getCode() === 302 && !$request->isAjax() && !$request->isJson()
                && str_contains((string) $request->header('accept'), 'text/html')) {
                $response->code(303);
            }
            parse_str((string) parse_url((string) $response->getHeader('Location'), PHP_URL_QUERY), $params);
            $error = $request->middleware('submissionError', '') ?: ($params['error'] ?? '');
            $message = $error === '1' ? ($params['message'] ?? '') : $error;
            return $response->with('adminFeedback', $error ? '提交失败：' . $message : '提交成功');
        }
        if ($response instanceof View) {
            $error = $response->getVars('error') ?: $response->getVars('previewError');
            $failed = $response->getCode() >= 400 || $error;
            return $response->assign('adminFeedback', $failed ? '提交失败：' . ($error ?: '请检查填写内容') : '提交成功');
        }
        if ($response->getCode() >= 400 && !$request->isAjax() && !$request->isJson()
            && str_contains((string) $request->header('accept'), 'text/html')) {
            $message = trim(strip_tags($response->getContent()));
            if ($response->getCode() >= 500 || mb_strlen($message) > 240) $message = '请刷新页面后重试';
            $safe = htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $html = '<!doctype html><html lang="zh-CN"><meta charset="utf-8"><title>提交失败</title>'
                . '<dialog open role="alert"><h2>提交失败</h2><p>' . $safe . '</p><a href="/admin">返回后台</a></dialog></html>';
            return response($html, $response->getCode(), ['Content-Type' => 'text/html; charset=utf-8']);
        }
        return $response;
    }
}
