<?php
declare(strict_types=1);

namespace Reals\Auth;

use Reals\Accounts\AccountRepository;
use Reals\Network\HttpClient;
use Reals\Network\MetaApi;
use Reals\Settings\Options;

/**
 * Meta (Facebook Login): jedno připojení uloží všechny Facebook stránky uživatele
 * a k nim připojené Instagram Business/Creator účty.
 * Tok: code → krátký user token → dlouhý user token → /me/accounts (Page tokeny).
 */
final class MetaProvider implements ProviderInterface {
    private HttpClient $http;
    private AccountRepository $accounts;

    public function __construct(?HttpClient $http = null, ?AccountRepository $accounts = null) {
        $this->http     = $http ?? new HttpClient();
        $this->accounts = $accounts ?? new AccountRepository();
    }

    public function network(): string { return 'meta'; }
    public function usesPkce(): bool { return false; }

    public function isConfigured(): bool {
        $m = Options::meta();
        return $m['meta_app_id'] !== '' && $m['meta_app_secret'] !== '';
    }

    /** @return list<string> */
    public static function scopes(): array {
        // business_management bývá nutné, pokud stránky patří pod Business Portfolio.
        $scopes = [
            'pages_show_list', 'pages_read_engagement', 'pages_manage_posts',
            'instagram_basic', 'instagram_content_publish', 'business_management',
        ];
        /** @var list<string> */
        return (array) apply_filters('reals_meta_scopes', $scopes);
    }

    public function authorizeUrl(string $state, string $redirectUri, ?string $codeVerifier): string {
        $m = Options::meta();
        $params = [
            'client_id'     => $m['meta_app_id'],
            'redirect_uri'  => $redirectUri,
            'state'         => $state,
            'response_type' => 'code',
        ];
        if ($m['meta_config_id'] !== '') {
            // Facebook Login for Business: oprávnění jsou v konfiguraci.
            $params['config_id'] = $m['meta_config_id'];
            $params['override_default_response_type'] = 'true';
        } else {
            $params['scope'] = implode(',', self::scopes());
        }
        return 'https://www.facebook.com/' . MetaApi::version() . '/dialog/oauth?'
            . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }

    public function connect(string $code, string $redirectUri, ?string $codeVerifier): int {
        $m = Options::meta();

        $short = $this->http->request('GET', MetaApi::url('oauth/access_token'), [
            'client_id'     => $m['meta_app_id'],
            'client_secret' => $m['meta_app_secret'],
            'redirect_uri'  => $redirectUri,
            'code'          => $code,
        ]);
        $shortToken = (string) ($short['access_token'] ?? '');
        if ($shortToken === '') {
            throw new OAuthException(__('Meta nevrátila přístupový token.', 'reals-social'));
        }

        $long = $this->http->request('GET', MetaApi::url('oauth/access_token'), [
            'grant_type'        => 'fb_exchange_token',
            'client_id'         => $m['meta_app_id'],
            'client_secret'     => $m['meta_app_secret'],
            'fb_exchange_token' => $shortToken,
        ]);
        $userToken = (string) ($long['access_token'] ?? $shortToken);
        $scopeCsv  = implode(',', self::scopes());

        $count = 0;
        $after = '';
        for ($i = 0; $i < 10; $i++) {   // stránkování /me/accounts
            $query = [
                'fields' => 'id,name,access_token,instagram_business_account{id,username}',
                'limit'  => '100',
            ];
            if ($after !== '') {
                $query['after'] = $after;
            }
            $res = $this->http->request('GET', MetaApi::url('me/accounts'), $query, null, [
                'Authorization' => 'Bearer ' . $userToken,
            ]);

            foreach ((array) ($res['data'] ?? []) as $page) {
                if (!is_array($page)) {
                    continue;
                }
                $pageId    = (string) ($page['id'] ?? '');
                $pageToken = (string) ($page['access_token'] ?? '');
                if ($pageId === '' || $pageToken === '') {
                    continue;
                }

                // Page token odvozený z dlouhodobého user tokenu nemá expiraci → expires_at = NULL.
                $this->accounts->upsert('facebook', $pageId, (string) ($page['name'] ?? $pageId), $pageToken, null, null, $scopeCsv, ['page_id' => $pageId]);
                $count++;

                $ig = $page['instagram_business_account'] ?? null;
                if (is_array($ig) && !empty($ig['id'])) {
                    $igName = isset($ig['username']) ? '@' . (string) $ig['username'] : 'Instagram ' . (string) $ig['id'];
                    $this->accounts->upsert('instagram', (string) $ig['id'], $igName, $pageToken, null, null, $scopeCsv, ['page_id' => $pageId]);
                    $count++;
                }
            }

            $after = (string) ($res['paging']['cursors']['after'] ?? '');
            if (empty($res['paging']['next']) || $after === '') {
                break;
            }
        }

        if ($count === 0) {
            throw new OAuthException(__('Nebyla nalezena žádná Facebook stránka. Zkontrolujte, že jste při autorizaci vybrali stránky a máte k nim přístup.', 'reals-social'));
        }
        return $count;
    }

    /**
     * Zkontroluje token přes /debug_token (vyžaduje App ID a App Secret).
     * @return array<string,mixed> pole „data“ z odpovědi (is_valid, expires_at, data_access_expires_at, scopes…)
     */
    public function inspect(string $token): array {
        $m = Options::meta();
        $res = $this->http->request('GET', MetaApi::url('debug_token'), [
            'input_token'  => $token,
            'access_token' => $m['meta_app_id'] . '|' . $m['meta_app_secret'],
        ]);
        return (array) ($res['data'] ?? []);
    }
}
