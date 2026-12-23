<?php
declare(strict_types=1);

namespace Reals\Auth;

use Reals\Accounts\AccountRepository;
use Reals\Network\HttpClient;
use Reals\Settings\Options;

/**
 * LinkedIn OAuth 2.0 pro osobní profil (openid + w_member_social).
 * Access token platí ~60 dní, refresh token self-serve aplikace typicky nevydává.
 */
final class LinkedInProvider implements ProviderInterface
{
    private const AUTH_URL  = 'https://www.linkedin.com/oauth/v2/authorization';
    private const TOKEN_URL = 'https://www.linkedin.com/oauth/v2/accessToken';
    private const USER_URL  = 'https://api.linkedin.com/v2/userinfo';

    private HttpClient $http;
    private AccountRepository $accounts;

    public function __construct(?HttpClient $http = null, ?AccountRepository $accounts = null)
    {
        $this->http     = $http ?? new HttpClient();
        $this->accounts = $accounts ?? new AccountRepository();
    }

    public function network(): string
    {
        return 'linkedin';
    }

    public function isConfigured(): bool
    {
        $c = Options::linkedin();
        return $c['client_id'] !== '' && $c['client_secret'] !== '';
    }

    public function usesPkce(): bool
    {
        return false;
    }

    public static function scopes(): array
    {
        return (array) apply_filters('reals_linkedin_scopes', [
            'openid',
            'profile',
            'w_member_social',
        ]);
    }

    public function authorizeUrl(string $state, string $redirectUri, ?string $codeVerifier): string
    {
        $c = Options::linkedin();
        $q = [
            'response_type' => 'code',
            'client_id'     => $c['client_id'],
            'redirect_uri'  => $redirectUri,
            'state'         => $state,
            'scope'         => implode(' ', self::scopes()),
        ];
        return self::AUTH_URL . '?' . http_build_query($q, '', '&', PHP_QUERY_RFC3986);
    }

    public function connect(string $code, string $redirectUri, ?string $codeVerifier): int
    {
        $c = Options::linkedin();
        $res = $this->http->request('POST', self::TOKEN_URL, [], [
            'grant_type'    => 'authorization_code',
            'code'          => $code,
            'redirect_uri'  => $redirectUri,
            'client_id'     => $c['client_id'],
            'client_secret' => $c['client_secret'],
        ]);

        $access = (string) ($res['access_token'] ?? '');
        if ($access === '') {
            throw new OAuthException(__('LinkedIn nevrátil access token.', 'reals-social'));
        }

        $expiresIn = (int) ($res['expires_in'] ?? 5184000); // ~60 dní
        $now = time();

        $info = $this->http->request('GET', self::USER_URL, [], null, [
            'Authorization' => 'Bearer ' . $access,
        ]);

        $sub = (string) ($info['sub'] ?? '');
        if ($sub === '') {
            throw new OAuthException(__('LinkedIn nevrátil identifikátor profilu (sub).', 'reals-social'));
        }

        $name = trim((string) ($info['name'] ?? ''));
        if ($name === '') {
            $name = trim(
                (string) ($info['given_name'] ?? '') . ' ' . (string) ($info['family_name'] ?? '')
            );
        }
        if ($name === '') {
            $name = 'LinkedIn ' . substr($sub, 0, 8);
        }

        $avatar = (string) ($info['picture'] ?? '');

        $this->accounts->upsert(
            'linkedin',
            $sub,
            $name,
            $access,
            null, // bez refresh tokenu
            $now + max(3600, $expiresIn),
            implode(' ', self::scopes()),
            [
                'person_urn'   => 'urn:li:person:' . $sub,
                'avatar'       => $avatar,
                'openid_sub'   => $sub,
                'token_source' => 'oauth',
            ]
        );

        return 1;
    }
}
