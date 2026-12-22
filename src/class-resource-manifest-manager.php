<?php
/** Hook registration and bounded invalidation for shadow manifests. */
if ( ! defined( 'ABSPATH' ) ) exit;

final class GML_Resource_Manifest_Manager {
    const GLOBAL_OPTION = 'gml_resource_manifest_global_generation';
    const DIRTY_OPTION = 'gml_resource_manifest_dirty';
    const DIRTY_HOOK = 'gml_resource_manifest_dirty';
    const FAILURE_OPTION = 'gml_resource_manifest_last_failure';
    const RECOVERY_CURSOR = 'gml_inventory_recovery_cursor';
    const RECOVERY_PAGE = 64;
    private static $registered = false;
    private static $css_manager = null;
    private static $customizer_generation = null;
    private static $global_bumped = false;
    private static $taxonomy_route_edits = [];

    public static function register_hooks() {
        if ( self::$registered ) return;
        self::$registered = true;
        GML_Manual_Resource_Publish::register_hooks();
        add_action( 'post_updated', [ __CLASS__, 'storage_type_changed' ], 40, 3 );
        add_action( 'save_post', [ __CLASS__, 'post_changed' ], 40, 3 );
        add_action( 'pre_post_update', [ __CLASS__, 'before_post_taxonomy_change' ], 40, 2 );
        add_action( 'transition_post_status', [ __CLASS__, 'post_taxonomy_archives_changed' ], 40, 3 );
        add_action( 'add_term_relationship', [ __CLASS__, 'before_taxonomy_relationship' ], 40, 3 );
        add_action( 'delete_term_relationships', [ __CLASS__, 'before_taxonomy_relationship' ], 40, 3 );
        add_action( 'set_object_terms', [ __CLASS__, 'taxonomy_relationships_changed' ], 40, 6 );
        add_action( 'deleted_term_relationships', [ __CLASS__, 'taxonomy_relationships_removed' ], 40, 3 );
        add_action( 'edited_term_taxonomy', [ __CLASS__, 'taxonomy_count_changed' ], 40, 2 );
        add_action( 'edit_terms', [ __CLASS__, 'before_taxonomy_edit' ], 40, 3 );
        add_action( 'before_delete_post', [ __CLASS__, 'post_deleted' ], 40, 2 );
        add_action( 'created_term', [ __CLASS__, 'term_changed' ], 40, 3 );
        add_action( 'edited_term', [ __CLASS__, 'term_changed' ], 40, 3 );
        add_action( 'pre_delete_term', [ __CLASS__, 'term_deleted' ], 40, 2 );
        add_action( 'wp_update_nav_menu', [ __CLASS__, 'global_changed' ] );
        add_action( 'customize_save', [ __CLASS__, 'customizer_started' ], 1 );
        add_action( 'customize_save_custom_css', [ __CLASS__, 'custom_css_saving' ] );
        add_action( 'customize_save_after', [ __CLASS__, 'customizer_saved' ] );
        add_action( 'switch_theme', [ __CLASS__, 'global_changed' ] );
        add_action( 'updated_option', [ __CLASS__, 'option_changed' ], 40, 3 );
        foreach (['added_post_meta','updated_post_meta','deleted_post_meta','added_term_meta','updated_term_meta','deleted_term_meta'] as $hook) {
            add_action($hook, [__CLASS__, 'seo_meta_changed'], 40, 4);
        }
        add_action( self::DIRTY_HOOK, [ __CLASS__, 'process_dirty' ] );
        add_action( GML_Resource_Readiness::REBUILD_HOOK, [ __CLASS__, 'recover_pending' ], 5 );
        add_action( 'gml_resource_readiness_reverse', [ __CLASS__, 'process_reverse' ] );
        GML_Resource_Readiness::register_hooks();
        GML_Resource_Backfill::register_hooks();
        add_action( 'wp_loaded', [ __CLASS__, 'maybe_schedule' ] );
    }

    public static function global_generation() {
        return max( 1, (int) get_option( self::GLOBAL_OPTION, 1 ) );
    }

    public static function bump_global_generation( $reason = '' ) {
        if ( self::$global_bumped ) return false;
        self::$global_bumped = true;
        if (!GML_Page_Cache::invalidate_all_clusters()) { self::$global_bumped = false; return false; }
        update_option( self::GLOBAL_OPTION, self::global_generation() + 1, false );
        GML_Resource_Backfill::reset_pending( sanitize_key( $reason ) );
        if ( get_option( self::DIRTY_OPTION, [] ) ) self::schedule_dirty();
        self::maybe_schedule();
        return true;
    }

    /**
     * The two native storage types have no public route of their own. A content
     * changeset is fenced on publication, not when WP stores its internal draft.
     * Never exempt a public/custom registration or a configured layout/role.
     */
    private static function internal_style_storage( $post ) {
        if ( ! $post instanceof WP_Post ) return false;
        if ( $post->post_type === 'revision' ) $post = get_post( $post->post_parent );
        if ( ! $post instanceof WP_Post || ! in_array( $post->post_type, [ 'custom_css', 'customize_changeset' ], true ) ) return false;
        $type = get_post_type_object( $post->post_type );
        return $type && $type->_builtin && ! $type->public && ! $type->publicly_queryable
            && ! $type->rewrite && ! $type->query_var && ! is_post_type_viewable( $type )
            && ! self::is_global_layout_post( $post )
            && (int) get_option( 'page_on_front', 0 ) !== (int) $post->ID
            && (int) get_option( 'page_for_posts', 0 ) !== (int) $post->ID;
    }

    public static function storage_type_changed( $id, $after, $before ) {
        if ( $before->post_type !== $after->post_type && self::internal_style_storage( $after ) ) {
            self::invalidate_permanent_redirects();
        }
    }

    public static function post_changed( $post_id, $post = null, $update = false ) {
        unset( $update );
        $post_id = (int) $post_id;
        if ( $post_id < 1 || wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) return;
        if ( ! $post instanceof WP_Post ) $post = get_post( (int) $post_id );
        if ( ! self::internal_style_storage( $post ) ) self::invalidate_permanent_redirects();
        if ( $post instanceof WP_Post && self::is_global_layout_post( $post ) ) {
            self::bump_global_generation( 'layout_' . $post->post_type );
            return;
        }
        $resource = $post instanceof WP_Post ? GML_Resource_Identity::for_post( $post ) : null;
        if ( ! $resource ) {
            if ( $post instanceof WP_Post ) self::stale_post_keys( $post );
            return;
        }
        GML_Resource_Manifest_Store::mark_stale( $resource );
        delete_transient( 'gml_manifest_retry_' . md5( $resource->get_key() ) );
        self::add_dirty( $resource->get_key() );
    }

    /** Fail before the source UPDATE if its known archive dependencies cannot be fenced. */
    public static function before_post_taxonomy_change( $id, $data ) {
        $post = get_post( (int) $id );
        if ( ! $post instanceof WP_Post || ( $post->post_status !== 'publish' && ( $data['post_status'] ?? '' ) !== 'publish' ) ) return;
        self::taxonomy_require( self::invalidate_post_archives( $post ) );
    }
    public static function post_taxonomy_archives_changed( $new, $old, $post ) {
        if ( ! $post instanceof WP_Post || ( $new !== 'publish' && $old !== 'publish' ) ) return true;
        return self::invalidate_post_archives( $post );
    }
    private static function invalidate_post_archives( WP_Post $post ) {
        global $wpdb;
        $taxonomies = array_keys( array_filter( get_object_taxonomies( $post->post_type, 'objects' ), static function( $tax ) { return ! empty( $tax->public ); } ) );
        if ( ! $taxonomies ) return true;
        $wpdb->last_error = '';
        $terms = wp_get_object_terms( $post->ID, $taxonomies );
        if ( is_wp_error( $terms ) || $wpdb->last_error !== '' ) {
            $key = 'post:' . sanitize_key( $post->post_type ) . ':' . (int) $post->ID;
            self::taxonomy_hint( $key );
            return self::taxonomy_failure( $key, 'gml_taxonomy_lookup' );
        }
        return self::invalidate_taxonomy_archives( $terms );
    }
    public static function before_taxonomy_relationship( $id, $tt_ids, $taxonomy ) {
        self::taxonomy_require( self::taxonomy_relationships_removed( $id, (array) $tt_ids, $taxonomy ) );
    }
    public static function taxonomy_relationships_changed( $id, $terms, $tt_ids, $taxonomy, $append, $old_tt_ids ) {
        unset( $terms, $append );
        return self::taxonomy_relationships_removed( $id, array_unique( array_merge( (array) $tt_ids, (array) $old_tt_ids ) ), $taxonomy );
    }
    public static function taxonomy_relationships_removed( $id, $tt_ids, $taxonomy ) {
        global $wpdb;
        if ( get_post_status( $id ) !== 'publish' ) return true;
        $tax = get_taxonomy( $taxonomy );
        if ( ! $tax || empty( $tax->public ) ) return true;
        $terms = [];
        foreach ( (array) $tt_ids as $tt_id ) {
            $wpdb->last_error = '';
            $term = get_term_by( 'term_taxonomy_id', (int) $tt_id, $taxonomy );
            if ( $wpdb->last_error !== '' || ! $term instanceof WP_Term ) {
                self::taxonomy_hint( 'post:' . sanitize_key( get_post_type( $id ) ) . ':' . (int) $id );
                return self::taxonomy_failure( 'term:' . sanitize_key( $taxonomy ), 'gml_taxonomy_lookup' );
            }
            $terms[] = $term;
        }
        return self::invalidate_taxonomy_archives( $terms );
    }
    /** Count flushes can run long after relationships changed (imports/deferred counts). */
    public static function taxonomy_count_changed( $tt_id, $taxonomy ) {
        global $wpdb;
        $tax = get_taxonomy( $taxonomy );
        if ( ! $tax || empty( $tax->public ) ) return true;
        $wpdb->last_error = '';
        $term = get_term_by( 'term_taxonomy_id', (int) $tt_id, $taxonomy );
        if ( $wpdb->last_error !== '' || ! $term instanceof WP_Term ) return self::taxonomy_failure( 'term:' . sanitize_key( $taxonomy ), 'gml_taxonomy_lookup' );
        return self::invalidate_taxonomy_archives( [ $term ] );
    }
    public static function before_taxonomy_edit( $id, $taxonomy, $args = [] ) {
        global $wpdb;
        $tax = get_taxonomy( $taxonomy );
        if ( ! $tax || empty( $tax->public ) ) return;
        $wpdb->last_error = '';
        $term = get_term( (int) $id, $taxonomy );
        if ( $wpdb->last_error !== '' || ! $term instanceof WP_Term ) { self::taxonomy_require( self::taxonomy_failure( 'term:' . $taxonomy . ':' . (int) $id, 'gml_taxonomy_lookup' ) ); return; }
        $route_changed = ( isset( $args['parent'] ) && (int) $args['parent'] !== (int) $term->parent ) || ( isset( $args['slug'] ) && $args['slug'] !== $term->slug );
        self::$taxonomy_route_edits[$taxonomy . ':' . $id] = $route_changed;
        // The post-write hook may fail before it can resolve the new ancestry.
        // Fence prospective ancestors now, without invalidating their other descendants.
        if ( isset( $args['parent'] ) && (int) $args['parent'] > 0 && (int) $args['parent'] !== (int) $term->parent ) {
            $wpdb->last_error = '';
            $parent = get_term( (int) $args['parent'], $taxonomy );
            if ( $wpdb->last_error !== '' || ! $parent instanceof WP_Term ) {
                self::taxonomy_require( self::taxonomy_failure( 'term:' . $taxonomy . ':' . (int) $id, 'gml_taxonomy_lookup' ) );
                return;
            }
            self::taxonomy_require( self::invalidate_taxonomy_archives( [ $parent ] ) );
        }
        self::taxonomy_require( self::invalidate_taxonomy_archives( [ $term ], $route_changed ) );
    }
    private static function taxonomy_require( $result ) {
        if ( is_wp_error( $result ) ) wp_die( esc_html__( 'The archive inventory could not be invalidated. This source operation was stopped before its write; retry after database recovery.', 'gml-translate' ), '', [ 'response' => 503 ] );
    }
    private static function taxonomy_failure( $key, $code ) {
        $error = new WP_Error( $code, 'Archive inventory invalidation needs recovery.' );
        self::record_failure( $key, $error, 'taxonomy_invalidation' );
        self::schedule_inventory();
        return $error;
    }
    /** Reuse the CAS dirty list, keeping overflow authoritative in stale manifest rows. */
    private static function taxonomy_hint( $key ) {
        $deferred = false;
        $ok = self::mutate_dirty( static function( $dirty ) use ( $key, &$deferred ) {
            if ( ! in_array( $key, $dirty, true ) ) { if ( count( $dirty ) < 200 - GML_Resource_Backfill::BATCH ) $dirty[] = $key; else $deferred = true; }
            return $dirty;
        } );
        self::schedule_dirty();
        if ( $deferred || ! $ok ) self::schedule_inventory();
        return $ok;
    }
    private static function invalidate_taxonomy_archives( array $terms, $descendants = false ) {
        global $wpdb;
        $resources = []; $roots = [];
        foreach ( $terms as $term ) {
            if ( ! $term instanceof WP_Term ) continue;
            $roots[$term->taxonomy][] = (int) $term->term_id;
            $seen = []; $family = []; $current = $term;
            while ( $current instanceof WP_Term ) {
                if ( isset( $seen[$current->term_id] ) ) return self::taxonomy_failure( 'term:' . $term->taxonomy . ':' . $term->term_id, 'gml_taxonomy_hierarchy' );
                $seen[$current->term_id] = true;
                $family[] = $current;
                if ( ! $current->parent ) break;
                $wpdb->last_error = '';
                $current = get_term( (int) $current->parent, $term->taxonomy );
                if ( $wpdb->last_error !== '' || ! $current instanceof WP_Term ) return self::taxonomy_failure( 'term:' . $term->taxonomy . ':' . $term->term_id, 'gml_taxonomy_lookup' );
            }
            // Validate the ancestry before WordPress builds a hierarchical URL;
            // get_term_link() can otherwise produce a partial path after a read error.
            foreach ( $family as $member ) {
                $wpdb->last_error = '';
                $r = GML_Resource_Identity::for_term( $member );
                if ( $wpdb->last_error !== '' || ! $r ) return self::taxonomy_failure( 'term:' . $term->taxonomy . ':' . $term->term_id, 'gml_taxonomy_lookup' );
                $resources[$r->get_key()] = $r;
            }
        }
        // Route edits affect known descendant URLs as well as the old/new ancestors.
        if ( $descendants ) foreach ( $roots as $taxonomy => $ids ) {
            $cursor = 0; $table = GML_Resource_Manifest_Store::manifest_table();
            do {
                $rows = $wpdb->get_results( $wpdb->prepare( "SELECT id,object_id FROM $table WHERE resource_type='term' AND taxonomy=%s AND id>%d ORDER BY id LIMIT 128", $taxonomy, $cursor ) );
                if ( $wpdb->last_error !== '' ) return self::taxonomy_failure( 'term:' . $taxonomy, 'gml_taxonomy_lookup' );
                foreach ( $rows as $row ) {
                    $cursor = (int) $row->id; $wpdb->last_error = '';
                    $term = get_term( (int) $row->object_id, $taxonomy );
                    if ( $wpdb->last_error !== '' ) return self::taxonomy_failure( 'term:' . $taxonomy, 'gml_taxonomy_lookup' );
                    if ( ! $term instanceof WP_Term ) continue;
                    $ancestors = get_ancestors( $term->term_id, $taxonomy, 'taxonomy' );
                    if ( $wpdb->last_error !== '' ) return self::taxonomy_failure( 'term:' . $taxonomy, 'gml_taxonomy_lookup' );
                    if ( array_intersect( $ids, $ancestors ) ) {
                        $r = GML_Resource_Identity::for_term( $term );
                        if ( $wpdb->last_error !== '' || ! $r ) return self::taxonomy_failure( 'term:' . $taxonomy, 'gml_taxonomy_lookup' );
                        $resources[$r->get_key()] = $r;
                    }
                }
            } while ( count( $rows ) === 128 );
        }
        $failure = null;
        foreach ( $resources as $key => $resource ) {
            $row = GML_Resource_Manifest_Store::get_by_key( $key );
            if ( $wpdb->last_error !== '' ) return self::taxonomy_failure( $key, 'gml_taxonomy_lookup' );
            if ( ! $row ) continue;
            $hinted = self::taxonomy_hint( $key );
            $invalidated = GML_Resource_Manifest_Store::mark_stale( $resource );
            if ( ! $invalidated ) GML_Page_Cache::invalidate_resources( [ (int) $row->id ] );
            if ( ! $hinted || ! $invalidated ) $failure = self::taxonomy_failure( $key, 'gml_taxonomy_invalidation' );
            else delete_transient( 'gml_manifest_retry_' . md5( $key ) );
        }
        return $failure ?: true;
    }

    public static function term_changed( $term_id, $tt_id = 0, $taxonomy = '' ) {
        unset( $tt_id );
        global $wpdb;
        self::invalidate_permanent_redirects();
        $tax = get_taxonomy( $taxonomy );
        if ( ! $tax || empty( $tax->public ) ) return;
        $key = 'term:' . sanitize_key( $taxonomy ) . ':' . (int) $term_id;
        $wpdb->last_error = '';
        $term = get_term( (int) $term_id, $taxonomy );
        if ( $wpdb->last_error !== '' || ! $term instanceof WP_Term ) {
            self::taxonomy_hint( $key );
            self::taxonomy_failure( $key, 'gml_taxonomy_lookup' );
            return;
        }
        $route_key = $taxonomy . ':' . $term_id;
        $route_changed = ! empty( self::$taxonomy_route_edits[$route_key] );
        unset( self::$taxonomy_route_edits[$route_key] );
        // Existing dependencies must be readable before remembering any new URL.
        if ( is_wp_error( self::invalidate_taxonomy_archives( [ $term ], $route_changed ) ) ) {
            self::taxonomy_hint( $key );
            return;
        }
        $wpdb->last_error = '';
        $resource = GML_Resource_Identity::for_term( $term );
        if ( $wpdb->last_error !== '' || ! $resource ) {
            self::taxonomy_hint( $key );
            self::taxonomy_failure( $key, 'gml_taxonomy_lookup' );
            return;
        }
        GML_Resource_Manifest_Store::mark_stale( $resource );
        delete_transient( 'gml_manifest_retry_' . md5( $key ) );
        self::add_dirty( $key );
    }

    public static function term_deleted( $term_id, $taxonomy = '' ) {
        self::term_changed( $term_id, 0, $taxonomy );
    }

    public static function post_deleted( $post_id, $post = null ) {
        if ( ! $post instanceof WP_Post ) $post = get_post( (int) $post_id );
        if ( ! self::internal_style_storage( $post ) ) self::invalidate_permanent_redirects();
        if ( ! $post instanceof WP_Post ) return;
        if ( self::is_global_layout_post( $post ) ) {
            self::bump_global_generation( 'layout_deleted_' . $post->post_type );
            return;
        }
        self::stale_post_keys( $post );
    }

    /** Only the native Additional CSS setting in a CSS-only published changeset qualifies. */
    private static function customizer_ids( $manager ) {
        if ( ! $manager instanceof WP_Customize_Manager ) return [];
        $data = $manager->changeset_data();
        if ( ! is_array( $data ) ) return [];
        $active = $manager->unsanitized_post_values( [ 'exclude_post_data' => true, 'exclude_changeset' => false ] );
        return array_values( array_unique( array_merge( array_keys( $data ), array_keys( $active ) ) ) );
    }

    public static function customizer_started() {
        self::$css_manager = null;
        self::$customizer_generation = self::global_generation();
    }

    public static function custom_css_saving( $setting ) {
        self::$css_manager = null;
        if ( ! is_object( $setting ) || get_class( $setting ) !== 'WP_Customize_Custom_CSS_Setting' || $setting->type !== 'custom_css' ) return;
        $id = 'custom_css[' . get_option( 'stylesheet' ) . ']';
        if ( $setting->id === $id && self::customizer_ids( $setting->manager ) === [ $id ] ) self::$css_manager = $setting->manager;
    }

    public static function customizer_saved( $manager = null ) {
        $ids = self::customizer_ids( $manager );
        $css = $manager && self::$css_manager === $manager && $ids === [ 'custom_css[' . get_option( 'stylesheet' ) . ']' ];
        self::$css_manager = null;
        $before = self::$customizer_generation ?? self::global_generation();
        self::$customizer_generation = null;
        if ( $css && ! self::$global_bumped ) {
            // The rendered stylesheet still changes. Retain normal cache epochs,
            // external outbox and the separate page-cache hook, never reset readiness.
            $ok = GML_Page_Cache::invalidate_all_clusters();
            self::change_note( $before, $ok ? 'custom_css_only' : 'custom_css_cache_error', $ids );
            return;
        }
        self::invalidate_permanent_redirects();
        self::bump_global_generation( 'global_content' );
        self::change_note( $before, $css ? 'other_global_content' : 'customizer_content_or_unknown', $ids );
    }

    private static function change_note( $before, $reason, $ids = [] ) {
        $names = [];
        foreach ( array_slice( $ids, 0, 16 ) as $id ) {
            $names[] = preg_match( '/^(?:custom_css\[[a-z0-9_.-]+\]|[a-z0-9_-]+(?:\[[0-9]+\])?)$/iD', $id ) && strlen( $id ) <= 80 ? $id : 'other';
        }
        update_option( 'gml_manifest_last_global_event', [
            'time' => time(), 'hook' => current_filter(), 'reason' => $reason, 'settings' => $names,
            'truncated' => count( $ids ) > 16, 'before' => $before, 'after' => self::global_generation(),
        ], false );
    }

    public static function global_changed() {
        $before = self::global_generation();
        self::bump_global_generation( 'global_content' );
        self::change_note( $before, current_filter() === 'switch_theme' ? 'theme_switch' : 'global_content' );
    }

    /** SEO metadata can change publication membership without a save_post event. */
    public static function seo_meta_changed($meta_id, $object_id, $key, $value = null) {
        unset($meta_id, $value);
        if (!preg_match('/^(?:_seopress_|_yoast_wpseo_|rank_math_|_gml_seo_)/', (string)$key)) return;
        if (strpos(current_filter(), 'term_meta') !== false) {
            $term = get_term((int)$object_id);
            if ($term instanceof WP_Term) self::term_changed($term->term_id, 0, $term->taxonomy);
        } else self::post_changed((int)$object_id);
    }

    /** Redirect targets/chains can change without the old source post changing. */
    public static function invalidate_permanent_redirects() {
        global $wpdb;
        if ( ! GML_Resource_Manifest_Store::tables_ready() ) return;
        $table = GML_Resource_Manifest_Store::manifest_table();
        $keys = $wpdb->get_col("SELECT resource_key FROM $table WHERE discovery_state='permanent_redirect' LIMIT 201");
        if ( ! $keys ) return;
        // Invalidate every old proof first; a bounded dirty list is not the proof.
        if ( false === $wpdb->query("UPDATE $table SET discovery_state='unknown' WHERE discovery_state='permanent_redirect'") ) return;
        GML_Translation_Readiness::clear_cache();
        $dirty = (array)get_option(self::DIRTY_OPTION, []);
        if ( count($keys) + count($dirty) > 200 ) {
            GML_Resource_Backfill::reset_pending('redirect_targets_changed');
            GML_Resource_Backfill::maybe_schedule();
            return;
        }
        foreach ($keys as $key) self::add_dirty($key);
    }

    public static function option_changed( $option, $old_value, $value ) {
        if ( $old_value === $value ) return;
        if (in_array($option, ['blog_public','gml_languages','gml_source_lang','gml_multilingual_enabled'], true)) {
            GML_Page_Cache::invalidate_all_clusters();
            return;
        }
        // First native CSS save can set the theme's CSS post pointer.
        if ( self::$css_manager && $option === 'theme_mods_' . get_option( 'stylesheet' ) && is_array( $value ) && is_array( $old_value ) ) {
            $old = $old_value; $new = $value;
            unset( $old['custom_css_post_id'], $new['custom_css_post_id'] );
            if ( $old === $new ) return;
        }
        $fixed = [ 'blogname', 'blogdescription', 'page_on_front', 'page_for_posts', 'show_on_front', 'permalink_structure', 'sidebars_widgets', 'theme_mods_' . get_option( 'stylesheet' ) ];
        $woo = [
            'woocommerce_shop_page_id', 'woocommerce_cart_page_id', 'woocommerce_checkout_page_id',
            'woocommerce_myaccount_page_id', 'woocommerce_permalinks', 'woocommerce_default_country',
            'woocommerce_currency', 'woocommerce_currency_pos', 'woocommerce_price_decimal_sep',
            'woocommerce_price_thousand_sep', 'woocommerce_price_num_decimals',
            'woocommerce_tax_display_shop', 'woocommerce_tax_display_cart',
            'woocommerce_weight_unit', 'woocommerce_dimension_unit',
        ];
        if ( in_array( $option, $fixed, true ) || in_array( $option, $woo, true ) || strpos( $option, 'widget_' ) === 0 ) {
            self::bump_global_generation( $option );
        }
    }

    public static function add_dirty( $key ) {
        $key = substr( (string) $key, 0, 191 );
        if ( $key === '' ) return false;
        $overflow = [];
        $saved = self::mutate_dirty( static function( $dirty ) use ( $key, &$overflow ) {
            $dirty[] = $key;
            $dirty = array_values( array_unique( $dirty ) );
            $overflow = array_slice( $dirty, 0, max( 0, count( $dirty ) - 200 ) );
            return array_slice( $dirty, -200 );
        } );
        if ( $overflow || ! $saved ) {
            foreach ( $overflow as $retired_key ) GML_Resource_Manifest_Store::exclude_retired_key( $retired_key );
            GML_Resource_Backfill::reset_pending( 'dirty_overflow' );
            GML_Resource_Backfill::maybe_schedule();
        }
        self::schedule_dirty();
        return $saved;
    }

    /** Atomic hints; the manifest table remains the durable work authority. */
    private static function mutate_dirty( callable $change ) {
        global $wpdb;
        for ( $attempt = 0; $attempt < 5; $attempt++ ) {
            $raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name=%s", self::DIRTY_OPTION ) );
            if ( $wpdb->last_error !== '' ) return false;
            $dirty = array_values( array_unique( array_filter( (array) maybe_unserialize( $raw ) ) ) );
            $next = array_values( call_user_func( $change, $dirty ) );
            $value = maybe_serialize( $next );
            if ( $raw === $value ) return true;
            $saved = $raw === null
                ? $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name,option_value,autoload) VALUES (%s,%s,'no')", self::DIRTY_OPTION, $value ) )
                : $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value=%s,autoload='no' WHERE option_name=%s AND BINARY option_value=BINARY %s", $value, self::DIRTY_OPTION, $raw ) );
            if ( $saved === false ) return false;
            if ( $saved === 1 ) {
                wp_cache_delete( self::DIRTY_OPTION, 'options' );
                wp_cache_delete( 'alloptions', 'options' );
                wp_cache_delete( 'notoptions', 'options' );
                return true;
            }
        }
        return false;
    }

    private static function schedule_dirty( $when = null ) {
        $when = $when ?? time() + 30;
        $next = wp_next_scheduled( self::DIRTY_HOOK );
        // A new edit needs an earlier wakeup than a resource in backoff.
        if ( $next && $next > $when ) {
            if ( ! wp_unschedule_event( $next, self::DIRTY_HOOK ) ) return;
            $next = false;
        }
        if ( ! $next ) wp_schedule_single_event( $when, self::DIRTY_HOOK );
    }

    /** Recover work lost by an interrupted or older worker, without AI work. */
    public static function recover_pending( $mode = 'recovery' ) {
        if ( ! in_array( $mode, [ 'recovery', 'inventory' ], true ) || ! GML_Resource_Manifest_Store::tables_ready() ) return;
        global $wpdb;
        $dirty = array_fill_keys( (array) get_option( self::DIRTY_OPTION, [] ), true );
        if ( count( $dirty ) > 200 - GML_Resource_Backfill::BATCH ) {
            self::schedule_inventory();
            return;
        }
        $cursor = (int) get_option( self::RECOVERY_CURSOR, 0 );
        $manifests = GML_Resource_Manifest_Store::manifest_table();
        $readiness = GML_Resource_Manifest_Store::readiness_table();
        $languages = GML_Language_Utils::configured_codes( true, true );
        if ( ! $languages ) return;
        $placeholders = implode( ',', array_fill( 0, count( $languages ), '%s' ) );
        // Check a bounded page of manifest IDs, including complete rows whose
        // stored language snapshots still point to a different generation.
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT m.id,m.resource_key,m.resource_type,m.source_revision,m.discovery_state,m.global_generation,
                    (SELECT COUNT(*) FROM $readiness r WHERE r.resource_id=m.id
                     AND r.target_lang IN ($placeholders) AND r.manifest_generation=m.manifest_generation
                     AND r.global_generation=m.global_generation) AS matching_languages
             FROM $manifests m WHERE m.id>%d ORDER BY m.id LIMIT %d",
            array_merge( $languages, [ $cursor, self::RECOVERY_PAGE ] )
        ) );
        if ( $wpdb->last_error !== '' ) {
            self::schedule_inventory();
            return;
        }
        $global = self::global_generation();
        $queued = 0;
        foreach ( $rows as $row ) {
            $incomplete = in_array( $row->discovery_state, [ 'stale', 'unknown', 'render_error' ], true );
            $outdated = $row->discovery_state === 'complete' && (
                (int) $row->global_generation !== $global || (int) $row->matching_languages !== count( $languages )
            );
            if ( $row->discovery_state === 'complete' && $row->resource_type === 'term' ) {
                $wpdb->last_error = '';
                $live = GML_Resource_Identity::resolve( $row->resource_key );
                if ( $wpdb->last_error !== '' ) { self::schedule_inventory(); return; }
                if ( $live && $row->source_revision !== $live->get_source_revision() ) {
                    if ( ! GML_Resource_Manifest_Store::mark_stale( $live ) ) { self::taxonomy_failure( $row->resource_key, 'gml_taxonomy_invalidation' ); return; }
                    $outdated = true;
                }
            }
            if ( ( $incomplete || $outdated ) && ! isset( $dirty[ $row->resource_key ] ) ) {
                if ( ! self::add_dirty( $row->resource_key ) ) {
                    self::schedule_inventory();
                    return;
                }
                $queued++;
            }
            $cursor = (int) $row->id;
            if ( $queued >= GML_Resource_Backfill::BATCH ) break;
        }
        $more = count( $rows ) === self::RECOVERY_PAGE || $queued >= GML_Resource_Backfill::BATCH;
        update_option( self::RECOVERY_CURSOR, $more ? $cursor : 0, false );
        if ( $more ) self::schedule_inventory();
    }

    private static function schedule_inventory() {
        $args = [ 'inventory' ];
        if ( ! wp_next_scheduled( GML_Resource_Readiness::REBUILD_HOOK, $args ) ) {
            wp_schedule_single_event( time() + 30, GML_Resource_Readiness::REBUILD_HOOK, $args );
        }
    }

    public static function record_failure( $key, $result, $phase = 'dirty' ) {
        update_option( self::FAILURE_OPTION, [
            'resource_key' => substr( (string) $key, 0, 191 ),
            'error_code' => is_wp_error( $result ) ? sanitize_key( $result->get_error_code() ) : 'gml_manifest_write',
            'phase' => sanitize_key( $phase ), 'updated_at' => time(),
        ], false );
    }

    public static function process_dirty() {
        global $wpdb;
        if ( ! get_option( self::DIRTY_OPTION, [] ) ) {
            // Prefer interrupted work for the active generation. The periodic
            // cursor independently covers older generations and partial writes.
            if ( ! GML_Resource_Manifest_Store::tables_ready() ) return;
            $table = GML_Resource_Manifest_Store::manifest_table();
            $keys = $wpdb->get_col( $wpdb->prepare(
                "SELECT resource_key FROM $table WHERE discovery_state IN ('stale','unknown','render_error')
                 AND global_generation=%d ORDER BY updated_at,id LIMIT %d",
                self::global_generation(), GML_Resource_Backfill::BATCH
            ) );
            foreach ( (array) $keys as $key ) self::add_dirty( $key );
        }
        if ( ! get_option( self::DIRTY_OPTION, [] ) ) return;
        // Persist the wakeup before claiming. A killed worker leaves stale
        // manifests that the next event can reconstruct into dirty hints.
        $token = GML_Atomic_Option_Lock::acquire( GML_Resource_Backfill::LOCK, 180 );
        if ( $token === '' ) {
            self::schedule_dirty();
            return;
        }
        $batch = [];
        try {
            $retries = [];
            $next_retry = null;
            $global = self::global_generation();
            foreach ( (array) get_option( self::DIRTY_OPTION, [] ) as $key ) {
                $retry_key = 'gml_manifest_retry_' . md5( $key );
                $retry = (array) get_transient( $retry_key );
                if ( $retry ) {
                    $manifest = GML_Resource_Manifest_Store::get_by_key( $key );
                    $snapshot = GML_Resource_Manifest_Store::snapshot_version( $manifest );
                    if ( $wpdb->last_error === '' && isset( $retry['source_snapshot'] ) && $retry['source_snapshot'] !== $snapshot ) {
                        delete_transient( $retry_key );
                        $retry = [];
                    } elseif ( $manifest && ! isset( $retry['source_snapshot'] ) ) {
                        // Add snapshot identity to legacy records without shortening a valid delay.
                        $retry['global_generation'] = $retry['global_generation'] ?? (int) $manifest->global_generation;
                        $retry['source_snapshot'] = $snapshot;
                        set_transient( $retry_key, $retry, DAY_IN_SECONDS );
                    }
                }
                if ( isset( $retry['global_generation'] ) && (int) $retry['global_generation'] !== $global ) {
                    delete_transient( $retry_key );
                    $retry = [];
                }
                $after = (int) ( $retry['after'] ?? 0 );
                if ( $after > time() ) {
                    $next_retry = $next_retry === null ? $after : min( $next_retry, $after );
                    continue;
                }
                $retries[ $key ] = $retry;
                if ( count( $retries ) === GML_Resource_Backfill::BATCH ) break;
            }
            if ( ! $retries ) {
                if ( $next_retry !== null ) self::schedule_dirty( $next_retry );
                return;
            }
            self::schedule_dirty();
            if ( ! self::mutate_dirty( static function( $dirty ) use ( $retries, &$batch ) {
                $batch = array_values( array_intersect( array_keys( $retries ), $dirty ) );
                return array_values( array_diff( $dirty, $batch ) );
            } ) ) return;
            $discovery = new GML_Resource_Manifest_Discovery();
            foreach ( $batch as $key ) {
                if ( ! GML_Atomic_Option_Lock::refresh( GML_Resource_Backfill::LOCK, $token, 180 ) ) break;
                $retry_key = 'gml_manifest_retry_' . md5( $key );
                $retry = $retries[ $key ];
                // Own the pre-attempt tuple even when dependency/identity lookup
                // fails before discovery can return its attempted/written snapshot.
                $initial = GML_Resource_Manifest_Store::get_by_key( $key );
                $attempt_snapshot = GML_Resource_Manifest_Store::snapshot_version( $initial );
                $dependency = $wpdb->last_error === '' ? true : new WP_Error( 'gml_manifest_read' );
                if ( ! is_wp_error( $dependency ) && preg_match( '/^(?:post:[^:]+|role:(?:front_page|posts_page)):(\d+)$/D', $key, $matches ) ) {
                    $post = get_post( (int) $matches[1] );
                    if ( $post instanceof WP_Post ) $dependency = self::invalidate_post_archives( $post );
                }
                if ( is_wp_error( $dependency ) ) $result = $dependency;
                else {
                    $discovered_snapshot = [];
                    $result = $discovery->discover( $key, '', $discovered_snapshot );
                    if ( $discovered_snapshot ) $attempt_snapshot = $discovered_snapshot;
                }
                $row = GML_Resource_Manifest_Store::get_by_key( $key );
                $terminal = ! is_wp_error( $dependency ) && $row && in_array( $row->discovery_state, [ 'excluded', 'permanent_redirect' ], true );
                if ( $result !== true && ! $terminal ) {
                    self::add_dirty( $key );
                    self::record_failure( $key, $result );
                    // Only the tuple read before this attempt or returned by its write owns the delay.
                    // A later read may already belong to a new edit or discovery.
                    $source_changed = $attempt_snapshot !== GML_Resource_Manifest_Store::snapshot_version( $row )
                        || ( is_wp_error( $result ) && $result->get_error_code() === 'gml_resource_changed' );
                    $attempt = $source_changed ? 1 : min( 8, 1 + (int) ( $retry['attempt'] ?? 0 ) );
                    // The first retry may run immediately; sustained failures back off.
                    $delay = $attempt === 1 ? 0 : min( HOUR_IN_SECONDS, 30 * ( 2 ** ( $attempt - 1 ) ) );
                    set_transient( $retry_key, [ 'attempt' => $attempt, 'after' => time() + $delay, 'global_generation' => (int) ( $attempt_snapshot[1] ?? $global ), 'source_snapshot' => $attempt_snapshot ], DAY_IN_SECONDS );
                } else {
                    if ( $retry ) delete_transient( $retry_key );
                    if ( in_array( $key, (array) get_option( self::DIRTY_OPTION, [] ), true ) ) {
                        // An edit during rendering belongs to another pass.
                        GML_Resource_Manifest_Store::mark_stale_by_key( $key );
                    }
                }
                array_shift( $batch );
            }
            if ( ! get_option( self::DIRTY_OPTION, [] ) ) delete_option( self::FAILURE_OPTION );
        } finally {
            foreach ( $batch as $key ) self::add_dirty( $key );
            GML_Atomic_Option_Lock::release( GML_Resource_Backfill::LOCK, $token );
        }
    }

    /** Admin-only caller decides display; no private content or remote messages. */
    public static function diagnostics( $key ) {
        $row = GML_Resource_Manifest_Store::get_by_key( $key );
        $dirty = (array) get_option( self::DIRTY_OPTION, [] );
        $state = GML_Resource_Backfill::state();
        $failure = (array) get_option( self::FAILURE_OPTION, [] );
        $lock = GML_Atomic_Option_Lock::get( GML_Resource_Backfill::LOCK );
        $retry = (array) get_transient( 'gml_manifest_retry_' . md5( $key ) );
        return [
            'backfill' => array_intersect_key( $state, array_flip( [ 'status', 'phase', 'cursor', 'updated_at', 'reason' ] ) ),
            'dirty_count' => count( $dirty ), 'resource_pending' => in_array( $key, $dirty, true ),
            'manifest_state' => $row ? $row->discovery_state : 'missing',
            'manifest_global_generation' => $row ? (int) $row->global_generation : 0,
            'current_global_generation' => self::global_generation(),
            'manifest_updated_at' => $row ? $row->updated_at : '',
            'manifest_discovered_at' => $row ? $row->discovered_at : '',
            'lock_active' => (int) $lock['expires'] > time(), 'lock_expires_at' => (int) $lock['expires'],
            'next_inventory_recovery' => wp_next_scheduled( GML_Resource_Readiness::REBUILD_HOOK, [ 'recovery' ] ),
            'next_inventory_page' => wp_next_scheduled( GML_Resource_Readiness::REBUILD_HOOK, [ 'inventory' ] ),
            'resource_retry_after' => (int) ( $retry['after'] ?? 0 ),
            'next_dirty_run' => wp_next_scheduled( self::DIRTY_HOOK ),
            'next_backfill_run' => wp_next_scheduled( GML_Resource_Backfill::HOOK ),
            'last_failure' => ( $failure['resource_key'] ?? '' ) === $key
                ? array_intersect_key( $failure, array_flip( [ 'error_code', 'phase', 'updated_at' ] ) ) : [],
        ];
    }

    public static function process_reverse() { GML_Resource_Readiness::continue_reverse(); }

    public static function maybe_schedule() {
        if ( ! GML_Resource_Manifest_Store::tables_ready() ) return;
        GML_Resource_Readiness::migrate_legacy_continuation();
        GML_Resource_Readiness::ensure_recovery_schedule();
        if ( get_option( self::RECOVERY_CURSOR, false ) === false ) self::schedule_inventory();
        if ( get_option( self::DIRTY_OPTION, [] ) && ! wp_next_scheduled( self::DIRTY_HOOK ) ) wp_schedule_single_event( time() + 15, self::DIRTY_HOOK );
        GML_Resource_Backfill::maybe_schedule();
    }

    private static function is_global_layout_post( WP_Post $post ) {
        $types = (array) apply_filters( 'gml_translation_global_layout_post_types', [
            'wp_block',
            'wp_template',
            'wp_template_part',
            'gp_elements',
            'ct_template',
            'elementor_library',
        ] );
        $types = array_values( array_unique( array_filter( array_map( 'sanitize_key', $types ) ) ) );
        return in_array( sanitize_key( $post->post_type ), $types, true );
    }

    private static function stale_post_keys( WP_Post $post ) {
        global $wpdb;
        $keys = [ 'post:' . sanitize_key( $post->post_type ) . ':' . (int) $post->ID ];
        if ( (int) get_option( 'page_on_front', 0 ) === (int) $post->ID ) $keys[] = 'role:front_page:' . (int) $post->ID;
        if ( (int) get_option( 'page_for_posts', 0 ) === (int) $post->ID ) $keys[] = 'role:posts_page:' . (int) $post->ID;
        foreach ( $keys as $key ) {
            // A new draft or internal post has no published manifest to retire.
            if ( ! GML_Resource_Manifest_Store::get_by_key( $key ) && $wpdb->last_error === '' ) continue;
            GML_Resource_Manifest_Store::mark_stale_by_key( $key, 'unpublished:' . (string) $post->post_modified_gmt );
            self::add_dirty( $key );
        }
    }
}
