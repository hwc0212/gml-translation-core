<?php
/** Optional CLI fixture. Requires a fresh disposable DB with WooCommerce active. */
use GML_Manual_Publish as Guard;
use GML_Manual_Resource_Publish as Resources;
require __DIR__ . '/common.php';

gml_db_assert( class_exists( 'WooCommerce', false ) && ! Guard::state(), 'fresh WooCommerce fixture' );
$id = wp_insert_post( [
    'post_type' => 'product', 'post_status' => 'publish',
    'post_title' => 'Synthetic assembly', 'post_content' => '<p>Original assembly text.</p>',
] );
$resource = GML_Resource_Identity::for_post( $id );
gml_db_assert( GML_Resource_Manifest_Store::save_complete( $resource, nodes_path( $id ) ) === true, 'product inventory' );
$keys = [ $resource->get_key() ];
$preview = Guard::preview_resources( $keys );
gml_db_assert( ! is_wp_error( $preview ) && $preview['state']['entries'][0]['scope'] === 'new_assets', 'only new product sources' );
$prepared = Guard::prepare_resources( $keys, [], $preview['token'] );
gml_db_assert( ! is_wp_error( $prepared ), 'product guard active' );
$product = wc_get_product( $id );
$product->set_short_description( 'Added synthetic specifications.' );
$product->set_catalog_visibility( 'hidden' );
$product->save();
Resources::release_source();
$technical = [];
foreach ( wp_get_post_terms( $id, [ 'product_type', 'product_visibility' ] ) as $term ) $technical[] = md5( $term->name );
gml_db_assert( count( $technical ) >= 2 && in_array( md5( 'simple' ), $technical, true ), 'WooCommerce generated technical flags' );
gml_db_assert( ! Guard::blocked_hashes( $technical ), 'internal flags do not block identical unrelated source text' );
gml_db_assert( Guard::blocked_hashes( [ md5( 'Added synthetic specifications.' ) ] ), 'new short description protected' );
$review = Guard::review();
gml_db_assert( ! is_wp_error( $review ) && ! $review['unregistered_sources'], 'review after product save has no unregistered internal flags' );
gml_db_assert( ! array_intersect( $technical, array_column( $review['sources'], 'hash' ) ), 'review and pre-registration agree on technical flags' );
$label = 'Synthetic visible line';
wp_set_object_terms( $id, [ $label ], 'product_tag' );
Resources::release_source();
gml_db_assert( Guard::blocked_hashes( [ md5( $label ) ] ), 'public tag still protected' );
$review = Guard::review();
gml_db_assert( ! is_wp_error( $review ) && ! $review['unregistered_sources'] && in_array( md5( $label ), array_column( $review['sources'], 'hash' ), true ), 'public tag included on review' );
gml_db_assert( Guard::observe_resource( $resource, [ md5( 'simple' ) ] ) === true && Guard::blocked_hashes( [ md5( 'simple' ) ] ), 'actual new rendered text still protected' );
gml_db_assert( GML_Translation_State::work_enabled() && ! queue_path() && ! $GLOBALS['gml_test_http_calls'], 'AI enabled without queue work or outgoing HTTP' );
