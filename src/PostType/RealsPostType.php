<?php
declare(strict_types=1);
namespace Reals\PostType;

/** CPT „reals“ + registrace meta polí. */
final class RealsPostType {
    public const SLUG = 'reals';

    /** Typy příspěvků, na které se plugin napojuje. */
    public static function supportedPostTypes(): array {
        $types = [self::SLUG];
        if (get_option('reals_enable_posts') === '1') {
            $types[] = 'post';
        }
        return apply_filters('reals_supported_post_types', $types);
    }

    public static function register(): void {
        register_post_type(self::SLUG, [
            'labels' => [
                'name'          => __('Reals', 'reals-social'),
                'singular_name' => __('Real', 'reals-social'),
                'add_new_item'  => __('Přidat nový Real', 'reals-social'),
                'edit_item'     => __('Upravit Real', 'reals-social'),
                'menu_name'     => __('Reals', 'reals-social'),
            ],
            'public'        => true,
            'has_archive'   => true,
            'show_in_rest'  => true,           // blokový editor
            'menu_icon'     => 'dashicons-video-alt3',
            'menu_position' => 25,
            'supports'      => ['title', 'editor', 'excerpt', 'thumbnail'],
            'rewrite'       => ['slug' => 'reals'],
        ]);

        foreach (self::supportedPostTypes() as $type) {
            self::registerMeta($type);
        }
    }

    private static function registerMeta(string $type): void {
        $auth = static fn() => current_user_can('edit_posts');

        // show_in_rest: Gutenberg uloží meta ve stejném requestu jako publish → auto-fronta funguje.
        register_post_meta($type, '_reals_video_id', [
            'type'              => 'integer',
            'single'            => true,
            'default'           => 0,
            'sanitize_callback' => 'absint',
            'auth_callback'     => $auth,
            'show_in_rest'      => true,
        ]);

        register_post_meta($type, '_reals_slides', [
            'type'              => 'array',
            'single'            => true,
            'default'           => [],
            'sanitize_callback' => static function ($v) {
                $ids = array_values(array_filter(array_map('absint', (array) $v)));
                return array_slice($ids, 0, 35);
            },
            'auth_callback'     => $auth,
            'show_in_rest'      => [
                'schema' => [
                    'type'  => 'array',
                    'items' => ['type' => 'integer'],
                ],
            ],
        ]);

        register_post_meta($type, '_reals_hashtags', [
            'type'              => 'string',
            'single'            => true,
            'default'           => '',
            'sanitize_callback' => 'sanitize_text_field',
            'auth_callback'     => $auth,
            'show_in_rest'      => true,
        ]);

        foreach (['facebook', 'instagram', 'tiktok', 'linkedin'] as $net) {
            register_post_meta($type, "_reals_caption_$net", [
                'type'              => 'string',
                'single'            => true,
                'default'           => '',
                'sanitize_callback' => 'sanitize_textarea_field',
                'auth_callback'     => $auth,
                'show_in_rest'      => true,
            ]);
        }

        register_post_meta($type, '_reals_account_ids', [
            'type'              => 'array',
            'single'            => true,
            'default'           => [],
            'sanitize_callback' => static function ($v) {
                return array_values(array_filter(array_map('absint', (array) $v)));
            },
            'auth_callback'     => $auth,
            'show_in_rest'      => [
                'schema' => [
                    'type'  => 'array',
                    'items' => ['type' => 'integer'],
                ],
            ],
        ]);
        register_post_meta($type, '_reals_schedule_mode', [
            'type'              => 'string',
            'single'            => true,
            'default'           => 'immediate',
            'sanitize_callback' => 'sanitize_key',
            'auth_callback'     => $auth,
            'show_in_rest'      => true,
        ]);
        register_post_meta($type, '_reals_schedule_delay', [
            'type'              => 'integer',
            'single'            => true,
            'default'           => 30,
            'sanitize_callback' => 'absint',
            'auth_callback'     => $auth,
            'show_in_rest'      => true,
        ]);
        register_post_meta($type, '_reals_li_link_in_comment', [
            'type'              => 'integer',
            'single'            => true,
            'default'           => 1,
            'sanitize_callback' => 'absint',
            'auth_callback'     => $auth,
            'show_in_rest'      => true,
        ]);
        register_post_meta($type, '_reals_schedule_exact', [
            'type'              => 'string',
            'single'            => true,
            'default'           => '',
            'sanitize_callback' => 'sanitize_text_field',
            'auth_callback'     => $auth,
            'show_in_rest'      => true,
        ]);
    }
}
