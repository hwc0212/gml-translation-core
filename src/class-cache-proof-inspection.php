<?php
/** Bounded, opt-in inspection of the existing proof normalizer. Not a verifier. */
if ( ! defined( 'ABSPATH' ) ) exit;
final class GML_Cache_Proof_Inspection {
    public static function read( $html, $canonical_required = true ) {
        $fields = GML_Cache_Proof::fields( $html, true, $reason, $canonical_required, $trace );
        if ( ! $fields || ! is_array( $trace ) || strlen( wp_json_encode( $trace ) ) > 3145728 ) return new WP_Error( 'capture_input_unavailable', $reason ?: 'Body trace exceeds the private inspection limit.' );
        return [ 'html_bytes' => strlen( $html ), 'html_sha256' => hash( 'sha256', $html ), 'fields' => $fields, 'trace' => $trace ];
    }
    public static function summary( array $input ) {
        return [ 'html_bytes' => $input['html_bytes'], 'html_sha256' => $input['html_sha256'],
            'body_digest' => $input['fields']['body_digest'], 'segments' => count( $input['trace']['parts'] ) ];
    }
    public static function difference( array $left, array $right ) {
        $a = $left['trace']['parts']; $b = $right['trace']['parts'];
        $count = max( count( $a ), count( $b ) );
        for ( $i = 0; $i < $count; $i++ ) {
            if ( ( $a[$i] ?? null ) === ( $b[$i] ?? null ) ) continue;
            $x = $a[$i][1] ?? ''; $y = $b[$i][1] ?? ''; $offset = 0;
            while ( $offset < min( strlen( $x ), strlen( $y ) ) && $x[$offset] === $y[$offset] ) $offset++;
            $out = [ 'index_zero_based' => $i, 'signed_count' => count( $a ), 'observed_count' => count( $b ),
                'first_different_byte' => $offset, 'signed' => [], 'observed' => [] ];
            foreach ( [ 'signed' => $left, 'observed' => $right ] as $side => $input ) {
                foreach ( range( max( 0, $i - 1 ), min( count( $input['trace']['parts'] ) - 1, $i + 1 ) ) as $j ) {
                    if ( ! isset( $input['trace']['parts'][$j] ) ) continue;
                    $part = $input['trace']['parts'][$j]; $text = $part[1];
                    // A byte window cannot split UTF-8; display the first differing position and neighbours.
                    $start = $j === $i ? max( 0, $offset - 80 ) : 0;
                    while ( $start > 0 && isset( $text[$start] ) && ( ord( $text[$start] ) & 0xc0 ) === 0x80 ) $start--;
                    preg_match( '/^.{0,320}/us', substr( $text, $start ), $match );
                    $window = $match[0] ?? '';
                    $codepoints = [];
                    foreach ( preg_split( '//u', $window, -1, PREG_SPLIT_NO_EMPTY ) as $char ) {
                        $bytes = array_values( unpack( 'C*', $char ) ); $point = $bytes[0];
                        if ( count( $bytes ) > 1 ) { $point &= ( 1 << ( 7 - count( $bytes ) ) ) - 1; foreach ( array_slice( $bytes, 1 ) as $byte ) $point = ( $point << 6 ) | ( $byte & 63 ); }
                        $codepoints[] = sprintf( 'U+%04X', $point );
                    }
                    $out[$side][] = [ 'index' => $j, 'kind' => $part[0], 'path' => $input['trace']['paths'][$j],
                        'path_role' => 'normalized_segment_start', 'bytes' => strlen( $text ), 'window_byte_start' => $start, 'text_window' => $window,
                        'truncated' => $start > 0 || strlen( $window ) < strlen( $text ), 'window_codepoints' => $codepoints ];
                }
            }
            return $out;
        }
        return null;
    }
}
