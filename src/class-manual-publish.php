<?php
/** Bounded independent preparations; existing queue, lease and TM mutation contract. */
if ( ! defined( 'ABSPATH' ) ) exit;
require_once __DIR__ . '/class-manual-resource-publish.php';
require_once __DIR__ . '/class-manual-holds.php';

final class GML_Manual_Publish {
    const OPTION = 'gml_manual_publish_guard';
    const MAX_BATCHES = 4;
    const MAX_RESOURCES = 10;
    const MAX_HASHES = 1000;
    const MAX_TEXT_BYTES = 8192;
    const MAX_TUPLES = 12000;

    public static function scope( array $state ) { return ( $state['version'] ?? 0 ) === 2 ? 'resources' : ( $state['scope'] ?? 'full_page' ); }
    public static function protected_hashes( array $state ) {
        if ( ( $state['version'] ?? 0 ) === 2 ) return $state['hashes'];
        $hashes = $state['hashes'];
        if ( self::scope( $state ) === 'new_assets' ) $hashes = array_values( array_diff( $hashes, $state['baseline_hashes'] ) );
        return array_values( array_unique( array_merge( $hashes, [ $state['source_hash'] ] ) ) );
    }
    private static function selected( array $state, $resource ) {
        return $resource instanceof GML_Resource_Identity && in_array( $resource->get_type(), [ 'post', 'role' ], true )
            && ( in_array( $resource->get_key(), $state['keys'], true ) || in_array( (int) $resource->get_object_id(), $state['objects'], true ) );
    }
    private static function hash_list( $value, $empty = false ) {
        if ( ! is_array( $value ) || ( ! $empty && ! $value ) || count( $value ) > self::MAX_HASHES ) return false;
        foreach ( $value as $hash ) if ( ! is_string( $hash ) || ! preg_match( '/^[a-f0-9]{32}$/D', $hash ) ) return false;
        return true;
    }
    public static function state( $locking = false ) {
        global $wpdb;
        // get_var() maps an empty string to null. Only a missing row means
        // no protection. A present but empty registry must fail closed.
        $row = $wpdb->get_row( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name=%s" . ( $locking ? ' FOR UPDATE' : '' ), self::OPTION ) );
        if ( $wpdb->last_error !== '' ) return new WP_Error( 'gml_manual_read', 'Manual protection could not be read. AI requests are blocked until storage can be read safely.' );
        if ( $row === null ) return null;
        $raw = $row->option_value ?? null;
        $state = is_string( $raw ) ? @unserialize( $raw, [ 'allowed_classes' => false ] ) : false;
        if ( ! is_array( $state ) || ( $state['version'] ?? 0 ) !== 3 ) return self::validate_one( $state );
        $members = $state['batches'] ?? null;
        if ( ! is_array( $members ) || count( $members ) < 2 || count( $members ) > self::MAX_BATCHES ) return self::invalid_set();
        $seen = [];
        foreach ( $members as $id => $one ) {
            if ( is_wp_error( self::validate_one( $one ) ) || $id !== $one['id'] || ! self::claim( $seen, $one ) ) return self::invalid_set();
        }
        return $state;
    }

    private static function invalid_set() {
        return new WP_Error( 'gml_manual_registry', 'Invalid or overlapping protection batches. Protection remains active.' );
    }

    private static function validate_one( $state ) {
        if ( is_array( $state ) && ( $state['version'] ?? 0 ) === 2 ) return GML_Manual_Resource_Publish::validate( $state );
        if ( ! is_array( $state ) || ( $state['version'] ?? 0 ) !== 1 || ! is_string( $state['id'] ?? null ) || $state['id'] === ''
            || ! is_array( $state['keys'] ?? null ) || ! $state['keys'] || count( $state['keys'] ) > self::MAX_RESOURCES
            || ! is_array( $state['objects'] ?? null ) || ! $state['objects'] || count( $state['objects'] ) > self::MAX_RESOURCES
            || ! self::hash_list( $state['hashes'] ?? null ) || ! is_string( $state['source'] ?? null ) || strlen( $state['source'] ) > self::MAX_TEXT_BYTES
            || ! is_string( $state['source_hash'] ?? null ) || ! hash_equals( md5( $state['source'] ), $state['source_hash'] ) ) return new WP_Error( 'gml_manual_state', 'Invalid manual protection metadata. Protection was not removed; review storage before continuing.' );
        foreach ( $state['objects'] as $object ) if ( ! is_int( $object ) || $object < 1 ) return new WP_Error( 'gml_manual_state', 'Invalid protected object.' );
        foreach ( $state['keys'] as $key ) if ( ! is_string( $key ) || ! preg_match( '/^post:[a-z0-9_-]+:[1-9][0-9]*$/D', $key ) ) return new WP_Error( 'gml_manual_state', 'Invalid protected resource.' );
        if ( ! in_array( self::scope( $state ), [ 'full_page', 'new_assets' ], true )
            || ( self::scope( $state ) === 'new_assets' && ( ! self::hash_list( $state['baseline_hashes'] ?? null, true ) || array_diff( $state['baseline_hashes'] ?? [], $state['hashes'] ) ) )
            || ( isset( $state['scope_fault'] ) && $state['scope_fault'] !== 'identity_limit' )
            || ! in_array( $state['source_hash'], $state['hashes'], true ) || ! in_array( $state['context'] ?? null, [ 'text', 'attribute', 'seo_title', 'seo_meta' ], true )
            || ! is_string( $state['source_lang'] ?? null ) || ! is_array( $state['languages'] ?? null ) || ! $state['languages'] || count( $state['languages'] ) > 12 ) return new WP_Error( 'gml_manual_state', 'Incomplete protected scope, source or language metadata.' );
        foreach ( $state['languages'] as $language ) if ( ! is_string( $language ) || $language === '' || $language !== GML_Language_Utils::normalize_code( $language ) ) return new WP_Error( 'gml_manual_state', 'Invalid protected language.' );
        return $state;
    }
    /** Only pass validated option snapshots. Singles keep their original representation. */
    public static function batches( $stored ) {
        if ( ! is_array( $stored ) ) return [];
        return $stored['version'] === 3 ? $stored['batches'] : [ $stored['id'] => $stored ];
    }

    /** Held batches reserve their real scope for a lossless rollback but do not protect the whole page. */
    public static function active_batches( $stored ) {
        return array_filter( self::batches( $stored ), static function( $batch ) { return ! isset( $batch['independent'] ); } );
    }

    public static function select( $stored, $id ) {
        if ( is_wp_error( $stored ) ) return $stored;
        if ( $id === '' && ( $stored['version'] ?? 0 ) !== 3 && ! isset( $stored['independent'] ) ) return $stored;
        $all = self::active_batches( $stored );
        if ( $id === '' && ! $all ) return null;
        if ( is_string( $id ) && isset( $all[$id] ) ) return $all[$id];
        return new WP_Error( 'gml_manual_selection', 'Select an active batch. Reload the batch list if it has changed.' );
    }

    private static function claim( array &$seen, array $state ) {
        $keys = [];
        if ( $state['version'] === 1 ) {
            foreach ( $state['objects'] as $id ) $keys[] = 'post:' . $id;
        } else {
            foreach ( $state['entries'] as $e ) {
                if ( $e['kind'] === 'post' ) $keys[] = 'post:' . $e['id'];
                else {
                    $keys[] = 'slug:' . $e['taxonomy'] . ':' . $e['slug'];
                    $keys[] = 'name:' . $e['taxonomy'] . ':' . $e['name'];
                    if ( $e['id'] ) $keys[] = 'term:' . $e['taxonomy'] . ':' . $e['id'];
                }
            }
        }
        foreach ( $keys as $key ) {
            if ( isset( $seen[$key] ) ) return false;
            $seen[$key] = true;
        }
        return true;
    }

    public static function can_add( $stored, array $proposed ) {
        if ( is_wp_error( $stored ) ) return $stored;
        $all = self::batches( $stored );
        if ( count( $all ) >= self::MAX_BATCHES ) return new WP_Error( 'gml_manual_capacity', 'The active batch limit has been reached.' );
        $seen = [];
        foreach ( $all as $one ) if ( ! self::claim( $seen, $one ) ) return self::invalid_set();
        return self::claim( $seen, $proposed ) ? true : new WP_Error( 'gml_manual_duplicate', 'This resource or planned category already belongs to a protection batch.' );
    }

    /** @internal Caller holds the current option FOR UPDATE inside the existing fenced transaction. */
    public static function change_locked( $stored, $id, $next ) {
        global $wpdb;
        if ( is_wp_error( $stored ) || (int) $wpdb->get_var( 'SELECT @@in_transaction' ) !== 1 ) return false;
        $all = self::batches( $stored );
        if ( $id === '' ) {
            if ( ! $next || isset( $all[$next['id']] ) || true !== self::can_add( $stored, $next ) ) return false;
        } elseif ( ! isset( $all[$id] ) || ( $next && $next['id'] !== $id ) ) return false;
        if ( $next === null ) unset( $all[$id] );
        else {
            if ( is_wp_error( self::validate_one( $next ) ) ) return false;
            $all[$next['id']] = $next;
        }
        $seen = [];
        foreach ( $all as $one ) if ( ! self::claim( $seen, $one ) ) return false;
        $value = count( $all ) > 1 ? [ 'version' => 3, 'batches' => $all ] : reset( $all );
        if ( $stored === null ) return $wpdb->insert( $wpdb->options, [ 'option_name' => self::OPTION, 'option_value' => serialize( $value ), 'autoload' => 'no' ] ) === 1;
        $where = [ 'option_name' => self::OPTION, 'option_value' => serialize( $stored ) ];
        if ( ! $all ) return $wpdb->delete( $wpdb->options, $where ) === 1;
        if ( $value === $stored ) return true;
        return $wpdb->update( $wpdb->options, [ 'option_value' => serialize( $value ), 'autoload' => 'no' ], $where ) === 1;
    }

    private static function baseline_sql( $state, $alias ) {
        global $wpdb;
        if ( self::scope( $state ) !== 'new_assets' || ! $state['baseline_hashes'] ) return '';
        return $wpdb->prepare( " AND $alias.source_hash NOT IN (" . implode( ',', array_fill( 0, count( $state['baseline_hashes'] ), '%s' ) ) . ')', $state['baseline_hashes'] );
    }
    public static function exclusion_sql( $alias = 'q', $state = null ) {
        global $wpdb;
        $state = $state ?? self::state();
        if ( is_wp_error( $state ) || ( $state && isset( $state['scope_fault'] ) ) ) return ' AND 1=0';
        if ( ! $state ) return '';
        if ( $state['version'] === 3 ) {
            $sql = '';
            foreach ( $state['batches'] as $one ) $sql .= self::exclusion_sql( $alias, $one );
            return $sql;
        }
        if ( isset( $state['independent'] ) ) return GML_Manual_Holds::exclude( $state['independent'], $alias );
        if ( ( $state['version'] ?? 0 ) === 2 ) return GML_Manual_Resource_Publish::exclusion_sql( $state, $alias );
        $alias = preg_match( '/^[a-z][a-z0-9_]*$/D', $alias ) ? $alias : 'q';
        $hashes = self::protected_hashes( $state ); $objects = implode( ',', array_map( 'absint', $state['objects'] ) );
        $m = GML_Resource_Manifest_Store::manifest_table(); $s = GML_Resource_Manifest_Store::relation_table();
        return $wpdb->prepare( " AND $alias.source_hash NOT IN (" . implode( ',', array_fill( 0, count( $hashes ), '%s' ) ) . ')', $hashes )
            . " AND NOT EXISTS (SELECT 1 FROM $s gml_mp_s INNER JOIN $m gml_mp_m ON gml_mp_m.id=gml_mp_s.resource_id AND gml_mp_m.manifest_generation=gml_mp_s.manifest_generation
                WHERE gml_mp_s.source_hash=$alias.source_hash AND gml_mp_m.resource_type IN ('post','role') AND gml_mp_m.object_id IN ($objects)" . self::baseline_sql( $state, 'gml_mp_s' ) . ')';
    }
    public static function blocked_hashes( array $hashes, $subject = null, $from = '', $to = '' ) {
        $hashes = array_values( array_unique( $hashes ) ); if ( ! $hashes ) return [];
        $captured = GML_Manual_Resource_Publish::request_blocked( $hashes, $subject );
        $available = array_values( array_diff( $hashes, $captured ) );
        if ( ! $available ) return $captured;
        $active_blocked = self::blocked_current_hashes( $available, $subject, $from, $to );
        return array_values( array_unique( array_merge( $captured, $active_blocked ) ) );
    }
    private static function blocked_current_hashes( array $hashes, $subject, $from, $to ) {
        $state = self::state(); if ( is_wp_error( $state ) || ( $state && isset( $state['scope_fault'] ) ) ) return $hashes;
        $blocked = [];
        foreach ( self::batches( $state ) as $one ) {
            if ( isset( $one['scope_fault'] ) ) return $hashes;
            $hits = isset( $one['independent'] ) ? GML_Manual_Holds::blocked( $one['independent'], $hashes, $from, $to )
                : self::blocked_one( $one, $hashes, $subject );
            $blocked = array_merge( $blocked, $hits );
        }
        return array_values( array_unique( $blocked ) );
    }

    private static function blocked_one( array $state, array $hashes, $subject ) {
        global $wpdb;
        if ( ( $state['version'] ?? 0 ) === 2 ) return GML_Manual_Resource_Publish::blocked( $state, $hashes, $subject );
        $resource = $subject instanceof GML_Resource_Identity ? $subject : ( $subject !== null ? GML_Resource_Identity::resolve( $subject ) : GML_Resource_Identity::current_public() );
        $protected = self::protected_hashes( $state );
        if ( self::selected( $state, $resource ) ) return self::scope( $state ) === 'full_page' ? $hashes
            : array_values( array_unique( array_merge( array_diff( $hashes, $state['baseline_hashes'] ), array_intersect( $hashes, $protected ) ) ) );
        $blocked = array_values( array_intersect( $hashes, $protected ) ); $remaining = array_values( array_diff( $hashes, $blocked ) );
        $m = GML_Resource_Manifest_Store::manifest_table(); $s = GML_Resource_Manifest_Store::relation_table(); $objects = implode( ',', array_map( 'absint', $state['objects'] ) );
        foreach ( array_chunk( $remaining, 500 ) as $chunk ) {
            $slots = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
            $rows = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT s.source_hash FROM $s s INNER JOIN $m m ON m.id=s.resource_id AND m.manifest_generation=s.manifest_generation
                WHERE m.resource_type IN ('post','role') AND m.object_id IN ($objects) AND s.source_hash IN ($slots)" . self::baseline_sql( $state, 's' ), $chunk ) );
            if ( $wpdb->last_error !== '' ) return $hashes;
            $blocked = array_merge( $blocked, (array) $rows );
        }
        return array_values( array_unique( $blocked ) );
    }

    /** Remember observed identities even if a later render removes them. M -> option lock order matches publication writes. */
    public static function observe_resource( $subject, array $hashes, $retain_current = false ) {
        $state = self::state(); if ( is_wp_error( $state ) ) return $state;
        foreach ( self::active_batches( $state ) as $one ) {
            $result = self::observe_one( $one, $subject, $hashes, $retain_current );
            if ( is_wp_error( $result ) ) return $result;
        }
        return true;
    }

    private static function observe_one( array $state, $subject, array $hashes, $retain_current ) {
        global $wpdb;
        if ( ( $state['version'] ?? 0 ) === 2 ) return GML_Manual_Resource_Publish::observe( $state, $subject, $hashes, $retain_current );
        $resource = $subject instanceof GML_Resource_Identity ? $subject : GML_Resource_Identity::resolve( $subject );
        if ( ! self::selected( $state, $resource ) ) return true;
        $hashes = array_values( array_unique( array_filter( $hashes, static function( $hash ) { return is_string( $hash ) && preg_match( '/^[a-f0-9]{32}$/D', $hash ); } ) ) );
        if ( ! $retain_current && ! array_diff( $hashes, $state['hashes'] ) ) return true;
        $active = $wpdb->get_var( 'SELECT @@in_transaction' );
        if ( $wpdb->last_error !== '' ) return new WP_Error( 'gml_manual_observe_failed', 'New source protection could not be recorded. No translation was queued.' );
        $own = (int) $active === 0;
        if ( $own && $wpdb->query( 'START TRANSACTION' ) === false ) return new WP_Error( 'gml_manual_observe_failed', 'New source protection could not be recorded.' );
        try {
            $m = GML_Resource_Manifest_Store::manifest_table(); $s = GML_Resource_Manifest_Store::relation_table();
            $wpdb->get_col( $wpdb->prepare( "SELECT id FROM $m WHERE resource_type IN ('post','role') AND object_id=%d ORDER BY id FOR UPDATE", $resource->get_object_id() ) );
            if ( $wpdb->last_error !== '' ) throw new RuntimeException();
            $registry = self::lock_state(); $current = self::select( $registry, $state['id'] ); if ( is_wp_error( $current ) ) throw new RuntimeException();
            if ( $current && $current['id'] === $state['id'] && self::selected( $current, $resource ) ) {
                if ( $retain_current ) {
                    $old = $wpdb->get_col( $wpdb->prepare( "SELECT s.source_hash FROM $s s JOIN $m m ON m.id=s.resource_id AND m.manifest_generation=s.manifest_generation WHERE m.resource_type IN ('post','role') AND m.object_id=%d LIMIT 1001", $resource->get_object_id() ) );
                    if ( $wpdb->last_error !== '' ) throw new RuntimeException();
                    $hashes = array_merge( $hashes, $old );
                }
                $merged = array_values( array_unique( array_merge( $current['hashes'], $hashes ) ) ); sort( $merged );
                if ( count( $merged ) > self::MAX_HASHES ) $current['scope_fault'] = 'identity_limit';
                else $current['hashes'] = $merged;
                if ( ! self::change_locked( $registry, $current['id'], $current ) ) throw new RuntimeException();
            }
            if ( $own && $wpdb->query( 'COMMIT' ) === false ) throw new RuntimeException();
            wp_cache_delete( self::OPTION, 'options' ); wp_cache_delete( 'notoptions', 'options' );
            return $own && $current && isset( $current['scope_fault'] ) ? new WP_Error( 'gml_manual_limit', 'Protection identity limit reached. Protection remains active; review the source changes.' ) : true;
        } catch ( Throwable $error ) {
            if ( $own ) $wpdb->query( 'ROLLBACK' );
            return new WP_Error( 'gml_manual_observe_failed', 'New source protection could not be recorded. No translation was queued.' );
        }
    }
    private static function lock_state() {
        // Under REPEATABLE READ, a later plain SELECT can still return an old snapshot.
        // Consume the current value obtained by the locking read itself.
        return self::state( true );
    }

    public static function preview( array $keys, $source, array $translations = [], $context = 'text', $scope = 'new_assets' ) {
        if ( ! current_user_can( 'manage_options' ) ) return new WP_Error( 'forbidden', 'Permission denied.' );
        if ( self::state() !== null ) return new WP_Error( 'gml_manual_active', 'A preparation already exists or cannot be read. Review it before creating another.' );
        foreach ( $keys as $key ) if ( ! is_string( $key ) ) return new WP_Error( 'gml_manual_input', 'Resource keys must be plain text.' );
        $keys = array_values( array_unique( array_filter( array_map( 'strval', $keys ) ) ) ); sort( $keys );
        $source = is_string( $source ) ? trim( str_replace( [ "\r\n", "\r" ], "\n", $source ) ) : '';
        if ( ! $keys || count( $keys ) > self::MAX_RESOURCES || $source === '' || strlen( $source ) > self::MAX_TEXT_BYTES || GML_Translation_Text::plain_text( $source ) !== $source
            || ! in_array( $context, [ 'text', 'attribute', 'seo_title', 'seo_meta' ], true ) || ! in_array( $scope, [ 'new_assets', 'full_page' ], true ) ) return new WP_Error( 'gml_manual_input', 'Choose 1–10 published post resources, a protection scope and one exact plain source text (at most 8192 bytes).' );
        return self::snapshot( [ 'version' => 1, 'id' => '', 'scope' => $scope, 'keys' => $keys, 'objects' => [], 'hashes' => [], 'source' => $source, 'source_hash' => md5( $source ), 'context' => $context ], $translations, false, true );
    }
    public static function review( $batch = '' ) {
        if ( ! current_user_can( 'manage_options' ) ) return new WP_Error( 'forbidden', 'Permission denied.' );
        $state = self::select( self::state(), $batch );
        if ( is_array( $state ) && ( $state['version'] ?? 0 ) === 2 ) return GML_Manual_Resource_Publish::review( $state );
        return $state && ! is_wp_error( $state ) ? self::snapshot( $state ) : $state;
    }
    private static function snapshot( array $state, array $translations = [], $locking = false, $initial = false ) {
        global $wpdb;
        if ( isset( $state['scope_fault'] ) ) return new WP_Error( 'gml_manual_limit', 'Protection remains active: the bounded source identity limit was exceeded. Review the source changes before continuing.' );
        $lock = $locking ? ' FOR UPDATE' : '';
        $config = $wpdb->get_results( $wpdb->prepare( "SELECT option_name,option_value FROM {$wpdb->options} WHERE option_name IN (%s,%s,%s) ORDER BY option_name" . $lock, 'gml_source_lang', 'gml_languages', GML_Resource_Manifest_Manager::GLOBAL_OPTION ), ARRAY_A );
        if ( $wpdb->last_error !== '' ) return new WP_Error( 'gml_manual_read', 'Configuration could not be read.' );
        $settings = []; foreach ( $config as $row ) $settings[$row['option_name']] = maybe_unserialize( $row['option_value'] );
        $source_lang = GML_Language_Utils::normalize_code( $settings['gml_source_lang'] ?? 'en' ); $languages = [];
        foreach ( (array) ( $settings['gml_languages'] ?? [] ) as $language ) if ( ! GML_Language_Utils::is_external_language( $language ) && ! empty( $language['code'] ) && ( ! isset( $language['enabled'] ) || $language['enabled'] ) ) $languages[] = GML_Language_Utils::normalize_code( $language['code'] );
        $languages = array_values( array_unique( array_filter( $languages ) ) );
        if ( ! $source_lang || ! $languages || count( $languages ) > 12 ) return new WP_Error( 'gml_manual_languages', 'Configure 1–12 local target languages.' );
        if ( ! $initial && ( ( $state['source_lang'] ?? null ) !== $source_lang || ( $state['languages'] ?? null ) !== $languages ) ) return new WP_Error( 'gml_manual_configuration', 'Source/target languages changed. Protection remains active; restore the reviewed language configuration before continuing.' );
        $resources = []; $objects = []; $current_hashes = []; $m = GML_Resource_Manifest_Store::manifest_table(); $s = GML_Resource_Manifest_Store::relation_table();
        foreach ( $state['keys'] as $key ) {
            $resource = GML_Resource_Identity::resolve( $key );
            if ( ! $resource || $resource->get_type() !== 'post' || ! $resource->is_eligible() ) return new WP_Error( 'gml_manual_resource', 'A selected published post resource is unavailable.' );
            $object = (int) $resource->get_object_id();
            $post_row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->posts} WHERE ID=%d" . $lock, $object ) );
            if ( ! $post_row || $wpdb->last_error !== '' ) return new WP_Error( 'gml_manual_resource', 'Current source could not be read.' );
            $resource = GML_Resource_Identity::for_post( new WP_Post( $post_row ) );
            $content_guard = hash( 'sha256', wp_json_encode( [ $post_row->post_title, $post_row->post_content, $post_row->post_excerpt ] ) );
            $row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $m WHERE resource_key=%s" . $lock, $key ), ARRAY_A );
            if ( ! $resource || ! $row || $wpdb->last_error !== '' ) return new WP_Error( 'gml_manual_resource', 'Selected inventory is unavailable.' );
            if ( $initial && ( $row['discovery_state'] !== 'complete' || (int) $row['global_generation'] !== max( 1, (int) ( $settings[GML_Resource_Manifest_Manager::GLOBAL_OPTION] ?? 1 ) ) || ! hash_equals( $resource->get_source_revision(), $row['source_revision'] ) ) ) return new WP_Error( 'gml_manual_stale', 'Refresh the selected current inventory before preparing manual text.' );
            $resources[] = [ 'key' => $key, 'object_id' => $object, 'revision' => $resource->get_source_revision(), 'content_guard' => $content_guard, 'manifest' => $row ]; $objects[] = $object;
            $current = $wpdb->get_col( $wpdb->prepare( "SELECT source_hash FROM $s WHERE resource_id=%d AND manifest_generation=%d ORDER BY source_hash LIMIT 1001" . $lock, $row['id'], $row['manifest_generation'] ) );
            if ( $wpdb->last_error !== '' ) return new WP_Error( 'gml_manual_read', 'Source membership could not be read.' );
            if ( count( $current ) > self::MAX_HASHES ) return new WP_Error( 'gml_manual_limit', 'Preparation is limited to 1000 source identities. Narrow the selected resources.' );
            $current_hashes = array_merge( $current_hashes, $current );
        }
        $current_hashes = array_values( array_unique( $current_hashes ) ); sort( $current_hashes );
        if ( $initial && self::scope( $state ) === 'new_assets' ) $state['baseline_hashes'] = $current_hashes;
        $hashes = array_values( array_unique( array_merge( $state['hashes'], $current_hashes, [ $state['source_hash'] ] ) ) ); sort( $hashes );
        if ( count( $hashes ) > self::MAX_HASHES ) return new WP_Error( 'gml_manual_limit', 'Preparation is limited to 1000 source identities. Narrow the selected resources.' );
        $state['source_lang'] = $source_lang; $state['languages'] = $languages; $state['objects'] = array_values( array_unique( $objects ) ); $state['hashes'] = $hashes;
        // Only the explicitly written text needs shared-write impact CAS. Old navigation is a protection policy, not another TM write.
        $refs = $wpdb->get_results( $wpdb->prepare( "SELECT DISTINCT m.id,m.resource_key,m.manifest_generation,m.manifest_fingerprint,m.source_revision,m.global_generation,m.discovery_state
            FROM $s s FORCE INDEX (source_hash) STRAIGHT_JOIN $m m ON m.id=s.resource_id AND s.manifest_generation=m.manifest_generation
            WHERE s.source_hash=%s ORDER BY m.id LIMIT 1001" . $lock, $state['source_hash'] ), ARRAY_A );
        if ( $wpdb->last_error !== '' ) return new WP_Error( 'gml_manual_shared_read_failed', 'Shared write impact could not be read. No preparation was changed. Review storage and retry Preview.' );
        $truncated = count( $refs ) > 1000;
        $writes = array_filter( $translations, static function( $text ) { return is_string( $text ) && trim( $text ) !== ''; } );
        if ( $truncated && ( $initial || $writes ) ) return new WP_Error( 'gml_manual_shared_limit', 'The declared text has at least 1001 stored shared resources. Manual writing exceeds the 1000-resource review limit; no preparation was changed.' );
        $refs = array_slice( $refs, 0, 1000 );
        $protected = self::protected_hashes( $state ); $slots = implode( ',', array_fill( 0, count( $protected ), '%s' ) );
        $tm = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}gml_index WHERE source_hash IN ($slots) ORDER BY id LIMIT 12001" . $lock, $protected ), ARRAY_A );
        if ( $wpdb->last_error !== '' ) return new WP_Error( 'gml_manual_read', 'Stored translations could not be read.' );
        $queue = $wpdb->get_results( $wpdb->prepare( "SELECT id,source_hash,source_lang,target_lang,status,attempts,priority FROM {$wpdb->prefix}gml_queue WHERE source_hash IN ($slots) AND status IN ('pending','processing','failed') ORDER BY id LIMIT 12001" . $lock, $protected ), ARRAY_A );
        if ( $wpdb->last_error !== '' ) return new WP_Error( 'gml_manual_read', 'Existing queue work could not be read.' );
        if ( count( $tm ) > self::MAX_TUPLES || count( $queue ) > self::MAX_TUPLES ) return new WP_Error( 'gml_manual_limit', 'Protected work exceeds the bounded review limit. Protection was not removed.' );
        $records = [];
        foreach ( $translations as $lang => $text ) {
            if ( ! is_string( $lang ) || ! is_string( $text ) || ! in_array( $lang, $languages, true ) ) return new WP_Error( 'gml_manual_input', 'Use only configured local target languages.' );
            $text = trim( str_replace( [ "\r\n", "\r" ], "\n", $text ) ); if ( $text === '' ) continue;
            if ( strlen( $text ) > self::MAX_TEXT_BYTES || GML_Translation_Text::plain_text( $text ) !== $text || GML_Translation_Text::obvious_contamination( $state['source'], $text ) ) return new WP_Error( 'gml_manual_input', 'Manual translations must be valid plain text, at most 8192 bytes.' );
            foreach ( $tm as $row ) if ( $row['source_hash'] === $state['source_hash'] && $row['source_lang'] === $source_lang && $row['target_lang'] === $lang ) return new WP_Error( 'gml_manual_exists', 'A translation already exists for an entered language. Existing rows are never replaced here; use the normal translation editor.' );
            $records[] = [ 'source_hash' => $state['source_hash'], 'source_text' => $state['source'], 'source_lang' => $source_lang, 'target_lang' => $lang, 'translated_text' => $text, 'context_type' => $state['context'], 'status' => 'manual' ];
        }
        $result = [ 'state' => $state, 'resources' => $resources, 'references' => $refs, 'references_truncated' => $truncated, 'configuration' => $config,
            'source_lang' => $source_lang, 'languages' => $languages, 'tm' => $tm, 'queue' => $queue, 'records' => $records ];
        $remaining = self::remaining( $result ); if ( is_wp_error( $remaining ) ) return $remaining;
        $result['remaining'] = $remaining; $result['token'] = self::token( $result ); return $result;
    }
    private static function token( array $snapshot ) { unset( $snapshot['token'], $snapshot['remaining'] ); return hash( 'sha256', wp_json_encode( $snapshot ) ); }

    /** Current-generation live references plus every unfinished queue tuple; retained retired history is not live. */
    private static function remaining( array $snapshot, $locking = false ) {
        global $wpdb;
        $valid = []; foreach ( $snapshot['tm'] as $row ) if ( in_array( $row['status'], [ 'auto', 'manual' ], true ) && trim( $row['translated_text'] ) !== '' ) $valid[$row['source_hash'].'|'.$row['source_lang'].'|'.$row['target_lang']] = true;
        $needed = []; foreach ( $snapshot['queue'] as $row ) { $key=$row['source_hash'].'|'.$row['source_lang'].'|'.$row['target_lang']; if ( ! isset( $valid[$key] ) ) $needed[$key]=[ 'source_hash'=>$row['source_hash'], 'source_lang'=>$row['source_lang'], 'target_lang'=>$row['target_lang'], 'origin'=>'queued' ]; }
        if ( $locking && $needed ) return array_values( $needed );
        $unresolved = [];
        foreach ( self::protected_hashes( $snapshot['state'] ) as $hash ) foreach ( $snapshot['languages'] as $lang ) if ( ! isset( $valid[$hash.'|'.$snapshot['source_lang'].'|'.$lang] ) ) $unresolved[$hash][]=$lang;
        if ( $unresolved ) {
            $m=GML_Resource_Manifest_Store::manifest_table(); $s=GML_Resource_Manifest_Store::relation_table(); $live=[];
            if ( $locking ) {
                // Resolved TM rows are already locked. Only unresolved identities need a live/gap fence.
                foreach ( $unresolved as $hash=>$languages ) {
                    $row=$wpdb->get_var( $wpdb->prepare( "SELECT s.resource_id FROM $s s FORCE INDEX (source_hash) STRAIGHT_JOIN $m m ON m.id=s.resource_id AND m.manifest_generation=s.manifest_generation WHERE s.source_hash=%s AND m.discovery_state NOT IN ('excluded','permanent_redirect') LIMIT 1 FOR UPDATE", $hash ) );
                    if ( $wpdb->last_error !== '' ) return new WP_Error( 'gml_manual_live_read', 'Current protected references could not be checked. Protection was kept.' );
                    if ( $row !== null ) { $live[]=$hash; break; }
                }
            } else {
                $hashes=array_keys($unresolved);$slots=implode(',',array_fill(0,count($hashes),'%s'));
                $live=$wpdb->get_col($wpdb->prepare("SELECT DISTINCT s.source_hash FROM $s s FORCE INDEX (source_hash) STRAIGHT_JOIN $m m ON m.id=s.resource_id AND m.manifest_generation=s.manifest_generation WHERE s.source_hash IN ($slots) AND m.discovery_state NOT IN ('excluded','permanent_redirect')",$hashes));
                if($wpdb->last_error!=='')return new WP_Error('gml_manual_live_read','Current protected references could not be checked. Protection was kept.');
            }
            foreach($live as $hash)foreach($unresolved[$hash] as $lang){$key=$hash.'|'.$snapshot['source_lang'].'|'.$lang;$needed[$key]=['source_hash'=>$hash,'source_lang'=>$snapshot['source_lang'],'target_lang'=>$lang,'origin'=>isset($needed[$key])?'live and queued':'live'];}
        }
        ksort($needed);return array_values($needed);
    }

    /** Acquire the same provider boundary; an active/abandoned request is not cancelled. */
    private static function boundary() {
        global $wpdb;
        // Source revision and queued tuples must participate in the same row-lock boundary.
        $tables = [ $wpdb->posts, $wpdb->prefix . 'gml_queue' ];
        $engines = $wpdb->get_results( $wpdb->prepare( 'SELECT TABLE_NAME,ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=%s AND TABLE_NAME IN (%s,%s)', DB_NAME, $tables[0], $tables[1] ), OBJECT_K );
        if ( $wpdb->last_error !== '' ) return new WP_Error( 'gml_manual_storage', 'Transactional source and queue storage could not be checked.' );
        foreach ( $tables as $table ) if ( strtoupper( (string) ( $engines[$table]->ENGINE ?? '' ) ) !== 'INNODB' ) return new WP_Error( 'gml_manual_storage', 'Manual protection changes require InnoDB source and queue tables. Existing protection was kept.' );
        $lock = GML_Atomic_Option_Lock::get( GML_Queue_Processor::LOCK_OPTION );
        if ( $lock['token'] !== '' || $lock['expires'] > 0 ) return new WP_Error( 'gml_manual_busy', 'An active or abandoned worker/manual AI request must finish or recover before changing protection.' );
        $token = GML_Atomic_Option_Lock::acquire( GML_Queue_Processor::LOCK_OPTION, 180 );
        if ( $token === '' ) return new WP_Error( 'gml_manual_busy', 'A worker started. Retry after it finishes.' );
        // Another request can accept a job between the first check and lease acquisition.
        // Read the database under our lease, never the request-local option cache.
        $pending = GML_Manual_Translation::pending_id_from_storage();
        if ( is_wp_error( $pending ) || $pending ) {
            GML_Atomic_Option_Lock::release( GML_Queue_Processor::LOCK_OPTION, $token );
            return is_wp_error( $pending )
                ? new WP_Error( 'gml_manual_storage', 'The current explicit AI request could not be read safely. Protection was not changed.' )
                : new WP_Error( 'gml_manual_busy', 'An accepted manual AI request must finish before changing protection.' );
        }
        return $token;
    }

    public static function resource_boundary( callable $operation, $hold = false ) {
        $lease = self::boundary(); if ( is_wp_error( $lease ) ) return $lease;
        $keep = false;
        try { $result = $operation( $lease ); $keep = $hold && ! is_wp_error( $result ); return $result; }
        finally { if ( ! $keep ) GML_Atomic_Option_Lock::release( GML_Queue_Processor::LOCK_OPTION, $lease ); }
    }
    public static function capture_resource( $subject ) { GML_Manual_Resource_Publish::capture( $subject ); }
    public static function preview_resources( array $keys, array $plans = [] ) { return GML_Manual_Resource_Publish::preview( $keys, $plans ); }
    public static function prepare_resources( array $keys, array $plans, $expected ) { return GML_Manual_Resource_Publish::prepare( $keys, $plans, $expected ); }

    public static function resource_transaction_fence( $token ) { return self::lock_boundary( $token ); }

    private static function lock_boundary( $token ) {
        global $wpdb;
        // Prevent lease expiry/takeover while the option and TM transaction commits.
        $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name=%s FOR UPDATE", GML_Queue_Processor::LOCK_OPTION ) );
        return $wpdb->last_error === '' && GML_Atomic_Option_Lock::is_owner( GML_Queue_Processor::LOCK_OPTION, $token );
    }

    public static function prepare( array $keys, $source, array $translations, $context, $expected, $scope = 'new_assets' ) {
        $preview = self::preview( $keys, $source, $translations, $context, $scope );
        if ( is_wp_error( $preview ) ) return $preview;
        return self::write( $preview, $expected, true );
    }

    public static function fill( array $translations, $expected, $batch = '' ) {
        if ( ! is_string( $expected ) ) return new WP_Error( 'gml_manual_input', 'Invalid preparation snapshot.' );
        if ( ! current_user_can( 'manage_options' ) ) return new WP_Error( 'forbidden', 'Permission denied.' );
        $state = self::select( self::state(), $batch ); if ( ! $state || is_wp_error( $state ) ) return new WP_Error( 'gml_manual_missing', 'No readable preparation exists.' );
        if ( ( $state['version'] ?? 0 ) === 2 ) return new WP_Error( 'gml_resource_guard_editor', 'Use the current inventory manual editor for resource-level protection.' );
        $preview = self::snapshot( $state, $translations );
        if ( is_wp_error( $preview ) ) return $preview;
        // The form token reviews current state; its new human texts are separately confirmed.
        $review = self::snapshot( $state );
        if ( is_wp_error( $review ) || ! hash_equals( $review['token'], (string) $expected ) ) return new WP_Error( 'gml_manual_conflict', 'Preparation changed. Refresh and confirm the current impact.' );
        return self::write( $preview, $preview['token'], false );
    }

    private static function write( array $preview, $expected, $initial ) {
        global $wpdb;
        if ( ! is_string( $expected ) || ! hash_equals( $preview['token'], $expected ) ) return new WP_Error( 'gml_manual_conflict', 'Source, translation or shared impact changed. No preparation was saved.' );
        $lease = self::boundary(); if ( is_wp_error( $lease ) ) return $lease;
        try {
            $mutation = static function() use ( $preview, $expected, $initial, $lease, $wpdb ) {
                if ( ! self::lock_boundary( $lease ) ) return false;
                $stored = self::select( self::state(), $preview['state']['id'] );
                if ( is_wp_error( $stored ) || ( $initial ? $stored !== null : ! $stored || $stored['id'] !== $preview['state']['id'] ) ) return false;
                $translations = []; foreach ( $preview['records'] as $record ) $translations[$record['target_lang']] = $record['translated_text'];
                $current = self::snapshot( $preview['state'], $translations, true, $initial );
                if ( is_wp_error( $current ) || ! hash_equals( $current['token'], $expected ) ) return false;
                $registry = self::lock_state();
                $latest = self::select( $registry, $preview['state']['id'] );
                if ( is_wp_error( $latest ) || $latest !== $stored ) return false;
                foreach ( $current['queue'] as $row ) if ( $row['status'] === 'processing' ) return false;
                $state = $current['state'];
                if ( ! $initial ) return self::change_locked( $registry, $state['id'], $state );
                $state['id'] = wp_generate_uuid4(); $state['created_at'] = time(); $state['actor'] = get_current_user_id();
                return $wpdb->insert( $wpdb->options, [ 'option_name' => self::OPTION, 'option_value' => serialize( $state ), 'autoload' => 'no' ] ) === 1;
            };
            if ( $preview['records'] ) $saved = GML_Translation_Memory::insert_missing_batch( $preview['records'], $mutation );
            else {
                if ( ! GML_Resource_Approval::transaction_health( true )['ready'] || (int) $wpdb->get_var( 'SELECT @@in_transaction' ) !== 0 ) return new WP_Error( 'gml_manual_storage', 'Transactional storage is unavailable.' );
                $saved = false;
                if ( $wpdb->query( 'START TRANSACTION' ) !== false ) {
                    if ( $mutation() && $wpdb->query( 'COMMIT' ) !== false ) $saved = true;
                    else $wpdb->query( 'ROLLBACK' );
                }
            }
            wp_cache_delete( self::OPTION, 'options' ); wp_cache_delete( 'notoptions', 'options' );
            return $saved === false ? new WP_Error( 'gml_manual_conflict', 'Preparation failed or changed. Existing translations and protection were preserved; refresh before retrying.' ) : [ 'protected' => true, 'ledger' => $saved ];
        } finally { GML_Atomic_Option_Lock::release( GML_Queue_Processor::LOCK_OPTION, $lease ); }
    }

    /** No force release: unresolved live or queued assets keep protection active. */
    public static function finish( $expected, $batch = '' ) {
        if ( ! current_user_can( 'manage_options' ) ) return new WP_Error( 'forbidden', 'Permission denied.' );
        $active = self::select( self::state(), $batch );
        if ( ! is_array( $active ) ) return new WP_Error( 'gml_manual_conflict', 'Select an active protection batch.' );
        $batch = $active['id'];
        if ( is_array( $active ) && ( $active['version'] ?? 0 ) === 2 ) return GML_Manual_Resource_Publish::finish( $expected, $batch );
        $review = self::review( $batch );
        if ( ! $review || is_wp_error( $review ) || ! is_string( $expected ) || ! hash_equals( $review['token'], $expected ) ) return new WP_Error( 'gml_manual_conflict', 'Review the current protection before finishing.' );
        $lease = self::boundary(); if ( is_wp_error( $lease ) ) return $lease;
        global $wpdb;
        try {
            if ( ! GML_Resource_Approval::transaction_health( true )['ready'] || (int) $wpdb->get_var( 'SELECT @@in_transaction' ) !== 0 || $wpdb->query( 'START TRANSACTION' ) === false ) return new WP_Error( 'gml_manual_storage', 'Transactional storage is unavailable.' );
            $ok = self::lock_boundary( $lease );
            $state = self::select( self::state(), $batch );
            $current = $state && ! is_wp_error( $state ) ? self::snapshot( $state, [], true ) : null;
            $ok = $ok && $current && ! is_wp_error( $current ) && hash_equals( $current['token'], $expected );
            if ( $ok ) {
                foreach ( $current['resources'] as $resource ) {
                    $m = $resource['manifest'];
                    if ( $m['discovery_state'] !== 'complete' || ! hash_equals( $m['source_revision'], $resource['revision'] ) || (int) $m['global_generation'] !== GML_Resource_Manifest_Manager::global_generation() ) $ok = false;
                }
                $registry = self::lock_state(); $latest = self::select( $registry, $batch );
                if ( is_wp_error( $latest ) || $latest !== $state ) $ok = false;
                $needed = $ok ? self::remaining( $current, true ) : [];
                if ( is_wp_error( $needed ) || $needed ) $ok = false;
            }
            if ( ! $ok || ! self::change_locked( $registry, $batch, null ) || $wpdb->query( 'COMMIT' ) === false ) {
                $wpdb->query( 'ROLLBACK' );
                return new WP_Error( 'gml_manual_incomplete', 'Protection kept: current inventory or protected live/queued translations are incomplete or changed. Review the missing-language list. Nothing was resumed or retried.' );
            }
            wp_cache_delete( self::OPTION, 'options' ); wp_cache_delete( 'notoptions', 'options' );
            return true;
        } finally { GML_Atomic_Option_Lock::release( GML_Queue_Processor::LOCK_OPTION, $lease ); }
    }
}
