<?php
// Integration coverage on disposable WordPress tables, never production.
require __DIR__ . '/bootstrap.php';
gml_test_product_init();
wp_set_current_user( 1 );
gml_db_assert( true === GML_Installer::activate(), 'schema installed' );
$id = wp_insert_post( [ 'post_status' => 'publish', 'post_type' => 'page', 'post_title' => 'Styles test' ] );
$resource = GML_Resource_Identity::for_post( $id );
gml_db_assert( true === GML_Resource_Manifest_Store::save_complete( $resource, [ [ 'text' => 'Sample title' ] ] ), 'manifest ready' );
$manifest = GML_Resource_Manifest_Store::get_by_key( $resource->get_key() );
$epoch = GML_Page_Cache::epoch( $manifest->id );
$before = GML_Resource_Manifest_Manager::global_generation();
$backfill = GML_Resource_Backfill::state();
$table = $wpdb->options;
$stage = 'bulk';
$hits = 0;
$fault = static function( $sql ) use ( &$stage, &$hits, $table ) {
    if ( ( $stage === 'bulk' && strpos( $sql, "INSERT INTO $table " ) === 0 && strpos( $sql, 'CROSS JOIN' ) !== false )
        || ( $stage === 'delete' && strpos( $sql, "DELETE FROM $table " ) === 0 && strpos( $sql, GML_Page_Cache::CSS_INTENT ) !== false )
        || ( $stage === 'generation' && strpos( $sql, "UPDATE $table SET option_value=GREATEST" ) === 0 ) ) {
        $hits++;
        return 'SELECT * FROM missing_css_test_table';
    }
    return $sql;
};
$show = $wpdb->suppress_errors( true );
add_filter( 'query', $fault );
foreach ( [ 'bulk', 'delete', 'generation' ] as $stage ) {
    $hits = 0;
    gml_db_assert( ! GML_Page_Cache::register_css_change() && $hits === 1, "$stage failure observed" );
    $pending = GML_Page_Cache::css_registration_status();
    gml_db_assert( $pending['attempts'] === 1 && $pending['next_due'] > time(), "$stage has deferred registration" );
    gml_db_assert( GML_Page_Cache::epoch( $manifest->id ) === $epoch, "$stage transaction leaves no partial token" );
    gml_db_assert( ! GML_Page_Cache::recover_css_change() && $hits === 1, "$stage early retry skipped" );
}
remove_filter( 'query', $fault );
$wpdb->suppress_errors( $show );
gml_db_assert( wp_next_scheduled( GML_Resource_Cache_Worker::CONTINUE_HOOK ) !== false, 'cache continuation exists' );
gml_db_assert( GML_Page_Cache::register_css_change(), 'new publication supersedes failed registration' );
$new = GML_Page_Cache::epoch( $manifest->id );
gml_db_assert( $epoch !== $new && ! GML_Page_Cache::css_registration_status(), 'one current outbox token' );
gml_db_assert( GML_Page_Cache::recover_css_change() && GML_Page_Cache::epoch( $manifest->id ) === $new, 'repeat is a no-op' );
gml_db_assert( ! GML_Page_Cache::acknowledge_cluster( GML_Page_Cache::CLUSTER_PREFIX . $manifest->id, $epoch ), 'old acknowledgement cannot remove new work' );
$wpdb->query( 'START TRANSACTION' );
gml_db_assert( ! GML_Page_Cache::register_css_change() && (int) $wpdb->get_var( 'SELECT @@in_transaction' ) === 1, 'caller retains transaction' );
$wpdb->query( 'ROLLBACK' );
gml_db_assert( ! GML_Page_Cache::css_registration_status(), 'outer rollback retains prior state' );
gml_db_assert( $before === GML_Resource_Manifest_Manager::global_generation() && $backfill === GML_Resource_Backfill::state(), 'CSS recovery leaves inventory alone' );
// A failed intent insert must not expose dirty tokens before the generation succeeds.
$intent = GML_Page_Cache::CSS_INTENT;
$expected = GML_Page_Cache::epoch( $manifest->id );
$show = $wpdb->suppress_errors( true );
foreach ( [ 'once', 'always' ] as $mode ) {
    $errors = 0;
    $double = static function( $sql ) use ( $mode, &$errors, $intent, $table ) {
        if ( strpos( $sql, 'INSERT ' ) === 0 && strpos( $sql, $intent ) !== false
            && ( ! $errors || $mode === 'always' ) ) {
            $errors++;
            return 'SELECT * FROM missing_css_intent_table';
        }
        if ( strpos( $sql, "UPDATE $table SET option_value=GREATEST" ) === 0 ) return 'SELECT * FROM missing_css_generation_table';
        return $sql;
    };
    add_filter( 'query', $double );
    $result = GML_Page_Cache::register_css_change();
    remove_filter( 'query', $double );
    $pending = GML_Page_Cache::css_registration_status();
    gml_db_assert( ! $result && $errors === ( $mode === 'once' ? 1 : 2 ), "intent + generation fault $mode" );
    gml_db_assert( GML_Page_Cache::epoch( $manifest->id ) === $expected, 'fallback cannot publish a partial token' );
    if ( $mode === 'once' ) {
        gml_db_assert( $pending['attempts'] === 1 && $pending['next_due'] > time(), 'transient marker failure retains a deferred job' );
        gml_db_assert( GML_Page_Cache::register_css_change(), 'newer save consumed the deferred job' );
        $expected = GML_Page_Cache::epoch( $manifest->id );
    } else {
        gml_db_assert( ! $pending, 'no false durability claim if both marker writes fail' );
    }
}
$wpdb->suppress_errors( $show );
$wpdb->query( $wpdb->prepare( "INSERT INTO $table (option_name,option_value,autoload) VALUES (%s,'','no')", $intent ) );
gml_db_assert( ( GML_Page_Cache::css_registration_status()['state'] ?? '' ) === 'unavailable', 'corrupt empty marker is not idle' );
// Diagnostics deliberately show the oldest 20 rows. In a populated fixture the
// new page may be outside that window. Check its actual token independently.
gml_db_assert( GML_Page_Cache::register_css_change(), 'new CSS replaces a damaged marker' );
$current = GML_Page_Cache::epoch( $manifest->id );
gml_db_assert( $current !== $expected && GML_Page_Cache::token_matches( GML_Page_Cache::CLUSTER_PREFIX . $manifest->id, $current ), 'new page has the current registration even outside the diagnostic window' );
// Worker-recovery fixtures also leave historical outbox rows without a live
// manifest. As in the worker, locate their cursors by the outbox key, not id 0.
$probe = GML_Page_Cache::pending_clusters( 1 )[0] ?? [];
$probe_id = (int) substr( $probe['name'] ?? '', strlen( GML_Page_Cache::CLUSTER_PREFIX ) );
gml_db_assert( $probe_id > 0, 'a cache entry is available in the diagnostic window' );
$cursor = GML_Resource_Cache_Worker::CURSOR_PREFIX . $probe_id;
$previous = get_option( $cursor, null );
try {
    $stale = $probe_id === (int) $manifest->id ? $expected : wp_generate_uuid4();
    update_option( $cursor, [ 'token' => $stale, 'state' => 'failed', 'offset' => 7, 'providers' => [ 'previous' => [] ] ] );
    $row = GML_Resource_Cache_Worker::diagnostics()['pending_sample'][0] ?? [];
    gml_db_assert( $row && $row['token'] === $probe['token'] && $row['token'] !== $stale && $row['state'] === 'pending' && $row['offset'] === 0 && ! $row['providers'], 'new token never inherits old diagnostic progress' );
    gml_db_assert( GML_Resource_Cache_Worker::cursor( $probe_id )['offset'] === 7, 'diagnostic does not mutate old work' );
} finally {
    if ( $previous === null ) delete_option( $cursor );
    else update_option( $cursor, $previous, false );
}
echo "CSS_REGISTRATION_OK\n";
