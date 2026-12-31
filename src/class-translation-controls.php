<?php
/** Shared administration commands; scanning never controls the AI worker. */
if ( ! defined( 'ABSPATH' ) ) exit;
require_once __DIR__ . '/class-translation-queue-scope.php';
require_once __DIR__ . '/class-translation-activity.php';

class GML_Translation_Controls {
    public static function handle_request( array $post ) {
        if ( ! current_user_can( 'manage_options' ) ) return new WP_Error( 'forbidden', 'Unauthorized' );
        if ( isset( $post['gml_cache_action'] ) ) {
            check_admin_referer( 'gml_cache_action', 'gml_cache_nonce' );
            $action = sanitize_key( $post['gml_cache_action'] );
            // Old forms/bookmarks must never turn a cache refresh into data deletion.
            if ( ! in_array( $action, [ 'clear_all_cache', 'clear_lang_cache', 'refresh_page_cache' ], true ) ) {
                return new WP_Error( 'removed_action', 'This cache action is no longer available. No translations or queue items were deleted.' );
            }
            return self::refresh_cache( $post['gml_cache_confirmation'] ?? '' );
        }
        if ( isset( $post['gml_global_action'] ) || isset( $post['gml_lang_action'] ) ) {
            check_admin_referer( 'gml_translation_action', 'gml_translation_nonce' );
            $lang = isset( $post['gml_lang_action'] ) ? sanitize_key( $post['gml_lang_code'] ?? '' ) : '';
            $action = sanitize_key( $post['gml_global_action'] ?? $post['gml_lang_action'] );
            if ( isset( $post['gml_lang_action'] ) && $lang === '' ) return new WP_Error( 'invalid_language', 'Choose a configured language.' );
            if ( in_array( $action, [ 'start_all', 'start_lang' ], true ) ) return self::start( $lang );
            if ( in_array( $action, [ 'pause_all', 'pause_lang' ], true ) ) return self::pause( $lang );
            if ( $action === 'resume_sample' ) return self::resume_sample( $post['gml_sample_snapshot'] ?? '' );
            if ( $action === 'restore_sample' ) return self::change_sample( true, $post['gml_sample_snapshot'] ?? '' );
            if ( $action === 'pause_sample' ) return self::pause_sample( $post['gml_sample_snapshot'] ?? '' );
            return new WP_Error( 'invalid_action', 'Invalid translation action.' );
        }
        return null;
    }

    public static function start( $lang = '' ) {
        if ( ! current_user_can( 'manage_options' ) ) return new WP_Error( 'forbidden', 'Unauthorized' );
        if ( ! GML_Translation_State::multilingual_enabled() || ! GML_Translation_State::ai_available() ) {
            return new WP_Error( 'ai_unavailable', 'Enable the multilingual site and configure AI Translation first.' );
        }
        if ( GML_Queue_Processor::circuit_is_open() ) {
            return new WP_Error( 'safety_pause', 'Translation is safety-paused. Test the saved AI connection and retry a limited language sample first.' );
        }
        $languages = (array) get_option( 'gml_languages', [] );
        $found = false;
        $isolated_start = get_option( 'gml_translation_paused', false ) || ! GML_Translation_Queue_Scope::normal_enabled();
        foreach ( $languages as &$language ) {
            if ( class_exists( 'GML_Language_Utils' ) && GML_Language_Utils::is_external_language( $language ) ) {
                $language['paused'] = true;
                continue;
            }
            if ( $lang !== '' && $isolated_start ) $language['paused'] = true;
            if ( ( ! isset( $language['enabled'] ) || $language['enabled'] ) && ( $lang === '' || ( $language['code'] ?? '' ) === $lang ) ) {
                $language['paused'] = false;
                $found = true;
            }
        }
        unset( $language );
        if ( ! $found ) return new WP_Error( 'invalid_language', 'Choose a configured language.' );
        if ( ! GML_Queue_Processor::ensure_scheduled() ) return new WP_Error( 'schedule_failed', 'WordPress could not schedule translation. Pause settings were kept.' );
        update_option( GML_Translation_Queue_Scope::SAMPLE_PAUSED_OPTION, (int) GML_Translation_Queue_Scope::sample_paused(), false );
        update_option( GML_Translation_Queue_Scope::NORMAL_OPTION, 1, false );
        update_option( 'gml_languages', $languages );
        update_option( 'gml_translation_paused', false, false );
        delete_option( 'gml_translation_pause_reason' );
        GML_Translation_Activity::record( 'queue_resumed', [ 'language' => $lang, 'actor' => get_current_user_id() ] );
        return true;
    }

    public static function sample_status() {
        return GML_Translation_Queue_Scope::sample_status();
    }

    public static function resume_sample( $expected = null ) {
        return self::change_sample( false, $expected );
    }

    /** The same lease as retry selection and dispatch, including during WP-Cron registration. */
    private static function change_sample( $restore, $expected ) {
        global $wpdb;
        if ( ! current_user_can( 'manage_options' ) ) return new WP_Error( 'forbidden', 'Unauthorized' );
        $lock = GML_Queue_Processor::LOCK_OPTION;
        $lease = GML_Atomic_Option_Lock::acquire( $lock, 30 );
        if ( ! $lease ) return new WP_Error( 'sample_busy', 'The current translation batch is still finishing. Try again after it stops.' );
        $marker = GML_Queue_Processor::SAMPLE_OPTION;
        $normal = GML_Translation_Queue_Scope::NORMAL_OPTION;
        $paused = GML_Translation_Queue_Scope::SAMPLE_PAUSED_OPTION;
        $global = 'gml_translation_paused';
        $reason = 'gml_translation_pause_reason';
        $keys = [ $marker, $normal, $paused, $global, $reason, GML_Manual_Translation::JOB, 'notoptions', 'alloptions' ];
        $changed = new WP_Error( 'sample_changed', 'The retry sample or its settings changed. Refresh and review the current sample.' );
        $failed = new WP_Error( 'sample_write_failed', 'The retry sample could not be updated safely. Check database health and reload.' );
        $transaction = false;
        try {
            foreach ( $keys as $key ) wp_cache_delete( $key, 'options' );
            $sample = self::sample_status();
            if ( ! $sample['snapshot'] || ( $restore && $sample['valid'] ) || ( ! $restore && ( ! $sample['valid'] || $sample['missing'] ) ) ) {
                return new WP_Error( 'invalid_sample', 'This sample cannot perform that action. Check its language pair and queue records.' );
            }
            if ( $restore || $expected !== null ) {
                if ( ! is_string( $expected ) || ! hash_equals( $sample['snapshot'], $expected ) ) return $changed;
            }
            if ( ! $restore ) {
                if ( ! GML_Translation_State::multilingual_enabled() || ! GML_Translation_State::ai_available() ) {
                    return new WP_Error( 'ai_unavailable', 'Enable the multilingual site and configure AI Translation first.' );
                }
                if ( GML_Queue_Processor::circuit_is_open() ) return new WP_Error( 'safety_pause', 'Translation is safety-paused. Test the saved AI connection first.' );
                if ( ! $sample['remaining'] ) {
                    if ( ! GML_Atomic_Option_Lock::refresh( $lock, $lease, 30 ) ) return $changed;
                    return GML_Translation_Queue_Scope::finish_sample() ? true : $failed;
                }
                if ( ! GML_Queue_Processor::ensure_scheduled() ) return new WP_Error( 'schedule_failed', 'WordPress could not schedule translation. Pause settings were kept.' );
            }
            // Do not publish a half-restored marker or partially release the ordinary queue.
            $table = $wpdb->prefix . 'gml_queue';
            $engines = $wpdb->get_var( $wpdb->prepare(
                "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN (%s,%s) AND ENGINE='InnoDB'",
                $wpdb->options, $table
            ) );
            if ( (int) $engines !== 2 || (string) $wpdb->get_var( 'SELECT @@in_transaction' ) !== '0'
                || $wpdb->query( 'START TRANSACTION' ) === false ) return $failed;
            $transaction = true;
            $fresh = GML_Translation_Queue_Scope::sample_status( true );
            if ( ! hash_equals( $sample['snapshot'], $fresh['snapshot'] ) || ! GML_Atomic_Option_Lock::refresh( $lock, $lease, 30 ) ) return $changed;
            if ( $restore ) {
                $pending = GML_Manual_Translation::pending_id_from_storage( $job );
                if ( is_wp_error( $pending ) ) return $pending;
                if ( in_array( $job['state'] ?? '', [ 'accepted', 'generating', 'waiting' ], true )
                    && in_array( (int) $job['id'], $fresh['unfinished'], true ) ) {
                    if ( $pending ) return new WP_Error( 'sample_busy', 'An explicit translation request needs review before releasing this sample.' );
                    // A paused site may never run the worker to retire an expired
                    // request. Close only this job, in the same release transaction.
                    if ( ! GML_Manual_Translation::transition( $job, 'failed', [ 'error'=>'manual_expired' ] ) ) return $failed;
                }
                $ids = $fresh['unfinished'];
                if ( class_exists( 'GML_Manual_Holds' ) ) {
                    foreach ( $ids as $id ) if ( GML_Manual_Holds::frozen( $id ) ) return $changed;
                }
                // Preserve the original attempts, prior diagnostic, translations and terminal rows.
                if ( $ids && count( $ids ) !== $wpdb->query(
                    "UPDATE $table SET status='failed', error_message=COALESCE(NULLIF(error_message,''),'[sample_released] Retry cancelled by administrator.')
                     WHERE status IN ('pending','processing') AND id IN (" . implode( ',', $ids ) . ')'
                ) ) return $failed;
                if ( ! self::save_switch( $normal, GML_Translation_Queue_Scope::normal_enabled() ) ) return $failed;
                if ( 1 !== $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name=%s AND BINARY option_value=BINARY %s",
                    $marker, maybe_serialize( get_option( $marker ) ) ) ) || false === $wpdb->delete( $wpdb->options, [ 'option_name'=>$paused ] ) ) return $failed;
            } else {
                // Scheduling invokes third-party hooks. Recheck after locking the current options.
                if ( ! GML_Translation_State::multilingual_enabled() || ! GML_Translation_State::ai_available()
                    || GML_Queue_Processor::circuit_is_open() ) return $changed;
                $ordinary = ! get_option( $global, false ) && GML_Translation_Queue_Scope::normal_enabled();
                if ( ! self::save_switch( $normal, $ordinary ) || ! self::save_switch( $paused, false ) || ! self::save_switch( $global, false )
                    || false === $wpdb->delete( $wpdb->options, [ 'option_name'=>$reason ] ) ) return $failed;
            }
            if ( ! GML_Atomic_Option_Lock::refresh( $lock, $lease, 30 ) || false === $wpdb->query( 'COMMIT' ) ) return $failed;
            $transaction = false;
            if ( $restore ) GML_Queue_Processor::clear_readiness_cache();
            GML_Translation_Activity::record( $restore ? 'sample_released' : 'sample_resumed', [
                'language'=>$sample['language'], 'items'=>count( $sample['unfinished'] ), 'actor'=>get_current_user_id(),
            ] );
            return true;
        } finally {
            if ( $transaction ) $wpdb->query( 'ROLLBACK' );
            foreach ( $keys as $key ) wp_cache_delete( $key, 'options' );
            GML_Atomic_Option_Lock::release( $lock, $lease );
        }
    }

    /** Write directly inside the transaction. Publish option cache invalidations after commit. */
    private static function save_switch( $key, $enabled ) {
        global $wpdb;
        return false !== $wpdb->query( $wpdb->prepare(
            "INSERT INTO {$wpdb->options} (option_name,option_value,autoload) VALUES (%s,%d,'no')
             ON DUPLICATE KEY UPDATE option_value=VALUES(option_value)", $key, (int) $enabled
        ) );
    }

    public static function pause_sample( $expected = null ) {
        if ( ! current_user_can( 'manage_options' ) ) return new WP_Error( 'forbidden', 'Unauthorized' );
        global $wpdb;
        $marker = GML_Queue_Processor::SAMPLE_OPTION;
        $pause = GML_Translation_Queue_Scope::SAMPLE_PAUSED_OPTION;
        $raw = get_option( $marker, [] );
        $changed = new WP_Error( 'sample_changed', 'The retry sample changed or could not be paused. Reload and review it.' );
        if ( ! $raw || ! GML_Translation_Queue_Scope::sample_options_current( false, $registration ) || ! $registration ) return $changed;
        if ( $expected !== null && ( ! is_string( $expected )
            || ! hash_equals( GML_Translation_Queue_Scope::pause_snapshot( $registration, $raw ), $expected ) ) ) return $changed;
        // A pause must not wait for the worker to release its lease. Bind
        // the switch write to the still-current marker in one statement.
        $written = $wpdb->query( $wpdb->prepare(
            "INSERT INTO {$wpdb->options} (option_name,option_value,autoload)
             SELECT %s,'1','no' FROM {$wpdb->options} m
             WHERE m.option_id=%d AND m.option_name=%s AND BINARY m.option_value=BINARY %s
             ON DUPLICATE KEY UPDATE option_value='1'",
            $pause, $registration, $marker, maybe_serialize( $raw )
        ) );
        if ( ! $written ) return $changed;
        foreach ( [ $pause, 'alloptions', 'notoptions' ] as $key ) wp_cache_delete( $key, 'options' );
        if ( ! GML_Translation_Queue_Scope::has_work_scope() && GML_Manual_Translation::pending_id_from_storage() === 0 ) {
            GML_Queue_Processor::unschedule_cron();
        }
        return true;
    }

    public static function pause( $lang = '', $reason = 'manual_pause' ) {
        if ( ! current_user_can( 'manage_options' ) ) return new WP_Error( 'forbidden', 'Unauthorized' );
        if ( $lang === '' ) {
            update_option( GML_Translation_Queue_Scope::SAMPLE_PAUSED_OPTION, 1, false );
            update_option( 'gml_translation_paused', true, false );
            $reason = in_array( $reason, [ 'manual_pause', 'credentials_changed' ], true ) ? $reason : 'manual_pause';
            update_option( 'gml_translation_pause_reason', [ 'code' => $reason, 'at' => time(), 'actor' => get_current_user_id() ], false );
            GML_Translation_Activity::record( 'queue_paused', [ 'code' => $reason, 'actor' => get_current_user_id() ] );
            GML_Queue_Processor::unschedule_cron();
            return true;
        }
        $languages = (array) get_option( 'gml_languages', [] );
        foreach ( $languages as &$language ) {
            if ( ( $language['code'] ?? '' ) === $lang ) {
                if ( class_exists( 'GML_Language_Utils' ) && GML_Language_Utils::is_external_language( $language ) ) {
                    return new WP_Error( 'external_language', 'External language sites do not use this translation queue.' );
                }
                $language['paused'] = true;
                update_option( 'gml_languages', $languages );
                GML_Translation_Activity::record( 'language_paused', [ 'language' => $lang, 'actor' => get_current_user_id() ] );
                if ( ! GML_Translation_Queue_Scope::has_work_scope() ) GML_Queue_Processor::unschedule_cron();
                return true;
            }
        }
        return new WP_Error( 'invalid_language', 'Choose a configured language.' );
    }

    public static function refresh_cache( $confirmation = '' ) {
        if ( ! current_user_can( 'manage_options' ) ) return new WP_Error( 'forbidden', 'Unauthorized' );
        if ( ! is_string( $confirmation ) || ! hash_equals( 'REFRESH', trim( $confirmation ) ) ) return new WP_Error( 'confirmation_required', 'Type REFRESH to confirm page cache refresh. No changes were made.' );
        if ( ! GML_Page_Cache::force_invalidate() ) {
            return new WP_Error( 'cache_refresh_failed', 'The translated page-cache generation could not be updated. No cache refresh was confirmed.' );
        }
        return true;
    }

    public static function queue_status( $lang = '', $pending = null ) {
        global $wpdb;
        if ( $pending === null ) {
            $where = $lang === '' ? '' : $wpdb->prepare( ' AND target_lang = %s', $lang );
            $pending = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}gml_queue WHERE status IN ('pending','processing')$where" );
        }
        $lock = GML_Atomic_Option_Lock::get( GML_Queue_Processor::LOCK_OPTION );
        $last = (array) get_option( 'gml_translation_last_batch', [] );
        $next = wp_next_scheduled( GML_Queue_Processor::CRON_HOOK );
        $paused = (bool) get_option( 'gml_translation_paused', false );
        $normal = GML_Translation_Queue_Scope::normal_languages();
        $runnable = $lang === '' ? ! empty( $normal ) : in_array( $lang, $normal, true );
        if ( $lang === '' && ! $runnable ) {
            $sample = self::sample_status();
            $runnable = $sample['valid'] && ! $sample['paused'] && $sample['remaining'] > 0;
        }
        if ( ! $runnable ) $paused = true;
        $active = (int) ( $lock['expires'] ?? 0 ) > time() && ! empty( $lock['token'] )
            && ( $lang === '' || ( $last['language'] ?? '' ) === $lang )
            && ( $last['token'] ?? '' ) === ( $lock['token'] ?? '' );
        if ( ! GML_Translation_State::multilingual_enabled() || ! GML_Translation_State::ai_available() ) $state = 'unavailable';
        elseif ( GML_Queue_Processor::circuit_is_open() ) $state = 'safety_paused';
        elseif ( GML_Queue_Processor::backoff_is_active() ) $state = 'waiting';
        elseif ( $paused ) $state = $active ? 'pausing' : 'paused';
        elseif ( $active ) $state = 'processing';
        elseif ( ! $pending ) $state = 'idle';
        elseif ( ! $next ) $state = 'not_scheduled';
        elseif ( $next < time() - 120 ) $state = 'overdue';
        else $state = 'scheduled';
        $backoff = GML_Queue_Processor::get_backoff();
        $pause = (array) get_option( 'gml_translation_pause_reason', [] );
        $reason = get_option( 'gml_translation_paused', false ) ? ( $pause['code'] ?? 'legacy_pause' ) : ( $runnable ? '' : 'language_paused' );
        return [ 'state' => $state, 'reason' => $reason, 'paused_at' => (int) ( $pause['at'] ?? 0 ), 'last_activity' => (int) ( $last['finished'] ?? $last['started'] ?? 0 ), 'next_run' => $next ?: 0, 'retry_after' => (int) ( $backoff['until'] ?? 0 ) ];
    }
}
