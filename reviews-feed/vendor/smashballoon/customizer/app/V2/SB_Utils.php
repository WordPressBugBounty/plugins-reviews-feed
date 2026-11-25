<?php

namespace Smashballoon\Customizer\V2;

/**
 * Class SB Utils
 * Class to create
 *
 * @since 1.0
 */
if (!defined('ABSPATH')) {
    exit;
    // Exit if accessed directly
}
class SB_Utils
{
    /**
     * Get All Icons Array
     *
     * @return array
     *
     * @since 1.0
     */
    public static function get_icons()
    {
        $icons = [];
        $icons_dir = SB_COMMON_ASSETS_DIR . '/sb-customizer/assets/icons';
        $icons_list = glob($icons_dir . "/*");
        foreach ($icons_list as $icon) {
            $icon_name = str_replace('.svg', '', basename($icon));
            $icons[$icon_name] = file_get_contents($icon);
        }
        return $icons;
    }
    /**
     * Get WP Pages List
     *
     * @return array
     *
     * @since 1.0
     */
    public static function get_wp_pages()
    {
        #$e = new \SmashBalloon\Reviews\Pro\Services\UsageTrackingService(new \SmashBalloon\Reviews\Common\Customizer\DB());
        $pagesList = get_pages();
        $pagesResult = array();
        if (is_array($pagesList)) {
            foreach ($pagesList as $page) {
                array_push($pagesResult, array('id' => $page->ID, 'title' => $page->post_title));
            }
        }
        return $pagesResult;
    }
    /**
     * Version for an sb-customizer asset: the mtime of the copy its URL base serves (that can be another
     * Smash Balloon plugin's), so a new file gets a new URL past a CDN. SMASH-2715.
     *
     * @param string      $relative e.g. 'build/static/js/main.js'
     * @param string|null $base_url The URL the enqueue builds its src from; SB_CUSTOMIZER_ASSETS when null.
     *
     * @return string|false false when the file can't be mapped or read: WordPress appends its own version, as before.
     */
    public static function asset_version($relative, $base_url = null)
    {
        $path = self::served_path($base_url ?? SB_CUSTOMIZER_ASSETS, \WP_CONTENT_URL, \WP_CONTENT_DIR, $relative);
        return $path !== '' && is_readable($path) ? (string) filemtime($path) : \false;
    }
    /**
     * Map a URL under wp-content to its file, scheme-less (plugin_dir_url() follows the request, so
     * http/https can differ from WP_CONTENT_URL).
     *
     * @param string $assets_url  The URL base the enqueue builds its src from.
     * @param string $content_url WP_CONTENT_URL.
     * @param string $content_dir WP_CONTENT_DIR.
     * @param string $relative
     *
     * @return string '' when the URL is not under wp-content (a CDN, a relocated content dir).
     */
    public static function served_path($assets_url, $content_url, $content_dir, $relative)
    {
        $strip = static function ($value) {
            return (string) preg_replace('#^https?://#', '', (string) $value);
        };
        $base = rtrim($strip($content_url), '/');
        $here = rtrim($strip($assets_url), '/') . '/' . ltrim((string) $relative, '/');
        if ($base === '' || $content_dir === '' || strpos($here, $base . '/') !== 0) {
            return '';
        }
        return rtrim((string) $content_dir, '/') . substr($here, strlen($base));
    }
    /**
     * Is Production
     *
     * @return boolean
     *
     * @since 1.0
     */
    public static function is_production()
    {
        return \true;
    }
}
