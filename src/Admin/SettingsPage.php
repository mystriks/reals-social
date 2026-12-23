<?php
declare(strict_types=1);

namespace Reals\Admin;

use Reals\Accounts\AccountRepository;
use Reals\Auth\OAuthController;
use Reals\Auth\TikTokProvider;
use Reals\Auth\TokenRefresher;
use Reals\Settings\Options;
use Reals\Slots\SlotRepository;

/** Stránka Reals → Nastavení: záložky Účty a API, Denní sloty, Výchozí nastavení. */
final class SettingsPage {
    public const SLUG = 'reals-social';

    private const TABS = [
        'accounts' => 'Účty a API',
        'slots'    => 'Denní sloty',
        'defaults' => 'Výchozí nastavení',
    ];

    public static function url(string $tab = 'accounts'): string {
        return admin_url('edit.php?post_type=reals&page=' . self::SLUG . '&tab=' . rawurlencode($tab));
    }

    public static function register(): void {
        add_action('admin_menu', [self::class, 'addMenu']);
        add_action('admin_post_reals_save_api', [self::class, 'handleSaveApi']);
        add_action('admin_post_reals_save_defaults', [self::class, 'handleSaveDefaults']);
        add_action('admin_post_reals_slot_add', [self::class, 'handleSlotAdd']);
        add_action('admin_post_reals_slot_delete', [self::class, 'handleSlotDelete']);
        add_action('admin_post_reals_account_disconnect', [self::class, 'handleDisconnect']);
        add_action('admin_post_reals_account_refresh', [self::class, 'handleRefresh']);
    }

    public static function addMenu(): void {
        add_submenu_page(
            'edit.php?post_type=reals',
            __('Reals – nastavení', 'reals-social'),
            __('Nastavení', 'reals-social'),
            'manage_options',
            self::SLUG,
            [self::class, 'render']
        );
    }

    // ---------------------------------------------------------------- helpers

    private static function guard(string $action): void {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Nedostatečná oprávnění.', 'reals-social'), '', ['response' => 403]);
        }
        check_admin_referer($action);
    }

    private static function back(string $tab, string $type, string $message): void {
        Flash::add(get_current_user_id(), $type, $message);
        wp_safe_redirect(self::url($tab));
        exit;
    }

    /** @param array<mixed> $src */
    private static function str(array $src, string $key): string {
        return (isset($src[$key]) && is_string($src[$key])) ? $src[$key] : '';
    }

    /** @return array<mixed> */
    private static function post(): array {
        $p = wp_unslash($_POST);   // nonce i oprávnění ověřuje guard()
        return is_array($p) ? $p : [];
    }

    private static function statusLabel(string $status): string {
        return match ($status) {
            'active'  => __('Aktivní', 'reals-social'),
            'expired' => __('Vypršelo – připojte znovu', 'reals-social'),
            default   => $status,
        };
    }

    private static function networkLabel(string $network): string {
        return match ($network) {
            'facebook'  => 'Facebook',
            'instagram' => 'Instagram',
            'tiktok'    => 'TikTok',
            'linkedin'  => 'LinkedIn',
            default     => $network,
        };
    }

    // ---------------------------------------------------------------- handlers

    public static function handleSaveApi(): void {
        self::guard('reals_save_api');
        $p = self::post();

        foreach (['meta_app_id', 'meta_config_id', 'tiktok_client_key', 'linkedin_client_id', 'linkedin_api_version'] as $key) {
            Options::setCredential($key, sanitize_text_field(self::str($p, $key)));
        }
        try {
            foreach (['meta_app_secret', 'tiktok_client_secret', 'linkedin_client_secret'] as $key) {
                $value = trim((string) preg_replace('/[^\x21-\x7E]/', '', self::str($p, $key)));
                if ($value !== '') {   // prázdné pole = ponechat uložené tajemství
                    Options::setSecret($key, $value);
                }
            }
        } catch (\RuntimeException $e) {
            self::back('accounts', 'error', $e->getMessage());
            return;
        }
        self::back('accounts', 'success', __('Přihlašovací údaje uloženy.', 'reals-social'));
    }

    public static function handleSaveDefaults(): void {
        self::guard('reals_save_defaults');
        $p = self::post();

        $privacy = self::str($p, 'tiktok_privacy');
        if (!isset(Options::TIKTOK_PRIVACY[$privacy])) {
            $privacy = 'SELF_ONLY';
        }
        Options::saveDefaults([
            'default_hashtags'       => sanitize_text_field(self::str($p, 'default_hashtags')),
            'caption_template'       => sanitize_textarea_field(self::str($p, 'caption_template')),
            'tiktok_privacy'           => $privacy,
            'tiktok_disable_comment'   => isset($p['tiktok_disable_comment']) ? 1 : 0,
            'linkedin_link_in_comment' => isset($p['linkedin_link_in_comment']) ? 1 : 0,
        ]);
        update_option('reals_enable_posts', isset($p['enable_posts']) ? '1' : '0');
        update_option('reals_delete_data_on_uninstall', isset($p['delete_data']) ? '1' : '0', false);
        self::back('defaults', 'success', __('Nastavení uloženo.', 'reals-social'));
    }

    public static function handleSlotAdd(): void {
        self::guard('reals_slot_add');
        $p    = self::post();
        $days = (isset($p['days']) && is_array($p['days'])) ? $p['days'] : [];
        $mask = SlotRepository::maskFromInput($days);
        $time = self::str($p, 'time');

        $accountId = absint(self::str($p, 'account_id'));
        if ($accountId > 0 && (new AccountRepository())->find($accountId) === null) {
            $accountId = 0;
        }
        if ($mask === 0 || !SlotRepository::isValidTime($time)) {
            self::back('slots', 'error', __('Vyberte alespoň jeden den a platný čas (HH:MM).', 'reals-social'));
            return;
        }
        (new SlotRepository())->add($accountId, $mask, $time);
        self::back('slots', 'success', __('Slot přidán.', 'reals-social'));
    }

    public static function handleSlotDelete(): void {
        self::guard('reals_slot_delete');
        (new SlotRepository())->delete(absint(self::str(self::post(), 'slot_id')));
        self::back('slots', 'success', __('Slot smazán.', 'reals-social'));
    }

    public static function handleDisconnect(): void {
        self::guard('reals_account_disconnect');
        $id   = absint(self::str(self::post(), 'account_id'));
        $repo = new AccountRepository();
        $acc  = $repo->find($id);
        if ($acc !== null) {
            if ($acc['network'] === 'tiktok') {
                $token = $repo->accessToken($acc);
                if ($token !== null) {
                    (new TikTokProvider())->revoke($token);
                }
            }
            $repo->delete($id);
        }
        self::back('accounts', 'success', __('Účet odpojen. Čekající úlohy tohoto účtu byly zrušeny.', 'reals-social'));
    }

    public static function handleRefresh(): void {
        self::guard('reals_account_refresh');
        try {
            $msg = TokenRefresher::refreshAccount(absint(self::str(self::post(), 'account_id')));
            self::back('accounts', 'success', $msg);
        } catch (\Throwable $e) {
            self::back('accounts', 'error', $e->getMessage());
        }
    }

    // ---------------------------------------------------------------- render

    public static function render(): void {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Nedostatečná oprávnění.', 'reals-social'), '', ['response' => 403]);
        }
        $tab = (isset($_GET['tab']) && is_string($_GET['tab'])) ? sanitize_key(wp_unslash($_GET['tab'])) : 'accounts';
        if (!isset(self::TABS[$tab])) {
            $tab = 'accounts';
        }

        echo '<div class="wrap"><h1>' . esc_html__('Reals – sociální sítě', 'reals-social') . '</h1>';
        foreach (Flash::consume(get_current_user_id()) as $f) {
            $type = in_array($f['type'], ['success', 'error', 'warning'], true) ? $f['type'] : 'info';
            echo '<div class="notice notice-' . esc_attr($type) . ' is-dismissible"><p>' . esc_html($f['msg']) . '</p></div>';
        }
        echo '<nav class="nav-tab-wrapper">';
        foreach (self::TABS as $key => $label) {
            printf(
                '<a href="%s" class="nav-tab%s">%s</a>',
                esc_url(self::url($key)),
                $key === $tab ? ' nav-tab-active' : '',
                esc_html__($label, 'reals-social')
            );
        }
        echo '</nav>';

        match ($tab) {
            'slots'    => self::renderSlots(),
            'defaults' => self::renderDefaults(),
            default    => self::renderAccounts(),
        };
        echo '</div>';
    }

    private static function formOpen(string $action): void {
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="' . esc_attr($action) . '">';
        wp_nonce_field($action);
    }

    private static function secretField(string $name, string $label): void {
        $src = Options::secretSource($name);
        echo '<tr><th scope="row"><label for="' . esc_attr($name) . '">' . esc_html($label) . '</label></th><td>';
        if ($src === 'constant') {
            echo '<em>' . esc_html__('Nastaveno konstantou v wp-config.php.', 'reals-social') . '</em>';
        } else {
            printf(
                '<input type="password" class="regular-text" id="%1$s" name="%1$s" value="" autocomplete="new-password" placeholder="%2$s">',
                esc_attr($name),
                esc_attr($src === 'db' ? '•••••••• (uloženo – nechte prázdné pro zachování)' : '')
            );
        }
        echo '</td></tr>';
    }

    private static function textField(string $name, string $label, string $value, string $help = ''): void {
        printf(
            '<tr><th scope="row"><label for="%1$s">%2$s</label></th><td><input type="text" class="regular-text" id="%1$s" name="%1$s" value="%3$s">%4$s</td></tr>',
            esc_attr($name),
            esc_html($label),
            esc_attr($value),
            $help !== '' ? '<p class="description">' . esc_html($help) . '</p>' : ''
        );
    }

    private static function renderAccounts(): void {
        $meta   = Options::meta();
        $tiktok = Options::tiktok();
        $li     = Options::linkedin();
        $redirect = OAuthController::redirectUri();

        echo '<h2>' . esc_html__('Přihlašovací údaje aplikací', 'reals-social') . '</h2>';
        if (!is_ssl() || !str_starts_with($redirect, 'https://')) {
            echo '<div class="notice notice-warning inline"><p>' . esc_html__('Web neběží na HTTPS. Meta i TikTok pro živé aplikace vyžadují HTTPS redirect URI.', 'reals-social') . '</p></div>';
        }
        if (str_contains($redirect, '?')) {
            echo '<div class="notice notice-warning inline"><p>' . esc_html__('Na webu nejsou zapnutá hezká trvalé odkazy – redirect URI obsahuje query string a TikTok jej nemusí přijmout. Zapněte Nastavení → Trvalé odkazy.', 'reals-social') . '</p></div>';
        }

        self::formOpen('reals_save_api');
        echo '<table class="form-table" role="presentation">';
        echo '<tr><th scope="row">' . esc_html__('Redirect URI', 'reals-social') . '</th><td>'
            . '<input type="text" class="large-text code" readonly value="' . esc_attr($redirect) . '" onfocus="this.select()">'
            . '<p class="description">' . esc_html__('Tuto adresu zadejte v Meta aplikaci (Valid OAuth Redirect URIs). Pro TikTok v klientském režimu není potřeba – používá se centrální broker.', 'reals-social') . '</p></td></tr>';
        self::textField('meta_app_id', 'Meta App ID', $meta['meta_app_id']);
        self::secretField('meta_app_secret', 'Meta App Secret');
        self::textField('meta_config_id', 'Meta Configuration ID (volitelné)', $meta['meta_config_id'], 'Jen pro Facebook Login for Business. Pokud je vyplněno, oprávnění se berou z konfigurace.');
        $li = Options::linkedin();
        self::textField('linkedin_client_id', 'LinkedIn Client ID', $li['client_id']);
        self::secretField('linkedin_client_secret', 'LinkedIn Client Secret');
        self::textField('linkedin_api_version', 'LinkedIn API Version (YYYYMM)', $li['api_version'], 'Např. 202610 – hlavička Linkedin-Version');
        echo '</table>';

        // TikTok: výchozí = broker; vlastní klíče jen v „Pokročilé“.
        $tiktokBroker = \Reals\Auth\TikTokBroker::isClientMode();
        $isBrokerSrv  = \Reals\Auth\TikTokBroker::isBrokerServer();
        echo '<h3>' . esc_html__('TikTok', 'reals-social') . '</h3>';
        if ($tiktokBroker) {
            echo '<div class="notice notice-info inline"><p>'
                . esc_html__('TikTok se připojuje přes centrální OAuth broker (mystriks.eu). Nemusíte vyplňovat Client Key ani Client Secret.', 'reals-social')
                . '</p></div>';
        } elseif ($isBrokerSrv) {
            echo '<div class="notice notice-success inline"><p>'
                . esc_html__('Tento web funguje jako TikTok OAuth broker (má uložený Client Secret). Cizí instalace pluginu se mohou autorizovat přes něj.', 'reals-social')
                . ' <code>' . esc_html(\Reals\Auth\TikTokBroker::brokerCallbackUri()) . '</code>'
                . '</p></div>';
        }
        echo '<details style="margin:12px 0"' . ($isBrokerSrv || $tiktok['client_key'] !== '' ? ' open' : '') . '>';
        echo '<summary style="cursor:pointer;font-weight:600">' . esc_html__('Pokročilé / Vlastní API klíče (volitelné)', 'reals-social') . '</summary>';
        echo '<table class="form-table" role="presentation">';
        self::textField('tiktok_client_key', 'TikTok Client Key', $tiktok['client_key'], 'Vyplňte jen pokud provozujete vlastní TikTok aplikaci (broker server).');
        self::secretField('tiktok_client_secret', 'TikTok Client Secret');
        echo '</table>';
        echo '<p class="description">' . esc_html__('Bez vlastního secretu plugin používá bezpečný centrální broker. Secret nikdy nesdílejte s koncovými weby.', 'reals-social') . '</p>';
        echo '</details>';

        submit_button(__('Uložit údaje', 'reals-social'));
        echo '</form>';

        echo '<h2>' . esc_html__('Připojené účty', 'reals-social') . '</h2>';
        $metaOk   = $meta['meta_app_id'] !== '' && $meta['meta_app_secret'] !== '';
        $tiktokOk = (new \Reals\Auth\TikTokProvider())->isConfigured();
        $liOk = $li['client_id'] !== '' && $li['client_secret'] !== '';
        foreach ([
            'meta' => [__('Připojit Facebook + Instagram', 'reals-social'), $metaOk],
            'tiktok' => [__('Připojit TikTok účet', 'reals-social'), $tiktokOk],
            'linkedin' => [__('Připojit LinkedIn profil', 'reals-social'), $liOk],
        ] as $net => [$label, $ok]) {
            $url = wp_nonce_url(admin_url('admin-post.php?action=reals_oauth_start&network=' . $net), 'reals_oauth_start');
            printf(
                '<a href="%s" class="button button-primary%s" style="margin-right:8px">%s</a>',
                esc_url($url),
                $ok ? '' : ' disabled',
                esc_html($label)
            );
        }
        if ($tiktokOk && $tiktokBroker) {
            echo '<p class="description">' . esc_html__('TikTok: po kliknutí budete přesměrováni na mystriks.eu (OAuth broker) a po autorizaci zpět sem.', 'reals-social') . '</p>';
        }
        if (!$metaOk) {
            echo '<p class="description">' . esc_html__('Meta tlačítko je aktivní po uložení App ID a App Secret.', 'reals-social') . '</p>';
        }

        $repo = new AccountRepository();
        $rows = $repo->all();
        echo '<table class="widefat striped" style="margin-top:12px"><thead><tr>'
            . '<th>' . esc_html__('Síť', 'reals-social') . '</th><th>' . esc_html__('Účet', 'reals-social') . '</th><th>ID</th>'
            . '<th>' . esc_html__('Stav', 'reals-social') . '</th><th>' . esc_html__('Platnost', 'reals-social') . '</th><th></th></tr></thead><tbody>';
        if ($rows === []) {
            echo '<tr><td colspan="6">' . esc_html__('Zatím není připojen žádný účet.', 'reals-social') . '</td></tr>';
        }
        foreach ($rows as $row) {
            $m   = $repo->meta($row);
            $exp = $repo->expiresAtTs($row);
            if ($row['network'] === 'tiktok') {
                $r = (int) ($m['refresh_expires_at'] ?? 0);
                $validity = $r > 0 ? sprintf(__('připojení do %s (token se obnovuje automaticky)', 'reals-social'), wp_date('j. n. Y', $r)) : '–';
            } else {
                $validity = $exp !== null ? wp_date('j. n. Y H:i', $exp) : __('bez expirace', 'reals-social');
            }
            echo '<tr><td>' . esc_html(self::networkLabel((string) $row['network'])) . '</td>'
                . '<td>' . esc_html((string) $row['label']) . '</td>'
                . '<td><code>' . esc_html((string) $row['external_id']) . '</code></td>'
                . '<td>' . esc_html(self::statusLabel((string) $row['status'])) . '</td>'
                . '<td>' . esc_html($validity) . '</td><td>';
            foreach (['reals_account_refresh' => __('Zkontrolovat / obnovit', 'reals-social'), 'reals_account_disconnect' => __('Odpojit', 'reals-social')] as $action => $btn) {
                self::formOpen($action);
                echo '<input type="hidden" name="account_id" value="' . esc_attr((string) (int) $row['id']) . '">';
                echo '<button type="submit" class="button button-small"'
                    . ($action === 'reals_account_disconnect' ? ' onclick="return confirm(\'' . esc_js(__('Opravdu odpojit účet?', 'reals-social')) . '\')"' : '')
                    . '>' . esc_html($btn) . '</button></form> ';
            }
            echo '</td></tr>';
        }
        echo '</tbody></table>';
    }

    private static function renderSlots(): void {
        $repo     = new SlotRepository();
        $accounts = new AccountRepository();
        $byId     = [];
        foreach ($accounts->all() as $a) {
            $byId[(int) $a['id']] = self::networkLabel((string) $a['network']) . ' – ' . (string) $a['label'];
        }

        echo '<h2>' . esc_html__('Denní sloty publikování', 'reals-social') . '</h2>';
        echo '<p>' . esc_html(sprintf(
            __('Příspěvky zařazené do fronty se publikují v nejbližším volném slotu. Časy jsou v časové zóně webu (%s).', 'reals-social'),
            wp_timezone_string()
        )) . '</p>';

        self::formOpen('reals_slot_add');
        echo '<table class="form-table" role="presentation">';
        echo '<tr><th scope="row">' . esc_html__('Dny v týdnu', 'reals-social') . '</th><td>';
        foreach (SlotRepository::DAYS as $bit => $name) {
            printf(
                '<label style="margin-right:12px"><input type="checkbox" name="days[]" value="%d" checked> %s</label>',
                $bit,
                esc_html($name)
            );
        }
        echo '</td></tr>';
        echo '<tr><th scope="row"><label for="reals_time">' . esc_html__('Čas', 'reals-social') . '</label></th>'
            . '<td><input type="time" id="reals_time" name="time" required value="18:00"></td></tr>';
        echo '<tr><th scope="row"><label for="reals_slot_account">' . esc_html__('Účet', 'reals-social') . '</label></th><td>'
            . '<select id="reals_slot_account" name="account_id"><option value="0">' . esc_html__('Všechny účty', 'reals-social') . '</option>';
        foreach ($byId as $id => $label) {
            echo '<option value="' . esc_attr((string) $id) . '">' . esc_html($label) . '</option>';
        }
        echo '</select></td></tr></table>';
        submit_button(__('Přidat slot', 'reals-social'));
        echo '</form>';

        $slots = $repo->all();
        echo '<table class="widefat striped"><thead><tr><th>' . esc_html__('Čas', 'reals-social') . '</th><th>'
            . esc_html__('Dny', 'reals-social') . '</th><th>' . esc_html__('Účet', 'reals-social') . '</th><th></th></tr></thead><tbody>';
        if ($slots === []) {
            echo '<tr><td colspan="4">' . esc_html__('Zatím žádné sloty.', 'reals-social') . '</td></tr>';
        }
        foreach ($slots as $s) {
            $acc = (int) $s['account_id'];
            echo '<tr><td><strong>' . esc_html((string) $s['time_of_day']) . '</strong></td>'
                . '<td>' . esc_html(SlotRepository::label((int) $s['weekdays'])) . '</td>'
                . '<td>' . esc_html($acc === 0 ? __('Všechny účty', 'reals-social') : ($byId[$acc] ?? __('(odpojený účet)', 'reals-social'))) . '</td><td>';
            self::formOpen('reals_slot_delete');
            echo '<input type="hidden" name="slot_id" value="' . esc_attr((string) (int) $s['id']) . '">'
                . '<button type="submit" class="button button-small">' . esc_html__('Smazat', 'reals-social') . '</button></form>';
            echo '</td></tr>';
        }
        echo '</tbody></table>';
    }

    private static function renderDefaults(): void {
        $d = Options::defaults();
        self::formOpen('reals_save_defaults');
        echo '<table class="form-table" role="presentation">';
        self::textField('default_hashtags', 'Výchozí hashtagy', (string) $d['default_hashtags'], 'Oddělené mezerou, např. #reels #novinky');

        echo '<tr><th scope="row"><label for="caption_template">' . esc_html__('Šablona popisku', 'reals-social') . '</label></th><td>'
            . '<textarea id="caption_template" name="caption_template" rows="6" class="large-text code">' . esc_textarea((string) $d['caption_template']) . '</textarea>'
            . '<p class="description">' . esc_html__('Tagy: {title} {excerpt} {url} {hashtags}. Délka se před odesláním ořízne podle limitu dané sítě.', 'reals-social') . '</p></td></tr>';

        printf(
            '<tr><th scope="row">%s</th><td><label><input type="checkbox" name="linkedin_link_in_comment" value="1"%s> %s</label><p class="description">%s</p></td></tr>',
            esc_html__('LinkedIn – odkaz do 1. komentáře', 'reals-social'),
            checked((int) ($d['linkedin_link_in_comment'] ?? 1), 1, false),
            esc_html__('Vložit URL článku do prvního komentáře (vyšší organický dosah)', 'reals-social'),
            esc_html__('Výchozí pro LinkedIn osobní profil.', 'reals-social')
        );
        echo '<tr><th scope="row"><label for="tiktok_privacy">' . esc_html__('TikTok – výchozí soukromí', 'reals-social') . '</label></th><td><select id="tiktok_privacy" name="tiktok_privacy">';
        foreach (Options::TIKTOK_PRIVACY as $value => $label) {
            printf('<option value="%s"%s>%s</option>', esc_attr($value), selected((string) $d['tiktok_privacy'], $value, false), esc_html($label));
        }
        echo '</select><p class="description">' . esc_html__('Neauditovaná TikTok aplikace smí publikovat pouze soukromě.', 'reals-social') . '</p></td></tr>';

        printf(
            '<tr><th scope="row">%s</th><td><label><input type="checkbox" name="tiktok_disable_comment" value="1"%s> %s</label></td></tr>',
            esc_html__('TikTok – komentáře', 'reals-social'),
            checked((int) $d['tiktok_disable_comment'], 1, false),
            esc_html__('Zakázat komentáře', 'reals-social')
        );
        printf(
            '<tr><th scope="row">%s</th><td><label><input type="checkbox" name="enable_posts" value="1"%s> %s</label></td></tr>',
            esc_html__('Standardní příspěvky', 'reals-social'),
            checked(get_option('reals_enable_posts'), '1', false),
            esc_html__('Povolit publikování i u běžných příspěvků (post)', 'reals-social')
        );
        printf(
            '<tr><th scope="row">%s</th><td><label><input type="checkbox" name="delete_data" value="1"%s> %s</label></td></tr>',
            esc_html__('Odinstalace', 'reals-social'),
            checked(get_option('reals_delete_data_on_uninstall'), '1', false),
            esc_html__('Při odinstalaci pluginu smazat tabulky a nastavení', 'reals-social')
        );
        echo '</table>';
        submit_button(__('Uložit nastavení', 'reals-social'));
        echo '</form>';
    }
}
