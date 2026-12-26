<?php
/**
 * Translation page-cache lifecycle.
 *
 * Uses a generation token instead of enumerating transient rows. This also
 * invalidates Redis/Memcached-backed transients, where deleting rows directly
 * from wp_options has no effect.
 *
 * @package GML_Translation_Core
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class GML_Page_Cache {

    const GENERATION_OPTION = 'gml_page_cache_generation';
    const CLUSTER_PREFIX = 'gml_cache_cluster_dirty_';
    const URL_PREFIX = 'gml_cache_cluster_urls_';
    // Render-version metadata; never used as an independent work queue.
    const EPOCH_PREFIX = 'gml_cache_cluster_epoch_';
    private static $wakeup_suppressed = 0;

    public static function without_wakeup( $operation ) {
        self::$wakeup_suppressed++;
        try { return call_user_func( $operation ); }
        finally { self::$wakeup_suppressed--; }
    }

    /** Publish a wakeup only after the database has committed the outbox. */
    public static function after_commit() {
        global $wpdb;
        if ( self::$wakeup_suppressed || ! GML_Resource_Manifest_Store::tables_ready() ) return;
        $active = $wpdb->get_var( 'SELECT @@in_transaction' );
        if ( $wpdb->last_error !== '' || (string) $active !== '0' ) return;
        try {
            if ( $wpdb->get_var( $wpdb->prepare( "SELECT option_id FROM {$wpdb->options} WHERE option_name LIKE %s LIMIT 1", $wpdb->esc_like( self::CLUSTER_PREFIX ) . '%' ) ) ) {
                if ( false === GML_Resource_Cache_Worker::wake() ) error_log( 'GML cache wakeup not scheduled; durable outbox retained for recovery.' );
            }
        } catch ( Throwable $error ) {
            // A scheduling extension must never turn a committed data mutation
            // into an apparent rollback. The hourly recovery still owns work.
            error_log( 'GML cache wakeup failed; durable outbox retained for recovery.' );
        }
    }

    /** Preserve the existing commit result and transaction ownership. */
    public static function commit() {
        global $wpdb;
        $result = $wpdb->query( 'COMMIT' );
        if ( false !== $result ) self::after_commit();
        return $result;
    }

    public static function epoch( $id ) {
        global $wpdb;
        $epoch = (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name=%s", self::EPOCH_PREFIX . absint( $id ) ) );
        $epoch = explode( '|', $epoch )[0];
        // rc.14 outboxes predate render metadata; their existing token is an
        // adequate fence while pending. Do not mutate data from a public read.
        // A rollback to an older host can leave an old epoch while that host
        // advances only its dirty token. Pending work always wins this fence.
        $dirty = (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name=%s", self::CLUSTER_PREFIX . absint( $id ) ) );
        if ( wp_is_uuid( $dirty ) ) $epoch = $dirty;
        return $epoch;
    }

    /** Existing epoch metadata: render UUID | edit UUID | time; legacy UUID[|time] remains readable. */
    public static function edit_epoch_sql( $column ) {
        if ( ! is_string( $column ) || ! preg_match( '/^(?:[a-zA-Z_][a-zA-Z0-9_]*\.)?option_value$/D', $column ) ) throw new InvalidArgumentException( 'Invalid epoch column.' );
        $separators = "(LENGTH($column)-LENGTH(REPLACE($column,'|','')))";
        return "CASE WHEN $column IS NULL OR $column='' THEN '' WHEN $separators<=1 THEN SUBSTRING_INDEX($column,'|',1) WHEN $separators=2 THEN SUBSTRING_INDEX(SUBSTRING_INDEX($column,'|',2),'|',-1) ELSE NULL END";
    }

    public static function token_matches( $name, $token ) {
        global $wpdb;
        $current = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name=%s", $name ) );
        return is_string( $current ) && hash_equals( $current, (string) $token );
    }

    /** Exact local members, including ineligible targets whose cached HTML may survive. */
    public static function cluster_urls( GML_Resource_Identity $resource ) {
        $source = $resource->get_source_url();
        if ( $source === '' ) return [];
        $languages = (array) get_option( 'gml_languages', [] );
        $source_lang = get_option( 'gml_source_lang', 'en' );
        $urls = [ $source ];
        foreach ( $languages as $language ) {
            if ( ! is_array( $language ) || GML_Language_Utils::is_external_language( $language ) ) continue;
            $code = GML_Language_Utils::normalize_code( $language['code'] ?? '' );
            if ( $code !== '' ) $urls[] = GML_URL_Helper::get_language_url( $source, $code, $source_lang, $languages );
        }
        $extra = apply_filters( 'gml_resource_cluster_extra_urls', [], $resource );
        if ( is_array( $extra ) ) $urls = array_merge( $urls, $extra );
        return array_values( array_unique( array_filter( $urls, static function( $url ) { return is_string( $url ) && $url !== ''; } ) ) );
    }

    /** Called inside the resource transaction; retain old URLs across slug/language changes. */
    public static function remember_cluster( $id, GML_Resource_Identity $resource ) {
        global $wpdb;
        if ( (int) $id < 1 ) return false;
        $name = self::URL_PREFIX . (int) $id;
        if ( false === $wpdb->query( $wpdb->prepare(
            "INSERT IGNORE INTO {$wpdb->options} (option_name,option_value,autoload) VALUES (%s,'[]','no')", $name
        ) ) ) return false;
        $old = $wpdb->get_var( $wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name=%s FOR UPDATE", $name) );
        $urls = json_decode( (string) $old, true );
        if ( ! is_array( $urls ) || $wpdb->last_error !== '' ) return false;
        $urls = array_values( array_unique( array_merge( $urls, self::cluster_urls( $resource ) ) ) );
        // Never silently discard an old URL that still needs maintenance.
        if ( count( $urls ) > 256 ) return false;
        return false !== $wpdb->query( $wpdb->prepare(
            "UPDATE {$wpdb->options} SET option_value=%s,autoload='no' WHERE option_name=%s", wp_json_encode( $urls ), $name
        ) );
    }

    /** Transactional durable outbox; no external IO or Redis authority. */
    public static function invalidate_resources( array $ids, $readiness_only = false ) {
        $ids = array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );
        if ( ! $ids ) return true;
        foreach ( array_chunk( $ids, 500 ) as $chunk ) {
            if ( ! self::record_cluster_select( 'm.id IN (' . implode( ',', $chunk ) . ')', $readiness_only ) ) return false;
        }
        return self::force_invalidate();
    }

    public static function invalidate_translation_clusters( array $hashes ) {
        global $wpdb;
        if ( ! $hashes ) return true;
        foreach ( $hashes as $hash ) if ( ! preg_match( '/^[a-f0-9]{32}$/D', $hash ) ) return false;
        $relations = GML_Resource_Manifest_Store::relation_table();
        $where = $wpdb->prepare(
            'EXISTS (SELECT 1 FROM ' . $relations . ' s WHERE s.resource_id=m.id AND s.manifest_generation=m.manifest_generation AND s.source_hash IN (' . implode( ',', array_fill( 0, count( $hashes ), '%s' ) ) . '))',
            $hashes
        );
        return self::record_cluster_select( $where );
    }

    public static function invalidate_all_clusters() {
        if ( ! GML_Resource_Manifest_Store::tables_ready() ) return true;
        return self::record_cluster_select( '1=1' ) && self::force_invalidate();
    }

    // One coalesced CSS registration intent, separate from per-URL delivery.
    // Read from the DB so a stale object cache cannot erase a newer save.
    const CSS_INTENT = 'gml_cache_css_registration';

    private static function css_intent( $lock = false ) {
        global $wpdb;
        // get_var() also returns null for an existing empty option.
        $row = $wpdb->get_row( $wpdb->prepare(
            "SELECT option_value FROM {$wpdb->options} WHERE option_name=%s" . ( $lock ? ' FOR UPDATE' : '' ), self::CSS_INTENT
        ) );
        if ( $wpdb->last_error !== '' ) return false;
        if ( ! $row ) return [];
        $value = (string) $row->option_value;
        $parts = explode( '|', $value );
        if ( count( $parts ) !== 3 || ! wp_is_uuid( $parts[0] ) || ! preg_match( '/^[0-9]{1,2}$/D', $parts[1] ) || ! preg_match( '/^[0-9]{1,12}$/D', $parts[2] ) ) return false;
        return [ 'raw' => $value, 'attempts' => (int) $parts[1], 'next_due' => (int) $parts[2] ];
    }

    public static function css_registration_status() {
        $pending = self::css_intent();
        if ( $pending === false ) return [ 'state' => 'unavailable' ];
        if ( ! $pending ) return [];
        return [ 'state' => 'pending', 'attempts' => $pending['attempts'], 'next_due' => $pending['next_due'] ];
    }

    /** Native CSS has already been saved. Persist intent before bulk registration. */
    public static function register_css_change() {
        global $wpdb;
        $value = wp_generate_uuid4() . '|0|' . time();
        $saved = $wpdb->query( $wpdb->prepare(
            "INSERT INTO {$wpdb->options} (option_name,option_value,autoload) VALUES (%s,%s,'no')
             ON DUPLICATE KEY UPDATE option_value=VALUES(option_value)", self::CSS_INTENT, $value
        ) );
        if ( $saved === false ) {
            // Retry the marker first. A newer publication may already own it.
            $saved = $wpdb->query( $wpdb->prepare(
                "INSERT IGNORE INTO {$wpdb->options} (option_name,option_value,autoload) VALUES (%s,%s,'no')", self::CSS_INTENT, $value
            ) );
            if ( $saved === false ) {
                // No durable intent could be written. Only try synchronous
                // registration if the same atomic boundary is available.
                return self::css_transaction_available() && self::commit_css_change( [] );
            }
        }
        return self::recover_css_change();
    }

    private static function wake_css( $due ) {
        try { GML_Resource_Cache_Worker::wake( $due ); }
        catch ( Throwable $error ) { /* Hourly recovery retains the same intent. */ }
    }

    private static function css_transaction_available() {
        global $wpdb;
        return GML_Resource_Manifest_Store::tables_ready()
            && (string) $wpdb->get_var( 'SELECT @@in_transaction' ) === '0' && $wpdb->last_error === '';
    }

    /** Rotate the namespace and register the matching outbox in one transaction. */
    private static function commit_css_change( array $item ) {
        global $wpdb;
        $invalidated = self::$invalidated;
        if ( false === $wpdb->query( 'START TRANSACTION' ) ) return false;
        $done = false;
        try {
            if ( self::css_intent( true ) !== $item || ! self::record_cluster_select( '1=1' )
                || ! self::force_invalidate() ) return false;
            if ( $item && 1 !== $wpdb->query( $wpdb->prepare(
                "DELETE FROM {$wpdb->options} WHERE option_name=%s AND option_value=%s", self::CSS_INTENT, $item['raw']
            ) ) ) return false;
            $done = false !== $wpdb->query( 'COMMIT' );
        } catch ( Throwable $error ) {
            // Leave the committed intent in place even if an extension throws.
            return false;
        } finally {
            if ( ! $done ) {
                self::$invalidated = $invalidated;
                $wpdb->query( 'ROLLBACK' );
            }
        }
        if ( $done ) self::after_commit();
        return $done;
    }

    /** No adapter calls inside this transaction. Never commit a caller's work. */
    public static function recover_css_change() {
        global $wpdb;
        $item = self::css_intent();
        if ( $item === [] ) return true;
        if ( ! $item || ! self::css_transaction_available() ) {
            self::wake_css( time() + 60 );
            return false;
        }
        if ( $item['next_due'] > time() ) {
            self::wake_css( $item['next_due'] );
            return false;
        }
        if ( self::commit_css_change( $item ) ) return true;
        // Successful registration removes this exact intent atomically. On
        // failure, back off without overwriting a later publication's token.
        $attempts = min( 99, $item['attempts'] + 1 );
        $due = time() + min( 3600, 30 * ( 2 ** min( 7, $attempts - 1 ) ) );
        $wpdb->query( $wpdb->prepare(
            "UPDATE {$wpdb->options} SET option_value=%s WHERE option_name=%s AND option_value=%s",
            wp_generate_uuid4() . '|' . $attempts . '|' . $due, self::CSS_INTENT, $item['raw']
        ) );
        self::wake_css( $due );
        return false;
    }

    private static function record_cluster_select( $where, $readiness_only = false ) {
        global $wpdb;
        $table = GML_Resource_Manifest_Store::manifest_table();
        $token = wp_generate_uuid4();
        // Preserve the *locked current row's* edit UUID only for readiness.
        // Reading it in a SELECT snapshot could lose a concurrent source edit.
        $edit_epoch = self::edit_epoch_sql( 'option_value' );
        $saved = false !== $wpdb->query( $wpdb->prepare(
            "INSERT INTO {$wpdb->options} (option_name,option_value,autoload)
             SELECT CONCAT(p.prefix,m.id),IF(p.prefix=%s,%s,CONCAT(%s,'|',%s,'|',%d)),'no' FROM $table m
             CROSS JOIN (SELECT %s AS prefix UNION ALL SELECT %s) p WHERE $where
             ON DUPLICATE KEY UPDATE option_value=IF(%d=1 AND LEFT(option_name,%d)=%s,
                 CONCAT(SUBSTRING_INDEX(VALUES(option_value),'|',1),'|',($edit_epoch),'|',SUBSTRING_INDEX(VALUES(option_value),'|',-1)),VALUES(option_value)),autoload='no'",
            self::CLUSTER_PREFIX, $token, $token, $token, time(), self::CLUSTER_PREFIX, self::EPOCH_PREFIX,
            $readiness_only ? 1 : 0, strlen( self::EPOCH_PREFIX ), self::EPOCH_PREFIX
        ) );
        if ( $saved ) self::after_commit();
        return $saved;
    }

    /** Bounded maintenance plan. Unresolved legacy URLs remain pending, never guessed. */
    public static function pending_clusters( $limit = 20, $worker = false, $after = 0 ) {
        global $wpdb;
        if ( ! current_user_can( 'manage_options' ) && ! ( $worker && wp_doing_cron() ) ) return [];
        $table = GML_Resource_Manifest_Store::manifest_table();
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT d.option_id,d.option_name,d.option_value AS token,m.id,m.resource_key,m.source_url_hash,u.option_value AS urls
             FROM {$wpdb->options} d
             LEFT JOIN $table m ON m.id=CAST(SUBSTRING(d.option_name,%d) AS UNSIGNED)
             LEFT JOIN {$wpdb->options} u ON u.option_name=CONCAT(%s,SUBSTRING(d.option_name,%d))
             WHERE d.option_name LIKE %s ORDER BY (d.option_id<=%d),d.option_id LIMIT %d",
            strlen(self::CLUSTER_PREFIX)+1, self::URL_PREFIX, strlen(self::CLUSTER_PREFIX)+1,
            $wpdb->esc_like( self::CLUSTER_PREFIX ) . '%', absint( $after ), max( 1, min( 100, (int) $limit ) )
        ) );
        $result = [];
        foreach ( (array) $rows as $row ) {
            $urls = json_decode( (string) $row->urls, true );
            $urls = is_array( $urls ) ? $urls : [];
            $resource = $row->resource_key ? GML_Resource_Identity::resolve( $row->resource_key ) : null;
            if ( $resource && hash_equals( (string) $row->source_url_hash, $resource->get_source_url_hash() ) ) {
                $urls = array_values( array_unique( array_merge( $urls, self::cluster_urls( $resource ) ) ) );
            }
            $result[] = [ 'option_id' => (int) $row->option_id, 'name' => $row->option_name, 'token' => $row->token, 'resource_id' => (int) $row->id,
                'resource_key' => $row->resource_key, 'urls' => $urls, 'blocked' => ! $urls || ! $row->id ];
        }
        return $result;
    }

    /** Call only after every exact URL succeeded at every configured external layer. */
    public static function acknowledge_cluster( $name, $token, $worker = false, $guard = null ) {
        global $wpdb;
        if ( ( ! current_user_can( 'manage_options' ) && ! ( $worker && wp_doing_cron() ) ) || ! preg_match( '/^' . self::CLUSTER_PREFIX . '[1-9][0-9]*$/D', $name ) || ! wp_is_uuid( $token ) ) return false;
        // Cross-resource consumers recheck their dependency version under locks.
        // Never join or commit a caller-owned transaction, or hold locks over HTTP.
        if ( $guard !== null ) {
            if ( ! is_callable( $guard ) || (string) $wpdb->get_var( 'SELECT @@in_transaction' ) !== '0'
                || $wpdb->last_error !== '' || false === $wpdb->query( 'START TRANSACTION' ) ) return false;
            try {
                if ( call_user_func( $guard ) !== true || $wpdb->last_error !== ''
                    || ! self::acknowledge_cluster( $name, $token, $worker ) ) {
                    $wpdb->query( 'ROLLBACK' ); return false;
                }
                if ( false === $wpdb->query( 'COMMIT' ) ) { $wpdb->query( 'ROLLBACK' ); return false; }
                return true;
            } catch ( Throwable $error ) { $wpdb->query( 'ROLLBACK' ); return false; }
        }
        // Preserve the verified legacy token as render metadata before its
        // exact-token deletion. A concurrent new mutation still wins the CAS.
        // No queue time is invented for older tokens without a matching epoch.
        if ( false === $wpdb->query( $wpdb->prepare(
            "INSERT INTO {$wpdb->options} (option_name,option_value,autoload)
             SELECT CONCAT(%s,SUBSTRING(d.option_name,%d)),d.option_value,'no' FROM {$wpdb->options} d
             WHERE d.option_name=%s AND d.option_value=%s
             ON DUPLICATE KEY UPDATE option_value=IF(SUBSTRING_INDEX({$wpdb->options}.option_value,'|',1)=VALUES(option_value),{$wpdb->options}.option_value,VALUES(option_value)),autoload='no'",
            self::EPOCH_PREFIX, strlen( self::CLUSTER_PREFIX ) + 1, $name, $token
        ) ) ) return false;
        return 1 === $wpdb->query( $wpdb->prepare(
            "DELETE FROM {$wpdb->options} WHERE option_name=%s AND option_value=%s", $name, $token
        ) );
    }

    /** @var bool Prevent repeated generation bumps during one request. */
    private static $invalidated = false;

    public function __construct() {
        add_action( 'save_post', [ __CLASS__, 'invalidate_for_post' ], 20, 2 );
        add_action( 'deleted_post', [ __CLASS__, 'invalidate' ] );
        add_action( 'trashed_post', [ __CLASS__, 'invalidate' ] );
        add_action( 'untrashed_post', [ __CLASS__, 'invalidate' ] );
        add_action( 'created_term', [ __CLASS__, 'invalidate' ] );
        add_action( 'edited_term', [ __CLASS__, 'invalidate' ] );
        add_action( 'delete_term', [ __CLASS__, 'invalidate' ] );
        add_action( 'wp_update_nav_menu', [ __CLASS__, 'invalidate' ] );
        add_action( 'customize_save_after', [ __CLASS__, 'invalidate' ] );
        add_action( 'switch_theme', [ __CLASS__, 'invalidate' ] );
        add_action( 'updated_option', [ __CLASS__, 'maybe_invalidate_for_option' ], 20, 3 );
    }

    public static function invalidate_for_post( $post_id, $post = null ) {
        if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
            return;
        }
        self::invalidate();
    }

    public static function maybe_invalidate_for_option( $option, $old_value = null, $value = null ) {
        if ( $option === self::GENERATION_OPTION ) {
            return;
        }

        $global_options = [
            'blogname',
            'blogdescription',
            'page_on_front',
            'page_for_posts',
            'permalink_structure',
            'show_on_front',
            'sidebars_widgets',
            'nav_menu_options',
            'woocommerce_shop_page_id',
            'gml_seo',
            'gml_source_lang',
            'gml_languages',
            'gml_protected_terms',
            'gml_exclusion_rules',
            'gml_exclude_selectors',
        ];
        $global_prefixes = [ 'theme_mods_', 'widget_', 'generate_', 'gml_switcher_' ];

        if ( in_array( $option, $global_options, true ) ) {
            self::invalidate();
            return;
        }
        foreach ( $global_prefixes as $prefix ) {
            if ( strpos( $option, $prefix ) === 0 ) {
                self::invalidate();
                return;
            }
        }
    }

    /**
     * Invalidate every translated page without flushing unrelated object cache.
     */
    public static function invalidate() {
        if ( self::$invalidated ) {
            return;
        }
        self::force_invalidate();
    }

    /**
     * Rotate the cache namespace even if this request invalidated it earlier.
     *
     * Uninstall cleanup uses this path because persistent object-cache entries
     * cannot be portably enumerated by transient-name prefix.
     */
    public static function force_invalidate() {
        global $wpdb;

        // Reconcile a persistent-cache value that may be ahead of the database,
        // then increment atomically. This prevents both concurrent lost updates
        // and namespace reuse after a database restore with stale Redis data.
        $observed = max( 0, (int) get_option( self::GENERATION_OPTION, 0 ) );
        if ( $observed < 1 ) {
            $observed = wp_rand( 1000000, 2147480000 );
        }
        $update = static function() use ( $wpdb, $observed ) {
            return $wpdb->query( $wpdb->prepare(
                "UPDATE {$wpdb->options} SET option_value=GREATEST(CAST(option_value AS UNSIGNED),%d)+1 WHERE option_name=%s",
                $observed,
                self::GENERATION_OPTION
            ) );
        };
        $updated = $update();
        if ( $updated === 0 ) {
            $inserted = $wpdb->query( $wpdb->prepare(
                "INSERT IGNORE INTO {$wpdb->options} (option_name,option_value,autoload) VALUES (%s,%s,'no')",
                self::GENERATION_OPTION,
                (string) $observed
            ) );
            if ( $inserted === false ) return false;
            $updated = $update();
        }
        if ( $updated !== 1 ) {
            return false;
        }

        self::$invalidated = true;
        wp_cache_delete( self::GENERATION_OPTION, 'options' );
        wp_cache_delete( 'alloptions', 'options' );
        wp_cache_delete( 'notoptions', 'options' );
        return true;
    }

    public static function generation() {
        global $wpdb;
        // A concurrent reader can refill Redis with the pre-commit option.
        // One indexed DB read per cache-key calculation makes that refill inert.
        $generation = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT option_value FROM {$wpdb->options} WHERE option_name=%s", self::GENERATION_OPTION
        ));
        if ( $generation < 1 ) {
            if (self::force_invalidate()) {
                $generation = (int)$wpdb->get_var($wpdb->prepare(
                    "SELECT option_value FROM {$wpdb->options} WHERE option_name=%s", self::GENERATION_OPTION
                ));
            }
            // No usable DB authority: do not reuse any existing cached page.
            if ($generation < 1) return 'unavailable-' . wp_generate_uuid4();
        }
        return $generation;
    }

    /**
     * Build a stable cache key while discarding advertising attribution params.
     * Functional query parameters remain part of the key.
     */
    public static function key( $target_lang, $request_uri = null ) {
        if ( $request_uri === null ) {
            $request_uri = $_SERVER['REQUEST_URI'] ?? '/';
        }

        $normalized = self::normalize_request_uri( $request_uri );
        return 'gml_page_' . md5(
            GML_VERSION . '|' . self::generation() . '|' . $target_lang . '|' . $normalized
        );
    }

    public static function normalize_request_uri( $request_uri ) {
        $parts = wp_parse_url( (string) $request_uri );
        if ( $parts === false ) {
            return '/';
        }

        $path  = isset( $parts['path'] ) && $parts['path'] !== '' ? $parts['path'] : '/';
        $query = [];
        if ( ! empty( $parts['query'] ) ) {
            parse_str( $parts['query'], $query );
        }

        foreach ( array_keys( $query ) as $key ) {
            $normalized_key = strtolower( (string) $key );
            if (
                strpos( $normalized_key, 'utm_' ) === 0 ||
                in_array(
                    $normalized_key,
                    [ 'gclid', 'dclid', 'gbraid', 'wbraid', 'fbclid', 'msclkid', 'ttclid', 'twclid', 'li_fat_id', 'mc_cid', 'mc_eid', 'gad_source', 'gad_campaignid' ],
                    true
                )
            ) {
                unset( $query[ $key ] );
            }
        }

        if ( empty( $query ) ) {
            return $path;
        }

        ksort( $query );
        return $path . '?' . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 );
    }

    /**
     * Tracking values may be copied into forms or analytics markup. Such a
     * request must bypass shared HTML cache even though these parameters are
     * intentionally omitted from the cache key to prevent key explosion.
     */
    public static function has_tracking_parameters( $request_uri ) {
        $parts = wp_parse_url( (string) $request_uri );
        if ( ! is_array( $parts ) || empty( $parts['query'] ) ) {
            return false;
        }

        $query = [];
        parse_str( $parts['query'], $query );
        foreach ( array_keys( $query ) as $key ) {
            $normalized_key = strtolower( (string) $key );
            if (
                strpos( $normalized_key, 'utm_' ) === 0 ||
                in_array(
                    $normalized_key,
                    [ 'gclid', 'dclid', 'gbraid', 'wbraid', 'fbclid', 'msclkid', 'ttclid', 'twclid', 'li_fat_id', 'mc_cid', 'mc_eid', 'gad_source', 'gad_campaignid' ],
                    true
                )
            ) {
                return true;
            }
        }
        return false;
    }
}
