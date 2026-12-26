<?php
/** Same-DB upgrade and error boundaries for a limited retry retained by an old build. */
require __DIR__ . '/bootstrap.php';
wp_set_current_user( 1 );
gml_db_assert( true === GML_Installer::activate(), 'retry fixture ready' );
$queue = $wpdb->prefix . 'gml_queue';
$marker = GML_Queue_Processor::SAMPLE_OPTION;
$normal = GML_Translation_Queue_Scope::NORMAL_OPTION;
$pause = GML_Translation_Queue_Scope::SAMPLE_PAUSED_OPTION;
$global = 'gml_translation_paused';
$job = GML_Manual_Translation::JOB;
$circuit = GML_Queue_Processor::CIRCUIT_OPTION;
$lock = GML_Queue_Processor::LOCK_OPTION;
$keys = [ $marker, $pause, $normal, $global, $job, $circuit, $lock, GML_Queue_Processor::BACKOFF_OPTION, 'gml_source_lang', 'gml_languages', 'gml_translation_pause_reason', 'gml_translation_engine', 'gml_ai_translation_enabled', 'gml_multilingual_enabled' ];
$before = [];
foreach ( $keys as $key ) { $before[$key] = get_option( $key, null ); delete_option( $key ); }
foreach ( [ 'gml_multilingual_enabled'=>1, 'gml_ai_translation_enabled'=>1, 'gml_source_lang'=>'en',
    'gml_languages'=>[ [ 'code'=>'it', 'enabled'=>true ] ], 'gml_translation_engine'=>'gemini' ] as $key=>$v ) update_option( $key, $v );
GML_Gemini_API::save_api_key( 'synthetic-retry-only', 'gemini' );
class GML_Retry_Test_Worker extends GML_Queue_Processor {
    const RUN_BATCHES = 1;
    public static $calls = [];
    public static $fault = false;
    protected function create_api() {
        return new class {
            public function translate_batch( $texts, $source, $target, $type ) {
                GML_Retry_Test_Worker::$calls[] = $texts;
                if ( GML_Retry_Test_Worker::$fault ) throw new RuntimeException( 'invalid API key' );
                return array_fill( 0, count( $texts ), 'Risposta' );
            }
        };
    }
}
$worker = new GML_Retry_Test_Worker();
$ids = [];
foreach ( [ 'fr', 'en', 'en', 'en' ] as $i => $source ) {
    $text = 'Sample test ' . wp_generate_uuid4();
    if ( $i === 3 ) {
        $resource = GML_Resource_Identity::from_parts( 'post', 82990, '', 'page', home_url( '/retry-item/' ), 'r1' );
        gml_db_assert( GML_Resource_Manifest_Store::save_complete( $resource, [ [ 'hash'=>md5( $text ), 'text'=>$text, 'context_type'=>'text' ] ] ), 'ordinary item has a current reference' );
    }
    $wpdb->insert( $queue, [ 'source_hash'=>md5( $text ), 'source_text'=>$text, 'source_lang'=>$source, 'target_lang'=>'it', 'context_type'=>'text',
        'status'=>$i === 2 ? 'completed' : 'pending', 'created_at'=>current_time( 'mysql' ), 'priority'=>900-$i ] );
    $ids[] = (int) $wpdb->insert_id;
}
list( $old, $current, $done, $ordinary ) = $ids;
$status = static function( $id ) use ( $wpdb, $queue ) { return $wpdb->get_var( "SELECT status FROM $queue WHERE id=$id" ); };
$state = static function() { return GML_Translation_Controls::sample_status(); };
$report = static function( $key, $ok ) use ( &$results ) { $results[$key] = (bool) $ok; echo ( $ok ? 'PASS' : 'FAIL' ) . ": $key\n"; };
$results = [];
$restore = static function( $snapshot ) {
    $_REQUEST = [ 'gml_translation_nonce'=>wp_create_nonce( 'gml_translation_action' ) ];
    return GML_Translation_Controls::handle_request( [ 'gml_global_action'=>'restore_sample', 'gml_sample_snapshot'=>$snapshot ] );
};
$inject = static function( $pattern, $fn ) use ( $wpdb ) {
    $filter = static function( $sql ) use ( $pattern ) { return preg_match( $pattern, $sql ) ? 'SELECT id FROM nonexistent_retry_fixture' : $sql; };
    $was = $wpdb->suppress_errors( true );
    add_filter( 'query', $filter );
    try { return $fn(); }
    finally { remove_filter( 'query', $filter ); $wpdb->suppress_errors( $was ); }
};
update_option( $marker, [ (string) $old ] );
update_option( $global, 1 );
$report( 'stale source blocked without unpausing', ! $state()['valid'] && is_wp_error( GML_Translation_Controls::resume_sample() ) && get_option( $global ) );
foreach ( [ [ $current, $current ], [ $current . 'junk' ], [ (float) $current + 0.5 ], [ $current, $ordinary + 900000 ], [ [ $current ] ], [ $current, $old ] ] as $k=>$bad ) {
    update_option( $marker, $bad );
    $report( "reject incomplete or ambiguous sample $k", ! $state()['valid'] );
}
update_option( $global, 0 );
update_option( $pause, 0 );
$worker->process_batch();
$report( 'mixed sample never runs its valid subset', ! GML_Retry_Test_Worker::$calls && $status( $current ) === 'pending' );
update_option( $global, 1 );
update_option( $pause, 1 );
$legacy = [ (string) $old, (string) $current, (string) $done ];
update_option( $marker, $legacy );
$token = $state()['snapshot'] ?? '';
if ( class_exists( 'GML_Admin_Settings' ) ) {
    $admin = ( new ReflectionClass( 'GML_Admin_Settings' ) )->newInstanceWithoutConstructor();
    $method = new ReflectionMethod( $admin, 'render_translations_tab' );
    $method->setAccessible( true );
    ob_start();
    $method->invoke( $admin );
    $html = ob_get_clean();
    $report( 'only fenced release offered for a blocked sample', strpos( $html, 'value="restore_sample"' ) !== false
        && strpos( $html, 'value="resume_sample"' ) === false && strpos( $html, $token ) !== false );
}
$unchanged = static function() use ( $marker, $legacy, $status, $old, $global ) {
    return get_option( $marker ) === $legacy && $status( $old ) === 'pending' && get_option( $global );
};
wp_set_current_user( 0 );
$report( 'administrator required', is_wp_error( $restore( $token ) ) && $unchanged() );
wp_set_current_user( 1 );
class GML_Retry_Nonce_Rejected extends RuntimeException {}
$die = static function() { return static function() { throw new GML_Retry_Nonce_Rejected(); }; };
add_filter( 'wp_die_handler', $die );
$_REQUEST = [ 'gml_translation_nonce'=>'bad' ];
$denied = false;
try { GML_Translation_Controls::handle_request( [ 'gml_global_action'=>'restore_sample', 'gml_sample_snapshot'=>$token ] ); }
catch ( GML_Retry_Nonce_Rejected $e ) { $denied = true; }
remove_filter( 'wp_die_handler', $die );
$report( 'valid nonce required', $denied && $unchanged() );
$lease = GML_Atomic_Option_Lock::acquire( $lock, 60 );
$report( 'worker lease blocks recovery', $lease && is_wp_error( $restore( $token ) ) && $unchanged() );
GML_Atomic_Option_Lock::release( $lock, $lease );
update_option( $job, [ 'state'=>'accepted', 'expires'=>time()+300, 'id'=>$current ] );
$report( 'explicit work preserved', is_wp_error( $restore( $token ) ) && $unchanged() );
delete_option( $job );
$wpdb->update( $queue, [ 'attempts'=>1 ], [ 'id'=>$old ] );
$report( 'stale confirmation cannot affect changed rows', is_wp_error( $restore( $token ) ) && $unchanged() );
$token = $state()['snapshot'] ?? '';
foreach ( [ "/^SELECT .*? FROM $queue WHERE id IN/i", "/^UPDATE $queue SET/i", "/^DELETE FROM .*options .*retry_sample_ids/i", '/^COMMIT$/i' ] as $k=>$pattern ) {
    $outcome = $inject( $pattern, static function() use ( $restore, $token ) { return $restore( $token ); } );
    $report( "row/marker failure $k rolls back", $token && is_wp_error( $outcome ) && $unchanged() );
}
$report( 'explicit return to failed is atomic and preserves terminal rows', true === $restore( $token ) && !get_option( $marker )
    && $status( $old ) === 'failed' && $status( $current ) === 'failed' && $status( $done ) === 'completed'
    && get_option( $global ) && !GML_Translation_Queue_Scope::normal_enabled() && $status( $ordinary ) === 'pending' );
$report( 'replayed form has no effect', is_wp_error( $restore( $token ) ) && !GML_Retry_Test_Worker::$calls );
update_option( $marker, [ $ordinary + 900000 ] );
$report( 'explicitly release orphan marker', true === $restore( $state()['snapshot'] ?? '' ) && !get_option( $marker ) && get_option( $global ) );
$wpdb->update( $queue, [ 'status'=>'pending' ], [ 'id'=>$current ] );
update_option( $marker, [ (string) $current ] );
update_option( $normal, 1 );
update_option( $pause, 1 );
update_option( $global, 1 );
$report( 'valid numeric string id remains compatible', $state()['valid'] );
$outcome = $inject( '/^(INSERT INTO|UPDATE) .*options .*normal_queue_enabled/i', [ 'GML_Translation_Controls', 'resume_sample' ] );
$report( 'failed normal-scope write does not lift pause', is_wp_error( $outcome ) && get_option( $global ) && get_option( $pause ) );
update_option( $global, 0 );
update_option( $normal, 1 );
update_option( $pause, 1 );
GML_Retry_Test_Worker::$fault = true;
$worker->process_batch();
$report( 'ordinary provider failure cannot rewrite paused sample', (bool) get_option( $circuit ) && $status( $current ) === 'pending' );
delete_option( $circuit );
GML_Retry_Test_Worker::$fault = false;
GML_Retry_Test_Worker::$calls = [];
$report( 'valid sample can resume', true === GML_Translation_Controls::resume_sample() );
$worker->process_batch();
$report( 'only resumed item runs once', count( GML_Retry_Test_Worker::$calls ) === 1 && count( GML_Retry_Test_Worker::$calls[0] ) === 1
    && $status( $current ) === 'completed' && ! get_option( $marker ) && $status( $ordinary ) === 'pending' );
$report( 'no outbound requests', !$GLOBALS['gml_test_http_calls'] );
$wpdb->query( "DELETE FROM $queue WHERE id IN (" . implode( ',', $ids ) . ')' );
foreach ( $before as $key=>$val ) { if ( $val === null ) delete_option( $key ); else update_option( $key, $val ); }
gml_db_assert( !in_array( false, $results, true ), 'limited sample compatibility and recovery' );
