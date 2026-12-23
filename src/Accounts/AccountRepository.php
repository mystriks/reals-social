<?php
declare(strict_types=1);

namespace Reals\Accounts;

use Reals\Crypto\TokenVault;
use Reals\Database\Schema;

/** Přístup k tabulce reals_accounts. Tokeny se ukládají výhradně šifrované. */
final class AccountRepository {
    private const PUBLIC_COLS = 'id, network, external_id, label, expires_at, scopes, status, meta, created_at, updated_at';

    /**
     * @param array<string,mixed> $meta
     * @throws \RuntimeException pokud selže šifrování
     */
    public function upsert(
        string $network,
        string $externalId,
        string $label,
        string $accessToken,
        ?string $refreshToken,
        ?int $expiresAt,
        string $scopes,
        array $meta = []
    ): int {
        global $wpdb;
        $t   = Schema::table('accounts');
        $now = gmdate('Y-m-d H:i:s');

        $data = [
            'label'             => $label,
            'access_token_enc'  => TokenVault::encrypt($accessToken),
            'refresh_token_enc' => ($refreshToken !== null && $refreshToken !== '') ? TokenVault::encrypt($refreshToken) : null,
            'expires_at'        => $expiresAt !== null ? gmdate('Y-m-d H:i:s', $expiresAt) : null,
            'scopes'            => $scopes,
            'status'            => 'active',
            'meta'              => wp_json_encode($meta) ?: '{}',
            'updated_at'        => $now,
        ];

        $existing = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM $t WHERE network = %s AND external_id = %s",
            $network,
            $externalId
        ));
        if ($existing > 0) {
            $wpdb->update($t, $data, ['id' => $existing]);
            return $existing;
        }
        $wpdb->insert($t, $data + ['network' => $network, 'external_id' => $externalId, 'created_at' => $now]);
        return (int) $wpdb->insert_id;
    }

    /** @return list<array<string,mixed>> bez tokenů */
    public function all(): array {
        global $wpdb;
        $t = Schema::table('accounts');
        $rows = $wpdb->get_results("SELECT " . self::PUBLIC_COLS . " FROM $t ORDER BY network, label", ARRAY_A);
        return is_array($rows) ? array_values($rows) : [];
    }

    /** @return list<array<string,mixed>> aktivní účty včetně zašifrovaných tokenů */
    public function active(): array {
        global $wpdb;
        $t = Schema::table('accounts');
        $rows = $wpdb->get_results("SELECT * FROM $t WHERE status = 'active'", ARRAY_A);
        return is_array($rows) ? array_values($rows) : [];
    }

    /** @return array<string,mixed>|null včetně zašifrovaných tokenů */
    public function find(int $id): ?array {
        global $wpdb;
        $t = Schema::table('accounts');
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM $t WHERE id = %d", $id), ARRAY_A);
        return is_array($row) ? $row : null;
    }

    public function countByStatus(string $status): int {
        global $wpdb;
        $t = Schema::table('accounts');
        return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $t WHERE status = %s", $status));
    }

    /** @param array<string,mixed> $row */
    public function accessToken(array $row): ?string {
        $enc = (string) ($row['access_token_enc'] ?? '');
        return $enc === '' ? null : TokenVault::decrypt($enc);
    }

    /** @param array<string,mixed> $row */
    public function refreshToken(array $row): ?string {
        $enc = (string) ($row['refresh_token_enc'] ?? '');
        return $enc === '' ? null : TokenVault::decrypt($enc);
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    public function meta(array $row): array {
        $m = json_decode((string) ($row['meta'] ?? ''), true);
        return is_array($m) ? $m : [];
    }

    /** @param array<string,mixed> $row */
    public function expiresAtTs(array $row): ?int {
        $v = (string) ($row['expires_at'] ?? '');
        if ($v === '') {
            return null;
        }
        $ts = strtotime($v . ' UTC');
        return $ts === false ? null : $ts;
    }

    /**
     * Uloží nové tokeny (po obnově). Refresh token se u TikToku rotuje, proto se vždy přepisuje.
     * @param array<string,mixed> $metaMerge
     */
    public function updateTokens(int $id, string $accessToken, ?string $refreshToken, ?int $expiresAt, array $metaMerge = []): void {
        global $wpdb;
        $t   = Schema::table('accounts');
        $row = $this->find($id);
        if ($row === null) {
            return;
        }
        $data = [
            'access_token_enc' => TokenVault::encrypt($accessToken),
            'expires_at'       => $expiresAt !== null ? gmdate('Y-m-d H:i:s', $expiresAt) : null,
            'status'           => 'active',
            'meta'             => wp_json_encode(array_merge($this->meta($row), $metaMerge)) ?: '{}',
            'updated_at'       => gmdate('Y-m-d H:i:s'),
        ];
        if ($refreshToken !== null && $refreshToken !== '') {
            $data['refresh_token_enc'] = TokenVault::encrypt($refreshToken);
        }
        $wpdb->update($t, $data, ['id' => $id]);
    }

    /** @param array<string,mixed> $metaMerge */
    public function updateExpiry(int $id, ?int $expiresAt, array $metaMerge = []): void {
        global $wpdb;
        $row = $this->find($id);
        if ($row === null) {
            return;
        }
        $wpdb->update(Schema::table('accounts'), [
            'expires_at' => $expiresAt !== null ? gmdate('Y-m-d H:i:s', $expiresAt) : null,
            'meta'       => wp_json_encode(array_merge($this->meta($row), $metaMerge)) ?: '{}',
            'updated_at' => gmdate('Y-m-d H:i:s'),
        ], ['id' => $id]);
    }

    public function setStatus(int $id, string $status): void {
        global $wpdb;
        $wpdb->update(Schema::table('accounts'), [
            'status'     => $status,
            'updated_at' => gmdate('Y-m-d H:i:s'),
        ], ['id' => $id]);
    }

    public function delete(int $id): void {
        global $wpdb;
        $jobs = Schema::table('jobs');
        $wpdb->query($wpdb->prepare(
            "UPDATE $jobs SET status = 'error', last_error_code = 'ACCOUNT_REMOVED', updated_at = %s
             WHERE account_id = %d AND status IN ('queued','processing')",
            gmdate('Y-m-d H:i:s'),
            $id
        ));
        $wpdb->delete(Schema::table('accounts'), ['id' => $id]);
    }
}
