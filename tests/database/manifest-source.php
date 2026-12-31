<?php
require __DIR__.'/bootstrap.php';
gml_test_product_init();gml_db_assert(GML_Installer::activate()===true,'source fixture installation ready');
wp_set_current_user(1);update_option('blog_public',1);update_option('gml_source_lang','en');
$langs=['de','es','fr','ru'];update_option('gml_languages',array_map(static function($l){return ['code'=>$l,'enabled'=>true];},$langs));
update_option('gml_multilingual_enabled',true);update_option('gml_ai_translation_enabled',false);update_option('gml_translation_paused',true);
update_option(GML_Resource_Backfill::OPTION,['status'=>'complete','phase'=>'complete']);
$baseline=($argv[1]??'')==='baseline';$run=bin2hex(random_bytes(4));
$known=[];for($n=0;$n<166;$n++)$known[]='Confirmed synthetic inventory item '.$n.' '.$run.'.';
$missing='New short source '.$run.'.';
$html=static function($items){return '<!doctype html><html><body>'.implode('',array_map(static function($t){return '<p>'.esc_html($t).'</p>';},$items)).'<script>excluded synthetic script</script><pre>excluded synthetic code</pre></body></html>';};
$post=wp_insert_post(['post_type'=>'page','post_status'=>'publish','post_title'=>'Source fixture '.$run,'post_content'=>$html($known)]);
$renderer=new class($html($known)){public $html;function __construct($h){$this->html=$h;}function render($r){return $this->html;}};
$discovery=new GML_Resource_Manifest_Discovery($renderer);$r=GML_Resource_Identity::for_post($post);
$tm=$wpdb->prefix.'gml_index';$queue=$wpdb->prefix.'gml_queue';$relations=GML_Resource_Manifest_Store::relation_table();
foreach($known as $n=>$text)foreach($langs as $lang)$wpdb->insert($tm,['source_hash'=>md5($text),'source_text'=>$text,'source_lang'=>'en','target_lang'=>$lang,'translated_text'=>strtoupper($lang).' saved '.$n,'status'=>$n%2?'manual':'auto','context_type'=>'text','created_at'=>current_time('mysql'),'updated_at'=>current_time('mysql')]);
$tm_rows=static function()use($wpdb,$tm){return $wpdb->get_results("SELECT * FROM $tm ORDER BY id",ARRAY_A);};
$jobs=static function()use($wpdb,$queue){return ['queue'=>$wpdb->get_results("SELECT * FROM $queue ORDER BY id",ARRAY_A),'cron'=>get_option('cron'),'dirty'=>get_option(GML_Resource_Manifest_Manager::DIRTY_OPTION),'backfill'=>get_option(GML_Resource_Backfill::OPTION),'paused'=>get_option('gml_translation_paused'),'ai'=>get_option('gml_ai_translation_enabled')];};
$refresh=static function($r)use($discovery){$m=GML_Resource_Manifest_Store::get_by_key($r->get_key());return $discovery->refresh_inventory($r,GML_Resource_Manifest_Store::snapshot_version($m),$r->get_source_revision());};
gml_db_assert($discovery->discover($r)===true,'initial complete inventory saved');
if(!$baseline){
 // Additive upgrade on a populated 3.6-style inventory: no global rewrite.
 $wpdb->query("ALTER TABLE $relations DROP COLUMN source_text");update_option('gml_db_version','3.6.0');
 wp_clear_scheduled_hook(GML_Resource_Readiness::REBUILD_HOOK);
 $schema_before=[$tm_rows(),$jobs(),$wpdb->get_results('SELECT * FROM '.GML_Resource_Manifest_Store::manifest_table(),ARRAY_A),$wpdb->get_results('SELECT * FROM '.GML_Resource_Manifest_Store::readiness_table(),ARRAY_A),GML_Page_Cache::generation()];
 gml_db_assert(GML_Installer::activate()===true && get_option('gml_db_version')==='3.7.0','3.6 source metadata schema upgrade succeeds');
 gml_db_assert((int)$wpdb->get_var("SELECT COUNT(*) FROM $relations WHERE source_text IS NOT NULL")===0,'upgrade does not backfill any existing source text');
 gml_db_assert($schema_before===[$tm_rows(),$jobs(),$wpdb->get_results('SELECT * FROM '.GML_Resource_Manifest_Store::manifest_table(),ARRAY_A),$wpdb->get_results('SELECT * FROM '.GML_Resource_Manifest_Store::readiness_table(),ARRAY_A),GML_Page_Cache::generation()],'nullable-column upgrade leaves all existing assets, readiness, schedules and cache generation intact');
}
$before=GML_Public_Eligibility::get_status($r,'es');gml_db_assert($before['page_readiness']['ready'],'old complete page starts ready');
$renderer->html=$html(array_merge($known,[$missing]));wp_update_post(['ID'=>$post,'post_content'=>$renderer->html]);$r=GML_Resource_Identity::for_post($post);
delete_option(GML_Resource_Manifest_Manager::DIRTY_OPTION);wp_clear_scheduled_hook(GML_Resource_Manifest_Manager::DIRTY_HOOK);
$original_tm=$tm_rows();$original_jobs=$jobs();
gml_db_assert($refresh($r)===true,'pure inventory accepts a new untranslated member');
$m=GML_Resource_Manifest_Store::get_by_key($r->get_key());$state=GML_Public_Eligibility::get_status($r,'de');$payload=['strings'=>[]];for($review_page=1;$review_page<=4;$review_page++)$payload['strings']=array_merge($payload['strings'],GML_Resource_Approval::get_review_payload($r,'de',$review_page,50)['strings']);
$new=array_values(array_filter($payload['strings'],static function($row)use($missing){return $row->source_hash===md5($missing);}));
gml_db_assert($state['page_readiness']['required_count']===167 && $state['page_readiness']['translated_count']===166,'actual PHP/SQL policy sees 166 of 167');
gml_db_assert($jobs()===$original_jobs && $tm_rows()===$original_tm,'inventory refresh changes neither queue/schedules/controls nor any saved translation');
if($baseline){
 gml_db_assert($state['page_readiness']['unknown_source_count']===1 && !$state['page_readiness']['ready'],'rc.16 loses source length and blocks an otherwise small missing item');
 gml_db_assert(count($new)===1 && $new[0]->source_text==='','rc.16 Review exposes only the missing hash');
 echo 'OBSERVATION '.wp_json_encode(['required'=>167,'translated'=>166,'unknown'=>$state['page_readiness']['unknown_source_count'],'ready'=>$state['page_readiness']['ready'],'queue'=>count($original_jobs['queue']),'review_source'=>$new[0]->source_text])."\nOK real WordPress baseline source gap\n";exit;
}
gml_db_assert($state['page_readiness']['unknown_source_count']===0 && $state['page_readiness']['ready'],'retained real source makes length measurable without lowering policy');
gml_db_assert(count($new)===1 && $new[0]->source_text===$missing,'Review recovers exact source from inventory without TM or queue');
$gaps=GML_Resource_Manifest_Store::inventory_gaps('de',$m->id);gml_db_assert($gaps['total']===1 && $gaps['rows'][0]->source_text===$missing && !$gaps['rows'][0]->queue_id,'Needs Attention lists a real manifest-only item, not a fabricated job');
gml_db_assert(!(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $relations WHERE resource_id=%d AND source_hash IN (%s,%s)",$m->id,md5('excluded synthetic script'),md5('excluded synthetic code'))),'existing script/code exclusions remain outside the inventory');
// Simulate an upgraded hash-only legacy relation: no global repair is implied.
$wpdb->update($relations,['source_text'=>null],['resource_id'=>$m->id,'source_hash'=>md5($missing)]);
$unknown=GML_Public_Eligibility::get_status($r,'de');gml_db_assert($unknown['page_readiness']['unknown_source_count']===1 && !$unknown['page_readiness']['ready'],'truly unavailable source remains a length blocker');
gml_db_assert(GML_Manual_Translation::inventory_snapshot($r->get_key(),md5($missing),'de')===[],'unknown source cannot become a manual or Keep-source guess');
$gaps=GML_Resource_Manifest_Store::inventory_gaps('de',$m->id);gml_db_assert($gaps['total']===1 && $gaps['rows'][0]->source_text===null,'missing metadata is visible even when AI queue is empty');
$wpdb->queries=[];GML_Resource_Manifest_Store::inventory_gaps('de',$m->id);$gap_queries=count($wpdb->queries);
gml_db_assert($gap_queries<=4,'inventory diagnostics use a bounded query batch for 167 members');
$wpdb->queries=[];GML_Resource_Approval::get_review_payload($r,'de',1,10);$small_queries=count($wpdb->queries);
$wpdb->queries=[];GML_Resource_Approval::get_review_payload($r,'de',1,50);$large_queries=count($wpdb->queries);
gml_db_assert($small_queries===$large_queries,'review query count does not grow per source row');
echo 'QUERY_COUNTS '.wp_json_encode(['inventory'=>$gap_queries,'review10'=>$small_queries,'review50'=>$large_queries])."\n";
$read_fault=static function($sql){return strpos($sql,'SELECT COUNT(*) FROM '.GML_Resource_Manifest_Store::manifest_table().' m INNER JOIN')===0?'GML_TEST_INVENTORY_READ_FAILURE':$sql;};
add_filter('query',$read_fault,999);$read_result=GML_Resource_Manifest_Store::inventory_gaps('de',$m->id);remove_filter('query',$read_fault,999);gml_db_assert(($read_result['error']??'')==='inventory_read_failed','diagnostic SQL failure is not misreported as zero missing items');
$read_fault=static function($sql){return strpos($sql,'SELECT s.source_hash,s.context_type,s.context_key,s.critical,')===0?'GML_TEST_REVIEW_READ_FAILURE':$sql;};
add_filter('query',$read_fault,999);$read_result=GML_Resource_Approval::get_review_payload($r,'de');remove_filter('query',$read_fault,999);gml_db_assert(is_wp_error($read_result) && $read_result->get_error_code()==='gml_review_source_read','Review SQL failure is explicit rather than an empty source table');
$generation=GML_Page_Cache::generation();$tuple=GML_Resource_Manifest_Store::snapshot_version($m);$fingerprint=$m->manifest_fingerprint;
gml_db_assert($refresh($r)===true,'unchanged authoritative scan repairs only current source metadata');
$m2=GML_Resource_Manifest_Store::get_by_key($r->get_key());gml_db_assert($tuple===GML_Resource_Manifest_Store::snapshot_version($m2) && $fingerprint===$m2->manifest_fingerprint,'metadata repair preserves existing content generation and fingerprint');
gml_db_assert(GML_Page_Cache::generation()>$generation,'metadata repair honestly records internal cache namespace side effects');
$generation=GML_Page_Cache::generation();gml_db_assert($refresh($r)===true && GML_Page_Cache::generation()===$generation,'identical repeated refresh adds no cache invalidation');
$bad=GML_Resource_Manifest_Store::save_complete($r,[['text'=>$missing,'hash'=>str_repeat('a',32),'context_type'=>'text']]);gml_db_assert(is_wp_error($bad) && $bad->get_error_code()==='gml_manifest_source_hash','mismatching parsed hash is rejected before a manifest write');
// A second resource shares this source, but pure refresh must not write it.
$other=wp_insert_post(['post_type'=>'page','post_status'=>'publish','post_title'=>'Other '.$run,'post_content'=>'<p>'.esc_html($missing).'</p>']);$or=GML_Resource_Identity::for_post($other);
$od=new GML_Resource_Manifest_Discovery(new class($html([$missing])){private $h;function __construct($h){$this->h=$h;}function render($r){return $this->h;}});gml_db_assert($od->discover($or)===true,'shared source fixture is current');
$om=GML_Resource_Manifest_Store::get_by_key($or->get_key());$other_before=$wpdb->get_results($wpdb->prepare("SELECT * FROM $relations WHERE resource_id=%d",$om->id),ARRAY_A);
$before_manual=$tm_rows();$before_jobs=$jobs();gml_db_assert($refresh($r)===true && $wpdb->get_results($wpdb->prepare("SELECT * FROM $relations WHERE resource_id=%d",$om->id),ARRAY_A)===$other_before,'single-resource refresh does not rewrite a shared resource');
$snapshot=GML_Manual_Translation::inventory_snapshot($r->get_key(),md5($missing),'de');gml_db_assert($snapshot && count($snapshot['resources'])===2,'focused manual entry exposes both affected resource snapshots');
$token=GML_Manual_Translation::token($snapshot);gml_db_assert(is_wp_error(GML_Manual_Translation::save_inventory($r->get_key(),md5($missing),'de',$token,['not a text value'])),'array input cannot become a phantom manual translation');wp_set_current_user(0);$denied=GML_Manual_Translation::save_inventory($r->get_key(),md5($missing),'de',$token,'Manual DE source');gml_db_assert(is_wp_error($denied),'anonymous manual write denied');wp_set_current_user(1);
$result=GML_Manual_Translation::save_inventory($r->get_key(),md5($missing),'de',$token,'Manual DE verified source');gml_db_assert($result===true,'manual translation saves a missing inventory asset without a queue row');
$manual=$wpdb->get_row($wpdb->prepare("SELECT * FROM $tm WHERE source_hash=%s AND target_lang='de'",md5($missing)),ARRAY_A);gml_db_assert($manual && $manual['status']==='manual' && $manual['source_text']===$missing,'only an actual user translation creates manual TM');
gml_db_assert($wpdb->get_results("SELECT * FROM $tm WHERE id<".(int)$manual['id'].' ORDER BY id',ARRAY_A)===$before_manual,'all previous manual and automatic translations retain their exact bytes');
gml_db_assert($wpdb->get_results("SELECT * FROM $queue ORDER BY id",ARRAY_A)===$before_jobs['queue'],'manual save creates no translation queue task');
gml_db_assert(is_wp_error(GML_Manual_Translation::save_inventory($r->get_key(),md5($missing),'de',$token,'Overwrite attempt')) && $wpdb->get_row($wpdb->prepare("SELECT * FROM $tm WHERE id=%d",$manual['id']),ARRAY_A)===$manual,'stale or repeated manual submission cannot overwrite a saved translation');
gml_db_assert(GML_Translation_Memory::delete_by_id($manual['id'],GML_Translation_Memory::edit_token($manual))!==false,'explicit fixture deletion advances the existing translation version');
gml_db_assert(is_wp_error(GML_Manual_Translation::save_inventory($r->get_key(),md5($missing),'de',$token,'Resurrected old form')),'an old missing-item form cannot resurrect a translation after human deletion');
$fresh=GML_Manual_Translation::inventory_snapshot($r->get_key(),md5($missing),'de');gml_db_assert(GML_Manual_Translation::save_inventory($r->get_key(),md5($missing),'de',GML_Manual_Translation::token($fresh),'Manual DE verified source')===true,'a freshly reviewed missing snapshot may be manually translated again');
gml_db_assert(GML_Manual_Translation::inventory_snapshot($r->get_key(),md5($missing),'en')===[],'source language never becomes a manual target');
// Native UTF-8 byte lengths, large missing prose and critical fields keep policy honest.
$utf='新しい安全情報 — 测试 🚀 '.$run;$renderer->html=$html(array_merge($known,[$utf]));wp_update_post(['ID'=>$post,'post_content'=>$renderer->html]);$r=GML_Resource_Identity::for_post($post);gml_db_assert($refresh($r)===true,'UTF-8 source-only member is retained');
$state=GML_Public_Eligibility::get_status($r,'fr');$sum=array_sum(array_map('strlen',$known))+strlen($utf);gml_db_assert($state['page_readiness']['source_bytes']===$sum && $state['page_readiness']['unknown_source_count']===0,'coverage uses UTF-8 byte length rather than character count');
$renderer->html=$html(array_merge($known,[str_repeat('Large untranslated paragraph. ',3000)]));wp_update_post(['ID'=>$post,'post_content'=>$renderer->html]);$r=GML_Resource_Identity::for_post($post);gml_db_assert($refresh($r)===true && !GML_Public_Eligibility::get_status($r,'fr')['page_readiness']['ready'],'known but large missing prose still fails the unchanged 98 percent length threshold');
$renderer->html='<html><head><meta name="description" content="Missing critical '.$run.'"></head><body><p>'.esc_html($known[0]).'</p></body></html>';wp_update_post(['ID'=>$post,'post_content'=>$renderer->html]);$r=GML_Resource_Identity::for_post($post);gml_db_assert($refresh($r)===true && GML_Public_Eligibility::get_status($r,'de')['page_readiness']['critical_missing_count']===1,'critical missing field remains blocked');
// Metadata failure rolls back a same-generation repair; no AI/queue recovery.
$wpdb->update($relations,['source_text'=>null],['resource_id'=>$m->id]);$before_rows=$wpdb->get_results($wpdb->prepare("SELECT * FROM $relations WHERE resource_id=%d",$m->id),ARRAY_A);$before_jobs=$jobs();$faults=0;
$fault=static function($sql)use($relations,&$faults){if(strpos($sql,'UPDATE '.$relations.' s INNER JOIN')===0 && !$faults++){return 'GML_TEST_SOURCE_METADATA_WRITE_FAILURE';}return $sql;};
add_filter('query',$fault,999);$error=$refresh($r);remove_filter('query',$fault,999);gml_db_assert(is_wp_error($error) && $before_rows===$wpdb->get_results($wpdb->prepare("SELECT * FROM $relations WHERE resource_id=%d",$m->id),ARRAY_A),'metadata-only failure retains original relation rows');
gml_db_assert($jobs()===$before_jobs,'failed metadata repair changes no queues or schedules');
gml_db_assert($refresh($r)===true,'explicit retry repairs metadata without global recovery');
// Fail after one successful metadata chunk and verify the whole repair rolls back.
$batch=[];for($n=0;$n<601;$n++)$batch[]='Chunked inventory source '.$n.' '.$run;
$renderer->html=$html($batch);wp_update_post(['ID'=>$post,'post_content'=>$renderer->html]);$r=GML_Resource_Identity::for_post($post);gml_db_assert($refresh($r)===true,'multi-chunk source fixture saved');
$wpdb->update($relations,['source_text'=>null],['resource_id'=>$m->id]);$batch_before=$wpdb->get_results($wpdb->prepare("SELECT * FROM $relations WHERE resource_id=%d",$m->id),ARRAY_A);$batch_gen=GML_Page_Cache::generation();$batch_faults=0;
$batch_fault=static function($sql)use($relations,&$batch_faults){if(strpos($sql,'UPDATE '.$relations.' s INNER JOIN')===0 && ++$batch_faults===2)return 'GML_TEST_SECOND_SOURCE_CHUNK_FAILURE';return $sql;};
add_filter('query',$batch_fault,999);$error=$refresh($r);remove_filter('query',$batch_fault,999);
gml_db_assert(is_wp_error($error) && $batch_faults===2 && $batch_before===$wpdb->get_results($wpdb->prepare("SELECT * FROM $relations WHERE resource_id=%d",$m->id),ARRAY_A) && GML_Page_Cache::generation()===$batch_gen,'second-chunk failure rolls back the first metadata chunk and cache writes');
gml_db_assert($refresh($r)===true,'explicit repeat repairs every chunk without new AI work');
$old=GML_Resource_Manifest_Store::snapshot_version(GML_Resource_Manifest_Store::get_by_key($r->get_key()));GML_Resource_Manifest_Store::mark_stale($r);$error=$discovery->refresh_inventory($r,$old,$r->get_source_revision());gml_db_assert(is_wp_error($error) && $error->get_error_code()==='gml_resource_changed','stale manifest token rejected before a source repair');
gml_db_assert($GLOBALS['gml_test_http_calls']===0,'all source metadata and manual operations call no model or HTTP provider');
echo "OK manifest source preservation and diagnosis\n";
