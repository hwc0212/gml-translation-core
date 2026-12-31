<?php
/** Database persistence for exact resource-to-source-hash manifests. */
if ( ! defined( 'ABSPATH' ) ) exit;

final class GML_Resource_Manifest_Store {
    public static function manifest_table() { global $wpdb; return $wpdb->prefix . 'gml_resource_manifests'; }
    public static function relation_table() { global $wpdb; return $wpdb->prefix . 'gml_resource_strings'; }
    public static function readiness_table() { global $wpdb; return $wpdb->prefix . 'gml_resource_readiness'; }

    public static function tables_ready() {
        // The version is written only after every additive CREATE succeeds.
        // Avoid a SHOW TABLES query on each status read.
        return version_compare( get_option( 'gml_db_version', '0' ), '3.4.0', '>=' );
    }

    public static function source_metadata_ready() {
        return version_compare( get_option( 'gml_db_version', '0' ), '3.7.0', '>=' );
    }

    /** Trusted source shared by coverage, review and manual inventory actions.
     * Aliases are internal identifiers. Empty/corrupt legacy rows never supply
     * a length; a missing value remains NULL, not an invented zero-length item.
     */
    public static function source_text_sql( $relation = 's', $index = 'i', $queue = 'q' ) {
        foreach ( [ $relation, $index, $queue ] as $alias ) if ( ! preg_match( '/^[a-z][a-z0-9_]*$/i', $alias ) ) return 'NULL';
        $columns = self::source_metadata_ready() ? [ "$relation.source_text" ] : [];
        $columns[] = "$index.source_text";
        $columns[] = "$queue.source_text";
        $values = [];
        foreach ( $columns as $column ) $values[] = "CASE WHEN OCTET_LENGTH($column)>0 AND MD5($column)=$relation.source_hash THEN $column ELSE NULL END";
        return 'COALESCE(' . implode( ',', $values ) . ')';
    }

    /** Shared read-only current-reference query; never creates work or source text. */
    private static function inventory_read_plan( $language, $resource_id ) {
        global $wpdb;
        $languages = GML_Resource_Approval::get_reviewable_languages();
        if ( $language !== '' ) $languages = in_array( $language, $languages, true ) ? [ $language ] : [];
        $languages = array_slice( $languages, 0, 100 );
        if ( ! $languages || ! self::tables_ready() ) return [];
        $source = GML_Language_Utils::normalize_code( get_option( 'gml_source_lang', 'en' ) );
        if ( $source === '' ) return [];
        $plan = []; $args = [];
        foreach ( $languages as $lang ) { $plan[] = 'SELECT %s AS lang,%s AS source_lang'; array_push( $args, $lang, $source ); }
        $plan = $wpdb->prepare( implode( ' UNION ALL ', $plan ), $args );
        $m = self::manifest_table(); $s = self::relation_table(); $text = self::source_text_sql();
        $keep = GML_Item_Resolution::available() ? GML_Item_Resolution::join_sql( 'm', 's', 'p.lang', 'p.source_lang' ) : ' LEFT JOIN (SELECT NULL AS id,0 AS source_bytes) k ON 1=0 ';
        $where = $wpdb->prepare( "m.discovery_state='complete' AND m.global_generation=%d", GML_Resource_Manifest_Manager::global_generation() );
        if ( $resource_id ) $where .= $wpdb->prepare( ' AND m.id=%d', $resource_id );
        $base = $wpdb->prepare( "FROM $m m INNER JOIN $s s ON s.resource_id=m.id AND s.manifest_generation=m.manifest_generation
            CROSS JOIN ($plan) p
            LEFT JOIN {$wpdb->prefix}gml_index i ON i.source_hash=s.source_hash AND i.source_lang=%s AND i.target_lang=p.lang
            LEFT JOIN {$wpdb->prefix}gml_queue q ON q.id=(SELECT MAX(q2.id) FROM {$wpdb->prefix}gml_queue q2 WHERE q2.source_hash=s.source_hash AND q2.source_lang=%s AND q2.target_lang=p.lang AND q2.context_type=s.context_type)
            $keep WHERE $where", $source, $source );
        $kept = "(k.id IS NOT NULL AND (i.id IS NULL OR i.status IN ('auto','manual')))";
        $missing = "NOT COALESCE((i.status IN ('auto','manual') OR $kept),0)";
        $held = "(i.id IS NOT NULL AND i.status NOT IN ('auto','manual'))";
        $queued = "(q.id IS NOT NULL AND q.status IN ('pending','processing','failed'))";
        return compact( 'base', 'text', 'missing', 'held', 'queued', 'kept' );
    }

    /** Explicit global scopes are paged references, not an all-resource repair. */
    public static function inventory_gaps( $language = '', $resource_id = 0, $page = 1, $scope = '' ) {
        global $wpdb;
        $empty = [ 'rows' => [], 'total' => 0, 'pages' => 0 ];
        if ( ! in_array( $scope, [ '', 'all', 'unqueued', 'source_unavailable' ], true ) || ( ! $resource_id && $scope === '' ) ) return $empty;
        $plan = self::inventory_read_plan( $language, $resource_id );
        if ( ! $plan ) return $empty;
        extract( $plan, EXTR_SKIP );
        $unqueued = "($missing AND NOT $held AND NOT $queued AND ($text) IS NOT NULL)";
        $condition = $scope === 'unqueued' ? $unqueued : ( $scope === 'source_unavailable' ? "($text) IS NULL" : "(($text) IS NULL OR $missing)" );
        $base .= " AND ($condition)";
        $total = (int) $wpdb->get_var( "SELECT COUNT(*) $base" );
        if ( $wpdb->last_error !== '' ) return $empty + [ 'error' => 'inventory_read_failed' ];
        $rows = $wpdb->get_results( $wpdb->prepare( "SELECT m.id AS resource_id,m.resource_key,p.lang AS target_lang,s.source_hash,s.context_type,s.critical,
            $text AS source_text,COALESCE(OCTET_LENGTH($text),k.source_bytes,0) AS source_bytes,i.status AS translation_status,q.id AS queue_id,q.status AS queue_status,
            CASE WHEN ($text) IS NULL THEN 'source_unavailable' WHEN $held THEN 'held' WHEN $unqueued THEN 'unqueued' ELSE 'queued' END AS issue_type
            $base ORDER BY m.id DESC,p.lang,s.id LIMIT 20 OFFSET %d", ( max( 1, (int) $page ) - 1 ) * 20 ) );
        if ( $wpdb->last_error !== '' ) return $empty + [ 'error' => 'inventory_read_failed' ];
        return [ 'rows' => (array) $rows, 'total' => $total, 'pages' => (int) ceil( $total / 20 ) ];
    }

    /** Admin-only diagnostics caller: unique asset-language counts plus reference counts. */
    public static function inventory_source_statistics( $language = '' ) {
        global $wpdb;
        $plan = self::inventory_read_plan( $language, 0 );
        if ( ! $plan ) return [ 'languages' => [] ];
        extract( $plan, EXTR_SKIP );
        $rows = $wpdb->get_results( "SELECT lang,
            SUM(CASE WHEN missing=1 AND held=0 AND queued=0 AND known_source=1 THEN 1 ELSE 0 END) AS translatable_unqueued,
            SUM(CASE WHEN missing=1 AND held=0 AND queued=0 AND known_source=0 THEN 1 ELSE 0 END) AS source_unavailable_unqueued,
            SUM(source_unavailable_refs) AS source_unavailable_references,SUM(unknown_length_refs) AS unknown_length_references,SUM(kept_refs) AS kept_references
            FROM (SELECT p.lang,s.source_hash,MAX(CASE WHEN $missing THEN 1 ELSE 0 END) AS missing,
                MAX(CASE WHEN $held THEN 1 ELSE 0 END) AS held,MAX(CASE WHEN $queued AND $missing THEN 1 ELSE 0 END) AS queued,
                MAX(CASE WHEN ($text) IS NOT NULL THEN 1 ELSE 0 END) AS known_source,
                SUM(CASE WHEN ($text) IS NULL THEN 1 ELSE 0 END) AS source_unavailable_refs,
                SUM(CASE WHEN COALESCE(OCTET_LENGTH($text),k.source_bytes,0)=0 THEN 1 ELSE 0 END) AS unknown_length_refs,
                SUM(CASE WHEN $kept THEN 1 ELSE 0 END) AS kept_refs $base GROUP BY p.lang,s.source_hash) assets GROUP BY lang", ARRAY_A );
        if ( $wpdb->last_error !== '' ) return [ 'languages' => [], 'error' => 'inventory_read_failed' ];
        $result = [];
        foreach ( (array) $rows as $row ) { $lang = $row['lang']; unset( $row['lang'] ); $result[$lang] = array_map( 'intval', $row ); }
        return [ 'languages' => $result ];
    }

    /** Metadata-only repair under the already locked manifest snapshot. */
    private static function retain_sources( $id, $generation, array $sources ) {
        global $wpdb;
        $changed = 0;
        foreach ( array_chunk( $sources, 250, true ) as $chunk ) {
            $plan = []; $args = [];
            foreach ( $chunk as $hash => $text ) {
                $plan[] = 'SELECT %s AS hash,%s AS text';
                array_push( $args, $hash, $text );
            }
            $sql = $wpdb->prepare( 'UPDATE ' . self::relation_table() . ' s INNER JOIN (' . implode( ' UNION ALL ', $plan ) .
                ') n ON n.hash=s.source_hash SET s.source_text=n.text WHERE s.resource_id=%d AND s.manifest_generation=%d AND (s.source_text IS NULL OR BINARY s.source_text<>BINARY n.text)',
                array_merge( $args, [ (int) $id, (int) $generation ] ) );
            $written = $wpdb->query( $sql );
            if ( $written === false ) return false;
            $changed += $written;
        }
        return $changed;
    }

    /** Optional output identifies this attempt even when a write rolls back. */
    public static function save_complete( GML_Resource_Identity $resource, array $nodes, ?array $expected = null, $scanned_global = null, &$written_snapshot = null, $schedule_recovery = true ) {
        global $wpdb;
        $written_snapshot = $expected ?? [];
        if ( ! self::tables_ready() ) return new WP_Error( 'gml_manifest_schema', 'Resource manifest schema is unavailable.' );
        if ( ! self::source_metadata_ready() ) return new WP_Error( 'gml_manifest_source_schema', 'Open the plugin administration page to finish the source metadata schema upgrade first.' );
        if ( ! $resource->is_eligible() ) return self::record_state( $resource, 'excluded', [], null, null, $written_snapshot );

        $strings = [];
        $sources = [];
        foreach ( $nodes as $node ) {
            $text = isset( $node['text'] ) ? trim( (string) $node['text'] ) : '';
            $hash = isset( $node['hash'] ) && preg_match( '/^[a-f0-9]{32}$/i', (string) $node['hash'] )
                ? strtolower( (string) $node['hash'] ) : md5( $text );
            if ( $text === '' ) continue;
            if ( ! hash_equals( md5( $text ), $hash ) || ( isset( $sources[$hash] ) && $sources[$hash] !== $text ) ) {
                return new WP_Error( 'gml_manifest_source_hash', 'Rendered source text did not match its source hash. No inventory was saved.' );
            }
            $sources[$hash] = $text;
            $context = sanitize_key( $node['context_type'] ?? 'text' ) ?: 'text';
            $critical = in_array( $context, [ 'seo_title', 'seo_meta' ], true );
            $critical = (bool) apply_filters( 'gml_resource_manifest_critical', $critical, $context, $node, $resource );
            if ( ! isset( $strings[ $hash ] ) ) {
                $strings[ $hash ] = [
                    'context_type' => substr( $context, 0, 20 ),
                    'context_key'  => substr( sanitize_text_field( $node['context_key'] ?? ( $node['attr'] ?? '' ) ), 0, 191 ),
                    'critical'     => $critical ? 1 : 0,
                ];
            } elseif ( $critical ) {
                $strings[ $hash ]['critical'] = 1;
            }
        }
        ksort( $strings );
        $fingerprint = hash( 'sha256', wp_json_encode( $strings ) );

        $global = class_exists( 'GML_Resource_Manifest_Manager' ) ? GML_Resource_Manifest_Manager::global_generation() : 1;
        $now = current_time( 'mysql' );
        $manifests = self::manifest_table();
        $relations = self::relation_table();
        $manifest = self::lock_current_snapshot( $resource->get_key(), $expected, $scanned_global, $global );
        if ( is_wp_error( $manifest ) ) return $manifest;
        if ( class_exists( 'GML_Manual_Publish' ) ) {
            $observed = GML_Manual_Publish::observe_resource( $resource, array_keys( $strings ), true );
            if ( is_wp_error( $observed ) ) { $wpdb->query( 'ROLLBACK' ); return $observed; }
        }


        // A repeated authoritative scan of the exact same source snapshot must
        // not revoke a human approval. Real source revisions, manifest content,
        // URL identity, or global presentation changes still advance the
        // generation and require a fresh review.
        $unchanged = $manifest
            && $manifest->discovery_state === 'complete'
            && hash_equals( (string) $manifest->manifest_fingerprint, $fingerprint )
            && hash_equals( (string) $manifest->source_revision, $resource->get_source_revision() )
            && hash_equals( (string) $manifest->source_url_hash, $resource->get_source_url_hash() )
            && (int) $manifest->global_generation === (int) $global
            && (int) $manifest->required_count === count( $strings )
            && (int) $manifest->critical_count === count( array_filter( $strings, static function( $row ) { return ! empty( $row['critical'] ); } ) );
        if ( $unchanged ) {
            $metadata = self::retain_sources( (int) $manifest->id, (int) $manifest->manifest_generation, $sources );
            if ( $metadata === false || ( $metadata > 0 && ( ! GML_Page_Cache::remember_cluster( $manifest->id, $resource ) || ! GML_Page_Cache::invalidate_resources( [ (int) $manifest->id ] ) ) ) ) {
                $wpdb->query( 'ROLLBACK' );
                return new WP_Error( 'gml_manifest_write', 'Source metadata could not be retained. The previous inventory was kept.' );
            }
            $saved = $wpdb->update( $manifests, [
                'discovery_state' => 'complete', 'updated_at' => $now, 'discovered_at' => $now,
                'redirect_destination' => null, 'redirect_chain' => null,
            ], [ 'id' => (int) $manifest->id ] );
            if ( false === $saved || false === GML_Page_Cache::commit() ) {
                $wpdb->query( 'ROLLBACK' );
                return new WP_Error( 'gml_manifest_write', 'Resource manifest could not be refreshed.' );
            }
            $written_snapshot = self::snapshot_version( $manifest );
            $readiness = self::refresh_readiness( $resource, (int) $manifest->id, $written_snapshot, $written_snapshot, $schedule_recovery );
            if ( is_wp_error( $readiness ) ) return $readiness;
            self::clear_language_readiness();
            return true;
        }

        $generation = $manifest ? (int) $manifest->manifest_generation + 1 : 1;

        try {
            $data = [
                'resource_key' => $resource->get_key(), 'resource_type' => $resource->get_type(),
                'object_id' => $resource->get_object_id(), 'taxonomy' => $resource->get_taxonomy(),
                'variant' => $resource->get_variant(), 'source_url_hash' => $resource->get_source_url_hash(),
                'source_revision' => $resource->get_source_revision(), 'manifest_generation' => $generation,
                'manifest_fingerprint' => $fingerprint, 'global_generation' => $global,
                'required_count' => count( $strings ),
                'critical_count' => count( array_filter( $strings, static function( $row ) { return ! empty( $row['critical'] ); } ) ),
                'discovery_state' => 'complete', 'updated_at' => $now, 'discovered_at' => $now,
                'redirect_destination' => null, 'redirect_chain' => null,
            ];
            if ( $manifest ) {
                $saved = $wpdb->update( $manifests, $data, [ 'id' => (int) $manifest->id ] );
                $resource_id = (int) $manifest->id;
            } else {
                $data['created_at'] = $now;
                $saved = $wpdb->insert( $manifests, $data );
                $resource_id = (int) $wpdb->insert_id;
            }
            if ( false === $saved || $resource_id < 1 ) throw new RuntimeException( 'manifest_write_failed' );
            if ( false === $wpdb->delete( $relations, [ 'resource_id' => $resource_id ] ) ) throw new RuntimeException( 'relation_delete_failed' );
            foreach ( array_chunk( $strings, 250, true ) as $chunk ) {
                $values = [];
                $args = [];
                foreach ( $chunk as $hash => $row ) {
                    $values[] = '(%d,%d,%s,%s,%s,%s,%d,%s)';
                    array_push( $args, $resource_id, $generation, $hash, $sources[$hash], $row['context_type'], $row['context_key'], $row['critical'], $now );
                }
                if ( $values ) {
                    $sql = $wpdb->prepare(
                        "INSERT INTO $relations (resource_id,manifest_generation,source_hash,source_text,context_type,context_key,critical,created_at) VALUES " . implode( ',', $values ),
                        $args
                    );
                    if ( false === $wpdb->query( $sql ) ) throw new RuntimeException( 'relation_write_failed' );
                }
            }
            if (!GML_Page_Cache::remember_cluster($resource_id, $resource) || !GML_Page_Cache::invalidate_resources([$resource_id])) throw new RuntimeException('cluster_cache_failed');
            if ( false === GML_Page_Cache::commit() ) throw new RuntimeException( 'manifest_commit_failed' );
        } catch ( Throwable $error ) {
            $wpdb->query( 'ROLLBACK' );
            self::record_state( $resource, 'render_error', [], $expected, $scanned_global, $written_snapshot );
            return new WP_Error( 'gml_manifest_write', 'Resource manifest could not be saved.' );
        }

        $written_snapshot = self::snapshot_version( (object) $data );
        $readiness = self::refresh_readiness( $resource, $resource_id, $written_snapshot, $written_snapshot, $schedule_recovery );
        if ( is_wp_error( $readiness ) ) return $readiness;
        self::clear_language_readiness();
        return true;
    }

    private static function refresh_readiness( GML_Resource_Identity $resource, $resource_id, array $expected, &$written_snapshot, $schedule_recovery ) {
        if ( ! class_exists( 'GML_Resource_Readiness' ) || GML_Resource_Readiness::refresh_manifest_snapshot( $resource_id ) ) return true;
        // The manifest committed, but a later language write failed.
        // Keep the resource private; preserve every TM asset. Explicit inventory
        // maintenance reports partial failure without adding background work.
        $saved = self::record_state( $resource, 'stale', [], $expected, $expected[1], $written_snapshot );
        if ( is_wp_error( $saved ) && $saved->get_error_code() === 'gml_resource_changed' ) return $saved;
        if ( $schedule_recovery ) GML_Resource_Manifest_Manager::add_dirty( $resource->get_key() );
        if ( is_wp_error( $saved ) ) return $saved;
        return new WP_Error( 'gml_readiness_write', 'Resource readiness snapshot could not be completed.' );
    }

    public static function snapshot_version( $manifest ) {
        if ( ! $manifest ) return [];
        return [ (int) $manifest->manifest_generation, (int) $manifest->global_generation,
            (string) $manifest->discovery_state, (string) $manifest->source_revision ];
    }

    /** Begin a write only if the rendered resource still matches its starting snapshot. */
    private static function lock_current_snapshot( $key, ?array $expected, $scanned_global, $global ) {
        global $wpdb;
        if ( false === $wpdb->query( 'START TRANSACTION' ) ) return new WP_Error( 'gml_manifest_write' );
        $table = self::manifest_table();
        $row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE resource_key=%s FOR UPDATE", $key ) );
        if ( $wpdb->last_error !== '' ) {
            $wpdb->query( 'ROLLBACK' );
            return new WP_Error( 'gml_manifest_write' );
        }
        if ( ( $expected !== null && self::snapshot_version( $row ) !== $expected )
            || ( $scanned_global !== null && $global !== $scanned_global ) ) {
            $wpdb->query( 'ROLLBACK' );
            return new WP_Error( 'gml_resource_changed', 'Source invalidated during discovery.' );
        }
        return $row;
    }

    /** Return the committed tuple, or the attempted baseline on failure. */
    public static function record_state( GML_Resource_Identity $resource, $state, array $redirect = [], ?array $expected = null, $scanned_global = null, &$written_snapshot = null ) {
        global $wpdb;
        $written_snapshot = $expected ?? [];
        if ( ! self::tables_ready() ) return new WP_Error( 'gml_manifest_schema', 'Resource manifest schema is unavailable.' );
        $state = in_array( $state, [ 'unknown', 'stale', 'excluded', 'render_error', 'external_unverified', 'permanent_redirect' ], true ) ? $state : 'unknown';
        if ( $state === 'permanent_redirect' && ( empty($redirect['destination']) || empty($redirect['chain']) || count($redirect['chain']) < 2 || count($redirect['chain']) > 4 ) ) return false;
        $global = GML_Resource_Manifest_Manager::global_generation();
        $existing = self::lock_current_snapshot( $resource->get_key(), $expected, $scanned_global, $global );
        if ( is_wp_error( $existing ) ) return $expected === null ? false : $existing;
        $now = current_time( 'mysql' );
        $data = [
            'resource_type' => $resource->get_type(), 'object_id' => $resource->get_object_id(),
            'taxonomy' => $resource->get_taxonomy(), 'variant' => $resource->get_variant(),
            'source_url_hash' => $resource->get_source_url_hash(), 'source_revision' => $resource->get_source_revision(),
            'global_generation' => $global,
            'discovery_state' => $state, 'updated_at' => $now,
            // A failed recheck does not prove the old source is public again.
            // Retained hints exclude it, but only the state certifies the corpus.
            'redirect_destination' => $state === 'permanent_redirect' ? $redirect['destination'] : ($existing->redirect_destination ?? null),
            'redirect_chain' => $state === 'permanent_redirect' ? wp_json_encode($redirect['chain']) : ($existing->redirect_chain ?? null),
        ];
        if ( $state === 'permanent_redirect' ) {
            $data += [
                'manifest_generation' => $existing ? (int)$existing->manifest_generation + 1 : 1,
                'manifest_fingerprint' => hash('sha256', wp_json_encode($redirect)),
                'required_count' => 0, 'critical_count' => 0, 'discovered_at' => $now,
            ];
        }
        try {
            if ($existing) {
                $saved = $wpdb->update(self::manifest_table(), $data, ['id'=>(int)$existing->id]);
            } else {
                $data += [
                    'resource_key' => $resource->get_key(), 'manifest_generation' => 0, 'manifest_fingerprint' => '',
                    'required_count' => 0, 'critical_count' => 0, 'created_at' => $now, 'discovered_at' => null,
                ];
                $saved = $wpdb->insert(self::manifest_table(), $data);
            }
            $resource_id = $existing ? (int)$existing->id : (int)$wpdb->insert_id;
            if (false === $saved || !GML_Page_Cache::remember_cluster($resource_id, $resource) || !GML_Page_Cache::invalidate_resources([$resource_id])) throw new RuntimeException('state_write_failed');
            if (false === GML_Page_Cache::commit()) throw new RuntimeException('state_commit_failed');
        } catch (Throwable $error) {
            $wpdb->query('ROLLBACK');
            return false;
        }
        $written_snapshot = self::snapshot_version( (object) array_merge( $existing ? (array) $existing : [], $data ) );
        self::clear_language_readiness();
        return true;
    }

    /** Retain history, but finish discovery for a positively retired WP identity. */
    public static function exclude_retired_key($key) {
        global $wpdb;
        if (!is_string($key) || !self::tables_ready()) return false;
        $row = self::get_by_key($key);
        if ($wpdb->last_error !== '') return false;
        $retired = false;
        if (preg_match('/^post:([a-z0-9_-]+):(\d+)$/', $key, $m) && post_type_exists($m[1])) {
            $post = get_post((int)$m[2]);
            $type = get_post_type_object($m[1]);
            $retired = !$post || $post->post_status !== 'publish' || $post->post_type !== $m[1]
                || empty($type->public) || $m[1] === 'attachment';
        } elseif (preg_match('/^term:([a-z0-9_-]+):(\d+)$/', $key, $m) && taxonomy_exists($m[1])) {
            $term = get_term((int)$m[2], $m[1]);
            $retired = $term === null;
        } elseif (preg_match('/^role:(front_page|posts_page):(\d+)$/', $key, $m)) {
            $current = $m[1] === 'front_page' ? GML_Resource_Identity::front_page() : GML_Resource_Identity::posts_page();
            $post = (int)$m[2] > 0 ? get_post((int)$m[2]) : null;
            $retired = ($current && $current->get_key() !== $key) || ((int)$m[2] > 0 && (!$post || $post->post_status !== 'publish'));
        }
        if (!$retired || $wpdb->last_error !== '') return false;
        if (!$row) return true; // Pre-upgrade hint for a resource that was never published.
        if (false === $wpdb->query('START TRANSACTION')) return false;
        $saved = $wpdb->update(self::manifest_table(), [
            'discovery_state'=>'excluded', 'updated_at'=>current_time('mysql'),
            'global_generation'=>GML_Resource_Manifest_Manager::global_generation(),
            'redirect_destination'=>null, 'redirect_chain'=>null,
        ], ['id'=>(int)$row->id]);
        if (false === $saved || !GML_Page_Cache::invalidate_resources([(int)$row->id]) || false === GML_Page_Cache::commit()) {
            $wpdb->query('ROLLBACK');
            return false;
        }
        self::clear_language_readiness();
        return true;
    }

    public static function mark_stale( $subject, $revision = '' ) {
        global $wpdb;
        $resource = GML_Resource_Identity::resolve( $subject );
        if ( ! $resource instanceof GML_Resource_Identity ) return false;
        $existing = self::get_by_key( $resource->get_key() );
        if ( ! $existing ) return self::record_state( $resource, 'stale' );
        if (false === $wpdb->query('START TRANSACTION')) return false;
        $saved = false !== $wpdb->update( self::manifest_table(), [
            // Every invalidation must be distinguishable, including metadata-only edits in the same second.
            'source_revision' => 'stale:' . wp_generate_uuid4(),
            'discovery_state' => 'stale', 'updated_at' => current_time( 'mysql' ),
        ], [ 'id' => (int) $existing->id ] );
        $saved = $saved && GML_Page_Cache::remember_cluster((int)$existing->id, $resource)
            && GML_Page_Cache::invalidate_resources([(int)$existing->id]) && false !== GML_Page_Cache::commit();
        if (!$saved) $wpdb->query('ROLLBACK');
        if ( $saved ) self::clear_language_readiness();
        return $saved;
    }

    public static function mark_stale_by_key( $key, $revision = '' ) {
        global $wpdb;
        if ( ! self::tables_ready() || ! is_string( $key ) || $key === '' ) return false;
        $data = [ 'discovery_state' => 'stale', 'updated_at' => current_time( 'mysql' ) ];
        $data['source_revision'] = 'stale:' . wp_generate_uuid4();
        $existing = self::get_by_key($key);
        if (!$existing || false === $wpdb->query('START TRANSACTION')) return false;
        $resource = GML_Resource_Identity::resolve($key);
        $saved = (!$resource || GML_Page_Cache::remember_cluster((int)$existing->id, $resource))
            && false !== $wpdb->update( self::manifest_table(), $data, [ 'resource_key' => substr( $key, 0, 191 ) ] )
            && GML_Page_Cache::invalidate_resources([(int)$existing->id]) && false !== GML_Page_Cache::commit();
        if (!$saved) $wpdb->query('ROLLBACK');
        if ( $saved ) self::clear_language_readiness();
        return $saved;
    }

    public static function get_by_key( $key ) {
        global $wpdb;
        if ( ! self::tables_ready() ) return null;
        return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::manifest_table() . ' WHERE resource_key=%s LIMIT 1', (string) $key ) );
    }

    /** Resolve canonical source URL hashes in bounded indexed reads. */
    public static function get_resource_keys_by_url_hashes( array $hashes ) {
        global $wpdb;
        $valid = [];
        foreach ( array_slice( $hashes, 0, 5000 ) as $hash ) {
            $hash = strtolower( sanitize_text_field( (string) $hash ) );
            if ( preg_match( '/^[a-f0-9]{64}$/', $hash ) ) $valid[ $hash ] = true;
        }
        $valid = array_keys( $valid );
        if ( ! $valid || ! self::tables_ready() ) return [];

        $result = [];
        $allowed = array_fill_keys( $valid, true );
        $table = self::manifest_table();
        foreach ( array_chunk( $valid, 500 ) as $chunk ) {
            $placeholders = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
            $rows = $wpdb->get_results( $wpdb->prepare(
                "SELECT source_url_hash,resource_key FROM $table WHERE source_url_hash IN ($placeholders)",
                $chunk
            ) );
            if ( $wpdb->last_error !== '' ) return [];
            foreach ( (array) $rows as $row ) {
                $hash = strtolower( (string) $row->source_url_hash );
                if ( isset( $allowed[ $hash ] ) ) {
                    $result[ $hash ] = (string) $row->resource_key;
                }
            }
        }
        return $result;
    }

    private static function clear_language_readiness() {
        if ( class_exists( 'GML_Translation_Readiness' ) ) GML_Translation_Readiness::clear_cache();
    }
}
