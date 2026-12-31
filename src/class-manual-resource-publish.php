<?php
/** Resource-level first-publication scope within the existing manual guard. */
if ( ! defined( 'ABSPATH' ) ) exit;

final class GML_Manual_Resource_Publish {
    private static $registered = false;
    private static $source_lease = '';
    private static $request_entries = [];
    private static $request_hashes = [];
    private static $request_fault = false;

    public static function register_hooks() {
        if ( self::$registered ) return;
        self::$registered = true;
        add_action( 'wp', [ __CLASS__, 'capture_request' ], 1 );
        add_filter( 'wp_insert_post_data', [ __CLASS__, 'post_data' ], 99, 4 );
        foreach ( [ 'add_post_metadata', 'update_post_metadata', 'delete_post_metadata' ] as $hook ) add_filter( $hook, [ __CLASS__, 'post_meta' ], 1, 5 );
        add_action( 'transition_post_status', [ __CLASS__, 'post_transition' ], 1, 3 );
        foreach ( [ 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ] as $hook ) add_action( $hook, [ __CLASS__, 'post_meta_changed' ], 41, 4 );
        add_action( 'add_term_relationship', [ __CLASS__, 'relationship_before' ], 1, 3 );
        add_action( 'delete_term_relationships', [ __CLASS__, 'relationship_before' ], 1, 3 );
        add_action( 'set_object_terms', [ __CLASS__, 'relationship_after' ], 41, 6 );
        add_filter( 'pre_insert_term', [ __CLASS__, 'insert_term' ], 99, 3 );
        add_action( 'created_term', [ __CLASS__, 'created_term' ], 1, 4 );
        add_filter( 'wp_update_term_data', [ __CLASS__, 'term_data' ], 99, 4 );
        foreach ( [ 'add_term_metadata', 'update_term_metadata', 'delete_term_metadata' ] as $hook ) add_filter( $hook, [ __CLASS__, 'term_meta' ], 1, 5 );
    }
    private static function error( $code, $message ) { return new WP_Error( 'gml_resource_guard_' . $code, $message ); }
    private static function hashes_valid( $hashes ) {
        if ( ! is_array( $hashes ) || count( $hashes ) > GML_Manual_Publish::MAX_HASHES ) return false;
        foreach ( $hashes as $h ) if ( ! is_string( $h ) || ! preg_match( '/^[a-f0-9]{32}$/D', $h ) ) return false;
        return true;
    }
    public static function validate( array $s ) {
        if ( ( $s['mode'] ?? '' ) !== 'resources' || ! is_string( $s['id'] ?? null ) || $s['id'] === '' || ! self::hashes_valid( $s['hashes'] ?? null ) || ! GML_Manual_Holds::valid( $s )
            || ! is_array( $s['entries'] ?? null ) || ! $s['entries'] || count( $s['entries'] ) > GML_Manual_Publish::MAX_RESOURCES
            || ( isset( $s['scope_fault'] ) && $s['scope_fault'] !== 'identity_limit' )
            || ! is_string( $s['source_lang'] ?? null ) || ! is_array( $s['languages'] ?? null ) || ! $s['languages'] || count( $s['languages'] ) > 12 ) return self::error( 'state', 'Invalid resource protection. Protection was not removed.' );
        foreach ( $s['languages'] as $l ) if ( ! is_string( $l ) || $l === '' || GML_Language_Utils::normalize_code( $l ) !== $l ) return self::error( 'state', 'Invalid protected language.' );
        foreach ( $s['entries'] as $e ) {
            if ( ! is_array( $e ) || ! in_array( $e['kind'] ?? '', [ 'post', 'term' ], true ) || ! is_int( $e['id'] ?? null ) || ! self::hashes_valid( $e['baseline'] ?? null )
                || ! in_array( $e['scope'] ?? '', [ 'full_page', 'new_assets' ], true ) || ! is_bool( $e['started'] ?? null ) ) return self::error( 'state', 'Invalid protected resource entry.' );
            if ( $e['kind'] === 'post' && ( $e['id'] < 1 || ! is_string( $e['post_type'] ?? null ) || sanitize_key( $e['post_type'] ) !== $e['post_type'] ) ) return self::error( 'state', 'Invalid protected post.' );
            if ( $e['kind'] === 'term' ) foreach ( [ 'taxonomy', 'slug', 'name', 'description' ] as $k ) if ( ! is_string( $e[$k] ?? null ) || strlen( $e[$k] ) > GML_Manual_Publish::MAX_TEXT_BYTES ) return self::error( 'state', 'Invalid planned category.' );
            if ( $e['kind'] === 'term' && ( $e['id'] < 0 || sanitize_key( $e['taxonomy'] ) !== $e['taxonomy'] || $e['slug'] === '' || sanitize_title( $e['slug'] ) !== $e['slug'] || $e['name'] === '' ) ) return self::error( 'state', 'Invalid planned category identity.' );
        }
        return $s;
    }
    private static function config( $locking = false ) {
        global $wpdb;
        $rows = $wpdb->get_results( $wpdb->prepare( "SELECT option_name,option_value FROM {$wpdb->options} WHERE option_name IN (%s,%s,%s) ORDER BY option_name" . ( $locking ? ' FOR UPDATE' : '' ), 'gml_source_lang', 'gml_languages', GML_Resource_Manifest_Manager::GLOBAL_OPTION ), ARRAY_A );
        if ( $wpdb->last_error !== '' ) return self::error( 'read', 'Language configuration could not be read.' );
        $v = []; foreach ( $rows as $r ) $v[$r['option_name']] = maybe_unserialize( $r['option_value'] );
        $langs = []; foreach ( (array) ( $v['gml_languages'] ?? [] ) as $l ) if ( ! GML_Language_Utils::is_external_language( $l ) && ! empty( $l['code'] ) && ( ! isset( $l['enabled'] ) || $l['enabled'] ) ) $langs[] = GML_Language_Utils::normalize_code( $l['code'] );
        $langs = array_values( array_unique( array_filter( $langs ) ) ); $source = GML_Language_Utils::normalize_code( $v['gml_source_lang'] ?? 'en' );
        if ( ! $source || ! $langs || count( $langs ) > 12 ) return self::error( 'languages', 'Configure 1–12 local target languages.' );
        return [ 'rows' => $rows, 'source' => $source, 'languages' => $langs, 'generation' => max( 1, (int) ( $v[GML_Resource_Manifest_Manager::GLOBAL_OPTION] ?? 1 ) ) ];
    }
    private static function post_row( $id, $locking = false ) {
        global $wpdb;
        $r = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->posts} WHERE ID=%d" . ( $locking ? ' FOR UPDATE' : '' ), $id ), ARRAY_A );
        return $wpdb->last_error !== '' ? self::error( 'read', 'The selected source could not be read.' ) : $r;
    }
    private static function metadata( $id, $locking = false, $term = false ) {
        global $wpdb;
        $table = $term ? $wpdb->termmeta : $wpdb->postmeta; $column = $term ? 'term_id' : 'post_id';
        $r = $wpdb->get_results( $wpdb->prepare( "SELECT meta_id,meta_key,meta_value FROM $table WHERE $column=%d AND (meta_key REGEXP '^(?:_seopress_|_yoast_wpseo_|rank_math_|_gml_seo_)' OR meta_key IN ('_thumbnail_id','_wp_attachment_image_alt')) ORDER BY meta_id" . ( $locking ? ' FOR UPDATE' : '' ), $id ), ARRAY_A );
        return $wpdb->last_error !== '' ? self::error( 'read', 'Source metadata could not be read.' ) : $r;
    }
    private static function term_row( array $e, $locking = false ) {
        global $wpdb;
        $where = $e['id'] ? $wpdb->prepare( 't.term_id=%d AND tt.taxonomy=%s', $e['id'], $e['taxonomy'] ) : $wpdb->prepare( 't.slug=%s AND tt.taxonomy=%s', $e['slug'], $e['taxonomy'] );
        $r = $wpdb->get_row( "SELECT t.term_id,t.name,t.slug,tt.term_taxonomy_id,tt.taxonomy,tt.description,tt.parent,tt.count FROM {$wpdb->terms} t JOIN {$wpdb->term_taxonomy} tt ON tt.term_id=t.term_id WHERE $where" . ( $locking ? ' FOR UPDATE' : '' ), ARRAY_A );
        return $wpdb->last_error !== '' ? self::error( 'read', 'The planned category could not be read.' ) : $r;
    }
    private static function nodes_for_post( array $post, array $meta ) {
        $nodes = GML_Translation_Content_Crawler::protection_nodes( new WP_Post( (object) $post ) );
        $html = '';
        foreach ( $meta as $r ) if ( preg_match( '/^(?:_seopress_|_yoast_wpseo_|rank_math_|_gml_seo_)/', $r['meta_key'] ) ) {
            $value = maybe_unserialize( $r['meta_value'] ); if ( is_scalar( $value ) ) $html .= '<p>' . esc_html( (string) $value ) . '</p>';
        }
        foreach ( $meta as $r ) if ( $r['meta_key'] === '_thumbnail_id' ) { $image = self::attachment_html( (int) $r['meta_value'] ); if ( is_wp_error( $image ) ) return $image; $html .= $image; }
        if ( $html !== '' ) $nodes = array_merge( $nodes, ( new GML_HTML_Parser() )->parse( '<html><body>' . $html . '</body></html>' )['nodes'] );
        return $nodes;
    }
    private static function attachment_html( $id ) {
        global $wpdb;
        $text = $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id=%d AND meta_key='_wp_attachment_image_alt' LIMIT 1", $id ) );
        if ( $wpdb->last_error !== '' ) return self::error( 'read', 'The selected image source could not be read.' );
        return '<img src="/" alt="' . esc_attr( (string) $text ) . '">';
    }
    private static function text_nodes( $name, $description ) { return ( new GML_HTML_Parser() )->parse( '<html><body><h1>' . esc_html( $name ) . '</h1><div>' . $description . '</div></body></html>' )['nodes']; }
    private static function node_hashes( array $nodes ) { return array_values( array_unique( array_column( $nodes, 'hash' ) ) ); }
    private static function invalid_post( $r, $type ) {
        $t = get_post_type_object( $type );
        if ( ! $r || ! $t || ! $t->public || $r['post_type'] !== $type ) return true;
        if ( $type === 'product' ) return ! class_exists( 'WooCommerce', false ) || $r['post_status'] !== 'publish';
        return ! in_array( $type, [ 'post', 'page' ], true ) || in_array( $r['post_status'], [ 'trash', 'inherit', 'auto-draft' ], true );
    }

    private static function storage_ready( array $extra = [] ) {
        global $wpdb;
        $tables = [ $wpdb->posts, $wpdb->postmeta, $wpdb->terms, $wpdb->term_taxonomy, $wpdb->termmeta, $wpdb->options ];
        $tables = array_merge( $tables, $extra );
        $rows = $wpdb->get_results( $wpdb->prepare( 'SELECT TABLE_NAME,ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=%s AND TABLE_NAME IN (' . implode( ',', array_fill( 0, count( $tables ), '%s' ) ) . ')', array_merge( [ DB_NAME ], $tables ) ), OBJECT_K );
        if ( $wpdb->last_error !== '' ) return false;
        foreach ( $tables as $table ) if ( strtoupper( (string) ( $rows[$table]->ENGINE ?? '' ) ) !== 'INNODB' ) return false;
        return true;
    }

    public static function preview( array $keys, array $plans = [] ) {
        if ( ! current_user_can( 'manage_options' ) ) return self::error( 'forbidden', 'Permission denied.' );
        if ( ! $keys && ! $plans || count( $keys ) + count( $plans ) > GML_Manual_Publish::MAX_RESOURCES ) return self::error( 'input', 'Select 1–10 saved draft/published resources or planned categories.' );
        $entries = []; $seen = [];
        foreach ( $keys as $key ) {
            if ( ! is_string( $key ) || ! preg_match( '/^post:([a-z0-9_-]+):([1-9][0-9]*)$/D', $key, $m ) || isset( $seen[$key] ) ) return self::error( 'input', 'Use unique real post resource keys.' );
            $r = self::post_row( (int) $m[2] ); if ( is_wp_error( $r ) ) return $r;
            if ( self::invalid_post( $r, $m[1] ) || ! current_user_can( 'edit_post', (int) $m[2] ) ) return self::error( 'post', 'A selected draft/published post is unavailable or cannot be edited.' );
            $seen[$key] = true; $baseline = [];
            if ( $r['post_status'] === 'publish' ) {
                $resource = GML_Resource_Identity::for_post( new WP_Post( (object) $r ) ); $manifest = GML_Resource_Manifest_Store::get_by_key( $key );
                if ( ! $resource || ! $manifest || $manifest->discovery_state !== 'complete' || (int) $manifest->global_generation !== GML_Resource_Manifest_Manager::global_generation() || $manifest->source_revision !== $resource->get_source_revision() ) return self::error( 'stale', 'Refresh the published resource current inventory first.' );
                global $wpdb; $baseline = $wpdb->get_col( $wpdb->prepare( 'SELECT source_hash FROM ' . GML_Resource_Manifest_Store::relation_table() . ' WHERE resource_id=%d AND manifest_generation=%d ORDER BY source_hash LIMIT 1001', $manifest->id, $manifest->manifest_generation ) );
                if ( $wpdb->last_error !== '' || ! self::hashes_valid( $baseline ) ) return self::error( 'read', 'The published baseline could not be read within the source limit.' );
            }
            if ( $r['post_status'] === 'publish' ) { $meta = self::metadata( (int) $m[2] ); if ( is_wp_error( $meta ) ) return $meta; $nodes = self::nodes_for_post( $r, $meta ); if ( is_wp_error( $nodes ) ) return $nodes; $baseline = array_values( array_unique( array_merge( $baseline, self::node_hashes( $nodes ) ) ) ); if ( ! self::hashes_valid( $baseline ) ) return self::error( 'limit', 'Published baseline exceeds the source limit.' ); }
            $entries[] = [ 'kind' => 'post', 'id' => (int) $m[2], 'post_type' => $m[1], 'scope' => $r['post_status'] === 'publish' ? 'new_assets' : 'full_page', 'baseline' => $baseline, 'started' => in_array( $r['post_status'], [ 'publish', 'future' ], true ) ];
        }
        foreach ( $plans as $p ) {
            if ( ! is_array( $p ) ) return self::error( 'input', 'Use a category plan with taxonomy, slug, name and description.' );
            foreach ( [ 'taxonomy', 'slug', 'name', 'description' ] as $k ) if ( ! is_string( $p[$k] ?? null ) || strlen( $p[$k] ) > GML_Manual_Publish::MAX_TEXT_BYTES ) return self::error( 'input', 'Category plan values must be bounded text.' );
            $tax = get_taxonomy( $p['taxonomy'] );
            if ( ! $tax || ! $tax->public || ! $tax->hierarchical || ! current_user_can( $tax->cap->manage_terms ) || $p['slug'] === '' || sanitize_title( $p['slug'] ) !== $p['slug'] || trim( $p['name'] ) === '' || sanitize_text_field( $p['name'] ) !== $p['name'] || wp_kses_post( $p['description'] ) !== $p['description'] ) return self::error( 'term', 'Select a public category taxonomy, a normalized slug and a plain name you can manage.' );
            $e = array_merge( $p, [ 'kind' => 'term', 'id' => 0, 'scope' => 'full_page', 'baseline' => [], 'started' => false ] ); $row = self::term_row( $e );
            if ( is_wp_error( $row ) ) return $row;
            if ( $row || isset( $seen['term:' . $p['taxonomy'] . ':' . $p['slug']] ) ) return self::error( 'term_exists', 'The planned taxonomy/slug already exists or is repeated; no existing term was adopted.' );
            $seen['term:' . $p['taxonomy'] . ':' . $p['slug']] = true; $entries[] = $e;
        }
        $state = [ 'version' => 2, 'mode' => 'resources', 'id' => '', 'entries' => $entries, 'hashes' => [] ];
        $allowed = GML_Manual_Publish::can_add( GML_Manual_Publish::state(), $state );
        if ( is_wp_error( $allowed ) ) return $allowed;
        return self::snapshot( $state, false, true );
    }
    public static function review( array $s ) { return self::snapshot( $s ); }
    public static function handoff_storage_ready() {
        global $wpdb;
        return self::storage_ready( [ $wpdb->prefix . 'gml_index', $wpdb->prefix . 'gml_queue', GML_Resource_Manifest_Store::readiness_table(),
            GML_Resource_Manifest_Store::manifest_table(), GML_Resource_Manifest_Store::relation_table() ] );
    }
    public static function handoff_snapshot( array $s, $locking ) {
        return self::snapshot( $s, $locking, false, 0, true );
    }
    private static function snapshot( array $s, $locking = false, $initial = false, $inspection_page = 0, $handoff = false ) {
        global $wpdb;
        $config = self::config( $locking ); if ( is_wp_error( $config ) ) return $config;
        if ( ! $initial && ( $s['source_lang'] !== $config['source'] || $s['languages'] !== $config['languages'] ) ) return self::error( 'configuration', 'Language configuration changed. Protection remains active; restore the reviewed configuration.' );
        $s['source_lang'] = $config['source']; $s['languages'] = $config['languages']; $resources = []; $seeds = [];
        foreach ( $s['entries'] as $e ) {
            if ( $e['kind'] === 'post' && ! current_user_can( 'edit_post', $e['id'] ) ) return self::error( 'forbidden', 'A selected source cannot be reviewed by this account.' );
            if ( $e['kind'] === 'term' ) { $tax = get_taxonomy( $e['taxonomy'] ); if ( ! $tax || ! current_user_can( $tax->cap->manage_terms ) ) return self::error( 'forbidden', 'The planned taxonomy cannot be reviewed by this account.' ); }
            $row = $e['kind'] === 'post' ? self::post_row( $e['id'], $locking ) : self::term_row( $e, $locking ); if ( is_wp_error( $row ) ) return $row;
            if ( $e['kind'] === 'post' && ( $row ? ( $row['post_type'] !== $e['post_type'] || ( self::invalid_post( $row, $e['post_type'] ) && ( $initial || $e['started'] ) ) ) : ( $initial || $e['started'] ) ) ) return self::error( 'post', 'A protected source is unavailable. Protection was kept.' );
            if ( $e['kind'] === 'term' && $row && ! $e['started'] ) return self::error( 'term_conflict', 'A category appeared outside the reviewed creation flow. Protection was kept.' );
            $object = $row ? (int) ( $e['kind'] === 'post' ? $row['ID'] : $row['term_id'] ) : 0;
            $meta = $row ? self::metadata( $object, $locking, $e['kind'] === 'term' ) : []; if ( is_wp_error( $meta ) ) return $meta;
            $nodes = $e['kind'] === 'post' ? ( $row ? self::nodes_for_post( $row, $meta ) : [] ) : self::text_nodes( $row['name'] ?? $e['name'], $row['description'] ?? $e['description'] );
            if ( is_wp_error( $nodes ) ) return $nodes;
            foreach ( $nodes as $n ) if ( ! in_array( $n['hash'], $e['baseline'], true ) ) $seeds[$n['hash']] = [ 'hash' => $n['hash'], 'text' => $n['text'], 'context_type' => $n['context_type'] ];
            $resource = $e['kind'] === 'post' ? ( $row ? GML_Resource_Identity::for_post( new WP_Post( (object) $row ) ) : null ) : ( $row ? GML_Resource_Identity::for_term( $object, $e['taxonomy'] ) : null );
            $m = $resource ? GML_Resource_Manifest_Store::get_by_key( $resource->get_key() ) : null;
            if ( $wpdb->last_error !== '' ) return self::error( 'read', 'Current inventory could not be read.' );
            if ( $locking && $m ) { $m = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . GML_Resource_Manifest_Store::manifest_table() . ' WHERE id=%d FOR UPDATE', $m->id ) ); if ( $wpdb->last_error !== '' ) return self::error( 'read', 'Current inventory could not be locked.' ); }
            $ready = $resource && $m && $m->discovery_state === 'complete' && (int) $m->global_generation === $config['generation'] && hash_equals( $m->source_revision, $resource->get_source_revision() );
            if ( $initial && $e['scope'] === 'new_assets' && ( ! $ready || $row['post_status'] !== 'publish' ) ) return self::error( 'stale', 'A published baseline changed. Review the current inventory.' );
            $resources[] = [ 'entry' => $e, 'row' => $row, 'metadata' => $meta, 'key' => $resource ? $resource->get_key() : '', 'manifest' => $m ? (array) $m : null, 'inventory_current' => (bool) $ready, 'unpublished_unused' => ! $e['started'] && ! $resource ];
        }
        if ( $initial ) { $s['hashes'] = array_keys( $seeds ); sort( $s['hashes'] ); }
        if ( ! self::hashes_valid( $s['hashes'] ) || count( $seeds ) > GML_Manual_Publish::MAX_HASHES ) return self::error( 'limit', 'Source identity limit reached. Protection was kept.' );
        // Match the worker's dynamic membership fence as well as the retained
        // identities. A legacy or racing manifest can contain an unrecorded key.
        // Never narrow the guard to today's languages or to the visible refs.
        $members = [];
        if ( ! $initial ) {
            $where = self::membership_sql( $s, 'm', 's' );
            $manifest = GML_Resource_Manifest_Store::manifest_table();
            $relation = GML_Resource_Manifest_Store::relation_table();
            $limit = GML_Manual_Publish::MAX_HASHES + 1;
            $members = $wpdb->get_col(
                "SELECT DISTINCT s.source_hash FROM $manifest m STRAIGHT_JOIN $relation s
                 ON s.resource_id=m.id AND s.manifest_generation=m.manifest_generation
                 WHERE ($where) ORDER BY s.source_hash LIMIT $limit" . ( $locking ? ' FOR UPDATE' : '' )
            );
            if ( $wpdb->last_error !== '' || ! self::hashes_valid( $members ) ) return self::error( 'read', 'Protected inventory membership could not be confirmed within its limit.' );
        }
        $hashes = array_values( array_unique( array_merge( $s['hashes'], $members ) ) );
        if ( ! self::hashes_valid( $hashes ) ) return self::error( 'limit', 'Combined protection exceeds the source limit. Protection was kept.' );
        $tm = []; $queue = []; $live = [];
        if ( $hashes ) {
            $slots = implode( ',', array_fill( 0, count( $hashes ), '%s' ) ); $lock = $locking ? ' FOR UPDATE' : '';
            $tm = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}gml_index WHERE source_hash IN ($slots) ORDER BY id LIMIT 12001$lock", $hashes ), ARRAY_A );
            if ( $wpdb->last_error !== '' ) return self::error( 'read', 'Stored translations could not be read.' );
            $queue = $wpdb->get_results( $wpdb->prepare( "SELECT id,source_hash,source_lang,target_lang,status,attempts,priority FROM {$wpdb->prefix}gml_queue WHERE source_hash IN ($slots) AND status IN ('pending','processing','failed') ORDER BY id LIMIT 12001$lock", $hashes ), ARRAY_A );
            if ( $wpdb->last_error !== '' || count( $tm ) > 12000 || count( $queue ) > 12000 ) return self::error( 'read', 'Protected work could not be read within its limit.' );
            $m = GML_Resource_Manifest_Store::manifest_table(); $rel = GML_Resource_Manifest_Store::relation_table();
            $valid_now = []; foreach ( $tm as $r ) if ( in_array( $r['status'], [ 'auto', 'manual' ], true ) && trim( $r['translated_text'] ) !== '' ) $valid_now[$r['source_hash'].'|'.$r['source_lang'].'|'.$r['target_lang']] = true;
            $unresolved = []; foreach ( $hashes as $h ) foreach ( $s['languages'] as $l ) if ( ! isset( $valid_now[$h.'|'.$s['source_lang'].'|'.$l] ) ) { $unresolved[] = $h; break; }
            if ( $unresolved && $locking && ! $initial ) {
                // Only missing identities need a current live/gap fence at Finish.
                foreach ( $unresolved as $h ) {
                    $exists = $wpdb->get_var( $wpdb->prepare( "SELECT s.resource_id FROM $rel s FORCE INDEX (source_hash) STRAIGHT_JOIN $m m ON m.id=s.resource_id AND m.manifest_generation=s.manifest_generation WHERE s.source_hash=%s AND m.discovery_state NOT IN ('excluded','permanent_redirect') LIMIT 1 FOR UPDATE", $h ) );
                    if ( $wpdb->last_error !== '' ) return self::error( 'read', 'Live source references could not be read.' );
                    if ( $exists !== null ) { $live[] = $h; if ( ! $handoff ) break; }
                }
            } elseif ( $unresolved ) {
                $slots = implode( ',', array_fill( 0, count( $unresolved ), '%s' ) );
                $live = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT s.source_hash FROM $rel s FORCE INDEX (source_hash) STRAIGHT_JOIN $m m ON m.id=s.resource_id AND m.manifest_generation=s.manifest_generation WHERE s.source_hash IN ($slots) AND m.discovery_state NOT IN ('excluded','permanent_redirect')", $unresolved ) );
                if ( $wpdb->last_error !== '' ) return self::error( 'read', 'Live source references could not be read.' );
            }
        }
        $valid = []; foreach ( $tm as $r ) if ( in_array( $r['status'], [ 'auto', 'manual' ], true ) && trim( $r['translated_text'] ) !== '' ) $valid[$r['source_hash'] . '|' . $r['source_lang'] . '|' . $r['target_lang']] = true;
        $needed = [];
        foreach ( $live as $h ) foreach ( $s['languages'] as $l ) if ( ! isset( $valid[$h . '|' . $s['source_lang'] . '|' . $l] ) ) $needed[$h . '|' . $s['source_lang'] . '|' . $l] = [ 'source_hash' => $h, 'source_lang' => $s['source_lang'], 'target_lang' => $l, 'origin' => 'live' ];
        if ( $inspection_page ) $live_keys = $needed; // Preserve dual origins before queued tuples replace their live entry.
        foreach ( $queue as $r ) { $k = $r['source_hash'] . '|' . $r['source_lang'] . '|' . $r['target_lang']; if ( ! isset( $valid[$k] ) ) $needed[$k] = [ 'source_hash' => $r['source_hash'], 'source_lang' => $r['source_lang'], 'target_lang' => $r['target_lang'], 'origin' => 'queued' ]; }
        ksort( $needed );
        $v = [ 'state' => $s, 'members' => $members, 'resources' => $resources, 'configuration' => $config['rows'], 'sources' => array_values( $seeds ), 'tm' => $tm, 'queue' => $queue, 'remaining' => array_values( $needed ), 'unregistered_sources' => array_values( array_diff( array_keys( $seeds ), $s['hashes'] ) ) ];
        if ( $inspection_page ) return self::remaining_page( $v, $live_keys, $inspection_page );
        $v['token'] = self::token( $v ); return $v;
    }
    private static function token( array $v ) { unset( $v['token'], $v['remaining'] ); return hash( 'sha256', wp_json_encode( $v ) ); }

    /**
     * Read a page of resource gaps under one non-locking database snapshot.
     * Never run inside a caller's transaction or return the guard, CAS or saved translations.
     */
    public static function inspect_remaining( $page = 1, $batch = '' ) {
        global $wpdb;
        if ( ! current_user_can( 'manage_options' ) ) return self::error( 'forbidden', 'Permission denied.' );
        if ( ! is_int( $page ) || $page < 1 || $page > 1200 ) return self::error( 'page', 'Invalid page.' );
        $error = self::error( 'read', 'Cannot confirm a consistent read. No diagnostic result is available.' );
        $previous = $wpdb->suppress_errors();
        try {
            $connection = $wpdb->get_var( 'SELECT CONNECTION_ID() WHERE @@in_transaction=0 AND @@autocommit=1' );
            $tables = [ $wpdb->prefix . 'gml_index', $wpdb->prefix . 'gml_queue', GML_Resource_Manifest_Store::manifest_table(), GML_Resource_Manifest_Store::relation_table() ];
            if ( ! $connection || ! self::storage_ready( $tables )
                || false === $wpdb->query( 'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ' )
                || false === $wpdb->query( 'START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY' ) ) return $error;
            try {
                $state = GML_Manual_Publish::select( GML_Manual_Publish::state(), $batch );
                if ( is_wp_error( $state ) ) return $error;
                if ( ( $state['version'] ?? 0 ) !== 2 ) return self::error( 'missing', 'No active resource protection.' );
                $data = self::snapshot( $state, false, false, $page );
                if ( $wpdb->get_var( 'SELECT CONNECTION_ID() WHERE @@in_transaction=1' ) !== $connection ) return $error;
            } finally {
                $ended = $wpdb->query( 'ROLLBACK' );
            }
            return $ended === false ? $error : $data;
        } finally {
            $wpdb->suppress_errors( $previous );
        }
    }

    private static function gap_key( array $r ) {
        return $r['source_hash'] . '|' . $r['source_lang'] . '|' . $r['target_lang'];
    }

    // A hash match verifies identity, not suitability for display. Do not emit
    // form data, URLs, credentials, explicit identifiers or unbounded text.
    private static function source_preview( $hash, $text, $from ) {
        if ( ! is_string( $text ) || trim( $text ) === '' || md5( $text ) !== $hash ) return null;
        $hidden = [ 'state' => 'withheld', 'from' => $from, 'text' => '' ];
        if ( strlen( $text ) > 8192 || wp_check_invalid_utf8( $text ) !== $text ) return $hidden;
        $plain = rawurldecode( html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
        if ( preg_match( '~[<>{}@=]|://|www\.|\b(?:bearer|api[ _-]?key|nonce|token|cookie|authorization|password|secret|customer|billing|shipping|order|session|address|phone|email)\b|(?:\d[ .()+-]*){7}|[a-z0-9_/-]{28,}|[\x00-\x08\x0b-\x1f]~iu', $plain ) !== 0
            || GML_AI_HTTP_Transport::redact( $plain, 16384, true ) !== $plain ) return $hidden;
        if ( ! preg_match( '/^.{0,240}/us', $text, $match ) ) return $hidden;
        $preview = $match[0];
        return [ 'state' => $preview === $text ? 'complete' : 'truncated', 'from' => $from, 'text' => $preview ];
    }

    /** Project only tuples already selected by snapshot(). The extra reads never add or remove a gap. */
    private static function remaining_page( array $v, array $live_keys, $page ) {
        global $wpdb;
        $error = self::error( 'read', 'Remaining evidence could not be read consistently.' );
        $total = count( $v['remaining'] );
        $pages = max( 1, (int) ceil( $total / 20 ) );
        if ( $page > $pages ) return self::error( 'page', 'Page unavailable. Reopen the current list.' );
        $items = $hashes = $clauses = $params = $sources = $blocking = [];
        foreach ( array_slice( $v['remaining'], ( $page - 1 ) * 20, 20 ) as $r ) {
            $k = self::gap_key( $r );
            $h = $r['source_hash'];
            foreach ( [ $r['source_lang'], $r['target_lang'] ] as $code ) if ( ! preg_match( '/^[a-zA-Z0-9_-]{1,10}$/D', $code ) ) return $error;
            $items[$k] = [
                'origins' => isset( $live_keys[$k] ) && $r['origin'] === 'queued' ? [ 'live', 'queued' ] : [ $r['origin'] ],
                'batch_member' => in_array( $h, $v['members'], true ),
                'registered' => in_array( $h, $v['state']['hashes'], true ),
                'target_current' => in_array( $r['target_lang'], $v['state']['languages'], true ),
                'source_current' => $r['source_lang'] === $v['state']['source_lang'],
                'tm' => [], 'queue' => [],
            ];
            $hashes[$h] = true;
            $clauses[] = '(source_hash=%s AND source_lang=%s AND target_lang=%s)';
            array_push( $params, $h, $r['source_lang'], $r['target_lang'] );
        }
        foreach ( $v['sources'] as $r ) {
            $h = $r['hash'];
            if ( isset( $hashes[$h] ) ) $sources[$h] = self::source_preview( $h, $r['text'], 'protected source' );
        }
        foreach ( $v['tm'] as $r ) {
            $k = self::gap_key( $r ); $h = $r['source_hash'];
            if ( ! isset( $items[$k] ) ) continue;
            $items[$k]['tm'][] = [ 'id' => (int) $r['id'], 'status' => $r['status'], 'nonempty' => trim( $r['translated_text'] ) !== '' ];
            $sources[$h] = $sources[$h] ?? self::source_preview( $h, $r['source_text'], 'TM' );
        }
        foreach ( $v['queue'] as $r ) {
            if ( isset( $items[self::gap_key( $r )] ) ) $blocking[$r['id']] = $r;
        }
        if ( $clauses ) {
            // Include completed history as context only. Match every blocking ID from the guard.
            $rows = $wpdb->get_results( $wpdb->prepare(
                "SELECT id,source_hash,source_lang,target_lang,status,attempts,priority,context_type,source_text
                 FROM {$wpdb->prefix}gml_queue WHERE " . implode( ' OR ', $clauses ) . ' ORDER BY id LIMIT 401', $params
            ), ARRAY_A );
            if ( $wpdb->last_error !== '' ) return $error;
            if ( count( $rows ) > 400 ) return self::error( 'limit', 'More than 400 queue rows on this page. No partial result is shown.' );
            foreach ( $rows as $r ) {
                $k = self::gap_key( $r ); $h = $r['source_hash'];
                if ( ! isset( $items[$k] ) ) continue;
                $b = $blocking[$r['id']] ?? null;
                if ( $b && array_intersect_key( $r, $b ) !== $b ) return $error;
                if ( ! $b && in_array( $r['status'], [ 'pending', 'processing', 'failed' ], true ) ) return $error;
                unset( $blocking[$r['id']] );
                $items[$k]['queue'][] = [
                    'id' => (int) $r['id'], 'status' => $r['status'], 'context' => $r['context_type'],
                    'priority' => $r['priority'], 'attempts' => $r['attempts'], 'blocking' => (bool) $b,
                ];
                $sources[$h] = $sources[$h] ?? self::source_preview( $h, $r['source_text'], 'queue' );
            }
            if ( $blocking ) return $error;
        }
        $rel = GML_Resource_Manifest_Store::relation_table();
        $m = GML_Resource_Manifest_Store::manifest_table();
        $text = GML_Resource_Manifest_Store::source_metadata_ready() ? 'IF(OCTET_LENGTH(s.source_text)<=8192,s.source_text,NULL)' : 'NULL';
        $shared = [];
        foreach ( $hashes as $h => $_ ) {
            $refs = $wpdb->get_results( $wpdb->prepare(
                "SELECT m.id,m.resource_key,m.discovery_state,m.manifest_generation,s.context_type,$text AS source_text
                 FROM $rel s FORCE INDEX (source_hash) STRAIGHT_JOIN $m m ON m.id=s.resource_id AND m.manifest_generation=s.manifest_generation
                 WHERE s.source_hash=%s AND m.discovery_state NOT IN ('excluded','permanent_redirect') ORDER BY s.id LIMIT 21", $h
            ), ARRAY_A );
            if ( $wpdb->last_error !== '' ) return $error;
            $shared[$h] = [ 'truncated' => count( $refs ) > 20, 'refs' => [] ];
            foreach ( array_slice( $refs, 0, 20 ) as $ref ) {
                $sources[$h] = $sources[$h] ?? self::source_preview( $h, $ref['source_text'], 'manifest' );
                unset( $ref['source_text'] );
                $shared[$h]['refs'][] = $ref;
            }
            $shared[$h]['source'] = $sources[$h] ?? [ 'state' => 'unavailable', 'from' => '', 'text' => '' ];
        }
        return [
            'page' => $page, 'pages' => $pages, 'total' => $total, 'counts' => array_count_values( array_column( $v['remaining'], 'target_lang' ) ),
            'languages' => $v['state']['languages'], 'source_lang' => $v['state']['source_lang'], 'items' => $items, 'shared' => $shared,
        ];
    }

    public static function prepare( array $keys, array $plans, $expected ) {
        $preview = self::preview( $keys, $plans ); if ( is_wp_error( $preview ) ) return $preview;
        if ( ! is_string( $expected ) || ! hash_equals( $preview['token'], $expected ) ) return self::error( 'conflict', 'Resource source or plan changed. Preview again.' );
        return GML_Manual_Publish::resource_boundary( static function( $lease ) use ( $preview, $expected ) {
            global $wpdb;
            if ( ! self::storage_ready() || ! GML_Resource_Approval::transaction_health( true )['ready'] || (int) $wpdb->get_var( 'SELECT @@in_transaction' ) !== 0 || $wpdb->query( 'START TRANSACTION' ) === false ) return self::error( 'storage', 'Transactional storage is required.' );
            if ( ! GML_Manual_Publish::resource_transaction_fence( $lease ) ) { $wpdb->query( 'ROLLBACK' ); return self::error( 'busy', 'The operation lost its lease. Protection was kept.' ); }
            $now = self::snapshot( $preview['state'], true, true ); $stored = GML_Manual_Publish::state( true );
            $ok = ! is_wp_error( $now ) && ! is_wp_error( $stored ) && hash_equals( $expected, $now['token'] );
            if ( $ok ) { $s = $now['state']; $s['id'] = wp_generate_uuid4(); $s['created_at'] = time(); $s['actor'] = get_current_user_id(); $ok = GML_Manual_Publish::change_locked( $stored, '', $s ); }
            if ( ! $ok || $wpdb->query( 'COMMIT' ) === false ) { $wpdb->query( 'ROLLBACK' ); return self::error( 'conflict', 'Source or protection changed. Nothing was prepared.' ); }
            self::clear_cache(); return [ 'protected' => true, 'batch' => $s['id'] ];
        } );
    }
    public static function finish( $expected, $batch = '' ) {
        if ( ! current_user_can( 'manage_options' ) ) return self::error( 'forbidden', 'Permission denied.' );
        $s = GML_Manual_Publish::select( GML_Manual_Publish::state(), $batch ); if ( ! is_array( $s ) || ( $s['version'] ?? 0 ) !== 2 ) return self::error( 'missing', 'Resource protection is unavailable.' );
        $review = self::review( $s ); if ( is_wp_error( $review ) || ! is_string( $expected ) || ! hash_equals( $review['token'], $expected ) ) return self::error( 'conflict', 'Review the current source and protection before finishing.' );
        return GML_Manual_Publish::resource_boundary( static function( $lease ) use ( $s, $expected ) {
            global $wpdb;
            if ( ! self::storage_ready() || ! GML_Resource_Approval::transaction_health( true )['ready'] || (int) $wpdb->get_var( 'SELECT @@in_transaction' ) !== 0 || $wpdb->query( 'START TRANSACTION' ) === false ) return self::error( 'storage', 'Transactional storage is required.' );
            if ( ! GML_Manual_Publish::resource_transaction_fence( $lease ) ) { $wpdb->query( 'ROLLBACK' ); return self::error( 'busy', 'The operation lost its lease. Protection was kept.' ); }
            $now = self::snapshot( $s, true ); $registry = GML_Manual_Publish::state( true );
            $current = GML_Manual_Publish::select( $registry, $s['id'] );
            $ok = ! is_wp_error( $now ) && $current === $s && hash_equals( $expected, $now['token'] ) && ! $now['remaining'] && ! $now['unregistered_sources'] && ! isset( $s['scope_fault'] );
            if ( $ok ) foreach ( $now['resources'] as $r ) if ( ! $r['unpublished_unused'] && ! $r['inventory_current'] ) $ok = false;
            if ( ! $ok || ! GML_Manual_Publish::change_locked( $registry, $s['id'], null ) || $wpdb->query( 'COMMIT' ) === false ) { $wpdb->query( 'ROLLBACK' ); return self::error( 'incomplete', 'Protection kept: current inventories, source confirmation or live/queued translations are incomplete. Nothing was resumed or retried.' ); }
            self::clear_cache(); return true;
        } );
    }
    private static function clear_cache() { wp_cache_delete( GML_Manual_Publish::OPTION, 'options' ); wp_cache_delete( 'notoptions', 'options' ); }
    public static function capture_request() { self::capture( GML_Resource_Identity::current_public() ); }
    /** A request begun under protection cannot enqueue stale HTML after Finish. */
    public static function capture( $subject ) {
        $all = self::active();
        if ( is_wp_error( $all ) ) { self::$request_fault = true; return; }
        foreach ( $all as $s ) self::capture_one( $subject, $s );
    }

    private static function capture_one( $subject, array $s ) {
        $r = $subject instanceof GML_Resource_Identity ? $subject : GML_Resource_Identity::resolve( $subject );
        self::$request_hashes = array_values( array_unique( array_merge( self::$request_hashes, $s['hashes'] ) ) );
        $limit = GML_Manual_Publish::MAX_HASHES * GML_Manual_Publish::MAX_BATCHES;
        if ( count( self::$request_hashes ) > $limit ) { self::$request_fault = true; self::$request_hashes = array_slice( self::$request_hashes, 0, $limit ); }
        $i = self::entry_index( $s, $r );
        if ( is_wp_error( $i ) ) { self::$request_fault = true; return; }
        if ( is_int( $i ) ) {
            if ( ! isset( self::$request_entries[$r->get_key()] ) && count( self::$request_entries ) >= GML_Manual_Publish::MAX_RESOURCES * GML_Manual_Publish::MAX_BATCHES ) self::$request_fault = true;
            elseif ( isset( self::$request_entries[$r->get_key()] ) ) {
                $old = self::$request_entries[$r->get_key()]['baseline'];
                self::$request_entries[$r->get_key()]['baseline'] = array_intersect( $old, $s['entries'][$i]['baseline'] );
            } else self::$request_entries[$r->get_key()] = $s['entries'][$i];
        }
    }
    public static function request_blocked( array $hashes, $subject = null ) {
        if ( self::$request_fault ) return $hashes;
        $blocked = array_intersect( $hashes, self::$request_hashes );
        $r = $subject instanceof GML_Resource_Identity ? $subject : ( $subject === null ? GML_Resource_Identity::current_public() : GML_Resource_Identity::resolve( $subject ) );
        if ( $r && isset( self::$request_entries[$r->get_key()] ) ) $blocked = array_merge( $blocked, array_diff( $hashes, self::$request_entries[$r->get_key()]['baseline'] ) );
        return array_values( array_unique( $blocked ) );
    }

    private static function entry_index( array $s, $resource ) {
        if ( ! $resource instanceof GML_Resource_Identity ) return null;
        foreach ( $s['entries'] as $i => $e ) {
            if ( $e['kind'] === 'post' && in_array( $resource->get_type(), [ 'post', 'role' ], true ) && $e['id'] === (int) $resource->get_object_id() ) return $i;
            if ( $e['kind'] === 'term' && $resource->get_type() === 'term' && $e['taxonomy'] === $resource->get_taxonomy() ) {
                if ( $e['id'] === (int) $resource->get_object_id() ) return $i;
                if ( ! $e['id'] ) { global $wpdb; $tx = (int) $wpdb->get_var( 'SELECT @@in_transaction' ); $r = self::term_row( $e, $tx !== 0 ); if ( is_wp_error( $r ) ) return $r; if ( $r && (int) $r['term_id'] === (int) $resource->get_object_id() ) return $i; }
            }
        }
        return null;
    }
    public static function blocked( array $s, array $hashes, $subject = null ) {
        global $wpdb;
        if ( isset( $s['scope_fault'] ) ) return $hashes;
        $resource = $subject instanceof GML_Resource_Identity ? $subject : ( $subject === null ? GML_Resource_Identity::current_public() : GML_Resource_Identity::resolve( $subject ) ); $i = self::entry_index( $s, $resource );
        if ( is_wp_error( $i ) ) return $hashes;
        $blocked = array_intersect( $hashes, $s['hashes'] );
        if ( $i !== null ) $blocked = array_merge( $blocked, array_diff( $hashes, $s['entries'][$i]['baseline'] ) );
        $remaining = array_values( array_diff( $hashes, $blocked ) );
        if ( $remaining ) {
            $where = self::membership_sql( $s, 'm', 's' ); $slots = implode( ',', array_fill( 0, count( $remaining ), '%s' ) );
            $rows = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT s.source_hash FROM ' . GML_Resource_Manifest_Store::relation_table() . ' s JOIN ' . GML_Resource_Manifest_Store::manifest_table() . " m ON m.id=s.resource_id AND m.manifest_generation=s.manifest_generation WHERE s.source_hash IN ($slots) AND ($where)", $remaining ) );
            if ( $wpdb->last_error !== '' ) return $hashes; $blocked = array_merge( $blocked, $rows );
        }
        return array_values( array_unique( $blocked ) );
    }
    private static function membership_sql( array $s, $m, $r ) {
        global $wpdb; $parts = [];
        foreach ( $s['entries'] as $e ) {
            if ( $e['kind'] === 'post' ) $condition = "$m.resource_type IN ('post','role') AND $m.object_id=" . $e['id'];
            elseif ( $e['id'] ) $condition = $wpdb->prepare( "$m.resource_type='term' AND $m.taxonomy=%s AND $m.object_id=%d", $e['taxonomy'], $e['id'] );
            else $condition = $wpdb->prepare( "$m.resource_type='term' AND $m.taxonomy=%s AND $m.object_id IN (SELECT t.term_id FROM {$wpdb->terms} t JOIN {$wpdb->term_taxonomy} tt ON tt.term_id=t.term_id WHERE t.slug=%s AND tt.taxonomy=%s)", $e['taxonomy'], $e['slug'], $e['taxonomy'] );
            if ( $e['baseline'] ) $condition .= $wpdb->prepare( " AND $r.source_hash NOT IN (" . implode( ',', array_fill( 0, count( $e['baseline'] ), '%s' ) ) . ')', $e['baseline'] );
            $parts[] = '(' . $condition . ')';
        }
        return implode( ' OR ', $parts );
    }
    public static function exclusion_sql( array $s, $alias ) {
        global $wpdb; if ( isset( $s['scope_fault'] ) ) return ' AND 1=0';
        $alias = preg_match( '/^[a-z][a-z0-9_]*$/D', $alias ) ? $alias : 'q'; $sql = '';
        if ( $s['hashes'] ) $sql = $wpdb->prepare( " AND $alias.source_hash NOT IN (" . implode( ',', array_fill( 0, count( $s['hashes'] ), '%s' ) ) . ')', $s['hashes'] );
        return $sql . ' AND NOT EXISTS (SELECT 1 FROM ' . GML_Resource_Manifest_Store::relation_table() . ' s JOIN ' . GML_Resource_Manifest_Store::manifest_table() . " m ON m.id=s.resource_id AND m.manifest_generation=s.manifest_generation WHERE s.source_hash=$alias.source_hash AND (" . self::membership_sql( $s, 'm', 's' ) . '))';
    }
    public static function observe( array $s, $subject, array $hashes, $retain_current = false ) {
        self::capture_one( $subject, $s );
        $resource = $subject instanceof GML_Resource_Identity ? $subject : GML_Resource_Identity::resolve( $subject ); $i = self::entry_index( $s, $resource );
        if ( is_wp_error( $i ) ) return $i; if ( $i === null ) return true;
        return self::record( $s, $i, $hashes, null, $retain_current );
    }
    private static function record( array $s, $i, array $hashes, $entry = null, $retain_current = false ) {
        global $wpdb; $active = $wpdb->get_var( 'SELECT @@in_transaction' ); if ( $wpdb->last_error !== '' ) return self::error( 'storage', 'Source protection storage could not be checked.' ); $own = (int) $active === 0;
        if ( $own && $wpdb->query( 'START TRANSACTION' ) === false ) return self::error( 'storage', 'Source protection could not be started.' );
        try {
            $e = $s['entries'][$i];
            if ( $e['kind'] === 'post' ) $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM ' . GML_Resource_Manifest_Store::manifest_table() . " WHERE resource_type IN ('post','role') AND object_id=%d ORDER BY id FOR UPDATE", $e['id'] ) );
            else { $row = self::term_row( $e, true ); if ( is_wp_error( $row ) ) throw new RuntimeException(); }
            if ( $wpdb->last_error !== '' ) throw new RuntimeException(); $registry = GML_Manual_Publish::state( true );
            $current = GML_Manual_Publish::select( $registry, $s['id'] );
            if ( ! is_array( $current ) || $current['id'] !== $s['id'] || ( $current['version'] ?? 0 ) !== 2 ) throw new RuntimeException();
            $e = $current['entries'][$i];
            if ( $retain_current ) {
                $where = self::membership_sql( [ 'entries' => [ $e ] ], 'm', 'r' );
                $old = $wpdb->get_col( 'SELECT r.source_hash FROM ' . GML_Resource_Manifest_Store::relation_table() . ' r JOIN ' . GML_Resource_Manifest_Store::manifest_table() . " m ON m.id=r.resource_id AND m.manifest_generation=r.manifest_generation WHERE $where LIMIT 1001" ); if ( $wpdb->last_error !== '' ) throw new RuntimeException(); $hashes = array_merge( $hashes, $old );
            }
            $hashes = array_values( array_diff( array_unique( $hashes ), $e['baseline'] ) );
            $merged = array_values( array_unique( array_merge( $current['hashes'], $hashes ) ) ); sort( $merged );
            if ( ! self::hashes_valid( $merged ) ) $current['scope_fault'] = 'identity_limit'; else $current['hashes'] = $merged;
            if ( $entry !== null ) {
                if ( $current['entries'][$i] !== $s['entries'][$i] ) throw new RuntimeException();
                $current['entries'][$i] = $entry;
            }
            if ( ! GML_Manual_Publish::change_locked( $registry, $current['id'], $current ) ) throw new RuntimeException();
            if ( $own && $wpdb->query( 'COMMIT' ) === false ) throw new RuntimeException(); self::clear_cache();
            return $own && isset( $current['scope_fault'] ) ? self::error( 'limit', 'Source identity limit reached. Protection remains active.' ) : true;
        } catch ( Throwable $error ) { if ( $own ) $wpdb->query( 'ROLLBACK' ); return self::error( 'storage', 'New source protection could not be saved. No translation was queued.' ); }
    }

    // A single native edit can touch several batches. The lease is request-wide.
    // record() rechecks the owner and entry under lock on every write.
    private static function source_boundary() {
        if ( self::$source_lease !== '' ) {
            if ( ! GML_Atomic_Option_Lock::refresh( GML_Queue_Processor::LOCK_OPTION, self::$source_lease, 300 ) ) return self::error( 'busy', 'The source save lost its lease. Retry after the current operation ends.' );
            return true;
        }
        if ( ! self::storage_ready() ) return self::error( 'storage', 'Transactional source storage could not be confirmed.' );
        $lease = GML_Manual_Publish::resource_boundary( static function( $token ) { return $token; }, true );
        if ( is_wp_error( $lease ) ) return $lease;
        if ( ! GML_Atomic_Option_Lock::refresh( GML_Queue_Processor::LOCK_OPTION, $lease, 300 ) ) { GML_Atomic_Option_Lock::release( GML_Queue_Processor::LOCK_OPTION, $lease ); return self::error( 'busy', 'The source save lost its lease before starting.' ); }
        self::$source_lease = $lease;
        register_shutdown_function( [ __CLASS__, 'release_source' ] ); return true;
    }
    public static function release_source() {
        if ( self::$source_lease !== '' ) GML_Atomic_Option_Lock::release( GML_Queue_Processor::LOCK_OPTION, self::$source_lease );
        self::$source_lease = '';
    }
    private static function abort_source( $error ) { wp_die( esc_html( $error->get_error_message() ), 'GML manual protection', [ 'response' => 409 ] ); }
    private static function active() {
        $stored = GML_Manual_Publish::state();
        if ( is_wp_error( $stored ) ) return $stored;
        return array_filter( GML_Manual_Publish::active_batches( $stored ), static function( $s ) { return $s['version'] === 2; } );
    }
    public static function post_data( $data, $postarr, $raw = [], $update = false ) {
        $all = self::active(); if ( is_wp_error( $all ) ) self::abort_source( $all ); if ( ! $all || empty( $postarr['ID'] ) ) return $data;
        foreach ( $all as $s ) foreach ( $s['entries'] as $i => $e ) if ( $e['kind'] === 'post' && $e['id'] === (int) $postarr['ID'] ) {
            $lease = self::source_boundary(); if ( is_wp_error( $lease ) ) self::abort_source( $lease );
            $row = self::post_row( $e['id'] ); $meta = self::metadata( $e['id'] ); if ( is_wp_error( $row ) || is_wp_error( $meta ) || ! $row ) self::abort_source( self::error( 'read', 'Current source could not be read.' ) );
            $row = array_merge( $row, wp_unslash( $data ) ); if ( in_array( $row['post_status'], [ 'publish', 'future' ], true ) ) $e['started'] = true;
            $nodes = self::nodes_for_post( $row, $meta ); if ( is_wp_error( $nodes ) ) self::abort_source( $nodes );
            $result = self::record( $s, $i, self::node_hashes( $nodes ), $e ); if ( is_wp_error( $result ) ) self::abort_source( $result ); break;
        }
        return $data;
    }
    public static function post_transition( $new, $old, $post ) {
        if ( $new === $old || ! $post instanceof WP_Post ) return;
        $all = self::active(); if ( is_wp_error( $all ) ) self::abort_source( $all ); if ( ! $all ) return;
        foreach ( $all as $s ) foreach ( $s['entries'] as $i => $e ) if ( $e['kind'] === 'post' && $e['id'] === (int) $post->ID ) {
            $lease = self::source_boundary(); if ( is_wp_error( $lease ) ) self::abort_source( $lease );
            if ( in_array( $new, [ 'publish', 'future' ], true ) ) $e['started'] = true;
            $meta = self::metadata( $e['id'] ); if ( is_wp_error( $meta ) ) self::abort_source( $meta );
            $nodes = self::nodes_for_post( (array) $post, $meta ); if ( is_wp_error( $nodes ) ) self::abort_source( $nodes );
            $result = self::record( $s, $i, self::node_hashes( $nodes ), $e ); if ( is_wp_error( $result ) ) self::abort_source( $result );
        }
    }
    public static function post_meta_changed( $meta, $object, $key, $value ) {
        if ( ! in_array( $key, [ '_wp_attachment_image_alt', '_thumbnail_id' ], true ) ) return;
        $all = self::active(); if ( ! is_array( $all ) ) return;
        foreach ( $all as $s ) foreach ( $s['entries'] as $e ) if ( $e['kind'] === 'post' && ( $e['id'] === (int) $object || ( $key === '_wp_attachment_image_alt' && ( (int) get_post_thumbnail_id( $e['id'] ) === (int) $object || (int) wp_get_post_parent_id( $object ) === $e['id'] || strpos( (string) get_post_field( 'post_content', $e['id'] ), 'wp-image-' . (int) $object ) !== false ) ) ) ) GML_Resource_Manifest_Manager::post_changed( $e['id'] );
    }
    public static function relationship_before( $object, $tt, $taxonomy ) {
        $all = self::active(); if ( is_wp_error( $all ) ) self::abort_source( $all ); if ( ! $all ) return;
        foreach ( $all as $s ) foreach ( $s['entries'] as $i => $e ) if ( $e['kind'] === 'post' && $e['id'] === (int) $object ) {
            $lease = self::source_boundary(); if ( is_wp_error( $lease ) ) self::abort_source( $lease ); $hashes = [];
            if ( GML_Translation_Content_Crawler::internal_product_flag( $e['post_type'], $taxonomy ) ) continue;
            foreach ( (array) $tt as $ttid ) { $term = get_term_by( 'term_taxonomy_id', (int) $ttid, $taxonomy ); if ( $term instanceof WP_Term ) $hashes = array_merge( $hashes, self::node_hashes( self::text_nodes( $term->name, $term->description ) ) ); }
            $result = self::record( $s, $i, $hashes ); if ( is_wp_error( $result ) ) self::abort_source( $result );
        }
    }
    public static function relationship_after( $object, $terms, $tt, $taxonomy, $append, $old ) {
        $all = self::active(); if ( ! is_array( $all ) ) return;
        foreach ( $all as $s ) foreach ( $s['entries'] as $e ) if ( $e['kind'] === 'post' && $e['id'] === (int) $object ) GML_Resource_Manifest_Manager::post_changed( $e['id'] );
    }

    public static function post_meta( $check, $object, $key, $value = null, $last = null ) {
        if ( $check !== null ) return $check; if ( ! preg_match( '/^(?:_seopress_|_yoast_wpseo_|rank_math_|_gml_seo_)/', (string) $key ) && ! in_array( $key, [ '_wp_attachment_image_alt', '_thumbnail_id' ], true ) ) return $check; $all = self::active(); if ( is_wp_error( $all ) ) self::abort_source( $all ); if ( ! $all ) return $check;
        foreach ( $all as $s ) foreach ( $s['entries'] as $i => $e ) if ( $e['kind'] === 'post' ) {
            $r = self::post_row( $e['id'] ); if ( is_wp_error( $r ) ) self::abort_source( $r ); if ( ! $r ) continue;
            $attachment = $key === '_wp_attachment_image_alt' && ( (int) get_post_thumbnail_id( $e['id'] ) === (int) $object || (int) wp_get_post_parent_id( $object ) === $e['id'] || strpos( $r['post_content'], 'wp-image-' . (int) $object ) !== false );
            if ( $e['id'] !== (int) $object && ! $attachment ) continue;
            $lease = self::source_boundary(); if ( is_wp_error( $lease ) ) self::abort_source( $lease );
            $nodes = self::text_nodes( '', is_scalar( $value ) ? '<p>' . esc_html( (string) $value ) . '</p>' : '' );
            if ( $key === '_thumbnail_id' ) { $image = self::attachment_html( (int) $value ); if ( is_wp_error( $image ) ) self::abort_source( $image ); $nodes = array_merge( $nodes, ( new GML_HTML_Parser() )->parse( '<html><body>' . $image . '</body></html>' )['nodes'] ); }
            $result = self::record( $s, $i, self::node_hashes( $nodes ) ); if ( is_wp_error( $result ) ) self::abort_source( $result );
        }
        return $check;
    }
    public static function insert_term( $name, $taxonomy, $args = [] ) {
        if ( is_wp_error( $name ) ) return $name; $all = self::active(); if ( is_wp_error( $all ) ) return $all; if ( ! $all ) return $name;
        $slug = isset( $args['slug'] ) && $args['slug'] !== '' ? sanitize_title( $args['slug'] ) : sanitize_title( $name );
        foreach ( $all as $s ) foreach ( $s['entries'] as $i => $e ) if ( $e['kind'] === 'term' && $e['taxonomy'] === $taxonomy && ( $e['slug'] === $slug || $e['name'] === $name ) ) {
            if ( $e['id'] || $e['slug'] !== $slug || $e['name'] !== $name || (string) ( $args['description'] ?? '' ) !== $e['description'] ) return self::error( 'term_conflict', 'Category values differ from the protected plan. Review before creating it.' );
            $lease = self::source_boundary(); if ( is_wp_error( $lease ) ) return $lease;
            $row = self::term_row( $e ); if ( is_wp_error( $row ) ) return $row; if ( $row ) return self::error( 'term_exists', 'The planned category already exists. Protection was kept.' );
            $e['started'] = true; $result = self::record( $s, $i, self::node_hashes( self::text_nodes( $name, $e['description'] ) ), $e ); return is_wp_error( $result ) ? $result : $name;
        }
        return $name;
    }
    public static function created_term( $id, $tt, $taxonomy, $args = [] ) {
        $all = self::active(); if ( is_wp_error( $all ) ) self::abort_source( $all ); if ( ! $all ) return;
        foreach ( $all as $s ) foreach ( $s['entries'] as $i => $e ) if ( $e['kind'] === 'term' && $e['taxonomy'] === $taxonomy && ! $e['id'] && $e['started'] ) {
            $r = self::term_row( $e ); if ( is_wp_error( $r ) ) self::abort_source( $r );
            if ( $r && (int) $r['term_id'] === (int) $id ) { $e['id'] = (int) $id; $result = self::record( $s, $i, self::node_hashes( self::text_nodes( $r['name'], $r['description'] ) ), $e ); if ( is_wp_error( $result ) ) self::abort_source( $result ); }
        }
    }
    public static function term_data( $data, $id, $taxonomy, $args ) {
        $all = self::active(); if ( is_wp_error( $all ) ) self::abort_source( $all ); if ( ! $all ) return $data;
        foreach ( $all as $s ) foreach ( $s['entries'] as $i => $e ) if ( $e['kind'] === 'term' && $e['taxonomy'] === $taxonomy ) {
            $r = self::term_row( $e ); if ( is_wp_error( $r ) ) self::abort_source( $r ); if ( ! $r || (int) $r['term_id'] !== (int) $id ) continue;
            $lease = self::source_boundary(); if ( is_wp_error( $lease ) ) self::abort_source( $lease ); $e['id'] = (int) $id; $e['started'] = true;
            $result = self::record( $s, $i, self::node_hashes( self::text_nodes( $data['name'] ?? $r['name'], $args['description'] ?? $r['description'] ) ), $e ); if ( is_wp_error( $result ) ) self::abort_source( $result );
        }
        return $data;
    }
    public static function term_meta( $check, $id, $key, $value = null, $last = null ) {
        if ( $check !== null ) return $check; $all = self::active(); if ( is_wp_error( $all ) ) self::abort_source( $all ); if ( ! $all ) return $check;
        foreach ( $all as $s ) foreach ( $s['entries'] as $i => $e ) if ( $e['kind'] === 'term' ) {
            $r = self::term_row( $e ); if ( is_wp_error( $r ) ) self::abort_source( $r ); if ( ! $r || (int) $r['term_id'] !== (int) $id ) continue; $e['id'] = (int) $id; $e['started'] = true;
            $lease = self::source_boundary(); if ( is_wp_error( $lease ) ) self::abort_source( $lease );
            $result = self::record( $s, $i, self::node_hashes( self::text_nodes( '', is_scalar( $value ) ? '<p>' . esc_html( (string) $value ) . '</p>' : '' ) ), $e ); if ( is_wp_error( $result ) ) self::abort_source( $result );
        }
        return $check;
    }
}
