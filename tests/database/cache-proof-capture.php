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
 if(in_array($mode,['cached','cloud-hit','unknown','ambiguous','reader-fault','disappeared'],true)){
  // External response never reached the current receiver. A header alone is a signal, not proof of an origin fault.
  $headers=['content-type'=>'text/html','age'=>'111','x-cache'=>'HIT-with-sensitive-detail','cf-cache-status'=>'DYNAMIC'];
  if($mode==='cached')$headers['x-litespeed-cache']=' HiT ';
  if($mode==='cloud-hit')$headers['cf-cache-status']='HIT';
  if($mode==='ambiguous')$headers['x-cache']=['HIT','MISS'];
  if($mode==='disappeared')delete_transient($key);
  if($mode==='reader-fault'){
   $GLOBALS['wpdb']->suppress_errors(true);
   $read=static function($q)use(&$read){
    if(strpos($q,'SELECT option_value')===0 && strpos($q,'_transient_gml_proof_capture_')!==false){remove_filter('query',$read);return 'SELECT gml_test_missing_column';}
    return $q;
   };
   add_filter('query',$read);
  }
  return ['response'=>['code'=>200],'headers'=>$headers,'body'=>$html,'cookies'=>[]];
 }
 if($mode==='page-hit'){
  // Supply a genuinely sealed matching entry. The stored response must
  // predate this inspection, so it cannot satisfy same-response capture.
  remove_action('gml_cache_proof_sealed',['GML_Cache_Proof_Capture','sealed'],10);
  $cached=GML_Cache_Proof::seal($html,$snapshot);
  GML_Cache_Proof_Capture::register_hooks();
  $fixture=new class(false) extends GML_Translation_Output_Buffer {
   public function cached($html){$this->target_lang='en';return $this->process_buffer($html);}
   protected function can_use_page_cache(){return true;}
  };
  $property=new ReflectionProperty(GML_Translation_Output_Buffer::class,'cache_proof');
  $property->setAccessible(true);$property->setValue($fixture,$snapshot);
  $transient=GML_Page_Cache::key('en');
  $serve=static function()use($html,$cached){return ['input'=>hash('sha256',$html),'signed'=>true,'html'=>$cached];};
  add_filter('pre_transient_'.$transient,$serve);
  $output=$fixture->cached($html);
  remove_filter('pre_transient_'.$transient,$serve);
  gml_db_assert($cached!==$html && $output===$cached,'GML page cache fast path retains the cached body unchanged');
  return ['response'=>['code'=>200],'headers'=>['content-type'=>'text/html'],'body'=>$output,'cookies'=>[]];
 }
 if($mode==='no-seal'||$mode==='rejected'||$mode==='guard'){
  if($mode==='guard')$html=str_replace('</head>','<meta name="robots" content="noindex, follow" data-gml-translation-status="incomplete" data-gml-output-reason="dictionary_read"></head>',$html);
  if($mode==='rejected')GML_Cache_Proof::seal($html,null);
  $output=apply_filters('litespeed_buffer_after',$html);
  gml_db_assert($output===$html,'observing a missing seal preserves public HTML');
  return ['response'=>['code'=>200],'headers'=>['content-type'=>'text/html','x-litespeed-cache'=>'miss'],'body'=>$output,'cookies'=>[]];
 }
 if($mode==='mismatch'){$v=get_transient($key);$v['expected']['revision']='other';set_transient($key,$v,20);}
 if($mode==='claim')GML_Atomic_Option_Lock::acquire($key.'_claim',20);
 if($mode==='cookie'){$_SERVER['HTTP_COOKIE']='synthetic=1';GML_Cache_Proof_Capture::register_hooks();}
 $fault=static function($q)use($mode){
  $input=strpos($q,'_transient_gml_proof_capture_')!==false;
  $status=strpos($q,'_transient_gml_proof_receipt_')!==false;
  if($mode==='receiver-read' && $input && strpos($q,'SELECT option_value')===0)return 'SELECT gml_capture_injected_missing_column';
  if($mode==='record-db-error' && $input && strpos($q,'UPDATE')===0)return 'SELECT gml_capture_injected_missing_column';
  if($mode==='both-write-errors' && ($input||$status) && strpos($q,'UPDATE')===0)return 'SELECT gml_capture_injected_missing_column';
  return $q;
 };
 $suppressed=$GLOBALS['wpdb']->suppress_errors(true);add_filter('query',$fault);
 if($mode==='source-child'){
  $ipc=tempnam(sys_get_temp_dir(),'gml-body-child-');chmod($ipc,0600);file_put_contents($ipc,wp_json_encode(['key'=>$r->get_key(),'capture_id'=>$_SERVER['HTTP_X_GML_PROOF_CAPTURE'],'html'=>$html]));
  try{$lines=[];$exit=0;exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg(__FILE__).' child '.escapeshellarg($ipc).' 2>&1',$lines,$exit);if($exit!==0||!in_array('CHILD_SEALED',$lines,true))throw new RuntimeException('Isolated receiver failed');$sealed=file_get_contents($ipc);}finally{unlink($ipc);}
 }else $sealed=GML_Cache_Proof::seal($html,$snapshot);
 remove_filter('query',$fault);$GLOBALS['wpdb']->suppress_errors($suppressed);
 if($mode==='same'){$again=GML_Cache_Proof::seal($html,$snapshot);gml_db_assert($again!==$sealed,'each real seal has a unique render identity even for identical fields in one second');}
 if($mode==='mix'){$v=get_transient($key);$v['proof_sha256']=str_repeat('0',64);set_transient($key,$v,20);}
 $sealed=apply_filters('litespeed_buffer_before',$sealed);
 if($mode==='mutate')$sealed=str_replace('Original sentence.','Observed sentence.',$sealed);
 $sealed=apply_filters('litespeed_buffer_after',$sealed);
 if($mode==='bad-signature')$sealed=preg_replace('/([a-f0-9]{64})(?=")/',str_repeat('0',64),$sealed,1);
 if($mode==='lost-input')delete_transient($key);
 if($mode==='version')GML_Page_Cache::invalidate_resources([(int)GML_Resource_Manifest_Store::get_by_key($r->get_key())->id]);
 return ['response'=>['code'=>200],'headers'=>['content-type'=>'text/html'],'body'=>$sealed,'cookies'=>[]];
},5,3);
// Match independent HTTP requests' database option types, not freshly updated PHP-native values.
wp_cache_flush();
// Resolve ordinary version metadata before the operation-side-effect assertion.
wp_salt('auth'); // Fresh WP test sites lazily persist this on the first seal.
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
$matrix=[
 'source-child'=>'','same'=>'','mix'=>'capture_different_response','cached'=>'capture_cache_hit',
 'cloud-hit'=>'capture_cache_hit','page-hit'=>'capture_cache_hit','unknown'=>'capture_pair_unavailable','ambiguous'=>'capture_pair_unavailable',
 'expired'=>'capture_expired','bad-signature'=>'capture_proof_not_valid','cookie'=>'capture_pair_unavailable',
 'guard'=>'capture_seal_not_run','no-seal'=>'capture_seal_not_run','rejected'=>'capture_seal_incomplete','record-db-error'=>'capture_storage_write_failed',
 'both-write-errors'=>'capture_pair_unavailable','receiver-read'=>'capture_storage_read_failed','reader-fault'=>'capture_storage_read_failed',
 'disappeared'=>'capture_record_missing','lost-input'=>'capture_record_missing','mismatch'=>'capture_snapshot_mismatch',
 'claim'=>'capture_claim_unavailable','version'=>'capture_version_changed',
];
foreach($matrix as $test=>$code){
 $n=$calls;$mode=$test;$result=GML_Cache_Proof_Capture::run($r,'en');$wpdb->suppress_errors(false);
 gml_db_assert($calls===$n+1,$test.' uses one request without retry');
 $actual=is_wp_error($result)?$result->get_error_code():'';
 gml_db_assert($actual===$code && ($code!=='' || $result['verification_error']===''),'capture path '.$test.' expected '.$code.' got '.$actual);
 $data=$actual!==''?$result->get_error_data():null;
 if($actual!==''){
  $json=wp_json_encode([$data,$result->get_error_message()]);
  foreach(['sensitive-detail','Original sentence','gml_capture_injected',$_SERVER['HTTP_X_GML_PROOF_CAPTURE']]as$private)
   if(strpos($json,$private)!==false)throw new RuntimeException('unpaired result leaked private material');
 }
 if($test==='guard')gml_db_assert(($data['capture']['output_reason']??null)==='dictionary_read','unpaired capture retains the output hint without replacing its failure code');
 if($test==='cached')gml_db_assert($data['capture']['cache_signals']['x-litespeed-cache']==='hit','case-insensitive exact header and independent cache layers');
 if($test==='page-hit')gml_db_assert($data['capture']['step']==='page_cache_hit','internal cache observation is separate from header evidence');
 if($test==='reader-fault'||$test==='receiver-read')gml_db_assert($data['capture']['step']===($test==='reader-fault'?'record_read':'input_read_failed'),'differentiate initiator and receiver reads');
 if($test==='lost-input')gml_db_assert($data['capture']['step']==='input_saved','reported successful save followed by record loss');
 gml_db_assert(get_option(GML_Cache_Proof_Capture::LOCK,false)===false,'capture lease released on '.$test);
}
$lock=GML_Atomic_Option_Lock::acquire(GML_Cache_Proof_Capture::LOCK,30);$n=$calls;$busy=GML_Cache_Proof_Capture::run($r,'en');gml_db_assert(is_wp_error($busy)&&$busy->get_error_code()==='capture_busy'&&$calls===$n,'concurrent administrator inspection is bounded before issuing HTTP');GML_Atomic_Option_Lock::release(GML_Cache_Proof_Capture::LOCK,$lock);
$n=$calls;$wpdb->query('START TRANSACTION');$in_tx=GML_Cache_Proof_Capture::run($r,'en');$wpdb->query('ROLLBACK');gml_db_assert(is_wp_error($in_tx)&&$in_tx->get_error_code()==='capture_transaction_open'&&$calls===$n,'capture cannot publish an uncommitted private plan');
$n=$calls;$fault=static function($q){return strpos($q,'_transient_gml_proof_capture_')!==false && strpos($q,'INSERT')===0?'SELECT gml_capture_injected_missing_column':$q;};$suppress=$wpdb->suppress_errors(true);add_filter('query',$fault);$failed=GML_Cache_Proof_Capture::run($r,'en');remove_filter('query',$fault);$wpdb->suppress_errors($suppress);gml_db_assert(is_wp_error($failed)&&$failed->get_error_code()==='capture_storage_unavailable'&&$calls===$n,'initial private storage failure makes no public request');
$receipt_fault=static function($q){return strpos($q,'_transient_gml_proof_receipt_')!==false && strpos($q,'INSERT')===0?'SELECT gml_capture_injected_missing_column':$q;};
$suppress=$wpdb->suppress_errors(true);add_filter('query',$receipt_fault);$failed=GML_Cache_Proof_Capture::run($r,'en');remove_filter('query',$receipt_fault);$wpdb->suppress_errors($suppress);
gml_db_assert(is_wp_error($failed)&&$failed->get_error_data()['capture']['step']==='receipt_write'&&$calls===$n,'receipt storage failure also prevents any request');
$remaining=$wpdb->get_col($wpdb->prepare("SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",'%gml_proof_capture_%','%gml_proof_receipt_%'));
gml_db_assert(!$remaining && $unexpected===0,'all private fragments/claim rows are removed and no provider outbound occurs');
echo "OK same-response capture database regressions\n";
