<?php
/** Independent risk ownership inside the existing, backwards-readable resource guard. */
if ( ! defined( 'ABSPATH' ) ) exit;

final class GML_Manual_Holds {
    const LIMIT = 64;
    const REFS = 1000;

    private static function digest( $data ) {
        return hash( 'sha256', serialize( $data ) );
    }

    /** Old readers must see a real, complete v2 guard. Never replace it with a v4 sentinel. */
    public static function valid( array $batch ) {
        if ( ! array_key_exists( 'independent', $batch ) ) return true;
        if ( ! is_string( $batch['id'] ?? null ) || ! is_array( $batch['hashes'] ?? null ) ) return false;
        $hold = $batch['independent'];
        if ( ! is_array( $hold ) || ! is_array( $hold['rows'] ?? null ) || ! is_array( $hold['shared'] ?? null )
            || ! is_int( $hold['actor'] ?? null ) || ! is_int( $hold['at'] ?? null ) || ! is_string( $hold['checksum'] ?? null ) ) return false;
        $count = count( $hold['rows'] ) + count( $hold['shared'] );
        if ( ! $count || $count > self::LIMIT ) return false;
        $checksum = $hold['checksum'];
        unset( $hold['checksum'] );
        if ( ! hash_equals( $checksum, self::digest( [ $batch['id'], $hold ] ) ) ) return false;
        foreach ( $hold['rows'] as $id => $item ) {
            if ( ! is_string( $batch['source_lang'] ?? null ) || ! is_array( $batch['languages'] ?? null ) || ! is_int( $id ) || $id < 1 || ! is_array( $item ) || ! in_array( $item['hash'] ?? null, $batch['hashes'], true )
                || ( $item['from'] ?? '' ) !== $batch['source_lang'] || ! is_string( $item['to'] ?? null ) || $item['to'] === ''
                || $item['to'] !== GML_Language_Utils::normalize_code( $item['to'] ) || in_array( $item['to'], $batch['languages'], true )
                || ! is_string( $item['snapshot'] ?? null ) || ! preg_match( '/^[0-9a-f]{64}$/D', $item['snapshot'] ) ) return false;
        }
        foreach ( $hold['shared'] as $hash => $refs ) {
            if ( ! in_array( $hash, $batch['hashes'], true ) || ! is_int( $refs ) || $refs < 1 || $refs > self::REFS ) return false;
        }
        return true;
    }

    public static function blocked( array $hold, array $hashes, $from, $to ) {
        $from = is_string( $from ) ? GML_Language_Utils::normalize_code( $from ) : '';
        $to = is_string( $to ) ? GML_Language_Utils::normalize_code( $to ) : '';
        $ids = array_keys( $hold['shared'] );
        foreach ( $hold['rows'] as $row ) {
            // Calls with incomplete routing information must not assume a different language.
            if ( ! $from || ! $to || ( $from === $row['from'] && $to === $row['to'] ) ) $ids[] = $row['hash'];
        }
        return array_values( array_intersect( $hashes, $ids ) );
    }

    public static function exclude( array $hold, $alias ) {
        global $wpdb;
        if ( ! preg_match( '/^[a-z][a-z0-9_]*$/D', $alias ) ) return ' AND 1=0';
        $sql = '';
        if ( $hold['shared'] ) {
            $slots = implode( ',', array_fill( 0, count( $hold['shared'] ), '%s' ) );
            $sql .= $wpdb->prepare( " AND $alias.source_hash NOT IN ($slots)", array_keys( $hold['shared'] ) );
        }
        foreach ( $hold['rows'] as $id => $row ) {
            $sql .= $wpdb->prepare( " AND $alias.id<>%d AND NOT ($alias.source_hash=%s AND $alias.source_lang=%s AND $alias.target_lang=%s)",
                $id, $row['hash'], $row['from'], $row['to'] );
        }
        return $sql;
    }

    /** Keep frozen records out of maintenance even if their stored status has drifted. */
    public static function maintenance_sql() {
        $state = GML_Manual_Publish::state();
        if ( is_wp_error( $state ) ) return ' AND 1=0';
        $sql = '';
        foreach ( GML_Manual_Publish::batches( $state ) as $batch ) {
            if ( isset( $batch['independent'] ) ) $sql .= self::exclude( $batch['independent'], 'q' );
        }
        return $sql;
    }

    /** Only for operations already holding the worker lease. */
    public static function frozen( $id ) {
        $stored = GML_Manual_Publish::state();
        if ( is_wp_error( $stored ) ) return true;
        foreach ( GML_Manual_Publish::batches( $stored ) as $batch ) {
            if ( isset( $batch['independent']['rows'][ (int) $id ] ) ) return true;
        }
        return false;
    }

    /** Serialize admin priority updates with transfers, workers, retries and recovery. */
    public static function prioritize( $manifest, $lang ) {
        global $wpdb;
        $lease = GML_Atomic_Option_Lock::acquire( GML_Queue_Processor::LOCK_OPTION, 30 );
        if ( ! $lease ) return false;
        try {
            $sql = self::maintenance_sql();
            if ( $sql === ' AND 1=0' ) return false;
            $rel = GML_Resource_Manifest_Store::relation_table();
            return $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}gml_queue q INNER JOIN $rel s ON s.source_hash=q.source_hash
                SET q.priority=1000 WHERE s.resource_id=%d AND s.manifest_generation=%d AND q.target_lang=%s AND q.status='pending'",
                $manifest->id, $manifest->manifest_generation, $lang ) . $sql );
        } finally {
            GML_Atomic_Option_Lock::release( GML_Queue_Processor::LOCK_OPTION, $lease );
        }
    }

    private static function rows( $query, $locking, $limit ) {
        global $wpdb;
        $rows = $wpdb->get_results( $query . ' LIMIT ' . ( $limit + 1 ) . ( $locking ? ' FOR UPDATE' : '' ), ARRAY_A );
        if ( $wpdb->last_error !== '' || ! is_array( $rows ) || count( $rows ) > $limit ) throw new RuntimeException( 'read' );
        return $rows;
    }

    private static function complete( $v, $locking ) {
        global $wpdb;
        if ( ! $v['remaining'] || $v['unregistered_sources'] || isset( $v['state']['scope_fault'] ) ) throw new RuntimeException( 'scope' );
        $ids = [];
        foreach ( $v['resources'] as $resource ) {
            if ( ! $resource['inventory_current'] || ! $resource['entry']['started'] ) throw new RuntimeException( 'inventory' );
            $ids[ (int) $resource['manifest']['id'] ] = $resource['manifest'];
        }
        $table = GML_Resource_Manifest_Store::readiness_table();
        $rel = GML_Resource_Manifest_Store::relation_table();
        $list = implode( ',', array_keys( $ids ) );
        $members = self::rows( "SELECT resource_id,manifest_generation,source_hash FROM $rel WHERE resource_id IN ($list) ORDER BY resource_id,source_hash", $locking, 10000 );
        $valid = [];
        // new_assets excludes the baseline from the ordinary guard snapshot.
        // Lock those assets independently before certifying the whole resource.
        $extras = array_diff( array_unique( array_column( $members, 'source_hash' ) ), $v['state']['hashes'], $v['members'] );
        $tm_rows = $v['tm'];
        if ( $extras ) {
            if ( count( $extras ) > GML_Manual_Publish::MAX_HASHES ) throw new RuntimeException( 'limit' );
            $slots = implode( ',', array_fill( 0, count( $extras ), '%s' ) );
            $other = self::rows( $wpdb->prepare( "SELECT source_hash,source_lang,target_lang,status,translated_text FROM {$wpdb->prefix}gml_index WHERE source_hash IN ($slots) ORDER BY id", array_values( $extras ) ), $locking, GML_Manual_Publish::MAX_TUPLES );
            $tm_rows = array_merge( $tm_rows, $other );
        }
        foreach ( $tm_rows as $tm ) {
            if ( $tm['source_lang'] === $v['state']['source_lang'] && in_array( $tm['status'], [ 'manual', 'auto' ], true ) && trim( $tm['translated_text'] ) !== '' ) {
                $valid[$tm['source_hash']][$tm['target_lang']] = true;
            }
        }
        $counts = [];
        foreach ( $members as $member ) {
            $id = $member['resource_id'];
            if ( $member['manifest_generation'] !== $ids[$id]['manifest_generation'] ) continue;
            $counts[$id] = 1 + ( $counts[$id] ?? 0 );
            foreach ( $v['state']['languages'] as $lang ) {
                if ( empty( $valid[$member['source_hash']][$lang] ) ) throw new RuntimeException( 'missing' );
            }
        }
        $rows = self::rows( "SELECT * FROM $table WHERE resource_id IN ($list) ORDER BY id", $locking, 500 );
        $checks = [];
        foreach ( $rows as $row ) $checks[$row['resource_id']][$row['target_lang']] = $row;
        $snapshots = [];
        foreach ( $ids as $id => $manifest ) {
            if ( ( $counts[$id] ?? 0 ) !== (int) $manifest['required_count'] ) throw new RuntimeException( 'inventory' );
            foreach ( $v['state']['languages'] as $lang ) {
                $check = $checks[$id][$lang] ?? [];
                if ( ( $check['status'] ?? '' ) !== 'complete' || $check['manifest_generation'] !== $manifest['manifest_generation']
                    || $check['global_generation'] !== $manifest['global_generation'] || $check['required_count'] !== $manifest['required_count']
                    || $check['translated_count'] !== $check['required_count'] || (int) $check['critical_missing_count'] !== 0
                    || strlen( (string) $check['translation_fingerprint'] ) !== 64 ) throw new RuntimeException( 'readiness' );
                $snapshots[] = $check;
            }
        }
        $fps = GML_Translation_Memory::snapshot_fingerprints( $snapshots, $v['state']['source_lang'] );
        foreach ( $snapshots as $row ) {
            if ( ( $fps[$row['resource_id']][$row['manifest_generation']][$row['target_lang']] ?? '' ) !== $row['translation_fingerprint'] ) throw new RuntimeException( 'readiness' );
        }
        return self::digest( [ $members, $rows ] );
    }

    private static function no_claims( $locking ) {
        global $wpdb;
        $keys = [ GML_Queue_Processor::SAMPLE_OPTION, GML_Manual_Translation::JOB ];
        $options = self::rows( $wpdb->prepare( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name IN (%s,%s) ORDER BY option_name", $keys ), $locking, 2 );
        foreach ( $options as $option ) {
            $info = @unserialize( $option['option_value'], [ 'allowed_classes' => false ] );
            if ( ! is_array( $info ) || ( $option['option_name'] === $keys[0] ? ! empty( $info ) :
                ( $info && ! in_array( $info['state'] ?? '', [ 'failed', 'candidate', 'saved', 'completed' ], true ) ) ) ) throw new RuntimeException( 'claims' );
        }
    }

    /** A is a precise inactive pair. B stays hash-wide, even on pages discovered later. */
    private static function risks( $v, $locking ) {
        global $wpdb;
        $batch = $v['state'];
        $langs = $batch['languages'];
        $from = $batch['source_lang'];
        $wanted = $shared = $allowed = $archived = $texts = [];
        foreach ( $v['remaining'] as $gap ) {
            $hash = $gap['source_hash'];
            $to = $gap['target_lang'];
            if ( $gap['source_lang'] !== $from || ! in_array( $hash, $batch['hashes'], true ) ) throw new RuntimeException( 'scope' );
            if ( $gap['origin'] === 'queued' ) {
                if ( ! $to || $to !== GML_Language_Utils::normalize_code( $to ) || $to === $from || in_array( $to, $langs, true ) ) throw new RuntimeException( 'queue' );
                $wanted[$hash . '|' . $to] = true;
            } else {
                if ( in_array( $hash, $v['members'], true ) || in_array( $hash, array_column( $v['sources'], 'hash' ), true ) ) throw new RuntimeException( 'missing' );
                $shared[$hash] = 0;
            }
        }
        if ( count( $wanted ) + count( $shared ) > self::LIMIT ) throw new RuntimeException( 'limit' );
        $hashes = array_unique( array_merge( $batch['hashes'], $v['members'] ) );
        $slots = implode( ',', array_fill( 0, count( $hashes ), '%s' ) );
        $queue = self::rows( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}gml_queue WHERE source_hash IN ($slots) AND status IN ('pending','processing','failed') ORDER BY id", $hashes ), $locking, self::LIMIT );
        foreach ( $queue as $row ) {
            $key = $row['source_hash'] . '|' . $row['target_lang'];
            if ( ! isset( $wanted[$key] ) || $row['status'] !== 'pending' || $row['source_lang'] !== $from
                || (int) $row['attempts'] !== 0 || $row['attempts'] === null || $row['processed_at'] !== null || ! trim( $row['source_text'] )
                || strlen( $row['source_text'] ) > GML_Manual_Publish::MAX_TEXT_BYTES || md5( $row['source_text'] ) !== $row['source_hash']
                || (int) $row['priority'] >= 1000 || ! in_array( $row['context_type'], [ 'text','attribute','seo_meta','seo_title' ], true ) ) throw new RuntimeException( 'queue' );
            unset( $wanted[$key] );
            $archived[(int) $row['id']] = [ 'hash'=>$row['source_hash'], 'from'=>$from, 'to'=>$row['target_lang'], 'snapshot'=>self::digest( $row ) ];
            $texts[(int) $row['id']] = $row['source_text'];
        }
        if ( $wanted ) throw new RuntimeException( 'queue' );
        foreach ( $v['tm'] as $tm ) {
            if ( isset( $shared[$tm['source_hash']] ) ) throw new RuntimeException( 'known' );
            foreach ( $archived as $item ) {
                if ( $tm['source_hash'] === $item['hash'] && $tm['source_lang'] === $from && $tm['target_lang'] === $item['to'] ) throw new RuntimeException( 'queue' );
            }
        }
        $refs = [];
        if ( $shared ) {
            $slots = implode( ',', array_fill( 0, count( $shared ), '%s' ) );
            $rel = GML_Resource_Manifest_Store::relation_table();
            $manifest = GML_Resource_Manifest_Store::manifest_table();
            $known = self::rows( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}gml_queue WHERE source_hash IN ($slots)", array_keys( $shared ) ), $locking, 1 );
            if ( $known ) throw new RuntimeException( 'known' );
            $refs = self::rows( $wpdb->prepare( "SELECT s.source_hash,s.source_text,s.resource_id,s.manifest_generation,m.resource_key,m.discovery_state,m.global_generation,m.source_revision,m.manifest_generation AS current_gen
                FROM $rel s LEFT JOIN $manifest m ON s.resource_id=m.id WHERE s.source_hash IN ($slots) ORDER BY s.id", array_keys( $shared ) ), $locking, self::REFS );
            $local = array_column( $v['resources'], 'key' );
            $generation = $v['resources'][0]['manifest']['global_generation'];
            foreach ( $refs as $ref ) {
                if ( ! $ref['resource_key'] || in_array( $ref['resource_key'], $local, true ) || $ref['global_generation'] !== $generation
                    || $ref['manifest_generation'] !== $ref['current_gen'] || $ref['discovery_state'] !== 'complete' || trim( (string) $ref['source_text'] ) !== '' ) throw new RuntimeException( 'references' );
                ++$shared[$ref['source_hash']];
            }
            if ( in_array( 0, $shared, true ) ) throw new RuntimeException( 'references' );
        }
        return [ 'rows'=>$archived, 'shared'=>$shared, 'texts'=>$texts, 'refs'=>array_column( $refs, 'resource_key' ), 'reference_token'=>self::digest( $refs ) ];
    }

    private static function plan( array $batch, $locking ) {
        global $wpdb;
        self::no_claims( $locking );
        $restore = isset( $batch['independent'] );
        if ( $restore ) {
            // Restoration can only broaden protection. Never rewrite a changed queue record.
            $hold = $batch['independent'];
            $plan = [ 'rows'=>$hold['rows'], 'shared'=>$hold['shared'], 'texts'=>[], 'refs'=>[] ];
            if ( $hold['rows'] ) {
                $ids = implode( ',', array_keys( $hold['rows'] ) );
                $rows = self::rows( "SELECT * FROM {$wpdb->prefix}gml_queue WHERE id IN ($ids) ORDER BY id", $locking, self::LIMIT );
                if ( count( $rows ) !== count( $hold['rows'] ) ) throw new RuntimeException( 'drift' );
                foreach ( $rows as $row ) {
                    if ( self::digest( $row ) !== $hold['rows'][$row['id']]['snapshot'] ) throw new RuntimeException( 'drift' );
                    $plan['texts'][$row['id']] = $row['source_text'];
                }
            }
        } else {
            $v = GML_Manual_Resource_Publish::handoff_snapshot( $batch, $locking );
            if ( is_wp_error( $v ) ) throw new RuntimeException( 'inventory' );
            $checks = self::complete( $v, $locking );
            $plan = self::risks( $v, $locking );
            $plan['inventory'] = self::digest( [ $v['token'], $v['remaining'], $checks ] );
        }
        $plan['action'] = $restore ? 'RESTORE' : 'TRANSFER';
        $plan['batch'] = $batch['id'];
        $plan['token'] = self::digest( [ get_current_user_id(), $batch, $plan ] );
        return $plan;
    }

    private static function failure( $code ) {
        $messages = [
            'queue'=>'A current, ambiguous, claimed or previously attempted task still needs review.',
            'claims'=>'Review outstanding samples or explicit translation requests first.',
            'missing'=>'A protected resource still has missing text. Complete its inventory first.',
            'readiness'=>'Every selected language must have a current, complete readiness snapshot.',
            'inventory'=>'Check current inventory, revisions and language configuration.',
            'references'=>'External ownership or source availability could not be verified.',
            'known'=>'A source or translation is now available. Review the changed asset first.',
            'scope'=>'Only complete batches with eligible outstanding risks can transfer.',
            'limit'=>'The independent protection review limit has been reached.',
            'drift'=>'An archived row changed. Keep protection and investigate before restoring.',
            'changed'=>'Scope or approval changed. Preview the batch again.',
        ];
        return new WP_Error( 'gml_hold_' . $code, ( $messages[$code] ?? 'The complete protection snapshot could not be confirmed.' ) . ' Protection was kept.' );
    }

    /** The approval is for one exact view. A role check is repeated below the admin nonce boundary. */
    public static function preview( $id ) {
        return self::run( $id, null );
    }
    public static function confirm( $id, array $approval ) {
        if ( empty( $approval['token'] ) || ! is_string( $approval['token'] ) ) return self::failure( 'changed' );
        return self::run( $id, $approval );
    }
    private static function run( $id, $approval ) {
        if ( ! current_user_can( 'manage_options' ) || ! is_string( $id ) || $id === '' ) return self::failure( 'permission' );
        $stored = GML_Manual_Publish::state();
        if ( is_wp_error( $stored ) ) return $stored;
        $batch = GML_Manual_Publish::batches( $stored )[$id] ?? null;
        if ( ! $batch || $batch['version'] !== 2 || isset( $batch['scope_fault'] ) ) return self::failure( 'scope' );
        $operation = static function( $lease = null ) use ( $batch, $approval, $stored, $id ) {
            global $wpdb;
            $write = $approval !== null;
            $start = $write ? 'START TRANSACTION' : 'START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY';
            if ( ! GML_Manual_Resource_Publish::handoff_storage_ready()
                || ! $wpdb->get_var( 'SELECT CONNECTION_ID() WHERE @@in_transaction=0 AND @@autocommit=1' )
                || false === $wpdb->query( 'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ' )
                || false === $wpdb->query( $start ) ) return self::failure( 'storage' );
            $committed = false;
            try {
                if ( $write && ! GML_Manual_Publish::resource_transaction_fence( $lease ) ) return self::failure( 'lease' );
                $plan = self::plan( $batch, $write );
                if ( $stored !== GML_Manual_Publish::state( $write ) ) return self::failure( 'changed' );
                if ( ! $write ) return $plan;
                if ( ! hash_equals( $plan['token'], $approval['token'] ) || $plan['action'] !== ( $approval['action'] ?? '' )
                    || ( $plan['rows'] && ( $approval['queue'] ?? '' ) !== '1' )
                    || ( $plan['shared'] && ( $approval['shared'] ?? '' ) !== '1' ) ) return self::failure( 'changed' );
                $next = $batch;
                // A restored batch must not accept its old approval again, even in the same second.
                $next['handoff_revision'] = wp_generate_uuid4();
                if ( isset( $batch['independent'] ) ) {
                    unset( $next['independent'] );
                } else {
                    $hold = [ 'rows'=>$plan['rows'], 'shared'=>$plan['shared'], 'actor'=>get_current_user_id(), 'at'=>time() ];
                    $hold['checksum'] = self::digest( [ $id, $hold ] );
                    $next['independent'] = $hold;
                }
                if ( ! GML_Manual_Publish::change_locked( $stored, $id, $next ) ) return self::failure( 'write' );
                $check = GML_Manual_Publish::state( true );
                $all = GML_Manual_Publish::batches( $stored );
                $all[$id] = $next;
                if ( is_wp_error( $check ) || GML_Manual_Publish::batches( $check ) !== $all
                    || ! GML_Manual_Publish::resource_transaction_fence( $lease ) || false === $wpdb->query( 'COMMIT' ) ) return self::failure( 'write' );
                $committed = true;
                wp_cache_delete( GML_Manual_Publish::OPTION, 'options' );
                wp_cache_delete( 'notoptions', 'options' );
                return true;
            } catch ( Throwable $e ) {
                $reason = $e instanceof RuntimeException ? $e->getMessage() : '';
                return self::failure( in_array( $reason, [ 'queue','claims','missing','readiness','inventory','references','known','scope','limit','drift' ], true ) ? $reason : 'read' );
            } finally {
                if ( ! $committed ) $wpdb->query( 'ROLLBACK' );
            }
        };
        return $approval === null ? $operation() : GML_Manual_Publish::resource_boundary( $operation );
    }
}
