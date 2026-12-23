<?php
declare(strict_types=1);

namespace Reals\Settings;

use Reals\Crypto\TokenVault;

/**
 * Typovaný přístup k nastavení. Tajemství (App Secret, Client Secret) se ukládají šifrovaně,
 * případně je lze definovat konstantou v wp-config.php (má přednost):
 *   REALS_META_APP_SECRET, REALS_TIKTOK_CLIENT_SECRET
 */
final class Options {
    private const CRED     = 'reals_credentials';
    private const DEFAULTS = 'reals_defaults';

    private const PLAIN_KEYS  = [
        'meta_app_id',
        'meta_config_id',
        'tiktok_client_key',
        'linkedin_client_id',
        'linkedin_api_version',
    ];
    private const SECRET_KEYS = [
        'meta_app_secret'         => 'REALS_META_APP_SECRET',
        'tiktok_client_secret'    => 'REALS_TIKTOK_CLIENT_SECRET',
        'linkedin_client_secret'  => 'REALS_LINKEDIN_CLIENT_SECRET',
    ];

    public const TIKTOK_PRIVACY = [
        'SELF_ONLY'            => 'Jen já (povinné pro neauditované aplikace)',
        'MUTUAL_FOLLOW_FRIENDS'=> 'Přátelé (vzájemné sledování)',
        'FOLLOWER_OF_CREATOR'  => 'Moji sledující',
        'PUBLIC_TO_EVERYONE'   => 'Veřejně',
    ];

    /** @return array<string,mixed> */
    private static function stored(string $option): array {
        $v = get_option($option, []);
        return is_array($v) ? $v : [];
    }

    public static function credential(string $key): string {
        if (!in_array($key, self::PLAIN_KEYS, true)) {
            return '';
        }
        return (string) (self::stored(self::CRED)[$key] ?? '');
    }

    public static function setCredential(string $key, string $value): void {
        if (!in_array($key, self::PLAIN_KEYS, true)) {
            return;
        }
        $all = self::stored(self::CRED);
        $all[$key] = $value;
        update_option(self::CRED, $all, false);
    }

    public static function secret(string $name): string {
        if (!isset(self::SECRET_KEYS[$name])) {
            return '';
        }
        $const = self::SECRET_KEYS[$name];
        if (defined($const) && is_string(constant($const)) && constant($const) !== '') {
            return (string) constant($const);
        }
        $enc = (string) (self::stored(self::CRED)[$name . '_enc'] ?? '');
        return $enc === '' ? '' : (TokenVault::decrypt($enc) ?? '');
    }

    /** @return 'constant'|'db'|'none' */
    public static function secretSource(string $name): string {
        if (!isset(self::SECRET_KEYS[$name])) {
            return 'none';
        }
        $const = self::SECRET_KEYS[$name];
        if (defined($const) && is_string(constant($const)) && constant($const) !== '') {
            return 'constant';
        }
        return ((string) (self::stored(self::CRED)[$name . '_enc'] ?? '')) !== '' ? 'db' : 'none';
    }

    /** @throws \RuntimeException pokud nelze šifrovat */
    public static function setSecret(string $name, string $value): void {
        if (!isset(self::SECRET_KEYS[$name])) {
            return;
        }
        $all = self::stored(self::CRED);
        $all[$name . '_enc'] = TokenVault::encrypt($value);
        update_option(self::CRED, $all, false);
    }

    /** @return array{meta_app_id:string,meta_app_secret:string,meta_config_id:string} */
    public static function meta(): array {
        return [
            'meta_app_id'     => self::credential('meta_app_id'),
            'meta_app_secret' => self::secret('meta_app_secret'),
            'meta_config_id'  => self::credential('meta_config_id'),
        ];
    }

    /** @return array{client_key:string,client_secret:string} */
    public static function tiktok(): array {
        return [
            'client_key'    => self::credential('tiktok_client_key'),
            'client_secret' => self::secret('tiktok_client_secret'),
        ];
    }

    /** @return array{client_id:string,client_secret:string,api_version:string} */
    public static function linkedin(): array {
        $ver = self::credential('linkedin_api_version');
        return [
            'client_id'     => self::credential('linkedin_client_id'),
            'client_secret' => self::secret('linkedin_client_secret'),
            'api_version'   => $ver !== '' ? $ver : '202610',
        ];
    }

    /** @return array<string,mixed> */
    public static function defaults(): array {
        $d = [
            'default_hashtags'         => '',
            'caption_template'         => "{title}\n\n{excerpt}\n\n{url}\n\n{hashtags}",
            'tiktok_privacy'           => 'SELF_ONLY',
            'tiktok_disable_comment'   => 0,
            'tiktok_disable_duet'      => 0,
            'linkedin_link_in_comment' => 1,
            'linkedin_max_hashtags'    => 5,
        ];
        $merged = array_merge($d, self::stored(self::DEFAULTS));
        if (!isset($merged['caption_template']) || trim((string) $merged['caption_template']) === '') {
            $merged['caption_template'] = $d['caption_template'];
        }
        return $merged;
    }

    /** @param array<string,mixed> $values */
    public static function saveDefaults(array $values): void {
        update_option(self::DEFAULTS, $values, false);
    }
}
