<?php
/** A render fence carried by the cached HTML, never a live response header. */
if ( ! defined( 'ABSPATH' ) ) exit;
final class GML_Cache_Proof {
    const META = 'gml-cache-proof';
    private static $sealed = false;
    public static function register_hooks() {
        add_filter( 'gml_resource_cache_render_start', [ __CLASS__, 'start' ], 10, 2 );
        add_filter( 'gml_resource_cache_rendered_html', [ __CLASS__, 'seal' ], 10, 2 );
        add_filter( 'gml_resource_cache_can_store', [ __CLASS__, 'can_store' ] );
    }
    public static function can_store( $allowed ) { return $allowed && self::$sealed; }
    public static function start( $unused, $lang ) {
        self::$sealed = false;
        if ( is_user_logged_in() || is_admin() || wp_doing_ajax() || is_404() ) return null;
        $resource = GML_Resource_Identity::current_public();
        if ( ! $resource || ! $resource->is_eligible() ) return null;
        $url = rtrim( home_url( '/' ), '/' ) . GML_URL_Helper::strip_home_path( $_SERVER['REQUEST_URI'] ?? '/' );
        foreach ( GML_Page_Cache::cluster_urls( $resource ) as $member ) {
            if ( self::same_url( $url, $member ) ) return self::snapshot( $resource, $lang, $member );
        }
        return null;
    }
    private static function same_url( $left, $right ) {
        $left = GML_URL_Helper::internal_absolute_path( $left );
        $right = GML_URL_Helper::internal_absolute_path( $right );
        return $left !== null && $right !== null && $left === $right;
    }
    public static function snapshot( GML_Resource_Identity $resource, $lang, $url ) {
        global $wpdb;
        // An unassigned blog role shares the home URL, including static homes.
        // The public query resolves the actual front-page role for that URL.
        // Mirror that existing route identity; fence ALL aliases below.
        if ( $resource->get_type() === 'role' && $resource->get_variant() === 'posts_page'
            && $resource->get_object_id() === 0 ) {
            $resource = GML_Resource_Identity::front_page();
        }
        $manifest = GML_Resource_Manifest_Store::get_by_key( $resource->get_key() );
        if ( ! $manifest ) return null;
        $epoch = GML_Page_Cache::epoch( $manifest->id );
        if ( ! wp_is_uuid( $epoch ) ) return null;
        // Policy stays authoritative. This stamp does not make a page indexable.
        $status = GML_Public_Eligibility::get_status( $resource, $lang, [ 'entrypoint' => 'cache_verification' ] );
        if ( $wpdb->last_error !== '' || ! $status ) return null;
        $table = GML_Resource_Manifest_Store::manifest_table();
        $related = $wpdb->get_results( $wpdb->prepare(
            "SELECT m.id,COALESCE(d.option_value,SUBSTRING_INDEX(e.option_value,'|',1),'') AS epoch
             FROM $table m LEFT JOIN {$wpdb->options} e ON e.option_name=CONCAT(%s,m.id)
             LEFT JOIN {$wpdb->options} d ON d.option_name=CONCAT(%s,m.id)
             WHERE m.source_url_hash=%s ORDER BY m.id",
            GML_Page_Cache::EPOCH_PREFIX, GML_Page_Cache::CLUSTER_PREFIX, $manifest->source_url_hash
        ), ARRAY_A );
        if ( $wpdb->last_error !== '' ) return null;
        return [ 'resource_id' => (int) $manifest->id, 'lang' => (string) $lang, 'url' => $url,
            'epoch' => $epoch, 'revision' => $resource->get_source_revision(),
            'related_epochs' => $related,
            'indexable' => ! empty( $status['public_eligible'] ),
            'config' => hash( 'sha256', wp_json_encode( [
                defined( 'GML_VERSION' ) ? GML_VERSION : '',
                get_option( 'gml_languages', [] ), get_option( 'gml_source_lang', 'en' ),
                GML_Resource_Manifest_Manager::global_generation(), get_option( 'blog_public' ),
                get_option( 'gml_multilingual_enabled' ), get_option( 'gml_seo', [] ),
            ] ) ) ];
    }
    public static function seal( $html, $before ) {
        self::$sealed = false;
        if ( ! is_array( $before ) || (int) http_response_code() !== 200 || ! is_string( $html ) ) return $html;
        $resource = GML_Resource_Identity::current_public();
        if ( ! $resource ) return $html;
        $after = self::snapshot( $resource, $before['lang'], $before['url'] );
        if ( $before !== $after ) return $html;
        $fields = self::fields( $html, false );
        if ( ! $fields ) return $html;
        $payload = [ 'v' => 1, 'snapshot' => $before, 'fields' => $fields, 'rendered_at' => time() ];
        $json = wp_json_encode( $payload );
        $token = base64_encode( $json ) . '.' . hash_hmac( 'sha256', $json, wp_salt( 'auth' ) );
        $marker = '<meta name="' . self::META . '" content="' . esc_attr( $token ) . '">';
        require_once __DIR__ . '/class-output-buffer.php';
        $head = false; $count = 0;
        $result = GML_Translation_Output_Buffer::map_markup_tags( $html, static function( $tag ) use ( $marker, &$head, &$count ) {
            if ( $count ) return $tag;
            if ( preg_match( '~^<head\b~i', $tag ) ) $head = true;
            if ( $head && preg_match( '~^</head\s*>$~i', $tag ) ) { $count++; $head = false; return $marker . $tag; }
            return $tag;
        } );
        self::$sealed = is_string( $result ) && $count === 1;
        return self::$sealed ? $result : $html;
    }
    /** Normalize text, not its meaning. DOM changes/minification that change data fail closed. */
    public static function fields( $html, $allow_proof = true, &$reason = null ) {
        $reason = '';
        if ( strlen( $html ) > 2097152 || ! class_exists( 'DOMDocument' ) ) { $reason = 'html_limit_or_dom_unavailable'; return null; }
        $previous = libxml_use_internal_errors( true );
        $dom = new DOMDocument();
        $loaded = $dom->loadHTML( '<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING );
        libxml_clear_errors(); libxml_use_internal_errors( $previous );
        if ( ! $loaded ) { $reason = 'html_parse_failed'; return null; }
        $xpath = new DOMXPath( $dom );
        $text = static function( $value ) { return trim( preg_replace( '/\s+/u', ' ', html_entity_decode( $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) ); };
        $titles = $xpath->query( '/html/head/title' );
        $roots = $dom->getElementsByTagName( 'html' );
        $bodies = $dom->getElementsByTagName( 'body' );
        if ( $roots->length !== 1 || $bodies->length !== 1 ) { $reason = 'document_structure'; return null; }
        if ( $titles->length !== 1 ) { $reason = 'title_cardinality'; return null; }
        $description = []; $robots = []; $canonical = [];
        // A pre-existing proof anywhere still prevents duplicate sealing.
        if ( ! $allow_proof ) foreach ( $dom->getElementsByTagName( 'meta' ) as $tag ) {
            if ( strtolower( $tag->getAttribute( 'name' ) ) === self::META ) return null;
        }
        foreach ( $xpath->query( '/html/head/meta' ) as $tag ) {
            $name = strtolower( $tag->getAttribute( 'name' ) );
            if ( $name === 'description' ) $description[] = $text( $tag->getAttribute( 'content' ) );
            if ( in_array( $name, [ 'robots', 'googlebot', 'bingbot' ], true ) ) $robots[] = strtolower( $tag->getAttribute( 'content' ) );
        }
        foreach ( $xpath->query( '/html/head/link' ) as $tag ) {
            if ( strtolower( $tag->getAttribute( 'rel' ) ) === 'canonical' ) $canonical[] = $tag->getAttribute( 'href' );
        }
        if ( count( $description ) > 1 ) { $reason = 'description_cardinality'; return null; }
        if ( count( $canonical ) !== 1 ) { $reason = 'canonical_cardinality'; return null; }
        foreach ( $xpath->query( '//script|//style|//noscript' ) as $node ) $node->parentNode->removeChild( $node );
        return [ 'lang' => strtolower( str_replace( '_', '-', $roots->item( 0 )->getAttribute( 'lang' ) ) ),
            'title' => $text( $titles->item( 0 )->textContent ), 'description' => $description,
            'robots' => $robots, 'canonical' => $canonical[0],
            'body_digest' => hash( 'sha256', $text( $bodies->item( 0 )->textContent ) ) ];
    }
    public static function verify( $html, array $expected, $header_robots = '', &$diagnostic = null ) {
        $diagnostic = [ 'observed_at' => time() ];
        if ( strlen( $html ) > 2097152 ) return 'oversize_html';
        $dom = new DOMDocument(); $previous = libxml_use_internal_errors( true );
        $dom->loadHTML( '<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING );
        libxml_clear_errors(); libxml_use_internal_errors( $previous );
        $tokens = [];
        foreach ( $dom->getElementsByTagName( 'meta' ) as $tag ) if ( strtolower( $tag->getAttribute( 'name' ) ) === self::META ) $tokens[] = $tag->getAttribute( 'content' );
        if ( count( $tokens ) !== 1 ) return 'missing_render_proof';
        $parts = explode( '.', $tokens[0] );
        if ( count( $parts ) !== 2 ) return 'invalid_render_proof';
        $json = base64_decode( $parts[0], true );
        if ( ! is_string( $json ) || ! hash_equals( hash_hmac( 'sha256', $json, wp_salt( 'auth' ) ), $parts[1] ) ) return 'invalid_render_signature';
        $payload = json_decode( $json, true );
        if ( ! is_array( $payload ) || ( $payload['v'] ?? 0 ) !== 1 ) return 'old_render_version';
        if ( isset( $payload['rendered_at'] ) && is_int( $payload['rendered_at'] ) ) $diagnostic['rendered_at'] = $payload['rendered_at'];
        if ( ( $payload['snapshot'] ?? null ) !== $expected ) {
            $diagnostic['signed_snapshot_digest'] = hash( 'sha256', wp_json_encode( $payload['snapshot'] ?? null ) );
            $diagnostic['expected_snapshot_digest'] = hash( 'sha256', wp_json_encode( $expected ) );
            return 'old_render_version';
        }
        $fields = self::fields( $html, true, $reason );
        if ( ! $fields || $fields !== ( $payload['fields'] ?? null ) ) {
            if ( ! $fields ) $diagnostic['extraction_reason'] = $reason;
            else foreach ( [ 'lang','title','description','robots','canonical','body_digest' ] as $key ) {
                $signed = $payload['fields'][$key] ?? null;
                if ( $fields[$key] !== $signed ) $diagnostic['differences'][$key] = [
                    'signed_digest' => hash( 'sha256', wp_json_encode( $signed ) ),
                    'observed_digest' => hash( 'sha256', wp_json_encode( $fields[$key] ) ),
                ];
            }
            return 'render_fields_changed';
        }
        $lang = strtolower( str_replace( '_', '-', $expected['lang'] ) );
        if ( $fields['lang'] !== $lang && strpos( $fields['lang'], $lang . '-' ) !== 0 ) return 'wrong_language';
        if ( ! self::same_url( $fields['canonical'], $expected['url'] ) || $fields['title'] === '' ) return 'wrong_canonical_or_title';
        $noindex = preg_match( '/\b(?:noindex|none)\b/i', implode( ',', $fields['robots'] ) . ',' . $header_robots );
        if ( (bool) $noindex === (bool) $expected['indexable'] ) return 'robots_policy_mismatch';
        return '';
    }
    public static function safe_diagnostic( $value ) {
        if ( ! is_array( $value ) ) return [];
        $safe = [];
        foreach ( [ 'rendered_at', 'observed_at' ] as $key ) if ( isset( $value[$key] ) && is_int( $value[$key] ) && $value[$key] > 0 ) $safe[$key] = $value[$key];
        foreach ( [ 'signed_snapshot_digest', 'expected_snapshot_digest' ] as $key ) if ( is_string( $value[$key] ?? null ) && preg_match( '/^[a-f0-9]{64}$/D', $value[$key] ) ) $safe[$key] = $value[$key];
        if ( in_array( $value['extraction_reason'] ?? '', [ 'html_limit_or_dom_unavailable', 'html_parse_failed', 'document_structure', 'title_cardinality', 'description_cardinality', 'canonical_cardinality' ], true ) ) $safe['extraction_reason'] = $value['extraction_reason'];
        foreach ( [ 'lang','title','description','robots','canonical','body_digest' ] as $key ) {
            $item = $value['differences'][$key] ?? [];
            if ( is_array( $item ) && is_string( $item['signed_digest'] ?? null ) && is_string( $item['observed_digest'] ?? null ) && preg_match( '/^[a-f0-9]{64}$/D', $item['signed_digest'] ) && preg_match( '/^[a-f0-9]{64}$/D', $item['observed_digest'] ) ) $safe['differences'][$key] = array_intersect_key( $item, array_flip( [ 'signed_digest','observed_digest' ] ) );
        }
        return $safe;
    }

}
