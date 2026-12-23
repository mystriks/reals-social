<?php
declare(strict_types=1);

namespace Reals\Admin;

/** Jednorázové zprávy pro administraci (uložené per uživatel, funguje i po OAuth přesměrování). */
final class Flash {
    private static function key(int $userId): string {
        return 'reals_flash_' . $userId;
    }

    /** @param 'success'|'error'|'warning' $type */
    public static function add(int $userId, string $type, string $message): void {
        $list = get_transient(self::key($userId));
        $list = is_array($list) ? $list : [];
        $list[] = ['type' => $type, 'msg' => $message];
        set_transient(self::key($userId), array_slice($list, -5), 300);
    }

    /** @return list<array{type:string,msg:string}> */
    public static function consume(int $userId): array {
        $list = get_transient(self::key($userId));
        delete_transient(self::key($userId));
        return is_array($list) ? array_values($list) : [];
    }
}
