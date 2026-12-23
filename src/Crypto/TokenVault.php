<?php
declare(strict_types=1);
namespace Reals\Crypto;

/**
 * Symetrické šifrování tokenů a tajemství (AES-256-GCM).
 * Klíč se odvozuje přes HKDF z AUTH_KEY + SECURE_AUTH_SALT.
 * Formát uložené hodnoty: "v1:" . base64( IV[12] . TAG[16] . CIPHERTEXT )
 */
final class TokenVault {
    private const CIPHER  = 'aes-256-gcm';
    private const VERSION = 'v1';

    public static function isAvailable(): bool {
        return extension_loaded('openssl')
            && in_array(self::CIPHER, openssl_get_cipher_methods(), true)
            && defined('AUTH_KEY') && defined('SECURE_AUTH_SALT')
            && strlen((string) AUTH_KEY . (string) SECURE_AUTH_SALT) >= 32;
    }

    private static function key(): string {
        if (!self::isAvailable()) {
            throw new \RuntimeException('Šifrování není dostupné (openssl / WP salts).');
        }
        return hash_hkdf('sha256', AUTH_KEY . SECURE_AUTH_SALT, 32, 'reals-social-token-vault');
    }

    public static function encrypt(string $plain): string {
        $iv  = random_bytes(12);
        $tag = '';
        $ct  = openssl_encrypt($plain, self::CIPHER, self::key(), OPENSSL_RAW_DATA, $iv, $tag, '', 16);
        if ($ct === false || strlen($tag) !== 16) {
            throw new \RuntimeException('Šifrování selhalo.');
        }
        return self::VERSION . ':' . base64_encode($iv . $tag . $ct);
    }

    /**
     * Vrací null, pokud hodnotu nelze dešifrovat (poškozená data nebo změněné WP salts).
     * Volající pak označí účet jako „expired“ a vyzve k novému připojení.
     */
    public static function decrypt(string $stored): ?string {
        if (!self::isAvailable()) {
            return null;
        }
        $parts = explode(':', $stored, 2);
        if (count($parts) !== 2 || $parts[0] !== self::VERSION) {
            return null;
        }
        $raw = base64_decode($parts[1], true);
        if ($raw === false || strlen($raw) < 29) {
            return null;
        }
        $pt = openssl_decrypt(
            substr($raw, 28), self::CIPHER, self::key(), OPENSSL_RAW_DATA,
            substr($raw, 0, 12), substr($raw, 12, 16)
        );
        return $pt === false ? null : $pt;
    }
}
