<?php
use CLICUTCL\Server_Side\Dispatcher;
use CLICUTCL\Admin\Conversions_Query;
$out = array();
$mk = function ( $name, $id, $channel, $marketing ) {
	return \CLICUTCL\Tracking\EventV2::normalize( array(
		'event_name' => $name, 'event_id' => $id, 'event_time' => time(), 'funnel_stage' => 'lead',
		'session_id' => 'e2e-s', 'source_channel' => $channel,
		'attribution' => array( 'utm_source' => 'spoof', 'utm_medium' => 'cpc', 'utm_campaign' => 'spoof-camp', 'ft_utm_source' => 'spoof', 'ft_utm_campaign' => 'spoof-camp' ),
		'consent' => array( 'marketing' => $marketing, 'analytics' => $marketing ),
	) );
};
global $wpdb; $t = $wpdb->prefix . 'clicutcl_touch_events';
$count = function ( $id ) use ( $wpdb, $t ) { return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $t WHERE event_id=%s", $id ) ); };
// 1. Spoof: browser-route lead claiming source_channel=server.
$r = Dispatcher::dispatch_from_v2( $mk( 'lead', 'e2e-spoof-1', 'server', true ), 'browser' );
$intake = $wpdb->get_var( "SELECT intake FROM $t WHERE event_id='e2e-spoof-1'" );
$out['spoof_row_intake'] = $intake;
$page = Conversions_Query::page( Conversions_Query::normalize_filters( array( 'search' => 'spoof-camp' ) ), 1, 20 );
$out['spoof_listed'] = $page['total'] ?? null;
// 2. Duplicate: same trusted event twice.
Dispatcher::dispatch_from_v2( $mk( 'lead', 'e2e-dup-1', 'server', true ), 'server', 'e2etest' );
Dispatcher::dispatch_from_v2( $mk( 'lead', 'e2e-dup-1', 'server', true ), 'server', 'e2etest' );
$out['duplicate_rows'] = $count( 'e2e-dup-1' );
// 3. Consent denied with consent mode requiring it.
$out['consent_state_option'] = get_option( 'clicutcl_consent_mode' );
echo wp_json_encode( $out, JSON_PRETTY_PRINT ), "\n";
