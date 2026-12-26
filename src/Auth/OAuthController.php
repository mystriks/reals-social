<?php
declare(strict_types=1);

namespace Reals\Auth;

use Reals\Admin\Flash;
use Reals\Admin\SettingsPage;
use Reals\Logging\Logger;
use Reals\Network\ApiException;

/**
 * OAuth start (admin-post, vyžaduje nonce + manage_options) a callback (REST, bez cookie auth).
 * Callback používá čistou URL /wp-json/reals/v1/oauth/callback (bez query stringu), protože
 * poskytovatelé vyžadují přesnou shodu redirect URI. Identitu ověřuje state + cookie vazba.
 */
final class OAuthController {
    /** @var array<string,ProviderInterface> */
    private array $providers;

    public function __construct() {
        $this->providers = [
            'meta'     => new MetaProvider(),
            'tiktok'   => new TikTokProvider(),
            'linkedin' => new LinkedInProvider(),
        ];
    }

    public static function redirectUri(): string {
        return rest_url('reals/v1/oauth/callback');
    }

    public function register(): void {
        add_action('admin_post_reals_oauth_start', [$this, 'start']);
        add_action('rest_api_init', [$this, 'registerRoute']);
    }

    public function registerRoute(): void {
        register_rest_route('reals/v1', '/oauth/callback', [
            'methods'             => 'GET',
            'callback'            => [$this, 'callback'],
            // Záměrně veřejné: požadavek přichází z přesměrování poskytovatele bez WP nonce.
            // Ochranu zajišťuje jednorázový state + cookie vazba (viz OAuthState).
            'permission_callback' => '__return_true',
        ]);
    }

    public function start(): void {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Nedostatečná oprávnění.', 'reals-social'), '', ['response' => 403]);
        }
        check_admin_referer('reals_oauth_start');

        $network  = (isset($_GET['network']) && is_string($_GET['network'])) ? sanitize_key(wp_unslash($_GET['network'])) : '';
        $provider = $this->providers[$network] ?? null;
        $userId   = get_current_user_id();

        if ($provider === null || !$provider->isConfigured()) {
            Flash::add($userId, 'error', __('Nejprve uložte App ID a App Secret / Client Key a Client Secret.', 'reals-social'));
            wp_safe_redirect(SettingsPage::url('accounts'));
            exit;
        }

        // TikTok: vždy přes broker-start → redirect_uri = …/tiktok/broker-callback (registrované v TikTok Developers).
        // Platí pro klientské weby i pro broker server (mystriks.eu s Client Key/Secret).
        if ($network === 'tiktok' && $provider instanceof TikTokProvider && $provider->usesBrokerAuth()) {
            $state = OAuthState::create($network, $userId, null);
            $returnUrl = self::redirectUri();
            $brokerUrl = TikTokBroker::brokerStartUrl($returnUrl, $state);
            wp_redirect($brokerUrl); // phpcs:ignore WordPress.Security.SafeRedirect
            exit;
        }

        $verifier = null;
        if ($provider->usesPkce()) {
            $verifier = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
        }
        $state = OAuthState::create($network, $userId, $verifier);

        // Externí doména poskytovatele → wp_redirect (wp_safe_redirect by ji zablokoval).
        wp_redirect($provider->authorizeUrl($state, self::redirectUri(), $verifier)); // phpcs:ignore WordPress.Security.SafeRedirect
        exit;
    }

    /** Vždy končí přesměrováním do administrace. */
    public function callback(\WP_REST_Request $request): void {
        $data = OAuthState::consume($this->param($request, 'state'));
        if ($data === null) {
            wp_die(esc_html__('Neplatný nebo expirovaný požadavek (state). Spusťte připojení znovu z administrace.', 'reals-social'), '', ['response' => 400]);
        }
        $userId = $data['user'];
        if (!user_can($userId, 'manage_options')) {
            wp_die(esc_html__('Nedostatečná oprávnění.', 'reals-social'), '', ['response' => 403]);
        }
        $network  = $data['network'];
        $provider = $this->providers[$network] ?? null;
        if ($provider === null) {
            $this->finish($userId, 'error', __('Neznámá síť.', 'reals-social'));
        }

        $error = $this->param($request, 'error');
        if ($error !== '') {
            Logger::log(0, 'warning', "OAuth $network zamítnut: $error " . $this->param($request, 'error_description'));
            $this->finish($userId, 'error', __('Připojení bylo zrušeno nebo zamítnuto.', 'reals-social'));
        }

        // Návrat z Central OAuth Broker (TikTok).
        $brokerCode = $this->param($request, 'broker_code');
        if ($brokerCode !== '' && $network === 'tiktok' && $provider instanceof TikTokProvider) {
            try {
                $pkg = TikTokBroker::claimFromBroker($brokerCode);
                $count = $provider->connectFromBrokerPackage($pkg);
                Logger::log(0, 'info', "OAuth tiktok (broker): připojeno účtů: $count");
                $this->finish($userId, 'success', sprintf(
                    _n('Připojen %d účet.', 'Připojeno %d účtů.', $count, 'reals-social'),
                    $count
                ));
            } catch (ApiException $e) {
                Logger::log(0, 'error', 'OAuth tiktok broker claim: ' . $e->getMessage(), [], $e->httpCode(), $e->apiCode());
                $this->finish($userId, 'error', sprintf(__('Připojení selhalo: %s', 'reals-social'), $e->getMessage()));
            } catch (\Throwable $e) {
                Logger::log(0, 'error', 'OAuth tiktok broker claim: ' . $e->getMessage());
                $this->finish($userId, 'error', sprintf(__('Připojení selhalo: %s', 'reals-social'), $e->getMessage()));
            }
        }

        $code = $this->param($request, 'code');
        if ($code === '') {
            $this->finish($userId, 'error', __('Poskytovatel nevrátil autorizační kód.', 'reals-social'));
        }

        try {
            $count = $provider->connect($code, self::redirectUri(), $data['verifier']);
            Logger::log(0, 'info', "OAuth $network: připojeno účtů: $count");
            $this->finish($userId, 'success', sprintf(
                /* translators: %d počet účtů */
                _n('Připojen %d účet.', 'Připojeno %d účtů.', $count, 'reals-social'),
                $count
            ));
        } catch (ApiException $e) {
            Logger::log(0, 'error', "OAuth $network selhalo: " . $e->getMessage(), [], $e->httpCode(), $e->apiCode());
            $this->finish($userId, 'error', sprintf(__('Připojení selhalo: %s', 'reals-social'), $e->getMessage()));
        } catch (\Throwable $e) {
            Logger::log(0, 'error', "OAuth $network selhalo: " . $e->getMessage());
            $this->finish($userId, 'error', sprintf(__('Připojení selhalo: %s', 'reals-social'), $e->getMessage()));
        }
    }

    private function param(\WP_REST_Request $request, string $key): string {
        $v = $request->get_param($key);
        return is_string($v) ? trim((string) preg_replace('/[^\x20-\x7E]/', '', $v)) : '';
    }

    private function finish(int $userId, string $type, string $message): void {
        Flash::add($userId, $type, $message);
        wp_safe_redirect(SettingsPage::url('accounts'));
        exit;
    }
}
