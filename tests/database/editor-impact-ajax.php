<?php
/** Actual privileged AJAX endpoints: previews, confirmation, nonce and conflict boundaries. */
require __DIR__.'/bootstrap.php';gml_test_product_init();GML_Installer::activate();wp_set_current_user(1);
update_option('gml_ai_translation_enabled',false);update_option('gml_translation_paused',true);
$text='Unique AJAX impact Company '.wp_generate_uuid4();$ledger=GML_Translation_Memory::insert_missing_batch([['source_hash'=>md5($text),'source_text'=>$text,'source_lang'=>'en','target_lang'=>'de','translated_text'=>'Initial human text','context_type'=>'text','status'=>'manual']]);
$id=(int)$wpdb->get_var($wpdb->prepare("SELECT id FROM {$wpdb->prefix}gml_index WHERE source_hash=%s",md5($text)));
class GML_Impact_Ajax_Done extends RuntimeException{}
add_filter('wp_doing_ajax','__return_true');add_filter('wp_die_ajax_handler',static function(){return static function($message=''){echo $message;throw new GML_Impact_Ajax_Done();};});
$editor=new GML_Translation_Editor();
$call=static function($method,$post=[],$nonce=true)use($editor,$id){$_POST=['id'=>$id]+$post;$_REQUEST=['nonce'=>$nonce?wp_create_nonce('gml_editor_nonce'):'invalid'];ob_start();try{$editor->$method();}catch(GML_Impact_Ajax_Done $e){}return ob_get_clean();};
$before=GML_Manual_Translation::editor_snapshot($id);$preview=json_decode($call('ajax_translation_impact'),true);
gml_db_assert($preview['success'] && $preview['data']['resources']===[] && $preview['data']['source_text']===$text,'real AJAX preview shows a complete zero-reference shared asset');
gml_db_assert(GML_Manual_Translation::editor_snapshot($id)===$before,'AJAX preview is read-only');
$data=['edit_snapshot'=>$preview['data']['edit_snapshot'],'impact_snapshot'=>$preview['data']['impact_snapshot'],'translated_text'=>'Confirmed AJAX human text'];
$r=json_decode($call('ajax_save_translation',$data),true);gml_db_assert(!$r['success'],'save without shared-impact confirmation rejected');
$r=json_decode($call('ajax_save_translation',$data+['shared_confirmation'=>'1'],false),true);gml_db_assert(!is_array($r) || empty($r['success']),'bad nonce cannot save');
wp_set_current_user(0);$r=json_decode($call('ajax_translation_impact'),true);gml_db_assert(!$r['success'],'non-admin cannot read impact');$r=json_decode($call('ajax_save_translation',$data+['shared_confirmation'=>'1']),true);gml_db_assert(!$r['success'],'non-admin cannot mutate a shared translation');wp_set_current_user(1);
$r=json_decode($call('ajax_save_translation',$data+['shared_confirmation'=>'1']),true);gml_db_assert($r['success'],'actual AJAX confirmed save succeeds');
$r=json_decode($call('ajax_save_translation',$data+['shared_confirmation'=>'1']),true);gml_db_assert(!$r['success'],'actual AJAX old preview cannot overwrite a later human save');
$preview=json_decode($call('ajax_translation_impact'),true);$delete=['edit_snapshot'=>$preview['data']['edit_snapshot'],'impact_snapshot'=>$preview['data']['impact_snapshot']];
$r=json_decode($call('ajax_delete_translation',$delete),true);gml_db_assert(!$r['success'],'delete requires explicit impact confirmation');
$r=json_decode($call('ajax_delete_translation',$delete+['shared_confirmation'=>'1']),true);gml_db_assert($r['success'],'actual AJAX confirmed delete succeeds');
gml_db_assert(!$wpdb->get_var($wpdb->prepare("SELECT id FROM {$wpdb->prefix}gml_index WHERE id=%d",$id)),'AJAX delete removes only its selected row');
gml_db_assert($GLOBALS['gml_test_http_calls']===0 && get_option('gml_translation_paused') && !get_option('gml_ai_translation_enabled'),'AJAX workflow sends no HTTP/model request and preserves pause');
echo "OK impact AJAX guards\n";
