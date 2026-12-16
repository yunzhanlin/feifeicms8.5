<?php
declare(strict_types=1);

namespace app\middleware;

use Closure;
use think\Request;
use think\Response;
use think\response\Redirect;

final class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        /** @var Response $response */
        $response = $next($request);
        // SessionInit attaches cookies even on the first visit, before a login.
        if ($request instanceof \app\Request && $request->hasSession()) {
            $response->header(['Cache-Control' => 'private, no-store']);
        }
        // Apply the same navigation rules to login, guards, installer and page controllers.
        if ($response instanceof Redirect && (str_contains(strtolower((string) $request->header('accept')), 'text/html')
            || $request->header('sec-fetch-mode') === 'navigate')) {
            $target = (string) $response->getHeader('Location');
            if (str_starts_with($target, '/') && !str_starts_with($target, '//')) {
                $read = in_array($request->method(true), ['GET', 'HEAD'], true);
                if ($response->getCode() === 302) $response->code($read ? 307 : 303);
                elseif ($response->getCode() === 301 && $read) $response->code(308);
            }
        }
        $frameOrigin = (string) $request->middleware('feifei_frame_origin', '');
        if (!preg_match('~^https?://(?:[a-z0-9.-]+|\[[a-f0-9:]+\])(?::[0-9]{1,5})?$~D', $frameOrigin)) $frameOrigin = '';
        $legacyScriptHash = (string) $request->middleware('legacy_upgrade_script_hash', '');
        $allowedScript = preg_match('~^[A-Za-z0-9+/]{43}=$~D', $legacyScriptHash) ? " 'sha256-$legacyScriptHash'" : '';
        return $response->header([
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'SAMEORIGIN',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            'Permissions-Policy' => 'camera=(), microphone=(), geolocation=()',
            'Content-Security-Policy' => "default-src 'self'; img-src 'self' data: https: http:; media-src 'self' https: http: blob:; connect-src 'self' https: http:; worker-src 'self' blob:; font-src 'self' data:; style-src 'self' 'unsafe-inline'; script-src 'self'" . $allowedScript . "; frame-src 'self'" . ($frameOrigin === '' ? '' : ' ' . $frameOrigin) . "; frame-ancestors 'self'; base-uri 'self'; form-action 'self'",
        ]);
    }
}
