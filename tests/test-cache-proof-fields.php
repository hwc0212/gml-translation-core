<?php
/** Offline DOM scope regressions: no WordPress, database, HTTP or model calls. */
define('ABSPATH', __DIR__);
require dirname(__DIR__).'/src/class-cache-proof.php';
$failed=0;$total=0;
function proof_check($ok,$label){global $failed,$total;$total++;if(!$ok)$failed++;echo ($ok?'PASS: ':'FAIL: ').$label."\n";}
function proof_html($head,$body=''){return '<!doctype html><html lang="en-US"><head>'.$head.'</head><body><h1>Visible content</h1>'.$body.'</body></html>';}
$seo='<meta name="description" content="Head description"><meta name="robots" content="index,follow"><link rel="canonical" href="https://example.invalid/">';
$head='<title>Document title</title>'.$seo;
$svg='<svg xmlns="http://www.w3.org/2000/svg"><defs>';
foreach(['mail','close','arrow','phone','bars'] as $icon)$svg.='<symbol id="icon-'.$icon.'"><title>Icon '.$icon.'</title><path d="M0 0L2 2"/></symbol>';
$svg.='</defs><use href="#icon-mail"/></svg>';
$normal=GML_Cache_Proof::fields(proof_html($head));
proof_check(is_array($normal)&&$normal['title']==='Document title','one real head title is accepted');
$one=GML_Cache_Proof::fields(proof_html($head,'<svg><title>Icon only</title></svg>'));
proof_check(is_array($one)&&$one['title']==='Document title','one SVG title cannot replace or duplicate the head title');
proof_check(GML_Cache_Proof::fields(proof_html('<title>A</title><title>B</title>'.$seo))===null,'two actual head titles remain rejected');
proof_check(GML_Cache_Proof::fields(proof_html($seo,'<svg><title>Icon only</title></svg>'))===null,'SVG-only title cannot satisfy a missing document title');
$five=GML_Cache_Proof::fields(proof_html($head,$svg));
proof_check(is_array($five)&&$five['title']==='Document title','five symbol titles are legitimate body content');
proof_check(GML_Cache_Proof::fields(proof_html($seo))===null,'missing head and SVG title is rejected');
$entity=GML_Cache_Proof::fields(proof_html('<TITLE>A &amp; B</TITLE>'.$seo));
proof_check(is_array($entity)&&$entity['title']==='A & B','HTML case and title entities retain their meaning');
proof_check(is_array($five)&&$five['body_digest']!==$normal['body_digest'],'SVG accessible labels remain part of the body digest');
$mutated=GML_Cache_Proof::fields(proof_html($head,str_replace('Icon phone','Modified phone label',$svg)));
proof_check(is_array($mutated)&&$mutated['body_digest']!==$five['body_digest'],'SVG text changes still change the body digest');
$foreign='<svg><foreignObject><div><meta name="description" content="Body fake description"><meta name="robots" content="noindex"><meta name="googlebot" content="none"><link rel="canonical" href="https://wrong.invalid/"></div></foreignObject></svg>';
$scoped=GML_Cache_Proof::fields(proof_html($head,$foreign));
proof_check(is_array($scoped)&&$scoped['description']===['Head description'],'description is taken from head, not SVG or body metadata');
proof_check(is_array($scoped)&&$scoped['robots']===['index,follow'],'robots cannot come from SVG or body metadata');
proof_check(is_array($scoped)&&$scoped['canonical']==='https://example.invalid/','body canonical cannot override or duplicate the document canonical');
$body_only=GML_Cache_Proof::fields(proof_html('<title>Document title</title><link rel="canonical" href="https://example.invalid/">',$foreign));
proof_check(is_array($body_only)&&$body_only['description']===[]&&$body_only['robots']===[],'body-only description and robots are not invented as document metadata');
proof_check(GML_Cache_Proof::fields(proof_html('<title>Document title</title>',$foreign))===null,'body canonical cannot satisfy a missing head canonical');
proof_check(GML_Cache_Proof::fields(proof_html($head.'<meta name="description" content="Duplicate">'))===null,'duplicate head descriptions remain rejected');
proof_check(GML_Cache_Proof::fields(proof_html($head.'<link rel="canonical" href="https://example.invalid/">'))===null,'duplicate head canonicals remain rejected');
$bots=GML_Cache_Proof::fields(proof_html($head.'<meta name="googlebot" content="NOINDEX"><meta name="bingbot" content="NONE">'));
proof_check(is_array($bots)&&$bots['robots']===['index,follow','noindex','none'],'all existing document robots authorities remain recorded');
proof_check(GML_Cache_Proof::fields(proof_html($head.'<meta name="gml-cache-proof" content="old">'),false)===null,'pre-existing head proof blocks a new seal');
proof_check(GML_Cache_Proof::fields(proof_html($head,'<meta name="gml-cache-proof" content="old">'),false)===null,'pre-existing body proof still blocks a new seal');
proof_check(GML_Cache_Proof::fields(str_repeat('x',2097153))===null,'oversize input remains rejected');
proof_check(is_array($five)&&$five['lang']==='en-us','document root still supplies normalized language');
echo "RESULT cache_proof_fields total=$total failed=$failed\n";
exit($failed?1:0);
