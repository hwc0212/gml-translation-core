<?php
/** Separate ordinary pending work from explicitly approved failed-item samples. */
if ( ! defined( 'ABSPATH' ) ) exit;

class GML_Translation_Queue_Scope {
    const NORMAL_OPTION = 'gml_translation_normal_queue_enabled';
    const SAMPLE_PAUSED_OPTION = 'gml_translation_retry_sample_paused';

    public static function current_source() {
        return GML_Language_Utils::normalize_code( get_option( 'gml_source_lang', 'en' ) );
    }

    public static function matches_source( array $row ) {
        $source = self::current_source();
        return $source !== '' && $source === ( $row['source_lang'] ?? '' ) && $source !== ( $row['target_lang'] ?? '' );
    }

    public static function normal_enabled() {
        // Legacy sample-only runs must not expand to the full queue on upgrade.
        return (bool) get_option( self::NORMAL_OPTION, ! get_option( 'gml_translation_retry_sample_ids', [] ) );
    }

    public static function enabled_languages() {
        $codes = [];
        foreach ( (array) get_option( 'gml_languages', [] ) as $language ) {
            if ( class_exists( 'GML_Language_Utils' ) && GML_Language_Utils::is_external_language( $language ) ) continue;
            if ( ! empty( $language['code'] ) && ( ! isset( $language['enabled'] ) || $language['enabled'] ) ) $codes[] = sanitize_key( $language['code'] );
        }
        return array_values( array_unique( $codes ) );
    }

    public static function normal_languages() {
        if ( ! self::normal_enabled() ) return [];
        $codes = [];
        foreach ( (array) get_option( 'gml_languages', [] ) as $language ) {
            if ( class_exists( 'GML_Language_Utils' ) && GML_Language_Utils::is_external_language( $language ) ) continue;
            if ( ! empty( $language['code'] ) && empty( $language['paused'] ) && ( ! isset( $language['enabled'] ) || $language['enabled'] ) ) $codes[] = sanitize_key( $language['code'] );
        }
        return array_values( array_unique( $codes ) );
    }

    /** Do not coerce malformed historic values to other queue ids (e.g. "12abc" to 12). */
    public static function sample_ids() {
        $raw = get_option( GML_Queue_Processor::SAMPLE_OPTION, [] );
        if ( ! is_array( $raw ) || count( $raw ) > GML_Queue_Processor::RETRY_LIMIT ) return [];
        $ids = [];
        foreach ( $raw as $id ) {
            if ( ( ! is_int( $id ) && ! is_string( $id ) ) || (int) $id < 1 || (string) (int) $id !== (string) $id || isset( $ids[$id] ) ) return [];
            $ids[$id] = (int) $id;
        }
        return array_values( $ids );
    }

    public static function sample_options_current( $locking = false, &$registration = null ) {
        global $wpdb;
        $keys = [ GML_Queue_Processor::SAMPLE_OPTION, self::NORMAL_OPTION, self::SAMPLE_PAUSED_OPTION,
            'gml_translation_paused', 'gml_source_lang', 'gml_languages', GML_Queue_Processor::CIRCUIT_OPTION ];
        if ( $locking ) {
            $keys[] = GML_Queue_Processor::LOCK_OPTION;
            $keys[] = GML_Translation_State::MULTILINGUAL_OPTION;
            $keys[] = GML_Translation_State::AI_OPTION;
            $keys[] = GML_Translation_State::LEGACY_OPTION;
            $keys[] = 'gml_translation_engine';
            $credential = GML_Translation_Credentials::option_name( get_option( 'gml_translation_engine', 'gemini' ) );
            if ( $credential ) $keys[] = $credential;
        }
        $placeholders = implode( ',', array_fill( 0, count( $keys ), '%s' ) );
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT option_name,option_value,option_id FROM {$wpdb->options} WHERE option_name IN ($placeholders)" . ( $locking ? ' FOR UPDATE' : '' ), $keys
        ), OBJECT_K );
        if ( $wpdb->last_error !== '' || ! is_array( $rows ) ) return false;
        // The same queue IDs may be released and registered again without
        // changing their timestamps. Bind confirmations to this marker row.
        $registration = $rows[GML_Queue_Processor::SAMPLE_OPTION]->option_id ?? null;
        foreach ( $keys as $key ) {
            $value = get_option( $key, null );
            if ( ( $rows[$key]->option_value ?? null ) !== ( $value === null ? null : (string) maybe_serialize( $value ) ) ) return false;
        }
        return true;
    }

    /** One bounded read shared by the admin, the resume command and the worker. */
    public static function sample_status( $locking = false ) {
        global $wpdb;
        $raw = get_option( GML_Queue_Processor::SAMPLE_OPTION, [] );
        $state = [ 'active'=>! empty( $raw ), 'valid'=>false, 'total'=>count( (array) $raw ), 'remaining'=>0,
            'language'=>'', 'paused'=>true, 'reason'=>'', 'snapshot'=>'', 'unfinished'=>[], 'missing'=>0 ];
        if ( ! $state['active'] ) return $state;
        $ids = self::sample_ids();
        if ( ! $ids ) { $state['reason'] = 'invalid_ids'; return $state; }
        $state['reason'] = 'read_failed';
        if ( ! self::sample_options_current( $locking, $registration ) || ! $registration ) return $state;
        $rows = $wpdb->get_results( "SELECT id,source_lang,target_lang,status,attempts,source_hash,context_type,priority,created_at,processed_at FROM {$wpdb->prefix}gml_queue WHERE id IN ("
            . implode( ',', $ids ) . ') ORDER BY id' . ( $locking ? ' FOR UPDATE' : '' ), ARRAY_A );
        if ( ! is_array( $rows ) || $wpdb->last_error !== '' ) return $state;
        $state['missing'] = count( $ids ) - count( $rows );
        $targets = array_unique( array_column( $rows, 'target_lang' ) );
        if ( count( $targets ) === 1 ) $state['language'] = reset( $targets );
        $reason = '';
        foreach ( $rows as $row ) {
            if ( ! in_array( $row['status'], [ 'pending', 'processing' ], true ) ) continue;
            $state['unfinished'][] = (int) $row['id'];
            if ( (int) $row['attempts'] < 3 ) $state['remaining']++;
            else $reason = 'exhausted';
            if ( ! self::matches_source( $row ) ) $reason = 'source_changed';
        }
        if ( $state['unfinished'] && ! in_array( $state['language'], self::enabled_languages(), true ) ) $reason = 'target_changed';
        // An already running batch can lose a terminal row during cleanup. It
        // may finish only surviving, approved rows. Never resume a partial list.
        if ( count( $rows ) !== count( $ids ) && ( ! $rows || self::sample_paused() ) ) $reason = 'missing_rows';
        $state['reason'] = $reason;
        $state['valid'] = $reason === '';
        $state['paused'] = self::sample_paused();
        // Pause is allowed during provider I/O. Its identity must survive
        // progress in this registration, but not deletion and re-registration.
        $state['pause_snapshot'] = self::pause_snapshot( $registration, $raw );
        $state['snapshot'] = hash( 'sha256', serialize( [ $registration, $raw, $rows, self::current_source(), self::enabled_languages(),
            self::normal_enabled(), (bool) get_option( 'gml_translation_paused', false ), $state['paused'] ] ) );
        return $state;
    }

    public static function pause_snapshot( $registration, $raw ) {
        return hash( 'sha256', serialize( [ 'pause', $registration, $raw ] ) );
    }

    public static function sample_paused() {
        if ( get_option( 'gml_translation_paused', false ) ) return true;
        $saved = get_option( self::SAMPLE_PAUSED_OPTION, null );
        if ( $saved !== null ) return (bool) $saved;
        $ids = self::sample_ids();
        if ( ! $ids ) return (bool) get_option( GML_Queue_Processor::SAMPLE_OPTION, [] );
        global $wpdb;
        $lang = $wpdb->get_var( $wpdb->prepare( "SELECT target_lang FROM {$wpdb->prefix}gml_queue WHERE id = %d", (int) reset( $ids ) ) );
        foreach ( (array) get_option( 'gml_languages', [] ) as $language ) {
            if ( ( $language['code'] ?? '' ) === $lang ) {
                if ( class_exists( 'GML_Language_Utils' ) && GML_Language_Utils::is_external_language( $language ) ) return true;
                return ! empty( $language['paused'] );
            }
        }
        return true;
    }

    public static function finish_sample() {
        // Snapshot the legacy default before removing the marker that defines it.
        $normal = (int) self::normal_enabled();
        update_option( self::NORMAL_OPTION, $normal, false );
        if ( (int) get_option( self::NORMAL_OPTION, -1 ) !== $normal || ! self::sample_options_current() ) return false;
        if ( ! delete_option( GML_Queue_Processor::SAMPLE_OPTION ) ) return false;
        delete_option( self::SAMPLE_PAUSED_OPTION );
        if ( ! self::normal_languages() ) {
            update_option( 'gml_translation_paused', true, false );
            update_option( 'gml_translation_pause_reason', [ 'code' => 'sample_finished', 'at' => time() ], false );
            if ( class_exists( 'GML_Translation_Activity' ) ) GML_Translation_Activity::record( 'sample_finished' );
            GML_Queue_Processor::unschedule_cron();
        }
        return true;
    }

    public static function has_work_scope() {
        return (bool) self::normal_languages()
            || ( ! self::sample_paused() && self::sample_status()['valid'] );
    }
}
