<?php
ob_start();
require __DIR__.'/bootstrap.php';gml_test_product_init();
if(($argv[1]??'')==='child'){
 $f=$argv[2];$v=json_decode(file_get_contents($f),true);$r=GML_Resource_Identity::resolve($v['key']);$GLOBALS['wp_query']=new WP_Query(['page_id'=>$r->get_object_id()]);wp_set_current_user(0);http_response_code(200);$_SERVER['REQUEST_URI']=wp_parse_url(get_permalink($r->get_object_id()),PHP_URL_PATH);$_SERVER['HTTP_X_GML_PROOF_CAPTURE']=$v['capture_id'];$_SERVER['HTTP_USER_AGENT']=GML_LiteSpeed_Cache_Adapter::PUBLIC_AGENT;unset($_SERVER['HTTP_COOKIE'],$_SERVER['HTTP_AUTHORIZATION']);
 GML_Cache_Proof_Capture::register_hooks();$snapshot=GML_Cache_Proof::snapshot($r,'en',get_permalink($r->get_object_id()));$sealed=GML_Cache_Proof::seal($v['html'],$snapshot);$sealed=apply_filters('litespeed_buffer_before',$sealed);$sealed=apply_filters('litespeed_buffer_after',$sealed);file_put_contents($f,$sealed);echo "CHILD_SEALED\n";exit;
}
wp_set_current_user(1);
GML_Installer::activate();update_option('home','http://gml-regression.test');update_option('siteurl','http://gml-regression.test');update_option('permalink_structure','/%postname%/');$wp_rewrite->init();
update_option('gml_languages',array_map(static function($code){return ['code'=>$code,'enabled'=>true];},['es','de','ru','fr']));update_option('gml_source_lang','en');update_option('blog_public',1);update_option('gml_multilingual_enabled',true);update_option('gml_ai_translation_enabled',true);
if(!defined('LSCWP_V'))define('LSCWP_V','7.9.4');if(!defined('LITESPEED_ON'))define('LITESPEED_ON',true);if(!defined('LITESPEED_SERVER_TYPE'))define('LITESPEED_SERVER_TYPE','LITESPEED_SERVER_OLS');$_SERVER['SERVER_SOFTWARE']='LiteSpeed';
foreach(['litespeed_purge_url','litespeed_tag_add','litespeed_purge']as$hook)add_action($hook,'__return_null');
$id=wp_insert_post(['post_type'=>'page','post_status'=>'publish','post_title'=>'Inspection page','post_content'=>'<p>Original sentence.</p>']);$r=GML_Resource_Identity::for_post($id);GML_Resource_Manifest_Store::save_complete($r,[['text'=>'Original sentence.']]);
$GLOBALS['wp_query']=new WP_Query(['page_id'=>$id]);wp_set_current_user(0);http_response_code(200);$_SERVER['REQUEST_URI']=wp_parse_url(get_permalink($id),PHP_URL_PATH);
$mode='mutate';$calls=0;$unexpected=0;
function capture_business(){global$wpdb;return [
 $wpdb->get_results('SELECT * FROM '.GML_Resource_Manifest_Store::manifest_table().' ORDER BY id',ARRAY_A),
 $wpdb->get_results("SELECT * FROM {$wpdb->prefix}gml_index ORDER BY id",ARRAY_A),$wpdb->get_results("SELECT * FROM {$wpdb->prefix}gml_queue ORDER BY id",ARRAY_A),
 $wpdb->get_results($wpdb->prepare("SELECT option_name,option_value FROM {$wpdb->options} WHERE option_name NOT LIKE %s AND option_name NOT LIKE %s AND option_name NOT LIKE %s ORDER BY option_name",'%gml_proof_capture_%','gml_cache_proof_capture_%','_transient_%'),ARRAY_A)];}
remove_all_filters('pre_http_request');
add_filter('pre_http_request',static function($pre,$args,$url)use(&$mode,&$calls,&$unexpected,$r){
 if($url!==get_permalink($r->get_object_id())){$unexpected++;return new WP_Error('blocked_unexpected');}$calls++;
 gml_db_assert(empty($args['cookies']) && $args['redirection']===0 && !isset($args['headers']['Cookie']),'one anonymous read does not follow redirects or use login cookies');
 $_SERVER['HTTP_X_GML_PROOF_CAPTURE']=$args['headers']['X-GML-Proof-Capture'];$_SERVER['HTTP_USER_AGENT']=$args['user-agent'];unset($_SERVER['HTTP_COOKIE'],$_SERVER['HTTP_AUTHORIZATION']);
 $key='gml_proof_capture_'.$_SERVER['HTTP_X_GML_PROOF_CAPTURE'];
 if($mode==='expired'){$v=get_transient($key);$v['expires']=time()-1;set_transient($key,$v,20);}
 $old=has_action('gml_cache_proof_sealed');remove_all_actions('gml_cache_proof_sealed');remove_all_filters('litespeed_buffer_before');remove_all_filters('litespeed_buffer_after');
 $prop=new ReflectionProperty('GML_Cache_Proof_Capture','captured');$prop->setAccessible(true);$prop->setValue(null,false);GML_Cache_Proof_Capture::register_hooks();
 $snapshot=GML_Cache_Proof::snapshot($r,'en',$url);
 $html='<html lang="en"><head><title>Inspection page</title><meta name="robots" content="'.($snapshot['indexable']?'index,follow':'noindex,follow').'"><link rel="canonical" href="'.esc_attr($url).'"></head><body><main><h1>Inspection page</h1><p>Original sentence.</p><p>Following sentence.</p></main></body></html>';
 if($mode==='cached'){unset($_SERVER['HTTP_X_GML_PROOF_CAPTURE']);remove_all_actions('gml_cache_proof_sealed');}
 if($mode==='cookie'){$_SERVER['HTTP_COOKIE']='synthetic=1';remove_all_actions('gml_cache_proof_sealed');GML_Cache_Proof_Capture::register_hooks();}
 $fault=static function($q){return strpos($q,'gml_proof_capture_')!==false && (strpos($q,'INSERT')===0 || strpos($q,'UPDATE')===0)?'SELECT gml_capture_injected_missing_column':$q;};
 $suppressed=$GLOBALS['wpdb']->suppress_errors($mode==='record-db-error');if($mode==='record-db-error')add_filter('query',$fault);
 if($mode==='source-child'){
  $ipc=tempnam(sys_get_temp_dir(),'gml-body-child-');chmod($ipc,0600);file_put_contents($ipc,wp_json_encode(['key'=>$r->get_key(),'capture_id'=>$_SERVER['HTTP_X_GML_PROOF_CAPTURE'],'html'=>$html]));
  try{$lines=[];$exit=0;exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg(__FILE__).' child '.escapeshellarg($ipc).' 2>&1',$lines,$exit);if($exit!==0||!in_array('CHILD_SEALED',$lines,true))throw new RuntimeException('Isolated receiver failed');$sealed=file_get_contents($ipc);}finally{unlink($ipc);}
 }else $sealed=GML_Cache_Proof::seal($html,$snapshot);
 if($mode==='record-db-error')remove_filter('query',$fault);$GLOBALS['wpdb']->suppress_errors($suppressed);
 if($mode==='same'){$again=GML_Cache_Proof::seal($html,$snapshot);gml_db_assert($again!==$sealed,'each real seal has a unique render identity even for identical fields in one second');}
 if($mode==='mix'){$v=get_transient($key);$v['proof_sha256']=str_repeat('0',64);set_transient($key,$v,20);}
 $sealed=apply_filters('litespeed_buffer_before',$sealed);
 if($mode==='mutate')$sealed=str_replace('Original sentence.','Observed sentence.',$sealed);
 $sealed=apply_filters('litespeed_buffer_after',$sealed);
 if($mode==='bad-signature')$sealed=preg_replace('/([a-f0-9]{64})(?=")/',str_repeat('0',64),$sealed,1);
 if($mode==='version')GML_Page_Cache::invalidate_resources([(int)GML_Resource_Manifest_Store::get_by_key($r->get_key())->id]);
 return ['response'=>['code'=>200],'headers'=>['content-type'=>'text/html'],'body'=>$sealed,'cookies'=>[]];
},5,3);
// Match independent HTTP requests' database option types, not freshly updated PHP-native values.
wp_cache_flush();
// Resolve ordinary version metadata before the operation-side-effect assertion.
GML_Cache_Proof::snapshot($r,'en',get_permalink($id));
$before=capture_business();$out=GML_Cache_Proof_Capture::run($r,'en');
if(is_wp_error($out))throw new RuntimeException($out->get_error_code().':'.$out->get_error_message());
gml_db_assert($out['paired'] && $out['verification_error']==='render_fields_changed','same-response capture reports a real body mismatch and does not approve it');
$stages=$out['stages'];$last=end($stages);$d=$last['first_difference'];
gml_db_assert(array_column($stages,'stage')===['seal_input','seal_marker_output','litespeed_buffer_before','litespeed_buffer_after','anonymous_readback'],'pipeline stages are bounded and honestly named');
gml_db_assert($stages[1]['first_difference']===null && $stages[2]['first_difference']===null && $stages[3]['first_difference']['index_zero_based']===1,'earliest observed change is located between actual capture stages');
gml_db_assert($d['signed'][1]['path']==='/html/body/main/p[1]/text()' && $d['signed'][1]['text_window']==='Original sentence.' && $d['observed'][1]['text_window']==='Observed sentence.','first direct fragment evidence is replayable');
$after=capture_business();gml_db_assert($after===$before,'inspection does not alter manifests, translations, AI queue, outbox, cursors or cron');
if(getenv('GML_TEST_EVIDENCE_DIR'))file_put_contents(getenv('GML_TEST_EVIDENCE_DIR').'/same-response-mock.json',wp_json_encode($out,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES));
foreach(['source-child'=>'','same'=>'','mix'=>'capture_different_response','cached'=>'capture_pair_unavailable','expired'=>'capture_pair_unavailable','bad-signature'=>'capture_proof_not_valid','version'=>'capture_version_changed','cookie'=>'capture_pair_unavailable','record-db-error'=>'capture_pair_unavailable']as$test=>$code){
 $mode=$test;$result=GML_Cache_Proof_Capture::run($r,'en');
 gml_db_assert($code===''?!is_wp_error($result)&&$result['verification_error']==='':is_wp_error($result)&&$result->get_error_code()===$code,'capture path '.$test.' keeps normal proof and response correlation checks');
 gml_db_assert(get_option(GML_Cache_Proof_Capture::LOCK,false)===false,'capture lease released on '.$test);
}
$lock=GML_Atomic_Option_Lock::acquire(GML_Cache_Proof_Capture::LOCK,30);$n=$calls;$busy=GML_Cache_Proof_Capture::run($r,'en');gml_db_assert(is_wp_error($busy)&&$busy->get_error_code()==='capture_busy'&&$calls===$n,'concurrent administrator inspection is bounded before issuing HTTP');GML_Atomic_Option_Lock::release(GML_Cache_Proof_Capture::LOCK,$lock);
$n=$calls;$wpdb->query('START TRANSACTION');$in_tx=GML_Cache_Proof_Capture::run($r,'en');$wpdb->query('ROLLBACK');gml_db_assert(is_wp_error($in_tx)&&$in_tx->get_error_code()==='capture_transaction_open'&&$calls===$n,'capture cannot publish an uncommitted private plan');
$n=$calls;$fault=static function($q){return strpos($q,'_transient_gml_proof_capture_')!==false && strpos($q,'INSERT')===0?'SELECT gml_capture_injected_missing_column':$q;};$suppress=$wpdb->suppress_errors(true);add_filter('query',$fault);$failed=GML_Cache_Proof_Capture::run($r,'en');remove_filter('query',$fault);$wpdb->suppress_errors($suppress);gml_db_assert(is_wp_error($failed)&&$failed->get_error_code()==='capture_storage_unavailable'&&$calls===$n,'initial private storage failure makes no public request');
$remaining=$wpdb->get_col($wpdb->prepare("SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",'%gml_proof_capture_%'));
gml_db_assert(!$remaining && $unexpected===0,'all private fragments/claim rows are removed and no provider outbound occurs');
echo "OK same-response capture database regressions\n";
