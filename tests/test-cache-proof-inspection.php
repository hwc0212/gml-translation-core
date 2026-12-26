<?php
/** Inspect exact normalizer input without changing the signed-field contract. */
require __DIR__.'/test-cache-proof-normalization.php';
require dirname(__DIR__).'/src/class-cache-proof-inspection.php';
$total=0;
$input=html_proof('<header><p>Navigation</p></header><main><h1>Inspection fixture</h1><p>Original &amp; verified sentence.</p><p>After paragraph.</p></main>');
$a=GML_Cache_Proof_Inspection::read($input);
check_proof(hash('sha256',json_encode($a['trace']['parts'],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES))===$a['fields']['body_digest'],'trace is the exact signed digest preimage, not a second parser');
$b=GML_Cache_Proof_Inspection::read(str_replace('Original &amp; verified','Changed &amp; verified',$input));
$d=GML_Cache_Proof_Inspection::difference($a,$b);
check_proof($d['index_zero_based']===2 && $d['signed_count']===4 && $d['observed_count']===4,'first differing index and both segment counts are exact');
check_proof($d['signed'][1]['path']==='/html/body/main/p[1]/text()' && $d['signed'][1]['text_window']==='Original & verified sentence.','path and decoded signed text are explicit');
check_proof($d['observed'][1]['text_window']==='Changed & verified sentence.' && $d['signed'][0]['text_window']==='Inspection fixture' && $d['signed'][2]['text_window']==='After paragraph.','neighbours and observed content are present');
check_proof($d['signed'][1]['window_codepoints'][0]==='U+004F','Unicode code points correspond to the actual fragment');
check_proof(GML_Cache_Proof_Inspection::difference($a,$a)===null,'identical fragments produce no invented difference');
$space=GML_Cache_Proof_Inspection::read(html_proof('<p>one&nbsp;two</p>'));$plain=GML_Cache_Proof_Inspection::read(html_proof('<p>one two</p>'));
$d2=GML_Cache_Proof_Inspection::difference($space,$plain);
check_proof(in_array('U+00A0',$d2['signed'][0]['window_codepoints'],true)&&$d2['first_different_byte']===3,'entity and whitespace differences retain actual bytes and Unicode');
mt_srand(1729);
for($i=0;$i<150;$i++){
 $body='<main><h1>Case '.$i.'</h1><p>Read <em>these</em> words &amp; &amp;amp; text '.mt_rand(0,10000).'</p><svg><title>Icon '.$i.'</title></svg><pre>keep  spaces' . "\n" . 'here</pre><textarea>Static text</textarea></main>';
 $h=html_proof($body);$normal=GML_Cache_Proof::fields($h);$inspected=GML_Cache_Proof_Inspection::read($h);
 check_proof($normal===$inspected['fields'],'opt-in tracing leaves every proof field unchanged '.$i);
}
$empty=GML_Cache_Proof_Inspection::read(html_proof(''));$first=GML_Cache_Proof_Inspection::difference($a,$empty);
check_proof($first['index_zero_based']===0 && $first['observed_count']===0 && $first['observed']===[],'removed entire body is inspectable without array errors');
$long=GML_Cache_Proof_Inspection::read(html_proof('<p>'.str_repeat('é',1000).'left</p>'));$long2=GML_Cache_Proof_Inspection::read(html_proof('<p>'.str_repeat('é',1000).'right</p>'));
$d3=GML_Cache_Proof_Inspection::difference($long,$long2);
check_proof($d3['first_different_byte']===2000 && strpos($d3['signed'][0]['text_window'],'left')!==false && $d3['signed'][0]['truncated'],'bounded UTF-8 window follows a late first difference');
echo 'OK exact body inspection ('.$total." checks)\n";
