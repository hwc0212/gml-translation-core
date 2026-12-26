<?php
/** Synthetic inline markup in script strings only. Requires the WordPress HTML API. */
require __DIR__ . '/bootstrap.php';
gml_test_product_init();
$url = home_url( '/' );
$expected = [ 'lang' => 'en', 'url' => $url, 'indexable' => true, 'epoch' => 'example' ];
$before = '<script data-test="a > b">build("<div></div>"); text("demo");</script>';
$after = '<script data-test="a > b">build("<div></div>");text("demo")</script>';
$html = '<html lang="en"><head><title>Proof</title><link rel="canonical" href="' . esc_attr( $url ) . '"></head><body>'
    . '<div>' . $before . '</div><main>Visible prose</main><div>' . $before . '</div>'
    . '<pre><code>&lt;script&gt;literal code&lt;/script&gt;</code></pre></body></html>';
$input = GML_Cache_Proof_Inspection::read( $html );
$observed = GML_Cache_Proof_Inspection::read( str_replace( $before, $after, $html ) );
gml_db_assert( $input['trace']['parts'] === [ [ 'text', 'Visible prose' ], [ 'pre', '<script>literal code</script>' ] ], 'script strings cannot close a parent and leak into body text' );
gml_db_assert( $observed['fields'] === $input['fields'], 'multiple minified raw-text elements keep identical proof fields' );
$json = wp_json_encode( [ 'v' => GML_Cache_Proof::VERSION, 'snapshot' => $expected, 'fields' => $input['fields'] ] );
$proof = base64_encode( $json ) . '.' . hash_hmac( 'sha256', $json, wp_salt( 'auth' ) );
$reply = str_replace( [ '</head>', $before ], [ '<meta name="gml-cache-proof" content="' . $proof . '"></head>', $after ], $html );
gml_db_assert( GML_Cache_Proof::verify( $reply, $expected ) === '', 'signed script-only reformat accepted' );
foreach ( [ 'Visible prose', 'literal code', '<title>Proof' ] as $needle ) {
    gml_db_assert( GML_Cache_Proof::verify( str_replace( $needle, $needle . ' changed', $reply ), $expected ) === 'render_fields_changed', 'prose, code examples and SEO changes remain detectable' );
}
