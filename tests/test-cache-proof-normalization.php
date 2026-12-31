<?php
/** Pure signed-field contract: no database, model or external request. */
define('ABSPATH',__DIR__);function wp_salt($unused){return'synthetic-cache-proof-key';}function wp_json_encode($v){return json_encode($v);}
class GML_URL_Helper {public static function internal_absolute_path($url){$p=parse_url($url);return isset($p['host'])&&$p['host']!=='example.invalid'?null:($p['path']??'/');}}
require dirname(__DIR__).'/src/class-cache-proof.php';$total=0;
function check_proof($ok,$label){global$total;$total++;if(!$ok)throw new RuntimeException('FAIL '.$label);}
function html_proof($body,$robots='index,follow',$canonical=true,$title='Document title'){return '<html lang="en"><head><title>'.$title.'</title><meta name="robots" content="'.$robots.'">'.($canonical?'<link rel="canonical" href="https://example.invalid/page/">':'').'</head><body>'.$body.'</body></html>';}
function signed_proof($html,$expected,$version=null){$f=GML_Cache_Proof::fields($html,true,$reason,!empty($expected['indexable']));if(!$f)throw new RuntimeException('Fixture cannot sign '.$reason);$json=wp_json_encode(['v'=>$version??GML_Cache_Proof::VERSION,'snapshot'=>$expected,'fields'=>$f,'rendered_at'=>time()]);return str_replace('</head>','<meta name="gml-cache-proof" content="'.base64_encode($json).'.'.hash_hmac('sha256',$json,wp_salt('auth')).'"></head>',$html);}
$expected=['lang'=>'en','url'=>'https://example.invalid/page/','indexable'=>true,'epoch'=>'synthetic-one'];
$fixtures=[['<section>\n<p>First block.</p>\n<p>Second block.</p>\n</section>','<section><p>First block.</p><p>Second block.</p></section>'],["<div>\n<h1>A title</h1>\n<ul>\n<li>One</li>\n<li>Two</li>\n</ul>\n</div>",'<div><h1>A title</h1><ul><li>One</li><li>Two</li></ul></div>']];
// The first pair contains literal source newlines, not escaped backslash characters.
$fixtures[0][0]=str_replace('\\n',"\n",$fixtures[0][0]);
foreach($fixtures as$i=>$pair){$signed=signed_proof(html_proof($pair[0]),$expected);$observed=str_replace($pair[0],$pair[1],$signed);check_proof(GML_Cache_Proof::verify($observed,$expected)==='','block formatting remains equivalent '.$i);}
foreach([['<span>One</span> <span>Two</span>','<span>One</span><span>Two</span>'],['<p>A <em>B</em> C</p>','<p>A<em>B</em>C</p>'],['<pre>one  two</pre>','<pre>one two</pre>'],["<textarea>one\n two</textarea>",'<textarea>one two</textarea>'],['<p>Literal &amp;amp; item</p>','<p>Literal &amp; item</p>'],['<p>one&nbsp;two</p>','<p>one two</p>'],['<div style="display:inline">One</div> <div style="display:inline">Two</div>','<div style="display:inline">One</div><div style="display:inline">Two</div>'],['<span style="white-space:pre-wrap">one  two</span>','<span style="white-space:pre-wrap">one two</span>'],['<p>Original</p>','<p>Altered</p>']]as$i=>$pair){$s=signed_proof(html_proof($pair[0]),$expected);check_proof(GML_Cache_Proof::verify(str_replace($pair[0],$pair[1],$s),$expected)==='render_fields_changed','real content change remains rejected '.$i);}
$s=signed_proof(html_proof('<p>Same body.</p>','index,follow',true,'Literal &amp;amp; title'),$expected);check_proof(GML_Cache_Proof::verify(str_replace('Literal &amp;amp; title','Literal &amp; title',$s),$expected)==='render_fields_changed','nested title entity is not decoded twice');
$nonindex=$expected;$nonindex['indexable']=false;$h=html_proof('<p>Nonindex source</p>','noindex,follow',false);check_proof(GML_Cache_Proof::fields($h)===null,'default canonical requirement remains strict');$s=signed_proof($h,$nonindex);check_proof(GML_Cache_Proof::verify($s,$nonindex)==='','noindex can verify without a canonical');check_proof(GML_Cache_Proof::verify(str_replace('noindex,follow','index,follow',$s),$nonindex)!=='','missing noindex is not bypassed');
$wrong=html_proof('<p>Same</p>','noindex,follow');$wrong=str_replace('https://example.invalid/page/','https://example.invalid/other/',$wrong);check_proof(GML_Cache_Proof::verify(signed_proof($wrong,$nonindex),$nonindex)==='wrong_canonical_or_title','present nonindex canonical still must match');
check_proof(GML_Cache_Proof::fields(str_replace('</head>','<link rel="canonical" href="/duplicate"></head>',$wrong),true,$reason,false)===null,'duplicate nonindex canonical remains rejected');
$s=signed_proof(html_proof('<p>Same</p>'),$expected);check_proof(GML_Cache_Proof::verify(signed_proof(html_proof('<p>Same</p>'),$expected,1),$expected)==='old_render_version','v1 proof cannot be mistaken for normalized v2');$next=$expected;$next['epoch']='synthetic-two';check_proof(GML_Cache_Proof::verify($s,$next)==='old_render_version','resource version still fenced');
$d=[];check_proof(GML_Cache_Proof::verify(html_proof('<p>No proof</p>'),$expected,'',$d)==='missing_render_proof'&&$d['proof_count']===0&&$d['proof_state']==='absent','zero proof is diagnosed');$d=[];check_proof(GML_Cache_Proof::verify(str_replace('</body>','<meta name="gml-cache-proof" content="duplicate"></body>',$s),$expected,'',$d)==='missing_render_proof'&&$d['proof_count']===2&&$d['proof_state']==='multiple','multiple proofs are diagnosed');
$d=GML_Cache_Proof::safe_diagnostic(['path'=>'/page/?secret=x','redirect_path'=>'/target/','url_kind'=>'historical','redirect_kind'=>'local','http_status'=>301,'raw_html'=>'private','proof_count'=>100]);check_proof(!isset($d['path'],$d['raw_html'],$d['proof_count'])&&$d['redirect_path']==='/target/'&&$d['http_status']===301,'diagnostics stay bounded and omit query/body');

// Mail tag identity and surrounding text survive a supported edge rewrite.
// Fixed fixture values represent test@example.test under two unrelated masks.
$mail = '<a href="mailto:test@example.test">test@example.test</a>';
$wire_link = '255140565165405d44485549400b51405651';
$wire_label = '86f2e3f5f2c6e3fee7ebf6eae3a8f2e3f5f2';
$other_link = '127473797752776a737f627e773c66776166';
$other_label = '1076717b75507568717d607c753e64756364';
$span = '<span class="__cf_email__" data-cfemail="' . $wire_label . '">[email&#160;protected]</span>';
$edge_href = '/cdn-cgi/l/email-protection#' . $wire_link;
$protected = '<a href="' . $edge_href . '">' . $span . '</a>';
$sealed = signed_proof( html_proof( '<p>Contact ' . $mail . ' today</p>' ), $expected );
foreach ( [
    $mail,
    $protected,
    str_replace( '&#160;', ' ', $protected ),
    str_replace( $wire_label, strtoupper( $wire_link ), $protected ),
    str_replace( $edge_href, 'mailto:test@example.test', $protected ),
    str_replace( $span, 'test@example.test', $protected ),
    str_replace( '>test@example.test<', '><span>test@example.test</span><', $mail ),
] as $i => $link ) {
    check_proof( GML_Cache_Proof::verify( str_replace( $mail, $link, $sealed ), $expected ) === '', 'equivalent mail representation ' . $i );
}
foreach ( [
    '', '[email protected]', '<a href="mailto:test@example.test">[email&#160;protected]</a>',
    str_replace( $wire_label, '', $protected ),
    str_replace( $wire_label, 'xx', $protected ),
    str_replace( $wire_label, $wire_label . 'a', $protected ),
    str_replace( $wire_link, $other_link, $protected ),
    str_replace( $wire_label, $other_label, $protected ),
    str_replace( [ $wire_link, $wire_label ], [ $other_link, $other_label ], $protected ),
    str_replace( $edge_href, 'https://example.invalid' . $edge_href, $protected ),
    str_replace( 'protected]', 'protected] altered', $protected ),
    str_replace( '__cf_email__', 'incorrect', $protected ),
    str_replace( '<span ', '<span hidden ', $protected ),
    str_replace( '</span>', '</span>!', $protected ),
    str_replace( 'test@', 'other@', $mail ),
    str_replace( 'mailto:test@', 'mailto:other@', $mail ),
    str_replace( '>test@', '>other@', $mail ),
    str_replace( '</a>', '</a>!', $protected ),
] as $i => $link ) {
    check_proof( GML_Cache_Proof::verify( str_replace( $mail, $link, $sealed ), $expected ) === 'render_fields_changed', 'mail evidence absent or changed ' . $i );
}

// The caption is inside the anchor, outside the protected span. Only
// matching address evidence can stand in for the original address.
foreach ( [ 'Email:', 'Contact: ', 'Courriel : ', 'Почта: ' ] as $caption ) {
    $plain = str_replace( '>test@', '>' . $caption . 'test@', $mail );
    $masked = str_replace( $span, $caption . $span, $protected );
    $signed = signed_proof( html_proof( '<p>' . $plain . '</p>' ), $expected );
    $returned = str_replace( $plain, $masked, $signed );
    check_proof( GML_Cache_Proof::verify( $returned, $expected ) === '', 'caption inside mail link retains matching evidence' );
    foreach ( [
        $protected, str_replace( $caption, 'Other:', $masked ),
        str_replace( $caption, substr( $caption, -1 ) === ' ' ? rtrim( $caption ) : $caption . ' ', $masked ),
        str_replace( $wire_link, $other_link, $masked ),
        str_replace( $wire_label, $other_label, $masked ),
        str_replace( [ $wire_link, $wire_label ], [ $other_link, $other_label ], $masked ),
        str_replace( $span, '[email&#160;protected]', $masked ),
        str_replace( $span, '<span>[email&#160;protected]</span>', $masked ),
        str_replace( $span, $span . '!', $masked ),
        str_replace( '<span ', '<span hidden ', $masked ),
        str_replace( '<span ', '<span style="display:none" ', $masked ),
        str_replace( $edge_href, '/other/', $masked ),
        str_replace( $edge_href, 'mailto:test@example.test?subject=x', $masked ),
    ] as $i => $changed ) {
        check_proof( GML_Cache_Proof::verify( str_replace( $plain, $changed, $signed ), $expected ) === 'render_fields_changed', 'changed caption/evidence rejected ' . $i );
    }
    GML_Cache_Proof::fields( $signed, true, $why, true, $source_trace );
    check_proof( strpos( json_encode( $source_trace ), 'test@example.test' ) === false, 'no address in caption trace' );
}
$readback = str_replace( $mail, $protected, $sealed );
GML_Cache_Proof::fields( $readback, true, $why, true, $wire_trace );
check_proof( strpos( json_encode( $wire_trace ), 'test@example.test' ) === false, 'no private address in edge trace' );
foreach ( [ 'Contact ' => 'Contact', 'today' => 'tomorrow', 'Document title' => 'New title', 'index,follow' => 'noindex,follow' ] as $from => $to ) {
    check_proof( GML_Cache_Proof::verify( str_replace( $from, $to, $readback ), $expected ) === 'render_fields_changed', 'adjacent text or SEO remains bound: ' . $from );
}
check_proof( GML_Cache_Proof::verify( $readback, $next ) === 'old_render_version', 'protected mail does not bypass snapshot comparison' );
check_proof( GML_Cache_Proof::verify( $readback, $expected, 'noindex' ) === 'robots_policy_mismatch', 'header policy remains authoritative' );

// Oxygen card titles and actions are distinct labels. No global whitespace exception for anchors.
$gap = "\n\t\n\n\t";
$card = '<div class="oxy-post"><a class="oxy-post-title" href="/item/">Article 2030</a>' . $gap
    . '<a href="/item/" class="oxy-read-more">Read more</a></div>';
$compact = str_replace( $gap, '', $card );
foreach ( [
    $card,
    str_replace( '/item/', 'https://example.invalid/es/item/', $card ),
    str_replace( [ 'Article 2030', 'Read more' ], [ 'Статья 2030', 'Читать далее' ], $card ),
    $card . $card,
    str_replace( '<a ', '<a style="display:block" ', $card ),
] as $i => $markup ) {
    $token = signed_proof( html_proof( $markup ), $expected );
    $joined = str_replace( $gap, '', $markup );
    check_proof( GML_Cache_Proof::verify( str_replace( $gap, '', $token ), $expected ) === '', 'card indentation removed ' . $i );
    check_proof( GML_Cache_Proof::verify( str_replace( $joined, $markup, signed_proof( html_proof( $joined ), $expected ) ), $expected ) === '', 'card indentation added ' . $i );
}
GML_Cache_Proof::fields( html_proof( $compact ), true, $why, true, $card_trace );
check_proof( $card_trace['parts'] === [ [ 'text', 'Article 2030' ], [ 'card', hash( 'sha256', "/item/\0Article 2030\0Read more" ) ], [ 'text', 'Read more' ] ], 'card labels are independently bound' );
$token = signed_proof( html_proof( $card ), $expected );
check_proof( GML_Cache_Proof::verify( $token, $expected, [ 'index', 'noindex' ] ) === 'robots_policy_mismatch', 'repeated robots header does not hide noindex' );
check_proof( GML_Cache_Proof::is_html_type( [ 'text/html; charset=utf-8' ] ), 'single HTML header' );
foreach ( [ 'text/htmlish', 'text/plain; comment="text/html"', 'text/html, text/plain', [ 'text/html', 'text/plain' ] ] as $type ) {
    check_proof( ! GML_Cache_Proof::is_html_type( $type ), 'require unambiguous HTML' );
}
foreach ( [
    str_replace( 'Article 2030', 'Article2030', $compact ),
    str_replace( 'Read more', 'Readmore', $compact ),
    str_replace( '2030', '2031', $compact ),
    str_replace( 'Read more', 'New label', $compact ),
    str_replace( [ '2030<', '>Read' ], [ '2030R<', '>ead' ], $compact ),
    str_replace( $gap, '&nbsp;', $card ),
    str_replace( $gap, 'visible', $card ),
    str_replace( '2030<', '2030 <', $compact ),
    str_replace( '>Read', '> Read', $compact ),
    str_replace( 'class="oxy-post-title"', '', $compact ),
    str_replace( 'href="/item/" class', 'href="/other/" class', $compact ),
    '<div>Article 2030 Read more</div>',
    '<p>Article 2030</p><p>Read more</p>',
    '<div>Article 2030<br>Read more</div>',
    str_replace( '/item/', '/unrelated/', $compact ),
    str_replace( '>Read more</a>', '>Read</a> more', $compact ),
    str_replace( '<a class="oxy-post-title" href="/item/">Article 2030', 'Article <a class="oxy-post-title" href="/item/">2030', $compact ),
] as $i => $changed ) {
    check_proof( GML_Cache_Proof::verify( str_replace( $card, $changed, $token ), $expected ) === 'render_fields_changed', 'card content or role changed ' . $i );
}
foreach ( [
    '<a href="/item/">One</a>' . $gap . '<a href="/item/">Two</a>',
    str_replace( 'class="oxy-post"', 'class="oxy-post-other"', $card ),
    str_replace( 'oxy-post-title', 'other-oxy-post-title', $card ),
    str_replace( 'oxy-read-more', 'oxy-read-more-link', $card ),
    str_replace( 'href="/item/" class', 'href="/other/" class', $card ),
    str_replace( ' href="/item/"', '', $card ),
    str_replace( '/item/', '#anchor', $card ),
    str_replace( 'Article 2030', '<span>Article</span> 2030', $card ),
    str_replace( 'Read more', '<span>Read more</span>', $card ),
    str_replace( '<div ', '<div style="display:inline" ', $card ),
    str_replace( 'class="oxy-post-title"', 'style="display:inline" class="oxy-post-title"', $card ),
    str_replace( 'class="oxy-read-more"', 'style="display:inline" class="oxy-read-more"', $card ),
    str_replace( '<a ', '<a hidden ', $card ),
    str_replace( '<a ', '<a aria-hidden="true" ', $card ),
    str_replace( $gap, '<!-- boundary -->' . $gap, $card ),
    '<pre>' . $card . '</pre>',
    '<div style="white-space:pre-wrap">' . $card . '</div>',
    '<svg><text><tspan>One</tspan>' . $gap . '<tspan>Two</tspan></text></svg>',
] as $i => $other ) {
    $token = signed_proof( html_proof( $other ), $expected );
    check_proof( GML_Cache_Proof::verify( str_replace( $gap, '', $token ), $expected ) === 'render_fields_changed', 'unproven adjacency still significant ' . $i );
}
echo "OK normalized signed cache fields ($total checks)\n";
