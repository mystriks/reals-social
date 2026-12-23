<?php
declare(strict_types=1);

namespace Reals\Auth;

use Reals\Accounts\AccountRepository;
use Reals\Logging\Logger;
use Reals\Network\ApiException;

/**
 * Údržba tokenů (Action Scheduler, každých 6 h):
 *  - TikTok: access token (24 h) se obnoví, když zbývá < 12 h; refresh token se rotuje.
 *  - Meta: Page tokeny nevypršují, jen se 1× denně ověří přes /debug_token.
 * getValidToken() používejte před každým publikováním.
 */
final class TokenRefresher {
    public const HOOK = 'reals_refresh_tokens';

    private const TIKTOK_WINDOW  = 12 * HOUR_IN_SECONDS;
    private const JUST_IN_TIME   = 10 * MINUTE_IN_SECONDS;
    private const META_RECHECK   = 20 * HOUR_IN_SECONDS;
    private const REFRESH_WARN   = 14 * DAY_IN_SECONDS;

    public static function register(): void {
        add_action(self::HOOK, [self::class, 'run']);
    }

    public static function run(): void {
        $repo = new AccountRepository();
        foreach ($repo->active() as $account) {
            try {
                self::maintain($account, $repo);
            } catch (\Throwable $e) {
                Logger::log(0, 'error', 'Údržba tokenu účtu #' . (int) $account['id'] . ' selhala: ' . $e->getMessage());
            }
        }
    }

    /** @param array<string,mixed> $account */
    private static function maintain(array $account, AccountRepository $repo): void {
        $id   = (int) $account['id'];
        $meta = $repo->meta($account);

        if ($account['network'] === 'tiktok') {
            $exp = $repo->expiresAtTs($account);
            if ($exp === null || $exp - time() < self::TIKTOK_WINDOW) {
                self::refreshTikTok($account, $repo, self::TIKTOK_WINDOW);
            }
            $refreshExp = (int) ($meta['refresh_expires_at'] ?? 0);
            if ($refreshExp > 0 && $refreshExp - time() < self::REFRESH_WARN) {
                Logger::log(0, 'warning', "TikTok účet #$id: platnost připojení brzy končí, připojte jej znovu.");
            }
            return;
        }

        if ($account['network'] === 'linkedin') {
            // Bez refresh tokenu – 7 dní před expirací varování, po expiraci expired.
            $exp = $repo->expiresAtTs($account);
            if ($exp === null || $exp <= time()) {
                $repo->setStatus($id, 'expired');
                Logger::log(0, 'warning', "LinkedIn účet #$id: token vypršel, znovu připojte profil.");
                return;
            }
            if ($exp - time() < 7 * DAY_IN_SECONDS) {
                Logger::log(0, 'warning', "LinkedIn účet #$id: token vyprší do 7 dní – znovu autorizujte OAuth.");
                // Admin notice flag
                $warn = get_option('reals_linkedin_token_warn', []);
                if (!is_array($warn)) {
                    $warn = [];
                }
                $warn[(string) $id] = $exp;
                update_option('reals_linkedin_token_warn', $warn, false);
            }
            return;
        }

        // Meta (facebook / instagram)
        if (time() - (int) ($meta['checked_at'] ?? 0) >= self::META_RECHECK) {
            self::checkMeta($account, $repo);
        }
    }

    /**
     * Ruční spuštění (tlačítko v administraci).
     * @return string zpráva pro uživatele
     * @throws \Throwable
     */
    public static function refreshAccount(int $id): string {
        $repo    = new AccountRepository();
        $account = $repo->find($id);
        if ($account === null) {
            throw new \RuntimeException(__('Účet nenalezen.', 'reals-social'));
        }
        if ($account['network'] === 'tiktok') {
            self::refreshTikTok($account, $repo, PHP_INT_MAX);   // vynucená obnova
            return __('Token TikTok byl obnoven.', 'reals-social');
        }
        if ($account['network'] === 'linkedin') {
            $exp = $repo->expiresAtTs($account);
            if ($exp === null || $exp <= time()) {
                $repo->setStatus((int) $account['id'], 'expired');
                return __('LinkedIn token vypršel – připojte profil znovu.', 'reals-social');
            }
            $days = (int) ceil(($exp - time()) / DAY_IN_SECONDS);
            return sprintf(
                /* translators: %d days */
                __('LinkedIn token je platný ještě cca %d dní (bez refresh tokenu).', 'reals-social'),
                max(0, $days)
            );
        }
        self::checkMeta($account, $repo);
        return __('Token Meta je platný.', 'reals-social');
    }

    /**
     * Vrátí platný access token v čitelné podobě (TikTok obnoví těsně před expirací), nebo null.
     * @param array<string,mixed> $account
     */
    public static function getValidToken(array $account): ?string {
        $repo = new AccountRepository();
        if (($account['status'] ?? '') !== 'active') {
            return null;
        }
        if ($account['network'] === 'tiktok') {
            $exp = $repo->expiresAtTs($account);
            if ($exp === null || $exp - time() < self::JUST_IN_TIME) {
                try {
                    self::refreshTikTok($account, $repo, self::JUST_IN_TIME);
                } catch (\Throwable) {
                    return null;
                }
                $account = $repo->find((int) $account['id']) ?? $account;
            }
        }
        return $repo->accessToken($account);
    }

    /**
     * @param array<string,mixed> $account
     * @param int $threshold obnovit jen pokud do expirace zbývá nejvýše tolik sekund (PHP_INT_MAX = vždy)
     */
    private static function refreshTikTok(array $account, AccountRepository $repo, int $threshold): void {
        $id = (int) $account['id'];
        if (!self::lock($id)) {
            return;   // obnovu právě provádí jiný proces (rotace refresh tokenu by jinak způsobila chybu)
        }
        try {
            // Po získání zámku načíst čerstvý řádek (jiný proces mohl token mezitím obnovit).
            $fresh = $repo->find($id) ?? $account;
            $exp   = $repo->expiresAtTs($fresh);
            if ($exp !== null && $exp - time() > $threshold) {
                return;   // jiný proces už token obnovil
            }
            (new TikTokProvider())->refresh($fresh);
            Logger::log(0, 'info', "TikTok účet #$id: token obnoven.");
        } catch (ApiException $e) {
            if ($e->isAuthError()) {
                $repo->setStatus($id, 'expired');
                Logger::log(0, 'error', "TikTok účet #$id: refresh token neplatný, nutné znovu připojit.", [], $e->httpCode(), $e->apiCode());
            } else {
                Logger::log(0, 'warning', "TikTok účet #$id: obnova selhala (zkusí se znovu): " . $e->getMessage(), [], $e->httpCode(), $e->apiCode());
            }
            throw $e;
        } catch (OAuthException $e) {
            $repo->setStatus($id, 'expired');
            Logger::log(0, 'error', "TikTok účet #$id: " . $e->getMessage());
            throw $e;
        } finally {
            self::unlock($id);
        }
    }

    /** @param array<string,mixed> $account */
    private static function checkMeta(array $account, AccountRepository $repo): void {
        $id    = (int) $account['id'];
        $token = $repo->accessToken($account);
        if ($token === null) {
            // nelze dešifrovat (např. změněné WP salts) → nutné připojit znovu
            $repo->setStatus($id, 'expired');
            Logger::log(0, 'error', "Meta účet #$id: token nelze dešifrovat (změněné WP salts?).");
            return;
        }
        try {
            $data = (new MetaProvider())->inspect($token);
        } catch (ApiException $e) {
            if ($e->isAuthError()) {
                $repo->setStatus($id, 'expired');
            }
            Logger::log(0, 'warning', "Meta účet #$id: kontrola tokenu selhala: " . $e->getMessage(), [], $e->httpCode(), $e->apiCode());
            throw $e;
        }

        if (empty($data['is_valid'])) {
            $repo->setStatus($id, 'expired');
            Logger::log(0, 'error', "Meta účet #$id: token je neplatný, nutné znovu připojit.");
            return;
        }
        $exp = (int) ($data['expires_at'] ?? 0);
        $repo->updateExpiry($id, $exp > 0 ? $exp : null, ['checked_at' => time()]);

        $dataAccess = (int) ($data['data_access_expires_at'] ?? 0);
        if ($dataAccess > 0 && $dataAccess - time() < 7 * DAY_IN_SECONDS) {
            Logger::log(0, 'warning', "Meta účet #$id: přístup k datům brzy vyprší, připojte účet znovu.");
        }
    }

    private static function lock(int $id): bool {
        $key = 'reals_lock_refresh_' . $id;
        if (add_option($key, (string) time(), '', 'no')) {
            return true;
        }
        if (time() - (int) get_option($key, 0) > 120) {   // zámek po pádu procesu
            update_option($key, (string) time(), false);
            return true;
        }
        return false;
    }

    private static function unlock(int $id): void {
        delete_option('reals_lock_refresh_' . $id);
    }
}
