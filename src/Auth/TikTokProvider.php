<?php
declare(strict_types=1);

namespace Reals\Auth;

use Reals\Accounts\AccountRepository;
use Reals\Network\HttpClient;
use Reals\Settings\Options;

/**
 * TikTok Login Kit v2. Access token platí ~24 h, refresh token se při každé obnově ROTUJE
 * (starý přestane platit) – nový se proto musí uložit vždy.
 */
final class TikTokProvider implements ProviderInterface {
    private const AUTH_URL   = 'https://www.tiktok.com/v2/auth/authorize/';
    private const TOKEN_URL  = 'https://open.tiktokapis.com/v2/oauth/token/';
    private const REVOKE_URL = 'https://open.tiktokapis.com/v2/oauth/revoke/';
    private const USER_URL   = 'https://open.tiktokapis.com/v2/user/info/';

    private HttpClient $http;
    private AccountRepository $accounts;

    public function __construct(?HttpClient $http = null, ?AccountRepository $accounts = null) {
        $this->http     = $http ?? new HttpClient();
        $this->accounts = $accounts ?? new AccountRepository();
    }

    public function network(): string { return 'tiktok'; }

    /** PKCE je pro web volitelné; formát challenge se liší od RFC 7636, proto je vypnuto, dokud ho nepotřebujete. */
    public function usesPkce(): bool {
        return (bool) apply_filters('reals_tiktok_use_pkce', false);
    }

    public function isConfigured(): bool {
        // Lokální Client Secret, nebo klientský režim přes Central OAuth Broker.
        if (TikTokBroker::isClientMode()) {
            return true;
        }
        $t = Options::tiktok();
        return $t['client_key'] !== '' && $t['client_secret'] !== '';
    }

    /**
     * TikTok OAuth vždy přes broker-callback URI (jediná redirect URI v TikTok Developers).
     * Lokální přímý tok (oauth/callback) jen při filtru reals_tiktok_force_local.
     */
    public function usesBrokerAuth(): bool {
        if ((bool) apply_filters('reals_tiktok_force_local', false)) {
            return false;
        }
        // Client i broker server: authorize → …/tiktok/broker-callback
        return true;
    }

    /** @return list<string> */
    public static function scopes(): array {
        /** @var list<string> */
        return (array) apply_filters('reals_tiktok_scopes', ['user.info.basic', 'video.publish', 'video.upload']);
    }

    public function authorizeUrl(string $state, string $redirectUri, ?string $codeVerifier): string {
        $params = [
            'client_key'    => Options::tiktok()['client_key'],
            'scope'         => implode(',', self::scopes()),
            'response_type' => 'code',
            'redirect_uri'  => $redirectUri,
            'state'         => $state,
        ];
        if ($codeVerifier !== null) {
            $params['code_challenge']        = hash('sha256', $codeVerifier);
            $params['code_challenge_method'] = 'S256';
        }
        return self::AUTH_URL . '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }

    public function connect(string $code, string $redirectUri, ?string $codeVerifier): int {
        $t    = Options::tiktok();
        $form = [
            'client_key'    => $t['client_key'],
            'client_secret' => $t['client_secret'],
            'code'          => $code,
            'grant_type'    => 'authorization_code',
            'redirect_uri'  => $redirectUri,
        ];
        if ($codeVerifier !== null) {
            $form['code_verifier'] = $codeVerifier;
        }
        $res = $this->http->request('POST', self::TOKEN_URL, [], $form, ['Cache-Control' => 'no-cache']);

        $access  = (string) ($res['access_token'] ?? '');
        $refresh = (string) ($res['refresh_token'] ?? '');
        $openId  = (string) ($res['open_id'] ?? '');
        if ($access === '' || $openId === '') {
            throw new OAuthException(__('TikTok nevrátil přístupový token.', 'reals-social'));
        }

        $label = 'TikTok ' . substr($openId, 0, 8);
        try {
            $info = $this->http->request('GET', self::USER_URL, ['fields' => 'open_id,display_name'], null, [
                'Authorization' => 'Bearer ' . $access,
            ]);
            $name = (string) ($info['data']['user']['display_name'] ?? '');
            if ($name !== '') {
                $label = $name;
            }
        } catch (\Throwable) {
            // jméno je jen kosmetické
        }

        $now = time();
        $this->accounts->upsert(
            'tiktok', $openId, $label, $access, $refresh !== '' ? $refresh : null,
            $now + (int) ($res['expires_in'] ?? 86400),
            (string) ($res['scope'] ?? implode(',', self::scopes())),
            ['refresh_expires_at' => $now + (int) ($res['refresh_expires_in'] ?? 0)]
        );
        return 1;
    }

    /**
     * Obnoví access token. Nový refresh token VŽDY uloží (rotace).
     * @param array<string,mixed> $account řádek z AccountRepository::find()
     * @throws \Reals\Network\ApiException
     * @throws OAuthException
     */
    public function refresh(array $account): void {
        $refresh = $this->accounts->refreshToken($account);
        if ($refresh === null || $refresh === '') {
            throw new OAuthException(__('Chybí refresh token – účet je nutné připojit znovu.', 'reals-social'));
        }

        $meta = $this->accounts->meta($account);
        $viaBroker = (($meta['auth_mode'] ?? '') === 'broker') || TikTokBroker::isClientMode();

        if ($viaBroker && (TikTokBroker::isClientMode() || !TikTokBroker::isBrokerServer())) {
            $res = TikTokBroker::refreshViaBroker($refresh);
            $now = time();
            $this->accounts->updateTokens(
                (int) $account['id'],
                $res['access_token'],
                $res['refresh_token'],
                $now + (int) $res['expires_in'],
                [
                    'refresh_expires_at' => $now + (int) $res['refresh_expires_in'],
                    'auth_mode'          => 'broker',
                ]
            );
            return;
        }

        $t   = Options::tiktok();
        $res = $this->http->request('POST', self::TOKEN_URL, [], [
            'client_key'    => $t['client_key'],
            'client_secret' => $t['client_secret'],
            'grant_type'    => 'refresh_token',
            'refresh_token' => $refresh,
        ], ['Cache-Control' => 'no-cache']);

        $access = (string) ($res['access_token'] ?? '');
        if ($access === '') {
            throw new OAuthException(__('TikTok při obnově nevrátil access token.', 'reals-social'));
        }
        $now = time();
        $this->accounts->updateTokens(
            (int) $account['id'],
            $access,
            (string) ($res['refresh_token'] ?? $refresh),
            $now + (int) ($res['expires_in'] ?? 86400),
            [
                'refresh_expires_at' => $now + (int) ($res['refresh_expires_in'] ?? 0),
                'auth_mode'          => 'local',
            ]
        );
    }

    /**
     * Uloží účet z balíčku tokenů získaného přes Central OAuth Broker.
     * @param array<string,mixed> $pkg
     */
    public function connectFromBrokerPackage(array $pkg): int {
        $access  = (string) ($pkg['access_token'] ?? '');
        $refresh = (string) ($pkg['refresh_token'] ?? '');
        $openId  = (string) ($pkg['open_id'] ?? '');
        if ($access === '' || $openId === '') {
            throw new OAuthException(__('Broker nevrátil přístupový token.', 'reals-social'));
        }
        $label = (string) ($pkg['display_name'] ?? '');
        if ($label === '') {
            $label = 'TikTok ' . substr($openId, 0, 8);
        }
        $now = time();
        $this->accounts->upsert(
            'tiktok',
            $openId,
            $label,
            $access,
            $refresh !== '' ? $refresh : null,
            $now + (int) ($pkg['expires_in'] ?? 86400),
            (string) ($pkg['scope'] ?? implode(',', self::scopes())),
            [
                'refresh_expires_at' => $now + (int) ($pkg['refresh_expires_in'] ?? 0),
                'auth_mode'          => 'broker',
            ]
        );
        return 1;
    }

    /** Odvolání tokenu při odpojení účtu (best effort). */
    public function revoke(string $accessToken): void {
        $t = Options::tiktok();
        try {
            $this->http->request('POST', self::REVOKE_URL, [], [
                'client_key'    => $t['client_key'],
                'client_secret' => $t['client_secret'],
                'token'         => $accessToken,
            ]);
        } catch (\Throwable) {
            // odpojení lokálně proběhne i bez úspěšného revoke
        }
    }
}
