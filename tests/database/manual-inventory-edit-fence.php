<?php
/** Manual-edit fences remain independent of derived render invalidation. */
require __DIR__.'/bootstrap.php';gml_test_product_init();wp_set_current_user(1);
$case=$argv[1]??'stable';global$wpdb;
if($case==='child-cache'){gml_db_assert(GML_Page_Cache::invalidate_resources([(int)$argv[2]])!==false,'independent source/cache invalidation committed');exit;}
if($case==='child-winner'){$s=GML_Manual_Translation::inventory_snapshot($argv[2],$argv[3],'fr');gml_db_assert($s&&GML_Manual_Translation::save_inventory($argv[2],$argv[3],'fr',GML_Manual_Translation::token($s),'Existing human winner')===true,'independent winner committed');exit;}
update_option('gml_source_lang','en');update_option('gml_languages',array_map(static function($l){return['code'=>$l,'enabled'=>true,'paused'=>false];},['fr','de','es','ru']));update_option('gml_multilingual_enabled',true);update_option('gml_ai_translation_enabled',true);update_option('gml_translation_paused',false);
$tag=$case.'-'.wp_rand(100000,999999999);$text='Manual target '.$tag;$other='Manual related '.$tag;
$id=wp_insert_post(['post_type'=>'page','post_status'=>'publish','post_title'=>'Edit fence '.$tag,'post_content'=>'<p>'.$text.'</p><p>'.$other.'</p>']);$r=GML_Resource_Identity::for_post($id);$hash=md5($text);
gml_db_assert(GML_Resource_Manifest_Store::save_complete($r,[['text'=>$text,'context_type'=>'text'],['text'=>$other,'context_type'=>'text']])===true,'current synthetic manifest');$m=GML_Resource_Manifest_Store::get_by_key($r->get_key());GML_Resource_Readiness::recalculate_resources([(int)$m->id]);
function fence_save($r,$text,$lang,$candidate){$s=GML_Manual_Translation::inventory_snapshot($r->get_key(),md5($text),$lang);return$s?GML_Manual_Translation::save_inventory($r->get_key(),md5($text),$lang,GML_Manual_Translation::token($s),$candidate):false;}
function fence_child(array$args){$out=[];$rc=0;exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg(__FILE__).' '.implode(' ',array_map('escapeshellarg',$args)).' 2>&1',$out,$rc);gml_db_assert($rc===0&&strpos(implode("\n",$out),'PASS: independent')!==false,'independent process completed');}
if($case==='derived')gml_db_assert(fence_save($r,$other,'de','DE existing before GET')===true,'other-language save before GET');
$epoch_name=GML_Page_Cache::EPOCH_PREFIX.$m->id;$initial_raw=$wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name=%s",$epoch_name));
if($case==='legacy'){$parts=explode('|',$initial_raw);$wpdb->update($wpdb->options,['option_value'=>$parts[0].'|'.time()],['option_name'=>$epoch_name]);}
if($case==='malformed')$wpdb->update($wpdb->options,['option_value'=>wp_generate_uuid4().'|bad-edit-value|'.time()],['option_name'=>$epoch_name]);
$before=GML_Manual_Translation::inventory_snapshot($r->get_key(),$hash,'fr');
if($case==='malformed'){gml_db_assert($before===[],'malformed edit metadata fails closed');exit;}
gml_db_assert($before&&empty($before['tm']),'current target is empty');$token=GML_Manual_Translation::token($before);
if($case==='derived')GML_Resource_Readiness::run_rebuild_batch();
elseif($case==='other-language')gml_db_assert(fence_save($r,$other,'de','DE live edit')===true,'concurrent actual DE edit');
elseif($case==='other-text')gml_db_assert(fence_save($r,$other,'fr','FR live edit')===true,'concurrent actual FR edit');
elseif(in_array($case,['winner','aba'],true)){gml_db_assert(fence_save($r,$text,'fr','Existing human winner')===true,'target winner saved');if($case==='aba'){$tm=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}gml_index WHERE source_hash=%s AND target_lang='fr'",$hash),ARRAY_A);gml_db_assert(GML_Translation_Memory::delete_by_id($tm['id'],GML_Translation_Memory::edit_token($tm))!==false,'explicit deletion before old form submit');}}
elseif($case==='source')wp_update_post(['ID'=>$id,'post_content'=>'<p>Different source.</p>']);
elseif($case==='shared'){$p=wp_insert_post(['post_type'=>'page','post_status'=>'publish','post_title'=>'New shared '.$tag,'post_content'=>'<p>'.$text.'</p>']);GML_Resource_Manifest_Store::save_complete(GML_Resource_Identity::for_post($p),[['text'=>$text,'context_type'=>'text']]);}
elseif($case==='source-cache-only')GML_Page_Cache::invalidate_resources([(int)$m->id]);
elseif($case==='legacy')GML_Page_Cache::invalidate_resources([(int)$m->id],true);
elseif($case==='ack'){$name=GML_Page_Cache::CLUSTER_PREFIX.$m->id;$pending=$wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name=%s",$name));gml_db_assert(GML_Page_Cache::acknowledge_cluster($name,$pending),'exact cache acknowledgement fixture');}
elseif($case==='invalidation-race'){$armed=true;$hook=static function($sql)use(&$armed,$m){if($armed&&strpos($sql,'INSERT INTO ')===0&&strpos($sql,'CROSS JOIN (SELECT')!==false){$armed=false;fence_child(['child-cache',(string)$m->id]);}return$sql;};add_filter('query',$hook);GML_Page_Cache::invalidate_resources([(int)$m->id],true);remove_filter('query',$hook);gml_db_assert(!$armed,'derived upsert interleaved after independent source fence');}
$after=GML_Manual_Translation::inventory_snapshot($r->get_key(),$hash,'fr');
$allow=in_array($case,['stable','derived','legacy','ack'],true);
if($case==='derived'){$raw=$wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name=%s",$epoch_name));gml_db_assert($raw!==$initial_raw&&$after===$before,'derived work rotates render version but preserves entire edit snapshot');}
$baseline=$wpdb->get_results("SELECT * FROM {$wpdb->prefix}gml_index ORDER BY id",ARRAY_A);$inject=null;$quiet=$wpdb->suppress_errors(true);
if($case==='read-error'){$inject=static function($sql){return strpos($sql,'SELECT DISTINCT m.id,m.resource_key')===0?'SELECT broken_manual_fence_read FROM missing_edit_fence_table':$sql;};add_filter('query',$inject);}
elseif($case==='write-error'){$inject=static function($sql){return strpos($sql,'INSERT INTO ')===0&&strpos($sql,'CROSS JOIN (SELECT')!==false?'INSERT INTO missing_edit_fence_table VALUES(1)':$sql;};add_filter('query',$inject);}
elseif($case==='between-checks'){$armed=true;$inject=static function($sql)use(&$armed,$r,$hash){if($armed&&strtoupper(trim($sql))==='START TRANSACTION'){$armed=false;fence_child(['child-winner',$r->get_key(),$hash]);}return$sql;};add_filter('query',$inject);}
$result=GML_Manual_Translation::save_inventory($r->get_key(),$hash,'fr',$token,'Proposed human target');if($inject)remove_filter('query',$inject);$wpdb->suppress_errors($quiet);
gml_db_assert($allow?$result===true:(is_wp_error($result)&&$result->get_error_code()==='gml_inventory_conflict'),'save follows current semantic snapshot');
$row=$wpdb->get_row($wpdb->prepare("SELECT translated_text,status FROM {$wpdb->prefix}gml_index WHERE source_hash=%s AND target_lang='fr'",$hash),ARRAY_A);
if(in_array($case,['winner','between-checks'],true))gml_db_assert($row&&$row['translated_text']==='Existing human winner','no overwrite of independent winner');elseif($allow)gml_db_assert($row&&$row['translated_text']==='Proposed human target'&&$row['status']==='manual','exact successful manual target');else gml_db_assert(!$row,'conflict does not insert or retry');
if(in_array($case,['write-error','read-error','aba'],true))gml_db_assert($wpdb->get_results("SELECT * FROM {$wpdb->prefix}gml_index ORDER BY id",ARRAY_A)===$baseline,'failure or old ABA form preserves all committed rows');
gml_db_assert((int)$wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}gml_queue WHERE source_hash IN ('".esc_sql($hash)."','".esc_sql(md5($other))."')")===0,'no AI work for fixture');
gml_db_assert($GLOBALS['gml_test_http_calls']===0,'no provider or purge HTTP');
echo 'EDIT_FENCE_RESULT '.wp_json_encode(['case'=>$case,'accepted'=>$result===true,'target_preserved'=>!$row||$row['status']==='manual'])."\n";
