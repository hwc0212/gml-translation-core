<?php
/** Shared editing scope is read-only until both displayed snapshots are confirmed. */
require __DIR__.'/bootstrap.php';
wp_set_current_user(1);gml_test_product_init();
gml_db_assert(GML_Installer::activate()===true,'shared editor schema available');
update_option('gml_source_lang','en');update_option('gml_languages',[['code'=>'de','enabled'=>true]]);update_option('gml_ai_translation_enabled',false);update_option('gml_translation_paused',true);
$tm=$wpdb->prefix.'gml_index';$source='Shared synthetic Company';$hash=md5($source);$resources=[];
foreach(['text','attribute'] as $kind){$id=wp_insert_post(['post_type'=>'page','post_status'=>'publish','post_title'=>'Shared edit '.$kind]);$r=GML_Resource_Identity::for_post($id);gml_db_assert(GML_Resource_Manifest_Store::save_complete($r,[['text'=>$source,'hash'=>$hash,'context_type'=>$kind,'attr'=>$kind==='attribute'?'placeholder':'']])===true,'current '.$kind.' reference built');$resources[]=$r;}
$ledger=GML_Translation_Memory::insert_missing_batch([['source_hash'=>$hash,'source_text'=>$source,'source_lang'=>'en','target_lang'=>'de','translated_text'=>'Original human Company','context_type'=>'text','status'=>'manual']]);
gml_db_assert($ledger && $ledger['inserted']===1,'shared manual asset created');$id=(int)$wpdb->get_var($wpdb->prepare("SELECT id FROM $tm WHERE source_hash=%s AND target_lang='de'",$hash));
$state=static function()use($wpdb){return hash('sha256',wp_json_encode([$wpdb->get_results("SELECT * FROM {$wpdb->prefix}gml_index ORDER BY id",ARRAY_A),$wpdb->get_results('SELECT * FROM '.GML_Resource_Manifest_Store::readiness_table().' ORDER BY id',ARRAY_A),$wpdb->get_results($wpdb->prepare("SELECT option_name,option_value FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_name",$wpdb->esc_like('gml_').'%'),ARRAY_A)]));};
$before=$state();$snapshot=GML_Manual_Translation::editor_snapshot($id);
gml_db_assert(count($snapshot['resources'])===2 && array_column($snapshot['resources'],'context_type')===['text','attribute'],'read-only preview lists both text and attribute references');
gml_db_assert($state()===$before,'preview does not mutate translations, readiness, options, cron or cache outbox');
$token=GML_Manual_Translation::token($snapshot);$edit=GML_Translation_Memory::edit_token($snapshot['tm']);
// A committed new reference after preview must not be silently included in an edit.
$new=wp_insert_post(['post_type'=>'page','post_status'=>'publish','post_title'=>'Newly referenced shared text']);$r=GML_Resource_Identity::for_post($new);GML_Resource_Manifest_Store::save_complete($r,[['text'=>$source,'hash'=>$hash,'context_type'=>'text']]);
$before=$state();gml_db_assert(!GML_Translation_Memory::update_reviewed($id,'Stale scope replacement',$edit,false,GML_Manual_Translation::editor_guard($id,$token)),'reference added after preview rejects save');
gml_db_assert($before===$state(),'scope rejection rolls back readiness, outbox and translation writes');
gml_db_assert(!GML_Translation_Memory::delete_by_id($id,$edit,GML_Manual_Translation::editor_guard($id,$token)),'reference added after preview rejects deletion');
$snapshot=GML_Manual_Translation::editor_snapshot($id);$token=GML_Manual_Translation::token($snapshot);$edit=GML_Translation_Memory::edit_token($snapshot['tm']);
gml_db_assert(GML_Translation_Memory::update_reviewed($id,'Reviewed shared Company',$edit,false,GML_Manual_Translation::editor_guard($id,$token)),'confirmed current shared preview permits manual save');
gml_db_assert($wpdb->get_var($wpdb->prepare("SELECT translated_text FROM $tm WHERE id=%d",$id))==='Reviewed shared Company','reviewed manual text stored once in shared asset');
gml_db_assert(count(GML_Page_Cache::pending_clusters(100))>=3,'normal shared edit retains resource cache outbox side effects');
gml_db_assert(!GML_Translation_Memory::update_reviewed($id,'Stale row replacement',$edit,false,GML_Manual_Translation::editor_guard($id,$token)),'old row and impact tokens reject another overwrite');
$snapshot=GML_Manual_Translation::editor_snapshot($id);$token=GML_Manual_Translation::token($snapshot);$edit=GML_Translation_Memory::edit_token($snapshot['tm']);
$m=GML_Resource_Manifest_Store::manifest_table();$wpdb->query($wpdb->prepare("UPDATE $m SET manifest_fingerprint=%s WHERE resource_key=%s",hash('sha256','changed manifest'),$resources[0]->get_key()));
gml_db_assert(!GML_Translation_Memory::delete_by_id($id,$edit,GML_Manual_Translation::editor_guard($id,$token)),'manifest version change rejects deletion');
$snapshot=GML_Manual_Translation::editor_snapshot($id);$token=GML_Manual_Translation::token($snapshot);$edit=GML_Translation_Memory::edit_token($snapshot['tm']);
gml_db_assert(GML_Translation_Memory::delete_by_id($id,$edit,GML_Manual_Translation::editor_guard($id,$token)),'fresh confirmed scope permits deliberate deletion');
gml_db_assert(!$wpdb->get_var($wpdb->prepare("SELECT id FROM $tm WHERE id=%d",$id)),'only selected shared asset deleted');
wp_set_current_user(0);gml_db_assert(GML_Manual_Translation::editor_snapshot($id)===[],'anonymous impact reads are denied');
gml_db_assert($GLOBALS['gml_test_http_calls']===0 && get_option('gml_translation_paused') && !get_option('gml_ai_translation_enabled'),'shared impact and edits do not call AI or resume translation');
echo "OK shared impact preview and version guards\n";
