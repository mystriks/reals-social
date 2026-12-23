<?php
declare(strict_types=1);
namespace Reals\Logging;

use Reals\Database\Schema;

/** Zápis do tabulky logů s redakcí tokenů a tajemství. */
final class Logger {
    private const SENSITIVE_KEY = '/token|secret|authorization|password|code_verifier|client_key|^code$/i';

    public static function log(
        int $jobId,
        string $level,
        string $message,
        array $context = [],
        ?int $httpCode = null,
        ?string $apiCode = null
    ): void {
        global $wpdb;
        $level = in_array($level, ['debug', 'info', 'warning', 'error'], true) ? $level : 'info';

        $wpdb->insert(Schema::table('logs'), [
            'job_id'     => $jobId,
            'level'      => $level,
            'http_code'  => $httpCode,
            'api_code'   => $apiCode !== null ? substr($apiCode, 0, 64) : null,
            'message'    => self::redactString($message),
            'context'    => $context ? wp_json_encode(self::redact($context)) : null,
            'created_at' => gmdate('Y-m-d H:i:s'),
        ]);
    }

    /** Rekurzivně maskuje citlivé klíče a řetězce typu access_token=... */
    public static function redact(array $data): array {
        foreach ($data as $k => $v) {
            if (is_string($k) && preg_match(self::SENSITIVE_KEY, $k)) {
                $data[$k] = '***';
            } elseif (is_array($v)) {
                $data[$k] = self::redact($v);
            } elseif (is_string($v)) {
                $data[$k] = self::redactString($v);
            }
        }
        return $data;
    }

    public static function redactString(string $s): string {
        $s = preg_replace('/(access_token|refresh_token|client_secret|fb_exchange_token|code)=([^&\s"]+)/i', '$1=***', $s) ?? $s;
        $s = preg_replace('/Bearer\s+[A-Za-z0-9._\-]+/i', 'Bearer ***', $s) ?? $s;
        return $s;
    }

    /** Mazání starých logů (volat z denní úlohy). */
    public static function prune(int $days = 30): void {
        global $wpdb;
        $t = Schema::table('logs');
        $wpdb->query($wpdb->prepare(
            "DELETE FROM $t WHERE created_at < %s",
            gmdate('Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS)
        ));
    }
}
