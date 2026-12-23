<?php
declare(strict_types=1);

namespace Reals\Auth;

/**
 * Ochrana OAuth toku proti CSRF a „login CSRF“:
 *  1) náhodný jednorázový `state` uložený v transientu (TTL 10 min),
 *  2) vazba na prohlížeč: HttpOnly cookie s náhodnou hodnotou, v transientu je jen její hash.
 * Callback tak zpracuje jen ten prohlížeč, který připojení zahájil.
 */
final class OAuthState {
    private const TTL    = 600;
    private const COOKIE = 'reals_oauth_binder';

    private static function key(string $state): string {
        return 'reals_oauth_' . hash('sha256', $state);
    }

    public static function create(string $network, int $userId, ?string $verifier): string {
        $state  = bin2hex(random_bytes(32));
        $binder = bin2hex(random_bytes(16));

        set_transient(self::key($state), [
            'user'     => $userId,
            'network'  => $network,
            'verifier' => $verifier,
            'binder'   => hash('sha256', $binder),
        ], self::TTL);

        self::cookie($binder, time() + self::TTL);
        return $state;
    }

    /**
     * Ověří a spotřebuje state. Vrací data, nebo null při jakékoli nesrovnalosti.
     * @return array{user:int,network:string,verifier:?string}|null
     */
    public static function consume(string $state): ?array {
        if (preg_match('/^[a-f0-9]{64}$/', $state) !== 1) {
            return null;
        }
        $key  = self::key($state);
        $data = get_transient($key);
        delete_transient($key);   // jednorázové použití

        $binder = (isset($_COOKIE[self::COOKIE]) && is_string($_COOKIE[self::COOKIE])) ? $_COOKIE[self::COOKIE] : '';
        self::cookie('', time() - HOUR_IN_SECONDS);

        if (!is_array($data) || $binder === '' || !hash_equals((string) ($data['binder'] ?? ''), hash('sha256', $binder))) {
            return null;
        }
        return [
            'user'     => (int) ($data['user'] ?? 0),
            'network'  => (string) ($data['network'] ?? ''),
            'verifier' => isset($data['verifier']) ? (string) $data['verifier'] : null,
        ];
    }

    private static function cookie(string $value, int $expires): void {
        if (headers_sent()) {
            return;
        }
        setcookie(self::COOKIE, $value, [
            'expires'  => $expires,
            'path'     => '/',
            'domain'   => (defined('COOKIE_DOMAIN') && is_string(COOKIE_DOMAIN)) ? COOKIE_DOMAIN : '',
            'secure'   => is_ssl(),
            'httponly' => true,
            'samesite' => 'Lax',   // cookie se odešle při návratu přesměrováním z Mety/TikToku
        ]);
    }
}
