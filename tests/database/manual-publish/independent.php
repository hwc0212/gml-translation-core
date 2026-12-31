<?php
/** Standalone disposable WordPress database test, never loaded by the product. */
// Run with the database test environment, one fresh WP-only schema per invocation.
use GML_Manual_Holds as Holds;
use GML_Manual_Publish as Guard;
define( 'WP_ADMIN', true );
require dirname( __DIR__ ) . '/bootstrap.php';
if ( ! class_exists( 'GML_Translate', false ) || ! defined( 'WP_CLI' ) && PHP_SAPI !== 'cli' ) exit( 2 );
if(PHP_SAPI!=='cli'||strpos(DB_NAME,'gml_regression_')!==0||!WP_HTTP_BLOCK_EXTERNAL||!DISABLE_WP_CRON)exit(2);
wp_set_current_user( 1 );
add_filter( 'pre_wp_mail', '__return_true' );
update_option( 'gml_source_lang', 'en' );
$langs = [ 'de', 'es', 'fr', 'ru' ];
update_option( 'gml_languages', array_map( static function( $l ) { return [ 'code' => $l, 'enabled' => true ]; }, $langs ) );
update_option( 'gml_db_version', '3.7.0' );
$entries = [];
foreach ( [ 'post','post','page' ] as $n => $type ) {
    $id = wp_insert_post( [ 'post_title' => "Protected title $n", 'post_content' => "<p>Sample paragraph $n</p>", 'post_status' => 'publish', 'post_type' => $type ] );
    $entries[] = [ 'kind' => 'post', 'id' => (int) $id, 'post_type' => $type, 'scope' => 'full_page', 'baseline' => [], 'started' => true ];
}
$term = wp_insert_term( 'Sample taxonomy', 'category' );
$entries[] = [ 'kind' => 'term', 'id' => (int) $term['term_id'], 'taxonomy' => 'category', 'name' => 'Sample taxonomy', 'slug' => 'sample-taxonomy', 'description' => '', 'scope' => 'full_page', 'baseline' => [], 'started' => true ];
require_once ABSPATH . 'wp-admin/includes/template.php';
require_once $product . '/admin/class-manual-publish-admin.php';
if ( GML_Manual_Publish::state() !== null || $wpdb->get_var( "SHOW TABLES LIKE 'test_gml_queue'" ) ) throw new RuntimeException( 'Fresh schema required.' );
$schema = new ReflectionMethod( GML_Installer::class, 'create_tables' );
$schema->setAccessible( true );
$schema->invoke( null );

function gap_insert( $table, $fields ) {
    global $wpdb;
    if ( $wpdb->insert( $table, $fields ) !== 1 ) throw new RuntimeException( 'Fixture insert failed in ' . $table );
    return (int) $wpdb->insert_id;
}
function gap_sql( $sql ) {
    global $wpdb;
    if ( $wpdb->query( $sql ) === false ) throw new RuntimeException( 'Fixture setup failed.' );
}
$now = '2026-01-01 00:00:00';
$m = GML_Resource_Manifest_Store::manifest_table();
$r = GML_Resource_Manifest_Store::relation_table();
$q = $wpdb->prefix . 'gml_queue';
$i = $wpdb->prefix . 'gml_index';
$state = [ 'id' => wp_generate_uuid4(), 'mode' => 'resources', 'version' => 2, 'entries' => $entries, 'source_lang' => 'en', 'languages' => $langs, 'hashes' => [] ];
$base = GML_Manual_Resource_Publish::review( $state );
if ( is_wp_error( $base ) ) throw new RuntimeException( $base->get_error_code() );
$zh = ['Primary','Search','Scroll back to top','Search for:','Site','Mobile Toggle','Skip to content','Menu'];
foreach($zh as $t)$seedExtra[md5($t)]=$t;
$seed = $seedExtra + array_column( $base['sources'], 'text', 'hash' );
for ( $n = 0; count( $seed ) < 245; $n++ ) $seed[md5( "Common asset $n" )] = "Common asset $n";
$state['hashes'] = array_keys( $seed );
$bulk = [];
foreach ( $seed as $h => $text ) foreach ( $langs as $l ) {
    $bulk[] = $wpdb->prepare( "(%s,%s,'en',%s,'fixture','manual',%s,%s)", $h, $text, $l, $now, $now );
}
gap_sql( "INSERT INTO $i (source_hash,source_text,source_lang,target_lang,translated_text,status,created_at,updated_at) VALUES " . implode( ',', $bulk ) );
function gap_manifest( $key, $status, $revision = '' ) {
    global $m,$now;
    return gap_insert( $m, [ 'resource_key' => $key, 'resource_type' => explode( ':', $key )[0], 'source_revision' => $revision,
        'manifest_generation' => 2, 'discovery_state' => $status, 'created_at' => $now, 'updated_at' => $now ] );
}
$complete = [];
foreach ( $base['resources'] as $n => $res ) {
    $e = $res['entry'];
    $obj = $e['kind'] === 'term' ? GML_Resource_Identity::for_term( $e['id'], 'category' ) : GML_Resource_Identity::for_post( $e['id'] );
    $count = [ 140,151,101,67 ][$n];
    $mid = gap_manifest( $res['key'], 'complete', $obj->get_source_revision() );
    $mids[] = $mid;
    gap_sql( $wpdb->prepare( "UPDATE $m SET object_id=%d,taxonomy=%s WHERE id=%d", $e['id'], $e['taxonomy'] ?? '', $mid ) );
    $bulk=[];foreach ( array_slice( $seed, $n * 20, $count, true ) as $h => $text ) $bulk[] = $wpdb->prepare( "(%d,2,%s,%s,%s)", $mid, $h, $text, $now );
    gap_sql( "INSERT INTO $r (resource_id,manifest_generation,source_hash,source_text,created_at) VALUES " . implode( ',', $bulk ) );
    foreach ( $langs as $l ) $complete[] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $r s JOIN $i t ON t.source_hash=s.source_hash AND t.source_lang='en' AND t.target_lang=%s AND t.status='manual' AND TRIM(t.translated_text)<>'' WHERE s.resource_id=%d", $l, $mid ) );
}
gml_db_assert( $complete === array_merge( array_fill(0,4,140), array_fill(0,4,151), array_fill(0,4,101), array_fill(0,4,67) ), '16 complete synthetic membership joins, independent of the remaining set' );
$live_text = 'Shared selection guide';
$live = md5( $live_text );

function gap_rel( $key, $status, $gen, $h, $text ) {
    global $now,$r;
    $id = gap_manifest( $key, $status );
    gap_insert( $r, [ 'resource_id' => $id, 'manifest_generation' => $gen, 'source_hash' => $h, 'source_text' => $text, 'created_at' => $now ] );
    return $id;
}
function gap_queue( $h, $text, $lang, $status, $context, $priority, $attempts, $src = 'en' ) {
    global $q, $now;
    return gap_insert( $q, [ 'source_hash' => $h, 'source_text' => $text, 'source_lang' => $src, 'target_lang' => $lang, 'status' => $status,
        'context_type' => $context, 'priority' => $priority, 'attempts' => $attempts, 'error_message' => 'PRIVATE_ERROR_MARKER', 'created_at' => $now ] );
}
update_option('gml_multilingual_enabled',true);
update_option('gml_ai_translation_enabled',true);
update_option('gml_translation_paused',false);
function f_add( $rid,$h,$text=null ) {
    global $r,$now;
    gap_insert($r,['resource_id'=>$rid,'manifest_generation'=>2,'source_hash'=>$h,'source_text'=>$text,'created_at'=>$now]);
}
function f_stored() {
    global $wpdb,$q,$i,$m,$r;
    $rows=[];
    foreach([$q,$i,$m,$r]as $t) $rows[]=hash('sha256',serialize($wpdb->get_results("SELECT * FROM $t ORDER BY id",ARRAY_A)));
    return $rows;
}
 foreach($zh as $text) {
    $h=md5($text);gap_queue($h,$text,'zh','pending','text',8,0);

    if (array_search($text,$zh,true)<6) for($ref=0;$ref<21;$ref++) {
        if(!isset($ext[$ref]))$ext[$ref]=gap_manifest('post:page:'.(3000+$ref),'complete');
        f_add($ext[$ref],$h,$text);
    }
 } for($n=0;$n<16;$n++)gap_rel('term:'.($n?'post_tag':'category').':'.(900+$n),'complete',2,$live,null);
$state['hashes'][]=$live;
$state['entries'][2]['scope']='new_assets';
$state['entries'][2]['baseline']=array_slice(array_keys($seed),40,5);
sort($state['hashes']);
gap_insert($wpdb->options,['option_name'=>GML_Manual_Publish::OPTION,'option_value'=>serialize($state),'autoload'=>'no']);
$_SERVER['REQUEST_METHOD']='GET';$_POST=[];

foreach($mids as $num=>$mid){
    $total=[140,151,101,67][$num];
    gap_sql("UPDATE $m SET required_count=$total,critical_count=1 WHERE id=$mid");
    gap_sql("UPDATE $r SET critical=1 WHERE resource_id=$mid ORDER BY id LIMIT 1");
}
$ready=GML_Resource_Manifest_Store::readiness_table();
gml_db_assert(GML_Resource_Readiness::recalculate_resources($mids,$langs)===16,'16 real readiness records');
gml_db_assert((int)$wpdb->get_var("SELECT COUNT(*) FROM $ready WHERE status='complete' AND critical_missing_count=0 AND translated_count=required_count AND required_count>0")===16,'16 complete current snapshots');

$id = $state['id'];
$before = f_stored();
$review = Guard::review( $id );
gml_db_assert( count( $review['remaining'] ) === 12 && is_wp_error( Guard::finish( $review['token'], $id ) ), 'ordinary Finish stays blocked' );
$plan = Holds::preview( $id );
gml_db_assert( count( $plan['rows'] ) === 8 && count( $plan['refs'] ) === 16, 'exact historical pairs and shared references' );
$confirm = [ 'action' => 'TRANSFER', 'queue' => '1', 'token' => $plan['token'] ];
gml_db_assert( is_wp_error( Holds::confirm( $id, $confirm ) ) && Guard::state() === $state, 'independent consent required' );
$confirm['shared'] = '1';
gml_db_assert( Holds::confirm( $id, $confirm ) === true && Guard::active_batches( Guard::state() ) === [], 'transfer with no gap' );
$primary = md5( $zh[0] );
gml_db_assert( Guard::blocked_hashes( [ $primary ], null, 'en', 'ZH' ) === [ $primary ], 'historical pair protected' );
gml_db_assert( ! Guard::blocked_hashes( [ $primary ], null, 'en', 'it' ), 'other targets remain eligible' );
gml_db_assert( Guard::blocked_hashes( [ $live ], null, 'en', 'it' ) === [ $live ], 'unknown shared identity held for every language' );
$manifest = GML_Resource_Manifest_Store::get_by_key( $base['resources'][0]['key'] );
gml_db_assert( Holds::prioritize( $manifest, 'zh' ) === 0 && f_stored() === $before, 'no priority change on archived records' );
$rollback = Holds::preview( $id );
$restore = [ 'action' => 'RESTORE', 'queue' => '1', 'shared' => '1', 'token' => $rollback['token'] ];
gml_db_assert( Holds::confirm( $id, $restore ) === true && f_stored() === $before, 'restore in place' );
gml_db_assert( is_wp_error( Holds::confirm( $id, $confirm ) ) && ! $GLOBALS['gml_test_http_calls'], 'stale approval rejected, no HTTP' );
