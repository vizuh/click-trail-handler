<?php
use CLICUTCL\Server_Side\Dispatcher;
use CLICUTCL\Admin\Conversions_Query;
global $wpdb; $t = $wpdb->prefix . 'clicutcl_touch_events';
$id = 'um_registration_e2e_' . wp_rand( 1000, 9999 );
$mk = function ( $camp ) use ( $id ) {
	return \CLICUTCL\Tracking\EventV2::normalize( array(
		'event_name' => 'sign_up', 'event_id' => $id, 'event_time' => time(), 'funnel_stage' => 'bottom',
		'session_id' => 'e2e-s', 'source_channel' => 'web',
		'attribution' => array( 'lt_source' => 'real', 'lt_medium' => 'cpc', 'lt_campaign' => $camp, 'ft_source' => 'real', 'ft_campaign' => $camp ),
		'consent' => array( 'marketing' => true, 'analytics' => true ),
	) );
};
Dispatcher::dispatch_from_v2( $mk( 'attacker' ), 'browser' );
$a = $wpdb->get_row( $wpdb->prepare( "SELECT id,intake,touch_campaign,integration FROM $t WHERE event_id=%s", $id ), ARRAY_A );
Dispatcher::dispatch_from_v2( $mk( 'genuine' ), 'server', 'ultimate-member' );
$b = $wpdb->get_results( $wpdb->prepare( "SELECT id,intake,touch_campaign,integration FROM $t WHERE event_id=%s", $id ), ARRAY_A );
Dispatcher::dispatch_from_v2( $mk( 'attacker2' ), 'browser' );
$c = $wpdb->get_results( $wpdb->prepare( "SELECT id,intake,touch_campaign FROM $t WHERE event_id=%s", $id ), ARRAY_A );
echo wp_json_encode( array( 'after_browser' => $a, 'after_server' => $b, 'after_second_browser' => $c, 'db_error' => $wpdb->last_error ), JSON_PRETTY_PRINT ), "\n";
// Privacy export columns.
$wpdb->insert( $t, array( 'blog_id' => 1, 'visitor_id' => hash( 'sha256', 'priv@example.test' ), 'session_id' => 's', 'event_name' => 'form_submission', 'event_id' => 'priv-1', 'event_key' => hash( 'sha256', 'priv-1' ), 'funnel_stage' => 'unknown', 'source_channel' => 'server', 'landing_path' => '/promo', 'integration' => 'contact-form-7', 'ft_source' => 'g', 'created_at' => current_time( 'mysql', true ), 'intake' => 'server' ) );
$h = new \CLICUTCL\Privacy\Privacy_Handler(); $m = new ReflectionMethod( $h, "export_touch_events_items" ); $m->setAccessible( true ); $exp = $m->invoke( $h, 'priv@example.test', 1 );
$names = array(); foreach ( $exp['items'][0]['data'] ?? array() as $d ) { $names[ $d['name'] ] = $d['value']; }
echo wp_json_encode( array_intersect_key( $names, array_flip( array( 'Landing Page Path', 'Integration', 'First Touch Source' ) ) ) ), "\n";
