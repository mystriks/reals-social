<?php
declare(strict_types=1);

namespace Reals;

use Reals\Database\Schema;
use Reals\PostType\RealsPostType;

final class Activator
{
    public const CAP_PUBLISH = 'reals_publish_social';

    public static function activate(): void
    {
        Schema::install();
        RealsPostType::register();
        self::registerCapabilities();
        flush_rewrite_rules();
    }

    public static function deactivate(): void
    {
        if (function_exists('as_unschedule_all_actions')) {
            as_unschedule_all_actions('', [], Plugin::AS_GROUP);
        }
        flush_rewrite_rules();
    }

    /** Capability pro odesílání na sítě – výchozí pro editor + administrator. */
    public static function registerCapabilities(): void
    {
        foreach (['administrator', 'editor'] as $roleName) {
            $role = get_role($roleName);
            if ($role !== null && !$role->has_cap(self::CAP_PUBLISH)) {
                $role->add_cap(self::CAP_PUBLISH);
            }
        }
    }
}
