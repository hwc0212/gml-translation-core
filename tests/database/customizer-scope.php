<?php
/** Native Customizer publish hooks, disposable WordPress tables only. */
require __DIR__ . '/bootstrap.php';
wp_set_current_user( 1 );
$schema = new ReflectionMethod( GML_Installer::class, 'create_tables' );
$schema->setAccessible( true );
$schema->invoke( null );
update_option( 'gml_db_version', GML_Installer::DB_VERSION );
update_option( 'gml_resource_manifest_global_generation', 13 );
update_option( 'gml_resource_backfill_state', [ 'status' => 'complete', 'phase' => 'complete', 'cursor' => 0, 'updated_at' => time() ] );
update_option( 'theme_mods_' . get_option( 'stylesheet' ), [ 'other' => 'retained', 'custom_css_post_id' => -1 ] );
gml_test_product_init();
require_once ABSPATH.'wp-includes/class-wp-customize-manager.php';
$scenario=$argv[1]??'css';
global $wp_customize;
$wp_customize = new WP_Customize_Manager( [ 'components' => [] ] );
$setting = 'custom_css['.get_option('stylesheet').']';
$wp_customize->add_setting( new WP_Customize_Custom_CSS_Setting( $wp_customize, $setting ) );
$wp_customize->add_setting( 'blogdescription', [ 'type'=>'option' ] );
$id=$scenario==='unknown'?'unrecognized_style':'blogdescription';
$style='body{color:#112233;margin:7px}.fixture{display:none}';
if($scenario==='second')$style='body{color:#223344;margin:8px}';
$data=[$setting=>['value'=>$style,'type'=>'custom_css','user_id'=>1]];
if(in_array($scenario,['mixed','text','unknown'],true))$data[$id]=['value'=>'Controlled change '.$scenario,'type'=>'option','user_id'=>1];
if($scenario==='text')unset($data[$setting]);
// Regression for internal Customizer post storage vs real publication changes.
// Only use synthetic rows in an otherwise empty regression manifest.
$manifest = GML_Resource_Manifest_Store::manifest_table();
if ( (int) $wpdb->get_var( "SELECT COUNT(*) FROM $manifest" ) !== 0 ) throw new RuntimeException( 'Use a fresh test manifest.' );
for ( $i = 0; $i < 201; $i++ ) {
    $row = [
        'resource_key' => 'post:page:' . ( 10000 + $i ), 'resource_type' => 'post',
        'source_revision' => 'fixture', 'manifest_generation' => 1,
        'discovery_state' => 'permanent_redirect', 'created_at' => current_time( 'mysql' ),
        'updated_at' => current_time( 'mysql' ),
    ];
    if ( $wpdb->insert( $manifest, $row ) !== 1 ) throw new RuntimeException( 'Insert failed.' );
}
$redirects = static function() use ( $wpdb, $manifest ) {
    return (int) $wpdb->get_var( "SELECT COUNT(*) FROM $manifest WHERE discovery_state = 'permanent_redirect'" );
};
$prior_dirty = get_option( GML_Resource_Manifest_Manager::DIRTY_OPTION, [] );
$before=GML_Resource_Manifest_Manager::global_generation();$back=GML_Resource_Backfill::state();$cache=get_option('gml_page_cache_generation');
$events=[];add_action('customize_save_custom_css',static function($setting)use(&$events){$events[]=get_class($setting);});
$changeset=wp_insert_post(['post_name'=>wp_generate_uuid4(),'post_type'=>'customize_changeset','post_status'=>'draft','post_content'=>wp_slash(wp_json_encode($data))],true);
if(is_wp_error($changeset))throw new RuntimeException($changeset->get_error_code());
$value=$wp_customize->_publish_changeset_values($changeset);
if(is_wp_error($value))throw new RuntimeException($value->get_error_code());
echo wp_json_encode(['case'=>$scenario,'before'=>$before,'after'=>GML_Resource_Manifest_Manager::global_generation(),'reason'=>GML_Resource_Backfill::state()['reason']??'','same_backfill'=>GML_Resource_Backfill::state()===$back,'events'=>$events,'ids'=>array_keys($data),'note'=>get_option('gml_manifest_last_global_event'),'new_css'=>wp_get_custom_css()===$style,'text_changed'=>get_option('blogdescription')==='Controlled change '.$scenario,'cache_changed'=>$cache!==get_option('gml_page_cache_generation')])."\n";
$only_css = in_array( $scenario, [ 'css', 'second' ], true );
gml_db_assert( GML_Resource_Manifest_Manager::global_generation() === ( $only_css ? 13 : 14 ), 'generation matches classified change' );
gml_db_assert( ( GML_Resource_Backfill::state() === $back ) === $only_css, 'backfill follows content changes only' );
gml_db_assert( get_option( 'gml_page_cache_generation' ) !== $cache, 'page cache invalidation retained' );
if ( $only_css ) gml_db_assert( wp_get_custom_css() === $style, 'custom stylesheet changed' );

if ( $only_css ) {
    gml_db_assert( $redirects() === 201 && get_option( GML_Resource_Manifest_Manager::DIRTY_OPTION, [] ) === $prior_dirty, 'CSS cannot stale a permanent redirect or enqueue dirty work' );
    wp_delete_post( $changeset, true );
    gml_db_assert( $redirects() === 201 && GML_Resource_Backfill::state() === $back, 'changeset cleanup preserves redirects' );
    wp_insert_post( [ 'post_type' => 'post', 'post_title' => 'Changed route', 'post_status' => 'publish' ] );
    gml_db_assert( $redirects() === 0 && GML_Resource_Backfill::state()['status'] === 'pending', 'real public save still invalidates redirects and handles overflow' );
} else {
    gml_db_assert( $redirects() === 0, 'content or unknown Customizer publishes still invalidate redirect evidence' );
}
