<?php
ob_start();
require __DIR__.'/bootstrap.php';
gml_test_product_init();wp_set_current_user(1);
gml_db_assert(GML_Installer::activate()===true,'cache verification schema available');
update_option('home','http://gml-regression.test');update_option('siteurl','http://gml-regression.test');
update_option('gml_languages',[['code'=>'de','enabled'=>true],['code'=>'fr','enabled'=>true]]);
update_option('gml_source_lang','en');update_option('gml_multilingual_enabled',true);update_option('blog_public',1);
$ids=[];
for($i=0;$i<7;$i++){
 $id=wp_insert_post(['post_type'=>'page','post_status'=>'publish','post_title'=>'Cache fairness '.$i]);
 $r=GML_Resource_Identity::for_post($id);
 GML_Resource_Manifest_Store::save_complete($r,[['text'=>'Cache source '.$i]]);
 $ids[]=(int)GML_Resource_Manifest_Store::get_by_key($r->get_key())->id;
}
function cache_fixture_reset($ids){
 global $wpdb;
 $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",$wpdb->esc_like(GML_Page_Cache::CLUSTER_PREFIX).'%'));
 foreach($ids as $id)delete_option(GML_Resource_Cache_Worker::CURSOR_PREFIX.$id);
 delete_option('gml_resource_cache_rotation');
 wp_clear_scheduled_hook(GML_Resource_Cache_Worker::CONTINUE_HOOK);
}
cache_fixture_reset($ids);
$before=GML_Page_Cache::epoch($ids[0]);
$wpdb->query('START TRANSACTION');
GML_Page_Cache::invalidate_resources([$ids[0]]);
gml_db_assert(wp_next_scheduled(GML_Resource_Cache_Worker::CONTINUE_HOOK)===false,'transaction does not publish cache wakeup');
$wpdb->query('ROLLBACK');
gml_db_assert(GML_Page_Cache::epoch($ids[0])===$before && GML_Page_Cache::pending_clusters()===[],'rollback retains prior render epoch and no outbox');
$wpdb->query('START TRANSACTION');GML_Page_Cache::invalidate_resources([$ids[0]]);GML_Page_Cache::commit();
gml_db_assert(wp_next_scheduled(GML_Resource_Cache_Worker::CONTINUE_HOOK)!==false,'successful commit publishes short cache wakeup');
$epoch=GML_Page_Cache::epoch($ids[0]);$plan=GML_Page_Cache::pending_clusters()[0];
GML_Page_Cache::acknowledge_cluster($plan['name'],$plan['token']);
gml_db_assert(GML_Page_Cache::epoch($ids[0])===$epoch,'acknowledgement retains stable render epoch');
GML_Page_Cache::invalidate_resources([$ids[0]]);
$legacy=wp_generate_uuid4();
$wpdb->update($wpdb->options,['option_value'=>$legacy],['option_name'=>GML_Page_Cache::CLUSTER_PREFIX.$ids[0]]);
gml_db_assert(GML_Page_Cache::epoch($ids[0])===$legacy,'older-host dirty token fences a stale persisted render epoch');
gml_db_assert(GML_Page_Cache::acknowledge_cluster(GML_Page_Cache::CLUSTER_PREFIX.$ids[0],$legacy) && GML_Page_Cache::epoch($ids[0])===$legacy,'legacy acknowledgement stabilizes the verified epoch without reverting to older metadata');
cache_fixture_reset($ids);
$calls=[];$fail_id=$ids[0];
$adapter=static function($url,$c)use(&$calls,$fail_id){$calls[]=$c['resource_id'];return $c['resource_id']===$fail_id?['error'=>'synthetic_403']:true;};
$filter=static function()use(&$adapter){return ['fixture'=>$adapter];};
add_filter('gml_resource_cluster_cache_adapters',$filter);
add_filter('wp_doing_cron','__return_true');
GML_Page_Cache::invalidate_resources($ids);GML_Resource_Cache_Worker::run();
$first=GML_Resource_Cache_Worker::cursor($fail_id);
gml_db_assert(($first['providers']['0:fixture']['error']??'')==='synthetic_403' && $first['next_due']>time(),'failure retains bounded reason, attempts and backoff');
GML_Resource_Cache_Worker::run();
$plans=GML_Page_Cache::pending_clusters();
gml_db_assert(count($plans)===1 && $plans[0]['resource_id']===$fail_id,'failed first resource cannot starve later resources');
gml_db_assert(count(array_filter($calls,static function($id)use($fail_id){return $id===$fail_id;}))===1,'not-due failed resource is not retried during fair next pass');
cache_fixture_reset($ids);GML_Page_Cache::invalidate_resources([$ids[0]]);
$adapter=static function($url,$c,$previous){return ($previous['state']??'')==='requested'?['state'=>'verified','verified_at'=>time(),'scope'=>'anonymous_public_url_only']:['state'=>'requested','requested_at'=>time(),'next_due'=>time()+5];};
GML_Resource_Cache_Worker::run();$cursor=GML_Resource_Cache_Worker::cursor($ids[0]);
gml_db_assert(count(GML_Page_Cache::pending_clusters())===1 && $cursor['state']==='requested' && $cursor['offset']===0,'requested purge is not acknowledged as complete');
for($i=0;$i<3;$i++){
 $c=GML_Resource_Cache_Worker::cursor($ids[0]);$c['next_due']=0;update_option(GML_Resource_Cache_Worker::CURSOR_PREFIX.$ids[0],$c,false);
 GML_Resource_Cache_Worker::run();
}
gml_db_assert(GML_Page_Cache::pending_clusters()===[] && get_option('gml_resource_cache_worker_status')['last_result']['scope']==='anonymous_public_url_only','only verified URLs acknowledge the exact token');
cache_fixture_reset($ids);GML_Page_Cache::invalidate_resources([$ids[0]]);
$old=GML_Page_Cache::pending_clusters()[0]['token'];
$adapter=static function($url,$c)use($ids){GML_Page_Cache::invalidate_resources([$ids[0]]);return ['state'=>'verified','verified_at'=>time()];};
GML_Resource_Cache_Worker::run();
gml_db_assert(count(GML_Page_Cache::pending_clusters())===1 && GML_Page_Cache::pending_clusters()[0]['token']!==$old,'new mutation during callback cannot be consumed by old proof');
$adapter=static function(){return true;};GML_Resource_Cache_Worker::run();
gml_db_assert(get_option('gml_resource_cache_worker_status')['last_result']['state']==='adapter_confirmed','legacy bool true keeps contract without claiming anonymous proof');
$observed=get_option('gml_resource_cache_worker_status')['last_result'];GML_Resource_Cache_Worker::run();
gml_db_assert(get_option('gml_resource_cache_worker_status')['state']==='idle' && get_option('gml_resource_cache_worker_status')['last_result']===$observed,'idle recovery retains the last URL observation without claiming new verification');
cache_fixture_reset($ids);GML_Page_Cache::invalidate_resources([$ids[0]]);
$adapter=static function(){return ['error'=>str_repeat('failure_',80)];};GML_Resource_Cache_Worker::run();
$c=GML_Resource_Cache_Worker::cursor($ids[0]);
gml_db_assert(strlen($c['providers']['0:fixture']['error'])<=120,'diagnostic errors have bounded length');
cache_fixture_reset($ids);GML_Page_Cache::invalidate_resources([$ids[0]]);
$adapter=static function(){return ['error'=>'render_fields_changed','diagnostic'=>['observed_at'=>time(),'raw_html'=>'PRIVATE','differences'=>['body_digest'=>['signed_digest'=>str_repeat('a',64),'observed_digest'=>str_repeat('b',64)]]]];};
GML_Resource_Cache_Worker::run();$c=GML_Resource_Cache_Worker::cursor($ids[0]);$e=$c['providers']['0:fixture']['diagnostic']??[];
gml_db_assert(isset($e['differences']['body_digest']) && strpos(wp_json_encode($c),'PRIVATE')===false,'worker retains bounded mismatch evidence with the current token and never raw HTML');

wp_set_current_user(0);
gml_db_assert(GML_Resource_Cache_Worker::retry($ids[0])===false,'cache retry requires administrator permission');
wp_set_current_user(1);
$diag_before=GML_Page_Cache::pending_clusters();$wake=wp_next_scheduled(GML_Resource_Cache_Worker::CONTINUE_HOOK);
GML_Resource_Cache_Worker::diagnostics();
gml_db_assert(GML_Page_Cache::pending_clusters()===$diag_before && wp_next_scheduled(GML_Resource_Cache_Worker::CONTINUE_HOOK)===$wake,'diagnostic read does not purge, schedule or acknowledge');
gml_db_assert($GLOBALS['gml_test_http_calls']===0,'outbox mutation, mock worker and diagnostics never call a model or HTTP provider');

// A read failure must not masquerade as an empty outbox or a fresh cursor.
foreach ( [ 'scan', 'cursor', 'retry' ] as $test ) {
    cache_fixture_reset( $ids );
    GML_Page_Cache::invalidate_resources( [ $ids[0] ] );
    $plan = GML_Page_Cache::pending_clusters()[0];
    $calls = 0;
    $adapter = static function() use ( &$calls ) { $calls++; return true; };
    $key = GML_Resource_Cache_Worker::CURSOR_PREFIX . $ids[0];
    $previous = [ 'offset'=>2, 'token'=>$plan['token'], 'state'=>'retry', 'ack_attempts'=>2 ];
    update_option( $key, $previous, false );
    wp_clear_scheduled_hook( GML_Resource_Cache_Worker::CONTINUE_HOOK );
    $injected = false;
    $fault = static function( $sql ) use ( $wpdb, $test, $key, &$injected ) {
        $prefix = $test === 'scan' ? 'SELECT d.option_id,d.option_name' : "SELECT option_value FROM {$wpdb->options} WHERE option_name='$key'";
        if ( !$injected && strpos( $sql, $prefix ) === 0 ) {
            $injected = true;
            return 'SELECT id FROM missing_cache_read_fixture';
        }
        return $sql;
    };
    $suppressed = $wpdb->suppress_errors( true );
    add_filter( 'query', $fault );
    try {
        if ( $test === 'retry' ) $retry = GML_Resource_Cache_Worker::retry( $ids[0] );
        else GML_Resource_Cache_Worker::run();
    } finally { remove_filter( 'query', $fault ); $wpdb->suppress_errors( $suppressed ); }
    $status = get_option( 'gml_resource_cache_worker_status' );
    gml_db_assert( $injected && !$calls && GML_Resource_Cache_Worker::cursor( $ids[0] ) === $previous
        && GML_Page_Cache::token_matches( $plan['name'], $plan['token'] )
        && ( $test === 'retry' ? !$retry : ( $status['state'] === 'outbox_read_failed' && wp_next_scheduled( GML_Resource_Cache_Worker::CONTINUE_HOOK ) ) ),
        'preserve progress after cache read failure ' . $test );
    GML_Resource_Cache_Worker::run();
    gml_db_assert( GML_Page_Cache::pending_clusters() === [] && $calls === count( $plan['urls'] ), 'healthy read resumes ' . $test );
}

// Token reads must distinguish a DB outage from a newer resource version.
// Seed a real offset, then force one more tick during the outage.
foreach ( [ 'before_io', 'after_io', 'after_ack', 'due' ] as $stage ) {
    cache_fixture_reset( $ids );
    GML_Page_Cache::invalidate_resources( [ $ids[0] ] );
    $plan = GML_Page_Cache::pending_clusters()[0];
    $adapter = static function( $url ) use ( $plan ) {
        return $url === $plan['urls'][0] ? true : [ 'state'=>'requested', 'requested_at'=>time() ];
    };
    GML_Resource_Cache_Worker::run();
    $previous = GML_Resource_Cache_Worker::cursor( $ids[0] );
    gml_db_assert( $previous['offset'] === 1, "$stage fixture advanced one URL" );
    $previous['next_due'] = 0;
    update_option( GML_Resource_Cache_Worker::CURSOR_PREFIX . $ids[0], $previous, false );
    wp_clear_scheduled_hook( GML_Resource_Cache_Worker::CONTINUE_HOOK );
    $calls = 0;
    $adapter = static function() use ( &$calls, $stage ) {
        $calls++;
        return $stage === 'due' ? [ 'state'=>'requested', 'requested_at'=>time() ] : true;
    };
    $injected = false;
    $ack_failed = false;
    $fault = static function( $sql ) use ( $wpdb, $stage, $plan, &$injected, &$ack_failed, &$calls ) {
        $name = $plan['name'];
        if ( $stage === 'after_ack' && strpos( $sql, "DELETE FROM {$wpdb->options} WHERE option_name='$name'" ) === 0 ) {
            $ack_failed = true;
            return 'DELETE FROM missing_cache_ack_fixture WHERE id=0';
        }
        $token_read = strpos( $sql, "SELECT option_value FROM {$wpdb->options} WHERE option_name='$name'" ) === 0;
        if ( ( $token_read && ( $stage === 'before_io' || ( $stage === 'after_io' && $calls ) || $ack_failed ) )
            || ( $stage === 'due' && strpos( $sql, 'SELECT MIN(CASE WHEN c.option_value' ) === 0 ) ) {
            $injected = true;
            return 'SELECT id FROM missing_cache_token_fixture';
        }
        return $sql;
    };
    $suppressed = $wpdb->suppress_errors( true );
    add_filter( 'query', $fault );
    try {
        GML_Resource_Cache_Worker::run();
        if ( $stage !== 'due' ) GML_Resource_Cache_Worker::run();
    } finally { remove_filter( 'query', $fault ); $wpdb->suppress_errors( $suppressed ); }
    $status = get_option( 'gml_resource_cache_worker_status' );
    $wake = wp_next_scheduled( GML_Resource_Cache_Worker::CONTINUE_HOOK );
    $expected_calls = $stage === 'before_io' ? 0 : ( $stage === 'after_ack' ? count( $plan['urls'] ) - 1 : 1 );
    $current = GML_Resource_Cache_Worker::cursor( $ids[0] );
    gml_db_assert( $injected && $calls === $expected_calls && $status['state'] === 'outbox_read_failed'
        && $wake >= time() + 50 && $wake <= time() + 65 && GML_Page_Cache::token_matches( $plan['name'], $plan['token'] )
        && ( $stage === 'due' ? $current['offset'] === 1 && $current['state'] === 'requested' : $current === $previous ),
        "$stage retains the token and confirmed progress with bounded recovery" );
    $current['next_due'] = 0;
    update_option( GML_Resource_Cache_Worker::CURSOR_PREFIX . $ids[0], $current, false );
    $resumed = [];
    $adapter = static function( $url ) use ( &$resumed ) { $resumed[] = $url; return true; };
    GML_Resource_Cache_Worker::run();
    gml_db_assert( GML_Page_Cache::pending_clusters() === [] && $resumed === array_slice( $plan['urls'], 1 ), "$stage resumes exactly at the previous confirmed offset" );
}

// Even a legacy adapter's confirmation cannot stand in for durable outbox removal.
cache_fixture_reset($ids);
GML_Page_Cache::invalidate_resources([$ids[0]]);
$ack_calls=0;
$adapter=static function()use(&$ack_calls){$ack_calls++;return true;};
$plan=GML_Page_Cache::pending_clusters()[0];
$fault=static function($sql)use($wpdb,$plan){
    if(strpos($sql,"DELETE FROM {$wpdb->options} WHERE option_name=")===0 && strpos($sql,$plan['name'])!==false)
        return 'DELETE FROM missing_cache_ack_fixture WHERE id=0';
    return $sql;
};
$suppressed=$wpdb->suppress_errors(true);
add_filter('query',$fault);
try {
    GML_Resource_Cache_Worker::run();
    $failed_ack=GML_Resource_Cache_Worker::cursor($ids[0]);
    gml_db_assert(($failed_ack['state']??'')==='retry' && ($failed_ack['ack_attempts']??0)===1
        && $failed_ack['next_due']>=time()+25 && GML_Page_Cache::token_matches($plan['name'],$plan['token']),
        'failed legacy confirmation retains token with bounded ack retry');
    for($i=1;$i<GML_Resource_Cache_Worker::MAX_ATTEMPTS;$i++){
        $retry=GML_Resource_Cache_Worker::cursor($ids[0]);
        $retry['next_due']=0;
        update_option(GML_Resource_Cache_Worker::CURSOR_PREFIX.$ids[0],$retry,false);
        GML_Resource_Cache_Worker::run();
    }
} finally { remove_filter('query',$fault);$wpdb->suppress_errors($suppressed); }
gml_db_assert(GML_Resource_Cache_Worker::cursor($ids[0])['state']==='failed' && count($plan['urls'])===$ack_calls,'stop repeated ack failures without replaying successful URLs');
gml_db_assert(GML_Resource_Cache_Worker::retry($ids[0]),'explicit retry permitted after recovery');
GML_Resource_Cache_Worker::run();
gml_db_assert(GML_Page_Cache::pending_clusters()===[] && count($plan['urls'])===$ack_calls,'failed ack recovers without additional adapter calls');

echo "OK cache worker verification and post-commit regressions\n";
// A signed marker must stay with the exact HTML whose render it fenced.
remove_filter('wp_doing_cron','__return_true');
$post_id=(int)$wpdb->get_var($wpdb->prepare('SELECT object_id FROM '.GML_Resource_Manifest_Store::manifest_table().' WHERE id=%d',$ids[0]));
$GLOBALS['wp_query']=new WP_Query(['page_id'=>$post_id]);
$_SERVER['REQUEST_URI']=wp_parse_url(get_permalink($post_id),PHP_URL_PATH);
if(wp_parse_url(get_permalink($post_id),PHP_URL_QUERY)!==null)$_SERVER['REQUEST_URI'].='?'.wp_parse_url(get_permalink($post_id),PHP_URL_QUERY);
wp_set_current_user(0);http_response_code(200);
$snapshot=GML_Cache_Proof::start(null,'en');
$url=get_permalink($post_id);
$html='<!doctype html><html lang="en-US"><head><title>Cache original title</title><meta name="description" content="Original description"><meta name="robots" content="index,follow"><link rel="canonical" href="'.esc_attr($url).'"></head><body><h1>Original body</h1></body></html>';
$sealed=GML_Cache_Proof::seal($html,$snapshot);
if(!$snapshot || substr_count($sealed,'gml-cache-proof')!==1)echo 'PROOF_FIXTURE '.wp_json_encode(['snapshot'=>$snapshot,'uri'=>$_SERVER['REQUEST_URI'],'resource'=>GML_Resource_Identity::current_public()->to_array(),'is404'=>is_404(),'admin'=>is_admin(),'status'=>http_response_code()])."\n";
gml_db_assert($snapshot && substr_count($sealed,'gml-cache-proof')===1 && GML_Cache_Proof::verify($sealed,$snapshot)==='','fresh render seals and verifies title, description, robots, canonical and body');
$svg='<svg xmlns="http://www.w3.org/2000/svg"><defs>';
foreach(['mail','close','arrow','phone','bars'] as $icon)$svg.='<symbol id="icon-'.$icon.'"><title>Icon '.$icon.'</title><path d="M0 0L2 2"/></symbol>';
$svg.='</defs><use href="#icon-mail"/></svg>';
$svg_html=str_replace('</body>',$svg.'</body>',$html);
$svg_sealed=GML_Cache_Proof::seal($svg_html,$snapshot);
gml_db_assert(substr_count($svg_sealed,'gml-cache-proof')===1 && strpos($svg_sealed,$svg)!==false && GML_Cache_Proof::verify($svg_sealed,$snapshot)==='','five SVG symbol titles seal and verify without changing SVG bytes');
gml_db_assert(GML_Cache_Proof::verify(str_replace('Icon phone','Changed accessible icon',$svg_sealed),$snapshot)==='render_fields_changed','SVG accessible text remains covered by the signed body digest');
$diagnostic=null;$changed=str_replace('Icon phone','Changed accessible icon',$svg_sealed);
gml_db_assert(GML_Cache_Proof::verify($changed,$snapshot,'',$diagnostic)==='render_fields_changed' && array_keys($diagnostic['differences'])===['body_digest'],'signed verification identifies only the changed body field');
gml_db_assert(isset($diagnostic['rendered_at'],$diagnostic['observed_at']) && strpos(wp_json_encode($diagnostic),'Changed accessible icon')===false,'verification records real render/observation times and digests without page text');
$description_change=str_replace('Original description','New secret description',$svg_sealed);$diagnostic=null;
gml_db_assert(GML_Cache_Proof::verify($description_change,$snapshot,'',$diagnostic)==='render_fields_changed' && array_keys($diagnostic['differences'])===['description'],'head description mismatch has its own field evidence');
$unsafe=['observed_at'=>time(),'secret'=>'do-not-store','extraction_reason'=>'arbitrary-secret','differences'=>['title'=>['signed_digest'=>str_repeat('a',64),'observed_digest'=>str_repeat('b',64),'source_text'=>'hidden'],'unknown'=>['signed_digest'=>str_repeat('a',64),'observed_digest'=>str_repeat('b',64)]]];
$safe=GML_Cache_Proof::safe_diagnostic($unsafe);
gml_db_assert(array_keys($safe)===['observed_at','differences'] && array_keys($safe['differences'])===['title'] && count($safe['differences']['title'])===2,'diagnostic whitelist strips arbitrary keys and raw text');

$svg_only=str_replace('<title>Cache original title</title>','',$svg_html);
gml_db_assert(GML_Cache_Proof::seal($svg_only,$snapshot)===$svg_only && !GML_Cache_Proof::can_store(true),'SVG titles never allow a title-less document to be sealed');
$duplicate_title=str_replace('</title>','</title><title>Duplicate document title</title>',$html);
gml_db_assert(GML_Cache_Proof::seal($duplicate_title,$snapshot)===$duplicate_title && !GML_Cache_Proof::can_store(true),'two real document titles cannot be sealed');
$foreign='<svg><foreignObject><div><meta name="description" content="foreign"><meta name="robots" content="noindex"><link rel="canonical" href="https://foreign.invalid/"></div></foreignObject></svg>';
$foreign_sealed=GML_Cache_Proof::seal(str_replace('</body>',$foreign.'</body>',$html),$snapshot);
gml_db_assert(strpos($foreign_sealed,$foreign)!==false && GML_Cache_Proof::verify($foreign_sealed,$snapshot)==='','foreign SVG/body metadata is preserved but cannot supply document SEO fields');
$bad_signature=preg_replace_callback('/(<meta name="gml-cache-proof" content=")[^".]+[.]([a-f0-9])/',static function($m){return $m[0][strlen($m[0])-1]==='a'?substr($m[0],0,-1).'b':substr($m[0],0,-1).'a';},$svg_sealed,1);
gml_db_assert(GML_Cache_Proof::verify($bad_signature,$snapshot)==='invalid_render_signature','SVG-compatible extraction cannot bypass HMAC signature validation');
foreach(['lang="en-US"'=>['lang="de"','wrong_language'],'index,follow'=>['noindex,follow','robots_policy_mismatch']] as $old=>$case){
 $signed_wrong=GML_Cache_Proof::seal(str_replace($old,$case[0],$svg_html),$snapshot);
 gml_db_assert(GML_Cache_Proof::verify($signed_wrong,$snapshot)===$case[1],'signed SVG page still enforces '.$case[1]);
}
gml_db_assert(GML_Cache_Proof::verify($svg_sealed,$snapshot,'noindex')==='robots_policy_mismatch','response-header noindex still participates in signed SVG page policy');
$duplicate_proof=str_replace('</body>','<meta name="gml-cache-proof" content="extra"></body>',$svg_sealed);
gml_db_assert(GML_Cache_Proof::verify($duplicate_proof,$snapshot)==='missing_render_proof','a second body proof still violates global proof uniqueness');
$raw_head="<script>window.cacheExample='</head>';</script><!-- </head> -->";
$with_code=str_replace('</head>',$raw_head.'</head>',$html);
$code_sealed=GML_Cache_Proof::seal($with_code,$snapshot);
gml_db_assert(strpos($code_sealed,$raw_head)!==false && GML_Cache_Proof::verify($code_sealed,$snapshot)==='','head marker insertion preserves closing-head literals inside scripts and comments');
$open_head=str_replace('</head>','',$html);
gml_db_assert(GML_Cache_Proof::seal($open_head,$snapshot)===$open_head && !GML_Cache_Proof::can_store(true),'unclosed head cannot be marked cacheable without an inserted proof');
gml_db_assert(GML_Cache_Proof::seal($sealed,$snapshot)===$sealed && !GML_Cache_Proof::can_store(true),'fresh rendering never stores nested or duplicate proof markers');
foreach(['Cache original title'=>'Changed title','Original description'=>'Changed description','Original body'=>'Changed body','index,follow'=>'noindex,follow','lang="en-US"'=>'lang="de"'] as $old=>$new){
 gml_db_assert(GML_Cache_Proof::verify(str_replace($old,$new,$sealed),$snapshot)!=='','changed '.$old.' cannot reuse a signed marker');
}
$next=$snapshot;$next['epoch']=wp_generate_uuid4();
gml_db_assert(GML_Cache_Proof::verify($sealed,$next)==='old_render_version','old cached HTML cannot be stamped with a current version header');
GML_Page_Cache::invalidate_resources([$ids[0]]);
gml_db_assert(GML_Cache_Proof::seal($html,$snapshot)===$html,'mutation during render prevents a fresh proof from being attached');
gml_db_assert(!GML_Cache_Proof::can_store(true),'changed render cannot poison the current GML transient namespace without a valid proof');
echo "OK cache HTML render fencing regressions\n";
wp_set_current_user(1);add_filter('wp_doing_cron','__return_true');
cache_fixture_reset($ids);GML_Page_Cache::invalidate_resources([$ids[0]]);
$adapter=static function(){delete_option(GML_Resource_Cache_Worker::LOCK);return true;};
GML_Resource_Cache_Worker::run();
gml_db_assert(count(GML_Page_Cache::pending_clusters())===1,'lost lease cannot acknowledge an outbox token');
$peer_calls = [];
$peers = static function( $adapters ) use ( &$peer_calls ) {
    return [
        'contract' => static function( $url ) use ( &$peer_calls ) { $peer_calls['contract'][] = $url; return true; },
        'public' => static function( $url ) use ( &$peer_calls ) { $peer_calls['public'][] = $url; return [ 'state'=>'verified', 'verified_at'=>time() ]; },
    ] + $adapters;
};
add_filter( 'gml_resource_cluster_cache_adapters', $peers, 99 );
$failed_calls=0;$adapter=static function()use(&$failed_calls){$failed_calls++;return ['error'=>'persistent_failure','diagnostic'=>['observed_at'=>time()]];};
for($i=0;$i<6;$i++){if($i){$cursor=GML_Resource_Cache_Worker::cursor($ids[0]);$cursor['next_due']=0;update_option(GML_Resource_Cache_Worker::CURSOR_PREFIX.$ids[0],$cursor,false);}GML_Resource_Cache_Worker::run();}
$c=GML_Resource_Cache_Worker::cursor($ids[0]);
gml_db_assert($c['state']==='failed' && $c['next_due']===null && $c['providers']['0:fixture']['attempts']===6,'persistent failure remains durable after six attempts with automatic retry stopped');
GML_Resource_Cache_Worker::run();
gml_db_assert($failed_calls===6 && get_option('gml_resource_cache_worker_status')['state']==='manual_required','terminal failure never silently resumes or produces a seventh automatic purge');
gml_db_assert(GML_Resource_Cache_Worker::retry($ids[0])===true,'explicit cache-only retry rearms failed work');
$rearmed = GML_Resource_Cache_Worker::cursor( $ids[0] )['providers'];
gml_db_assert( !isset( $rearmed['0:fixture']['diagnostic'] ) && isset( get_option( 'gml_resource_cache_worker_status' )['last_error']['diagnostic']['observed_at'] ), 'explicit retry separates the previous observation from the active attempt' );
gml_db_assert( $rearmed['0:public']['state']==='verified' && $rearmed['0:contract']['state']==='adapter_confirmed', 'successful peer receipts retain their distinct proof scopes' );
$expected_urls = GML_Page_Cache::pending_clusters()[0]['urls'];
$adapter=static function(){return true;};GML_Resource_Cache_Worker::run();
gml_db_assert(GML_Page_Cache::pending_clusters()===[],'explicit retry can finish without recreating translation work');
gml_db_assert( $peer_calls['contract'] === $expected_urls && $peer_calls['public'] === $expected_urls, 'same-version retry never dispatches an already confirmed peer twice' );
remove_filter( 'gml_resource_cluster_cache_adapters', $peers, 99 );
cache_fixture_reset($ids);
$throw=static function(){throw new RuntimeException('synthetic scheduler extension failure');};
add_filter('pre_schedule_event',$throw);
$wpdb->query('START TRANSACTION');GML_Page_Cache::invalidate_resources([$ids[0]]);
$committed=GML_Page_Cache::commit();remove_filter('pre_schedule_event',$throw);
gml_db_assert($committed!==false && count(GML_Page_Cache::pending_clusters())===1,'post-commit scheduling failure never reports committed mutation as rollback');
remove_filter('wp_doing_cron','__return_true');
update_option('show_on_front','posts');
$front=GML_Resource_Identity::front_page();$posts=GML_Resource_Identity::posts_page();
foreach([$front,$posts] as $r)GML_Resource_Manifest_Store::save_complete($r,[['text'=>'Shared home alias']]);
$front_before=GML_Cache_Proof::snapshot($front,'en',$front->get_source_url());
$posts_before=GML_Cache_Proof::snapshot($posts,'en',$posts->get_source_url());
gml_db_assert($front_before && $front_before===$posts_before,'default blog home aliases use the existing public route identity for proof');
$alias=GML_Resource_Manifest_Store::get_by_key($posts->get_key());
GML_Page_Cache::invalidate_resources([(int)$alias->id]);
gml_db_assert(GML_Cache_Proof::snapshot($front,'en',$front->get_source_url())!==$front_before,'mutation of any home alias fences the shared URL proof');
update_option('show_on_front','page');update_option('page_on_front',$post_id);update_option('page_for_posts',0);
$static_front=GML_Resource_Identity::front_page();$unassigned_posts=GML_Resource_Identity::posts_page();
gml_db_assert(GML_Resource_Manifest_Store::save_complete($static_front,[['text'=>'Static alias body','context_type'=>'text']])===true && GML_Resource_Manifest_Store::save_complete($unassigned_posts,[['text'=>'Static alias body','context_type'=>'text']])===true,'static front and unassigned blog alias have current manifests');
$static_snapshot=GML_Cache_Proof::snapshot($static_front,'en',$static_front->get_source_url());
gml_db_assert($static_snapshot && $static_snapshot===GML_Cache_Proof::snapshot($unassigned_posts,'en',$unassigned_posts->get_source_url()),'static home and unassigned blog alias verify the actual public front-page identity');
$static_alias=GML_Resource_Manifest_Store::get_by_key($unassigned_posts->get_key());GML_Page_Cache::invalidate_resources([(int)$static_alias->id]);
gml_db_assert(GML_Cache_Proof::snapshot($static_front,'en',$static_front->get_source_url())!==$static_snapshot,'static-home alias mutation still invalidates the shared signed proof');
$assigned_id=wp_insert_post(['post_type'=>'page','post_status'=>'publish','post_title'=>'Assigned separate blog']);update_option('page_for_posts',$assigned_id);$assigned=GML_Resource_Identity::posts_page();GML_Resource_Manifest_Store::save_complete($assigned,[['text'=>'Assigned blog body','context_type'=>'text']]);
$assigned_snapshot=GML_Cache_Proof::snapshot($assigned,'en',$assigned->get_source_url());
gml_db_assert($assigned_snapshot && $assigned_snapshot['resource_id']!==GML_Cache_Proof::snapshot($static_front,'en',$static_front->get_source_url())['resource_id'],'explicit separate blog page keeps its independent proof identity');
echo "OK cache lease, scheduler and shared URL regressions\n";
// Read-only public cache probes must not enqueue on a MISS with active AI.
class GML_Cache_Enqueue_Fixture extends GML_Translator {
    protected function ai_translation_available(){return true;}
}
$old_pause=get_option('gml_translation_paused',false);$old_circuit=get_option('gml_translation_circuit_breaker',false);
update_option('gml_translation_paused',false);delete_option('gml_translation_circuit_breaker');
$text='Read only cache probe '.wp_generate_uuid4();$hash=md5($text);
$parsed=['nodes'=>[['hash'=>$hash,'text'=>$text,'context_type'=>'text']]];
$count=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}gml_queue");
add_filter('gml_translation_frontend_enqueue','__return_false');
$translated=(new GML_Cache_Enqueue_Fixture())->translate($parsed,'de');
gml_db_assert((int)$wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}gml_queue")===$count && empty($translated['replacements']),'public probe MISS with available AI reads stored translations without enqueue');
remove_filter('gml_translation_frontend_enqueue','__return_false');
(new GML_Cache_Enqueue_Fixture())->translate($parsed,'de');
gml_db_assert((int)$wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}gml_queue")===$count+1,'ordinary frontend missing-text enqueue behavior is preserved');
$wpdb->delete($wpdb->prefix.'gml_queue',['source_hash'=>$hash]);
update_option('gml_translation_paused',$old_pause);
if($old_circuit===false)delete_option('gml_translation_circuit_breaker');else update_option('gml_translation_circuit_breaker',$old_circuit);
gml_db_assert($GLOBALS['gml_test_http_calls']===0,'cache read-only guard never invokes a model provider');
echo "OK read-only public probe enqueue regression\n";
if(class_exists('GML_Gettext_Filter')){
 $gettext_old_pause=get_option('gml_translation_paused',false);update_option('gml_translation_paused',false);
 $old_ai=get_option('gml_ai_translation_enabled',false);$old_engine=get_option('gml_translation_engine','gemini');$old_key=get_option('gml_api_key_encrypted','');
 update_option('gml_ai_translation_enabled',true);update_option('gml_translation_engine','gemini');update_option('gml_api_key_encrypted','AIzaCacheOnlySyntheticFixture');
 $ref=new ReflectionClass('GML_Gettext_Filter');$gettext=$ref->newInstanceWithoutConstructor();
 $text='Read only gettext probe '.wp_generate_uuid4();$hash=md5($text);
 foreach(['dict'=>[],'source_lang'=>'en','target_lang'=>'de'] as $key=>$value){$p=$ref->getProperty($key);$p->setAccessible(true);$p->setValue($gettext,$value);}
 $count=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}gml_queue");
 add_filter('gml_translation_frontend_enqueue','__return_false');$gettext->filter_gettext($text,$text,'isolated');$gettext->flush_pending();
 gml_db_assert((int)$wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}gml_queue")===$count,'public probe gettext shutdown cannot enqueue with active AI');
 remove_filter('gml_translation_frontend_enqueue','__return_false');$gettext->flush_pending();
 gml_db_assert((int)$wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}gml_queue")===$count,'unrendered ordinary gettext lookup cannot create queue work');
 $parsed=(new GML_HTML_Parser())->parse('<html><head></head><body><button>'.esc_html($text).'</button></body></html>');(new GML_Cache_Enqueue_Fixture())->translate($parsed,'de');
 gml_db_assert((int)$wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}gml_queue")===$count+1,'rendered gettext miss still uses the ordinary HTML translation queue');
 $wpdb->delete($wpdb->prefix.'gml_queue',['source_hash'=>$hash]);
 update_option('gml_ai_translation_enabled',$old_ai);update_option('gml_translation_engine',$old_engine);update_option('gml_api_key_encrypted',$old_key);update_option('gml_translation_paused',$gettext_old_pause);
}
echo "OK read-only gettext enqueue regression\n";

$extra=static function($urls,$resource){return [null,'',$resource->get_source_url(),home_url('/gml-sitemap.xml')];};
add_filter('gml_resource_cluster_extra_urls',$extra,10,2);
$urls=GML_Page_Cache::cluster_urls(GML_Resource_Identity::front_page());
remove_filter('gml_resource_cluster_extra_urls',$extra,10);
gml_db_assert(count($urls)===4 && !in_array('',$urls,true) && !in_array(null,$urls,true),'owned index endpoints extend the existing URL plan with deduplication and empty-value protection');
echo "OK owned index URL extension regression
";
