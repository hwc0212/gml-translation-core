<?php
/** Standalone disposable WordPress database test, never loaded by the product. */
define( 'WP_ADMIN', true );
require __DIR__ . '/bootstrap.php';
if ( ! class_exists( 'GML_Translate', false ) || ! defined( 'WP_CLI' ) && PHP_SAPI !== 'cli' ) exit( 2 );
$scenario = $argv[1] ?? 'normal';
$legacy = $scenario === 'legacy';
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
// A second disposable layout exercises duplicate legacy contexts. Never alter an existing table.
$ddl = static function( $sql ) {
    return strpos( $sql, 'CREATE TABLE IF NOT EXISTS test_gml_queue ' ) === 0 ? str_replace( 'UNIQUE KEY queue_hash_lang', 'KEY queue_hash_lang', $sql ) : $sql;
};
if ( $legacy ) add_filter( 'query', $ddl );
$schema = new ReflectionMethod( GML_Installer::class, 'create_tables' );
$schema->setAccessible( true );
$schema->invoke( null );
remove_filter( 'query', $ddl );
function gap_insert( $table, $fields ) {
    global $wpdb;
    if ( $wpdb->insert( $table, $fields ) !== 1 ) throw new RuntimeException( 'Fixture insert failed in ' . $table );
    return (int) $wpdb->insert_id;
}
function gap_sql( $sql ) {
    global $wpdb;
    if ( $wpdb->query( $sql ) === false ) throw new RuntimeException( 'Fixture setup failed.' );
}
function gap_read( $page = 1 ) { return GML_Manual_Resource_Publish::inspect_remaining( $page ); }
function gap_render( $page = '1' ) {
    $_GET = [ 'page' => 'gml-translate', 'tab' => 'manual', 'manual_mode' => 'resources' ];
    if ( $page !== null ) $_GET['manual_remaining'] = $page;
    ob_start();
    try {
        ( new GML_Manual_Publish_Admin() )->render();
        return ob_get_contents();
    } finally {
        ob_end_clean();
    }
}
function gap_digest() {
    global $wpdb;
    $tables = array_merge( [ $wpdb->options, $wpdb->posts, $wpdb->postmeta, $wpdb->terms, $wpdb->termmeta, $wpdb->term_taxonomy ], $wpdb->get_col( "SHOW TABLES LIKE 'test_gml_%'" ) );
    $hashes = [];
    foreach ( $tables as $t ) {
        $rows = $wpdb->get_results( "SELECT * FROM $t ORDER BY 1,2", ARRAY_N );
        if ( $wpdb->last_error !== '' ) throw new RuntimeException( 'Fixture digest unavailable.' );
        $hashes[$t] = hash( 'sha256', serialize( $rows ) );
    }
    return $hashes;
}
$now = '2026-01-01 00:00:00';
$m = GML_Resource_Manifest_Store::manifest_table();
$r = GML_Resource_Manifest_Store::relation_table();
$q = $wpdb->prefix . 'gml_queue';
$i = $wpdb->prefix . 'gml_index';
$state = [ 'id' => wp_generate_uuid4(), 'mode' => 'resources', 'version' => 2, 'entries' => $entries, 'source_lang' => 'en', 'languages' => $langs, 'hashes' => [] ];
$base = GML_Manual_Resource_Publish::review( $state );
if ( is_wp_error( $base ) ) throw new RuntimeException( $base->get_error_code() );
$seed = array_column( $base['sources'], 'text', 'hash' );
for ( $n = 0; count( $seed ) < 237; $n++ ) $seed[md5( "Common asset $n" )] = "Common asset $n";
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
    $bulk = [];
    foreach ( array_slice( $seed, $n * 20, $count, true ) as $h => $text ) $bulk[] = $wpdb->prepare( "(%d,2,%s,%s,%s)", $mid, $h, $text, $now );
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

if ( $scenario === 'dynamic' ) {
    // Simulate an older guard without a subsequently discovered inventory key.
    // The worker still excludes it through membership, even if no text was stored.
    $entry = $entries[3];
    gap_sql( $wpdb->prepare( "UPDATE $m SET object_id=%d, taxonomy=%s WHERE id=%d", $entry['id'], $entry['taxonomy'], $mid ) );
    gap_insert( $wpdb->options, [ 'option_name'=>GML_Manual_Publish::OPTION, 'option_value'=>serialize( $state ), 'autoload'=>'no' ] );
    $before = GML_Manual_Publish::review();
    gml_db_assert( $before['remaining'] === [], 'complete baseline' );
    gap_insert( $r, [ 'resource_id'=>$mid, 'manifest_generation'=>2, 'source_hash'=>$live, 'created_at'=>$now ] );
    gml_db_assert( GML_Manual_Publish::blocked_hashes( [ $live ] ) === [ $live ], 'worker covers dynamic identity' );
    gml_db_assert( is_wp_error( GML_Manual_Publish::finish( $before['token'] ) ), 'late reference closes old confirmation' );
    gap_queue( $live, $live_text, 'fr', 'pending', 'text', 8, 0 );
    $view = gap_read();
    $fr = $view['items'][$live.'|en|fr'];
    gml_db_assert( $view['total'] === 4 && $fr['batch_member'] && ! $fr['registered'] && $fr['origins'] === [ 'live', 'queued' ], 'four gaps, one overlapping queue row' );
    $fresh = GML_Manual_Publish::review();
    gml_db_assert( is_wp_error( GML_Manual_Publish::finish( $fresh['token'] ) ) && GML_Manual_Publish::state() === $state, 'fresh confirmation cannot release the dynamic source' );
    echo "PASS: completed dynamic\n";
    return;
}
$state['hashes'][] = $live;
gap_rel( 'post:page:800', 'excluded', 2, $live, $live_text );
gap_rel( 'post:page:801', 'permanent_redirect', 2, $live, $live_text );
gap_rel( 'post:page:802', 'complete', 1, $live, $live_text );
for ( $n=0; $n<25; $n++ ) gap_rel( 'post:page:' . (900 + $n), $n ? 'complete' : 'stale', 2, $live, $live_text );
function gap_queue( $h, $text, $lang, $status, $context, $priority, $attempts, $src = 'en' ) {
    global $q, $now;
    return gap_insert( $q, [ 'source_hash' => $h, 'source_text' => $text, 'source_lang' => $src, 'target_lang' => $lang, 'status' => $status,
        'context_type' => $context, 'priority' => $priority, 'attempts' => $attempts, 'error_message' => 'PRIVATE_ERROR_MARKER', 'created_at' => $now ] );
}
$deid = gap_queue( $live, '', 'de', 'processing', 'gettext', 11, 3 );
gap_queue( $live, '', 'es', 'completed', 'legacy_title', 2, 1 );
if ( $legacy ) gap_queue( $live, '', 'de', 'failed', 'old_context', 6, 4 );
foreach ( [ 'fr' => [ 'manual', '  ' ], 'ru' => [ 'pending', 'PRIVATE_TM_MARKER' ] ] as $l => $values ) {
    gap_insert( $i, [ 'source_hash' => $live, 'source_text' => '', 'source_lang' => 'en', 'target_lang' => $l, 'status' => $values[0], 'translated_text' => $values[1], 'created_at' => $now, 'updated_at' => $now ] );
}
$zh = [ 'Archived campaign', 'Old caption', 'Absent sample', 'Invalid source', str_repeat( 'É', 250 ), 'email MASKED_MARKER@example.invalid', '<b>MASKED_MARKER</b>', 'Archived menu' ];
if ( $scenario === 'pages' ) foreach ( range( 1, 13 ) as $n ) $zh[] = "Page test $n";
foreach ( $zh as $n => $text ) {
    $h = md5( $text );
    $state['hashes'][] = $h;
    $zk[$n] = $h . ( $n === 7 ? '|it' : '|en' ) . '|zh';
    gap_queue( $h, $n === 2 ? '' : ( $n === 3 ? 'MISMATCH_MARKER' : $text ), 'zh', [ 'pending', 'failed', 'processing' ][$n%3], $n === 0 ? 'legacy_context' : 'text', $n, $n+1, $n === 7 ? 'it' : 'en' );
}
sort( $state['hashes'] );
gap_insert( $wpdb->options, [ 'option_name' => GML_Manual_Publish::OPTION, 'option_value' => serialize( $state ), 'autoload' => 'no' ] );
$_SERVER['REQUEST_METHOD'] = 'GET';
$_POST = [];
$review = GML_Manual_Publish::review();
gml_db_assert( ! is_wp_error( $review ) && count( array_filter( array_column( $review['resources'], 'inventory_current' ) ) ) === 4, 'four registered resources with matching current inventories' );
$want = array_map( static function( $g ) { return implode( '|', [ $g['source_hash'], $g['source_lang'], $g['target_lang'] ] ); }, $review['remaining'] );
$nav = gap_render( null );
gml_db_assert( strpos( $nav, 'manual_remaining=1' ) !== false, 'link available in active resource mode' );
unset( $nav );
$before = gap_digest();
$verbs = [];
$trace = static function( $sql ) use ( &$verbs ) {
    $verbs[] = preg_match( '/^\s*SELECT\b/i', $sql ) && stripos( $sql, 'FOR UPDATE' ) === false ? 'read' :
        ( in_array( $sql, [ 'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ','START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY','ROLLBACK' ], true ) ? 'control' : 'unexpected' );
    return $sql;
};
add_filter( 'query', $trace );
$GLOBALS['pagenow'] = 'admin.php';
$_GET = [ 'page'=>'gml-translate', 'tab'=>'manual', 'manual_mode'=>'resources', 'manual_remaining'=>'1' ];
gml_test_product_init();
gml_db_assert( ! has_action('admin_init',[GML_Translate::get_instance(),'maybe_flush_rewrite_rules']) && ! has_action(GML_Resource_Cache_Worker::HOOK,[GML_Resource_Cache_Worker::class,'run']) && ! wp_next_scheduled(GML_Resource_Cache_Worker::HOOK), 'read-only bootstrap bypasses schedule repairs and rewrite flush' );
$start = microtime( true );
$html = gap_render();
$ms = round( ( microtime( true ) - $start ) * 1000, 2 );
$stats = array_count_values( $verbs );
$data = gap_read();
if ( is_wp_error( $data ) ) throw new RuntimeException( $data->get_error_code() );
$all = $data['items'];
if ( $scenario === 'pages' ) {
    $two = gap_read(2);
    $all += $two['items'];
    gml_db_assert( count($data['items']) === 20 && count($two['items']) === 5 && strpos( $html, 'manual_remaining=2' ) !== false && strpos( gap_render('2'), 'manual_remaining=1' ) !== false, '25 tuples paginated into 20 + 5, both links' );
}
gml_db_assert( $data['total'] === count($zh)+4 && array_keys($all) === $want && count( $state['hashes'] ) === count($zh)+238, 'exact ordered tuple match with the ordinary guard snapshot' );
gml_db_assert( $data['counts'] === [ 'zh'=>count($zh), 'de'=>1, 'es'=>1, 'fr'=>1, 'ru'=>1 ] || ( $data['counts']['zh'] === count($zh) && array_sum($data['counts']) === count($zh)+4 && count($data['counts']) === 5 ), 'per-target distribution including non-current zh' );
gml_db_assert( $all[$zk[0]]['origins'] === ['queued'] && ! $all[$zk[0]]['target_current'] && ! $all[$zk[7]]['source_current'], 'non-current source and target kept exactly' );
$de = $all[$live.'|en|de']; $es = $all[$live.'|en|es'];
gml_db_assert( $de['origins'] === [ 'live','queued' ] && $de['queue'][0] === [ 'id'=>$deid,'status'=>'processing','context'=>'gettext','priority'=>'11','attempts'=>'3','blocking'=>true ], 'overlap retains both origins and exact queue evidence' );
gml_db_assert( $es['origins'] === [ 'live' ] && $es['queue'][0]['status'] === 'completed' && ! $es['queue'][0]['blocking'] && $es['queue'][0]['context']==='legacy_title', 'completed history clearly distinguished from a blocking queue record' );
if ( $legacy ) gml_db_assert( array_column( $de['queue'], 'context' ) === [ 'gettext','old_context' ] && array_column( $de['queue'], 'status' ) === [ 'processing','failed' ] && strpos( $html, 'old_context' ) !== false, 'legacy nonunique queue preserves both statuses and contexts' );
gml_db_assert( ! $de['tm'] && $all[$live.'|en|fr']['tm'][0]['nonempty'] === false && $all[$live.'|en|ru']['tm'][0]['nonempty'] && $all[$live.'|en|ru']['tm'][0]['status'] === 'pending', 'missing, whitespace-only manual and nonempty pending TM are distinct' );
if ( $scenario !== 'pages' ) {
    $ref = $data['shared'][$live];
    gml_db_assert( $ref['truncated'] && count($ref['refs'])===20 && $ref['refs'][0]['discovery_state']==='stale' && array_column( $ref['refs'], 'resource_key' ) === array_map( static function($id){return 'post:page:'.$id;}, range(900,919) ), 'shared generation match, stale retained, excluded, redirected and old generations omitted, 20 + overflow' );
    gml_db_assert( $ref['source']['text'] === $live_text && $ref['source']['from'] === 'manifest' && substr_count($html,$live_text)===4, 'four targets point to the same verified synthetic source' );
    $preview = static function($n) use ($data,$zh) { return $data['shared'][md5($zh[$n])]['source']; };
    gml_db_assert( $preview(0)['state']==='complete' && $preview(2)['state']==='unavailable' && $preview(3)['state']==='unavailable' && $preview(4)['state']==='truncated' && $preview(4)['text'] === str_repeat('É',240), 'verified, missing, hash mismatch and multibyte truncation' );
    gml_db_assert( $preview(5)['state']==='withheld' && $preview(6)['state']==='withheld', 'sensitive and markup-bearing source withheld' );
    foreach ( $want as $key ) if ( substr_count( $html, $key ) !== 1 ) throw new RuntimeException( 'HTML mismatch' );
    gml_db_assert( substr_count($html,'Non-current target')===8 && strpos( $html,'live + queued' )!==false && strpos( $html,'References truncated' )!==false, 'all 12 tuples rendered once, current language and truncation labels' );
}
$public = $html . wp_json_encode($data);
gml_db_assert( ! preg_match( '/PRIVATE_|MASKED_|MISMATCH_|<form|<input|nonce|cookie|manual_snapshot|token|FINISH/i', $public ) && strpos($public,$review['token'])===false && strpos($public,$state['id'])===false, 'no mutation controls, private markers, guard ID, token or nonce in diagnostic projection' );
gml_db_assert( $html === gap_render() && is_wp_error( gap_read(3) ) && strpos(gap_render(['1']),'class="widefat') === false, 'deterministic repeat read and rejected invalid page requests' );
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = [ 'manual_action' => 'invalid' ];
gml_db_assert( strpos( gap_render(), 'Use the read-only link' ) !== false, 'POST rejected before action dispatch' );
$_SERVER['REQUEST_METHOD'] = 'GET'; $_POST=[];
foreach ( [ 'manage_options','edit_post','manage_categories' ] as $deny ) {
    $filter = static function( $caps, $cap ) use ($deny) { return $cap === $deny ? ['do_not_allow'] : $caps; };
    add_filter( 'map_meta_cap', $filter, 99, 2 );
    $rejected = gap_read();
    gml_db_assert( is_wp_error($rejected) && $rejected->get_error_code()==='gml_resource_guard_forbidden' && strpos(gap_render(),$live)===false, 'permission denied: '.$deny );
    remove_filter( 'map_meta_cap', $filter, 99 );
}
foreach ( [ 'priority,context_type,source_text', 'SELECT m.id,m.resource_key', 'SELECT DISTINCT s.source_hash' ] as $needle ) {
    $fault = static function( $sql ) use ($needle) { return strpos($sql,$needle)!==false ? 'SELECT id FROM test_no_such_evidence' : $sql; };
    add_filter( 'query', $fault, 99 );
    $err = gap_render();
    remove_filter( 'query', $fault, 99 );
    gml_db_assert( strpos($err,'role="alert"')!==false && strpos($err,'test_no_such')===false && strpos($err,'widefat')===false && !$wpdb->get_var('SELECT @@in_transaction'), 'read failure closed without partial rows or leaked SQL' );
}
remove_filter( 'query', $trace );
gml_db_assert( ! in_array('unexpected',$verbs,true) && $stats['control']===3 && $stats['read']<65, 'SELECT only plus read-only transaction controls, no locks or write attempts' );
$wpdb->query('START TRANSACTION READ ONLY');
gml_db_assert( is_wp_error( gap_read() ) && (int)$wpdb->get_var('SELECT @@in_transaction')===1, 'caller transaction untouched' );
$wpdb->query('ROLLBACK');
$after = gap_digest();
$again = GML_Manual_Publish::review();
gml_db_assert( $before===$after && $again['token']===$review['token'] && $again['remaining']===$review['remaining'], 'guard CAS and all fixture tables unchanged including business options, schedules and outbox' );
gml_db_assert( $GLOBALS['gml_test_http_calls']===0, 'no HTTP requests attempted' );
echo 'METRICS ' . wp_json_encode([ 'snapshot_html_ms'=>$ms,'statements'=>$stats,'tuples'=>$data['total'],'counts'=>$data['counts'],'tables'=>count($before),'http_calls'=>$GLOBALS['gml_test_http_calls'],'html_bytes'=>strlen($html) ]) . "\n";
if ( $scenario === 'normal' ) {
    // A second connection adds an independent synthetic reference after the live set is read.
    $other = new wpdb(DB_USER,DB_PASSWORD,DB_NAME,DB_HOST);
    $late = gap_manifest('post:page:1999','complete');
    $late_h = md5($zh[0]);
    $inserted = false;
    $inject = static function($sql) use (&$inserted,$other,$late,$late_h,$r,$now) {
        if ( ! $inserted && strpos( $sql, 'priority,context_type,source_text' ) !== false ) {
            $inserted = true;
            if ( $other->insert( $r, [ 'resource_id'=>$late,'manifest_generation'=>2,'source_hash'=>$late_h,'created_at'=>$now ] ) !== 1 ) throw new RuntimeException('Concurrent insert failed');
        }
        return $sql;
    };
    add_filter( 'query', $inject, 99 );
    $prior = gap_read();
    remove_filter( 'query', $inject, 99 );
    $next = gap_read();
    gml_db_assert( $inserted && $prior === $data && $next['total']===16 && count($next['shared'][$late_h]['refs'])===1, 'concurrent commit excluded from current view and visible in next snapshot' );
    if ( is_writable('/evidence') ) {
        file_put_contents('/evidence/synthetic-view.html','<!doctype html><meta charset="utf-8"><title>Synthetic only</title><h1>Isolated fixture · synthetic data only</h1>'.$html);
        file_put_contents('/evidence/synthetic-rows.json',wp_json_encode([ 'synthetic_fixture'=>true, 'inspection'=>$data ],JSON_PRETTY_PRINT));
    }
}
echo "PASS: completed $scenario\n";
