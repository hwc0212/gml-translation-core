<?php
/** Interleave a second editor, cron, failing local storage and explicit one-item work. */
require __DIR__ . '/bootstrap.php';
wp_set_current_user( 1 );
gml_db_assert( true === GML_Installer::activate(), 'dispatch fixture ready' );
$queue = $wpdb->prefix . 'gml_queue';
$tm = $wpdb->prefix . 'gml_index';
$marker = GML_Queue_Processor::SAMPLE_OPTION;
$pause = GML_Translation_Queue_Scope::SAMPLE_PAUSED_OPTION;
$normal = GML_Translation_Queue_Scope::NORMAL_OPTION;
$global = 'gml_translation_paused';
$job = GML_Manual_Translation::JOB;
$epoch = GML_Resource_Manifest_Manager::GLOBAL_OPTION;
$before = [];
$opts = [ $global=>1, $normal=>0, $pause=>1, 'gml_source_lang'=>'en',
    'gml_languages'=>[ [ 'code'=>'it', 'enabled'=>true ] ], 'gml_translation_engine'=>'gemini',
    'gml_ai_translation_enabled'=>1, 'gml_multilingual_enabled'=>1, $epoch=>17 ];
foreach ( array_merge( array_keys( $opts ), [ $marker, $job, GML_Queue_Processor::CIRCUIT_OPTION, GML_Queue_Processor::BACKOFF_OPTION ] ) as $key ) {
    $before[$key] = get_option( $key, null );
    delete_option( $key );
}
foreach ( $opts as $key=>$v ) update_option( $key, $v, false );
GML_Gemini_API::save_api_key( 'synthetic-local-guard', 'gemini' );
class GML_Dispatch_Test_Worker extends GML_Queue_Processor {
    const RUN_BATCHES = 1;
    public static $calls = 0;
    public static $on_call;
    public static $failure = [];
    protected function create_api() {
        return new class {
            public function get_last_error() { return GML_Dispatch_Test_Worker::$failure; }
            public function translate_batch( $texts, $source, $target, $type ) {
                GML_Translation_Budget::reserve_worker_request( 100, 1024 );
                GML_Dispatch_Test_Worker::$calls++;
                if ( GML_Dispatch_Test_Worker::$calls === 1 ) call_user_func( GML_Dispatch_Test_Worker::$on_call );
                return [ 'Risultato automatico' ];
            }
        };
    }
}
$worker = new GML_Dispatch_Test_Worker();
$errors = [];
$check = static function( $ok, $label ) use ( &$errors ) {
    echo ( $ok ? 'PASS: ' : 'FAIL: ' ) . $label . "\n";
    if ( ! $ok ) $errors[] = $label;
};
foreach ( [ 'pause', 'generation', 'candidate-generation', 'before-send', 'fallback', 'late-candidate', 'rollback', 'normal' ] as $case ) {
    delete_option( $job );
    delete_option( $marker );
    foreach ( $opts as $key=>$v ) update_option( $key, $v, false );
    $text = 'Review dispatch limits ' . wp_generate_uuid4();
    $hash = md5( $text );
    $r = GML_Resource_Identity::from_parts( 'post', random_int( 810000000, 890000000 ), '', 'page', home_url( '/fixture-'.$hash.'/' ), 'r1' );
    gml_db_assert( GML_Resource_Manifest_Store::save_complete( $r, [ [ 'hash'=>$hash,'text'=>$text,'context_type'=>'text' ] ] ), 'current inventory' );
    $fields = [ 'source_hash'=>$hash,'source_text'=>$text,'source_lang'=>'en','target_lang'=>'it','context_type'=>'text' ];
    gml_db_assert( 1 === $wpdb->insert( $queue, $fields + [ 'created_at'=>current_time('mysql'), 'status'=>'pending' ] ), 'queue item' );
    $id = (int) $wpdb->insert_id;
    $candidate_key = 'gml_translation_candidate_' . $id;
    if ( in_array( $case, [ 'candidate-generation', 'late-candidate' ], true ) ) {
        gml_db_assert( GML_Translation_Memory::upsert( $fields + [ 'status'=>'manual', 'translated_text'=>'Testo umano' ] ), 'human seed' );
    }
    $proof = GML_Manual_Translation::token( GML_Manual_Translation::snapshot( $id ) );
    if ( $case === 'pause' ) {
        update_option( $marker, [ (string) $id ] );
        $sample = GML_Translation_Controls::sample_status();
        GML_Queue_Processor::unschedule_cron();
        $switch = static function() {
            update_option( 'gml_ai_translation_enabled', 0, false );
            return true;
        };
        add_filter( 'pre_schedule_event', $switch );
        try { $resume = GML_Translation_Controls::resume_sample( $sample['snapshot'] ); }
        finally { remove_filter( 'pre_schedule_event', $switch ); }
        $check( is_wp_error( $resume ) && get_option( $global ) && get_option( $pause ) && ! get_option( 'gml_ai_translation_enabled' ),
            'disabling AI during scheduling retains the paused sample' );
    } elseif ( $case === 'late-candidate' ) {
        $new = [ 'text'=>'Subsequent proposal', 'snapshot'=>'later' ];
        $inject = static function( $sql ) use ( $wpdb, $candidate_key, $new, $queue, $id, &$injected ) {
            if ( ! $injected && strpos( $sql, 'DELETE FROM' ) === 0 && strpos( $sql, $candidate_key ) !== false ) {
                $injected = true;
                $wpdb->update( $wpdb->options, [ 'option_value'=>maybe_serialize( $new ) ], [ 'option_name'=>$candidate_key ] );
                $wpdb->update( $queue, [ 'status'=>'failed','error_message'=>'[candidate_ready] New review.' ], [ 'id'=>$id ] );
            }
            return $sql;
        };
        update_option( $candidate_key, [ 'text'=>'Earlier proposal', 'snapshot'=>$proof ], false );
        $injected = false;
        add_filter( 'query', $inject );
        try { $saved = GML_Manual_Translation::save_manual( $id, $proof, 'Edizione umana' ); }
        finally { remove_filter( 'query', $inject ); }
        wp_cache_delete( $candidate_key, 'options' );
        $check( $saved && $injected && get_option( $candidate_key ) === $new
            && $wpdb->get_var( "SELECT status FROM $queue WHERE id=$id" ) === 'failed', 'late proposal and its review marker survive earlier cleanup' );
    } else {
        $accepted = GML_Manual_Translation::request( $id, $proof );
        gml_db_assert( ! is_wp_error( $accepted ), 'explicit request accepted' );
        GML_Dispatch_Test_Worker::$calls = 0;
        GML_Dispatch_Test_Worker::$failure = [];
        $seen = false;
        GML_Dispatch_Test_Worker::$on_call = static function() use ( $case, $id, $proof, $wpdb, $epoch ) {
            if ( strpos( $case, 'generation' ) !== false ) {
                // Model another connection changing the DB while the WP option cache is warm.
                $wpdb->update( $wpdb->options, [ 'option_value'=>'18' ], [ 'option_name'=>$epoch ] );
            }
            if ( $case === 'fallback' ) {
                gml_db_assert( GML_Manual_Translation::save_manual( $id, $proof, 'Testo umano' ), 'human edit before fallback' );
                throw new RuntimeException( 'Incomplete mapping in batch' );
            }
            if ( $case === 'rollback' ) {
                GML_Dispatch_Test_Worker::$failure = [ 'code'=>'protected_term', 'item_index'=>0 ];
                throw new RuntimeException( 'Protected term mismatch' );
            }
        };
        $interleave = static function( $v ) use ( $case, $id, $proof, &$seen ) {
            if ( $case === 'before-send' && ! $seen ) {
                $seen = true;
                gml_db_assert( GML_Manual_Translation::save_manual( $id, $proof, 'Testo umano' ), 'human edit between claim and dispatch' );
            }
            return $v;
        };
        $fault = static function( $sql ) use ( $queue, $case, &$seen ) {
            if ( $case === 'rollback' && ! $seen && strpos( $sql, 'UPDATE' ) === 0 && strpos( $sql, $queue ) !== false
                && strpos( $sql, 'error_message' ) !== false ) {
                $seen = true;
                return 'SELECT id FROM missing_failure_fixture';
            }
            return $sql;
        };
        add_filter( 'pre_update_option_gml_translation_last_batch', $interleave );
        $quiet = $wpdb->suppress_errors( true );
        add_filter( 'query', $fault );
        try { $worker->process_batch(); }
        finally {
            remove_filter( 'query', $fault );
            remove_filter( 'pre_update_option_gml_translation_last_batch', $interleave );
            $wpdb->suppress_errors( $quiet );
        }
        $worker->process_batch();
        $stored = $wpdb->get_var( $wpdb->prepare( "SELECT translated_text FROM $tm WHERE source_hash=%s", $hash ) );
        $calls = GML_Dispatch_Test_Worker::$calls;
        $state = GML_Manual_Translation::job()['state'];
        echo "OBS $case calls=$calls state=$state\n";
        if ( strpos( $case, 'generation' ) !== false ) {
            $check( $state === 'failed' && ! get_option( $candidate_key ) && $stored === ( $case === 'generation' ? null : 'Testo umano' ), 'outdated global generation blocked ' . $case );
        } elseif ( $case === 'fallback' || $case === 'before-send' ) {
            $check( $stored === 'Testo umano' && $state === 'failed' && $calls === ( $case === 'fallback' ? 1 : 0 ), 'manual edit stops next provider call ' . $case );
        } elseif ( $case === 'rollback' ) {
            $check( $seen && $calls === 1 && $state === 'failed' && $stored === null, 'failed terminal write must not retry a dispatched request' );
        } else $check( $state === 'saved' && $stored === 'Risultato automatico' && $calls === 1, 'ordinary explicit completion' );
    }
    delete_option( $candidate_key );
    $wpdb->delete( $queue, [ 'id'=>$id ] );
    $wpdb->delete( $tm, [ 'source_hash'=>$hash ] );
    wp_cache_delete( $epoch, 'options' );
    delete_option( GML_Queue_Processor::CIRCUIT_OPTION );
    delete_option( GML_Queue_Processor::BACKOFF_OPTION );
}
foreach ( $before as $key=>$v ) {
    if ( $v === null ) delete_option( $key ); else update_option( $key, $v );
}
gml_db_assert( !$GLOBALS['gml_test_http_calls'], 'no external HTTP' );
gml_db_assert( !$errors, 'explicit dispatch and review boundaries' );
