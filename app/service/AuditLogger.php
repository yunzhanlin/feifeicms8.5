<?php
declare(strict_types=1);

namespace app\service;

use think\facade\Db;
use think\facade\Session;

final class AuditLogger
{
    /** @param array<string, mixed>|null $before
     *  @param array<string, mixed>|null $after
     */
    public function record(string $action, string $targetType, int|string $targetId, ?array $before = null, ?array $after = null): void
    {
        Db::table('ffx_audit_logs')->insert([
            'admin_id' => (int) Session::get('admin_id', 0) ?: null,
            'action' => mb_substr($action, 0, 120),
            'target_type' => mb_substr($targetType, 0, 80),
            'target_id' => mb_substr((string) $targetId, 0, 120),
            'request_id' => bin2hex(random_bytes(12)),
            'ip_address' => request()->ip(),
            'before_data' => $before === null ? null : json_encode(self::redact($before), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'after_data' => $after === null ? null : json_encode(self::redact($after), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'result' => 'success',
            'created_at' => gmdate('Y-m-d H:i:s'),
        ]);
    }

    private static function sensitive(string $name): bool
    {
        $name = strtolower(str_replace('-', '_', $name));
        return (bool) preg_match('/password|passwd|secret|token|cookie|credential|app_?key|api_?key|auth_?key|authorization|(?:^|[_.])(?:pass|pwd|search_key|session_?id|private_key|access_key|meilisearch_key)$/', $name);
    }

    /** Keep the endpoint useful for diagnosis without storing signed URLs or credentials. */
    public static function safeText(string $text): string
    {
        return preg_replace_callback('~https?://[^\s<>"\x27]+~i', static function (array $match): string {
            $url = $match[0];
            $base = substr($url, 0, strcspn($url, '?#'));
            return preg_replace('~^(https?://)[^/]*@~i', '$1', $base) . ($url !== $base ? '?[redacted]' : '');
        }, $text) ?? '[redacted]';
    }

    public static function redact(array $data): array
    {
        $setting = $data['setting_key'] ?? null;
        foreach ($data as $key => $value) {
            if ((is_string($key) && self::sensitive($key))
                || ($key === 'setting_value' && is_string($setting) && self::sensitive($setting))) {
                $data[$key] = '[redacted]';
            } elseif (is_array($value)) {
                $data[$key] = self::redact($value);
            } elseif (is_string($value)) {
                if (in_array($key, ['config', 'settings', 'headers'], true) && is_array($decoded = json_decode($value, true))) {
                    $safe = self::redact($decoded);
                    if ($safe !== $decoded) $data[$key] = json_encode($safe, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
                } else {
                    $data[$key] = self::safeText($value);
                }
            }
        }
        return $data;
    }
}
