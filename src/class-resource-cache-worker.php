<?php
/** Exact-URL outbox consumer. No model calls and no independent work queue. */
if ( ! defined( 'ABSPATH' ) ) exit;
final class GML_Resource_Cache_Worker {
    const HOOK = 'gml_resource_cache_consume';
    const CONTINUE_HOOK = 'gml_resource_cache_continue';
    const CURSOR_PREFIX = 'gml_resource_cache_cursor_';
    const LOCK = 'gml_resource_cache_worker';
    const MAX_ATTEMPTS = 6;
    public static function register_hooks() {
        add_action( self::HOOK, [ __CLASS__, 'run' ] );
        add_action( self::CONTINUE_HOOK, [ __CLASS__, 'run' ] );
        if ( is_admin() && current_user_can( 'manage_options' ) && ! wp_next_scheduled( self::HOOK ) ) wp_schedule_event( time() + 60, 'hourly', self::HOOK );
    }
    public static function wake( $due = 0 ) {
        $due = max( time() + 5, (int) $due );
        $scheduled = wp_next_scheduled( self::CONTINUE_HOOK );
        if ( ! $scheduled ) return wp_schedule_single_event( $due, self::CONTINUE_HOOK );
        // WP's duplicate-event guard otherwise prevents advancing a late wakeup.
        if ( $scheduled > $due + 10 ) {
            wp_unschedule_event( $scheduled, self::CONTINUE_HOOK );
            return wp_schedule_single_event( $due, self::CONTINUE_HOOK );
        }
        return true;
    }
    public static function cursor( $id ) {
        global $wpdb;
        $raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name=%s", self::CURSOR_PREFIX . absint( $id ) ) );
        if ( is_string( $raw ) && strpos( $raw, 'gml1|' ) === 0 ) {
            $parts = explode( '|', $raw, 6 );
            return isset( $parts[5] ) ? (array) json_decode( $parts[5], true ) : [];
        }
        $decoded = maybe_unserialize( $raw );
        return is_array( $decoded ) ? $decoded : [];
    }
    private static function cursor_id( array $cluster ) { return absint( substr( $cluster['name'], strlen( GML_Page_Cache::CLUSTER_PREFIX ) ) ); }
    private static function save_cursor( $id, array $cursor ) {
        global $wpdb;
        // Derived cursor metadata, not another work queue. The short header
        // allows due/terminal selection without new tables or SQL JSON support.
        $raw = 'gml1|' . hash( 'sha256', defined( 'GML_VERSION' ) ? GML_VERSION : '' ) . '|'
            . hash( 'sha256', (string) ( $cursor['token'] ?? '' ) ) . '|'
            . sanitize_key( $cursor['state'] ?? 'pending' ) . '|' . (int) ( $cursor['next_due'] ?? 0 ) . '|' . wp_json_encode( $cursor );
        $name = self::CURSOR_PREFIX . absint( $id );
        if ( update_option( $name, $raw, false ) ) return true;
        return $raw === $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name=%s", $name ) );
    }
    private static function next_active_due() {
        global $wpdb;
        $part = static function( $n ) { return "SUBSTRING_INDEX(SUBSTRING_INDEX(c.option_value,'|',$n),'|',-1)"; };
        $valid = "c.option_value LIKE 'gml1|%' AND " . $part( 2 ) . "=%s AND " . $part( 3 ) . '=SHA2(d.option_value,256)';
        $value = $wpdb->get_var( $wpdb->prepare(
            "SELECT MIN(CASE WHEN $valid THEN CASE WHEN " . $part( 4 ) . " IN ('failed','blocked_urls','blocked_origin') THEN NULL
             ELSE GREATEST(%d,CAST(" . $part( 5 ) . " AS UNSIGNED)) END ELSE %d END)
             FROM {$wpdb->options} d LEFT JOIN {$wpdb->options} c ON c.option_name=CONCAT(%s,SUBSTRING(d.option_name,%d))
             WHERE d.option_name LIKE %s AND d.option_name REGEXP %s",
            hash( 'sha256', defined( 'GML_VERSION' ) ? GML_VERSION : '' ), time() + 5, time() + 5, self::CURSOR_PREFIX,
            strlen( GML_Page_Cache::CLUSTER_PREFIX ) + 1, $wpdb->esc_like( GML_Page_Cache::CLUSTER_PREFIX ) . '%', '^' . GML_Page_Cache::CLUSTER_PREFIX . '[1-9][0-9]*$'
        ) );
        if ( $wpdb->last_error !== '' ) return false;
        return $value === null ? null : max( time() + 5, (int) $value );
    }
    /** A failed read must not look like a replaced token and cause immediate replay. */
    private static function current_token( array $cluster, &$read_failed ) {
        global $wpdb;
        $matches = GML_Page_Cache::token_matches( $cluster['name'], $cluster['token'] );
        if ( $wpdb->last_error !== '' ) $read_failed = true;
        return $matches && ! $read_failed;
    }
    /** Read-only, bounded diagnostic. No provider callbacks, purge or schedule. */
    public static function diagnostics() {
        global $wpdb;
        $adapters = apply_filters( 'gml_resource_cluster_cache_adapters', [] );
        $count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( GML_Page_Cache::CLUSTER_PREFIX ) . '%' ) );
        $age = $wpdb->get_row( $wpdb->prepare(
            "SELECT MIN(CASE WHEN LOCATE('|',e.option_value)>0 AND SUBSTRING_INDEX(e.option_value,'|',1)=d.option_value THEN CAST(SUBSTRING_INDEX(e.option_value,'|',-1) AS UNSIGNED) END) AS oldest,
                    SUM(CASE WHEN e.option_value IS NULL OR LOCATE('|',e.option_value)=0 OR SUBSTRING_INDEX(e.option_value,'|',1)<>d.option_value THEN 1 ELSE 0 END) AS undated
             FROM {$wpdb->options} d LEFT JOIN {$wpdb->options} e
             ON e.option_name=CONCAT(%s,SUBSTRING(d.option_name,%d)) WHERE d.option_name LIKE %s",
            GML_Page_Cache::EPOCH_PREFIX, strlen( GML_Page_Cache::CLUSTER_PREFIX ) + 1, $wpdb->esc_like( GML_Page_Cache::CLUSTER_PREFIX ) . '%'
        ) );
        $rows = [];
        foreach ( GML_Page_Cache::pending_clusters( 20 ) as $cluster ) {
            $cursor = self::cursor( self::cursor_id( $cluster ) );
            // Bulk invalidation replaces the token before the next worker run.
            // The previous token's failures and offset describe a different job.
            if ( ( $cursor['token'] ?? null ) !== $cluster['token'] ) $cursor = [];
            $rows[] = [
                'resource_id' => $cluster['resource_id'], 'resource_key' => $cluster['resource_key'],
                'token' => $cluster['token'], 'urls' => count( $cluster['urls'] ), 'state' => $cursor['state'] ?? 'pending',
                'first_seen' => $cursor['first_seen'] ?? null, 'next_due' => $cursor['next_due'] ?? null,
                'offset' => $cursor['offset'] ?? 0, 'providers' => $cursor['providers'] ?? [],
            ];
        }
        return [ 'css_registration' => GML_Page_Cache::css_registration_status(),
            'providers' => is_array( $adapters ) ? array_keys( $adapters ) : [], 'pending_count' => $count,
            'oldest_pending_at' => isset( $age->oldest ) ? (int) $age->oldest : null,
            'legacy_pending_without_timestamp' => (int) ( $age->undated ?? 0 ),
            'scope' => 'anonymous_public_url_only', 'next_run' => wp_next_scheduled( self::CONTINUE_HOOK ),
            'recovery' => wp_next_scheduled( self::HOOK ), 'last_run' => get_option( 'gml_resource_cache_worker_status', [] ),
            'pending_sample' => $rows, 'sample_limit' => 20 ];
    }
    /** Explicit cache-only retry, retaining outbox tokens and already completed URLs. */
    public static function retry( $id ) {
        if ( ! current_user_can( 'manage_options' ) ) return false;
        global $wpdb;
        if ( ! $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name=%s", GML_Page_Cache::CLUSTER_PREFIX . absint( $id ) ) ) ) return false;
        $lease = GML_Atomic_Option_Lock::acquire( self::LOCK, 180 );
        if ( ! $lease ) return false;
        try {
            $cursor = self::cursor( $id );
            if ( $wpdb->last_error !== '' ) return false;
            $cursor['next_due'] = 0; $cursor['state'] = 'pending'; unset( $cursor['ack_attempts'] );
            foreach ( (array) ( $cursor['providers'] ?? [] ) as $key => $state ) {
                // run() rechecks the complete cluster signature before reusing a
                // receipt. Do not re-dispatch a successful peer for the same URL.
                if ( in_array( $state['state'] ?? '', [ 'verified', 'adapter_confirmed' ], true ) ) continue;
                // The previous failure stays in the worker's historical last_error.
                unset( $cursor['providers'][$key]['diagnostic'], $cursor['providers'][$key]['requested_at'] );
                $cursor['providers'][$key]['next_due'] = 0;
                $cursor['providers'][$key]['error'] = 'explicit_retry';
                $cursor['providers'][$key]['state'] = 'retry';
                $cursor['providers'][$key]['attempts'] = 0;
            }
            if ( ! self::save_cursor( $id, $cursor ) ) return false;
            return self::wake();
        } finally { GML_Atomic_Option_Lock::release( self::LOCK, $lease ); }
    }
    public static function run() {
        if ( ! wp_doing_cron() || ! GML_Resource_Manifest_Store::tables_ready() ) return;
        global $wpdb;
        if ( (string) $wpdb->get_var( 'SELECT @@in_transaction' ) !== '0' ) return;
        // The registration fence is independent of adapter availability and
        // serializes with the CSS publisher. The delivery lease still guards I/O.
        GML_Page_Cache::recover_css_change();
        $adapters = apply_filters( 'gml_resource_cluster_cache_adapters', [] );
        if ( ! is_array( $adapters ) || ! $adapters || array_filter( $adapters, 'is_callable' ) !== $adapters ) {
            $old = (array) get_option( 'gml_resource_cache_worker_status', [] );
            update_option( 'gml_resource_cache_worker_status', [ 'state' => 'adapter_required', 'time' => time(),
                'last_result' => $old['last_result'] ?? [], 'last_error' => $old['last_error'] ?? [] ], false );
            return;
        }
        $lease = GML_Atomic_Option_Lock::acquire( self::LOCK, 180 );
        if ( ! $lease ) return;
        $previous_status = (array) get_option( 'gml_resource_cache_worker_status', [] );
        $last_error = (array) ( $previous_status['last_error'] ?? [] );
        $completed = 0; $processed = 0; $start = microtime( true ); $last = []; $write_failed = false;
        try {
            $clusters = GML_Page_Cache::pending_clusters( 5, true, get_option( 'gml_resource_cache_rotation', 0 ) );
            $read_failed = ! $clusters && $wpdb->last_error !== '';
            foreach ( $clusters as $cluster ) {
                if ( $processed >= 20 || microtime( true ) - $start >= 45 ) break;
                update_option( 'gml_resource_cache_rotation', $cluster['option_id'], false );
                $cursor_id = self::cursor_id( $cluster );
                $name = self::CURSOR_PREFIX . $cursor_id;
                $version = apply_filters( 'gml_resource_cluster_cache_version', null, $cluster, false );
                if ( $version !== null && ! is_wp_error( $version ) && ( ! is_string( $version ) || strlen( $version ) > 128 ) ) $version = new WP_Error( 'cache_version_unavailable' );
                $identity = [ $cluster['name'], $cluster['token'], $cluster['urls'], array_keys( $adapters ), defined( 'GML_VERSION' ) ? GML_VERSION : '' ];
                if ( $version !== null ) $identity[] = is_wp_error( $version ) ? [ 'error', $version->get_error_code() ] : $version;
                $signature = hash( 'sha256', wp_json_encode( $identity ) );
                $cursor = self::cursor( $cursor_id );
                if ( $wpdb->last_error !== '' ) { $read_failed = true; break; }
                if ( ( $cursor['signature'] ?? '' ) !== $signature ) $cursor = [ 'signature' => $signature, 'token' => $cluster['token'], 'offset' => 0, 'providers' => [], 'first_seen' => time() ];
                if ( in_array( $cursor['state'] ?? '', [ 'failed', 'blocked_urls', 'blocked_origin' ], true ) ) {
                    if ( ! self::save_cursor( $cursor_id, $cursor ) ) $write_failed = true;
                    continue;
                }
                if ( ( $cursor['next_due'] ?? 0 ) > time() ) continue;
                if ( ! self::current_token( $cluster, $read_failed ) ) {
                    if ( $read_failed ) break;
                    continue;
                }
                $ok = empty( $cluster['blocked'] ); $offset = (int) $cursor['offset'];
                if ( ! $ok ) $cursor['state'] = 'blocked_urls';
                foreach ( array_slice( $cluster['urls'], $offset ) as $url ) {
                    if ( ! $ok || $processed >= 20 || microtime( true ) - $start >= 45 ) { $ok = false; break; }
                    if ( GML_URL_Helper::internal_absolute_path( $url ) === null ) { $cursor['state'] = 'blocked_origin'; $ok = false; break; }
                    foreach ( $adapters as $provider => $adapter ) {
                        $key = $offset . ':' . $provider; $previous = (array) ( $cursor['providers'][$key] ?? [] );
                        if ( in_array( $previous['state'] ?? '', [ 'verified', 'adapter_confirmed' ], true ) ) continue;
                        if ( $processed >= 20 || microtime( true ) - $start >= 45 ) { $ok = false; break; }
                        if ( ! GML_Atomic_Option_Lock::refresh( self::LOCK, $lease, 180 ) ) return;
                        $processed++;
                        $cluster['timeout'] = max( 1, min( 3, 44 - ( microtime( true ) - $start ) ) );
                        try { $result = is_wp_error( $version ) ? [ 'error' => $version->get_error_code() ] : call_user_func( $adapter, $url, $cluster, $previous ); }
                        catch ( Throwable $error ) { $result = false; }
                        if ( ! GML_Atomic_Option_Lock::refresh( self::LOCK, $lease, 180 ) ) return;
                        if ( ! self::current_token( $cluster, $read_failed ) ) { $ok = false; $cursor = []; break; }
                        if ( ! is_wp_error( $version ) && apply_filters( 'gml_resource_cluster_cache_version', null, $cluster, false ) !== $version ) { $ok = false; $cursor = []; break; }
                        // Legacy true retains its historical contract, never claims public proof.
                        if ( $result === true ) $result = [ 'state' => 'adapter_confirmed', 'verified_at' => time(), 'scope' => 'adapter_contract_only' ];
                        if ( ! is_array( $result ) || ! in_array( $result['state'] ?? '', [ 'requested', 'verified', 'adapter_confirmed' ], true ) ) {
                            $attempts = min( 30, (int) ( $previous['attempts'] ?? 0 ) + 1 );
                            $error = is_array( $result ) ? sanitize_key( $result['error'] ?? 'adapter_failed' ) : 'adapter_failed';
                            $diagnostic = GML_Cache_Proof::safe_diagnostic( is_array( $result ) ? ( $result['diagnostic'] ?? [] ) : [] );
                            $result = $previous + [ 'requested_at' => null ];
                            $result['state'] = $attempts >= self::MAX_ATTEMPTS ? 'failed' : 'retry';
                            $result['attempts'] = $attempts; $result['error'] = substr( $error, 0, 120 );
                            unset( $result['diagnostic'] );
                            if ( $diagnostic ) $result['diagnostic'] = $diagnostic;
                            $result['next_due'] = $result['state'] === 'failed' ? null : time() + min( 3600, 30 * ( 2 ** min( 7, $attempts - 1 ) ) );
                        } else {
                            $result = array_intersect_key( $result, array_flip( [ 'state', 'requested_at', 'verified_at', 'next_due', 'scope', 'attempts' ] ) );
                            $result['attempts'] = (int) ( $previous['attempts'] ?? 0 );
                        }
                        $result['provider'] = substr( sanitize_key( (string) $provider ), 0, 64 );
                        $result['url_id'] = substr( hash( 'sha256', $url ), 0, 16 );
                        $cursor['providers'][$key] = $result;
                        $cursor['state'] = $result['state']; $last = $result + [ 'resource_id' => $cluster['resource_id'], 'token' => $cluster['token'] ];
                        if ( isset( $result['error'] ) ) $last_error = [ 'time' => time() ] + $last;
                        if ( ! in_array( $result['state'], [ 'verified', 'adapter_confirmed' ], true ) ) {
                            $cursor['next_due'] = $result['state'] === 'failed' ? null : max( time() + 5, (int) ( $result['next_due'] ?? time() + 5 ) );
                            $ok = false; break;
                        }
                    }
                    if ( ! $ok ) break;
                    $offset++; $cursor['offset'] = $offset; $cursor['providers'] = []; $cursor['next_due'] = 0;
                }
                if ( $read_failed ) break;
                $guard = $version === null ? null : static function() use ( $cluster, $version, $lease ) {
                    return ! is_wp_error( $version ) && apply_filters( 'gml_resource_cluster_cache_version', null, $cluster, true ) === $version
                        && GML_Atomic_Option_Lock::refresh( self::LOCK, $lease, 180 );
                };
                if ( ! GML_Atomic_Option_Lock::refresh( self::LOCK, $lease, 180 ) ) return;
                if ( $ok && GML_Page_Cache::acknowledge_cluster( $cluster['name'], $cluster['token'], true, $guard ) ) {
                    $completed++; delete_option( $name );
                } elseif ( ! GML_Atomic_Option_Lock::is_owner( self::LOCK, $lease ) ) {
                    return;
                } elseif ( $cursor && self::current_token( $cluster, $read_failed ) ) {
                    // A failed token deletion needs the same bounded retry even
                    // when the adapter has no extra cross-resource version guard.
                    if ( $ok ) {
                        $attempts = (int) ( $cursor['ack_attempts'] ?? 0 ) + 1;
                        $cursor['ack_attempts'] = $attempts;
                        $cursor['state'] = $attempts >= self::MAX_ATTEMPTS ? 'failed' : 'retry';
                        $cursor['next_due'] = $cursor['state'] === 'failed' ? null : time() + min( 3600, 30 * ( 2 ** min( 7, $attempts - 1 ) ) );
                        $last_error = [ 'time' => time(), 'resource_id' => $cluster['resource_id'], 'error' => 'cache_confirmation_failed', 'attempts' => $attempts ];
                    }
                    if ( in_array( $cursor['state'] ?? '', [ 'failed', 'blocked_urls', 'blocked_origin' ], true ) ) $cursor['next_due'] = null;
                    elseif ( empty( $cursor['next_due'] ) ) $cursor['next_due'] = time() + 5;
                    if ( ! self::save_cursor( $cursor_id, $cursor ) ) $write_failed = true;
                } elseif ( $read_failed ) break;
            }
            $remaining = GML_Page_Cache::pending_clusters( 6, true );
            $read_failed = $read_failed || ( ! $remaining && $wpdb->last_error !== '' );
            $next = self::next_active_due();
            if ( $next === false ) $read_failed = true;
            $state = $remaining ? ( $next === null ? 'manual_required' : 'pending' ) : ( $last['state'] ?? 'idle' );
            if ( $read_failed ) $state = 'outbox_read_failed';
            if ( $write_failed ) $state = 'cursor_write_failed';
            update_option( 'gml_resource_cache_worker_status', [ 'state' => $state, 'time' => time(),
                'completed' => $completed, 'attempted_urls' => $processed,
                'last_result' => $last ?: ( $previous_status['last_result'] ?? [] ), 'last_error' => $last_error ], false );
            if ( $read_failed && ! $write_failed ) self::wake( time() + 60 );
            elseif ( $remaining && $next !== null && ! $write_failed ) self::wake( $next );
        } finally { GML_Atomic_Option_Lock::release( self::LOCK, $lease ); }
    }
}
