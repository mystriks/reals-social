<?php
declare(strict_types=1);

namespace Reals\Network;

/** Společná konfigurace Meta Graph API (verze na jednom místě). */
final class MetaApi {
    public static function version(): string {
        return (string) apply_filters('reals_meta_api_version', 'v26.0');
    }

    public static function url(string $path): string {
        return 'https://graph.facebook.com/' . self::version() . '/' . ltrim($path, '/');
    }
}
