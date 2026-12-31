<?php
/** Explicit one-item requests use the existing queue worker and its lease. */
if (!defined('ABSPATH')) exit;
final class GML_Manual_Translation {
    const JOB = 'gml_manual_translation_job';

    public static function snapshot($id,$locking=false) {
        global $wpdb;
        $queue=$wpdb->get_row($wpdb->prepare("SELECT id,source_hash,source_text,source_lang,target_lang,context_type FROM {$wpdb->prefix}gml_queue WHERE id=%d".($locking?' FOR UPDATE':''),(int)$id),ARRAY_A);
        if(!$queue || !hash_equals(md5($queue['source_text']),$queue['source_hash'])) return [];
        $m=GML_Resource_Manifest_Store::manifest_table();
        $s=GML_Resource_Manifest_Store::relation_table();
        $refs=$wpdb->get_results($wpdb->prepare("SELECT DISTINCT m.id,m.resource_key,m.manifest_generation,m.manifest_fingerprint,m.global_generation,m.discovery_state
            FROM $m m INNER JOIN $s s ON s.resource_id=m.id AND s.manifest_generation=m.manifest_generation
            WHERE s.source_hash=%s ORDER BY m.id".($locking?' FOR UPDATE':''),$queue['source_hash']),ARRAY_A);
        if(!$refs || $wpdb->last_error!=='') return [];
        // A provider round trip can outlive the global inventory version cached by WordPress.
        $generation = $wpdb->get_var( $wpdb->prepare(
            "SELECT option_value FROM {$wpdb->options} WHERE option_name=%s" . ( $locking ? ' FOR UPDATE' : '' ),
            GML_Resource_Manifest_Manager::GLOBAL_OPTION
        ) );
        if ( $wpdb->last_error !== '' || ( $generation !== null && ! self::valid_integer( $generation ) ) ) return [];
        foreach ( $refs as $ref ) {
            if ( $ref['discovery_state'] !== 'complete' || (int) $ref['global_generation'] !== max( 1, (int) $generation ) ) return [];
        }
        $tm=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}gml_index WHERE source_hash=%s AND source_lang=%s AND target_lang=%s".($locking?' FOR UPDATE':''),$queue['source_hash'],$queue['source_lang'],$queue['target_lang']),ARRAY_A);
        if($wpdb->last_error!=='') return [];
        return ['queue'=>$queue,'resources'=>$refs,'tm'=>$tm];
    }

    /** Read-only existing-asset impact; capped safely, never a scan or cache write. */
    public static function editor_snapshot( $id, $locking = false ) {
        global $wpdb;
        if ( ! current_user_can( 'manage_options' ) || ! GML_Resource_Manifest_Store::tables_ready() ) return [];
        $tm = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}gml_index WHERE id=%d" . ( $locking ? ' FOR UPDATE' : '' ), (int) $id ), ARRAY_A );
        if ( ! $tm || ! hash_equals( md5( $tm['source_text'] ), $tm['source_hash'] ) ) return [];
        $m = GML_Resource_Manifest_Store::manifest_table(); $s = GML_Resource_Manifest_Store::relation_table();
        $refs = $wpdb->get_results( $wpdb->prepare( "SELECT m.id,m.resource_key,m.manifest_generation,m.manifest_fingerprint,m.global_generation,m.discovery_state,m.source_revision,s.context_type,s.context_key
            FROM $m m INNER JOIN $s s ON s.resource_id=m.id AND s.manifest_generation=m.manifest_generation
            WHERE s.source_hash=%s ORDER BY m.id LIMIT 1001" . ( $locking ? ' FOR UPDATE' : '' ), $tm['source_hash'] ), ARRAY_A );
        if ( $wpdb->last_error !== '' || count( (array) $refs ) > 1000 ) return [];
        // Read current DB configuration, including inside a mutation transaction.
        $config = $wpdb->get_results( $wpdb->prepare( "SELECT option_name,option_value FROM {$wpdb->options} WHERE option_name IN (%s,%s,%s) ORDER BY option_name" . ( $locking ? ' FOR UPDATE' : '' ),
            GML_Resource_Manifest_Manager::GLOBAL_OPTION, 'gml_source_lang', 'gml_languages' ), ARRAY_A );
        if ( $wpdb->last_error !== '' ) return [];
        return [ 'tm' => $tm, 'resources' => (array) $refs, 'configuration' => $config ];
    }

    /** Validate the preview again under the existing M/R/S + TM transaction. */
    public static function editor_guard( $id, $expected ) {
        return static function() use ( $id, $expected ) {
            $snapshot = self::editor_snapshot( $id, true );
            return $snapshot && is_string( $expected ) && hash_equals( self::token( $snapshot ), $expected );
        };
    }

    public static function token(array $snapshot) { return hash('sha256',wp_json_encode($snapshot)); }
    public static function job() { return (array)get_option(self::JOB,[]); }
    public static function pending_id() {
        $job=self::job();
        return in_array($job['state']??'',['accepted','generating','waiting'],true) && ($job['expires']??0)>time() ? (int)($job['id']??0) : 0;
    }
    private static function valid_integer( $value ) {
        return is_int( $value ) || ( is_string( $value ) && (string) (int) $value === $value );
    }

    /** Read accepted work after acquiring the provider lease; request caches may be stale. */
    public static function pending_id_from_storage( &$job = null ) {
        $job = [];
        global $wpdb;
        $raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name=%s", self::JOB ) );
        if ( $wpdb->last_error !== '' ) return new WP_Error( 'manual_job_read', 'The current explicit AI request could not be read safely.' );
        if ( $raw === null ) return 0;
        $job = @unserialize( $raw, [ 'allowed_classes' => false ] );
        if ( ! is_array( $job ) ) return new WP_Error( 'manual_job_read', 'The current explicit AI request metadata is unreadable.' );
        if ( ! in_array( $job['state'] ?? '', [ 'accepted', 'generating', 'waiting' ], true ) ) return 0;
        if ( ! self::valid_integer( $job['id'] ?? null ) || ! self::valid_integer( $job['expires'] ?? null ) || (int) $job['id'] < 1 ) {
            return new WP_Error( 'manual_job_read', 'The current explicit AI request metadata is incomplete.' );
        }
        return (int) $job['expires'] > time() ? (int) $job['id'] : 0;
    }
    /** Under the worker lease, close stale explicit work before its id can enter ordinary selection. */
    public static function retire_request( array $job, $reason ) {
        global $wpdb;
        $next = array_merge( $job, [ 'state'=>'failed', 'error'=>$reason, 'updated_at'=>time() ] );
        // Change both records in one statement. A failed write leaves the old
        // job as the fence, including across a subsequent request for another id.
        $changed = $wpdb->query( $wpdb->prepare(
            "UPDATE {$wpdb->options} o LEFT JOIN {$wpdb->prefix}gml_queue q
                ON q.id=%d AND q.status IN ('pending','processing')
             SET o.option_value=%s, q.status='failed', q.attempts=3, q.error_message=%s, q.processed_at=%s
             WHERE o.option_name=%s AND BINARY o.option_value=BINARY %s",
            (int) $job['id'], maybe_serialize( $next ),
            $reason === 'manual_interrupted'
                ? '[manual_interrupted] Previous provider outcome unknown. Review before retrying.'
                : '[manual_conflict] Explicit request expired, changed or could not be saved. Review before retrying.',
            current_time( 'mysql' ), self::JOB, maybe_serialize( $job )
        ) );
        if ( ! $changed ) return false;
        wp_cache_delete( self::JOB, 'options' );
        wp_cache_delete( 'alloptions', 'options' );
        return true;
    }

    public static function leased_request( &$job = null ) {
        $pending = self::pending_id_from_storage( $job );
        if ( is_wp_error( $pending ) ) return $pending;
        // A new owner cannot tell whether the previous provider received an
        // interrupted dispatch. Require review instead of submitting it again.
        if ( $pending && ( $job['state'] ?? '' ) === 'generating' ) {
            if ( ! self::retire_request( $job, 'manual_interrupted' ) ) {
                return new WP_Error( 'manual_job_write', 'The interrupted explicit request could not be closed safely.' );
            }
            return 0;
        }
        if ( $pending === 0 && in_array( $job['state'] ?? '', [ 'accepted', 'generating', 'waiting' ], true ) ) {
            if ( ! self::retire_request( $job, 'manual_expired' ) ) {
                return new WP_Error( 'manual_job_write', 'The expired explicit request could not be closed safely.' );
            }
        }
        return $pending;
    }

    private static function transaction_available() {
        global $wpdb;
        $engine = $wpdb->get_var( $wpdb->prepare(
            'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=%s AND TABLE_NAME=%s', DB_NAME, $wpdb->prefix . 'gml_queue'
        ) );
        return strtoupper( (string) $engine ) === 'INNODB' && GML_Resource_Approval::transaction_health( true )['ready']
            && (string) $wpdb->get_var( 'SELECT @@in_transaction' ) === '0';
    }

    public static function request($id,$expected) {
        if(!current_user_can('manage_options')) return new WP_Error('forbidden','Permission denied.');
        if(!GML_Translation_State::multilingual_enabled() || !GML_Translation_State::ai_available()) return new WP_Error('ai_disabled','AI translation is disabled or its key is unavailable.');
        if(GML_Queue_Processor::circuit_is_open()) return new WP_Error('provider_circuit','Test and repair the provider configuration first.');
        $lock=GML_Atomic_Option_Lock::acquire(GML_Queue_Processor::LOCK_OPTION,30);
        if(!$lock) return new WP_Error('worker_busy','A worker request is already running. Retry when it finishes.');
        try {
            $pending = self::leased_request( $previous );
            if ( is_wp_error( $pending ) ) return $pending;
            if ( $pending ) return new WP_Error('manual_busy','Another explicit item is being processed.');
            $snapshot=self::snapshot($id);
            if(!$snapshot || !GML_Translation_Queue_Scope::matches_source( $snapshot['queue'] )
                || !hash_equals(self::token($snapshot),(string)$expected)) return new WP_Error('source_conflict','The source or translation changed. Refresh and review it again.');
            if ( GML_Manual_Publish::blocked_hashes( [ $snapshot['queue']['source_hash'] ], null, $snapshot['queue']['source_lang'], $snapshot['queue']['target_lang'] ) ) return new WP_Error( 'manual_publish_protected', 'This source is protected for manual publishing. No AI request was created.' );
            if(($previous['requested_at']??0)>time()-30) return new WP_Error('rate_limited','Wait 30 seconds before another explicit request.');
            if(!in_array($snapshot['queue']['target_lang'],GML_Language_Utils::enabled_local_target_codes(),true)) return new WP_Error('language_disabled','This local language is disabled.');
            global $wpdb;
            if ( ! self::transaction_available() ) return new WP_Error('transaction_unavailable','Transactional storage is required.');
            if ( ! GML_Queue_Processor::ensure_scheduled() ) {
                return new WP_Error( 'schedule_failed', 'WordPress could not schedule this request. The queue item was not changed.' );
            }
            if($wpdb->query('START TRANSACTION')===false) return new WP_Error('transaction_unavailable','Could not begin the request.');
            $fresh=self::snapshot($id,true);
            if(!$fresh || !hash_equals((string)$expected,self::token($fresh)) || ! self::pair_current( $fresh )
                || ! GML_Atomic_Option_Lock::refresh( GML_Queue_Processor::LOCK_OPTION, $lock, 30 ) ) {
                $wpdb->query('ROLLBACK');
                return new WP_Error('source_conflict','The source or translation changed. Refresh and review it again.');
            }
            $saved=$wpdb->update($wpdb->prefix.'gml_queue',['status'=>'pending','attempts'=>0,'priority'=>1000],['id'=>(int)$id]);
            if($saved===false) { $wpdb->query('ROLLBACK'); return new WP_Error('queue_write','The request could not be saved.'); }
            $job=['id'=>(int)$id,'state'=>'accepted','request_id'=>wp_generate_uuid4(),'snapshot'=>$expected,'requested_at'=>time(),'expires'=>time()+1800,'actor'=>get_current_user_id()];
            $written=$wpdb->query($wpdb->prepare("INSERT INTO {$wpdb->options} (option_name,option_value,autoload) VALUES (%s,%s,'no') ON DUPLICATE KEY UPDATE option_value=VALUES(option_value),autoload='no'",self::JOB,maybe_serialize($job)));
            if($written===false || $wpdb->query('COMMIT')===false) {
                $wpdb->query('ROLLBACK');
                return new WP_Error('job_write','The request could not be recorded.');
            }
            wp_cache_delete(self::JOB,'options');
            wp_cache_delete('notoptions','options');
            wp_cache_delete('alloptions','options');
            wp_schedule_single_event(time()+1,GML_Queue_Processor::CRON_HOOK);
            GML_Translation_Activity::record('manual_requested',['queue_id'=>(int)$id,'actor'=>get_current_user_id()]);
            return ['id'=>(int)$id,'state'=>'accepted','request_id'=>$job['request_id']];
        } finally { GML_Atomic_Option_Lock::release(GML_Queue_Processor::LOCK_OPTION,$lock); }
    }

    /** Retained for integrations using the previous helper. */
    public static function set_state( $id, $state, array $extra = [] ) {
        $job = self::job();
        if ( (int) ( $job['id'] ?? 0 ) === (int) $id ) self::transition( $job, $state, $extra );
    }

    /** A queue ID can be reused. Advance only the exact job read under the lease. */
    public static function transition( array $job, $state, array $extra = [] ) {
        global $wpdb;
        $next = array_merge( $job, $extra, [ 'state'=>$state, 'updated_at'=>time() ] );
        if ( 1 !== $wpdb->query( $wpdb->prepare(
            "UPDATE {$wpdb->options} SET option_value=%s WHERE option_name=%s AND BINARY option_value=BINARY %s",
            maybe_serialize( $next ), self::JOB, maybe_serialize( $job )
        ) ) ) return false;
        wp_cache_delete( self::JOB, 'options' );
        wp_cache_delete( 'alloptions', 'options' );
        return $next;
    }

    /** Recheck local routing against storage while the mutation transaction is open. */
    private static function pair_current( array $snapshot ) {
        global $wpdb;
        $keys = [ 'gml_languages', 'gml_source_lang', GML_Translation_State::AI_OPTION,
            GML_Translation_State::MULTILINGUAL_OPTION, GML_Translation_State::LEGACY_OPTION ];
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT option_name,option_value FROM {$wpdb->options} WHERE option_name IN (%s,%s,%s,%s,%s) FOR UPDATE", $keys
        ), OBJECT_K );
        if ( $wpdb->last_error !== '' || ! is_array( $rows ) ) return false;
        foreach ( $keys as $key ) {
            $value = get_option( $key, null );
            if ( ( $rows[$key]->option_value ?? null ) !== ( $value === null ? null : (string) maybe_serialize( $value ) ) ) return false;
        }
        return GML_Translation_State::multilingual_enabled() && GML_Translation_State::ai_translation_enabled()
            && GML_Translation_Queue_Scope::matches_source( $snapshot['queue'] )
            && in_array( $snapshot['queue']['target_lang'], GML_Language_Utils::enabled_local_target_codes(), true );
    }

    /** Existing auto/manual/held text gets a candidate, never an implicit overwrite. */
    public static function accept_result($item,$text,&$candidate_only=false,$expected=null) {
        $candidate_only = false;
        $id=(int)$item->id;
        $pending = self::pending_id_from_storage( $job );
        if ( ! is_array( $expected ) || empty( $expected['dispatch'] ) ) return false;
        if ( $pending !== $id || $job !== $expected ) return false;
        $snapshot=self::snapshot($id);
        if(!$snapshot || !GML_Translation_Queue_Scope::matches_source( $snapshot['queue'] )
            || !hash_equals((string)($job['snapshot']??''),self::token($snapshot))) {
            self::retire_request( $job, 'source_conflict' );
            return false;
        }
        if(GML_Translation_Text::obvious_contamination($item->source_text,$text)) {
            self::retire_request( $job, 'translation_contamination' );
            return false;
        }
        if ( ! self::transaction_available() ) return false;
        if(!empty($snapshot['tm'])) {
            global $wpdb;
            $name='gml_translation_candidate_'.$id;
            $count=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s",$wpdb->esc_like('gml_translation_candidate_').'%'));
            if ( $wpdb->last_error !== '' ) {
                self::retire_request( $job, 'candidate_read_failed' );
                return false;
            }
            if($count>=100 && get_option($name,null)===null) {
                self::retire_request( $job, 'candidate_capacity_review_existing' );
                return false;
            }
            // A candidate and its review markers must become visible together.
            // A stale or partial write must never fall through to "completed".
            if ( $wpdb->query( 'START TRANSACTION' ) === false ) return false;
            $committed = false;
            try {
                $fresh = self::snapshot( $id, true );
                if ( ! $fresh || ! hash_equals( $job['snapshot'], self::token( $fresh ) ) || ! self::pair_current( $fresh )
                    || self::pending_id_from_storage( $current ) !== $id || $current !== $job ) return false;
                $candidate = [ 'text'=>$text, 'snapshot'=>$job['snapshot'], 'request_id'=>$job['request_id'] ?? '', 'created_at'=>time() ];
                $next = array_merge( $job, [ 'state'=>'candidate', 'candidate'=>$text, 'updated_at'=>time() ] );
                $written = $wpdb->query( $wpdb->prepare(
                    "INSERT INTO {$wpdb->options} (option_name,option_value,autoload) VALUES (%s,%s,'no')
                     ON DUPLICATE KEY UPDATE option_value=VALUES(option_value),autoload='no'", $name, maybe_serialize( $candidate )
                ) );
                if ( $written === false || 1 !== $wpdb->query( $wpdb->prepare(
                    "UPDATE {$wpdb->options} SET option_value=%s WHERE option_name=%s AND BINARY option_value=BINARY %s",
                    maybe_serialize( $next ), self::JOB, maybe_serialize( $job )
                ) ) || 1 !== $wpdb->update( $wpdb->prefix . 'gml_queue', [
                    'status'=>'failed', 'attempts'=>3, 'error_message'=>'[candidate_ready] Candidate requires explicit review.',
                    'processed_at'=>current_time( 'mysql' ),
                ], [ 'id'=>$id, 'status'=>'processing' ] ) || $wpdb->query( 'COMMIT' ) === false ) return false;
                $committed = true;
                $candidate_only = true;
                return true;
            } finally {
                if ( ! $committed ) $wpdb->query( 'ROLLBACK' );
                foreach ( [ $name, self::JOB, 'notoptions', 'alloptions' ] as $key ) wp_cache_delete( $key, 'options' );
            }
        }
        // Close the exact job and claim inside the existing missing-only TM
        // transaction. A failed insert or invalidation rolls all three back.
        $guard = static function() use ( $id, $job ) {
            global $wpdb;
            if ( (string) $wpdb->get_var( 'SELECT @@in_transaction' ) !== '1' ) return false;
            $now = self::snapshot( $id, true );
            return $now && hash_equals( $job['snapshot'], self::token( $now ) ) && self::pair_current( $now )
                && self::pending_id_from_storage( $current ) === $id && $current === $job
                && self::transition( $job, 'saved' )
                && 1 === $wpdb->update( $wpdb->prefix.'gml_queue', [
                    'status'=>'completed', 'processed_at'=>current_time('mysql'), 'error_message'=>null,
                ], [ 'id'=>$id, 'status'=>'processing' ] );
        };
        try {
            $saved = GML_Translation_Memory::insert_missing_batch( [ array_merge( $snapshot['queue'], [ 'translated_text'=>$text, 'status'=>'auto' ] ) ], $guard );
            return $saved && (int) $saved['inserted'] === 1;
        } finally {
            wp_cache_delete( self::JOB, 'options' );
            wp_cache_delete( 'alloptions', 'options' );
        }
    }

    public static function save_manual($id,$expected,$text,$release_hold=false) {
        if(!current_user_can('manage_options')) return false;
        $snapshot=self::snapshot($id);
        if(!$snapshot || !hash_equals(self::token($snapshot),(string)$expected)) return false;
        $text=GML_Translation_Text::plain_text($text);
        if(trim($text)==='' || strlen($text)>100000 || GML_Translation_Text::obvious_contamination($snapshot['queue']['source_text'],$text)) return false;
        $guard=static function() use($id,$expected) { $now=self::snapshot($id,true); return $now && hash_equals($expected,self::token($now)); };
        if($snapshot['tm']) {
            $candidate_name = 'gml_translation_candidate_' . (int) $id;
            $previous = get_option( $candidate_name, null );
            $saved=GML_Translation_Memory::update_reviewed($snapshot['tm']['id'],$text,GML_Translation_Memory::edit_token($snapshot['tm']),$release_hold,$guard);
            if ( $saved && is_array( $previous ) ) {
                // A later proposal may have been saved since this edit committed.
                global $wpdb;
                $wpdb->query( $wpdb->prepare(
                    "DELETE FROM {$wpdb->options} WHERE option_name=%s AND BINARY option_value=BINARY %s",
                    $candidate_name, maybe_serialize( $previous )
                ) );
                wp_cache_delete( $candidate_name, 'options' );
                wp_cache_delete( 'alloptions', 'options' );
            }
            if($saved) self::resolve_queue_error($id);
            return $saved;
        }
        $result=GML_Translation_Memory::insert_missing_batch([array_merge($snapshot['queue'],['translated_text'=>$text,'status'=>'manual'])],$guard);
        $saved=$result && (int)$result['inserted']===1;
        if($saved) self::resolve_queue_error($id);
        return $saved;
    }
    /** One focused manifest item; no queue row or placeholder TM is created. */
    public static function inventory_snapshot( $key, $hash, $lang, $locking = false ) {
        global $wpdb;
        if ( ! is_string( $key ) || ! is_string( $hash ) || ! is_string( $lang ) ) return [];
        if ( ! preg_match( '/^[a-f0-9]{32}$/D', $hash ) || ! in_array( $lang, GML_Resource_Approval::get_reviewable_languages(), true ) ) return [];
        $source = get_option( 'gml_source_lang', 'en' );
        $m = GML_Resource_Manifest_Store::manifest_table(); $s = GML_Resource_Manifest_Store::relation_table();
        $text = GML_Resource_Manifest_Store::source_text_sql();
        $row = $wpdb->get_row( $wpdb->prepare( "SELECT m.id,m.manifest_generation,m.source_revision,s.context_type,$text AS source_text
            FROM $m m INNER JOIN $s s ON s.resource_id=m.id AND s.manifest_generation=m.manifest_generation
            LEFT JOIN {$wpdb->prefix}gml_index i ON i.source_hash=s.source_hash AND i.source_lang=%s AND i.target_lang=%s
            LEFT JOIN {$wpdb->prefix}gml_queue q ON q.id=(SELECT MAX(q2.id) FROM {$wpdb->prefix}gml_queue q2 WHERE q2.source_hash=s.source_hash AND q2.source_lang=%s AND q2.target_lang=%s AND q2.context_type=s.context_type)
            WHERE m.resource_key=%s AND s.source_hash=%s AND m.discovery_state='complete' AND m.global_generation=%d LIMIT 1" . ( $locking ? ' FOR UPDATE' : '' ),
            $source, $lang, $source, $lang, $key, $hash, GML_Resource_Manifest_Manager::global_generation() ), ARRAY_A );
        if ( ! $row || ! is_string( $row['source_text'] ) || $row['source_text'] === '' || $wpdb->last_error !== '' ) return [];
        $identity = GML_Resource_Identity::resolve( $key );
        if ( ! $identity || ! hash_equals( $identity->get_source_revision(), $row['source_revision'] ) ) return [];
        // The edit fence retains source/translation invalidations (including
        // unreviewed create/delete cycles), but not derived readiness refreshes.
        $edit_epoch = GML_Page_Cache::edit_epoch_sql( 'e.option_value' );
        $refs = $wpdb->get_results( $wpdb->prepare( "SELECT DISTINCT m.id,m.resource_key,m.manifest_generation,m.manifest_fingerprint,m.global_generation,m.discovery_state,m.source_revision,COALESCE(v.generation,1) AS translation_generation,$edit_epoch AS edit_epoch
            FROM $m m INNER JOIN $s s ON s.resource_id=m.id AND s.manifest_generation=m.manifest_generation
            LEFT JOIN {$wpdb->prefix}gml_resource_translation_versions v ON v.resource_id=m.id AND v.target_lang=%s
            LEFT JOIN {$wpdb->options} e ON e.option_name=CONCAT(%s,m.id)
            WHERE s.source_hash=%s ORDER BY m.id" . ( $locking ? ' FOR UPDATE' : '' ), $lang, GML_Page_Cache::EPOCH_PREFIX, $hash ), ARRAY_A );
        if ( ! $refs || $wpdb->last_error !== '' ) return [];
        foreach ( $refs as $ref ) if ( $ref['discovery_state'] !== 'complete' || (int) $ref['global_generation'] !== GML_Resource_Manifest_Manager::global_generation() || $ref['edit_epoch'] === null || ( $ref['edit_epoch'] !== '' && ! wp_is_uuid( $ref['edit_epoch'] ) ) ) return [];
        $tm = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}gml_index WHERE source_hash=%s AND source_lang=%s AND target_lang=%s" . ( $locking ? ' FOR UPDATE' : '' ), $hash, $source, $lang ), ARRAY_A );
        if ( $wpdb->last_error !== '' ) return [];
        return [ 'queue' => [ 'source_hash' => $hash, 'source_text' => $row['source_text'], 'source_lang' => $source, 'target_lang' => $lang, 'context_type' => $row['context_type'] ],
            'resources' => $refs, 'tm' => $tm, 'resource_key' => $key, 'manifest_generation' => (int) $row['manifest_generation'], 'source_revision' => $row['source_revision'] ];
    }

    public static function save_inventory( $key, $hash, $lang, $expected, $text ) {
        if ( ! current_user_can( 'manage_options' ) ) return new WP_Error( 'gml_inventory_permission', 'Permission denied.' );
        foreach ( [ $key, $hash, $lang, $expected, $text ] as $value ) if ( ! is_string( $value ) ) return new WP_Error( 'gml_inventory_text', 'Translation parameters must be plain text.' );
        $snapshot = self::inventory_snapshot( $key, $hash, $lang );
        if ( ! $snapshot || ! hash_equals( self::token( $snapshot ), (string) $expected ) || ! empty( $snapshot['tm'] ) ) return new WP_Error( 'gml_inventory_conflict', 'Source or translation changed. Existing translations were kept.' );
        $text = GML_Translation_Text::plain_text( $text );
        if ( trim( $text ) === '' || strlen( $text ) > 100000 || strlen( $snapshot['queue']['source_text'] ) > 65535 || GML_Translation_Text::obvious_contamination( $snapshot['queue']['source_text'], $text ) ) return new WP_Error( 'gml_inventory_text', 'Invalid translation or source exceeds the existing Translation Memory text limit.' );
        $guard = static function() use ( $key, $hash, $lang, $expected ) {
            $fresh = self::inventory_snapshot( $key, $hash, $lang, true );
            return $fresh && empty( $fresh['tm'] ) && hash_equals( (string) $expected, self::token( $fresh ) );
        };
        $result = GML_Translation_Memory::insert_missing_batch( [ array_merge( $snapshot['queue'], [ 'translated_text' => $text, 'status' => 'manual' ] ) ], $guard );
        if ( ! $result || (int) $result['inserted'] !== 1 ) return new WP_Error( 'gml_inventory_conflict', 'The manual translation was not saved. Refresh the current snapshot.' );
        self::resolve_asset_failures( (object) $snapshot['queue'] );
        return true;
    }

    private static function resolve_queue_error($id) {
        global $wpdb;
        $row=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}gml_queue WHERE id=%d",(int)$id));
        if ($row) self::resolve_asset_failures($row);
    }

    /** Retain old errors and timestamps as history; never delete translation assets. */
    public static function resolve_asset_failures($item) {
        global $wpdb;
        $valid=$wpdb->get_var($wpdb->prepare("SELECT id FROM {$wpdb->prefix}gml_index WHERE source_hash=%s AND source_lang=%s AND target_lang=%s AND status IN ('auto','manual') LIMIT 1",$item->source_hash,$item->source_lang,$item->target_lang));
        if (!$valid) return false;
        return $wpdb->query($wpdb->prepare("UPDATE {$wpdb->prefix}gml_queue q SET q.status='completed'
            WHERE q.status='failed' AND q.source_hash=%s AND q.source_lang=%s AND q.target_lang=%s AND q.context_type=%s
                AND BINARY q.source_text=BINARY %s
                AND ( LOCATE('[candidate_ready]',COALESCE(q.error_message,''))<>1 OR NOT EXISTS (
                    SELECT 1 FROM {$wpdb->options} o WHERE o.option_name=CONCAT('gml_translation_candidate_',q.id)
                ) )",
            $item->source_hash,$item->source_lang,$item->target_lang,$item->context_type,$item->source_text)
            . (class_exists('GML_Manual_Holds') ? GML_Manual_Holds::maintenance_sql() : ''));
    }
}
