<?php
declare(strict_types=1);

namespace Reals\Auth;

use Reals\Logging\Logger;
use Reals\Network\HttpClient;
use Reals\Settings\Options;

/**
 * Central OAuth Broker pro TikTok.
 *
 * Server (mystriks.eu se Client Secret):
 *   GET  /wp-json/reals-social/v1/tiktok/broker-start
 *   GET  /wp-json/reals-social/v1/tiktok/broker-callback
 *   POST /wp-json/reals-social/v1/tiktok/broker-claim
 *   POST /wp-json/reals-social/v1/tiktok/broker-refresh
 *
 * Klient (cizí WP bez secretu) přesměruje uživatele na broker-start a po návratu
 * vymění jednorázový kód za tokeny přes broker-claim.
 */
final class TikTokBroker
{
    public const NS = 'reals-social/v1';

    private const TTL_SESSION = 600;
    private const TTL_CLAIM   = 180;

    private const AUTH_URL  = 'https://www.tiktok.com/v2/auth/authorize/';
    private const TOKEN_URL = 'https://open.tiktokapis.com/v2/oauth/token/';
    private const USER_URL  = 'https://open.tiktokapis.com/v2/user/info/';

    public static function register(): void
    {
        add_action('rest_api_init', [self::class, 'registerRoutes']);
    }

    public static function registerRoutes(): void
    {
        register_rest_route(self::NS, '/tiktok/broker-start', [
            'methods'             => 'GET',
            'callback'            => [self::class, 'restStart'],
            'permission_callback' => '__return_true',
            'args'                => [
                'return_url' => ['required' => true, 'type' => 'string'],
                'state'      => ['required' => true, 'type' => 'string'],
            ],
        ]);
        register_rest_route(self::NS, '/tiktok/broker-callback', [
            'methods'             => 'GET',
            'callback'            => [self::class, 'restCallback'],
            'permission_callback' => '__return_true',
        ]);
        register_rest_route(self::NS, '/tiktok/broker-claim', [
            'methods'             => 'POST',
            'callback'            => [self::class, 'restClaim'],
            'permission_callback' => '__return_true',
        ]);
        register_rest_route(self::NS, '/tiktok/broker-refresh', [
            'methods'             => 'POST',
            'callback'            => [self::class, 'restRefresh'],
            'permission_callback' => '__return_true',
        ]);
    }

    /** Veřejná URL callbacku brokera (musí být v TikTok Login Kit → Redirect URI). */
    public static function brokerCallbackUri(): string
    {
        return rest_url(self::NS . '/tiktok/broker-callback');
    }

    /** Základní URL broker serveru (bez trailing slash). */
    public static function brokerBaseUrl(): string
    {
        // Na webu s Client Key+Secret (broker server) použij aktuální origin – OAuth zůstane lokální.
        $default = self::isBrokerServer() ? untrailingslashit(home_url()) : 'https://mystriks.eu';
        $url = (string) apply_filters('reals_tiktok_broker_url', $default);
        return untrailingslashit($url !== '' ? $url : $default);
    }

    public static function brokerStartUrl(string $returnUrl, string $clientState): string
    {
        return self::brokerBaseUrl() . '/wp-json/' . self::NS . '/tiktok/broker-start?' . http_build_query([
            'return_url' => $returnUrl,
            'state'      => $clientState,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public static function isBrokerServer(): bool
    {
        $t = Options::tiktok();
        return $t['client_key'] !== '' && $t['client_secret'] !== '';
    }

    /** Klientský režim = není lokální secret (nebo explicitní filtr). */
    public static function isClientMode(): bool
    {
        if ((bool) apply_filters('reals_tiktok_force_broker', false)) {
            return true;
        }
        if ((bool) apply_filters('reals_tiktok_force_local', false)) {
            return false;
        }
        return !self::isBrokerServer();
    }

    // ─── REST: start ─────────────────────────────────────────────────────────

    public static function restStart(\WP_REST_Request $request): void
    {
        if (!self::isBrokerServer()) {
            wp_die(esc_html__('Tento web není nakonfigurován jako TikTok OAuth broker (chybí Client Key/Secret).', 'reals-social'), '', ['response' => 503]);
        }

        $returnUrl = self::sanitizeReturnUrl((string) $request->get_param('return_url'));
        $clientState = (string) $request->get_param('state');
        if ($returnUrl === null || $clientState === '' || strlen($clientState) < 16 || strlen($clientState) > 128) {
            wp_die(esc_html__('Neplatný return_url nebo state.', 'reals-social'), '', ['response' => 400]);
        }

        $brokerState = bin2hex(random_bytes(32));
        set_transient(self::sessionKey($brokerState), [
            'return_url'   => $returnUrl,
            'client_state' => $clientState,
            'created'      => time(),
        ], self::TTL_SESSION);

        $t = Options::tiktok();
        $params = [
            'client_key'    => $t['client_key'],
            'scope'         => implode(',', TikTokProvider::scopes()),
            'response_type' => 'code',
            'redirect_uri'  => self::brokerCallbackUri(),
            'state'         => $brokerState,
        ];
        $url = self::AUTH_URL . '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
        wp_redirect($url); // phpcs:ignore WordPress.Security.SafeRedirect
        exit;
    }

    // ─── REST: callback from TikTok ──────────────────────────────────────────

    public static function restCallback(\WP_REST_Request $request): void
    {
        if (!self::isBrokerServer()) {
            wp_die(esc_html__('Broker není nakonfigurován.', 'reals-social'), '', ['response' => 503]);
        }

        $brokerState = (string) $request->get_param('state');
        $session = get_transient(self::sessionKey($brokerState));
        delete_transient(self::sessionKey($brokerState));

        if (!is_array($session) || empty($session['return_url']) || empty($session['client_state'])) {
            wp_die(esc_html__('Neplatná nebo expirovaná broker session. Spusťte připojení znovu.', 'reals-social'), '', ['response' => 400]);
        }

        $returnUrl = (string) $session['return_url'];
        $clientState = (string) $session['client_state'];

        $error = (string) $request->get_param('error');
        if ($error !== '') {
            Logger::log(0, 'warning', 'TikTok broker OAuth error: ' . $error . ' ' . (string) $request->get_param('error_description'));
            self::redirectClient($returnUrl, $clientState, null, 'denied');
        }

        $code = (string) $request->get_param('code');
        if ($code === '') {
            self::redirectClient($returnUrl, $clientState, null, 'missing_code');
        }

        try {
            $tokens = self::exchangeCode($code, self::brokerCallbackUri());
        } catch (\Throwable $e) {
            Logger::log(0, 'error', 'TikTok broker token exchange failed: ' . $e->getMessage());
            self::redirectClient($returnUrl, $clientState, null, 'token_exchange');
        }

        $claimCode = bin2hex(random_bytes(24));
        set_transient(self::claimKey($claimCode), $tokens, self::TTL_CLAIM);
        self::redirectClient($returnUrl, $clientState, $claimCode, null);
    }

    // ─── REST: claim one-time package ────────────────────────────────────────

    /** @return \WP_REST_Response|\WP_Error */
    public static function restClaim(\WP_REST_Request $request)
    {
        if (!self::isBrokerServer()) {
            return new \WP_Error('broker_disabled', 'Broker není nakonfigurován.', ['status' => 503]);
        }
        $claim = (string) ($request->get_param('claim_code') ?? $request->get_param('code') ?? '');
        if ($claim === '' || strlen($claim) < 16) {
            return new \WP_Error('invalid_claim', 'Neplatný claim kód.', ['status' => 400]);
        }
        $key = self::claimKey($claim);
        $data = get_transient($key);
        delete_transient($key);
        if (!is_array($data) || empty($data['access_token']) || empty($data['open_id'])) {
            return new \WP_Error('expired_claim', 'Claim kód je neplatný nebo vypršel.', ['status' => 410]);
        }
        return new \WP_REST_Response([
            'access_token'        => (string) $data['access_token'],
            'refresh_token'       => (string) ($data['refresh_token'] ?? ''),
            'expires_in'          => (int) ($data['expires_in'] ?? 86400),
            'refresh_expires_in'  => (int) ($data['refresh_expires_in'] ?? 0),
            'open_id'             => (string) $data['open_id'],
            'scope'               => (string) ($data['scope'] ?? ''),
            'display_name'        => (string) ($data['display_name'] ?? ''),
            'auth_mode'           => 'broker',
        ], 200);
    }

    // ─── REST: refresh ───────────────────────────────────────────────────────

    /** @return \WP_REST_Response|\WP_Error */
    public static function restRefresh(\WP_REST_Request $request)
    {
        if (!self::isBrokerServer()) {
            return new \WP_Error('broker_disabled', 'Broker není nakonfigurován.', ['status' => 503]);
        }
        $refresh = (string) ($request->get_param('refresh_token') ?? '');
        if ($refresh === '') {
            $json = $request->get_json_params();
            if (is_array($json)) {
                $refresh = (string) ($json['refresh_token'] ?? '');
            }
        }
        if ($refresh === '') {
            return new \WP_Error('missing_refresh', 'Chybí refresh_token.', ['status' => 400]);
        }

        try {
            $t = Options::tiktok();
            $http = new HttpClient();
            $res = $http->request('POST', self::TOKEN_URL, [], [
                'client_key'    => $t['client_key'],
                'client_secret' => $t['client_secret'],
                'grant_type'    => 'refresh_token',
                'refresh_token' => $refresh,
            ], ['Cache-Control' => 'no-cache']);
        } catch (\Throwable $e) {
            Logger::log(0, 'warning', 'TikTok broker refresh failed: ' . $e->getMessage());
            return new \WP_Error('refresh_failed', $e->getMessage(), ['status' => 400]);
        }

        $access = (string) ($res['access_token'] ?? '');
        if ($access === '') {
            return new \WP_Error('refresh_failed', 'TikTok nevrátil access_token.', ['status' => 400]);
        }

        return new \WP_REST_Response([
            'access_token'       => $access,
            'refresh_token'      => (string) ($res['refresh_token'] ?? $refresh),
            'expires_in'         => (int) ($res['expires_in'] ?? 86400),
            'refresh_expires_in' => (int) ($res['refresh_expires_in'] ?? 0),
            'open_id'            => (string) ($res['open_id'] ?? ''),
            'scope'              => (string) ($res['scope'] ?? ''),
        ], 200);
    }

    // ─── Client helpers ──────────────────────────────────────────────────────

    /**
     * Server-to-server claim z klientského webu.
     * @return array<string,mixed>
     * @throws OAuthException
     */
    public static function claimFromBroker(string $claimCode): array
    {
        $url = self::brokerBaseUrl() . '/wp-json/' . self::NS . '/tiktok/broker-claim';
        $http = new HttpClient();
        $res = $http->request('POST', $url, [], null, [
            'Content-Type' => 'application/json',
            'Accept'       => 'application/json',
        ], [
            'claim_code' => $claimCode,
        ], null, 30);

        if (empty($res['access_token']) || empty($res['open_id'])) {
            throw new OAuthException(__('Broker nevrátil platné tokeny.', 'reals-social'));
        }
        return $res;
    }

    /**
     * Obnova tokenu přes broker (klientský režim).
     * @return array{access_token:string,refresh_token:string,expires_in:int,refresh_expires_in:int}
     * @throws OAuthException
     */
    public static function refreshViaBroker(string $refreshToken): array
    {
        $url = self::brokerBaseUrl() . '/wp-json/' . self::NS . '/tiktok/broker-refresh';
        $http = new HttpClient();
        $res = $http->request('POST', $url, [], null, [
            'Content-Type' => 'application/json',
            'Accept'       => 'application/json',
        ], [
            'refresh_token' => $refreshToken,
        ], null, 30);

        $access = (string) ($res['access_token'] ?? '');
        if ($access === '') {
            throw new OAuthException(__('Broker při obnově nevrátil access token.', 'reals-social'));
        }
        return [
            'access_token'       => $access,
            'refresh_token'      => (string) ($res['refresh_token'] ?? $refreshToken),
            'expires_in'         => (int) ($res['expires_in'] ?? 86400),
            'refresh_expires_in' => (int) ($res['refresh_expires_in'] ?? 0),
        ];
    }

    // ─── Internals ───────────────────────────────────────────────────────────

    /** @return array<string,mixed> */
    private static function exchangeCode(string $code, string $redirectUri): array
    {
        $t = Options::tiktok();
        $http = new HttpClient();
        $res = $http->request('POST', self::TOKEN_URL, [], [
            'client_key'    => $t['client_key'],
            'client_secret' => $t['client_secret'],
            'code'          => $code,
            'grant_type'    => 'authorization_code',
            'redirect_uri'  => $redirectUri,
        ], ['Cache-Control' => 'no-cache']);

        $access = (string) ($res['access_token'] ?? '');
        $openId = (string) ($res['open_id'] ?? '');
        if ($access === '' || $openId === '') {
            throw new OAuthException('TikTok nevrátil access_token/open_id.');
        }

        $displayName = '';
        try {
            $info = $http->request('GET', self::USER_URL, ['fields' => 'open_id,display_name'], null, [
                'Authorization' => 'Bearer ' . $access,
            ]);
            $displayName = (string) ($info['data']['user']['display_name'] ?? '');
        } catch (\Throwable) {
            // optional
        }

        return [
            'access_token'       => $access,
            'refresh_token'      => (string) ($res['refresh_token'] ?? ''),
            'expires_in'         => (int) ($res['expires_in'] ?? 86400),
            'refresh_expires_in' => (int) ($res['refresh_expires_in'] ?? 0),
            'open_id'            => $openId,
            'scope'              => (string) ($res['scope'] ?? implode(',', TikTokProvider::scopes())),
            'display_name'       => $displayName,
        ];
    }

    private static function redirectClient(string $returnUrl, string $clientState, ?string $claimCode, ?string $error): void
    {
        $args = ['state' => $clientState, 'broker' => '1'];
        if ($error !== null) {
            $args['error'] = $error;
        }
        if ($claimCode !== null) {
            $args['broker_code'] = $claimCode;
        }
        $sep = str_contains($returnUrl, '?') ? '&' : '?';
        wp_redirect($returnUrl . $sep . http_build_query($args, '', '&', PHP_QUERY_RFC3986)); // phpcs:ignore WordPress.Security.SafeRedirect
        exit;
    }

    private static function sanitizeReturnUrl(string $url): ?string
    {
        $url = esc_url_raw(trim($url));
        if ($url === '' || !preg_match('#^https://#i', $url)) {
            // Allow http only on localhost for dev
            if (!preg_match('#^http://(localhost|127\.0\.0\.1)(:\d+)?/#i', $url)) {
                return null;
            }
        }
        // Musí směřovat na WP REST OAuth callback pluginu (ochrana open redirect).
        if (!preg_match('#/wp-json/reals(/v1)?/oauth/callback#i', $url)
            && !preg_match('#/wp-json/reals-social/v1/#i', $url)
        ) {
            /** @var bool $ok */
            $ok = (bool) apply_filters('reals_tiktok_broker_allow_return_url', false, $url);
            if (!$ok) {
                return null;
            }
        }
        return $url;
    }

    private static function sessionKey(string $state): string
    {
        return 'reals_tt_broker_s_' . hash('sha256', $state);
    }

    private static function claimKey(string $code): string
    {
        return 'reals_tt_broker_c_' . hash('sha256', $code);
    }
}
