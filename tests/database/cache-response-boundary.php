<?php
/** Revalidate the actual response after transient filters and render hooks. */
ob_start();
require __DIR__ . '/bootstrap.php';
gml_test_product_init();
gml_db_assert( true === GML_Installer::activate(), 'cache boundary schema' );
if ( ! class_exists( 'GML_Translation_Output_Buffer', false ) ) {
    require_once dirname( ( new ReflectionClass( 'GML_Page_Cache' ) )->getFileName() ) . '/class-output-buffer.php';
}
wp_set_current_user( 0 );
$_SERVER['REQUEST_URI'] = '/de/cache-boundary/';
$_SERVER['REQUEST_METHOD'] = 'GET';
http_response_code( 200 );
$buffer = new class( false ) extends GML_Translation_Output_Buffer {
    public $public = true;
    public function render( $html ) {
        $this->source_lang = 'en';
        $this->target_lang = 'de';
        return $this->process_buffer( $html );
    }
    protected function publication_is_index_ready( $page_ready, $resource = null ) {
        return $this->public;
    }
};
$html = '<html><head><title>Catalog</title></head><body><p>Sample entry.</p></body></html>';
$entry = [
    'input' => hash( 'sha256', $html ), 'signed' => false, 'indexable' => true,
    'html' => str_replace( 'Sample entry.', 'Previous rendering.', $html ),
];
foreach ( [ 'baseline', 'version', 'identity', 'status', 'policy', 'read-error', 'form', 'authorization' ] as $case ) {
    $key = GML_Page_Cache::key( 'de' );
    $read = static function() use ( $case, $entry, $buffer ) {
        if ( $case === 'version' ) GML_Page_Cache::force_invalidate();
        if ( $case === 'identity' ) $_COOKIE['woocommerce_cart_hash'] = 'fixture';
        if ( $case === 'status' ) http_response_code( 503 );
        if ( $case === 'policy' ) $buffer->public = false;
        if ( $case === 'read-error' ) throw new RuntimeException( 'Synthetic read error' );
        if ( $case === 'form' ) $entry['html'] .= '<input name="order-form-nonce">';
        if ( $case === 'authorization' ) $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] = 'fixture';
        return $entry;
    };
    add_filter( 'pre_transient_' . $key, $read );
    $out = $buffer->render( $html );
    remove_filter( 'pre_transient_' . $key, $read );
    $hit = strpos( $out, 'Previous rendering.' ) !== false;
    gml_db_assert( $hit === ( $case === 'baseline' ) && strpos( $out, '</body>' ) !== false, "cache read $case" );
    if ( $case === 'policy' ) gml_db_assert( strpos( $out, 'noindex' ) !== false, 'withdrawn publication stays protected' );
    unset( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'], $_COOKIE['woocommerce_cart_hash'] );
    $buffer->public = true;
    http_response_code( 200 );
}
foreach ( [ 'version', 'status', 'identity', 'write-error', 'normal' ] as $case ) {
    GML_Page_Cache::force_invalidate();
    $key = GML_Page_Cache::key( 'de' );
    $render = static function( $result ) use ( $case ) {
        if ( $case === 'version' ) GML_Page_Cache::force_invalidate();
        if ( $case === 'identity' ) $_COOKIE['PHPSESSID'] = 'fixture';
        if ( $case === 'status' ) http_response_code( 503 );
        return $result;
    };
    $write = static function( $entry ) use ( $case ) {
        if ( $case === 'write-error' ) throw new RuntimeException( 'Synthetic write error' );
        return $entry;
    };
    add_filter( 'gml_resource_cache_rendered_html', $render );
    add_filter( 'pre_set_transient_' . $key, $write );
    $out = $buffer->render( $html );
    remove_filter( 'gml_resource_cache_rendered_html', $render );
    remove_filter( 'pre_set_transient_' . $key, $write );
    gml_db_assert( ( $case === 'normal' ) === ( false !== get_transient( $key ) ), "cache store $case" );
    gml_db_assert( strpos( $out, 'noindex' ) === false, 'storage faults do not change publication policy' );
    unset( $_COOKIE['PHPSESSID'] );
    http_response_code( 200 );
}
