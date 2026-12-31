<?php
/** Storage faults must not authorize provider calls or release a limited sample. */
require __DIR__ . '/bootstrap.php';
wp_set_current_user( 1 );
gml_db_assert( GML_Installer::activate() === true, 'worker fixture schema available' );
update_option( 'gml_multilingual_enabled', true );
update_option( 'gml_ai_translation_enabled', true );
update_option( 'gml_source_lang', 'en' );
update_option( 'gml_languages', [ [ 'code'=>'it', 'enabled'=>true ] ] );
update_option( 'gml_translation_engine', 'gemini' );
GML_Gemini_API::save_api_key( 'local-db-test-only', 'gemini' );
class GML_Integrity_Worker extends GML_Queue_Processor {
    const RUN_BATCHES = 1;
    public static $calls = 0;
    protected function create_api() {
        return new class {
            public function translate_batch( $texts, $source, $target, $type ) {
                GML_Integrity_Worker::$calls++;
                return array_fill( 0, count( $texts ), 'Synthetic result' );
            }
        };
    }
}
$queue = $wpdb->prefix . 'gml_queue';
$index = $wpdb->prefix . 'gml_index';
$errors = [];
foreach ( [ 'recover', 'claim', 'changed', 'tm', 'count', 'replaced', 'mismatch', 'old_source', 'partial', 'success' ] as $case ) {
    foreach ( [ GML_Queue_Processor::CIRCUIT_OPTION, GML_Queue_Processor::BACKOFF_OPTION, GML_Queue_Processor::SAMPLE_OPTION, GML_Queue_Processor::LOCK_OPTION ] as $option ) delete_option( $option );
    $text = 'Fixture source ' . wp_generate_uuid4();
    $hash = md5( $case === 'mismatch' ? 'other ' . $text : $text );
    $row = [ 'source_hash'=>$hash, 'source_text'=>$text, 'source_lang'=>'en', 'target_lang'=>'it', 'context_type'=>'text' ];
    $wpdb->insert( $queue, $row + [ 'status'=>'pending', 'created_at'=>current_time( 'mysql' ) ] );
    $id = (int) $wpdb->insert_id;
    if ( $case === 'tm' ) gml_db_assert( GML_Translation_Memory::upsert( $row + [ 'translated_text'=>'Manual fixture', 'status'=>'manual' ] ), 'human translation seeded' );
    $sample_ids = [ $id ];
    if ( $case === 'old_source' ) update_option( 'gml_source_lang', 'fr' );
    if ( $case === 'partial' ) {
        $second = $text . ' next';
        $wpdb->insert( $queue, array_merge( $row, [ 'source_hash'=>md5( $second ), 'source_text'=>$second, 'status'=>'pending', 'created_at'=>current_time( 'mysql' ) ] ) );
        $sample_ids[] = (int) $wpdb->insert_id;
    }
    update_option( GML_Queue_Processor::SAMPLE_OPTION, $sample_ids );
    update_option( GML_Translation_Queue_Scope::SAMPLE_PAUSED_OPTION, false );
    update_option( GML_Translation_Queue_Scope::NORMAL_OPTION, false );
    update_option( 'gml_translation_paused', false );
    GML_Integrity_Worker::$calls = 0;
    $injected = false;
    $filter = static function( $sql ) use ( $wpdb, $id, $queue, $index, $case, $sample_ids, &$injected ) {
        if ( $injected ) return $sql;
        $claim = strpos( $sql, "UPDATE $queue SET status = 'processing'" ) === 0;
        if ( $case === 'replaced' && strpos( $sql, "SELECT COUNT(*) FROM $queue WHERE status IN ('pending','processing')" ) !== false ) {
            $injected = true;
            update_option( GML_Queue_Processor::SAMPLE_OPTION, [ $id + 90000000 ], false );
        } elseif ( $case === 'partial' && $claim ) {
            $injected = true;
            $wpdb->update( $queue, [ 'status'=>'failed', 'attempts'=>3 ], [ 'id'=>$sample_ids[1] ] );
        } elseif ( $case === 'changed' && $claim ) {
            $injected = true;
            $wpdb->update( $queue, [ 'status'=>'failed', 'attempts'=>3 ], [ 'id'=>$id ] );
        } elseif ( ( $case === 'recover' && $sql === "UPDATE $queue SET status = 'pending' WHERE status = 'processing'" )
            || ( $case === 'claim' && $claim )
            || ( $case === 'tm' && strpos( $sql, "SELECT status FROM $index WHERE source_hash=" ) === 0 )
            || ( $case === 'count' && strpos( $sql, "SELECT COUNT(*) FROM $queue WHERE status IN ('pending','processing')" ) !== false ) ) {
            $injected = true;
            return 'SELECT id FROM missing_integrity_fixture_table';
        }
        return $sql;
    };
    $worker = new GML_Integrity_Worker();
    $suppress = $wpdb->suppress_errors( true );
    add_filter( 'query', $filter );
    try { $worker->process_batch(); }
    finally { remove_filter( 'query', $filter ); $wpdb->suppress_errors( $suppress ); }
    $q = $wpdb->get_row( "SELECT status,attempts FROM $queue WHERE id=$id" );
    $stored = $wpdb->get_var( $wpdb->prepare( "SELECT translated_text FROM $index WHERE source_hash=%s", $hash ) );
    $sample = get_option( GML_Queue_Processor::SAMPLE_OPTION, [] );
    $calls = GML_Integrity_Worker::$calls;
    $ok = $injected || in_array( $case, [ 'success','mismatch' ], true );
    if ( in_array( $case, [ 'recover','claim','tm' ], true ) ) {
        $ok = $ok && !$calls && $q->status === 'pending' && !$q->attempts && $sample === [ $id ]
            && $stored === ( $case === 'tm' ? 'Manual fixture' : null );
    } elseif ( $case === 'replaced' ) {
        $ok = $ok && $calls === 1 && $q->status === 'completed' && $sample === [ $id + 90000000 ];
    } elseif ( $case === 'changed' ) {
        $ok = $ok && !$calls && $q->status === 'failed' && (int) $q->attempts === 3 && $stored === null;
    } elseif ( $case === 'old_source' ) {
        $ok = !$calls && $q->status === 'pending' && $stored === null && $sample === $sample_ids;
        update_option( 'gml_source_lang', 'en' );
    } elseif ( $case === 'partial' ) {
        $ok = $ok && !$calls && $q->status === 'pending' && $stored === null && $sample === $sample_ids
            && $wpdb->get_var( "SELECT status FROM $queue WHERE id=" . $sample_ids[1] ) === 'failed';
        $wpdb->delete( $queue, [ 'id'=>$sample_ids[1] ] );
    } elseif ( $case === 'mismatch' ) {
        $ok = $ok && !$calls && $q->status === 'failed' && $stored === null;
    } else {
        $ok = $ok && $calls === 1 && $q->status === 'completed' && $stored === 'Synthetic result'
            && $sample === ( $case === 'count' ? [ $id ] : [] );
    }
    echo ( $ok ? 'PASS' : 'FAIL' ) . ": $case calls=$calls status=$q->status sample=" . count( (array) $sample ) . "\n";
    if ( ! $ok ) $errors[] = $case;
    if ( $ok && in_array( $case, [ 'recover','claim','tm','count','old_source','partial' ], true ) ) {
        $worker->process_batch();
        gml_db_assert( GML_Integrity_Worker::$calls === ( $case === 'tm' ? 0 : 1 )
            && $wpdb->get_var( "SELECT status FROM $queue WHERE id=$id" ) === 'completed'
            && ! get_option( GML_Queue_Processor::SAMPLE_OPTION, [] ), $case . ' recovers without duplicate request' );
    }
    $wpdb->delete( $queue, [ 'id'=>$id ] );
    $wpdb->delete( $index, [ 'source_hash'=>$hash ] );
}
// A retry sample belongs to one source/target pair. An old-language row
// would otherwise occupy the only sample slot without ever being runnable.
update_option( 'gml_languages', [ [ 'code'=>'ga', 'enabled'=>true ], [ 'code'=>'en', 'enabled'=>true ] ] );
update_option( GML_Translation_Queue_Scope::NORMAL_OPTION, 1, false );
update_option( 'gml_translation_paused', false, false );
$fixture = static function( $source, $target, $priority, $message = '' ) use ( $wpdb, $queue ) {
    $text = 'Synthetic limited retry ' . wp_generate_uuid4();
    $hash = md5( $text );
    $resource = GML_Resource_Identity::from_parts( 'post', random_int( 701000000, 799999999 ), '', 'page', home_url( '/retry-' . $hash . '/' ), 'r1' );
    gml_db_assert( GML_Resource_Manifest_Store::save_complete( $resource, [ [ 'hash'=>$hash, 'text'=>$text, 'context_type'=>'text' ] ] ), 'retry fixture inventory' );
    $row = [ 'source_hash'=>$hash, 'source_text'=>$text, 'source_lang'=>$source, 'target_lang'=>$target, 'context_type'=>'text' ];
    if ( $message ) gml_db_assert( GML_Translation_Memory::upsert( $row + [ 'status'=>'manual', 'translated_text'=>'Existing manual' ] ), 'candidate has saved human translation' );
    $wpdb->insert( $queue, $row + [ 'priority'=>$priority, 'status'=>'failed', 'attempts'=>3, 'error_message'=>$message, 'created_at'=>current_time( 'mysql' ) ] );
    gml_db_assert( $wpdb->insert_id > 0, 'failed retry fixture' );
    return (int) $wpdb->insert_id;
};
$old = $fixture( 'fr', 'ga', 1000 );
$same = $fixture( 'en', 'en', 1000 );
$candidate = $fixture( 'en', 'ga', 990, '[candidate_ready] Candidate requires explicit review.' );
$current = $fixture( 'en', 'ga', 900 );
$failed = static function( $id ) use ( $wpdb, $queue ) {
    return (bool) $wpdb->get_var( "SELECT id FROM $queue WHERE id=$id AND status='failed' AND attempts=3" );
};
$check = static function( $ok, $label ) use ( &$errors ) {
    echo ( $ok ? 'PASS' : 'FAIL' ) . ": $label\n";
    if ( ! $ok ) $errors[] = $label;
};
$owner = GML_Atomic_Option_Lock::acquire( GML_Queue_Processor::LOCK_OPTION, 30 );
gml_db_assert( $owner !== '', 'provider lease held by another owner' );
try {
    $check( ! GML_Queue_Processor::retry_failed( 'ga', 1 ) && ! get_option( GML_Queue_Processor::SAMPLE_OPTION )
        && $failed( $current ) && $failed( $old ) && $failed( $candidate ), 'busy worker excludes sample mutation' );
} finally { GML_Atomic_Option_Lock::release( GML_Queue_Processor::LOCK_OPTION, $owner ); }
$check( ! GML_Queue_Processor::retry_failed( 'en', 1 ) && $failed( $same ), 'source language cannot be its own retry target' );
$filter = static function( $sql ) use ( $wpdb ) {
    if ( preg_match( '/^(INSERT|UPDATE)/i', $sql ) && strpos( $sql, $wpdb->options ) !== false && strpos( $sql, GML_Queue_Processor::SAMPLE_OPTION ) !== false ) {
        return 'SELECT id FROM missing_retry_marker_fixture';
    }
    return $sql;
};
$suppress = $wpdb->suppress_errors( true );
add_filter( 'query', $filter );
try { $count = GML_Queue_Processor::retry_failed( 'ga', 1 ); }
finally { remove_filter( 'query', $filter ); $wpdb->suppress_errors( $suppress ); }
$check( ! $count && $failed( $current ) && $failed( $old ) && ! get_option( GML_Queue_Processor::SAMPLE_OPTION ), 'failed sample marker cannot turn failed rows into ordinary work' );
class GML_Integrity_Boundary_Worker extends GML_Integrity_Worker {
    public static $count = 0;
    protected static function acquire_process_lock() {
        // Another admin submits a limited sample between the first guard
        // and lease acquisition. Scheduling has not unpaused it yet.
        self::$count = GML_Queue_Processor::retry_failed( 'ga', 1 );
        return parent::acquire_process_lock();
    }
}
GML_Integrity_Worker::$calls = 0;
( new GML_Integrity_Boundary_Worker() )->process_batch();
$check( GML_Integrity_Boundary_Worker::$count === 1 && get_option( GML_Queue_Processor::SAMPLE_OPTION ) === [ $current ]
    && GML_Translation_Queue_Scope::sample_paused() && ! GML_Integrity_Worker::$calls && $failed( $old )
    && $wpdb->get_var( "SELECT status FROM $queue WHERE id=$current" ) === 'pending', 'worker rereads the paused sample under lease and selects only current-source retries' );
$check( $failed( $candidate ) && strpos( $wpdb->get_var( "SELECT error_message FROM $queue WHERE id=$candidate" ), '[candidate_ready]' ) === 0,
    'sample reconciliation retains a waiting candidate' );
$check( GML_Translation_Controls::resume_sample() === true, 'sample can be resumed explicitly' );
( new GML_Integrity_Worker() )->process_batch();
$check( GML_Integrity_Worker::$calls === 1 && ! get_option( GML_Queue_Processor::SAMPLE_OPTION )
    && $wpdb->get_var( "SELECT status FROM $queue WHERE id=$current" ) === 'completed' && $failed( $old ) && $failed( $candidate ), 'approved current retry completes once and releases the slot' );
foreach ( [ $old, $same, $candidate, $current ] as $id ) {
    $hash = $wpdb->get_var( "SELECT source_hash FROM $queue WHERE id=$id" );
    $wpdb->delete( $queue, [ 'id'=>$id ] );
    $wpdb->delete( $index, [ 'source_hash'=>$hash ] );
}
GML_Translation_Controls::pause();
delete_option( GML_Queue_Processor::SAMPLE_OPTION );
gml_db_assert( $GLOBALS['gml_test_http_calls'] === 0, 'no outbound requests' );
gml_db_assert( !$errors, 'worker protects items during ' . implode( ', ', $errors ) );
