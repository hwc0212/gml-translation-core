<?php
/**
 * URL helpers for WordPress installs at the domain root or in a subdirectory.
 *
 * All internal translation paths are site-relative. The home path is removed
 * before language prefixes are inspected and restored only when a public URL
 * is built.
 *
 * @package GML_Translation_Core
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class GML_URL_Helper {

    /** Paths owned by WordPress services or files, collected once per render. */
    public static function navigation_excluded_paths() {
        $urls = [];
        if ( function_exists( 'content_url' ) ) $urls[] = content_url();
        if ( function_exists( 'includes_url' ) ) $urls[] = includes_url();
        if ( function_exists( 'admin_url' ) ) $urls[] = admin_url();
        if ( function_exists( 'rest_url' ) ) $urls[] = rest_url();
        if ( function_exists( 'wp_get_upload_dir' ) ) {
            $uploads = wp_get_upload_dir();
            $urls[] = $uploads['baseurl'] ?? '';
        }
        if ( function_exists( 'site_url' ) ) {
            foreach ( [ 'wp-login.php', 'wp-cron.php', 'wp-json' ] as $endpoint ) {
                $urls[] = site_url( $endpoint );
            }
        }
        $paths = [];
        foreach ( $urls as $url ) {
            $path = self::internal_absolute_path( $url );
            if ( $path === null ) continue;
            $root = rtrim( strtok( $path, '?#' ), '/' );
            // Plain permalinks put the REST route in a query on the homepage.
            // Excluding that path would suppress every navigational URL.
            if ( $root !== '' && $root !== self::get_home_path() ) $paths[] = rawurldecode( $root );
        }
        return array_values( array_unique( $paths ) );
    }

    /** Shared with the frontend script so file URLs keep their original bytes. */
    public static function navigation_file_pattern() {
        return '\\.(?:avif|bmp|gif|ico|jpe?g|png|svg|tiff?|webp|pdf|zip|7z|gz|rar|tar|css|m?js|woff2?|ttf|otf|eot|mp[34]|m4a|mov|webm|ogg|wav|csv|xlsx?|docx?|pptx?|xml|txt|map|json|webmanifest)$';
    }

    /** Apply the same site, file and service boundaries to markup and redirects. */
    public static function localize_navigation_url( $url, $prefix, $lang_pattern, array $excluded_paths ) {
        // Path-relative URLs already resolve against the current language page.
        // Leave ambiguous URL syntax intact instead of changing its destination.
        if ( $url === '' || preg_match( '/[\x00-\x20\x7f\\\\]/', $url )
            || preg_match( '#/(?:\.|%2e){1,2}(?:/|[?\#]|$)#i', $url ) ) {
            return $url;
        }
        $is_absolute = preg_match( '#^https?://#i', $url ) || strpos( $url, '//' ) === 0;
        if ( ! $is_absolute && $url[0] !== '/' ) return $url;

        $path = $is_absolute ? self::internal_absolute_path( $url ) : $url;
        if ( $path === null ) return $url;

        $pathname = substr( $path, 0, strcspn( $path, '?#' ) );
        // Web servers can collapse or decode these separators before routing.
        // Inspect the pathname only. Signed query strings may contain URLs.
        if ( preg_match( '#//|%(?:2f|5c)#i', $pathname ) ) return $url;
        $home_path = self::get_home_path();
        if ( $home_path !== '' && $pathname !== $home_path && strpos( $pathname, $home_path . '/' ) !== 0 ) return $url;

        // Configured content/upload locations can differ from wp-content.
        $checked_path = rawurldecode( $pathname );
        foreach ( $excluded_paths as $excluded ) {
            if ( strcasecmp( $checked_path, $excluded ) === 0 || stripos( $checked_path, $excluded . '/' ) === 0 ) return $url;
        }

        $relative = rawurldecode( self::strip_home_path( $pathname ) );
        if ( preg_match( '#^/(wp-admin|wp-login\.php|wp-json|wp-cron(?:\.php)?|wp-content|wp-includes)(/|$)#i', $relative )
            || preg_match( '#^/(' . $lang_pattern . ')(/|$)#i', $relative )
            || preg_match( '#(?:^|/)feed(?:/|$)#i', $relative )
            || preg_match( '#' . self::navigation_file_pattern() . '#i', $relative ) ) {
            return $url;
        }
        $query = wp_parse_url( $url, PHP_URL_QUERY );
        $parameters = [];
        if ( is_string( $query ) ) parse_str( $query, $parameters );
        foreach ( array_keys( $parameters ) as $name ) {
            if ( preg_match( '/^(wc-ajax|action|rest_route|feed)$/i', $name ) ) return $url;
        }

        // Carry the original query and fragment through without re-encoding.
        $new_path = $prefix . ltrim( self::strip_home_path( $pathname ), '/' ) . substr( $path, strlen( $pathname ) );
        return $is_absolute ? home_url( $new_path ) : self::to_root_relative_path( $new_path );
    }

    public static function get_home_path() {
        $path = wp_parse_url( home_url( '/' ), PHP_URL_PATH );
        if ( ! is_string( $path ) ) {
            return '';
        }

        $path = '/' . trim( $path, '/' );
        return $path === '/' ? '' : $path;
    }

    public static function strip_home_path( $path ) {
        $path = is_string( $path ) && $path !== '' ? $path : '/';
        if ( $path[0] !== '/' ) {
            $path = '/' . $path;
        }

        $home_path = self::get_home_path();
        if ( $home_path !== '' && ( $path === $home_path || strpos( $path, $home_path . '/' ) === 0 ) ) {
            $path = substr( $path, strlen( $home_path ) );
        }

        return '/' . ltrim( $path ?: '/', '/' );
    }

    public static function get_request_path() {
        $path = strtok( $_SERVER['REQUEST_URI'] ?? '/', '?' );
        return self::strip_home_path( $path );
    }

    public static function detect_language( $path, $languages ) {
        $languages = array_values( array_filter( array_unique( (array) $languages ) ) );
        if ( empty( $languages ) ) {
            return null;
        }

        $path    = self::strip_home_path( strtok( (string) $path, '?' ) );
        $pattern = implode( '|', array_map( 'preg_quote', $languages ) );
        if ( preg_match( '#^/(' . $pattern . ')(/|$)#i', $path, $matches ) ) {
            return strtolower( $matches[1] );
        }

        return null;
    }

    public static function strip_language_prefix( $path, $languages ) {
        $query = '';
        $parts = explode( '?', (string) $path, 2 );
        $path  = self::strip_home_path( $parts[0] );
        if ( isset( $parts[1] ) ) {
            $query = '?' . $parts[1];
        }

        $languages = array_values( array_filter( array_unique( (array) $languages ) ) );
        if ( ! empty( $languages ) ) {
            $pattern = implode( '|', array_map( 'preg_quote', $languages ) );
            $path    = preg_replace( '#^/(' . $pattern . ')(/|$)#i', '/', $path, 1 );
        }

        $path = '/' . ltrim( $path ?: '/', '/' );
        return preg_replace( '#/+#', '/', $path ) . $query;
    }

    public static function get_language_url( $url_or_path, $lang, $source_lang, $languages ) {
        if ( class_exists( 'GML_Language_Utils' ) && GML_Language_Utils::is_external_language( $lang ) ) {
            return self::get_external_language_url( $url_or_path, $lang );
        }

        $parsed = wp_parse_url( $url_or_path );
        $path   = is_array( $parsed ) && isset( $parsed['path'] ) ? $parsed['path'] : (string) $url_or_path;
        $query  = is_array( $parsed ) && isset( $parsed['query'] ) ? $parsed['query'] : '';

        $local_languages = class_exists( 'GML_Language_Utils' )
            ? GML_Language_Utils::local_configured_codes( true, false )
            : $languages;
        $path = self::strip_language_prefix( $path ?: '/', $local_languages );
        $path = strtok( $path, '?' );
        $path = '/' . ltrim( $path, '/' );
        if ( $lang !== $source_lang ) {
            $path = '/' . $lang . $path;
        }

        $url = home_url( $path );
        if ( $query !== '' ) {
            $url .= '?' . $query;
        }
        return $url;
    }

    /**
     * Build a switcher URL for a language hosted by another website.
     *
     * The default same-path mode maps /products/item/ to the configured
     * external base URL. Homepage mode always links to the external homepage.
     * Query strings and fragments are intentionally not copied across domains.
     */
    public static function get_external_language_url( $url_or_path, $lang ) {
        if ( ! class_exists( 'GML_Language_Utils' ) ) {
            return '';
        }

        $language = GML_Language_Utils::get_language_config( $lang );
        $base_url = GML_Language_Utils::get_external_site_url( $language );
        if ( ! $base_url ) {
            return '';
        }

        if ( GML_Language_Utils::get_external_path_mode( $language ) === GML_Language_Utils::EXTERNAL_PATH_HOMEPAGE ) {
            $mapped_url = $base_url;
        } else {
            $parsed = wp_parse_url( $url_or_path );
            $path   = is_array( $parsed ) && isset( $parsed['path'] ) ? $parsed['path'] : (string) $url_or_path;
            $path   = self::strip_language_prefix(
                $path ?: '/',
                GML_Language_Utils::local_configured_codes( true, false )
            );
            $path       = strtok( self::strip_home_path( $path ), '?' );
            $mapped_url = untrailingslashit( $base_url ) . '/' . ltrim( $path ?: '/', '/' );
        }

        /**
         * Filter a mapped external language URL for installations with manual
         * slug mappings. The filtered URL must remain on the configured origin.
         */
        $filtered = apply_filters( 'gml_external_language_url', $mapped_url, $lang, $url_or_path, $language );
        return self::validate_external_mapped_url( $filtered, $base_url ) ?: $mapped_url;
    }

    /**
     * Return an external alternate URL suitable for hreflang and sitemap use.
     * Homepage-only external sites are not advertised as equivalents of every
     * inner page because that would send conflicting SEO signals.
     */
    public static function get_external_hreflang_url( $url_or_path, $lang ) {
        if ( ! class_exists( 'GML_Language_Utils' ) ) {
            return '';
        }
        $language = GML_Language_Utils::get_language_config( $lang );
        if (
            GML_Language_Utils::get_external_path_mode( $language ) === GML_Language_Utils::EXTERNAL_PATH_HOMEPAGE
            && ! self::is_home_url( $url_or_path )
        ) {
            return '';
        }
        return self::get_external_language_url( $url_or_path, $lang );
    }

    public static function is_home_url( $url_or_path ) {
        $parsed = wp_parse_url( $url_or_path );
        $path   = is_array( $parsed ) && isset( $parsed['path'] ) ? $parsed['path'] : (string) $url_or_path;
        $codes  = class_exists( 'GML_Language_Utils' )
            ? GML_Language_Utils::local_configured_codes( true, false )
            : [];
        $path = self::strip_language_prefix( $path ?: '/', $codes );
        $path = strtok( self::strip_home_path( $path ), '?' );
        return trim( (string) $path, '/' ) === '';
    }

    private static function validate_external_mapped_url( $url, $base_url ) {
        $url       = esc_url_raw( (string) $url, [ 'https' ] );
        $parts     = wp_parse_url( $url );
        $base      = wp_parse_url( $base_url );
        $port      = static function( $parsed ) {
            return isset( $parsed['port'] ) ? (int) $parsed['port'] : 443;
        };
        if (
            ! is_array( $parts )
            || ! is_array( $base )
            || strtolower( (string) ( $parts['scheme'] ?? '' ) ) !== 'https'
            || strtolower( (string) ( $parts['host'] ?? '' ) ) !== strtolower( (string) ( $base['host'] ?? '' ) )
            || $port( $parts ) !== $port( $base )
            || isset( $parts['user'] )
            || isset( $parts['pass'] )
        ) {
            return '';
        }
        return $url;
    }

    public static function to_root_relative_path( $relative_path ) {
        $url = home_url( '/' . ltrim( $relative_path, '/' ) );
        $parts = wp_parse_url( $url );
        if ( ! is_array( $parts ) ) {
            return '/';
        }
        // PHP 7.4 reports null for empty queries/fragments. Keep their delimiters.
        $result = (string) ( $parts['path'] ?? '/' );
        return ( $result !== '' ? $result : '/' ) . substr( $url, strcspn( $url, '?#' ) );
    }

    /**
     * Return the path/query/fragment for an absolute URL inside this WordPress
     * installation, or null for another origin or a path outside home_url().
     */
    public static function internal_absolute_path( $url ) {
        $url = (string) $url;
        if ( strpos( $url, '//' ) === 0 ) {
            $home_scheme = wp_parse_url( home_url( '/' ), PHP_URL_SCHEME ) ?: 'https';
            $url = $home_scheme . ':' . $url;
        }
        if ( ! preg_match( '#^https?://#i', $url ) ) {
            return null;
        }

        $home = wp_parse_url( home_url( '/' ) );
        $parts = wp_parse_url( $url );
        if ( ! is_array( $home ) || ! is_array( $parts ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
            return null;
        }

        $home_scheme = strtolower( (string) ( $home['scheme'] ?? '' ) );
        $url_scheme  = strtolower( (string) ( $parts['scheme'] ?? '' ) );
        $home_host   = strtolower( (string) ( $home['host'] ?? '' ) );
        $url_host    = strtolower( (string) ( $parts['host'] ?? '' ) );
        $default_port = static function( $scheme ) {
            return $scheme === 'https' ? 443 : 80;
        };
        $home_port = isset( $home['port'] ) ? (int) $home['port'] : $default_port( $home_scheme );
        $url_port  = isset( $parts['port'] ) ? (int) $parts['port'] : $default_port( $url_scheme );
        if ( $home_scheme !== $url_scheme || $home_host === '' || $home_host !== $url_host || $home_port !== $url_port ) {
            return null;
        }

        $home_path = rtrim( (string) ( $home['path'] ?? '' ), '/' );
        $path      = (string) ( $parts['path'] ?? '/' );
        if ( $path === '' ) {
            $path = '/';
        }
        if ( $home_path !== '' && $home_path !== '/' && $path !== $home_path && strpos( $path, $home_path . '/' ) !== 0 ) {
            return null;
        }
        // Preserve suffix bytes even when parse_url() omits empty components.
        return $path . substr( $url, strcspn( $url, '?#' ) );
    }
}
