<?php
/** Synthetic current-manifest migration; real SQL/proofs, bounded mocked HTTP. */
$_SERVER['SERVER_SOFTWARE']='LiteSpeed';$_SERVER['LSWS_EDITION']='Openlitespeed isolated';
foreach(['LSCWP_V'=>'7.9.4','LITESPEED_ON'=>true,'LITESPEED_SERVER_TYPE'=>'LITESPEED_SERVER_OLS']as$k=>$v)if(!defined($k))define($k,$v);
require __DIR__.'/bootstrap.php';gml_test_product_init();wp_set_current_user(1);
$case=$argv[1]??'valid';
if(strpos($case,'child-')===0){
 if($case==='child-epoch'){GML_Page_Cache::invalidate_resources([(int)$argv[2]]);echo "CHILD_MUTATED\n";}
 elseif($case==='child-lease'){$wpdb->delete($wpdb->options,['option_name'=>GML_Resource_Cache_Worker::LOCK]);echo "CHILD_LEASE_REMOVED\n";}
 elseif($case==='child-hold'){$dir=$argv[3];$wpdb->query('START TRANSACTION');$wpdb->get_row($wpdb->prepare('SELECT * FROM '.GML_Resource_Manifest_Store::manifest_table().' WHERE id=%d FOR UPDATE',(int)$argv[2]));file_put_contents($dir.'/ready','1');usleep(600000);GML_Page_Cache::invalidate_resources([(int)$argv[2]]);$wpdb->query('COMMIT');echo "CHILD_COMMITTED\n";}
 exit;
}
$checks=[];function cr_check($ok,$label){global$checks;$checks[]=['pass'=>(bool)$ok,'label'=>$label];if(!$ok)throw new RuntimeException('FAIL '.$label);}
cr_check(GML_Installer::activate()===true,'schema available');
delete_option(GML_Manual_Publish::OPTION); // Previous synthetic test fixture only.
foreach(['litespeed_purge_url','litespeed_tag_add','litespeed_purge']as$hook)add_action($hook,static function(){});
GML_LiteSpeed_Cache_Adapter::register_hooks();remove_filter('gml_resource_cluster_extra_urls',['GML_LiteSpeed_Cache_Adapter','index_urls']);
update_option('permalink_structure','/%postname%/');$wp_rewrite->init();update_option('gml_source_lang','en');update_option('gml_languages',array_map(static function($l){return['code'=>$l,'enabled'=>true,'paused'=>false];},['es','de','ru','fr']));update_option('blog_public',1);update_option('gml_multilingual_enabled',true);update_option('gml_ai_translation_enabled',true);update_option('gml_translation_paused',false);GML_Translation_Credentials::save('synthetic-never-sent','gemini');update_option('gml_translation_engine','gemini');
$unique=$case.'-'.wp_rand(10000,99999999);
$term=wp_insert_term('Migration source '.$unique,'category',['slug'=>'migration-source-'.$unique]);$target_id=wp_insert_post(['post_type'=>'page','post_status'=>'publish','post_title'=>'Migration destination '.$case,'post_name'=>'migration-target-'.$unique,'post_content'=>'<p>Synthetic migration prose '.$unique.'</p>']);
$source=GML_Resource_Identity::for_term($term['term_id'],'category');$target=GML_Resource_Identity::for_post($target_id);$body_text='Synthetic migration prose '.$unique;
$node=['text'=>$body_text,'hash'=>md5($body_text),'context_type'=>'text'];
foreach(['es','de','ru','fr']as$lang)GML_Translation_Memory::insert_missing_batch([['source_text'=>$body_text,'source_hash'=>md5($body_text),'source_lang'=>'en','target_lang'=>$lang,'translated_text'=>strtoupper($lang).' human '.$body_text,'context_type'=>'text','status'=>$lang==='es'?'auto':'manual']]);
cr_check(GML_Resource_Manifest_Store::save_complete($target,[$node])===true,'target inventory stored');$tm=GML_Resource_Manifest_Store::get_by_key($target->get_key());
if ( $case === 'valid' ) {
    // A real database read error for a live page must not turn a public
    // 404 into confirmation that the URL is historical.
    $url = $target->get_source_url();
    $live = [ 'resource_id'=>(int) $tm->id, 'resource_key'=>$target->get_key(), 'urls'=>[ $url ] ];
    $requested = [ 'state'=>'requested', 'requested_at'=>time()-10 ];
    $count = 0;
    $missing = static function() use ( &$count ) {
        $count++;
        return [ 'response'=>[ 'code'=>404 ], 'headers'=>[], 'body'=>'Missing' ];
    };
    $injected = false;
    $bad = static function( $sql ) use ( &$injected, $wpdb, $target_id ) {
        if ( strpos( $sql, "SELECT * FROM {$wpdb->posts} WHERE ID = $target_id LIMIT 1" ) === 0 ) {
            $injected = true;
            return 'SELECT id FROM absent_resource_fixture';
        }
        return $sql;
    };
    add_filter( 'pre_http_request', $missing, 99 );
    wp_cache_delete( $target_id, 'posts' );
    $old = $wpdb->suppress_errors( true );
    add_filter( 'query', $bad );
    try { $fault = GML_LiteSpeed_Cache_Adapter::consume( $url, $live, $requested ); }
    finally { remove_filter( 'query', $bad ); $wpdb->suppress_errors( $old ); }
    gml_db_assert( $injected && ( $fault['error'] ?? '' ) === 'cache_resource_unavailable' && !$count,
        'database error cannot verify a current 404 as retired, got ' . ( $fault['scope'] ?? $fault['error'] ?? 'unknown' ) );
    $current = GML_LiteSpeed_Cache_Adapter::consume( $url, $live, $requested );
    $retired = GML_LiteSpeed_Cache_Adapter::consume( home_url( '/former-fixture/' ), $live, $requested );
    remove_filter( 'pre_http_request', $missing, 99 );
    gml_db_assert( ( $current['error'] ?? '' ) === 'public_http_404' && ( $retired['scope'] ?? '' ) === 'anonymous_removed_url'
        && $count === 2, 'current and genuinely retired 404 responses remain distinct after recovery' );
}
$chain=[$source->get_source_url(),$target->get_source_url()];if($case==='chain')array_splice($chain,1,0,[home_url('/known-middle/'),home_url('/known-last/')]);
cr_check(GML_Resource_Manifest_Store::record_state($source,'permanent_redirect',['destination'=>$target->get_source_url(),'chain'=>$chain])===true,'existing manifest records explicit fixture migration');$sm=GML_Resource_Manifest_Store::get_by_key($source->get_key());
$fixture=['source'=>$source,'target'=>$target,'source_row'=>$sm,'target_row'=>$tm,'chain'=>$chain,'body'=>$body_text];$GLOBALS['cr_fixture']=$fixture;
if($case==='manual-preserved'){
 $new='Unpublished human preparation '.$unique;$tr=['fr'=>'Préparation humaine isolée'];$preview=GML_Manual_Publish::preview([$target->get_key()],$new,$tr,'text');cr_check(!is_wp_error($preview),'native manual preview succeeds'.(is_wp_error($preview)?': '.$preview->get_error_code().' '.$preview->get_error_message():''));$prepared=GML_Manual_Publish::prepare([$target->get_key()],$new,$tr,'text',$preview['token']);cr_check(!is_wp_error($prepared),'native local AI protection remains active during cache work');
}
$tm_before=$wpdb->get_results("SELECT * FROM {$wpdb->prefix}gml_index ORDER BY id",ARRAY_A);$queue_before=$wpdb->get_results("SELECT * FROM {$wpdb->prefix}gml_queue ORDER BY id",ARRAY_A);$guard_before=GML_Manual_Publish::state();$ai_before=array_map('get_option',['gml_multilingual_enabled','gml_ai_translation_enabled','gml_translation_paused','gml_languages']);
function cr_cluster(){global$sm,$wpdb;$id=(int)$wpdb->get_var($wpdb->prepare("SELECT option_id FROM {$wpdb->options} WHERE option_name=%s",GML_Page_Cache::CLUSTER_PREFIX.$sm->id));foreach(GML_Page_Cache::pending_clusters(1,false,max(0,$id-1))as$c)if($c['resource_id']===(int)$sm->id)return$c;throw new RuntimeException('Source outbox missing');}
function cr_html($lang,$url,$mode=''){
 global$target,$body_text;
 $e=GML_Cache_Proof::snapshot($target,$lang,$url);if(!$e)throw new RuntimeException('Target snapshot unavailable');
 $index=$e['indexable'];$canonical=$mode==='wrong-canonical'?home_url('/unexpected-target/'):$url;$actual_lang=$mode==='wrong-language'?'zz':$lang;$robots=$index?'index,follow':'noindex,follow';if($mode==='wrong-robots')$robots=$index?'noindex,follow':'index,follow';
 $html='<html lang="'.$actual_lang.'"><head><title>Synthetic migration target</title><meta name="robots" content="'.$robots.'">'.($mode==='noindex-target'?'':'<link rel="canonical" href="'.esc_attr($canonical).'">').'</head><body><p>'.esc_html($body_text).'</p></body></html>';
 $fields=GML_Cache_Proof::fields($html,true,$reason,!empty($e['indexable']));if(!$fields)throw new RuntimeException('Cannot sign target fixture '.$reason);
 if($mode==='old-proof')$e['epoch']=wp_generate_uuid4();
 $json=wp_json_encode(['v'=>GML_Cache_Proof::VERSION,'snapshot'=>$e,'fields'=>$fields,'rendered_at'=>time()]);$token=base64_encode($json).'.'.hash_hmac('sha256',$json,wp_salt('auth'));if($mode==='bad-signature')$token=substr($token,0,-1).(substr($token,-1)==='a'?'b':'a');
 if($mode!=='no-proof')$html=str_replace('</head>','<meta name="gml-cache-proof" content="'.esc_attr($token).'"></head>',$html);
 if($mode==='body-change')$html=str_replace('</p>',' actual new data</p>',$html);
 return$html;
}
$calls=[];$target_calls=0;$changed=false;
$http=static function($pre,$args,$url)use(&$calls,&$target_calls,&$changed,$case,$chain,$source,$target,$sm,$tm){
 $calls[]=['url'=>$url,'method'=>$args['method']??'GET'];cr_check(($args['cookies']??[])===[]&&($args['redirection']??0)===0,'transport remains cookie-free and never auto-follows');
 if(strpos($url,'admin-ajax.php')!==false)return['response'=>['code'=>200],'headers'=>['content-type'=>'application/json'],'body'=>'{"success":true,"data":{"state":"requested"}}'];
 $local=remove_query_arg('gml_crawl',$url);$langs=GML_Language_Utils::local_configured_codes(true,true);$lang=GML_URL_Helper::detect_language(GML_URL_Helper::strip_home_path(wp_parse_url($local,PHP_URL_PATH)),$langs)?:'en';
 $mapped=array_map(static function($u)use($lang){return GML_URL_Helper::get_language_url($u,$lang,'en',get_option('gml_languages'));},$chain);
 $at=array_search($local,$mapped,true);
 if($at!==false&&$at<count($mapped)-1){$next=$mapped[$at+1];$code=$case==='valid308'?308:301;
  if($case==='source200')$code=200;elseif($case==='wrong-destination')$next=home_url('/unexpected-home/');elseif($case==='foreign')$next='https://outside.invalid/destination/';elseif($case==='loop')$next=$mapped[0];elseif($case==='temporary')$code=302;
  return['response'=>['code'=>$code],'headers'=>['location'=>$next,'content-type'=>'text/html'],'body'=>''];
 }
 if($at===count($mapped)-1){
  $target_calls++;$code=$case==='target404'?404:($case==='target500'?500:($case==='extra-hop'?301:200));$body=cr_html($lang,$local,$case);$headers=['content-type'=>'text/html'];if($case==='extra-hop')$headers['location']=$mapped[0];if($case==='header-robots')$headers['x-robots-tag']='noindex';
  if($case==='header-repeat')$headers['x-robots-tag']=['index,follow','noindex'];
  if($case==='header-invalid')$headers['content-type']='text/htmlish; charset=UTF-8';
  if($case==='header-multiple')$headers['content-type']=['text/html','text/plain'];
  if($case==='header-good'){$headers['content-type']='Text/HTML; charset=UTF-8';$headers['x-robots-tag']=['index','follow'];}
  if($case==='header-conflict')$headers['content-type']='text/plain; comment="text/html"';

  if(!$changed&&in_array($case,['flight-target','flight-source','flight-relation'],true)){$changed=true;if($case==='flight-target')GML_Page_Cache::invalidate_resources([(int)$tm->id]);elseif($case==='flight-source')GML_Page_Cache::invalidate_resources([(int)$sm->id]);else GML_Resource_Manifest_Store::mark_stale_by_key($source->get_key());}
  return['response'=>['code'=>$code],'headers'=>$headers,'body'=>$body];
 }
 return new WP_Error('unmapped_test_transport');
};add_filter('pre_http_request',$http,99,3);
if($case==='noindex-target')add_filter('gml_translation_resource_indexable',static function($v,$r)use($target){return$r->get_key()===$target->get_key()?false:$v;},10,2);
if($case==='bad-chain'){$wpdb->update(GML_Resource_Manifest_Store::manifest_table(),['redirect_chain'=>wp_json_encode([$source->get_source_url(),'https://outside.invalid/'])],['id'=>$sm->id]);}
elseif($case==='source-generation'){$wpdb->update(GML_Resource_Manifest_Store::manifest_table(),['global_generation'=>0],['id'=>$sm->id]);}
elseif($case==='target-generation'){$wpdb->update(GML_Resource_Manifest_Store::manifest_table(),['global_generation'=>0],['id'=>$tm->id]);}
elseif($case==='missing-relation'){$wpdb->update(GML_Resource_Manifest_Store::manifest_table(),['discovery_state'=>'complete','redirect_destination'=>null,'redirect_chain'=>null],['id'=>$sm->id]);}
elseif($case==='stale-source')GML_Resource_Manifest_Store::mark_stale_by_key($source->get_key());
elseif($case==='stale-target')GML_Resource_Manifest_Store::mark_stale_by_key($target->get_key());
$previous=['state'=>'requested','requested_at'=>time()-5];
$positive=['header-good','valid','valid308','chain','noindex-target','manual-preserved'];
$worker_cases=['worker-flow','progress-target','guard-target','guard-sql','guard-commit','guard-lease','guard-blocker'];
if(!in_array($case,$worker_cases,true)){
 foreach(['en','es','de','ru','fr']as$lang){$url=GML_URL_Helper::get_language_url($source->get_source_url(),$lang,'en',get_option('gml_languages'));$result=GML_LiteSpeed_Cache_Adapter::consume($url,cr_cluster(),$previous);
  if ($case === 'header-repeat') cr_check(($result['error'] ?? '') === 'robots_policy_mismatch', 'honor repeated robots headers');
  if (in_array($case, ['header-invalid','header-multiple','header-conflict'], true)) cr_check(($result['error'] ?? '') === 'public_not_html', 'invalid media type fails closed');
  if(in_array($case,$positive,true))cr_check(($result['scope']??'')==='anonymous_permanent_redirect_to_resource','known migration verifies independent '.$lang.' target');
  else cr_check(($result['state']??'')!=='verified'&&!empty($result['error']),'invalid migration/proof/version never verifies '.$case.' '.$lang);
  if(strpos($case,'flight-')===0)break;
 }
 cr_check(GML_Page_Cache::token_matches(cr_cluster()['name'],cr_cluster()['token']),'direct adapter observation never acknowledges the resource');
}else{
 // Keep only the source fixture outbox, leaving target epoch and all TM data intact.
 $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND option_name<>%s",$wpdb->esc_like(GML_Page_Cache::CLUSTER_PREFIX).'%',$source_name=GML_Page_Cache::CLUSTER_PREFIX.$sm->id));
 add_filter('wp_doing_cron','__return_true');$initial=cr_cluster();$guard_hits=0;$triggered=false;$fault=null;$child=null;$dir=null;
 if(in_array($case,['guard-target','guard-sql','guard-commit','guard-lease','guard-blocker'],true)){
  $fault=static function($sql)use($case,&$guard_hits,&$triggered,&$child,&$dir,$tm,$wpdb){
   if(strpos($sql,'SELECT m.id FROM '.GML_Resource_Manifest_Store::manifest_table().' m INNER JOIN')===0){$guard_hits++;
    if($case==='guard-sql')return'SELECT * FROM cr_nonexistent_guard_table';
    if(!$triggered&&$case==='guard-target'){$triggered=true;$out=[];$exit=0;exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg(__FILE__).' child-epoch '.(int)$tm->id.' 2>&1',$out,$exit);cr_check($exit===0&&strpos(implode("\n",$out),'CHILD_MUTATED')!==false,'independent target update commits before confirmation locks');}
    if(!$triggered&&$case==='guard-lease'){$triggered=true;$out=[];$exit=0;exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg(__FILE__).' child-lease 2>&1',$out,$exit);cr_check($exit===0&&strpos(implode("\n",$out),'CHILD_LEASE_REMOVED')!==false,'independent process removes lease before final confirmation');}
    if(!$triggered&&$case==='guard-blocker'){$triggered=true;$dir=sys_get_temp_dir().'/cr-blocker-'.wp_generate_uuid4();mkdir($dir);$child=proc_open([PHP_BINARY,__FILE__,'child-hold',(string)$tm->id,$dir],[1=>['file',$dir.'/stdout','w'],2=>['file',$dir.'/stderr','w']],$pipes);$end=microtime(true)+15;while(!is_file($dir.'/ready')&&microtime(true)<$end)usleep(10000);cr_check(is_file($dir.'/ready'),'independent target writer holds lock before confirmation SELECT');}

   }
   if($case==='guard-commit'&&$sql==='COMMIT'&&$guard_hits>0)return'SELECT * FROM cr_nonexistent_commit_fault';
   return$sql;
  };$wpdb->suppress_errors(true);add_filter('query',$fault);
 }
 GML_Resource_Cache_Worker::run();$cursor=GML_Resource_Cache_Worker::cursor($sm->id);cr_check(($cursor['state']??'')==='requested'&&($cursor['offset']??-1)===0,'purge submission remains pending before public verification');
 $first_gets=0;$rounds=0;
 for($i=0;$i<18;$i++){
  $cursor=GML_Resource_Cache_Worker::cursor($sm->id);if(($cursor['state']??'')==='failed')break;$cursor['next_due']=0;update_option(GML_Resource_Cache_Worker::CURSOR_PREFIX.$sm->id,$cursor,false);
  GML_Resource_Cache_Worker::run();$rounds++;
  $cursor=GML_Resource_Cache_Worker::cursor($sm->id);
  if($case==='progress-target'&&!$triggered&&($cursor['offset']??0)>=1){$triggered=true;$first_gets=count(array_filter($calls,static function($c)use($source){return$c['url']===$source->get_source_url();}));GML_Page_Cache::invalidate_resources([(int)$tm->id]);}
  if(in_array($case,['guard-target','guard-blocker'],true)&&$triggered){if($child){cr_check(proc_close($child)===0&&strpos(file_get_contents($dir.'/stdout'),'CHILD_COMMITTED')!==false,'independent target mutation commits while confirmation waits');$child=null;}cr_check(GML_Page_Cache::token_matches($initial['name'],$initial['token']),'changed target cannot acknowledge prior-language progress');remove_filter('query',$fault);$case_recover=true;break;}
  if($case==='guard-lease'&&$triggered){cr_check(GML_Page_Cache::token_matches($initial['name'],$initial['token']),'lost final lease prevents acknowledgement');remove_filter('query',$fault);$case_recover=true;break;}
  if(!GML_Page_Cache::token_matches($initial['name'],$initial['token']))break;
 }
 if(in_array($case,['guard-sql','guard-commit'],true)){
  cr_check($guard_hits>=6&&($cursor['state']??'')==='failed'&&($cursor['ack_attempts']??0)===6,'confirmation SQL/commit faults stop after existing six-attempt bound');cr_check(GML_Page_Cache::token_matches($initial['name'],$initial['token']),'failed confirmation transaction retains the source outbox');GML_Resource_Cache_Worker::run();cr_check(GML_Resource_Cache_Worker::cursor($sm->id)['state']==='failed','terminal confirmation failure does not silently resume');remove_filter('query',$fault);cr_check(GML_Resource_Cache_Worker::retry($sm->id),'native cache-only retry rearms confirmation');
 }
 if(in_array($case,['guard-sql','guard-commit','guard-target','guard-lease','guard-blocker'],true))for($i=0;$i<14&&GML_Page_Cache::token_matches($initial['name'],$initial['token']);$i++){$cursor=GML_Resource_Cache_Worker::cursor($sm->id);$cursor['next_due']=0;update_option(GML_Resource_Cache_Worker::CURSOR_PREFIX.$sm->id,$cursor,false);GML_Resource_Cache_Worker::run();}
 cr_check(!GML_Page_Cache::token_matches($initial['name'],$initial['token']),'all configured target languages finish via existing worker and exact-token acknowledgement');
 if($case==='progress-target'){cr_check($triggered,'target changes after one language has verified');$gets=count(array_filter($calls,static function($c)use($source){return$c['url']===$source->get_source_url();}));cr_check($gets>$first_gets,'target version change discards old language progress and rechecks source URL');}
 remove_filter('wp_doing_cron','__return_true');
}
foreach($calls as$call)cr_check(GML_URL_Helper::internal_absolute_path($call['url'])!==null,'no foreign redirect target is ever fetched');
cr_check($tm_before===$wpdb->get_results("SELECT * FROM {$wpdb->prefix}gml_index ORDER BY id",ARRAY_A),'all stored manual and auto translation rows are byte-identical');cr_check($queue_before===$wpdb->get_results("SELECT * FROM {$wpdb->prefix}gml_queue ORDER BY id",ARRAY_A),'no translation queue mutation');cr_check($guard_before===GML_Manual_Publish::state(),'cache verification neither changes nor releases local manual protection');cr_check($ai_before===array_map('get_option',['gml_multilingual_enabled','gml_ai_translation_enabled','gml_translation_paused','gml_languages'])&&GML_Translation_State::ai_available(),'global AI and all four target languages remain enabled');
if($case==='manual-preserved')delete_option(GML_Manual_Publish::OPTION);
echo 'CROSS_RESOURCE_RESULT '.wp_json_encode(['case'=>$case,'checks'=>$checks,'http_calls'=>count($calls),'target_calls'=>$target_calls,'real_provider_transport'=>0])."\n";
