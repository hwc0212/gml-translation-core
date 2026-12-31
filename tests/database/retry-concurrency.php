<?php
/** Repeat a registration with the same IDs and interleave provider callbacks with administration. */
require __DIR__ . '/bootstrap.php';
wp_set_current_user( 1 );
gml_db_assert( true === GML_Installer::activate(), 'retry concurrency fixture ready' );
$queue = $wpdb->prefix . 'gml_queue';
$index = $wpdb->prefix . 'gml_index';
$marker = GML_Queue_Processor::SAMPLE_OPTION;
$normal = GML_Translation_Queue_Scope::NORMAL_OPTION;
$pause = GML_Translation_Queue_Scope::SAMPLE_PAUSED_OPTION;
$global = 'gml_translation_paused';
$job = GML_Manual_Translation::JOB;
$langs = [ [ 'code'=>'it', 'enabled'=>true ] ];
$keys = [ $marker, $pause, $normal, $global, $job, GML_Queue_Processor::CIRCUIT_OPTION, GML_Queue_Processor::BACKOFF_OPTION,
    'gml_source_lang','gml_languages','gml_translation_pause_reason','gml_translation_engine','gml_ai_translation_enabled','gml_multilingual_enabled' ];
$before = [];
foreach ( $keys as $key ) { $before[$key] = get_option( $key, null ); delete_option( $key ); }
foreach ( [ 'gml_multilingual_enabled'=>1, 'gml_ai_translation_enabled'=>1, 'gml_source_lang'=>'en',
    'gml_languages'=>$langs, 'gml_translation_engine'=>'gemini', $global=>1, $pause=>1, $normal=>0 ] as $key=>$v ) update_option( $key, $v );
GML_Gemini_API::save_api_key( 'isolated-retry-concurrency', 'gemini' );
class GML_Interleaved_Worker extends GML_Queue_Processor {
    const RUN_BATCHES = 1;
    public static $calls = 0;
    public static $during;
    protected function create_api() {
        return new class {
            public function translate_batch( $texts, $source, $target, $type ) {
                GML_Interleaved_Worker::$calls++;
                if ( GML_Interleaved_Worker::$during ) call_user_func( GML_Interleaved_Worker::$during );
                return [ 'Nuovo risultato' ];
            }
        };
    }
}
$errors = [];
$check = static function( $ok, $label ) use ( &$errors ) {
    echo ( $ok ? 'PASS' : 'FAIL' ) . ": $label\n";
    if ( ! $ok ) $errors[] = $label;
};
$make = static function() use ( $wpdb, $queue ) {
    $text = 'Sample control fixture ' . wp_generate_uuid4();
    $hash = md5( $text );
    $resource = GML_Resource_Identity::from_parts( 'post', random_int( 801000000, 899999999 ), '', 'page', home_url( '/race-'.$hash.'/' ), 'r1' );
    gml_db_assert( GML_Resource_Manifest_Store::save_complete( $resource, [ [ 'hash'=>$hash,'text'=>$text,'context_type'=>'text' ] ] ), 'current source' );
    $row = [ 'source_hash'=>$hash, 'source_text'=>$text, 'source_lang'=>'en', 'target_lang'=>'it', 'context_type'=>'text' ];
    gml_db_assert( 1 === $wpdb->insert( $queue, $row + [ 'status'=>'failed', 'priority'=>999, 'attempts'=>3, 'created_at'=>current_time('mysql') ] ), 'queue fixture' );
    return [ (int) $wpdb->insert_id, $row ];
};
$admin = static function( $action, $token ) {
    $_REQUEST = [ 'gml_translation_nonce'=>wp_create_nonce( 'gml_translation_action' ) ];
    return GML_Translation_Controls::handle_request( [ 'gml_global_action'=>$action, 'gml_sample_snapshot'=>$token ] );
};
$get = static function( $id ) use ( $wpdb, $queue ) { return $wpdb->get_row( "SELECT * FROM $queue WHERE id=$id" ); };
$token = static function() { return GML_Translation_Controls::sample_status()['snapshot']; };
list( $id, $row ) = $make();
gml_db_assert( GML_Queue_Processor::retry_failed( 'it', 1, $first ) === 1 && get_option( $marker ) === [ $id ], 'first limited sample registered' );
update_option( 'gml_source_lang', 'fr' );
$blocked = $token();
gml_db_assert( true === $admin( 'restore_sample', $blocked ), 'first sample released' );
update_option( 'gml_source_lang', 'en' );
gml_db_assert( GML_Queue_Processor::retry_failed( 'it', 1, $second ) === 1 && get_option( $marker ) === [ $id ], 'identical ids registered again' );
$stale = $admin( 'resume_sample', $first );
$check( $first !== $second && is_wp_error( $stale ) && get_option( $global ), 'prior confirmation cannot unpause a later registration of the same IDs' );
update_option( $global, 1 ); update_option( $pause, 1 );
update_option( 'gml_source_lang', 'fr' );
$stale = $admin( 'restore_sample', $blocked );
$check( is_wp_error( $stale ) && $get( $id )->status === 'pending' && get_option( $marker ), 'old release cannot cancel a later registration' );
update_option( $marker, [ $id ] );
$wpdb->update( $queue, [ 'status'=>'pending', 'attempts'=>1 ], [ 'id'=>$id ] );
update_option( $job, [ 'state'=>'waiting', 'id'=>$id, 'expires'=>time()-30 ] );
$reject_commit = static function( $sql ) { return $sql === 'COMMIT' ? 'SELECT id FROM missing_retry_commit' : $sql; };
$was = $wpdb->suppress_errors( true );
add_filter( 'query', $reject_commit );
try { $failure = $admin( 'restore_sample', $token() ); }
finally { remove_filter( 'query', $reject_commit ); $wpdb->suppress_errors( $was ); }
$check( is_wp_error( $failure ) && GML_Manual_Translation::job()['state'] === 'waiting'
    && $get( $id )->status === 'pending' && get_option( $marker ) === [ $id ], 'release failure rolls back expired job and sample together' );
$result = $admin( 'restore_sample', $token() );
$check( true === $result && $get( $id )->status === 'failed' && (int) $get( $id )->attempts === 1 && !get_option( $marker )
    && GML_Manual_Translation::job()['state'] === 'failed' && get_option( $global ), 'expired overlapping job cannot deadlock release on a paused site' );
$wpdb->delete( $queue, [ 'id'=>$id ] );
delete_option( $marker );
update_option( 'gml_source_lang', 'en' );
// Malformed active job must not be coerced to a live queue ID.
list( $id, $row ) = $make();
$wpdb->update( $queue, [ 'status'=>'processing', 'attempts'=>1 ], [ 'id'=>$id ] );
foreach ( [ [ 'id'=>$id . 'x', 'expires'=>time()+60 ], [ 'id'=>$id, 'expires'=>'invalid' ] ] as $invalid ) {
    $bad = [ 'state'=>'generating' ] + $invalid;
    update_option( $job, $bad, false );
    $lease = GML_Atomic_Option_Lock::acquire( GML_Queue_Processor::LOCK_OPTION, 30 );
    try {
        $read = $lease ? GML_Manual_Translation::leased_request( $seen ) : false;
        $check( is_wp_error( $read ) && $read->get_error_code() === 'manual_job_read'
            && get_option( $job ) === $bad && $get( $id )->status === 'processing' && (int) $get( $id )->attempts === 1,
            'unreadable generating metadata leaves job and queue untouched' );
    } finally {
        if ( $lease ) GML_Atomic_Option_Lock::release( GML_Queue_Processor::LOCK_OPTION, $lease );
        $wpdb->update( $queue, [ 'status'=>'processing', 'attempts'=>1 ], [ 'id'=>$id ] );
    }
}
delete_option( $job );
$wpdb->delete( $queue, [ 'id'=>$id ] );
$worker = new GML_Interleaved_Worker();
foreach ( [ 'schedule', 'dispatch_write', 'disabled', 'stale_job', 'human', 'human_existing', 'expired', 'save_job', 'save_queue', 'interrupted', 'legacy_interrupted', 'cold_config', 'candidate_disabled', 'replaced_error' ] as $case ) {
    update_option( 'gml_languages', $langs );
    delete_option( $job );
    list( $id, $row ) = $make();
    if ( in_array( $case, [ 'human_existing','candidate_disabled' ], true ) ) gml_db_assert( GML_Translation_Memory::upsert( $row + [ 'status'=>'manual','translated_text'=>'Previous human' ] ), 'manual seed' );
    $proof = GML_Manual_Translation::token( GML_Manual_Translation::snapshot( $id ) );
    if ( $case === 'schedule' ) {
        GML_Queue_Processor::unschedule_cron();
        add_filter( 'pre_schedule_event', '__return_false' );
    }
    $result = GML_Manual_Translation::request( $id, $proof );
    if ( $case === 'schedule' ) {
        remove_filter( 'pre_schedule_event', '__return_false' );
        $check( is_wp_error( $result ) && !get_option( $job ) && $get( $id )->status === 'failed', 'unschedulable request does not leave an accepted job' );
    } else {
        gml_db_assert( !is_wp_error( $result ), 'explicit request accepted' );
        GML_Interleaved_Worker::$calls = 0;
        $next = [];
        GML_Interleaved_Worker::$during = static function() use ( $case, $id, $proof, $job, &$next ) {
            if ( $case === 'cold_config' ) {
                global $wpdb;
                // Simulate another request switching routing while this request has a warm WP option.
                $wpdb->update( $wpdb->options, [ 'option_value'=>maybe_serialize( [ [ 'code'=>'it','enabled'=>false ] ] ) ], [ 'option_name'=>'gml_languages' ] );
            }
            if ( in_array( $case, [ 'disabled','candidate_disabled' ], true ) ) update_option( 'gml_languages', [ [ 'code'=>'it','enabled'=>false ] ] );
            if ( $case === 'human' || $case === 'human_existing' ) {
                gml_db_assert( GML_Manual_Translation::save_manual( $id, $proof, 'Scelta umana' ), 'concurrent manual edit saved' );
            }
            if ( in_array( $case, [ 'stale_job','expired','replaced_error' ], true ) ) {
                $next = GML_Manual_Translation::job();
                if ( $case === 'expired' ) $next['expires'] = time()-1;
                else { $next['actor'] = 88; $next['state'] = 'accepted'; }
                update_option( $job, $next, false );
                if ( $case === 'replaced_error' ) throw new RuntimeException( 'Provider configuration changed' );
            }
        };
        $injected = false;
        if ( in_array( $case, [ 'interrupted','legacy_interrupted' ], true ) ) {
            $job_before = GML_Manual_Translation::job();
            $job_before['state'] = 'generating';
            if ( $case === 'interrupted' ) $job_before['dispatch'] = wp_generate_uuid4();
            update_option( $job, $job_before );
            $wpdb->update( $queue, [ 'status'=>'processing' ], [ 'id'=>$id ] );
        }
        $fault = static function( $sql ) use ( $job, $case, $queue, &$injected ) {
            if ( strpos( $sql, 'UPDATE ' ) === 0 && (
                ( $case === 'save_job' && strpos( $sql, 'LEFT JOIN' ) === false && strpos( $sql, $job ) !== false && strpos( $sql, 'saved' ) !== false ) ||
                ( $case === 'save_queue' && strpos( $sql, $queue ) !== false && strpos( $sql, "'completed'" ) !== false )
            ) ) {
                $injected = true;
                return 'SELECT id FROM missing_explicit_save_fixture';
            }
            if ( $case === 'dispatch_write' && strpos( $sql, 'UPDATE ' ) === 0 && strpos( $sql, $job ) !== false && strpos( $sql, 'generating' ) !== false ) {
                $injected = true;
                return 'SELECT id FROM missing_dispatch_fixture';
            }
            return $sql;
        };
        $was = $wpdb->suppress_errors( true ); add_filter( 'query', $fault );
        try { $worker->process_batch(); }
        finally { remove_filter( 'query', $fault ); $wpdb->suppress_errors( $was ); }
        $tm = $wpdb->get_row( $wpdb->prepare( "SELECT status,translated_text FROM $index WHERE source_hash=%s", $row['source_hash'] ) );
        $q = $get( $id );
        $current = GML_Manual_Translation::job();
        $calls = GML_Interleaved_Worker::$calls;
        echo "OBS $case calls=$calls state={$current['state']} queue=$q->status attempts=$q->attempts tm=".($tm->status ?? 'none')."\n";
        if ( $case === 'dispatch_write' ) {
            $check( $injected && !$calls && !$tm && $q->status === 'pending', 'failed dispatch-state write yields before provider I/O' );
            $worker->process_batch();
            $check( GML_Interleaved_Worker::$calls === 1 && $get( $id )->status === 'completed', 'dispatch recovers once after storage repair' );
        } elseif ( in_array( $case, [ 'interrupted','legacy_interrupted' ], true ) ) {
            $check( !$tm && !$calls && $q->status === 'failed' && $current['state'] === 'failed', 'abandoned dispatch needs review before reissue' );
        } elseif ( in_array( $case, [ 'save_job','save_queue' ], true ) ) {
            $worker->process_batch();
            $check( $injected && !$tm && $q->status === 'failed' && $current['state'] === 'failed' && GML_Interleaved_Worker::$calls === 1, 'job, queue and translation roll back together '.$case );
        } elseif ( $case === 'candidate_disabled' ) {
            $check( $tm && $tm->translated_text === 'Previous human' && !get_option( 'gml_translation_candidate_'.$id ) && $current['state'] === 'failed', 'disabled target receives no new candidate' );
        } elseif ( in_array( $case, [ 'disabled','cold_config' ], true ) ) $check( !$tm && $current['state'] === 'failed', 'disabled target cannot accept a late automatic translation' );
        elseif ( in_array( $case, [ 'stale_job','replaced_error' ], true ) ) $check( !$tm && $next === $current && $q->status === 'processing', 'a successor request with the same ID retains its state' );
        elseif ( $case === 'expired' ) $check( !$tm && $q->status === 'failed' && (int) $q->attempts === 3 && $current['state'] === 'failed', 'expired retirement is not overwritten by generic failure handling' );
        else $check( $tm && $tm->status === 'manual' && $tm->translated_text === 'Scelta umana' && !get_option( 'gml_translation_candidate_'.$id ), 'human edit wins '.$case );
    }
    wp_cache_delete( 'gml_languages', 'options' );
    wp_cache_delete( 'alloptions', 'options' );
    delete_option( 'gml_translation_candidate_'.$id );
    $wpdb->delete( $queue, [ 'id'=>$id ] );
    $wpdb->delete( $index, [ 'source_hash'=>$row['source_hash'] ] );
}
// Administrative Pause must follow the registration, while allowing progress
// inside the same running sample and an in-flight worker lease.
update_option( 'gml_languages', $langs );
delete_option( $job );
delete_option( $marker );
update_option( $global, 0 );
update_option( $normal, 0 );
update_option( $pause, 0 );
list( $id, $row ) = $make();
$wpdb->update( $queue, [ 'status'=>'pending', 'attempts'=>0 ], [ 'id'=>$id ] );
update_option( $marker, [ $id ] );
$view = GML_Translation_Controls::sample_status();
$old_pause = $view['pause_snapshot'] ?? $view['snapshot'];
delete_option( $marker );
update_option( $marker, [ $id ] );
$check( is_wp_error( $admin( 'pause_sample', $old_pause ) ) && !get_option( $pause ), 'stale pause cannot stop a replacement sample' );
update_option( $pause, 0 );
$view = GML_Translation_Controls::sample_status();
$now_pause = $view['pause_snapshot'] ?? $view['snapshot'];
if ( class_exists( 'GML_Admin_Settings' ) ) {
    $admin_page = ( new ReflectionClass( 'GML_Admin_Settings' ) )->newInstanceWithoutConstructor();
    $render = new ReflectionMethod( $admin_page, 'render_translations_tab' );
    $render->setAccessible( true );
    ob_start();
    $render->invoke( $admin_page );
    $html = ob_get_clean();
    $check( strpos( $html, 'value="pause_sample"' ) !== false && strpos( $html, 'value="'.$now_pause.'"' ) !== false,
        'running sample form carries its pause confirmation' );
}
$wpdb->update( $queue, [ 'status'=>'processing' ], [ 'id'=>$id ] );
$owner = GML_Atomic_Option_Lock::acquire( GML_Queue_Processor::LOCK_OPTION, 60 );
try {
    $check( $owner && true === $admin( 'pause_sample', $now_pause ) && get_option( $pause ), 'pause remains effective during work in the same sample' );
    update_option( $pause, 0 );
    $swap = static function( $sql ) use ( $wpdb, $marker, $id ) {
        if ( strpos( $sql, 'INSERT INTO ' . $wpdb->options ) === 0 && strpos( $sql, 'm.option_id=' ) !== false ) {
            delete_option( $marker );
            update_option( $marker, [ $id ] );
        }
        return $sql;
    };
    add_filter( 'query', $swap );
    try { $late = $admin( 'pause_sample', $now_pause ); }
    finally { remove_filter( 'query', $swap ); }
    $check( is_wp_error( $late ) && !get_option( $pause ), 'replacement during pause write keeps its own settings' );
} finally { GML_Atomic_Option_Lock::release( GML_Queue_Processor::LOCK_OPTION, $owner ); }
$wpdb->delete( $queue, [ 'id'=>$id ] );
foreach ( $before as $key=>$value ) { if ( $value === null ) delete_option( $key ); else update_option( $key, $value ); }
gml_db_assert( !$GLOBALS['gml_test_http_calls'], 'no external HTTP calls' );
gml_db_assert( !$errors, 'retry and explicit concurrency boundaries' );
