<?php
/** Extra review interleavings: no real providers, no production data. */
require __DIR__ . '/common.php';
$case = $argv[1] ?? '';
$barriers = getenv( 'GML_MANUAL_TEST_BARRIERS' ) ?: '/barriers';
if ( in_array( $case, [ 'child-request', 'child-worker', 'child-fill' ], true ) ) {
    $name = $argv[3] ?? 'child';
    if ( getenv( 'GML_REVIEW_WAIT_START' ) === '1' ) {
        file_put_contents( $barriers . '/' . $name . '.ready', '1' );
        $until = microtime( true ) + 15;
        while ( ! is_file( $barriers . '/start' ) && microtime( true ) < $until ) usleep( 20000 );
        if ( ! is_file( $barriers . '/start' ) ) throw new RuntimeException( 'Start barrier timed out.' );
    }
    if ( $case === 'child-request' ) {
        $id = (int) $argv[2];
        $snapshot = GML_Manual_Translation::snapshot( $id );
        $result = GML_Manual_Translation::request( $id, GML_Manual_Translation::token( $snapshot ) );
        $data = [ 'error' => is_wp_error( $result ) ? $result->get_error_code() : null ];
    } elseif ( $case === 'child-fill' ) {
        $input = json_decode( file_get_contents( $barriers . '/fill-input.json' ), true );
        $result = GML_Manual_Publish::fill( [ $argv[2] => $input['texts'][$argv[2]] ], $input['token'] );
        $data = [ 'error' => is_wp_error( $result ) ? $result->get_error_code() : null ];
    } else {
        ( new Path_Worker() )->process_batch();
        $data = [ 'calls' => $GLOBALS['calls'], 'http' => $GLOBALS['gml_test_http_calls'] ];
    }
    file_put_contents( $barriers . '/' . $name . '.json', json_encode( $data ) );
    exit;
}
require __DIR__ . '/setup.php';
function review_child( $mode, $id = 0 ) {
    global $barriers;
    $env = getenv(); $env['GML_TEST_NO_ACTIVATE'] = '1';
    $pipes = [];
    $process = proc_open( [ PHP_BINARY, __FILE__, $mode, (string) $id ], [ 1 => [ 'file', $barriers . '/review-child.out', 'w' ], 2 => [ 'file', $barriers . '/review-child.err', 'w' ] ], $pipes, null, $env );
    if ( ! is_resource( $process ) || proc_close( $process ) !== 0 ) throw new RuntimeException( 'Review child failed.' );
    return json_decode( file_get_contents( $barriers . '/child.json' ), true );
}
function review_four( $mode, array $arguments ) {
    global $barriers;
    foreach ( [ 'start', 'one.ready', 'two.ready', 'three.ready', 'four.ready' ] as $file ) if ( is_file( $barriers . '/' . $file ) ) unlink( $barriers . '/' . $file );
    $processes = []; $names = [ 'one', 'two', 'three', 'four' ];
    foreach ( $names as $i => $name ) {
        $env = getenv(); $env['GML_TEST_NO_ACTIVATE'] = '1'; $env['GML_REVIEW_WAIT_START'] = '1'; $pipes = [];
        $processes[$name] = proc_open( [ PHP_BINARY, __FILE__, $mode, (string) $arguments[$i], $name ], [ 1 => [ 'file', $barriers . '/' . $name . '.out', 'w' ], 2 => [ 'file', $barriers . '/' . $name . '.err', 'w' ] ], $pipes, null, $env );
        if ( ! is_resource( $processes[$name] ) ) throw new RuntimeException( 'Cannot create review worker.' );
    }
    $until = microtime( true ) + 20;
    do { $ready = true; foreach ( $names as $name ) $ready = $ready && is_file( $barriers . '/' . $name . '.ready' ); if ( ! $ready ) usleep( 20000 ); } while ( ! $ready && microtime( true ) < $until );
    if ( ! $ready ) throw new RuntimeException( 'Four worker barrier timed out.' );
    file_put_contents( $barriers . '/start', '1' ); $results = [];
    foreach ( $processes as $name => $process ) {
        if ( proc_close( $process ) !== 0 ) throw new RuntimeException( 'Concurrent PHP failed: ' . $name );
        $results[$name] = json_decode( file_get_contents( $barriers . '/' . $name . '.json' ), true );
    }
    return $results;
}
function review_queue( $text, $language ) {
    global $wpdb;
    $wpdb->insert( $wpdb->prefix . 'gml_queue', [ 'source_hash' => md5( $text ), 'source_text' => $text, 'source_lang' => 'en', 'target_lang' => $language, 'context_type' => 'text', 'priority' => 1000, 'attempts' => 0, 'status' => 'pending', 'created_at' => current_time( 'mysql' ) ] );
    return (int) $wpdb->insert_id;
}
function review_prepare( $id ) {
    $key = GML_Resource_Identity::for_post( $id )->get_key();
    $preview = GML_Manual_Publish::preview( [ $key ], NEW_SOURCE, [ 'fr' => FRENCH_MANUAL ], 'text', 'full_page' );
    if ( is_wp_error( $preview ) ) throw new RuntimeException( $preview->get_error_message() );
    return [ $preview, GML_Manual_Publish::prepare( [ $key ], NEW_SOURCE, [ 'fr' => FRENCH_MANUAL ], 'text', $preview['token'], 'full_page' ) ];
}
$observation = [];
if ( $case === 'cached-job-prepare' || $case === 'job-between-check-and-lease' ) {
    $qid = review_queue( OLD_SOURCE, 'de' );
    check_path( GML_Manual_Translation::pending_id() === 0, 'parent request warms an absent manual job' );
    $key = GML_Resource_Identity::for_post( $id )->get_key();
    $preview = GML_Manual_Publish::preview( [ $key ], NEW_SOURCE, [ 'fr' => FRENCH_MANUAL ], 'text', 'full_page' );
    if ( $case === 'cached-job-prepare' ) {
        $child = review_child( 'child-request', $qid );
        check_path( $child['error'] === null && GML_Manual_Translation::pending_id() === 0, 'another PHP request accepts a real manual job while parent cache remains old' );
    } else {
        $once = false;
        $tap = static function( $sql ) use ( &$once, $qid ) {
            if ( ! $once && strpos( $sql, 'INSERT IGNORE INTO' ) === 0 && strpos( $sql, GML_Queue_Processor::LOCK_OPTION ) !== false ) {
                $once = true; $child = review_child( 'child-request', $qid );
                if ( $child['error'] !== null ) throw new RuntimeException( 'Concurrent manual request failed.' );
            }
            return $sql;
        };
        add_filter( 'query', $tap );
    }
    $saved = GML_Manual_Publish::prepare( [ $key ], NEW_SOURCE, [ 'fr' => FRENCH_MANUAL ], 'text', $preview['token'], 'full_page' );
    if ( isset( $tap ) ) remove_filter( 'query', $tap );
    $observation = [ 'prepare_error' => is_wp_error( $saved ) ? $saved->get_error_code() : null, 'guard_created' => is_array( GML_Manual_Publish::state() ) ];
    if ( ! is_wp_error( $saved ) ) {
        frontend_path( $control, [ 'fr' ] );
        $observation['callback_while_protected'] = review_child( 'child-worker' );
        $raw_job = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name=%s", GML_Manual_Translation::JOB ) );
        $persisted_job = maybe_unserialize( $raw_job );
        $observation['persisted_job_state'] = $persisted_job['state'] ?? '';
        $observation['unrelated_work_still_pending'] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $q WHERE source_hash=%s AND status='pending'", md5( CONTROL_SOURCE ) ) );
        $review = GML_Manual_Publish::review(); $finish = GML_Manual_Publish::finish( $review['token'] );
        $observation['finish_error'] = is_wp_error( $finish ) ? $finish->get_error_code() : null;
        if ( $finish === true ) $observation['later_callback'] = review_child( 'child-worker' );
    }
    echo 'REVIEW_OBSERVATION ' . json_encode( $observation ) . "\n";
    check_path( is_wp_error( $saved ) && $saved->get_error_code() === 'gml_manual_busy' && GML_Manual_Publish::state() === null && tm_path( md5( NEW_SOURCE ) ) === null, 'pending manual request blocks activation after lease acquisition even with a warm cache' );
} elseif ( $case === 'cached-job-finish' ) {
    list( $preview, $saved ) = review_prepare( $id ); check_path( ! is_wp_error( $saved ), 'unused candidate is protected' );
    $qid = review_queue( CONTROL_SOURCE, 'fr' );
    check_path( GML_Manual_Translation::pending_id() === 0, 'parent warms absent job before another request' );
    $review = GML_Manual_Publish::review(); $child = review_child( 'child-request', $qid );
    check_path( $child['error'] === null && GML_Manual_Translation::pending_id() === 0, 'unrelated explicit job can be accepted while normal global AI remains enabled' );
    $finish = GML_Manual_Publish::finish( $review['token'] );
    $observation = [ 'finish_error' => is_wp_error( $finish ) ? $finish->get_error_code() : null, 'guard_kept' => is_array( GML_Manual_Publish::state() ) ];
    echo 'REVIEW_OBSERVATION ' . json_encode( $observation ) . "\n";
    check_path( is_wp_error( $finish ) && $finish->get_error_code() === 'gml_manual_busy' && is_array( GML_Manual_Publish::state() ), 'finish rechecks accepted manual work from storage rather than an old option cache' );
} elseif ( $case === 'worker-job-between-check-and-lease' ) {
    $qid = review_queue( OLD_SOURCE, 'de' ); $existing = tm_path( md5( OLD_SOURCE ), 'de' ); $once = false;
    $tap = static function( $sql ) use ( &$once, $qid ) {
        if ( ! $once && strpos( $sql, 'INSERT IGNORE INTO' ) === 0 && strpos( $sql, GML_Queue_Processor::LOCK_OPTION ) !== false ) {
            $once = true; $child = review_child( 'child-request', $qid ); if ( $child['error'] !== null ) throw new RuntimeException( 'Concurrent accepted request failed.' );
        }
        return $sql;
    };
    add_filter( 'query', $tap ); ( new Path_Worker() )->process_batch(); remove_filter( 'query', $tap );
    $queue_status = $wpdb->get_var( $wpdb->prepare( "SELECT status FROM $q WHERE id=%d", $qid ) ); $next = review_child( 'child-worker' );
    $raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name=%s", GML_Manual_Translation::JOB ) ); $job = maybe_unserialize( $raw );
    $observation = [ 'first_queue_status' => $queue_status, 'first_calls' => $GLOBALS['calls'], 'next_calls' => $next['calls'], 'job_state' => $job['state'] ?? '' ]; echo 'REVIEW_OBSERVATION ' . json_encode( $observation ) . "\n";
    check_path( $queue_status === 'pending' && $GLOBALS['calls'] === [], 'normal worker yields before touching a newly accepted explicit request queue row' );
    check_path( count( $next['calls'] ) === 1 && in_array( md5( OLD_SOURCE ), $next['calls'][0]['hashes'], true ) && $job['state'] === 'candidate', 'fresh worker honors the explicit validation request instead of leaving it waiting on a completed row' );
    check_path( tm_path( md5( OLD_SOURCE ), 'de' ) === $existing, 'explicit validation creates a candidate without replacing existing human text' );
} elseif ( $case === 'worker-pending-read-error' || $case === 'worker-pending-malformed' ) {
    $qid = review_queue( OLD_SOURCE, 'de' ); $before = queue_path();
    if ( $case === 'worker-pending-malformed' ) $wpdb->insert( $wpdb->options, [ 'option_name' => GML_Manual_Translation::JOB, 'option_value' => 'unreadable-test-job', 'autoload' => 'no' ] );
    else {
        $quiet = $wpdb->suppress_errors( true ); $fault = static function( $sql ) { return strpos( $sql, 'SELECT option_value FROM' ) === 0 && strpos( $sql, GML_Manual_Translation::JOB ) !== false ? 'SELECT * FROM test_deliberately_missing_job_probe' : $sql; }; add_filter( 'query', $fault );
    }
    ( new Path_Worker() )->process_batch();
    if ( isset( $fault ) ) { remove_filter( 'query', $fault ); $wpdb->suppress_errors( $quiet ); }
    $last = get_option( 'gml_translation_last_run' );
    check_path( $last['exit_reason'] === 'manual_state_unavailable' && queue_path() === $before && $GLOBALS['calls'] === [], 'unreadable manual request state yields without queue mutation or provider work' );
} elseif ( in_array( $case, [ 'pending-read-error', 'pending-read-error-finish', 'pending-malformed', 'expired-pending' ], true ) ) {
    $key = GML_Resource_Identity::for_post( $id )->get_key();
    if ( $case === 'pending-read-error-finish' ) { list( $preview, $saved ) = review_prepare( $id ); check_path( ! is_wp_error( $saved ), 'guard exists before a storage read fault' ); $before_state = GML_Manual_Publish::state(); $review = GML_Manual_Publish::review(); }
    else $preview = GML_Manual_Publish::preview( [ $key ], NEW_SOURCE, [ 'fr' => FRENCH_MANUAL ], 'text', 'full_page' );
    if ( $case === 'pending-malformed' ) $wpdb->insert( $wpdb->options, [ 'option_name' => GML_Manual_Translation::JOB, 'option_value' => 'unreadable-test-job', 'autoload' => 'no' ] );
    if ( $case === 'expired-pending' ) {
        $qid = review_queue( OLD_SOURCE, 'de' ); $child = review_child( 'child-request', $qid ); check_path( $child['error'] === null, 'a real accepted job is available for expiry fixture' );
        $raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name=%s", GML_Manual_Translation::JOB ) ); $job = maybe_unserialize( $raw ); $job['expires'] = time() - 1; $expired = serialize( $job );
        $wpdb->update( $wpdb->options, [ 'option_value' => $expired ], [ 'option_name' => GML_Manual_Translation::JOB ] );
    }
    if ( strpos( $case, 'pending-read-error' ) === 0 ) {
        $quiet = $wpdb->suppress_errors( true );
        $fault = static function( $sql ) { return strpos( $sql, 'SELECT option_value FROM' ) === 0 && strpos( $sql, GML_Manual_Translation::JOB ) !== false ? 'SELECT * FROM test_deliberately_missing_job_probe' : $sql; };
        add_filter( 'query', $fault );
    }
    if ( $case === 'expired-pending' ) $preview = GML_Manual_Publish::preview( [ $key ], NEW_SOURCE, [ 'fr' => FRENCH_MANUAL ], 'text', 'full_page' );
    $result = $case === 'pending-read-error-finish' ? GML_Manual_Publish::finish( $review['token'] ) : GML_Manual_Publish::prepare( [ $key ], NEW_SOURCE, [ 'fr' => FRENCH_MANUAL ], 'text', $preview['token'], 'full_page' );
    if ( isset( $fault ) ) { remove_filter( 'query', $fault ); $wpdb->suppress_errors( $quiet ); }
    if ( $case === 'expired-pending' ) {
        check_path( ! is_wp_error( $result ), 'an expired request does not become an eternal protection lock' );
        $review = GML_Manual_Publish::review(); check_path( GML_Manual_Publish::finish( $review['token'] ) === true, 'unused preparation can finish after request expiry without resuming it' );
        $raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name=%s", GML_Manual_Translation::JOB ) ); check_path( $raw === $expired, 'expiry is observed without rewriting or deleting request history' );
    } else {
        check_path( is_wp_error( $result ) && $result->get_error_code() === 'gml_manual_storage', 'unreadable explicit request state fails closed with a safe storage error' );
        if ( $case === 'pending-read-error-finish' ) check_path( GML_Manual_Publish::state() === $before_state, 'failed final check preserves the exact active guard' );
        else check_path( GML_Manual_Publish::state() === null && tm_path( md5( NEW_SOURCE ) ) === null, 'failed activation writes neither human text nor a guard' );
        $lock = GML_Atomic_Option_Lock::get( GML_Queue_Processor::LOCK_OPTION ); check_path( $lock['token'] === '' && $lock['expires'] === 0, 'storage read failure releases the temporary lease' );
    }
} elseif ( $case === 'legacy-pending-recovery' ) {
    list( $preview, $saved ) = review_prepare( $id ); check_path( ! is_wp_error( $saved ), 'legacy fixture starts from a valid native guard' );
    $state = GML_Manual_Publish::state(); unset( $state['scope'] ); $review = GML_Manual_Publish::review(); check_path( GML_Manual_Publish::finish( $review['token'] ) === true, 'unused fixture can safely close before creating the old overlap' );
    $qid = review_queue( OLD_SOURCE, 'de' ); $child = review_child( 'child-request', $qid ); check_path( $child['error'] === null, 'overlap uses an actually accepted native explicit request' );
    // Model a legacy persisted overlap; never a production recovery instruction.
    $wpdb->insert( $wpdb->options, [ 'option_name' => GML_Manual_Publish::OPTION, 'option_value' => serialize( $state ), 'autoload' => 'no' ] );
    $before = $wpdb->get_row( $wpdb->prepare( "SELECT status,attempts,priority FROM $q WHERE id=%d", $qid ), ARRAY_A ); frontend_path( $control, [ 'fr' ] );
    $first = review_child( 'child-worker' ); $raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name=%s", GML_Manual_Translation::JOB ) ); $job = maybe_unserialize( $raw );
    $observation = [ 'job_state' => $job['state'] ?? '', 'job_error' => $job['error'] ?? '', 'calls' => $first['calls'] ]; echo 'REVIEW_OBSERVATION ' . json_encode( $observation ) . "\n";
    check_path( $job['state'] === 'failed' && $job['error'] === 'manual_publish_protected' && $first['calls'] === [], 'legacy overlapping explicit request exits locally instead of waiting on its guard' );
    $second = review_child( 'child-worker' ); check_path( count( $second['calls'] ) === 1 && target_calls( $second['calls'] ) === 0, 'next ordinary worker can continue unrelated mock work without clearing protection' );
    check_path( $wpdb->get_row( $wpdb->prepare( "SELECT status,attempts,priority FROM $q WHERE id=%d", $qid ), ARRAY_A ) === $before && GML_Manual_Publish::state() === $state, 'recovery preserves queue attempts/priority and the exact legacy full-page guard' );
    $review = GML_Manual_Publish::review(); check_path( GML_Manual_Publish::finish( $review['token'] ) === true, 'normal Finish is usable after the rejected request leaves pending state' );
    $late = review_child( 'child-worker' ); check_path( $late['calls'] === [] && tm_path( md5( NEW_SOURCE ) )['translated_text'] === FRENCH_MANUAL, 'late callback after recovery reuses stored text and cannot revive the rejected manual request' );
} elseif ( $case === 'four-language-workers' || $case === 'four-language-fill' ) {
    $key = GML_Resource_Identity::for_post( $id )->get_key();
    foreach ( [ 'es', 'de', 'ru', 'fr' ] as $language ) review_queue( NEW_SOURCE, $language );
    $preview = GML_Manual_Publish::preview( [ $key ], NEW_SOURCE, [], 'text', 'new_assets' );
    $saved = GML_Manual_Publish::prepare( [ $key ], NEW_SOURCE, [], 'text', $preview['token'], 'new_assets' );
    check_path( ! is_wp_error( $saved ), 'four-language protection starts with no synthetic translation placeholders' );
    wp_update_post( [ 'ID' => $id, 'post_content' => str_replace( OLD_SOURCE, NEW_SOURCE, get_post_field( 'post_content', $id ) ) ] );
    check_path( refresh_path( $id ) === true, 'current live source is refreshed under protection' );
    $texts = [ 'es' => 'Texto humano de prueba.', 'de' => 'Menschlich gepruefter Testtext.', 'ru' => 'Текст проверен человеком.', 'fr' => FRENCH_MANUAL ];
    if ( $case === 'four-language-workers' ) {
        $before = queue_path(); frontend_path( $control, [ 'fr' ] );
        $workers = review_four( 'child-worker', [ 0, 0, 0, 0 ] ); $calls = [];
        foreach ( $workers as $result ) { check_path( $result['http'] === 0, 'concurrent worker has no real HTTP call' ); $calls = array_merge( $calls, $result['calls'] ); }
        check_path( count( $calls ) === 1 && target_calls( $calls ) === 0, 'four competing workers run unrelated mock work but none can spend on any protected language' );
        foreach ( queue_path() as $row ) if ( $row['source_hash'] === md5( NEW_SOURCE ) ) check_path( $row['status'] === 'pending' && (int) $row['priority'] === 1000 && (int) $row['attempts'] === 0, 'protected queue status, priority and attempts remain unchanged' );
    } else {
        $review = GML_Manual_Publish::review(); file_put_contents( $barriers . '/fill-input.json', json_encode( [ 'texts' => $texts, 'token' => $review['token'] ] ) );
        $fills = review_four( 'child-fill', [ 'es', 'de', 'ru', 'fr' ] ); $wins = array_filter( $fills, static function( $value ) { return $value['error'] === null; } );
        check_path( count( $wins ) === 1, 'four same-snapshot editors have exactly one successful writer' );
        foreach ( $fills as $result ) check_path( $result['error'] === null || in_array( $result['error'], [ 'gml_manual_busy', 'gml_manual_conflict' ], true ), 'competing fill reports a safe busy or conflict result' );
        $stored = []; foreach ( $texts as $language => $text ) if ( $row = tm_path( md5( NEW_SOURCE ), $language ) ) { check_path( $row['translated_text'] === $text && $row['status'] === 'manual', 'winning human text is stored exactly with manual status' ); $stored[$language] = $row; }
        check_path( count( $stored ) === 1, 'losing fills cannot overwrite or partially save other language rows' );
    }
    $missing = []; foreach ( $texts as $language => $text ) if ( ! tm_path( md5( NEW_SOURCE ), $language ) ) $missing[$language] = $text;
    $review = GML_Manual_Publish::review(); check_path( ! is_wp_error( GML_Manual_Publish::fill( $missing, $review['token'] ) ), 'fresh confirmation completes only the remaining human languages' );
    foreach ( $stored ?? [] as $language => $row ) check_path( tm_path( md5( NEW_SOURCE ), $language ) === $row, 'fresh completion preserves the concurrent winner and timestamps' );
    recalc_path( $id ); $review = GML_Manual_Publish::review(); $cron = _get_cron_array();
    check_path( $review['remaining'] === [] && GML_Manual_Publish::finish( $review['token'] ) === true && _get_cron_array() === $cron, 'four completed languages finish without scheduling provider work' );
    $workers = review_four( 'child-worker', [ 0, 0, 0, 0 ] ); $calls = [];
    foreach ( $workers as $result ) { check_path( $result['http'] === 0, 'post-finish callback has no real HTTP call' ); $calls = array_merge( $calls, $result['calls'] ); }
    check_path( target_calls( $calls ) === 0 && count( $calls ) === 0, 'four late callbacks after Finish reuse stored human text and send no mock provider request' );
    foreach ( $texts as $language => $text ) check_path( tm_path( md5( NEW_SOURCE ), $language )['translated_text'] === $text && statuses_path( $id )[$language]['public'], 'manual text and public eligibility remain correct for ' . $language );
} elseif ( $case === 'prepare-form-context' || $case === 'prepare-form-other-guard' ) {
    $key = GML_Resource_Identity::for_post( $id )->get_key();
    $preview = GML_Manual_Publish::preview( [ $key ], NEW_SOURCE, [ 'fr' => FRENCH_MANUAL ], 'seo_title', 'new_assets' );
    if ( $case === 'prepare-form-context' ) $held = GML_Atomic_Option_Lock::acquire( GML_Queue_Processor::LOCK_OPTION, 180 );
    else {
        $other_source = 'Another reviewed source already owns the preparation.';
        $other = GML_Manual_Publish::preview( [ $key ], $other_source, [ 'fr' => 'French for another source.' ] );
        check_path( ! is_wp_error( GML_Manual_Publish::prepare( [ $key ], $other_source, [ 'fr' => 'French for another source.' ], 'text', $other['token'] ) ), 'a concurrent administrator prepares a different source' );
        $other_state = GML_Manual_Publish::state();
    }
    require_once ABSPATH . 'wp-admin/includes/template.php';
    $_POST = [ 'manual_action' => 'prepare', 'manual_snapshot' => $preview['token'], 'manual_resources' => $key, 'manual_source' => NEW_SOURCE, 'manual_text' => wp_slash( [ 'fr' => FRENCH_MANUAL ] ), 'manual_context' => 'seo_title', 'manual_scope' => 'new_assets', 'manual_confirmation' => '1' ];
    $_REQUEST = [ 'gml_manual_nonce' => wp_create_nonce( 'gml_manual_publish' ) ];
    ob_start(); ( new GML_Manual_Publish_Admin() )->render(); $html = ob_get_clean();
    if ( isset( $held ) ) GML_Atomic_Option_Lock::release( GML_Queue_Processor::LOCK_OPTION, $held );
    $dom = new DOMDocument(); @$dom->loadHTML( $html ); $xpath = new DOMXPath( $dom );
    if ( $case === 'prepare-form-context' ) {
        $selected = $xpath->query( '//select[@name="manual_context"]/option[@selected]' );
        check_path( $selected->length === 1 && $selected->item( 0 )->getAttribute( 'value' ) === 'seo_title', 'rejected Prepare retains the explicitly selected context for a fresh preview' );
        check_path( GML_Manual_Publish::state() === null && tm_path( md5( NEW_SOURCE ) ) === null, 'busy Prepare does not write source or human translation' );
    } else {
        check_path( strpos( $html, 'gml-manual-unsaved' ) !== false && strpos( $html, esc_textarea( FRENCH_MANUAL ) ) !== false, 'rejected Prepare keeps its human input copyable when another guard is active' );
        check_path( GML_Manual_Publish::state() === $other_state && tm_path( md5( NEW_SOURCE ) ) === null && tm_path( md5( $other_source ) )['translated_text'] === 'French for another source.', 'rejected old Prepare cannot replace the other source, guard or human row' );
    }
} elseif ( $case === 'fill-form-conflict' || $case === 'fill-form-other-editor' || $case === 'fill-form-escape' || $case === 'fill-form-new-guard' ) {
    list( $preview, $saved ) = review_prepare( $id ); check_path( ! is_wp_error( $saved ), 'candidate prepared before administrator fills translations' );
    $review = GML_Manual_Publish::review();
    $texts = [ 'es' => 'Texto humano pendiente para conservar.', 'de' => 'Noch nicht gespeicherter menschlicher Text.', 'ru' => 'Текст человека для сохранения.' ];
    if ( $case === 'fill-form-new-guard' ) {
        check_path( GML_Manual_Publish::finish( $review['token'] ) === true, 'old unused guard can finish before replacement' );
        $replacement_source = 'Different synthetic source for the replacement guard.'; $key = GML_Resource_Identity::for_post( $id )->get_key();
        $next = GML_Manual_Publish::preview( [ $key ], $replacement_source, [] );
        check_path( ! is_wp_error( GML_Manual_Publish::prepare( [ $key ], $replacement_source, [], 'text', $next['token'] ) ), 'another source has a different active guard' );
    } elseif ( $case === 'fill-form-other-editor' ) {
        GML_Translation_Memory::insert_missing_batch( [ [ 'source_hash' => md5( NEW_SOURCE ), 'source_text' => NEW_SOURCE, 'source_lang' => 'en', 'target_lang' => 'de', 'context_type' => 'text', 'translated_text' => 'Another editor won this tuple.', 'status' => 'manual' ] ] );
    } elseif ( $case === 'fill-form-escape' ) $texts['es'] = '<script>window.pendingInput=1</script>';
    else {
        $shared = wp_insert_post( [ 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Concurrent synthetic shared impact', 'post_content' => '<p>' . NEW_SOURCE . '</p>' ] );
        GML_Resource_Manifest_Store::save_complete( GML_Resource_Identity::for_post( $shared ), nodes_path( $shared ) );
    }
    require_once ABSPATH . 'wp-admin/includes/template.php';
    $_POST = [ 'manual_action' => 'fill', 'manual_snapshot' => $review['token'], 'manual_confirmation' => '1', 'manual_text' => wp_slash( $texts ) ];
    $_REQUEST = [ 'gml_manual_nonce' => wp_create_nonce( 'gml_manual_publish' ) ];
    ob_start(); ( new GML_Manual_Publish_Admin() )->render(); $html = ob_get_clean();
    $observation = [ 'copy_preserved' => strpos( $html, esc_textarea( $texts['es'] ) ) !== false, 'guard_kept' => is_array( GML_Manual_Publish::state() ) ];
    echo 'REVIEW_OBSERVATION ' . json_encode( $observation ) . "\n";
    check_path( $observation['copy_preserved'] && strpos( $html, 'gml-manual-unsaved' ) !== false, 'failed fill keeps escaped submitted human text available to copy without refilling a changed snapshot' );
    check_path( strpos( $html, '<script>window.pendingInput' ) === false, 'untrusted submitted markup cannot execute in the recovery display' );
    if ( $case === 'fill-form-other-editor' ) check_path( tm_path( md5( NEW_SOURCE ), 'de' )['translated_text'] === 'Another editor won this tuple.' && strpos( $html, 'name="manual_text[de]"' ) === false, 'another editor translation stays read-only and is not replaced by submitted draft' );
    if ( $case === 'fill-form-new-guard' ) {
        $dom = new DOMDocument(); @$dom->loadHTML( $html ); $xpath = new DOMXPath( $dom );
        foreach ( $xpath->query( '//textarea[starts-with(@name,"manual_text[")]' ) as $field ) check_path( $field->textContent === '', 'old draft is not auto-filled into a different protected source' );
        check_path( tm_path( md5( $replacement_source ), 'es' ) === null, 'stale form cannot write replacement source translation' );
    }
    check_path( tm_path( md5( NEW_SOURCE ) )['translated_text'] === FRENCH_MANUAL && is_array( GML_Manual_Publish::state() ), 'failed form preserves stored French and active protection' );
} else throw new RuntimeException( 'Unknown review case.' );
check_path( flags_path() === $flags && flags_storage_path() === $stored_flags && GML_Translation_State::work_enabled(), 'global AI and four-language configuration remain byte-identical and enabled' );
check_path( $GLOBALS['gml_test_http_calls'] === 0, 'no real HTTP/provider request' );
echo 'REVIEW_RESULT ' . json_encode( [ 'case' => $case, 'checks' => $GLOBALS['checks'], 'observation' => $observation, 'calls' => $GLOBALS['calls'], 'http' => 0 ], JSON_UNESCAPED_UNICODE ) . "\n";
