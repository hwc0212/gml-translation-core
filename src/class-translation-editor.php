<?php
/**
 * GML Translation Editor — AJAX handlers for viewing/editing translations
 *
 * Provides a Weglot-like interface for managing translated content:
 * - Browse all translations per language
 * - Search translations
 * - Manually edit translations (saved as 'manual' status)
 * - Delete individual translations
 *
 * @package GML_Translation_Core
 * @since 2.7.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class GML_Translation_Editor_Core {

    const TEXT_DOMAIN = 'gml-translate';

    public function __construct() {
        add_action( 'wp_ajax_gml_get_translations',    [ $this, 'ajax_get_translations' ] );
        add_action( 'wp_ajax_gml_translation_impact', [ $this, 'ajax_translation_impact' ] );
        add_action( 'wp_ajax_gml_save_translation',    [ $this, 'ajax_save_translation' ] );
        add_action( 'wp_ajax_gml_delete_translation',  [ $this, 'ajax_delete_translation' ] );
        add_action( 'wp_ajax_gml_retry_failed',        [ $this, 'ajax_retry_failed' ] );
        add_action( 'wp_ajax_gml_crawl_action',        [ $this, 'ajax_crawl_action' ] );
        add_action( 'wp_ajax_gml_crawl_status',        [ $this, 'ajax_crawl_status' ] );
    }

    /**
     * Get paginated translations for a language.
     */
    public function ajax_get_translations() {
        check_ajax_referer( 'gml_editor_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( 'Unauthorized' );
        }

        global $wpdb;
        $table = $wpdb->prefix . 'gml_index';

        $lang   = sanitize_key( $_POST['lang'] ?? '' );
        $search = sanitize_text_field( $_POST['search'] ?? '' );
        $page   = max( 1, (int) ( $_POST['page'] ?? 1 ) );
        $per    = 20;
        $offset = ( $page - 1 ) * $per;
        $filter = sanitize_text_field( $_POST['filter'] ?? 'all' ); // all, auto, manual

        $where = $wpdb->prepare( "WHERE target_lang = %s AND status IN ('auto','manual')", $lang );

        if ( $filter === 'auto' ) {
            $where .= " AND status = 'auto'";
        } elseif ( $filter === 'manual' ) {
            $where .= " AND status = 'manual'";
        }

        if ( $search ) {
            $like   = '%' . $wpdb->esc_like( $search ) . '%';
            $where .= $wpdb->prepare( " AND (source_text LIKE %s OR translated_text LIKE %s)", $like, $like );
        }

        $total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $table $where" );
        $rows  = $wpdb->get_results(
            "SELECT *
             FROM $table $where
             ORDER BY updated_at DESC
             LIMIT $per OFFSET $offset"
        );

        foreach ((array)$rows as $row) $row->edit_snapshot=GML_Translation_Memory::edit_token((array)$row);
        wp_send_json_success( [
            'rows'       => $rows,
            'total'      => $total,
            'page'       => $page,
            'pages'      => ceil( $total / $per ),
            'per_page'   => $per,
        ] );
    }

    public function ajax_translation_impact() {
        check_ajax_referer( 'gml_editor_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'Unauthorized' );
        $snapshot = GML_Manual_Translation::editor_snapshot( (int) ( $_POST['id'] ?? 0 ) );
        if ( ! $snapshot ) wp_send_json_error( __( 'Impact could not be read completely (limit 1000 stored references). No changes were made.', static::TEXT_DOMAIN ) );
        wp_send_json_success( [
            'edit_snapshot' => GML_Translation_Memory::edit_token( $snapshot['tm'] ),
            'impact_snapshot' => GML_Manual_Translation::token( $snapshot ),
            'resources' => $snapshot['resources'], 'source_text' => $snapshot['tm']['source_text'],
            'target_lang' => $snapshot['tm']['target_lang'], 'context_type' => $snapshot['tm']['context_type'],
            'scope' => __( 'All listed current stored references share this translation. Stale inventories may not describe live pages. Future or undiscovered references are not known. Saving or deleting invalidates related readiness and resource cache outbox and rotates the internal page-cache namespace; configured adapters may purge current/historical URLs. No AI translation is requested.', static::TEXT_DOMAIN ),
        ] );
    }

    private function impact_guard( $id ) {
        $expected = sanitize_text_field( wp_unslash( $_POST['impact_snapshot'] ?? '' ) );
        if ( ( $_POST['shared_confirmation'] ?? '' ) !== '1' || ! preg_match( '/^[a-f0-9]{64}$/D', $expected ) ) wp_send_json_error( __( 'Review and confirm the shared translation impact before saving or deleting.', static::TEXT_DOMAIN ) );
        return GML_Manual_Translation::editor_guard( $id, $expected );
    }

    /**
     * Save a manual translation edit.
     */
    public function ajax_save_translation() {
        check_ajax_referer( 'gml_editor_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( 'Unauthorized' );
        }

        global $wpdb;
        $table = $wpdb->prefix . 'gml_index';

        $id         = (int) ( $_POST['id'] ?? 0 );
        $translated = sanitize_textarea_field( wp_unslash( $_POST['translated_text'] ?? '' ) );

        if ( ! $id || $translated === '' || strlen( $translated ) > 100000 ) {
            wp_send_json_error( 'Missing parameters' );
        }

        $row = $wpdb->get_row( $wpdb->prepare(
            "SELECT source_hash, source_lang, target_lang, translated_text FROM $table WHERE id = %d", $id
        ) );
        if ( ! $row ) {
            wp_send_json_error( __( 'Translation could not be found.', static::TEXT_DOMAIN ) );
        }
        // Translation rows are plain text inserted into existing DOM text
        // nodes/attributes. Markup belongs to the source template.
        $expected=sanitize_text_field(wp_unslash($_POST['edit_snapshot']??''));
        $guard = $this->impact_guard( $id );
        $saved = GML_Translation_Memory::update_reviewed( $id, $translated, $expected, false, $guard );
        if ( false === $saved ) {
            wp_send_json_error( __( 'Translation changed or could not be saved. Refresh and review the current text.', static::TEXT_DOMAIN ) );
        }

        // A generation bump also invalidates Redis-backed page transients.
        GML_Page_Cache::invalidate();
        GML_Queue_Processor::clear_readiness_cache();

        // Invalidate translation dictionary cache
        if ( $row ) {
            GML_Translator::invalidate_cache( $row->source_lang, $row->target_lang );
        }

        wp_send_json_success( [ 'message' => __( 'Translation saved.', static::TEXT_DOMAIN ), 'edit_snapshot'=>GML_Translation_Memory::edit_token(GML_Translation_Memory::edit_snapshot($id)) ] );
    }

    /**
     * Delete a single translation.
     */
    public function ajax_delete_translation() {
        check_ajax_referer( 'gml_editor_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( 'Unauthorized' );
        }

        global $wpdb;
        $id = (int) ( $_POST['id'] ?? 0 );
        $expected = sanitize_text_field( wp_unslash( $_POST['edit_snapshot'] ?? '' ) );
        if ( ! $id ) {
            wp_send_json_error( 'Missing ID' );
        }

        $table = $wpdb->prefix . 'gml_index';

        // Get lang info before deleting for cache invalidation
        $row = $wpdb->get_row( $wpdb->prepare(
            "SELECT source_hash, source_lang, target_lang FROM $table WHERE id = %d", $id
        ) );

        $guard = $this->impact_guard( $id );
        $deleted = $row && $expected !== '' ? GML_Translation_Memory::delete_by_id( $id, $expected, $guard ) : false;
        if ( false === $deleted ) {
            wp_send_json_error( __( 'The source or translation changed. Refresh and review it again.', static::TEXT_DOMAIN ) );
        }

        // Invalidate caches
        if ( $row ) {
            GML_Translator::invalidate_cache( $row->source_lang, $row->target_lang );
        }
        GML_Page_Cache::invalidate();
        GML_Queue_Processor::clear_readiness_cache();

        wp_send_json_success();
    }

    /**
     * Retry a bounded sample for one explicitly selected language.
     */
    public function ajax_retry_failed() {
        check_ajax_referer( 'gml_editor_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( 'Unauthorized' );
        }
        if ( ! $this->ai_translation_available() ) {
            wp_send_json_error( __( 'Multilingual AI Translation is disabled or the selected AI API key is missing.', static::TEXT_DOMAIN ) );
        }
        if ( GML_Queue_Processor::circuit_is_open() ) {
            wp_send_json_error( __( 'Translation is safety-paused. Test the saved AI connection successfully before retrying a sample.', static::TEXT_DOMAIN ) );
        }

        $lang = sanitize_key( $_POST['lang'] ?? '' );
        if ( $lang === '' ) {
            wp_send_json_error( __( 'Choose one language. Retrying every failed translation at once is disabled for quota safety.', static::TEXT_DOMAIN ) );
        }

        $count = GML_Queue_Processor::retry_failed( $lang, GML_Queue_Processor::RETRY_LIMIT, $sample_snapshot );
        if ( $count < 1 ) {
            wp_send_json_error( __( 'No failed items were queued. Another retry sample may still be running.', static::TEXT_DOMAIN ) );
        }

        // Scheduling must succeed before resuming this explicitly approved sample.
        $resumed = GML_Translation_Controls::resume_sample( $sample_snapshot );
        if ( is_wp_error( $resumed ) ) {
            wp_send_json_error( __( $resumed->get_error_message(), static::TEXT_DOMAIN ) );
        }

        wp_send_json_success( [
            'message' => sprintf( __( '%d failed items queued as a limited test sample.', static::TEXT_DOMAIN ), $count ),
            'count'   => $count,
        ] );
    }

    /**
     * Start/stop content crawl.
     */
    public function ajax_crawl_action() {
        check_ajax_referer( 'gml_editor_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( 'Unauthorized' );
        }

        $action = sanitize_text_field( $_POST['crawl_action'] ?? '' );

        if ( $action === 'start' ) {
            if ( ! $this->ai_translation_available() ) {
                wp_send_json_error( __( 'Multilingual AI Translation is disabled or the selected AI API key is missing.', static::TEXT_DOMAIN ) );
            }

            if ( GML_Queue_Processor::circuit_is_open() || GML_Queue_Processor::maybe_open_for_existing_failures() ) {
                wp_send_json_error( __( 'Translation is safety-paused. Test the saved AI connection and retry one limited language sample first.', static::TEXT_DOMAIN ) );
            }
            $started = GML_Content_Crawler::start_crawl();
            if ( is_wp_error( $started ) ) {
                wp_send_json_error( $started->get_error_message() );
            }
            if ( ! $started ) {
                wp_send_json_error( __( 'WordPress could not schedule the content crawl. The translation queue remains unchanged.', static::TEXT_DOMAIN ) );
            }

            wp_send_json_success( [ 'message' => __( 'Content scan scheduled. Translation settings were kept.', static::TEXT_DOMAIN ) ] );
        } elseif ( $action === 'stop' ) {
            GML_Content_Crawler::stop_crawl();
            wp_send_json_success( [ 'message' => __( 'Content crawl stopped.', static::TEXT_DOMAIN ) ] );
        }

        wp_send_json_error( 'Invalid action' );
    }

    /**
     * Get crawl status.
     */
    public function ajax_crawl_status() {
        check_ajax_referer( 'gml_editor_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( 'Unauthorized' );
        }

        $status = GML_Content_Crawler::get_status();
        $status['queue'] = GML_Translation_Controls::queue_status();
        $last = $status['queue']['last_activity'];
        $status['queue']['last_activity_label'] = $last ? wp_date( 'Y-m-d H:i:s', $last ) : __( 'Not recorded yet', static::TEXT_DOMAIN );
        wp_send_json_success( $status );
    }

    protected function ai_translation_available() {
        return class_exists( 'GML_Translation_State' )
            && GML_Translation_State::multilingual_enabled()
            && GML_Translation_State::ai_available();
    }
}
