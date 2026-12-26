<?php
/** A single-item request must never overwrite another administrator's job or fall through to automatic saving. */
require __DIR__ . '/bootstrap.php';
wp_set_current_user( 1 );
gml_db_assert( GML_Installer::activate() === true, 'explicit request schema available' );
update_option( 'gml_multilingual_enabled', true );
update_option( 'gml_ai_translation_enabled', true );
update_option( 'gml_translation_paused', true );
update_option( 'gml_source_lang', 'en' );
update_option( 'gml_languages', [ [ 'code'=>'it', 'enabled'=>true ] ] );
update_option( 'gml_translation_engine', 'gemini' );
GML_Gemini_API::save_api_key( 'isolated-explicit-fixture', 'gemini' );
delete_option( GML_Queue_Processor::CIRCUIT_OPTION );
delete_option( GML_Queue_Processor::BACKOFF_OPTION );

class GML_Explicit_Integrity_Worker extends GML_Queue_Processor {
    const RUN_BATCHES = 1;
    public static $calls = 0;
    public static $expire = false;
    protected function create_api() {
        return new class {
            public function translate_batch( $texts, $source, $target, $type ) {
                GML_Explicit_Integrity_Worker::$calls++;
                if ( GML_Explicit_Integrity_Worker::$expire ) {
                    $job = GML_Manual_Translation::job();
                    $job['expires'] = time() - 1;
                    update_option( GML_Manual_Translation::JOB, $job, false );
                }
                return [ 'Testo italiano' ];
            }
        };
    }
}
$queue = $wpdb->prefix . 'gml_queue';
$index = $wpdb->prefix . 'gml_index';
$job_name = GML_Manual_Translation::JOB;
$errors = [];
foreach ( [ 'stale', 'read', 'old_source', 'expired', 'expired_row', 'pre_expired', 'pre_conflict', 'expiry_storage', 'candidate_job', 'candidate_row', 'candidate_write', 'candidate', 'missing' ] as $case ) {
    $ordinary = in_array( $case, [ 'pre_expired','pre_conflict','expiry_storage','expired_row' ], true );
    update_option( 'gml_translation_paused', ! $ordinary );
    update_option( GML_Translation_Queue_Scope::NORMAL_OPTION, (int) $ordinary );
    wp_cache_delete( $job_name, 'options' );
    delete_option( $job_name );
    $text = 'Fixture explicit source ' . wp_generate_uuid4();
    $hash = md5( $text );
    $resource = GML_Resource_Identity::from_parts( 'post', random_int( 801000000, 899999999 ), '', 'page', home_url( '/explicit-' . $hash . '/' ), 'r1' );
    $row = [ 'source_hash'=>$hash, 'source_text'=>$text, 'source_lang'=>'en', 'target_lang'=>'it', 'context_type'=>'text' ];
    gml_db_assert( GML_Resource_Manifest_Store::save_complete( $resource, [ [ 'hash'=>$hash, 'text'=>$text, 'context_type'=>'text' ] ] ), 'current fixture inventory' );
    if ( strpos( $case, 'candidate' ) === 0 ) {
        gml_db_assert( GML_Translation_Memory::upsert( $row + [ 'status'=>'manual', 'translated_text'=>'Existing manual' ] ), 'human translation present' );
    }
    $wpdb->insert( $queue, $row + [ 'status'=>'failed', 'attempts'=>3, 'created_at'=>current_time( 'mysql' ) ] );
    $id = (int) $wpdb->insert_id;
    $candidate = 'gml_translation_candidate_' . $id;
    $snapshot = GML_Manual_Translation::snapshot( $id );
    gml_db_assert( $id && $snapshot, 'explicit item snapshot' );
    if ( $case === 'old_source' ) update_option( 'gml_source_lang', 'fr' );
    $other = [ 'id'=>$id + 10000, 'state'=>'accepted', 'expires'=>time()+300 ];
    if ( $case === 'stale' ) {
        update_option( $job_name, [ 'state'=>'saved' ], false );
        GML_Manual_Translation::job();
        $wpdb->update( $wpdb->options, [ 'option_value'=>maybe_serialize( $other ) ], [ 'option_name'=>$job_name ] );
    }
    $injected = false;
    $filter = static function( $sql ) use ( $wpdb, $job_name, $candidate, $case, &$injected, $queue ) {
        if ( ( $case === 'expired_row' || $case === 'expiry_storage' || ( $case === 'candidate_row' && strpos( $sql, 'candidate_ready' ) !== false ) )
            && strpos( $sql, 'UPDATE' ) === 0 && strpos( $sql, $queue ) !== false && strpos( $sql, "'failed'" ) !== false ) {
            $injected = true;
            return 'SELECT id FROM missing_explicit_fixture_table';
        }
        if ( $case === 'candidate_job' && strpos( $sql, 'UPDATE' ) === 0 && strpos( $sql, $job_name ) !== false && strpos( $sql, 'candidate' ) !== false ) {
            $injected = true;
            return 'SELECT id FROM missing_explicit_fixture_table';
        }
        if ( ( $case === 'read' && strpos( $sql, "SELECT option_value FROM {$wpdb->options} WHERE option_name='$job_name'" ) === 0 )
            || ( $case === 'candidate_write' && strpos( $sql, 'INSERT INTO' ) === 0 && strpos( $sql, $candidate ) !== false ) ) {
            $injected = true;
            return 'SELECT id FROM missing_explicit_fixture_table';
        }
        return $sql;
    };
    GML_Explicit_Integrity_Worker::$calls = 0;
    GML_Explicit_Integrity_Worker::$expire = in_array( $case, [ 'expired', 'expired_row' ], true );
    $suppress = $wpdb->suppress_errors( true );
    add_filter( 'query', $filter );
    try {
        $result = GML_Manual_Translation::request( $id, GML_Manual_Translation::token( $snapshot ) );
        if ( ! in_array( $case, [ 'stale','read' ], true ) && ! is_wp_error( $result ) ) {
            if ( $ordinary && $case !== 'expired_row' ) {
                $accepted = GML_Manual_Translation::job();
                if ( $case === 'pre_conflict' ) $accepted['snapshot'] = str_repeat( '0', 64 );
                else $accepted['expires'] = time() - 1;
                update_option( $job_name, $accepted, false );
            }
            $worker = new GML_Explicit_Integrity_Worker();
            $worker->process_batch();
            if ( $case === 'expired_row' ) remove_filter( 'query', $filter );
            $worker->process_batch();
        }
    } finally { remove_filter( 'query', $filter ); $wpdb->suppress_errors( $suppress ); }
    wp_cache_delete( $job_name, 'options' );
    $job = GML_Manual_Translation::job();
    $tm = $wpdb->get_var( $wpdb->prepare( "SELECT translated_text FROM $index WHERE source_hash=%s", $hash ) );
    $status = $wpdb->get_var( "SELECT status FROM $queue WHERE id=$id" );
    $error = is_wp_error( $result ) ? $result->get_error_code() : '';
    $calls = GML_Explicit_Integrity_Worker::$calls;
    if ( $case === 'stale' ) $ok = $error === 'manual_busy' && $job === $other && $status === 'failed';
    elseif ( $case === 'read' ) $ok = $injected && $error === 'manual_job_read' && !$job && $status === 'failed';
    elseif ( $case === 'old_source' ) {
        $ok = $error === 'source_conflict' && !$calls && !$job && $status === 'failed';
        update_option( 'gml_source_lang', 'en' );
    }
    elseif ( $case === 'expired' ) $ok = $tm === null && $status === 'failed' && $calls === 1;
    elseif ( $case === 'expired_row' ) $ok = $injected && $calls === 1 && !$tm && $status === 'failed' && $job['state'] === 'failed';
    elseif ( $case === 'expiry_storage' ) $ok = $injected && !$calls && !$tm && $status === 'pending' && $job['state'] === 'accepted';
    elseif ( $ordinary ) $ok = !$error && !$calls && !$tm && $status === 'failed' && $job['state'] === 'failed';
    elseif ( in_array( $case, [ 'candidate_job','candidate_row','candidate_write' ], true ) ) $ok = $injected && $tm === 'Existing manual' && $status === 'failed' && ( $job['state'] ?? '' ) === 'failed' && !$error && $calls === 1 && !get_option( $candidate );
    elseif ( $case === 'candidate' ) $ok = $tm === 'Existing manual' && ( $job['state'] ?? '' ) === 'candidate' && ( get_option( $candidate )['text'] ?? '' ) === 'Testo italiano' && $calls === 1;
    else $ok = $tm === 'Testo italiano' && $status === 'completed' && $calls === 1;
    $ok = $ok && (bool) get_option( 'gml_translation_paused' ) === !$ordinary;
    echo ( $ok ? 'PASS' : 'FAIL' ) . ": $case error=$error calls=$calls status=$status state=" . ( $job['state'] ?? 'none' ) . " injected=" . (int) $injected . "\n";
    if ( !$ok ) $errors[] = $case;
    delete_option( $candidate );
    delete_option( $job_name );
    $wpdb->delete( $queue, [ 'id'=>$id ] );
    $wpdb->delete( $index, [ 'source_hash'=>$hash ] );
}
gml_db_assert( $GLOBALS['gml_test_http_calls'] === 0, 'no outbound requests' );
gml_db_assert( !$errors, 'explicit request integrity ' . implode( ', ', $errors ) );
