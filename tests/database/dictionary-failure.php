<?php
/** Distinguish a failed SELECT from a legitimate dictionary miss. */
ob_start();
require __DIR__ . '/bootstrap.php';
gml_test_product_init();
GML_Installer::activate();
update_option( 'gml_source_lang', 'en' );
update_option( 'gml_translation_paused', false );
delete_option( 'gml_translation_circuit_breaker' );
$translator = new class extends GML_Translator {
    protected function ai_translation_available() { return true; }
};
$nodes = [];
for ( $i = 0; $i < 501; ++$i ) {
    $text = 'Dictionary regression ' . $i;
    $nodes[] = [ 'text' => $text, 'hash' => md5( $text ), 'context_type' => 'text' ];
}
$last = $nodes[500];
$translator->save_to_index( $last['hash'], $last['text'], 'Manual value', 'en', 'de', 'text', 'manual' );
$pending = static function() use ( $wpdb ) {
    return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}gml_queue" );
};
$count = $pending();
$reads = 0;
$fail_at = 2;
$fault = static function( $query ) use ( &$reads, &$fail_at ) {
    if ( strpos( $query, 'SELECT source_hash, translated_text FROM ' ) === 0 && ++$reads === $fail_at ) {
        return 'SELECT gml_missing_dictionary_column';
    }
    return $query;
};
$previous = $wpdb->suppress_errors( false );
add_filter( 'query', $fault );
$failed = $translator->discover( [ 'nodes' => $nodes ], 'de' );
gml_db_assert( $reads === 2 && ! empty( $failed['dictionary_read_failed'] ) && $failed['enqueue_result'] === false, 'second dictionary chunk failure blocks discovery' );
gml_db_assert( $count === $pending() && ! $failed['replacements'], 'no partial replacements or queue after chunk failure' );
gml_db_assert( $wpdb->suppress_errors( false ) === false, 'database error display setting restored' );
$single = $translator->translate( [ 'nodes' => [ $last ] ], 'de' );
gml_db_assert( $reads === 3 && $single['replacements'][ $last['text'] ] === 'Manual value', 'failed hash was not marked missing' );
$fail_at = 4;
gml_db_assert( $translator->get_dictionary( 'de' ) === [] && $translator->full_dictionary_read_failed(), 'failed full dictionary identified' );
gml_db_assert( $translator->get_dictionary( 'de' )[ $last['hash'] ] === 'Manual value' && ! $translator->full_dictionary_read_failed() && $reads === 5, 'full dictionary can recover without a poisoned empty cache' );
$fail_at = 6;
$missing = [ 'nodes' => [ $nodes[0] ] ];
$result = $translator->translate( $missing, 'it' );
gml_db_assert( ! empty( $result['dictionary_read_failed'] ) && $pending() === $count, 'failed lookup never creates automatic work' );
remove_filter( 'query', $fault );
$wpdb->suppress_errors( $previous );
$result = $translator->discover( $missing, 'it' );
gml_db_assert( empty( $result['dictionary_read_failed'] ) && $result['enqueue_result'] === 1 && $pending() === $count + 1, 'legitimate empty result remains queueable' );
$wpdb->delete( $wpdb->prefix . 'gml_queue', [ 'source_hash' => $nodes[0]['hash'], 'target_lang' => 'it' ] );
$wpdb->delete( $wpdb->prefix . 'gml_index', [ 'source_hash' => $last['hash'], 'target_lang' => 'de' ] );
$markup = '<meta name="robots" content="noindex, follow" data-gml-translation-status="incomplete" data-gml-output-reason="dictionary_read">';
$wrap = static function( $tag ) { return '<html><head><title>Test</title>' . $tag . '</head><body>Sample</body></html>'; };
$diag = [];
gml_db_assert( GML_Cache_Proof::verify( $wrap( $markup ), [], '', $diag ) === 'missing_render_proof' && GML_Cache_Proof::safe_diagnostic( $diag )['output_reason'] === 'dictionary_read', 'output reason remains diagnostic and never verifies a response' );
foreach ( [ 'dictionary_read', 'html_limit', 'inventory_version', 'memory_limit', 'render_error', 'publication_policy' ] as $reason ) {
    gml_db_assert( GML_Cache_Proof::unpaired_output_reason( $wrap( str_replace( 'dictionary_read', $reason, $markup ) ) ) === $reason, 'unpaired output reason ' . $reason );
}
foreach ( [ $markup . $markup, str_replace( 'dictionary_read', 'unsafe', $markup ), str_replace( 'noindex', 'index', $markup ), str_replace( 'incomplete', 'complete', $markup ) ] as $bad ) {
    gml_db_assert( GML_Cache_Proof::unpaired_output_reason( $wrap( $bad ) ) === '', 'ignore ambiguous or invalid protection marker' );
}
gml_db_assert( GML_Cache_Proof::safe_diagnostic( [ 'output_reason' => 'SQL private' ] ) === [], 'untrusted diagnostics removed' );
gml_db_assert( $GLOBALS['gml_test_http_calls'] === 0, 'dictionary regressions use no provider' );
