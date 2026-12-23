<?php
declare(strict_types=1);

namespace Reals\Slots;

use Reals\Database\Schema;

/** Denní sloty fronty. weekdays = bitová maska (Po=1 … Ne=64, 127 = každý den). */
final class SlotRepository {
    public const DAYS = [1 => 'Po', 2 => 'Út', 4 => 'St', 8 => 'Čt', 16 => 'Pá', 32 => 'So', 64 => 'Ne'];

    /** @param array<mixed> $days hodnoty z checkboxů */
    public static function maskFromInput(array $days): int {
        $mask = 0;
        foreach ($days as $d) {
            $bit = (int) $d;
            if (isset(self::DAYS[$bit])) {
                $mask |= $bit;
            }
        }
        return $mask;
    }

    public static function label(int $mask): string {
        if ($mask === 127) {
            return 'Každý den';
        }
        $out = [];
        foreach (self::DAYS as $bit => $name) {
            if (($mask & $bit) !== 0) {
                $out[] = $name;
            }
        }
        return implode(', ', $out);
    }

    public static function isValidTime(string $time): bool {
        return preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time) === 1;
    }

    /** @return list<array<string,mixed>> */
    public function all(): array {
        global $wpdb;
        $t = Schema::table('slots');
        $rows = $wpdb->get_results("SELECT * FROM $t ORDER BY time_of_day ASC, id ASC", ARRAY_A);
        return is_array($rows) ? array_values($rows) : [];
    }

    public function add(int $accountId, int $weekdays, string $time): bool {
        global $wpdb;
        if ($weekdays < 1 || $weekdays > 127 || !self::isValidTime($time)) {
            return false;
        }
        return $wpdb->insert(Schema::table('slots'), [
            'account_id'  => max(0, $accountId),
            'weekdays'    => $weekdays,
            'time_of_day' => $time,
            'active'      => 1,
        ]) !== false;
    }

    public function delete(int $id): void {
        global $wpdb;
        $wpdb->delete(Schema::table('slots'), ['id' => $id]);
    }
}
