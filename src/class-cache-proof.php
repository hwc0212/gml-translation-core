<?php
/** A render fence carried by the cached HTML, never a live response header. */
if ( ! defined( 'ABSPATH' ) ) exit;
final class GML_Cache_Proof {
    const META = 'gml-cache-proof';
    const VERSION = 2;
    private const OUTPUT_REASONS = [ 'dictionary_read', 'html_limit', 'memory_limit', 'inventory_version', 'render_error', 'publication_policy' ];

    /** Untrusted response hint only. Never used to authorize a proof or an ACK. */
    private static function protection_hint( DOMDocument $dom ) {
        $reason = '';
        foreach ( $dom->getElementsByTagName( 'meta' ) as $tag ) {
            if ( $tag->parentNode->nodeName !== 'head' || strtolower( $tag->getAttribute( 'name' ) ) !== 'robots' ) continue;
            if ( $tag->getAttribute( 'data-gml-translation-status' ) !== 'incomplete' ) continue;
            if ( $reason !== '' || ! preg_match( '/\bnoindex\b/i', $tag->getAttribute( 'content' ) ) ) return '';
            $reason = $tag->getAttribute( 'data-gml-output-reason' );
            if ( ! in_array( $reason, self::OUTPUT_REASONS, true ) ) return '';
        }
        return $reason;
    }

    /** An early output guard has no seal to pair. Inspect only bounded HTML. */
    public static function unpaired_output_reason( $html ) {
        if ( ! is_string( $html ) || strlen( $html ) > 2097152 || stripos( $html, 'data-gml-output-reason' ) === false || ! class_exists( 'DOMDocument' ) ) return '';
        $previous = libxml_use_internal_errors( true );
        try {
            $dom = new DOMDocument();
            $dom->loadHTML( '<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING );
            return self::protection_hint( $dom );
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors( $previous );
        }
    }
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
        do_action( 'gml_cache_proof_seal_started' );
        self::$sealed = false;
        if ( ! is_array( $before ) || (int) http_response_code() !== 200 || ! is_string( $html ) ) return $html;
        $resource = GML_Resource_Identity::current_public();
        if ( ! $resource ) return $html;
        $after = self::snapshot( $resource, $before['lang'], $before['url'] );
        if ( $before !== $after ) return $html;
        $fields = self::fields( $html, false, $reason, ! empty( $before['indexable'] ) );
        if ( ! $fields ) return $html;
        $payload = [ 'v' => self::VERSION, 'snapshot' => $before, 'fields' => $fields, 'rendered_at' => time(), 'render_id' => wp_generate_uuid4() ];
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
        if ( self::$sealed ) do_action( 'gml_cache_proof_sealed', $html, $result, $before, $token );
        return self::$sealed ? $result : $html;
    }
    /**
     * libxml's HTML4 recovery can close an ancestor on an end tag in
     * JavaScript string data. Blanking that SCRIPT token after parsing is
     * too late. Edit only a private parse copy, never the response or proof.
     */
    private static function proof_input( $html ) {
        if ( stripos( $html, '<script' ) === false || ! method_exists( 'WP_HTML_Tag_Processor', 'set_modifiable_text' ) ) return $html;
        $tags = new WP_HTML_Tag_Processor( $html );
        while ( $tags->next_tag( 'SCRIPT' ) ) {
            // Do not consume adjacent visible content after a self-closing foreign element.
            if ( $tags->has_self_closing_flag() ) return $html;
            if ( strpos( $tags->get_modifiable_text(), '</' ) !== false && ! $tags->set_modifiable_text( '' ) ) return $html;
        }
        return $tags->get_updated_html();
    }

    /** Normalize text, not its meaning. DOM changes/minification that change data fail closed. */
    public static function fields( $html, $allow_proof = true, &$reason = null, $canonical_required = true, &$body_trace = null ) {
        $trace = func_num_args() >= 5;
        $body_trace = null;
        $reason = '';
        if ( strlen( $html ) > 2097152 || ! class_exists( 'DOMDocument' ) ) { $reason = 'html_limit_or_dom_unavailable'; return null; }
        $previous = libxml_use_internal_errors( true );
        $dom = new DOMDocument();
        $loaded = $dom->loadHTML( '<?xml encoding="UTF-8">' . self::proof_input( $html ), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING );
        libxml_clear_errors(); libxml_use_internal_errors( $previous );
        if ( ! $loaded ) { $reason = 'html_parse_failed'; return null; }
        $xpath = new DOMXPath( $dom );
        $text = static function( $value ) { return trim( preg_replace( '/[\x09\x0a\x0c\x0d\x20]+/u', ' ', $value ), " \t\n\r\f" ); };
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
        if ( count( $canonical ) > 1 || ( $canonical_required && count( $canonical ) !== 1 ) ) { $reason = 'canonical_cardinality'; return null; }
        foreach ( $xpath->query( '//script|//style|//noscript' ) as $node ) $node->parentNode->removeChild( $node );
        $body_digest = self::body_digest( $bodies->item( 0 ), $body_trace, $trace );
        if ( $body_digest === null ) { $reason = 'body_structure_or_encoding'; return null; }
        return [ 'lang' => strtolower( str_replace( '_', '-', $roots->item( 0 )->getAttribute( 'lang' ) ) ),
            'title' => $text( $titles->item( 0 )->textContent ), 'description' => $description,
            'robots' => $robots, 'canonical' => $canonical[0] ?? '',
            'body_digest' => $body_digest ];
    }
    /**
     * Fingerprint the exact bytes of a single address, not the public placeholder.
     * The first byte in the edge HTML representation is its per-value mask.
     * Feed the comparison directly into an origin-keyed tag. Never put recovered
     * contact data in the DOM, body trace, proof, persistent state or logs.
     */
    private static function address_tag( $value, $edge ) {
        if ( ! function_exists( 'wp_salt' ) ) return null;
        $mac = hash_init( 'sha256', HASH_HMAC, wp_salt( 'auth' ) );
        hash_update( $mac, "gml-cache-mail-v1\0" );
        if ( $edge ) {
            if ( ! preg_match( '/\A(?:[a-f0-9]{2}){4,255}\z/iD', $value ) ) return null;
            $wire = hex2bin( $value );
            for ( $i = 1, $n = strlen( $wire ); $i < $n; $i++ ) {
                hash_update( $mac, $wire[$i] ^ $wire[0] );
            }
        } else {
            if ( strlen( $value ) > 254 || ! filter_var( $value, FILTER_VALIDATE_EMAIL ) ) return null;
            hash_update( $mac, $value );
        }
        return hash_final( $mac );
    }

    /** Only a self-labelled mailto link with corroborating address evidence qualifies. */
    private static function mail_link_tag( DOMElement $link, &$caption ) {
        $caption = '';
        if ( $link->childNodes->length < 1 || $link->childNodes->length > 2 ) return null;
        $href = $link->getAttribute( 'href' );
        $prefix = '/cdn-cgi/l/email-protection#';
        if ( stripos( $href, 'mailto:' ) === 0 ) {
            $target = self::address_tag( substr( $href, 7 ), false );
        } elseif ( strpos( $href, $prefix ) === 0 ) {
            $target = self::address_tag( substr( $href, strlen( $prefix ) ), true );
        } else return null;
        if ( $target === null ) return null;

        $label = $link->firstChild;
        // A short caption may share the anchor with the address. The edge
        // replaces only the address with a span. Keep the exact caption in
        // the text stream, and still require matching link and label evidence.
        $caption_pattern = '\A\p{L}[\p{L}\p{M} -]{0,39}:[ \t]*';
        if ( $label->nextSibling ) {
            if ( $label->nodeType !== XML_TEXT_NODE || ! ( $label->nextSibling instanceof DOMElement )
                || ! preg_match( '/' . $caption_pattern . '\z/u', $label->nodeValue ) ) return null;
            $caption = $label->nodeValue;
            $label = $label->nextSibling;
        }
        if ( $label instanceof DOMElement ) {
            if ( $label->nodeName !== 'span' || $label->childNodes->length !== 1
                || $label->firstChild->nodeType !== XML_TEXT_NODE || $label->hasAttribute( 'style' )
                || $label->hasAttribute( 'hidden' ) ) return null;
        } elseif ( $label->nodeType !== XML_TEXT_NODE ) return null;
        $owner = $label instanceof DOMElement ? $label : $link;
        $text = $label->nodeValue;
        if ( $owner->hasAttribute( 'data-cfemail' ) ) {
            if ( ! preg_match( '/(?:^|\s)__cf_email__(?:\s|$)/D', $owner->getAttribute( 'class' ) )
                || ! in_array( $text, [ "[email\u{00a0}protected]", '[email protected]' ], true ) ) return null;
            $visible = self::address_tag( $owner->getAttribute( 'data-cfemail' ), true );
        } else {
            if ( $label === $link->firstChild && $label->nodeType === XML_TEXT_NODE
                && preg_match( '/' . $caption_pattern . '/u', $text, $match ) ) {
                $caption = $match[0];
                $text = substr( $text, strlen( $caption ) );
            }
            $visible = self::address_tag( $text, false );
        }
        return $visible !== null && hash_equals( $target, $visible ) ? $target : null;
    }

    /**
     * Oxygen post cards give the title and action separate rows via CSS.
     * Split those two labels even when a minifier drops the intervening
     * indentation. Never infer a boundary from adjacent links alone.
     */
    private static function card_identity( DOMElement $action ) {
        $space = " \t\n\r\f";
        if ( trim( $action->getAttribute( 'class' ), $space ) !== 'oxy-read-more' ) return false;
        $card = $action->parentNode;
        if ( ! ( $card instanceof DOMElement ) || $card->nodeName !== 'div'
            || trim( $card->getAttribute( 'class' ), $space ) !== 'oxy-post' ) return false;
        $title = $action->previousSibling;
        if ( $title && $title->nodeType === XML_TEXT_NODE && trim( $title->nodeValue, $space ) === '' ) {
            $title = $title->previousSibling;
        }
        if ( ! ( $title instanceof DOMElement ) || $title->nodeName !== 'a'
            || trim( $title->getAttribute( 'class' ), $space ) !== 'oxy-post-title' ) return false;
        $href = $action->getAttribute( 'href' );
        if ( $title->getAttribute( 'href' ) !== $href || ! preg_match( '~\A(?:/(?!/)|https?://[^/?#\s]+)[^\s]*\z~iD', $href ) ) return false;
        foreach ( [ $card, $title, $action ] as $node ) {
            if ( $node->hasAttribute( 'style' ) || $node->hasAttribute( 'hidden' ) || $node->hasAttribute( 'aria-hidden' ) ) return false;
        }
        $identity = [ $href ];
        foreach ( [ $title, $action ] as $link ) {
            if ( $link->childNodes->length !== 1 || $link->firstChild->nodeType !== XML_TEXT_NODE ) return false;
            $label = $link->firstChild->nodeValue;
            if ( $label === '' || trim( $label, $space ) !== $label ) return false;
            // Bind label boundaries, not only the surrounding text flow.
            $identity[] = preg_replace( '/[\x09\x0a\x0c\x0d\x20]+/', ' ', $label );
        }
        return hash( 'sha256', implode( "\0", $identity ) );
    }

    /** DOM has already decoded entities. Keep inline word boundaries and exact preformatted text. */
    private static function body_digest( DOMNode $body, &$trace = null, $collect = false ) {
        $parts = []; $flow = ''; $ok = true; $paths = []; $path = '';
        $flush = static function() use ( &$parts, &$flow, &$ok, &$paths, &$path, $collect ) {
            $text = preg_replace( '/[\x09\x0a\x0c\x0d\x20]+/u', ' ', $flow );
            if ( $text === null ) { $ok = false; return; }
            $text = trim( $text, " \t\n\r\f" );
            if ( $text !== '' ) { $parts[] = [ 'text', $text ]; if ( $collect ) $paths[] = $path; }
            $flow = ''; $path = '';
        };
        $blocks = array_fill_keys( explode( ' ', 'address article aside blockquote body br caption center dd details dialog div dl dt fieldset figcaption figure footer form h1 h2 h3 h4 h5 h6 header hgroup hr li main menu nav ol p section summary table tbody td tfoot th thead tr ul' ), true );
        $walk = null;
        $walk = static function( DOMNode $node, $depth = 0, $svg = false, $svg_text = false ) use ( &$walk, &$flow, &$parts, &$ok, $flush, $blocks, &$paths, &$path, $collect ) {
            if ( ! $ok || $depth > 256 ) { $ok = false; return; }
            if ( $node->nodeType === XML_TEXT_NODE || $node->nodeType === XML_CDATA_SECTION_NODE ) {
                if ( ! $svg || $svg_text || trim( $node->nodeValue ) !== '' ) {
                    $flow .= $node->nodeValue;
                    if ( $collect && $path === '' && trim( $node->nodeValue ) !== '' ) $path = $node->getNodePath();
                }
                return;
            }
            if ( ! $node instanceof DOMElement ) return;
            $tag = strtolower( $node->nodeName );
            if ( in_array( $tag, [ 'script', 'style', 'noscript' ], true ) ) return;
            $svg = $svg || $tag === 'svg';
            $svg_text = $svg_text || ( $svg && in_array( $tag, [ 'title', 'desc', 'text', 'tspan', 'textpath' ], true ) );
            $style = $node->getAttribute( 'style' );
            if ( in_array( $tag, [ 'pre', 'textarea' ], true ) || preg_match( '/(?:^|;)\s*white-space\s*:\s*(?:pre(?:-wrap|-line)?|break-spaces)\b/i', $style ) ) {
                $flush(); $parts[] = [ 'pre', $node->textContent ]; if ( $collect ) $paths[] = $node->getNodePath(); return;
            }
            $block = isset( $blocks[$tag] ) || ( $svg && in_array( $tag, [ 'svg', 'symbol', 'title', 'desc', 'text' ], true ) );
            if ( preg_match( '/(?:^|;)\s*display\s*:\s*(?:inline(?:-block|-flex|-grid)?|contents)\s*(?:!important\s*)?(?:;|$)/i', $style ) ) $block = false;
            elseif ( preg_match( '/(?:^|;)\s*display\s*:\s*(?:block|flex|grid|list-item|table)\s*(?:!important\s*)?(?:;|$)/i', $style ) ) $block = true;
            if ( $block ) $flush();
            elseif ( ! $svg && $tag === 'a' && ( $identity = self::card_identity( $node ) ) !== false ) {
                // A plain block boundary alone would also match two paragraphs
                // with the same labels after both links were lost. Bind the
                // shared destination without exporting the URL in inspections.
                $flush();
                $parts[] = [ 'card', $identity ];
                if ( $collect ) $paths[] = $node->getNodePath();
            }
            $mail = ! $svg && $tag === 'a' ? self::mail_link_tag( $node, $caption ) : null;
            if ( $mail !== null ) {
                // Preserve the position and surrounding inline whitespace. The NUL
                // delimiters cannot be supplied by an HTML text node.
                if ( $collect && $path === '' ) $path = $node->firstChild->getNodePath();
                $flow .= $caption . "\0mail:" . $mail . "\0";
            } else {
                foreach ( $node->childNodes as $child ) $walk( $child, $depth + 1, $svg, $svg_text );
            }
            if ( $block ) $flush();
        };
        $walk( $body ); $flush();
        $json = $ok ? json_encode( $parts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) : false;
        // Optional private inspection uses the exact digest input; it never changes that input.
        if ( $collect && is_string( $json ) && strlen( $json ) <= 2097152 && count( $parts ) <= 16384 ) $trace = [ 'parts' => $parts, 'paths' => $paths ];
        return is_string( $json ) ? hash( 'sha256', $json ) : null;
    }

    /** Only a single HTML media type can attest an HTML response. */
    public static function is_html_type( $value ) {
        if ( is_array( $value ) && count( $value ) === 1 ) $value = reset( $value );
        if ( ! is_string( $value ) || strpbrk( $value, ",\r\n" ) !== false ) return false;
        return strcasecmp( trim( explode( ';', $value, 2 )[0], " \t" ), 'text/html' ) === 0;
    }

    public static function verify( $html, array $expected, $header_robots = '', &$diagnostic = null ) {
        $diagnostic = [ 'observed_at' => time() ];
        if ( strlen( $html ) > 2097152 ) return 'oversize_html';
        $dom = new DOMDocument(); $previous = libxml_use_internal_errors( true );
        $dom->loadHTML( '<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING );
        libxml_clear_errors(); libxml_use_internal_errors( $previous );
        $hint = self::protection_hint( $dom );
        if ( $hint !== '' ) $diagnostic['output_reason'] = $hint;
        $tokens = [];
        foreach ( $dom->getElementsByTagName( 'meta' ) as $tag ) if ( strtolower( $tag->getAttribute( 'name' ) ) === self::META ) $tokens[] = $tag->getAttribute( 'content' );
        if ( count( $tokens ) !== 1 ) {
            $diagnostic['proof_count'] = min( 2, count( $tokens ) );
            $diagnostic['proof_state'] = $tokens ? 'multiple' : 'absent';
            if ( ! self::fields( $html, true, $reason, ! empty( $expected['indexable'] ) ) ) $diagnostic['extraction_reason'] = $reason;
            return 'missing_render_proof';
        }
        $parts = explode( '.', $tokens[0] );
        if ( count( $parts ) !== 2 ) return 'invalid_render_proof';
        $json = base64_decode( $parts[0], true );
        if ( ! is_string( $json ) || ! hash_equals( hash_hmac( 'sha256', $json, wp_salt( 'auth' ) ), $parts[1] ) ) return 'invalid_render_signature';
        $payload = json_decode( $json, true );
        if ( ! is_array( $payload ) || ( $payload['v'] ?? 0 ) !== self::VERSION ) return 'old_render_version';
        if ( isset( $payload['rendered_at'] ) && is_int( $payload['rendered_at'] ) ) $diagnostic['rendered_at'] = $payload['rendered_at'];
        if ( ( $payload['snapshot'] ?? null ) !== $expected ) {
            $diagnostic['signed_snapshot_digest'] = hash( 'sha256', wp_json_encode( $payload['snapshot'] ?? null ) );
            $diagnostic['expected_snapshot_digest'] = hash( 'sha256', wp_json_encode( $expected ) );
            return 'old_render_version';
        }
        $fields = self::fields( $html, true, $reason, ! empty( $expected['indexable'] ) );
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
        if ( $fields['title'] === '' || ( $fields['canonical'] === '' ? ! empty( $expected['indexable'] ) : ! self::same_url( $fields['canonical'], $expected['url'] ) ) ) return 'wrong_canonical_or_title';
        // WordPress HTTP transports can expose repeated headers as lists.
        // Never silently cast a noindex-bearing list to the string "Array".
        if ( is_array( $header_robots ) ) {
            foreach ( $header_robots as $line ) if ( ! is_string( $line ) ) return 'robots_policy_mismatch';
            $header_robots = implode( ',', $header_robots );
        }
        if ( ! is_string( $header_robots ) ) return 'robots_policy_mismatch';
        $noindex = preg_match( '/\b(?:noindex|none)\b/i', implode( ',', $fields['robots'] ) . ',' . $header_robots );
        if ( (bool) $noindex === (bool) $expected['indexable'] ) return 'robots_policy_mismatch';
        return '';
    }
    public static function safe_diagnostic( $value ) {
        if ( ! is_array( $value ) ) return [];
        $safe = [];
        if ( in_array( $value['output_reason'] ?? '', self::OUTPUT_REASONS, true ) ) $safe['output_reason'] = $value['output_reason'];
        foreach ( [ 'rendered_at', 'observed_at' ] as $key ) if ( isset( $value[$key] ) && is_int( $value[$key] ) && $value[$key] > 0 ) $safe[$key] = $value[$key];
        foreach ( [ 'signed_snapshot_digest', 'expected_snapshot_digest' ] as $key ) if ( is_string( $value[$key] ?? null ) && preg_match( '/^[a-f0-9]{64}$/D', $value[$key] ) ) $safe[$key] = $value[$key];
        if ( in_array( $value['extraction_reason'] ?? '', [ 'html_limit_or_dom_unavailable', 'html_parse_failed', 'document_structure', 'title_cardinality', 'description_cardinality', 'canonical_cardinality', 'body_structure_or_encoding' ], true ) ) $safe['extraction_reason'] = $value['extraction_reason'];
        if ( isset( $value['proof_count'] ) && is_int( $value['proof_count'] ) && $value['proof_count'] >= 0 && $value['proof_count'] <= 2 ) $safe['proof_count'] = $value['proof_count'];
        if ( in_array( $value['proof_state'] ?? '', [ 'absent', 'multiple' ], true ) ) $safe['proof_state'] = $value['proof_state'];
        if ( in_array( $value['url_kind'] ?? '', [ 'current', 'historical' ], true ) ) $safe['url_kind'] = $value['url_kind'];
        if ( in_array( $value['redirect_kind'] ?? '', [ 'local', 'foreign' ], true ) ) $safe['redirect_kind'] = $value['redirect_kind'];
        if ( is_int( $value['http_status'] ?? null ) && $value['http_status'] >= 100 && $value['http_status'] <= 599 ) $safe['http_status'] = $value['http_status'];
        foreach ( [ 'path', 'redirect_path' ] as $key ) {
            $path = $value[$key] ?? null;
            if ( is_string( $path ) && strlen( $path ) <= 240 && preg_match( '~^/(?!/)[^?\x23\x00-\x20\x7f]*$~D', $path ) ) $safe[$key] = $path;
        }
        foreach ( [ 'lang','title','description','robots','canonical','body_digest' ] as $key ) {
            $item = $value['differences'][$key] ?? [];
            if ( is_array( $item ) && is_string( $item['signed_digest'] ?? null ) && is_string( $item['observed_digest'] ?? null ) && preg_match( '/^[a-f0-9]{64}$/D', $item['signed_digest'] ) && preg_match( '/^[a-f0-9]{64}$/D', $item['observed_digest'] ) ) $safe['differences'][$key] = array_intersect_key( $item, array_flip( [ 'signed_digest','observed_digest' ] ) );
        }
        return $safe;
    }

}
