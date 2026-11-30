<?php
/**
 * GML Installer — Database setup and default options
 *
 * @package GML_Translation_Core
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class GML_Installer {

    const DB_VERSION = '3.7.0';
    const ERROR_OPTION = 'gml_translation_db_error';

    public static function register_hooks() {
        add_action( 'admin_init', [ __CLASS__, 'maybe_upgrade' ] );
        add_action( 'admin_notices', [ __CLASS__, 'upgrade_notice' ] );
    }

    public static function maybe_upgrade() {
        if ( ! is_admin() || wp_doing_ajax() || wp_doing_cron() || ! current_user_can( 'manage_options' ) ) {
            return false;
        }
        if ( ! version_compare( get_option( 'gml_db_version', '0' ), self::DB_VERSION, '<' ) ) {
            return true;
        }
        $error = (array) get_option( self::ERROR_OPTION, [] );
        if ( (int) ( $error['retry_after'] ?? 0 ) > time() ) {
            return false;
        }
        return self::activate();
    }

    public static function upgrade_notice() {
        if ( ! current_user_can( 'manage_options' ) || ! get_option( self::ERROR_OPTION ) ) return;
        echo '<div class="notice notice-error"><p>' . esc_html__( 'GML translation database setup did not complete. Existing translation data has been kept. Check database availability before retrying from the admin area.', 'gml-translate' ) . '</p></div>';
    }

    public static function lock_name() {
        global $wpdb;
        return 'gml-install-' . md5( DB_NAME . ':' . $wpdb->prefix );
    }

    // ── Lifecycle ─────────────────────────────────────────────────────────────

    public static function activate() {
        global $wpdb;
        $lock = self::lock_name();
        if ( (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) !== 1 ) {
            return new WP_Error( 'gml_install_busy', 'Translation database setup is already running or unavailable.' );
        }
        $old_timeout = null;
        $previous_version = get_option( 'gml_db_version', '0' );
        try {
            $old_timeout = (int) $wpdb->get_var( 'SELECT @@SESSION.lock_wait_timeout' );
            self::execute( 'SET SESSION lock_wait_timeout = 2' );
            self::create_tables();
            self::ensure_phase2c1_columns();
            self::ensure_column( $wpdb->prefix . 'gml_resource_manifests', 'redirect_destination', 'TEXT NULL' );
            self::ensure_column( $wpdb->prefix . 'gml_resource_manifests', 'redirect_chain', 'TEXT NULL' );
            self::ensure_resource_readiness_index();
            self::ensure_resource_manifest_url_index();
            self::ensure_column( $wpdb->prefix . 'gml_resource_strings', 'source_text', 'MEDIUMTEXT NULL' );
            self::set_default_options();
            self::disable_large_option_autoload();
            self::create_cache_directory();
            self::maybe_import_weglot_config();
            update_option( 'gml_db_version', self::DB_VERSION, false );
            if ( get_option( 'gml_db_version' ) !== self::DB_VERSION ) {
                throw new RuntimeException( 'version_write_failed' );
            }
            // Nullable source metadata alone must not rebuild every resource.
            if ( version_compare( $previous_version, '3.6.0', '<' ) && class_exists( 'GML_Resource_Readiness' ) ) GML_Resource_Readiness::schedule_rebuild();
            delete_option( self::ERROR_OPTION );
            return true;
        } catch ( Throwable $error ) {
            update_option( self::ERROR_OPTION, [ 'retry_after' => time() + 60 ], false );
            return new WP_Error( 'gml_install_failed', 'Translation database setup failed. Existing data has been kept.' );
        } finally {
            if ( $old_timeout !== null ) {
                $wpdb->query( 'SET SESSION lock_wait_timeout = ' . max( 1, $old_timeout ) );
            }
            $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
        }
    }

    private static function execute( $sql ) {
        global $wpdb;
        if ( $wpdb->query( $sql ) === false ) throw new RuntimeException( 'database_setup_failed' );
    }

    private static function create_if_missing( $table, $sql ) {
        global $wpdb;
        $exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
        if ( $wpdb->last_error !== '' ) throw new RuntimeException( 'table_check_failed' );
        // Legacy translation schemas are never altered or deduplicated here.
        if ( $exists !== $table ) self::execute( $sql );
    }

    public static function deactivate() {
        wp_clear_scheduled_hook('gml_resource_cache_consume');
        wp_clear_scheduled_hook('gml_resource_cache_continue');
        wp_clear_scheduled_hook('gml_page_demand_cleanup');
        wp_clear_scheduled_hook( 'gml_process_queue' );
        wp_clear_scheduled_hook( 'gml_crawl_content' );
        wp_clear_scheduled_hook( 'gml_resource_manifest_backfill' );
        wp_clear_scheduled_hook( 'gml_resource_manifest_dirty' );
        wp_clear_scheduled_hook( 'gml_resource_readiness_reverse' );
        foreach ( [ [], [ 'recovery' ], [ 'drain' ], [ 'inventory' ] ] as $args ) {
            wp_clear_scheduled_hook( 'gml_resource_readiness_rebuild', $args );
        }
        // NOTE: We intentionally keep gml_crawl_running and gml_crawl_total
        // in the database. WordPress calls deactivate → activate during plugin
        // updates, and clearing these options would silently abort an in-progress
        // crawl. The Content Crawler's maybe_resume_crawl() will re-schedule
        // the cron event on the next page load after reactivation.
        flush_rewrite_rules();
    }

    // ── Tables ────────────────────────────────────────────────────────────────

    private static function create_tables() {
        global $wpdb;
        $cc = $wpdb->get_charset_collate();
        $resolutions = $wpdb->prefix . 'gml_item_resolutions';
        self::create_if_missing($resolutions,"CREATE TABLE IF NOT EXISTS $resolutions (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            active_slot CHAR(64) DEFAULT NULL,
            resource_id BIGINT UNSIGNED NOT NULL,
            source_hash CHAR(32) NOT NULL,
            source_digest CHAR(64) NOT NULL,
            source_bytes INT UNSIGNED NOT NULL,
            source_lang VARCHAR(10) NOT NULL,
            target_lang VARCHAR(10) NOT NULL,
            context_type VARCHAR(20) NOT NULL,
            manifest_generation BIGINT UNSIGNED NOT NULL,
            manifest_fingerprint CHAR(64) NOT NULL,
            global_generation BIGINT UNSIGNED NOT NULL,
            critical_confirmed TINYINT(1) NOT NULL DEFAULT 0,
            actor BIGINT UNSIGNED NOT NULL,
            created_at DATETIME NOT NULL,
            revoked_at DATETIME DEFAULT NULL,
            revoked_by BIGINT UNSIGNED DEFAULT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY active_slot (active_slot),
            KEY resource_language (resource_id,target_lang,manifest_generation,source_hash)
        ) ENGINE=InnoDB $cc;");
        $demand = $wpdb->prefix . 'gml_page_demand';
        self::create_if_missing( $demand, "CREATE TABLE IF NOT EXISTS $demand (
            resource_id BIGINT UNSIGNED NOT NULL,
            language VARCHAR(10) NOT NULL,
            day DATE NOT NULL,
            views INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (resource_id,language,day),
            KEY day (day)
        ) ENGINE=InnoDB $cc;" );

        // Translation memory — global hash index
        $t = $wpdb->prefix . 'gml_index';
        self::create_if_missing( $t, "CREATE TABLE IF NOT EXISTS $t (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            source_hash CHAR(32) NOT NULL,
            source_text TEXT NOT NULL,
            source_lang VARCHAR(10) NOT NULL,
            target_lang VARCHAR(10) NOT NULL,
            translated_text TEXT NOT NULL,
            context_type VARCHAR(20) DEFAULT 'text',
            status ENUM('auto','manual','pending') DEFAULT 'auto',
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY hash_lang (source_hash, source_lang, target_lang),
            KEY idx_status (status),
            KEY idx_context (context_type)
        ) ENGINE=InnoDB $cc;" );

        // Resource snapshots are additive. Translation Memory remains global;
        // these tables only map its source hashes to exact page resources.
        $t = $wpdb->prefix . 'gml_resource_manifests';
        self::create_if_missing( $t, "CREATE TABLE IF NOT EXISTS $t (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            resource_key VARCHAR(191) NOT NULL,
            resource_type VARCHAR(20) NOT NULL,
            object_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            taxonomy VARCHAR(64) NOT NULL DEFAULT '',
            variant VARCHAR(64) NOT NULL DEFAULT '',
            source_url_hash CHAR(64) NOT NULL DEFAULT '',
            source_revision VARCHAR(191) NOT NULL DEFAULT '',
            manifest_generation BIGINT UNSIGNED NOT NULL DEFAULT 0,
            manifest_fingerprint CHAR(64) NOT NULL DEFAULT '',
            global_generation BIGINT UNSIGNED NOT NULL DEFAULT 1,
            required_count INT UNSIGNED NOT NULL DEFAULT 0,
            critical_count INT UNSIGNED NOT NULL DEFAULT 0,
            discovery_state VARCHAR(32) NOT NULL DEFAULT 'unknown',
            redirect_destination TEXT NULL,
            redirect_chain TEXT NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            discovered_at DATETIME NULL,
            PRIMARY KEY (id),
            UNIQUE KEY resource_key (resource_key),
            KEY object_lookup (resource_type, object_id),
            KEY source_url_hash (source_url_hash),
            KEY discovery_state (discovery_state),
            KEY global_generation (global_generation)
        ) ENGINE=InnoDB $cc;" );

        $t = $wpdb->prefix . 'gml_resource_strings';
        self::create_if_missing( $t, "CREATE TABLE IF NOT EXISTS $t (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            resource_id BIGINT UNSIGNED NOT NULL,
            manifest_generation BIGINT UNSIGNED NOT NULL,
            source_hash CHAR(32) NOT NULL,
            source_text MEDIUMTEXT NULL,
            context_type VARCHAR(20) NOT NULL DEFAULT 'text',
            context_key VARCHAR(191) NOT NULL DEFAULT '',
            critical TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY resource_hash (resource_id, manifest_generation, source_hash),
            KEY source_hash (source_hash),
            KEY resource_generation (resource_id, manifest_generation)
        ) ENGINE=InnoDB $cc;" );

        $t = $wpdb->prefix . 'gml_resource_readiness';
        self::create_if_missing( $t, "CREATE TABLE IF NOT EXISTS $t (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            resource_id BIGINT UNSIGNED NOT NULL,
            target_lang VARCHAR(10) NOT NULL,
            manifest_generation BIGINT UNSIGNED NOT NULL,
            global_generation BIGINT UNSIGNED NOT NULL,
            required_count INT UNSIGNED NOT NULL DEFAULT 0,
            translated_count INT UNSIGNED NOT NULL DEFAULT 0,
            critical_missing_count INT UNSIGNED NOT NULL DEFAULT 0,
            translation_fingerprint CHAR(64) NOT NULL DEFAULT '',
            status VARCHAR(24) NOT NULL DEFAULT 'unknown',
            calculated_at DATETIME NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY resource_language (resource_id, target_lang),
            KEY language_status (target_lang, status),
            KEY status_id (status, id),
            KEY resource_generation (resource_id, manifest_generation, global_generation)
        ) ENGINE=InnoDB $cc;" );

        // Human review is deliberately separate from machine readiness. The
        // current row is cheap to read; the append-only audit table preserves
        // every explicit decision without copying source or translated text.
        $t = $wpdb->prefix . 'gml_resource_translation_versions';
        self::create_if_missing( $t, "CREATE TABLE IF NOT EXISTS $t (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            resource_id BIGINT UNSIGNED NOT NULL,
            target_lang VARCHAR(10) NOT NULL,
            generation BIGINT UNSIGNED NOT NULL DEFAULT 1,
            updated_at DATETIME NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY resource_language (resource_id, target_lang),
            KEY language_generation (target_lang, generation)
        ) ENGINE=InnoDB $cc;" );

        $t = $wpdb->prefix . 'gml_resource_reviews';
        self::create_if_missing( $t, "CREATE TABLE IF NOT EXISTS $t (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            resource_id BIGINT UNSIGNED NOT NULL,
            target_lang VARCHAR(10) NOT NULL,
            decision VARCHAR(16) NOT NULL,
            manifest_generation BIGINT UNSIGNED NOT NULL,
            manifest_fingerprint CHAR(64) NOT NULL,
            global_generation BIGINT UNSIGNED NOT NULL,
            translation_generation BIGINT UNSIGNED NOT NULL,
            translation_fingerprint CHAR(64) NOT NULL DEFAULT '',
            review_revision BIGINT UNSIGNED NOT NULL DEFAULT 1,
            reviewer_user_id BIGINT UNSIGNED NOT NULL,
            review_note TEXT NOT NULL,
            reviewed_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY resource_language (resource_id, target_lang),
            KEY decision_language (decision, target_lang),
            KEY reviewer_user (reviewer_user_id)
        ) ENGINE=InnoDB $cc;" );

        $t = $wpdb->prefix . 'gml_resource_review_audit';
        self::create_if_missing( $t, "CREATE TABLE IF NOT EXISTS $t (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            resource_id BIGINT UNSIGNED NOT NULL,
            resource_key VARCHAR(191) NOT NULL,
            target_lang VARCHAR(10) NOT NULL,
            decision VARCHAR(16) NOT NULL,
            manifest_generation BIGINT UNSIGNED NOT NULL,
            manifest_fingerprint CHAR(64) NOT NULL,
            global_generation BIGINT UNSIGNED NOT NULL,
            translation_generation BIGINT UNSIGNED NOT NULL,
            translation_fingerprint CHAR(64) NOT NULL DEFAULT '',
            review_revision BIGINT UNSIGNED NOT NULL DEFAULT 1,
            machine_status VARCHAR(24) NOT NULL,
            actor_user_id BIGINT UNSIGNED NOT NULL,
            review_note TEXT NOT NULL,
            created_at DATETIME NOT NULL,
            PRIMARY KEY (id),
            KEY resource_language_id (resource_id, target_lang, id),
            KEY resource_key_id (resource_key, id),
            KEY actor_created (actor_user_id, created_at)
        ) ENGINE=InnoDB $cc;" );

        // Async translation queue
        $t = $wpdb->prefix . 'gml_queue';
        self::create_if_missing( $t, "CREATE TABLE IF NOT EXISTS $t (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            source_hash CHAR(32) NOT NULL,
            source_text TEXT NOT NULL,
            source_lang VARCHAR(10) NOT NULL,
            target_lang VARCHAR(10) NOT NULL,
            context_type VARCHAR(20) DEFAULT 'text',
            priority INT DEFAULT 5,
            status ENUM('pending','processing','completed','failed') DEFAULT 'pending',
            attempts INT DEFAULT 0,
            error_message TEXT,
            created_at DATETIME NOT NULL,
            processed_at DATETIME,
            PRIMARY KEY  (id),
            UNIQUE KEY queue_hash_lang (source_hash, source_lang, target_lang),
            KEY idx_status_priority (status, priority),
            KEY idx_hash (source_hash)
        ) ENGINE=InnoDB $cc;" );

    }

    /** Additive Phase 2C.1 columns; existing engines are inspected, never converted. */
    private static function ensure_phase2c1_columns() {
        global $wpdb;
        $readiness = $wpdb->prefix . 'gml_resource_readiness';
        $reviews = $wpdb->prefix . 'gml_resource_reviews';
        $audit = $wpdb->prefix . 'gml_resource_review_audit';
        $fingerprint_added = self::ensure_column( $readiness, 'translation_fingerprint', "CHAR(64) NOT NULL DEFAULT '' AFTER critical_missing_count" );
        self::ensure_column( $reviews, 'translation_fingerprint', "CHAR(64) NOT NULL DEFAULT '' AFTER translation_generation" );
        self::ensure_column( $reviews, 'review_revision', 'BIGINT UNSIGNED NOT NULL DEFAULT 1 AFTER translation_fingerprint' );
        self::ensure_column( $audit, 'translation_fingerprint', "CHAR(64) NOT NULL DEFAULT '' AFTER translation_generation" );
        self::ensure_column( $audit, 'review_revision', 'BIGINT UNSIGNED NOT NULL DEFAULT 1 AFTER translation_fingerprint' );
        if ( $fingerprint_added ) {
            self::execute( "UPDATE $readiness SET status='stale',translation_fingerprint=''" );
        }
    }

    private static function ensure_column( $table, $column, $definition ) {
        global $wpdb;
        $exists = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM $table LIKE %s", $column ) );
        if ( $wpdb->last_error !== '' ) throw new RuntimeException( 'column_check_failed' );
        if ( $exists !== null ) return false;
        self::execute( "ALTER TABLE $table ADD COLUMN $column $definition" );
        return true;
    }

    /** Add only the worker index introduced after the Phase 2B tables. */
    private static function ensure_resource_readiness_index() {
        global $wpdb;
        $table = $wpdb->prefix . 'gml_resource_readiness';
        $exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
        if ( $wpdb->last_error !== '' ) throw new RuntimeException( 'readiness_table_check_failed' );
        if ( $exists !== $table ) return;
        $index = $wpdb->get_var( "SHOW INDEX FROM $table WHERE Key_name='status_id'", 2 );
        if ( $wpdb->last_error !== '' ) throw new RuntimeException( 'readiness_index_check_failed' );
        if ( $index === null ) self::execute( "ALTER TABLE $table ADD KEY status_id (status, id)" );
    }

    /** Add the lookup used to map sitemap URLs back to resource manifests. */
    private static function ensure_resource_manifest_url_index() {
        global $wpdb;
        $table = $wpdb->prefix . 'gml_resource_manifests';
        $exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
        if ( $wpdb->last_error !== '' ) throw new RuntimeException( 'manifest_table_check_failed' );
        if ( $exists !== $table ) return;
        $index = $wpdb->get_var( "SHOW INDEX FROM $table WHERE Key_name='source_url_hash'", 2 );
        if ( $wpdb->last_error !== '' ) throw new RuntimeException( 'manifest_url_index_check_failed' );
        if ( $index === null ) self::execute( "ALTER TABLE $table ADD KEY source_url_hash (source_url_hash)" );
    }

    // ── Default options ───────────────────────────────────────────────────────

    private static function set_default_options() {
        // Auto-detect source language from WordPress locale
        $wp_locale   = get_locale();
        $source_lang = substr( $wp_locale, 0, 2 ) ?: 'en';

        $legacy_enabled = (bool) get_option( 'gml_translation_enabled', false );
        $defaults = [
            'gml_source_lang'        => $source_lang,
            'gml_languages'          => [],
            'gml_url_structure'      => 'subdirectory',
            'gml_tone'               => 'professional and friendly',
            'gml_protected_terms'    => [ 'GML', 'WordPress', 'WooCommerce', 'Gemini' ],
            'gml_exclude_selectors'  => [ '.notranslate', '[translate="no"]' ],
            'gml_switcher_is_dropdown' => true,
            'gml_switcher_show_flags'  => true,
            'gml_switcher_flag_type'   => 'rectangle',
            'gml_switcher_show_names'  => true,
            'gml_switcher_use_fullname' => true,
            'gml_switcher_appearance'  => 'inherit',
            'gml_switcher_panel_alignment' => 'auto',
            'gml_switcher_position'    => 'none',
            'gml_translation_enabled'  => false,
            'gml_multilingual_enabled' => $legacy_enabled,
            'gml_ai_translation_enabled' => $legacy_enabled,
            'gml_translation_paused'   => false,
            'gml_auto_detect_language' => false,
            'gml_exclusion_rules'      => [],
            'gml_glossary_rules'       => [],
        ];

        $non_autoload = [
            'gml_protected_terms',
            'gml_exclude_selectors',
            'gml_exclusion_rules',
            'gml_glossary_rules',
            'gml_resource_manifest_global_generation',
            'gml_resource_backfill_state',
            'gml_resource_manifest_dirty',
            'gml_resource_manifest_last_failure',
            'gml_inventory_recovery_cursor',
            'gml_resource_readiness_reverse_state',
        ];
        $defaults['gml_resource_manifest_global_generation'] = 1;
        $defaults['gml_resource_backfill_state'] = [
            'status' => 'pending', 'phase' => 'roles', 'cursor' => 0, 'updated_at' => time(),
        ];
        foreach ( $defaults as $key => $value ) {
            if ( false === get_option( $key ) ) {
                add_option( $key, $value, '', ! in_array( $key, $non_autoload, true ) );
            }
        }
    }

    /** Keep potentially large rule arrays out of every WordPress request. */
    private static function disable_large_option_autoload() {
        global $wpdb;

        $options = [
            'gml_protected_terms',
            'gml_exclude_selectors',
            'gml_exclusion_rules',
            'gml_glossary_rules',
            'gml_resource_manifest_global_generation',
            'gml_resource_backfill_state',
            'gml_resource_manifest_dirty',
            'gml_resource_manifest_last_failure',
            'gml_inventory_recovery_cursor',
            'gml_resource_readiness_reverse_state',
        ];
        if ( function_exists( 'wp_set_option_autoload_values' ) ) {
            wp_set_option_autoload_values( array_fill_keys( $options, false ) );
            return;
        }

        // WordPress 6.0-6.5 does not expose the bulk autoload API. The option
        // names are fixed constants, values are untouched, and caches are
        // invalidated after the one-time versioned migration.
        $placeholders = implode( ', ', array_fill( 0, count( $options ), '%s' ) );
        $sql = $wpdb->prepare(
            "UPDATE {$wpdb->options} SET autoload = 'no' WHERE option_name IN ({$placeholders})",
            $options
        );
        self::execute( $sql );
        wp_cache_delete( 'alloptions', 'options' );
        foreach ( $options as $option ) {
            wp_cache_delete( $option, 'options' );
        }
    }

    // ── Cache directory ───────────────────────────────────────────────────────

    private static function create_cache_directory() {
        $upload_dir = wp_upload_dir();
        $cache_dir  = $upload_dir['basedir'] . '/gml-cache';

        if ( ! file_exists( $cache_dir ) ) {
            wp_mkdir_p( $cache_dir );
            file_put_contents( $cache_dir . '/.htaccess', 'Deny from all' );
            file_put_contents( $cache_dir . '/index.php', '<?php // Silence is golden' );
        }
    }

    // ── Weglot config import ──────────────────────────────────────────────────

    /**
     * Auto-import language configuration from Weglot if present.
     * Only imports when GML has no destination languages configured yet.
     */
    private static function maybe_import_weglot_config() {
        // Skip if GML already has languages configured
        $existing = get_option( 'gml_languages', [] );
        if ( ! empty( $existing ) ) {
            return;
        }

        $weglot_config = self::get_weglot_config();
        if ( ! $weglot_config ) {
            return;
        }

        $source_lang  = $weglot_config['source'];
        $dest_langs   = $weglot_config['destinations'];

        if ( empty( $dest_langs ) ) {
            return;
        }

        // Import source language
        update_option( 'gml_source_lang', $source_lang );

        // Build GML language entries from available languages list
        $available = self::get_available_languages_static();
        $languages = [];

        foreach ( $dest_langs as $code ) {
            if ( $code === $source_lang ) {
                continue;
            }
            $info = $available[ $code ] ?? null;
            if ( ! $info ) {
                continue;
            }
            $languages[] = [
                'code'        => $code,
                'name'        => $info['name'],
                'native_name' => $info['native'],
                'flag'        => $info['flag'],
                'country'     => $info['country'],
                'url_prefix'  => '/' . $code . '/',
                'site_mode'   => 'local',
                'enabled'     => true,
            ];
        }

        if ( ! empty( $languages ) ) {
            update_option( 'gml_languages', $languages );
            // Store notice flag for admin display
            update_option( 'gml_weglot_imported', count( $languages ) );
        }
    }

    /**
     * Extract Weglot's language configuration from wp_options.
     *
     * Weglot stores settings in multiple places:
     * 1. API/CDN cache: transient 'weglot_cache_cdn' (has language_from + languages)
     * 2. Local DB: option 'weglot-translate-v3' (may have partial data)
     * 3. Legacy v2: option 'weglot-translate' (has api_key + languages)
     *
     * @return array|false  ['source' => 'en', 'destinations' => ['ru','de',...]] or false
     */
    private static function get_weglot_config() {
        $source = null;
        $destinations = [];

        // Strategy 1: CDN cache transient (most complete, has API data)
        $cdn_cache = get_transient( 'weglot_cache_cdn' );
        if ( is_array( $cdn_cache ) ) {
            if ( ! empty( $cdn_cache['language_from'] ) ) {
                $source = $cdn_cache['language_from'];
            }
            if ( ! empty( $cdn_cache['languages'] ) && is_array( $cdn_cache['languages'] ) ) {
                foreach ( $cdn_cache['languages'] as $lang ) {
                    if ( ! empty( $lang['language_to'] ) && ( ! isset( $lang['enabled'] ) || $lang['enabled'] ) ) {
                        $destinations[] = $lang['language_to'];
                    }
                }
            }
            // CDN cache may also have destination_language (after Morphism mapping)
            if ( empty( $destinations ) && ! empty( $cdn_cache['destination_language'] ) && is_array( $cdn_cache['destination_language'] ) ) {
                foreach ( $cdn_cache['destination_language'] as $lang ) {
                    if ( ! empty( $lang['language_to'] ) ) {
                        $destinations[] = $lang['language_to'];
                    }
                }
            }
        }

        // Strategy 2: Local DB v3 option
        if ( empty( $destinations ) ) {
            $v3 = get_option( 'weglot-translate-v3', [] );
            if ( is_array( $v3 ) ) {
                if ( ! empty( $v3['language_from'] ) && ! $source ) {
                    $source = $v3['language_from'];
                }
                if ( ! empty( $v3['languages'] ) && is_array( $v3['languages'] ) ) {
                    foreach ( $v3['languages'] as $lang ) {
                        if ( ! empty( $lang['language_to'] ) && ( ! isset( $lang['enabled'] ) || $lang['enabled'] ) ) {
                            $destinations[] = $lang['language_to'];
                        }
                    }
                }
            }
        }

        // Strategy 3: Legacy v2 option
        if ( empty( $destinations ) ) {
            $v2 = get_option( 'weglot-translate', [] );
            if ( is_array( $v2 ) ) {
                if ( ! empty( $v2['language_from'] ) && ! $source ) {
                    $source = $v2['language_from'];
                }
                if ( ! empty( $v2['languages'] ) && is_array( $v2['languages'] ) ) {
                    foreach ( $v2['languages'] as $lang ) {
                        if ( is_array( $lang ) && ! empty( $lang['language_to'] ) ) {
                            if ( ! isset( $lang['enabled'] ) || $lang['enabled'] ) {
                                $destinations[] = $lang['language_to'];
                            }
                        } elseif ( is_string( $lang ) ) {
                            // v2 might store as simple array of codes
                            $destinations[] = $lang;
                        }
                    }
                }
            }
        }

        if ( empty( $destinations ) ) {
            return false;
        }

        // Default source to 'en' if not found (Weglot's default)
        if ( ! $source ) {
            $source = 'en';
        }

        return [
            'source'       => $source,
            'destinations' => array_unique( $destinations ),
        ];
    }

    /**
     * Static version of available languages for use during activation.
     * Mirrors GML_Admin_Settings::get_available_languages().
     */
    private static function get_available_languages_static() {
        return [
            'en' => ['name'=>'English',      'native'=>'English',         'flag'=>'🇺🇸','country'=>'us'],
            'zh' => ['name'=>'Chinese',      'native'=>'中文',             'flag'=>'🇨🇳','country'=>'cn'],
            'es' => ['name'=>'Spanish',      'native'=>'Español',         'flag'=>'🇪🇸','country'=>'es'],
            'fr' => ['name'=>'French',       'native'=>'Français',        'flag'=>'🇫🇷','country'=>'fr'],
            'de' => ['name'=>'German',       'native'=>'Deutsch',         'flag'=>'🇩🇪','country'=>'de'],
            'ja' => ['name'=>'Japanese',     'native'=>'日本語',           'flag'=>'🇯🇵','country'=>'jp'],
            'ko' => ['name'=>'Korean',       'native'=>'한국어',           'flag'=>'🇰🇷','country'=>'kr'],
            'pt' => ['name'=>'Portuguese',   'native'=>'Português',       'flag'=>'🇵🇹','country'=>'pt'],
            'ru' => ['name'=>'Russian',      'native'=>'Русский',         'flag'=>'🇷🇺','country'=>'ru'],
            'ar' => ['name'=>'Arabic',       'native'=>'العربية',         'flag'=>'🇸🇦','country'=>'sa'],
            'hi' => ['name'=>'Hindi',        'native'=>'हिन्दी',           'flag'=>'🇮🇳','country'=>'in'],
            'it' => ['name'=>'Italian',      'native'=>'Italiano',        'flag'=>'🇮🇹','country'=>'it'],
            'nl' => ['name'=>'Dutch',        'native'=>'Nederlands',      'flag'=>'🇳🇱','country'=>'nl'],
            'pl' => ['name'=>'Polish',       'native'=>'Polski',          'flag'=>'🇵🇱','country'=>'pl'],
            'tr' => ['name'=>'Turkish',      'native'=>'Türkçe',          'flag'=>'🇹🇷','country'=>'tr'],
            'vi' => ['name'=>'Vietnamese',   'native'=>'Tiếng Việt',      'flag'=>'🇻🇳','country'=>'vn'],
            'th' => ['name'=>'Thai',         'native'=>'ไทย',             'flag'=>'🇹🇭','country'=>'th'],
            'id' => ['name'=>'Indonesian',   'native'=>'Bahasa Indonesia','flag'=>'🇮🇩','country'=>'id'],
            'ms' => ['name'=>'Malay',        'native'=>'Bahasa Melayu',   'flag'=>'🇲🇾','country'=>'my'],
            'tl' => ['name'=>'Filipino',     'native'=>'Filipino',        'flag'=>'🇵🇭','country'=>'ph'],
            'sv' => ['name'=>'Swedish',      'native'=>'Svenska',         'flag'=>'🇸🇪','country'=>'se'],
            'da' => ['name'=>'Danish',       'native'=>'Dansk',           'flag'=>'🇩🇰','country'=>'dk'],
            'nb' => ['name'=>'Norwegian',    'native'=>'Norsk',           'flag'=>'🇳🇴','country'=>'no'],
            'fi' => ['name'=>'Finnish',      'native'=>'Suomi',           'flag'=>'🇫🇮','country'=>'fi'],
            'cs' => ['name'=>'Czech',        'native'=>'Čeština',         'flag'=>'🇨🇿','country'=>'cz'],
            'sk' => ['name'=>'Slovak',       'native'=>'Slovenčina',      'flag'=>'🇸🇰','country'=>'sk'],
            'hu' => ['name'=>'Hungarian',    'native'=>'Magyar',          'flag'=>'🇭🇺','country'=>'hu'],
            'ro' => ['name'=>'Romanian',     'native'=>'Română',          'flag'=>'🇷🇴','country'=>'ro'],
            'bg' => ['name'=>'Bulgarian',    'native'=>'Български',       'flag'=>'🇧🇬','country'=>'bg'],
            'hr' => ['name'=>'Croatian',     'native'=>'Hrvatski',        'flag'=>'🇭🇷','country'=>'hr'],
            'sr' => ['name'=>'Serbian',      'native'=>'Српски',          'flag'=>'🇷🇸','country'=>'rs'],
            'sl' => ['name'=>'Slovenian',    'native'=>'Slovenščina',     'flag'=>'🇸🇮','country'=>'si'],
            'uk' => ['name'=>'Ukrainian',    'native'=>'Українська',      'flag'=>'🇺🇦','country'=>'ua'],
            'el' => ['name'=>'Greek',        'native'=>'Ελληνικά',        'flag'=>'🇬🇷','country'=>'gr'],
            'he' => ['name'=>'Hebrew',       'native'=>'עברית',           'flag'=>'🇮🇱','country'=>'il'],
            'lt' => ['name'=>'Lithuanian',   'native'=>'Lietuvių',        'flag'=>'🇱🇹','country'=>'lt'],
            'lv' => ['name'=>'Latvian',      'native'=>'Latviešu',        'flag'=>'🇱🇻','country'=>'lv'],
            'et' => ['name'=>'Estonian',      'native'=>'Eesti',           'flag'=>'🇪🇪','country'=>'ee'],
            'ca' => ['name'=>'Catalan',      'native'=>'Català',          'flag'=>'🇪🇸','country'=>'es'],
            'fa' => ['name'=>'Persian',      'native'=>'فارسی',           'flag'=>'🇮🇷','country'=>'ir'],
            'ur' => ['name'=>'Urdu',         'native'=>'اردو',            'flag'=>'🇵🇰','country'=>'pk'],
            'bn' => ['name'=>'Bengali',      'native'=>'বাংলা',            'flag'=>'🇧🇩','country'=>'bd'],
            'ta' => ['name'=>'Tamil',        'native'=>'தமிழ்',            'flag'=>'🇮🇳','country'=>'in'],
            'te' => ['name'=>'Telugu',       'native'=>'తెలుగు',           'flag'=>'🇮🇳','country'=>'in'],
            'sw' => ['name'=>'Swahili',      'native'=>'Kiswahili',       'flag'=>'🇰🇪','country'=>'ke'],
            'af' => ['name'=>'Afrikaans',    'native'=>'Afrikaans',       'flag'=>'🇿🇦','country'=>'za'],
            'ka' => ['name'=>'Georgian',     'native'=>'ქართული',         'flag'=>'🇬🇪','country'=>'ge'],
            'hy' => ['name'=>'Armenian',     'native'=>'Հայերեն',         'flag'=>'🇦🇲','country'=>'am'],
            'az' => ['name'=>'Azerbaijani',  'native'=>'Azərbaycan',      'flag'=>'🇦🇿','country'=>'az'],
            'kk' => ['name'=>'Kazakh',       'native'=>'Қазақ',           'flag'=>'🇰🇿','country'=>'kz'],
            'uz' => ['name'=>'Uzbek',        'native'=>'Oʻzbek',          'flag'=>'🇺🇿','country'=>'uz'],
            'mn' => ['name'=>'Mongolian',    'native'=>'Монгол',          'flag'=>'🇲🇳','country'=>'mn'],
            'km' => ['name'=>'Khmer',        'native'=>'ខ្មែរ',             'flag'=>'🇰🇭','country'=>'kh'],
            'my' => ['name'=>'Myanmar',      'native'=>'မြန်မာ',           'flag'=>'🇲🇲','country'=>'mm'],
            'lo' => ['name'=>'Lao',          'native'=>'ລາວ',             'flag'=>'🇱🇦','country'=>'la'],
            'ne' => ['name'=>'Nepali',       'native'=>'नेपाली',           'flag'=>'🇳🇵','country'=>'np'],
        ];
    }
}
