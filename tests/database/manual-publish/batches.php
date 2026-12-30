<?php
/** Independent batches share the provider fence and never release each other's sources. */
require __DIR__ . '/common.php';
use GML_Manual_Publish as Guard;
use GML_Manual_Resource_Publish as Resources;
require __DIR__ . '/setup.php';

$keys = [];
foreach ( [ 'First', 'Second', 'Third' ] as $label ) {
    $id = wp_insert_post( [ 'post_type' => 'page', 'post_status' => 'draft', 'post_title' => $label . ' draft' ] );
    $keys[] = 'post:page:' . $id;
}
function batch_arm( $key ) {
    $preview = Guard::preview_resources( [ $key ] );
    gml_db_assert( ! is_wp_error( $preview ), 'preview resource' );
    $result = Guard::prepare_resources( [ $key ], [], $preview['token'] );
    gml_db_assert( ! is_wp_error( $result ), 'activate resource' );
    return $result['batch'];
}
$first = batch_arm( $keys[0] );
$original = Guard::state();
$a = batch_arm( $keys[1] );
$b = batch_arm( $keys[2] );
$stored = Guard::state();
gml_db_assert( $stored['version'] === 3 && Guard::select( $stored, $first ) === $original, 'old singleton nested without changes' );
gml_db_assert( is_wp_error( Guard::review() ) && is_wp_error( Resources::inspect_remaining() ), 'multi-batch reads must select a batch' );
gml_db_assert( is_wp_error( Guard::preview_resources( [ $keys[0] ] ) ), 'overlapping resource rejected' );
gml_db_assert( ! Guard::change_locked( $stored, $b, null ) && Guard::state() === $stored, 'mutation outside a transaction refused' );
$shared = md5( 'Common synthetic draft title' );
foreach ( [ $keys[1], $keys[2] ] as $key ) {
    $id = (int) substr( $key, strrpos( $key, ':' ) + 1 );
    wp_update_post( [ 'ID' => $id, 'post_title' => 'Common synthetic draft title' ] );
}
Resources::release_source();
$av = Guard::review( $a );
$bv = Guard::review( $b );
gml_db_assert( in_array( $shared, $av['state']['hashes'], true ) && in_array( $shared, $bv['state']['hashes'], true ), 'one request may touch two protected sources' );
gml_db_assert( is_wp_error( Guard::finish( $av['token'], $b ) ) && is_wp_error( Guard::finish( $av['token'] ) ), 'no cross-batch or ambiguous Finish' );
gml_db_assert( Guard::finish( $av['token'], $a ) === true && is_wp_error( Guard::review( $a ) ), 'unused draft can finish independently' );
gml_db_assert( Guard::select( Guard::state(), $b ) === $bv['state'] && Guard::blocked_hashes( [ $shared ] ) === [ $shared ], 'other batch retains shared identity' );
gml_db_assert( Guard::finish( $bv['token'], $b ) === true && Guard::state() === $original, 'last added batch restores original singleton' );
gml_db_assert( Guard::finish( Guard::review()['token'], $first ) === true && Guard::state() === null, 'final Finish removes only the last batch' );
gml_db_assert( GML_Translation_State::work_enabled() && ! queue_path() && ! $GLOBALS['gml_test_http_calls'], 'AI stays enabled with no new work' );
// SQL get_var() conflates a blank option and an absent option.
global $wpdb;
gml_db_assert( Guard::exclusion_sql() === '' && ! Guard::blocked_hashes( [ $shared ] ), 'absent registry permits ordinary work' );
gml_db_assert( $wpdb->insert( $wpdb->options, [ 'option_name' => Guard::OPTION, 'option_value' => '', 'autoload' => 'no' ] ) === 1, 'blank registry fixture' );
gml_db_assert( is_wp_error( Guard::state() ) && Guard::blocked_hashes( [ $shared ] ) === [ $shared ] && Guard::exclusion_sql() === ' AND 1=0', 'blank registry blocks work' );
$wpdb->query( 'START TRANSACTION' );
gml_db_assert( is_wp_error( Guard::state( true ) ), 'locked read also fails closed' );
$wpdb->query( 'ROLLBACK' );
gml_db_assert( $wpdb->delete( $wpdb->options, [ 'option_name' => Guard::OPTION, 'option_value' => '' ] ) === 1 && Guard::state() === null, 'corrupt fixture stayed untouched' );
echo "PASS: completed batches\n";
