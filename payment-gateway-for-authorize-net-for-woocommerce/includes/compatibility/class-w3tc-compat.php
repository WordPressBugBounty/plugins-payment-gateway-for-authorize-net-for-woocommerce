<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * W3 Total Cache compatibility.
 *
 * W3TC's Minify (auto mode) combines scripts into files such as
 * /wp-content/cache/minify/28826.js. The name is derived from the list of
 * files only - not their contents or their ?ver= - and Browser Cache serves
 * it with a one-year max-age. After a plugin update the bundle keeps the
 * same URL, so browsers (and any pull CDN) keep running the old copy of our
 * checkout scripts, and "Purge All Caches" does not reach them. With 1.0.27's
 * card script that meant "Missing or invalid card token" lived on after the
 * fix in 1.0.28 (this compat landed in 1.0.29).
 *
 * Keeping our scripts out of W3TC's bundles leaves each one on its own
 * versioned URL, so a release is picked up immediately. The scripts already
 * wait for their dependencies, so W3TC's non-blocking modes stay safe.
 */
class EASYAUTHNET_AuthorizeNet_W3TC_Compat {

    /**
     * Bootstrap hooks.
     *
     * @return void
     */
    public static function init() {
        add_filter( 'w3tc_minify_js_do_tag_minification', [ __CLASS__, 'exclude_plugin_scripts' ], 10, 3 );
    }

    /**
     * @param bool   $do_tag_minification
     * @param string $script_tag
     * @param string $file Docroot-relative path (or URL) W3TC resolved for the tag.
     * @return bool
     */
    public static function exclude_plugin_scripts( $do_tag_minification, $script_tag, $file ) {
        if ( ! $do_tag_minification ) {
            return $do_tag_minification;
        }

        $plugin_dir = wp_normalize_path( basename( EASYAUTHNET_AUTHORIZENET_PLUGIN_PATH ) ) . '/assets/js/';
        $haystack   = wp_normalize_path( (string) $file ) . ' ' . (string) $script_tag;

        if ( strpos( $haystack, $plugin_dir ) !== false ) {
            return false;
        }

        return $do_tag_minification;
    }
}

EASYAUTHNET_AuthorizeNet_W3TC_Compat::init();
