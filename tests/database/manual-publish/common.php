<?php
/** Disposable WordPress fixtures; no real provider or production data. */
require dirname(__DIR__).'/bootstrap.php';
wp_set_current_user(1);
update_option('gml_multilingual_enabled',true);update_option('gml_ai_translation_enabled',true);update_option('gml_source_lang','en');
update_option('gml_languages',array_map(static function($l){return ['code'=>$l,'enabled'=>true,'paused'=>false];},['es','de','ru','fr']));
update_option('gml_translation_paused',false);update_option(GML_Translation_Queue_Scope::NORMAL_OPTION,1);
GML_Translation_Credentials::save('isolated-mock-key-not-a-real-credential','gemini');update_option('gml_translation_engine','gemini');
gml_test_product_init();if(getenv('GML_TEST_NO_ACTIVATE')!=='1')GML_Installer::activate();
const NEW_SOURCE='Synthetic equipment and matching controls for integration teams. Share the application and quantity for a configuration review.';
const FRENCH_MANUAL='Équipements synthétiques et commandes adaptées pour équipes d’intégration. Indiquez l’application et la quantité pour une revue de configuration.';
const OLD_SOURCE='Existing synthetic support paragraph for an isolated publishing fixture.';
const CONTROL_SOURCE='Unrelated synthetic background work remains enabled.';
$GLOBALS['checks']=[];$GLOBALS['calls']=[];$GLOBALS['trace']=[];
function check_path($ok,$label){$GLOBALS['checks'][]=['pass'=>(bool)$ok,'label'=>$label];if(!$ok)throw new RuntimeException('FAIL '.$label);}
function trace_path($phase,$value=[]){$GLOBALS['trace'][]=['time'=>microtime(true),'phase'=>$phase,'value'=>$value];}
function flags_path(){return [(bool)get_option('gml_multilingual_enabled'),(bool)get_option('gml_ai_translation_enabled'),(bool)get_option('gml_translation_paused'),get_option('gml_languages'),(bool)get_option(GML_Translation_Queue_Scope::NORMAL_OPTION)];}
function fixture_html($id){$post=get_post($id);return '<!doctype html><html lang="en"><head><title>'.esc_html($post->post_title).'</title><meta name="description" content="Isolated technical page"><meta name="robots" content="index, follow"><link rel="canonical" href="'.esc_url(get_permalink($id)).'"></head><body><h1>'.esc_html($post->post_title).'</h1>'.$post->post_content.'</body></html>';}
class Path_Renderer{public function render($resource,$inventory=false){unset($inventory);return fixture_html($resource->get_object_id());}}
class Path_Crawler extends GML_Content_Crawler{protected function fetch_rendered_html($post){return fixture_html($post->ID);}}
function nodes_path($id){return (new GML_HTML_Parser())->parse(fixture_html($id))['nodes'];}
function asset_set($nodes){$keys=[];foreach($nodes as $n)$keys[]=$n['hash'].'|'.$n['context_type'];$keys=array_values(array_unique($keys));sort($keys);return $keys;}
function tm_path($hash,$lang='fr'){global $wpdb;return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}gml_index WHERE source_hash=%s AND source_lang='en' AND target_lang=%s",$hash,$lang),ARRAY_A);}
function queue_path(){global $wpdb;return $wpdb->get_results("SELECT source_hash,target_lang,status,attempts,priority FROM {$wpdb->prefix}gml_queue ORDER BY id",ARRAY_A);}
function refresh_path($id){$r=GML_Resource_Identity::for_post($id);$m=GML_Resource_Manifest_Store::get_by_key($r->get_key());return (new GML_Resource_Manifest_Discovery(new Path_Renderer()))->refresh_inventory($r,GML_Resource_Manifest_Store::snapshot_version($m),$r->get_source_revision());}
function frontend_path($id,$langs=['es','de','ru','fr']){$parsed=(new GML_HTML_Parser())->parse(fixture_html($id));$parsed['resource']=GML_Resource_Identity::for_post($id);foreach($langs as $l)(new GML_Translator())->translate($parsed,$l);}
function statuses_path($id){$r=GML_Resource_Identity::for_post($id);$out=[];foreach(['es','de','ru','fr'] as $l){$s=GML_Public_Eligibility::get_status($r,$l);$out[$l]=['machine'=>$s['machine_status'],'public'=>$s['public_eligible'],'reason'=>$s['reason'],'required'=>$s['page_readiness']['required_count']??null,'translated'=>$s['page_readiness']['translated_count']??null];}return $out;}
function recalc_path($id){$r=GML_Resource_Identity::for_post($id);$m=GML_Resource_Manifest_Store::get_by_key($r->get_key());GML_Resource_Readiness::recalculate_resources([(int)$m->id]);}
function save_path($id,$text=FRENCH_MANUAL,$token=null){$r=GML_Resource_Identity::for_post($id);$snapshot=GML_Manual_Translation::inventory_snapshot($r->get_key(),md5(NEW_SOURCE),'fr');if(!$snapshot)return new WP_Error('fixture_no_snapshot');return GML_Manual_Translation::save_inventory($r->get_key(),md5(NEW_SOURCE),'fr',$token??GML_Manual_Translation::token($snapshot),$text);}
function policy_output_path($id,$lang){
 $buffer=new GML_Translation_Output_Buffer(false);$prop=new ReflectionProperty($buffer,'target_lang');$prop->setAccessible(true);$prop->setValue($buffer,$lang);$resource=GML_Resource_Identity::for_post($id);
 $gate=new ReflectionMethod($buffer,'publication_is_index_ready');$gate->setAccessible(true);$ready=$gate->invoke($buffer,false,$resource);$html=fixture_html($id);
 if(!$ready){$protect=new ReflectionMethod($buffer,'protect_incomplete_translation');$protect->setAccessible(true);$html=$protect->invoke($buffer,$html);}
 $cluster=GML_Public_Eligibility::get_cluster($resource);return ['gate'=>$ready,'robots_noindex'=>strpos($html,'noindex')!==false,'eligible_language_urls'=>array_keys($cluster['eligible_urls'])];
}
class Path_Provider{
 public function translate_batch($texts,$source,$target,$type){
  $record=['target'=>$target,'hashes'=>array_map('md5',$texts),'context'=>$type,'time'=>microtime(true)];$GLOBALS['calls'][]=$record;
  if(getenv('PATH_INFLIGHT')==='1'&&$target==='fr'&&in_array(md5(NEW_SOURCE),$record['hashes'],true)){
   file_put_contents($GLOBALS['barriers'].'/entered.json',json_encode($record));$deadline=microtime(true)+20;while(!is_file($GLOBALS['barriers'].'/release')&&microtime(true)<$deadline)usleep(20000);if(!is_file($GLOBALS['barriers'].'/release'))throw new RuntimeException('Test barrier timed out');
  }
  return array_map(static function($text)use($target){return strtoupper($target).' synthetic result '.$text;},$texts);
 }
 public function get_last_error(){return [];}
}
class Path_Worker extends GML_Queue_Processor{protected function create_api(){return new Path_Provider();}}
function target_calls($calls,$lang=null){$n=0;foreach($calls as $call)if(($lang===null||$call['target']===$lang)&&in_array(md5(NEW_SOURCE),$call['hashes'],true))$n++;return $n;}


function flags_storage_path(){global $wpdb;return $wpdb->get_results("SELECT option_name,option_value FROM {$wpdb->options} WHERE option_name IN ('gml_multilingual_enabled','gml_ai_translation_enabled','gml_translation_paused','gml_languages','gml_translation_normal_queue_enabled') ORDER BY option_name",ARRAY_A);}
