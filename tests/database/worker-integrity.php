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
foreach ( [ 'recover', 'claim', 'changed', 'tm', 'count', 'mismatch', 'old_source', 'partial', 'success' ] as $case ) {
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
        if ( $case === 'partial' && $claim ) {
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
GML_Translation_Controls::pause();
delete_option( GML_Queue_Processor::SAMPLE_OPTION );
gml_db_assert( $GLOBALS['gml_test_http_calls'] === 0, 'no outbound requests' );
gml_db_assert( !$errors, 'worker protects items during ' . implode( ', ', $errors ) );
