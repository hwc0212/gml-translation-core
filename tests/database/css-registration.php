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
echo "CSS_REGISTRATION_OK\n";
