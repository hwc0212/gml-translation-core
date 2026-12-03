<?php
/** Registered syntax stays code; rendered text and enclosed customer copy remain translatable. */
require __DIR__.'/bootstrap.php';gml_test_product_init();gml_db_assert(GML_Installer::activate()===true,'shortcode schema available');
update_option('gml_ai_translation_enabled',false);update_option('gml_translation_paused',true);wp_set_current_user(1);
$calls=0;add_shortcode('gml_fixture',static function($atts,$content=null)use(&$calls){$calls++;return '<span class="visible">Rendered customer label</span>'.$content;});add_shortcode('gml_inner','__return_empty_string');
$parser=new GML_HTML_Parser();$control='[gml_fixture is_dropdown="true" show_flags="true"]';
$parsed=$parser->parse('<p>'.$control.'</p>');gml_db_assert($parsed['nodes']===[],'registered standalone control is not a translation asset');
foreach(['[gml_fixture /]','[gml_fixture][/gml_fixture]'] as $empty){$x=$parser->parse('<p>'.$empty.'</p>');gml_db_assert($x['nodes']===[],'empty or self-closing registered syntax is control-only');}
$x=$parser->parse('<input placeholder="[gml_fixture]" name="buyer"><p>Visible neighbor</p>');gml_db_assert(array_column($x['nodes'],'text')===['Visible neighbor'],'unrendered attribute shortcode is not translated as an attribute');
$parsed['replacements']=[$control=>'WRONG TRANSLATED CONTROL'];gml_db_assert($parser->rebuild($parsed)===$parsed['html'],'legacy translation of a control cannot alter its machine syntax');
$html='<p>Before '.$control.' after.</p><p>[gml_fixture key="sample"]Customer copy [gml_inner]Nested visible copy[/gml_inner][/gml_fixture]</p>';
$p=$parser->parse($html);$texts=array_column($p['nodes'],'text');gml_db_assert($texts===['Before','after.','Customer copy','Nested visible copy'],'mixed and nested visible copy is extracted without control delimiters');
$p['replacements']=['Before'=>'Vorher','after.'=>'danach.','Customer copy'=>'Kundentext','Nested visible copy'=>'Verschachtelter Text'];$out=$parser->rebuild($p);
gml_db_assert($out==='<p>Vorher '.$control.' danach.</p><p>[gml_fixture key="sample"]Kundentext [gml_inner]Verschachtelter Text[/gml_inner][/gml_fixture]</p>','replacement preserves exact shortcode attributes, nesting and surrounding spaces');
gml_db_assert($calls===0,'parsing and rebuilding never execute shortcode callbacks');
$rendered=do_shortcode('[gml_fixture]Enclosed customer text[/gml_fixture]');$p=$parser->parse($rendered);gml_db_assert(array_column($p['nodes'],'text')===['Rendered customer label','Enclosed customer text'],'native shortcode output is still discovered');
$p['replacements']=['Rendered customer label'=>'Visible human translation','Enclosed customer text'=>'Enclosed human translation'];gml_db_assert(strpos($parser->rebuild($p),'Visible human translation')!==false,'visible native rendered output is translated');
foreach(['[[gml_fixture]]','[unknown_synthetic_shortcode]','[10–20]','[gml_fixture-other]'] as $literal){$p=$parser->parse('<p>'.$literal.'</p>');gml_db_assert(in_array($literal,array_column($p['nodes'],'text'),true),'literal or unregistered bracket text remains visible: '.$literal);}
$html='<code>'.$control.'</code><textarea name="buyer">'.$control.'</textarea><script>var code="'.$control.'";</script><p>Visible label</p>';$p=$parser->parse($html);$p['replacements']=['Visible label'=>'Translated label',$control=>'BAD'];
gml_db_assert($parser->rebuild($p)===str_replace('Visible label','Translated label',$html),'code, input body and script preserve registered delimiters byte-for-byte');
$id=wp_insert_post(['post_type'=>'post','post_status'=>'publish','post_title'=>'Synthetic shortcode inventory']);$r=GML_Resource_Identity::for_post($id);$render=new class{function render($r){return '<html><body><p>[gml_fixture]</p><p>Actual readable detail</p></body></html>';}};
$q=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}gml_queue");gml_db_assert((new GML_Resource_Manifest_Discovery($render))->discover($r)===true,'inventory-only discovery handles leaked registered shortcode');
$m=GML_Resource_Manifest_Store::get_by_key($r->get_key());$hashes=$wpdb->get_col($wpdb->prepare('SELECT source_hash FROM '.GML_Resource_Manifest_Store::relation_table().' WHERE resource_id=%d',$m->id));
gml_db_assert($hashes===[md5('Actual readable detail')],'manifest contains actual text and excludes control-only source');
gml_db_assert((int)$wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}gml_queue")===$q && $GLOBALS['gml_test_http_calls']===0,'inventory-only shortcode handling adds no queue or provider request');
echo "OK shortcode control protection\n";
