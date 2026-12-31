<?php
/**
 * Shared, bounded WP-Cron translation queue processor.
 *
 * Product adapters only decide whether AI work is enabled. Queue locking,
 * circuit breaking, retry limits, persistence, and cache invalidation stay in
 * one implementation.
 *
 * @package GML_Translation_Core
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}
require_once __DIR__ . '/class-translation-queue-scope.php';
require_once __DIR__ . '/class-translation-error.php';
require_once __DIR__ . '/class-translation-text.php';
require_once __DIR__ . '/class-atomic-option-lock.php';
require_once __DIR__ . '/class-translation-activity.php';
require_once __DIR__ . '/class-translation-budget.php';
require_once __DIR__ . '/class-manual-publish.php';

abstract class GML_Translation_Queue_Processor {

    private $manual_publish_hashes = [];
    private $manual_source = '';

    const TEXT_DOMAIN = 'gml-translate';
    const CRON_HOOK = 'gml_process_queue';
    const CONTINUE_HOOK = 'gml_continue_queue';
    const RUN_BATCHES = 8;
    const RUN_SECONDS = 45;
    private $slice = [];
    private $run_id = '';
    private $slice_token = '';
    private $slice_manual = 0;
    private $slice_job = [];
    private $slice_language = '';
    private $slice_scope = '';
    private $due = [];
    const CIRCUIT_OPTION = 'gml_translation_circuit_breaker';
    const FAILURE_ACK_OPTION = 'gml_translation_failure_ack';
    const SAMPLE_OPTION = 'gml_translation_retry_sample_ids';
    const LOCK_OPTION = 'gml_translation_process_lock';
    const BACKOFF_OPTION = 'gml_translation_provider_backoff';
    const LEGACY_FAILURE_THRESHOLD = 100;
    const RETRY_LIMIT = 25;
    const SINGLE_FALLBACK_LIMIT = 3;
    const LOCK_TTL = 600;
    const BATCH_SIZE = 30;
	const MAX_BATCH_INPUT_BYTES = 24576;

    public function __construct() {
        add_filter( 'cron_schedules', [ static::class, 'add_cron_interval' ] );
        add_action( static::CRON_HOOK, [ $this, 'process_batch' ] );
        add_action( static::CONTINUE_HOOK, [ $this, 'continue_work' ] );
        add_filter('pre_unschedule_event',[$this,'capture_due'],10,4);
        add_action( 'wp_loaded', [ $this, 'maybe_schedule_cron' ] );
    }

    public static function add_cron_interval( $schedules ) {
        if ( ! isset( $schedules['every_minute'] ) ) {
            $schedules['every_minute'] = [
                'interval' => 60,
                'display'  => __( 'Every Minute', static::TEXT_DOMAIN ),
            ];
        }
        return $schedules;
    }

    public function maybe_schedule_cron() {
        if ( class_exists('GML_Manual_Translation') && GML_Manual_Translation::pending_id()
            && $this->ai_translation_available() && !static::circuit_is_open() ) {
            static::ensure_scheduled();
            return;
        }
        if (
            ! $this->translation_work_enabled() ||
            ! $this->ai_translation_available() ||
            ! GML_Translation_Queue_Scope::has_work_scope() ||
            static::circuit_is_open()
        ) {
            if ( is_admin() || ( defined( 'DOING_CRON' ) && DOING_CRON ) ) static::unschedule_cron();
            return;
        }
        if ( ! wp_next_scheduled( static::CRON_HOOK ) ) {
            $ok = static::ensure_scheduled();
            GML_Translation_Activity::record( $ok ? 'schedule_repaired' : 'schedule_failed' );
        }
    }

    public static function ensure_scheduled() {
        $event = wp_get_scheduled_event( static::CRON_HOOK );
        if ( $event && $event->schedule === 'every_minute' ) return true;
        add_filter( 'cron_schedules', [ static::class, 'add_cron_interval' ] );
        $when = time() + 5;
        $result = wp_schedule_event( $when, 'every_minute', static::CRON_HOOK, [], true );
        if ( ! $result || is_wp_error( $result ) ) return false;
        if ( $event && $event->timestamp !== $when ) wp_unschedule_event( $event->timestamp, static::CRON_HOOK );
        return true;
    }

    public static function unschedule_cron() {
		wp_clear_scheduled_hook( static::CRON_HOOK );
        wp_clear_scheduled_hook(static::CONTINUE_HOOK);
    }

    protected function translation_work_enabled() {
        return class_exists( 'GML_Translation_State' ) && GML_Translation_State::work_enabled();
    }

    protected function ai_translation_available() {
        return class_exists( 'GML_Translation_State' ) && GML_Translation_State::ai_translation_enabled();
    }

    protected function create_api() {
        return new GML_Gemini_API();
    }

    protected function create_translator() {
        return new GML_Translator();
    }

    protected function create_parser() {
        return new GML_HTML_Parser();
    }

    public function continue_work() { $this->process_batch('continuation'); }

    public function capture_due($pre,$timestamp,$hook,$args) {
        // WP-Cron removes the due event before invoking its callback.
        if (defined('DOING_CRON') && DOING_CRON && !$args && $timestamp<=time()
            && in_array($hook,[static::CRON_HOOK,static::CONTINUE_HOOK],true)) $this->due[$hook]=(int)$timestamp;
        return $pre;
    }

    private function request_guard() {
        // A long-lived worker must see another process's stop at the next batch boundary.
        foreach (['gml_translation_paused','gml_multilingual_enabled','gml_ai_translation_enabled',
            'gml_languages','gml_source_lang',static::CIRCUIT_OPTION,static::BACKOFF_OPTION,static::SAMPLE_OPTION,
            GML_Translation_Queue_Scope::NORMAL_OPTION,GML_Translation_Queue_Scope::SAMPLE_PAUSED_OPTION,
            'gml_manual_translation_job'] as $key) wp_cache_delete($key,'options');
        wp_cache_delete('alloptions','options');
        wp_cache_delete('notoptions','options');
        if (!GML_Translation_State::multilingual_enabled() || !$this->ai_translation_available()) return 'disabled';
        if (static::circuit_is_open()) return 'circuit';
        if (static::backoff_is_active()) return 'backoff';
        if (!$this->slice_manual && get_option('gml_translation_paused',false)) return 'paused';
        if ($this->slice_token !== '' && !GML_Atomic_Option_Lock::is_owner(static::LOCK_OPTION,$this->slice_token)) return 'lock_lost';
        if ( $this->slice_manual && ( GML_Manual_Translation::pending_id() !== $this->slice_manual
            || ( $this->slice_job && GML_Manual_Translation::job() !== $this->slice_job ) ) ) return 'manual_changed';
        if (!$this->slice_manual && GML_Manual_Translation::pending_id()) return 'manual_preemption';
        if ($this->slice_language !== '' && !in_array($this->slice_language,GML_Translation_Queue_Scope::enabled_languages(),true)) return 'language_disabled';
        if ($this->slice_scope !== '' && !hash_equals($this->slice_scope,$this->scope_fingerprint())) return 'scope_changed';
        if ( $this->manual_publish_hashes && GML_Manual_Publish::blocked_hashes( $this->manual_publish_hashes, null, $this->manual_source, $this->slice_language ) ) return 'manual_publish_protected';
        return '';
    }

    /** Check ownership after I/O, including exceptions and single-item fallback. */
    private function dispatch_current( $token ) {
        if ( ! static::renew_process_lock( $token ) ) return false;
        if ( ! $this->slice_manual ) return true;
        $pending = GML_Manual_Translation::pending_id_from_storage( $current );
        $expected = $this->slice_job;
        if ( $pending === $this->slice_manual && $expected && $expected === $current ) return true;
        if ( $pending === 0 && $expected && isset( $current['expires'] )
            && $current === array_merge( $expected, [ 'expires'=>$current['expires'] ] ) ) {
            GML_Manual_Translation::retire_request( $current, 'manual_expired' );
        }
        $this->slice_job = [];
        $this->slice['exit_reason'] = is_wp_error( $pending ) ? 'manual_state_unavailable' : 'manual_changed';
        return false;
    }

    private function scope_fingerprint() {
        return hash('sha256',serialize([GML_Translation_Queue_Scope::current_source(),GML_Translation_Queue_Scope::normal_languages(),GML_Translation_Queue_Scope::sample_ids(),GML_Translation_Queue_Scope::sample_paused()]));
    }

    public function process_batch($trigger = 'cron') {
        $started=microtime(true);
        $seconds=static::RUN_SECONDS;
        $php_limit=(int)ini_get('max_execution_time');
        if ($php_limit>0) $seconds=min($seconds,max(1,$php_limit-5));
        $this->run_id=wp_generate_uuid4();
        $totals=['run_id'=>$this->run_id,'trigger'=>$trigger,'started_at'=>time(),
            'scheduled_at'=>$this->due[$trigger==='continuation'?static::CONTINUE_HOOK:static::CRON_HOOK]??0,
            'saved'=>0,'skipped'=>0,'failed'=>0,'provider_items'=>0,'provider_ms'=>0,'batches'=>0];
        $reason='batch_budget';
        GML_Translation_Budget::begin_worker($seconds,[$this,'worker_request_guard']);
        try {
            for ($batch=0;$batch<static::RUN_BATCHES;$batch++) {
                if (microtime(true)>=$started+$seconds-7) { $reason='time_budget'; break; }
                $this->slice=['exit_reason'=>'blocked','saved'=>0,'skipped'=>0,'failed'=>0,'provider_items'=>0,'provider_ms'=>0];
                $this->process_slice();
                $totals['batches']++;
                foreach (['saved','skipped','failed','provider_items','provider_ms'] as $key) $totals[$key]+=$this->slice[$key];
                $reason=$this->slice['exit_reason'];
                if ($reason !== 'progress') break;
                // Explicit retry samples retain their original one-batch review cadence.
                if (!empty($this->slice['sample'])) { $reason='sample_boundary'; break; }
                $reason='batch_budget';
            }
        } finally {
            GML_Translation_Budget::end_worker();
            $this->slice_token=''; $this->slice_manual=0;
            if (in_array($reason,['batch_budget','time_budget','request_budget','manual_preemption'],true)
                && ($totals['provider_items']>0 || $reason==='manual_preemption')
                && !static::circuit_is_open() && !static::backoff_is_active()
                && (GML_Manual_Translation::pending_id() || $this->translation_work_enabled())) {
                if (!wp_next_scheduled(static::CONTINUE_HOOK)) wp_schedule_single_event(time()+5,static::CONTINUE_HOOK,[],true);
            }
            $next=array_filter([wp_next_scheduled(static::CONTINUE_HOOK),wp_next_scheduled(static::CRON_HOOK)]);
            $totals['exit_reason']=$reason;
            $totals['elapsed_ms']=(int)round((microtime(true)-$started)*1000);
            $totals['next_due_at']=$next?min($next):0;
            update_option('gml_translation_last_run',$totals,false);
            GML_Translation_Activity::record('worker_finished',$totals);
        }
    }

    public function worker_request_guard() {
        $reason = $this->request_guard();
        if ( $reason !== '' || ! $this->slice_manual ) return $reason;
        // Check immediately before each provider attempt, including internal fallback.
        $fresh = GML_Manual_Translation::snapshot( $this->slice_manual );
        return $fresh && hash_equals( (string) ( $this->slice_job['snapshot'] ?? '' ), GML_Manual_Translation::token( $fresh ) )
            ? '' : 'manual_changed';
    }

    private function process_slice() {
        $manual_id = class_exists('GML_Manual_Translation') ? GML_Manual_Translation::pending_id() : 0;
        $this->slice_manual=$manual_id;
        $this->slice_job = [];
        $this->slice_token='';
        $this->slice_language=''; $this->slice_scope='';
        $this->manual_publish_hashes=[];
        $guard=$this->request_guard();
        if ($guard!=='') { $this->slice['exit_reason']=$guard; return; }
        if ($manual_id && !GML_Translation_State::multilingual_enabled()) return;
        if (
            ( ! $manual_id && get_option( 'gml_translation_paused', false ) ) ||
            ( ! $manual_id && ! $this->translation_work_enabled() ) ||
            ! $this->ai_translation_available() ||
            static::circuit_is_open() ||
            static::backoff_is_active()
        ) {
            return;
        }

        global $wpdb;
        $queue_table = $wpdb->prefix . 'gml_queue';
        $lock_token  = static::acquire_process_lock();
        if ( $lock_token === '' ) {
            $this->slice['exit_reason']='locked';
            return;
        }
        $this->slice_token=$lock_token;
        $manual_state_verified = false;
        register_shutdown_function( [ static::class, 'release_process_lock' ], $lock_token );

        try {
            // A manual request can be accepted after the initial guard but before
            // this lease. Do not complete its row as ordinary cached-TM work.
            $pending = GML_Manual_Translation::leased_request( $job );
            if ( is_wp_error( $pending ) ) { $this->slice['exit_reason'] = 'manual_state_unavailable'; return; }
            if ( $pending !== $manual_id ) { $this->slice['exit_reason'] = 'manual_preemption'; return; }
            $guard = $this->request_guard();
            if ( $guard !== '' ) { $this->slice['exit_reason'] = $guard; return; }
            // The administrator may have registered a paused retry after the
            // initial guard. Rebuild all scopes from the post-lease options.
            $sample_ids = $manual_id ? [] : GML_Translation_Queue_Scope::sample_ids();
            $this->slice['sample'] = (bool) $sample_ids;
            if ( ! $manual_id && ( ! GML_Translation_Queue_Scope::sample_options_current() || ( get_option( static::SAMPLE_OPTION, [] ) && ! $sample_ids ) ) ) {
                $this->slice['exit_reason'] = 'sample_read_failed';
                return;
            }
            // Validate the whole retained sample, including older builds' source pairs.
            // A bad member must not authorize the rest, or affect separate ordinary work.
            $sample = $sample_ids ? GML_Translation_Queue_Scope::sample_status() : [];
            $sample_active = $sample && $sample['valid'] && ! $sample['paused'];
            if ( ! $manual_id && ! $sample_active && ! GML_Translation_Queue_Scope::normal_languages() ) {
                if ( $sample && $sample['reason'] === 'read_failed' ) {
                    $this->slice['exit_reason'] = 'sample_read_failed';
                    return;
                }
                static::unschedule_cron();
                return;
            }
            $this->slice_scope = $this->scope_fingerprint();
            $manual_state_verified = true;
            // Only the current lease owner may recover work left by a crashed worker.
            if ( ! static::recover_processing_rows( $lock_token, $wpdb, $queue_table ) ) {
                $this->slice['exit_reason'] = 'queue_recovery_failed';
                return;
            }
            if ( $manual_id ) {
                $this->slice_job = $job; // Includes local failures before the provider claim.
                $snapshot=GML_Manual_Translation::snapshot($manual_id);
                if (!$snapshot || !GML_Translation_Queue_Scope::matches_source( $snapshot['queue'] )
                    || !hash_equals((string)($job['snapshot']??''),GML_Manual_Translation::token($snapshot))
                    || !in_array($snapshot['queue']['target_lang'],GML_Language_Utils::enabled_local_target_codes(),true)) {
                    $this->slice['exit_reason'] = GML_Manual_Translation::retire_request( $job, 'source_conflict' )
                        ? 'source_conflict' : 'manual_state_unavailable';
                    return;
                }
                if ( GML_Manual_Publish::blocked_hashes( [ $snapshot['queue']['source_hash'] ], null, $snapshot['queue']['source_lang'], $snapshot['queue']['target_lang'] ) ) {
                    // A legacy/racing explicit job must not wait on protection that it
                    // prevents the administrator from finishing. Keep its queue row intact.
                    GML_Manual_Translation::transition( $job, 'failed', [ 'error' => 'manual_publish_protected' ] );
                    $this->slice['exit_reason'] = 'manual_publish_protected';
                    return;
                }
            }

            $normal_languages = GML_Translation_Queue_Scope::normal_languages();
            $enabled_languages = GML_Translation_Queue_Scope::enabled_languages();
            $scopes = [];
            if ( $normal_languages ) {
                $placeholders = implode( ',', array_fill( 0, count( $normal_languages ), '%s' ) );
                $normal_sql = $wpdb->prepare( "target_lang IN ($placeholders)", $normal_languages );
                if ( $sample_ids ) $normal_sql .= ' AND id NOT IN (' . implode( ',', $sample_ids ) . ')';
                $current_scope = class_exists( 'GML_Translation_Readiness' )
                    ? GML_Translation_Readiness::current_queue_scope_sql( 'q' )
                    : '';
                if ( $current_scope !== '' ) $normal_sql .= ' AND ' . $current_scope;
                $scopes[] = '(' . $normal_sql . ')';
            }
            if ( $sample_active && $enabled_languages && $sample['unfinished'] ) {
                $placeholders = implode( ',', array_fill( 0, count( $enabled_languages ), '%s' ) );
                $scopes[] = '(' . $wpdb->prepare( "target_lang IN ($placeholders)", $enabled_languages ) . ' AND id IN (' . implode( ',', $sample['unfinished'] ) . '))';
            }
            if ( $manual_id ) $scopes = [ 'id=' . (int)$manual_id ];
            if ( ! $scopes ) {
                if ( $sample_active ) $this->finish_sample_if_empty( $wpdb, $queue_table, $sample_ids );
                return;
            }
            $current_source = GML_Translation_Queue_Scope::current_source();
            if ( $current_source === '' ) { $this->slice['exit_reason'] = 'source_unavailable'; return; }
            // While inventory rebuilds, old queue rows may still be present.
            // Leave them intact, including any explicitly limited sample scope.
            $scope_sql = $wpdb->prepare( ' AND q.source_lang=%s AND q.target_lang<>q.source_lang', $current_source )
                . ' AND (' . implode( ' OR ', $scopes ) . ')' . GML_Manual_Publish::exclusion_sql( 'q' );
            $limit      = (int) static::BATCH_SIZE;
            $query      = "SELECT q.* FROM $queue_table q
                 WHERE status = 'pending' AND attempts < 3
                 $scope_sql";
            $order      = " ORDER BY target_lang ASC, context_type ASC, priority DESC, created_at ASC, id ASC LIMIT $limit";
            $last_batch = get_option( 'gml_translation_last_batch', [] );
            $last_lang  = is_array( $last_batch ) ? sanitize_key( $last_batch['language'] ?? '' ) : '';
            // Rotate languages within bounded slices under the existing worker lock.
            $items = $last_lang !== ''
                ? $wpdb->get_results( $query . $wpdb->prepare( ' AND target_lang > %s', $last_lang ) . $order )
                : [];
            if ( $last_lang !== '' && $wpdb->last_error !== '' ) {
                $this->slice['exit_reason'] = 'queue_read_failed';
                return;
            }
            if ( ! $items ) {
                $items = $wpdb->get_results( $query . $order );
                if ( $wpdb->last_error !== '' ) {
                    $this->slice['exit_reason'] = 'queue_read_failed';
                    return;
                }
            }
            $this->slice['raw_selected']=count((array)$items);
            if ( class_exists('GML_Page_Work_Scheduler') && ! $sample_ids && ! $manual_id ) {
                $page_items = GML_Page_Work_Scheduler::select_items($scope_sql, $limit);
                if ( $page_items !== null ) $items = $page_items;
            }
            $this->slice['page_selected']=count((array)$items);

            if ( empty( $items ) ) {
                $this->slice['exit_reason']='no_runnable_work';
                if ( $sample && $sample['valid'] ) $this->finish_sample_if_empty( $wpdb, $queue_table, $sample_ids );
                return;
            }

            // Contexts remain separate; the outer run may continue with the next group.
            $first      = reset( $items );
            $this->slice_language=$first->target_lang;
            $first_type = static::api_type( $first->context_type ?? '' );
            $items      = array_values( array_filter( $items, static function( $item ) use ( $first, $first_type ) {
                return $item->source_lang === $first->source_lang && $item->target_lang === $first->target_lang
                    && static::api_type( $item->context_type ?? '' ) === $first_type;
            } ) );
            $this->slice['context_selected']=count($items);
            $unique=[];
            foreach ($items as $item) {
                $key=$item->source_hash.'|'.$item->source_lang.'|'.$item->target_lang.'|'.$item->context_type;
                if (!isset($unique[$key])) $unique[$key]=$item;
            }
            $items=array_values($unique);
            $this->slice['deduplicated']=$this->slice['context_selected']-count($items);
			if ( ! static::renew_process_lock( $lock_token ) ) return;
			$bounded_items = [];
			$input_bytes   = 0;
			$max_item      = class_exists( 'GML_Translator' ) ? GML_Translator::MAX_SOURCE_BYTES : 32768;
			foreach ( $items as $item ) {
				$item_bytes = strlen( (string) $item->source_text );
				if ( $item_bytes > $max_item ) {
					$wpdb->update( $queue_table, [
						'status'        => 'failed',
						'attempts'      => 3,
						'error_message' => GML_Translation_Error::stored_message( [ 'code' => 'source_too_large' ], 'Source segment exceeds the translation size limit.' ),
						'processed_at'  => current_time( 'mysql' ),
					], [ 'id' => (int) $item->id ] );
					continue;
				}
				if ( $bounded_items && $input_bytes + $item_bytes > static::MAX_BATCH_INPUT_BYTES ) {
					break;
				}
				$bounded_items[] = $item;
				$input_bytes += $item_bytes;
			}
			$items = $bounded_items;
            $ids = array_map( static function( $item ) { return (int) $item->id; }, $items );
            $this->slice['exit_reason']='progress';
            if ( empty( $ids ) ) {
                return;
            }
            if ( ! static::renew_process_lock( $lock_token ) ) return;
            // Selection alone does not authorize a provider call. A competing
            // state change or a failed write must not be treated as a claim.
            $claimed = $wpdb->query( "UPDATE $queue_table SET status = 'processing' WHERE status = 'pending' AND attempts < 3 AND id IN (" . implode( ',', $ids ) . ')' );
            if ( $claimed !== count( $ids ) ) {
                if ( $claimed > 0 && static::renew_process_lock( $lock_token ) ) {
                    $this->release_processing_items( $wpdb, $queue_table, $ids );
                }
                $this->slice['exit_reason'] = 'queue_claim_failed';
                return;
            }

            $api        = $this->create_api();
            if ( $manual_id ) {
                $dispatch = GML_Manual_Translation::transition( $job, 'generating', [ 'dispatch'=>wp_generate_uuid4() ] );
                if ( ! $dispatch ) {
                    $this->slice_job = [];
                    if ( static::renew_process_lock( $lock_token ) && GML_Manual_Translation::pending_id_from_storage( $current ) === $manual_id && $current === $job ) {
                        $this->release_processing_items( $wpdb, $queue_table, $ids );
                    }
                    $this->slice['exit_reason'] = 'manual_state_unavailable';
                    return;
                }
                $this->slice_job = $dispatch;
            }
            $translator = $this->create_translator();
            $parser     = $this->create_parser();
            $saved      = false;
            $api_items  = [];
            foreach ( $items as $item ) {
                // Match the same identity required by insert_missing_batch before spending.
                if ( trim( (string) $item->source_text ) === '' || ! hash_equals( md5( $item->source_text ), (string) $item->source_hash ) ) {
                    $this->fail_or_retry_item( $wpdb, $queue_table, $item, 'Queue source does not match its identity. Review the source inventory.', [ 'code' => 'source_mismatch' ] );
                    continue;
                }
                // Recheck TM before spending: legacy duplicate Queue rows may outlive a successful write.
                $existing=$wpdb->get_row($wpdb->prepare("SELECT status FROM {$wpdb->prefix}gml_index WHERE source_hash=%s AND source_lang=%s AND target_lang=%s",$item->source_hash,$item->source_lang,$item->target_lang));
                if ( $wpdb->last_error !== '' ) {
                    if ( static::renew_process_lock( $lock_token ) ) $this->release_processing_items( $wpdb, $queue_table, $ids );
                    $this->slice['exit_reason'] = 'translation_memory_read_failed';
                    return;
                }
                if (!$manual_id && $existing) {
                    if (in_array($existing->status,['auto','manual'],true)) {
                        $wpdb->update($queue_table,['status'=>'completed','processed_at'=>current_time('mysql')],['id'=>(int)$item->id]);
                        $this->slice['skipped']++;
                    } else $this->fail_or_retry_item($wpdb,$queue_table,$item,'Existing translation requires review.',['code'=>'quality_hold']);
                    continue;
                }
                if ( GML_Translation_Text::is_technical_only( $item->source_text ) ) {
                    if ( ! static::renew_process_lock( $lock_token ) ) return;
                    $saved = $this->save_translation_result(
                        $wpdb,
                        $queue_table,
                        $item,
                        (string) $item->source_text,
                        $translator,
                        $parser
                    ) || $saved;
                    continue;
                }
                $api_items[] = $item;
            }
            $items = $api_items;
            $this->slice['provider_items']=count($items);
            if ( empty( $items ) ) {
                if ( $saved ) {
                    static::clear_backoff();
                    static::invalidate_translation_state();
                }
                if ( $sample && $sample['valid'] ) $this->finish_sample_if_empty( $wpdb, $queue_table, $sample_ids );
                return;
            }

            $this->manual_source = $first->source_lang;
            $this->manual_publish_hashes = array_map( static function( $item ) { return $item->source_hash; }, $items );
            if ( GML_Manual_Publish::blocked_hashes( $this->manual_publish_hashes, null, $this->manual_source, $this->slice_language ) ) {
                $this->release_processing_items( $wpdb, $queue_table, $ids );
                $this->slice['exit_reason'] = 'manual_publish_protected';
                return;
            }
            $texts      = array_map( static function( $item ) { return (string) $item->source_text; }, $items );
            $source     = (string) $first->source_lang;
            $target     = (string) $first->target_lang;
            $activity = [ 'token' => $lock_token, 'started' => time(), 'language' => $target ];

            try {
                if ( ! $this->dispatch_current( $lock_token ) ) return;
                update_option( 'gml_translation_last_batch', $activity, false );
                $provider_started=microtime(true);
                $translated = $api->translate_batch( $texts, $source, $target, $first_type );
                $this->slice['provider_ms']+=(int)round((microtime(true)-$provider_started)*1000);
                if ( ! $this->dispatch_current( $lock_token ) ) return;
            } catch ( Throwable $exception ) {
                if (isset($provider_started)) $this->slice['provider_ms']+=(int)round((microtime(true)-$provider_started)*1000);
                if ( ! $this->dispatch_current( $lock_token ) ) return;
                if ($exception instanceof GML_Translation_Worker_Yield) {
                    $this->release_processing_items($wpdb,$queue_table,$ids);
                    $this->slice['exit_reason']=$exception->getMessage();
                    return;
                }
                $diagnostic = static::provider_failure( $api, $exception->getMessage() );
                static::record_provider_failure( $api, $diagnostic, $target, count( $items ) );
                if (in_array($diagnostic['code'],['protected_term','translation_contamination'],true)
                    && method_exists($api,'get_last_error')
                    && isset($api->get_last_error()['item_index'])) {
                    $bad=(int)$api->get_last_error()['item_index'];
                    $this->release_processing_items($wpdb,$queue_table,$ids);
                    if (isset($items[$bad])) $this->fail_or_retry_item($wpdb,$queue_table,$items[$bad],$exception->getMessage(),$diagnostic);
                    return;
                }
                if ( $diagnostic['code'] === 'output_limit' ) {
                    // The provider client has already exhausted its bounded recovery.
                    // Never repeat the same request via fallback or the next cron tick.
                    foreach ( $items as $item ) {
                        $this->fail_or_retry_item( $wpdb, $queue_table, $item, $exception->getMessage(), $diagnostic );
                    }
                    return;
                }
                if ( $diagnostic['category'] === 'transient' ) {
                    $this->release_processing_items( $wpdb, $queue_table, $ids );
                    static::register_backoff( $diagnostic, $api );
                    return;
                }
                if ( static::is_provider_wide_failure( $exception->getMessage(), $api ) ) {
                    if ( $sample_active && array_intersect( $ids, $sample_ids ) ) {
                        $this->restore_sample_as_failed( $wpdb, $queue_table, array_intersect( $ids, $sample_ids ), $exception->getMessage() );
                    }
                    $this->release_processing_items( $wpdb, $queue_table, $ids );
                    static::open_circuit( $exception->getMessage(), [
                        'engine' => method_exists( $api, 'get_engine' ) ? $api->get_engine() : '',
                        'model'  => method_exists( $api, 'get_model' ) ? $api->get_model() : '',
                    ] );
                    return;
                }

                // A malformed batch response can be isolated with at most three
                // single-item calls; all remaining rows return to pending.
                foreach ( $items as $index => $item ) {
                    if ( $index >= static::SINGLE_FALLBACK_LIMIT ) {
                        $this->release_processing_items( $wpdb, $queue_table, [ $item->id ] );
                        continue;
                    }
                    try {
                        if ( ! $this->dispatch_current( $lock_token ) ) return;
                        $single_started=microtime(true);
                        $single = $api->translate_batch( [ $item->source_text ], $source, $target, $first_type );
                        $this->slice['provider_ms']+=(int)round((microtime(true)-$single_started)*1000);
                        if ( ! $this->dispatch_current( $lock_token ) ) return;
                        $saved  = $this->save_translation_result( $wpdb, $queue_table, $item, $single[0] ?? null, $translator, $parser ) || $saved;
                    } catch ( Throwable $single_exception ) {
                        if(isset($single_started)) $this->slice['provider_ms']+=(int)round((microtime(true)-$single_started)*1000);
                        if ( ! $this->dispatch_current( $lock_token ) ) return;
                        if ($single_exception instanceof GML_Translation_Worker_Yield) {
                            $this->release_processing_items($wpdb,$queue_table,$ids);
                            $this->slice['exit_reason']=$single_exception->getMessage();
                            return;
                        }
                        $diagnostic = static::provider_failure( $api, $single_exception->getMessage() );
                        static::record_provider_failure( $api, $diagnostic, $target, 1 );
                        if ( $diagnostic['category'] === 'transient' ) {
                            $this->release_processing_items( $wpdb, $queue_table, $ids );
                            static::register_backoff( $diagnostic, $api );
                            if ( $saved ) static::invalidate_translation_state();
                            return;
                        }
                        if ( static::is_provider_wide_failure( $single_exception->getMessage(), $api ) ) {
                            if ( $sample_active && in_array( (int) $item->id, $sample_ids, true ) ) {
                                $this->restore_sample_as_failed( $wpdb, $queue_table, [ (int) $item->id ], $single_exception->getMessage() );
                            }
                            $this->release_processing_items( $wpdb, $queue_table, $ids );
                            static::open_circuit( $single_exception->getMessage(), [
                                'engine' => method_exists( $api, 'get_engine' ) ? $api->get_engine() : '',
                                'model'  => method_exists( $api, 'get_model' ) ? $api->get_model() : '',
                            ] );
                            return;
                        }
                        $this->fail_or_retry_item( $wpdb, $queue_table, $item, $single_exception->getMessage(), $diagnostic );
                    }
                }
                $translated = null;
            }

            if ( is_array( $translated ) ) {
                foreach ( $items as $index => $item ) {
                    if ( ! static::renew_process_lock( $lock_token ) ) return;
                    $saved = $this->save_translation_result(
                        $wpdb,
                        $queue_table,
                        $item,
                        $translated[ $index ] ?? null,
                        $translator,
                        $parser
                    ) || $saved;
                }
            }

            if ( ! static::renew_process_lock( $lock_token ) ) return;
            if ( $saved ) {
                static::clear_backoff();
                static::invalidate_translation_state();
            }

            if ( $sample && $sample['valid'] ) $this->finish_sample_if_empty( $wpdb, $queue_table, $sample_ids );
        } finally {
            if ( $manual_id && $manual_state_verified && $this->slice_job && GML_Atomic_Option_Lock::is_owner( static::LOCK_OPTION, $lock_token )
                && GML_Manual_Translation::pending_id_from_storage( $current ) === $manual_id && $current === $this->slice_job ) {
                $row=$wpdb->get_row($wpdb->prepare("SELECT status,error_message FROM $queue_table WHERE id=%d",$manual_id));
                if ( $row ) {
                    $terminal = in_array( $row->status, [ 'failed','completed' ], true );
                    GML_Manual_Translation::transition( $current, $terminal ? 'failed' : 'waiting', [ 'error'=>$row->error_message??'' ] );
                    if ( ! $terminal ) static::ensure_scheduled();
                }
            }
            if ( isset( $activity ) && GML_Atomic_Option_Lock::is_owner( static::LOCK_OPTION, $lock_token ) ) {
                $activity['finished'] = time();
                update_option( 'gml_translation_last_batch', $activity, false );
                $metrics = isset( $api ) && method_exists( $api, 'get_request_metrics' ) ? $api->get_request_metrics() : [];
                $context = $this->slice + ['run_id'=>$this->run_id,'language' => $activity['language'], 'items' => count( $ids ?? [] ), 'calls' => count( $metrics )];
                $window=(array)get_option('gml_page_work_window',[]);
                $context['selected_resource']=(int)($window['resource_id']??0);
                $context['selection_reason']=$manual_id?'manual':($sample_ids?'sample':'page_priority');
                if ( isset( $api ) ) {
                    $context['engine'] = method_exists( $api, 'get_engine' ) ? $api->get_engine() : '';
                    $context['model'] = method_exists( $api, 'get_model' ) ? $api->get_model() : '';
                }
                foreach ( [ 'input_tokens', 'output_tokens', 'latency_ms' ] as $field ) {
                    $numbers = array_column( $metrics, $field );
                    if ( array_filter( $numbers, 'is_numeric' ) ) $context[$field] = array_sum( $numbers );
                }
                if ( $metrics ) {
                    $last_metric = end( $metrics );
                    $context['finish_reason'] = $last_metric['finish_reason'] ?? '';
                    $context['max_output_tokens'] = $last_metric['max_output_tokens'] ?? 0;
                }
                GML_Translation_Activity::record( 'batch_finished', $context );
            }
            static::release_process_lock( $lock_token );
            $this->slice_token='';
            // Replace legacy single events after a batch, without waking a paused queue.
            if ( $this->translation_work_enabled() && GML_Translation_Queue_Scope::has_work_scope() && ! static::circuit_is_open() ) static::ensure_scheduled();
        }
    }

    private static function api_type( $context ) {
        $context = trim( (string) $context );
        if ( $context === 'seo_title' ) return 'seo_title';
        if ( $context === 'seo_meta' ) return 'seo';
        return 'text';
    }

    protected static function acquire_process_lock() {
        return GML_Atomic_Option_Lock::acquire( static::LOCK_OPTION, static::LOCK_TTL );
    }

    public static function release_process_lock( $token ) {
        return GML_Atomic_Option_Lock::release( static::LOCK_OPTION, $token );
    }

    protected static function renew_process_lock( $token ) {
        return GML_Atomic_Option_Lock::refresh( static::LOCK_OPTION, $token, static::LOCK_TTL );
    }

    protected static function recover_processing_rows( $token, $wpdb, $table ) {
        if ( ! static::renew_process_lock( $token ) ) return false;
        return false !== $wpdb->query( "UPDATE $table SET status = 'pending' WHERE status = 'processing'" );
    }

    private function finish_sample_if_empty( $wpdb, $table, array $ids ) {
        $remaining = $wpdb->get_var( "SELECT COUNT(*) FROM $table WHERE status IN ('pending','processing') AND attempts < 3 AND id IN (" . implode( ',', $ids ) . ')' );
        if ( $wpdb->last_error !== '' || $remaining === null ) {
            $this->slice['exit_reason'] = 'sample_read_failed';
        } elseif ( (int) $remaining === 0 ) {
            // A slow count may outlive this lease. Never clear a successor's sample.
            if ( ! static::renew_process_lock( $this->slice_token ) || GML_Translation_Queue_Scope::sample_ids() !== $ids || ! GML_Translation_Queue_Scope::sample_options_current() ) {
                $this->slice['exit_reason'] = 'sample_changed';
                return;
            }
            if ( ! GML_Translation_Queue_Scope::finish_sample() ) $this->slice['exit_reason'] = 'sample_write_failed';
        }
    }

    private function release_processing_items( $wpdb, $table, array $ids ) {
        $ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
        if ( $ids ) {
            $wpdb->query( "UPDATE $table SET status = 'pending' WHERE status = 'processing' AND id IN (" . implode( ',', $ids ) . ')' );
        }
    }

    private function restore_sample_as_failed( $wpdb, $table, array $ids, $message ) {
        $ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
        if ( ! $ids ) return;
        $wpdb->query( $wpdb->prepare(
            "UPDATE $table SET status = 'failed', attempts = 3, error_message = %s, processed_at = %s
             WHERE status IN ('pending','processing') AND id IN (" . implode( ',', $ids ) . ')',
            GML_Translation_Error::stored_message( [], $message ),
            current_time( 'mysql' )
        ) );
    }

    private function save_translation_result( $wpdb, $table, $item, $translated, $translator, $parser ) {
        if ( ! is_string( $translated ) || trim( $translated ) === '' ) {
            $this->fail_or_retry_item( $wpdb, $table, $item, 'Empty translation result', [ 'code' => 'empty_result' ] );
            return false;
        }
        if ( ! $parser->verify_brand_protection( $item->source_text, $translated ) ) {
            $this->fail_or_retry_item( $wpdb, $table, $item, 'Protected brand term changed or was removed', [ 'code' => 'protected_term' ] );
            return false;
        }
        try {
            // The dispatch mode is fixed before I/O. An expired explicit request
            // must never be treated as permission for an ordinary automatic write.
            $manual = $this->slice_manual > 0;
            if ( $manual ) {
                $dispatch = $this->slice_job;
                $this->slice_job = []; // A returned result must never become a retryable waiting job.
                $saved = $this->slice_manual === (int) $item->id && GML_Manual_Translation::accept_result( $item, $translated, $candidate_only, $dispatch );
                if ( ! $saved ) {
                    // A failed CAS can mean a successor already owns this ID.
                    // Do not rewrite its queue row through the generic retry path.
                    GML_Manual_Translation::retire_request( $dispatch, 'manual_conflict' );
                    $this->slice['failed']++;
                    $this->slice['exit_reason']='item_failure';
                    return false;
                }
            } else {
                $ledger = GML_Translation_Memory::insert_missing_batch([[
                    'source_hash'=>$item->source_hash,'source_text'=>$item->source_text,
                    'source_lang'=>$item->source_lang,'target_lang'=>$item->target_lang,
                    'translated_text'=>$translated,'context_type'=>$item->context_type,'status'=>'auto',
                ]]);
                $saved = is_array($ledger) && !empty($ledger['committed']);
                if ($saved && !empty($ledger['skipped']) && ($ledger['items'][0]['existing_status']??'')==='pending') {
                    $this->fail_or_retry_item($wpdb,$table,$item,'Existing translation is held; explicit review is required.',['code'=>'quality_hold']);
                    return false;
                }
            }
            if ( $saved !== true ) {
                throw new RuntimeException( 'Translation index write failed' );
            }
            if ( $manual && $candidate_only ) return true;
            // Count committed TM changes even if the subsequent queue write fails.
            $this->slice['saved']+=(int)($manual ? 1 : ($ledger['inserted']??0));
            $this->slice['skipped']+=(int)($manual ? 0 : ($ledger['skipped']??0));
            if ( ! $manual && false === $wpdb->update( $table, [
                'status'       => 'completed',
                'processed_at' => current_time( 'mysql' ),
                'error_message'=> null,
            ], [ 'id' => $item->id ] ) ) {
                throw new RuntimeException( 'Translation queue update failed' );
            }
            if (class_exists('GML_Manual_Translation')) GML_Manual_Translation::resolve_asset_failures($item);
            return true;
        } catch ( Throwable $exception ) {
            unset( $exception );
            if ( isset( $dispatch ) ) {
                GML_Manual_Translation::retire_request( $dispatch, 'local_save_failed' );
                $this->slice['failed']++;
                $this->slice['exit_reason']='item_failure';
            } else {
                $this->fail_or_retry_item( $wpdb, $table, $item, 'Local translation save failed', [ 'code' => 'local_save_failed' ] );
            }
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				error_log( 'GML: Local translation save failed for queue item #' . (int) $item->id . '.' );
			}
            return false;
        }
    }

    private function fail_or_retry_item( $wpdb, $table, $item, $message, array $error = [] ) {
        $attempts = (int) $item->attempts + 1;
        $terminal=in_array($error['code']??'',['source_mismatch','manual_conflict','output_limit','protected_term','quality_hold','format_integrity','translation_contamination'],true);
        $updated = $wpdb->update( $table, [
            'status'        => $attempts >= 3 || $terminal ? 'failed' : 'pending',
            'attempts'      => $attempts,
            'error_message' => GML_Translation_Error::stored_message( $error, $message ),
            'processed_at'  => current_time( 'mysql' ),
        ], [ 'id' => $item->id ] );
        $this->slice['failed']++;
        $this->slice['exit_reason']='item_failure';
        if ($updated!==false) GML_Translation_Error::store_diagnostic($item,$error);
        $failure = GML_Translation_Error::classify( $error, $message );
        GML_Translation_Activity::record( 'item_error', $failure + [
            'queue_id' => (int) $item->id, 'source_hash' => $item->source_hash,
            'language' => $item->target_lang, 'context' => $item->context_type,
            'attempts' => $attempts,
        ] );
        if ( $updated === false && $this->slice_manual && $this->slice_job ) {
            // Do not let finally turn a failed terminal write into another paid dispatch.
            $dispatch = $this->slice_job;
            $this->slice_job = [];
            GML_Manual_Translation::retire_request( $dispatch, 'local_save_failed' );
        }
        if ( $updated === false && ( $error['code'] ?? '' ) === 'output_limit' ) {
            // Cron has no administrator; the internal circuit performs the pause.
            static::open_circuit( 'Local terminal failure could not be saved; translation remains paused.' );
            throw new RuntimeException( 'Local terminal failure persistence failed.' );
        }
        return $updated !== false;
    }

    private static function safe_error_message( $message ) {
        $message = class_exists( 'GML_AI_HTTP_Transport' )
            ? GML_AI_HTTP_Transport::redact( $message )
            : sanitize_text_field( $message );
        return function_exists( 'mb_substr' ) ? mb_substr( $message, 0, 500 ) : substr( $message, 0, 500 );
    }

    public static function get_queue_stats() {
        global $wpdb;
        $table = $wpdb->prefix . 'gml_queue';
        $stats = [];
        foreach ( [ 'pending', 'processing', 'completed', 'failed' ] as $status ) {
            $stats[ $status ] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $table WHERE status = %s", $status ) );
        }
        $stats['total'] = array_sum( $stats );
        return $stats;
    }

    public static function clear_completed( $days_old = 7 ) {
        global $wpdb;
        $table    = $wpdb->prefix . 'gml_queue';
        $days_old = max( 1, min( 365, (int) $days_old ) );
        return (int) $wpdb->query( $wpdb->prepare(
            "DELETE q FROM $table q WHERE q.status = 'completed' AND q.processed_at < DATE_SUB(NOW(), INTERVAL %d DAY)",
            $days_old
        ) . GML_Manual_Holds::maintenance_sql() );
    }

    public static function retry_failed( $lang = '', $limit = null, &$snapshot = null ) {
        $snapshot = '';
        if ( $lang === '' ) return 0;
        $token = static::acquire_process_lock();
        if ( ! $token ) return 0;
        try {
            global $wpdb;
            // The worker and competing retry requests must see one paused sample
            // before any failed row becomes available for processing.
            foreach ( [ static::SAMPLE_OPTION, static::CIRCUIT_OPTION, GML_Translation_Queue_Scope::NORMAL_OPTION,
                GML_Translation_Queue_Scope::SAMPLE_PAUSED_OPTION, 'gml_translation_paused', 'gml_source_lang', 'gml_languages' ] as $key ) {
                wp_cache_delete( $key, 'options' );
            }
            wp_cache_delete( 'alloptions', 'options' );
            wp_cache_delete( 'notoptions', 'options' );
            $source = GML_Translation_Queue_Scope::current_source();
            if ( $source === '' || $source === $lang || static::circuit_is_open() || get_option( static::SAMPLE_OPTION, [] )
                || ! GML_Translation_Queue_Scope::sample_options_current() || ! in_array( $lang, GML_Translation_Queue_Scope::enabled_languages(), true ) ) return 0;

            $table = $wpdb->prefix . 'gml_queue';
            // A candidate awaiting review has a valid TM row by design. Never
            // reconcile it away or retry it as an ordinary translation failure.
            $pair = $wpdb->prepare( "q.source_lang=%s AND q.target_lang=%s AND q.source_lang<>q.target_lang
                AND LOCATE('[candidate_ready]',COALESCE(q.error_message,''))<>1", $source, $lang );
            if ( false === static::reconcile_resolved_failures( $pair ) ) return 0;
            $limit = max( 1, min( static::RETRY_LIMIT, null === $limit ? static::RETRY_LIMIT : (int) $limit ) );
            $scope = class_exists( 'GML_Translation_Readiness' ) ? GML_Translation_Readiness::current_queue_scope_sql( 'q' ) : '';
            $scope = ( $scope !== '' ? ' AND ' . $scope : '' ) . GML_Manual_Publish::exclusion_sql( 'q' );
            $ids = $wpdb->get_col( "SELECT q.id FROM $table q WHERE q.status='failed' AND $pair$scope
                ORDER BY priority DESC, created_at ASC, id ASC LIMIT $limit" );
            if ( $wpdb->last_error !== '' || ! $ids || ! static::renew_process_lock( $token ) ) return 0;
            $ids = array_map( 'intval', $ids );

            $normal = (int) ( ! get_option( 'gml_translation_paused', false ) && GML_Translation_Queue_Scope::normal_enabled() );
            update_option( GML_Translation_Queue_Scope::NORMAL_OPTION, $normal, false );
            update_option( GML_Translation_Queue_Scope::SAMPLE_PAUSED_OPTION, 1, false );
            if ( (int) get_option( GML_Translation_Queue_Scope::NORMAL_OPTION, -1 ) !== $normal
                || ! get_option( GML_Translation_Queue_Scope::SAMPLE_PAUSED_OPTION, false ) ) return 0;
            update_option( static::SAMPLE_OPTION, $ids, false );
            if ( GML_Translation_Queue_Scope::sample_ids() !== $ids || ! GML_Translation_Queue_Scope::sample_options_current() || ! static::renew_process_lock( $token ) ) return 0;

            $updated = $wpdb->query( "UPDATE $table q SET status='pending', attempts=0, error_message=NULL
                WHERE q.status='failed' AND $pair AND q.id IN (" . implode( ',', $ids ) . ')' );
            if ( ! $updated ) {
                if ( static::renew_process_lock( $token ) ) delete_option( static::SAMPLE_OPTION );
                return 0;
            }
            static::clear_readiness_cache();
            $registered = GML_Translation_Queue_Scope::sample_status();
            if ( ! $registered['valid'] || $registered['remaining'] !== (int) $updated ) return 0;
            $snapshot = $registered['snapshot'];
            return (int) $updated;
        } finally {
            static::release_process_lock( $token );
        }
    }

    public static function circuit_is_open() {
        return is_array( get_option( static::CIRCUIT_OPTION, false ) );
    }

    public static function get_circuit_breaker() {
        $value = get_option( static::CIRCUIT_OPTION, false );
        return is_array( $value ) ? $value : [];
    }

    public static function open_circuit( $message, array $context = [] ) {
        $failure = GML_Translation_Error::classify( [], $message );
        update_option( static::CIRCUIT_OPTION, [
            'opened_at' => current_time( 'mysql' ),
            'message'   => static::safe_error_message( $message ),
            'code'      => $failure['code'],
            'category'  => $failure['category'],
            'engine'    => sanitize_key( $context['engine'] ?? '' ),
            'model'     => sanitize_text_field( $context['model'] ?? '' ),
        ], false );
        update_option( 'gml_translation_paused', true, false );
        update_option( 'gml_translation_pause_reason', [ 'code' => 'provider_configuration', 'at' => time() ], false );
        GML_Translation_Activity::record( 'provider_paused', $context + $failure );
        // Keep the retry IDs isolated after an error; normal Start All must not absorb them.
        update_option( GML_Translation_Queue_Scope::SAMPLE_PAUSED_OPTION, 1, false );
        static::clear_readiness_cache();
        static::unschedule_cron();
    }

    public static function clear_circuit_breaker() {
        $cleared = static::circuit_is_open() || (bool) get_option( static::BACKOFF_OPTION, false );
        if ( static::circuit_is_open() ) delete_option( static::CIRCUIT_OPTION );
        static::clear_backoff();
        update_option( static::FAILURE_ACK_OPTION, [
            'count' => static::failed_count(),
            'at'    => current_time( 'mysql' ),
        ], false );
        // A successful connection test neither stops running work nor resumes a pause.
        GML_Translation_Activity::record( 'connection_verified', [ 'actor' => get_current_user_id() ] );
        static::clear_readiness_cache();
        return $cleared;
    }

    public static function maybe_open_for_existing_failures() {
        // Kept for old adapters. Stored/content failures do not prove a live outage.
        return static::circuit_is_open();
    }

    private static function failed_count() {
        global $wpdb;
        return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}gml_queue WHERE status = 'failed'" );
    }

    public static function is_provider_wide_failure( $message, $provider = null ) {
        $failure = static::provider_failure( $provider, $message );
        if ( $failure['category'] === 'configuration' ) return true;

        $message = strtolower( (string) $message );
        if ( $message === '' || strpos( $message, 'prompt blocked:' ) !== false ) return false;
        foreach ( [
            'api key not configured', ' api error:', 'unauthorized',
            'forbidden', 'authentication', 'invalid api key', 'model not found',
            'model is no longer available',
        ] as $pattern ) {
            if ( strpos( $message, $pattern ) !== false ) return true;
        }
        return false;
    }

    public static function language_is_index_ready( $lang ) {
        return class_exists( 'GML_Translation_Readiness' )
            && GML_Translation_Readiness::language_is_index_ready( $lang );
    }

    public static function get_failure_summary( $lang = '', $limit = 5 ) {
        global $wpdb;
        $table = $wpdb->prefix . 'gml_queue';
        $limit = max( 1, min( 10, (int) $limit ) );
        $where = "WHERE q.status = 'failed'";
        if ( $lang !== '' ) {
            $where .= $wpdb->prepare( ' AND q.target_lang = %s', sanitize_key( $lang ) );
        }
        $rows = $wpdb->get_results(
            "SELECT q.error_message, COUNT(*) AS item_count FROM $table q $where
             GROUP BY q.error_message ORDER BY item_count DESC LIMIT 100"
        );
        return static::group_failure_summary( $rows, $limit );
    }

    /** Current, unresolved failure reasons for administration and recovery. */
    public static function get_actionable_failure_summary( $lang = '', $limit = 5 ) {
        $scope = class_exists( 'GML_Translation_Readiness' )
            ? GML_Translation_Readiness::current_queue_scope_sql( 'q' )
            : '';
        if ( $scope === '' ) return static::get_failure_summary( $lang, $limit );

        global $wpdb;
        $table = $wpdb->prefix . 'gml_queue';
        $limit = max( 1, min( 10, (int) $limit ) );
        $where = "WHERE q.status='failed' AND $scope";
        if ( $lang !== '' ) {
            $where .= $wpdb->prepare( ' AND q.target_lang=%s', sanitize_key( $lang ) );
        }
        $rows = $wpdb->get_results(
            "SELECT q.error_message,COUNT(*) AS item_count FROM $table q $where
             GROUP BY q.error_message ORDER BY item_count DESC LIMIT 100"
        );
        return static::group_failure_summary( $rows, $limit );
    }

    private static function group_failure_summary( $rows, $limit ) {
        $groups = [];
        foreach ( (array) $rows as $row ) {
            $failure = GML_Translation_Error::classify( [], $row->error_message );
            $code = $failure['code'];
            if ( ! isset( $groups[ $code ] ) ) {
                $groups[ $code ] = (object) [
                    'error_code' => $code, 'category' => $failure['category'],
                    'error_message' => GML_Translation_Error::label( $code ), 'item_count' => 0,
                ];
            }
            $groups[ $code ]->item_count += (int) $row->item_count;
        }
        usort( $groups, static function( $a, $b ) { return $b->item_count <=> $a->item_count; } );
        return array_slice( $groups, 0, $limit );
    }

    public static function get_failure_counts() {
        $failed = static::failed_count();
        $ack = get_option( static::FAILURE_ACK_OPTION, 0 );
        if ( is_array( $ack ) && ! empty( $ack['at'] ) ) {
            global $wpdb;
            $table = $wpdb->prefix . 'gml_queue';
            $new = (int) $wpdb->get_var( $wpdb->prepare(
                "SELECT COUNT(*) FROM $table WHERE status='failed' AND processed_at >= %s",
                sanitize_text_field( $ack['at'] )
            ) );
            $acknowledged = max( 0, $failed - $new );
        } else {
            $acknowledged = min( $failed, max( 0, (int) $ack ) );
        }
        return [ 'total' => $failed, 'acknowledged' => $acknowledged, 'new' => max( 0, $failed - $acknowledged ) ];
    }

    /**
     * Failures eligible for retry and safety accounting on the current site.
     * Historical rows remain stored and visible through get_failure_counts().
     */
    public static function get_actionable_failure_counts() {
        $scope = class_exists( 'GML_Translation_Readiness' )
            ? GML_Translation_Readiness::current_queue_scope_sql( 'q' )
            : '';
        if ( $scope === '' ) return static::get_failure_counts();

        $cached = wp_cache_get( 'gml_actionable_failure_counts', 'gml_translate' );
        if ( is_array( $cached ) ) return $cached;

        global $wpdb;
        $table = $wpdb->prefix . 'gml_queue';
        $failed = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $table q WHERE q.status='failed' AND $scope" );
        $ack = get_option( static::FAILURE_ACK_OPTION, 0 );
        if ( is_array( $ack ) && ! empty( $ack['at'] ) ) {
            $new = (int) $wpdb->get_var( $wpdb->prepare(
                "SELECT COUNT(*) FROM $table q WHERE q.status='failed' AND q.processed_at >= %s AND $scope",
                sanitize_text_field( $ack['at'] )
            ) );
            $acknowledged = max( 0, $failed - $new );
        } else {
            $acknowledged = min( $failed, max( 0, (int) $ack ) );
        }
        $counts = [ 'total' => $failed, 'acknowledged' => $acknowledged, 'new' => max( 0, $failed - $acknowledged ) ];
        wp_cache_set( 'gml_actionable_failure_counts', $counts, 'gml_translate', 60 );
        return $counts;
    }

    public static function get_failure_details( $lang = '', $limit = 20 ) {
        global $wpdb;
        $table = $wpdb->prefix . 'gml_queue';
        $limit = max( 1, min( 50, (int) $limit ) );
        $where = "WHERE status='failed'";
        if ( $lang !== '' ) $where .= $wpdb->prepare( ' AND target_lang=%s', sanitize_key( $lang ) );
        $rows = $wpdb->get_results( "SELECT id, source_text, target_lang, context_type, attempts, error_message, created_at, processed_at FROM $table $where ORDER BY COALESCE(processed_at,created_at) DESC, id DESC LIMIT $limit" );
        foreach ( (array) $rows as $row ) {
            $failure = GML_Translation_Error::classify( [], $row->error_message );
            $row->error_code = $failure['code'];
            $row->error_label = GML_Translation_Error::label( $failure['code'] );
            $row->category = $failure['category'];
            $row->safe_message = $failure['message'];
        }
        return $rows;
    }

    public static function get_backoff() {
        $value = get_option( static::BACKOFF_OPTION, [] );
        return is_array( $value ) ? $value : [];
    }

    public static function backoff_is_active() {
        $value = static::get_backoff();
        if ( ! $value || (int) ( $value['until'] ?? 0 ) <= time() ) {
            if ( $value ) static::clear_backoff();
            return false;
        }
        return true;
    }

    private static function register_backoff( array $failure, $provider ) {
        $previous = static::get_backoff();
        $count = ( $previous['code'] ?? '' ) === $failure['code'] ? min( 8, (int) ( $previous['count'] ?? 0 ) + 1 ) : 1;
        $base = max( $failure['retry_after'], min( 3600, 60 * ( 2 ** ( $count - 1 ) ) ) );
        $delay = min( 3600, $base + wp_rand( 0, min( 30, max( 1, (int) floor( $base / 4 ) ) ) ) );
        update_option( static::BACKOFF_OPTION, [
            'code' => $failure['code'], 'message' => $failure['message'], 'count' => $count, 'until' => time() + $delay,
            'engine' => is_object( $provider ) && method_exists( $provider, 'get_engine' ) ? sanitize_key( $provider->get_engine() ) : '',
            'model' => is_object( $provider ) && method_exists( $provider, 'get_model' ) ? sanitize_text_field( $provider->get_model() ) : '',
        ], false );
        GML_Translation_Activity::record( 'provider_waiting', static::get_backoff() + $failure );
    }

    private static function record_provider_failure( $provider, array $failure, $language, $items ) {
        GML_Translation_Activity::record( 'provider_error', $failure + [
            'language' => $language, 'items' => $items,
            'engine' => method_exists( $provider, 'get_engine' ) ? $provider->get_engine() : '',
            'model' => method_exists( $provider, 'get_model' ) ? $provider->get_model() : '',
        ] );
    }

    private static function clear_backoff() {
        delete_option( static::BACKOFF_OPTION );
    }

    private static function provider_failure( $provider, $message ) {
        $error = is_object( $provider ) && method_exists( $provider, 'get_last_error' ) ? $provider->get_last_error() : [];
        $failure=GML_Translation_Error::classify( $error, $message );
        if ($failure['code']==='protected_term' && isset($error['diagnostic'])) $failure['diagnostic']=$error['diagnostic'];
        return $failure;
    }

    private static function invalidate_translation_state() {
        if ( class_exists( 'GML_Page_Cache' ) ) GML_Page_Cache::invalidate();
        static::clear_readiness_cache();
    }

    private static function reconcile_resolved_failures( $where ) {
        global $wpdb;
        $queue = $wpdb->prefix . 'gml_queue';
        $index = $wpdb->prefix . 'gml_index';
        $updated = $wpdb->query(
            "UPDATE $queue q INNER JOIN $index i
             ON i.source_hash=q.source_hash AND i.source_lang=q.source_lang AND i.target_lang=q.target_lang
             SET q.status='completed', q.error_message=NULL, q.processed_at=NOW()
             WHERE q.status='failed' AND $where AND i.status IN ('auto','manual')" . GML_Manual_Holds::maintenance_sql()
        );
        if ( $updated ) static::clear_readiness_cache();
        return $updated;
    }

    public static function clear_readiness_cache( $lang = '' ) {
        unset( $lang );
        wp_cache_delete( 'gml_actionable_failure_counts', 'gml_translate' );
        if ( class_exists( 'GML_Translation_Readiness' ) ) {
            GML_Translation_Readiness::clear_cache();
        }
    }
}
