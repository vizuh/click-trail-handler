<?php
/**
 * E2E only (spec 048 FR-014, FR-016): what WordPress itself reports about the ClickTrail abilities.
 * Run with `wp eval-file`; prints one JSON document (plan.md "Probe output contract"). Every
 * Abilities API call is behind function_exists(), so on WordPress before 6.9 it prints
 * `"abilities_api": false`, empty lists and null REST fields. Prints no option value and no user data:
 * the envelopes are ClickTrail's own redacted output from fixture data.
 *
 * @package ClickTrail
 */

/**
 * `true`, `false` or `wp_error:<code>`.
 *
 * @param mixed $result check_permissions() result.
 * @return string
 */
function ct_e2e_permission( $result ): string {
	if ( is_wp_error( $result ) ) {
		return 'wp_error:' . $result->get_error_code();
	}
	return true === $result ? 'true' : 'false';
}

/**
 * Status and ClickTrail names of the core abilities list route, as the current user.
 *
 * @return array{status:int,clicktrail_names:string[]}|null
 */
function ct_e2e_rest_list(): ?array {
	if ( ! function_exists( 'rest_do_request' ) || ! class_exists( 'WP_REST_Request' ) ) {
		return null;
	}
	$request = new WP_REST_Request( 'GET', '/wp-abilities/v1/abilities' );
	$request->set_param( 'per_page', 100 );
	$response = rest_do_request( $request );
	$names    = array();
	$data     = $response->get_data();
	if ( is_array( $data ) && 200 === $response->get_status() ) {
		foreach ( $data as $item ) {
			$name = is_array( $item ) ? (string) ( $item['name'] ?? '' ) : '';
			if ( 0 === strpos( $name, 'clicktrail/' ) ) {
				$names[] = $name;
			}
		}
	}
	sort( $names );
	return array(
		'status'           => (int) $response->get_status(),
		'clicktrail_names' => $names,
	);
}

/**
 * Status of one run request for `clicktrail/get-status`, the route read from the registered routes.
 *
 * @return array{ability:string,status:int,route:string}|null Null when no run route can be built (A3).
 */
function ct_e2e_rest_run(): ?array {
	if ( ! function_exists( 'rest_get_server' ) ) {
		return null;
	}
	$path = null;
	foreach ( array_keys( rest_get_server()->get_routes( 'wp-abilities/v1' ) ) as $route ) {
		if ( false !== strpos( $route, '(?P<name>' ) && '/run' === substr( $route, -4 ) ) {
			$built = preg_replace( '/\(\?P<name>.*\)(?=\/run$)/', 'clicktrail/get-status', $route );
			if ( is_string( $built ) && $built !== $route ) {
				$path = $built;
				break;
			}
		}
	}
	if ( null === $path ) {
		return null;
	}
	$response = rest_do_request( new WP_REST_Request( 'GET', $path ) );
	return array(
		'ability' => 'clicktrail/get-status',
		'status'  => (int) $response->get_status(),
		'route'   => $path,
	);
}

$ct_e2e_admin      = get_user_by( 'login', 'admin' );
$ct_e2e_subscriber = get_user_by( 'login', 'ct-sub' );
$ct_e2e_admin_id   = $ct_e2e_admin ? (int) $ct_e2e_admin->ID : 0;
$ct_e2e_sub_id     = $ct_e2e_subscriber ? (int) $ct_e2e_subscriber->ID : 0;
$ct_e2e_api        = function_exists( 'wp_register_ability' ) && function_exists( 'wp_get_abilities' );
$ct_e2e_flag       = \CLICUTCL\Tracking\Settings::feature_enabled( 'abilities_enabled' ) ? 1 : 0;

$ct_e2e_out = array(
	'wordpress'             => (string) get_bloginfo( 'version' ),
	'php'                   => PHP_VERSION,
	'abilities_api'         => $ct_e2e_api,
	'flag'                  => $ct_e2e_flag,
	'category_registered'   => false,
	'abilities'             => array(),
	'clamp'                 => null,
	'rest_admin_list'       => null,
	'rest_admin_run'        => null,
	'rest_subscriber_list'  => null,
	'rest_subscriber_run'   => null,
	'mcp'                   => array(
		'candidates'    => array( 'WP\\MCP\\Plugin', 'WP\\MCP\\Core\\McpAdapter', 'Automattic\\WordpressMcp\\Core\\WpMcp', 'WordPress\\MCP\\Adapter' ),
		'classes_found' => array(),
		'note'          => 'harness installs no adapter',
	),
);
foreach ( $ct_e2e_out['mcp']['candidates'] as $ct_e2e_class ) {
	if ( class_exists( $ct_e2e_class ) ) {
		$ct_e2e_out['mcp']['classes_found'][] = $ct_e2e_class;
	}
}

if ( $ct_e2e_api ) {
	wp_set_current_user( $ct_e2e_admin_id );
	if ( function_exists( 'wp_get_ability_categories' ) ) {
		foreach ( wp_get_ability_categories() as $ct_e2e_key => $ct_e2e_category ) {
			$ct_e2e_slug = is_object( $ct_e2e_category ) && method_exists( $ct_e2e_category, 'get_slug' ) ? $ct_e2e_category->get_slug() : (string) $ct_e2e_key;
			if ( 'clicktrail' === $ct_e2e_slug ) {
				$ct_e2e_out['category_registered'] = true;
			}
		}
	}

	foreach ( wp_get_abilities() as $ct_e2e_ability ) {
		$ct_e2e_name = $ct_e2e_ability->get_name();
		if ( 0 !== strpos( $ct_e2e_name, 'clicktrail/' ) ) {
			continue;
		}
		$ct_e2e_meta = $ct_e2e_ability->get_meta();
		$ct_e2e_row  = array(
			'name'                  => $ct_e2e_name,
			'category'              => $ct_e2e_ability->get_category(),
			'annotations'           => $ct_e2e_meta['annotations'] ?? null,
			'show_in_rest'          => $ct_e2e_meta['show_in_rest'] ?? null,
			'public'                => $ct_e2e_meta['public'] ?? null,
			'permission_no_user'    => null,
			'permission_subscriber' => null,
			'execute_admin'         => null,
		);

		wp_set_current_user( 0 );
		$ct_e2e_row['permission_no_user'] = ct_e2e_permission( $ct_e2e_ability->check_permissions( null ) );
		wp_set_current_user( $ct_e2e_sub_id );
		$ct_e2e_row['permission_subscriber'] = ct_e2e_permission( $ct_e2e_ability->check_permissions( null ) );
		wp_set_current_user( $ct_e2e_admin_id );
		$ct_e2e_result               = $ct_e2e_ability->execute( null );
		$ct_e2e_row['execute_admin'] = array(
			'ok'       => is_array( $ct_e2e_result ),
			'schema'   => is_array( $ct_e2e_result ) ? ( $ct_e2e_result['schema'] ?? null ) : null,
			'envelope' => is_array( $ct_e2e_result ) ? $ct_e2e_result : null,
			'error'    => is_wp_error( $ct_e2e_result ) ? array(
				'code'    => $ct_e2e_result->get_error_code(),
				'message' => $ct_e2e_result->get_error_message(),
			) : null,
		);
		$ct_e2e_out['abilities'][] = $ct_e2e_row;
	}

	// wp_get_ability() logs _doing_it_wrong() for a name that is not registered (the flag-off probes).
	$ct_e2e_list_ability = wp_has_ability( 'clicktrail/list-conversions' ) ? wp_get_ability( 'clicktrail/list-conversions' ) : null;
	if ( $ct_e2e_list_ability ) {
		wp_set_current_user( $ct_e2e_admin_id );
		$ct_e2e_clamp        = $ct_e2e_list_ability->execute( array( 'per_page' => 5000 ) );
		$ct_e2e_out['clamp'] = array(
			'ability'       => 'clicktrail/list-conversions',
			'ok'            => is_array( $ct_e2e_clamp ),
			'rows'          => is_array( $ct_e2e_clamp ) ? count( (array) ( $ct_e2e_clamp['data']['rows'] ?? array() ) ) : null,
			'warning_codes' => is_array( $ct_e2e_clamp ) ? array_values( array_column( (array) $ct_e2e_clamp['warnings'], 'code' ) ) : array(),
			'envelope'      => is_array( $ct_e2e_clamp ) ? $ct_e2e_clamp : null,
			'error'         => is_wp_error( $ct_e2e_clamp ) ? array(
				'code'    => $ct_e2e_clamp->get_error_code(),
				'message' => $ct_e2e_clamp->get_error_message(),
			) : null,
		);
	}

	wp_set_current_user( $ct_e2e_admin_id );
	$ct_e2e_out['rest_admin_list'] = ct_e2e_rest_list();
	$ct_e2e_out['rest_admin_run']  = $ct_e2e_flag ? ct_e2e_rest_run() : null;
	wp_set_current_user( $ct_e2e_sub_id );
	$ct_e2e_out['rest_subscriber_list'] = ct_e2e_rest_list();
	$ct_e2e_out['rest_subscriber_run']  = $ct_e2e_flag ? ct_e2e_rest_run() : null;
	wp_set_current_user( 0 );
}

echo wp_json_encode( $ct_e2e_out, JSON_UNESCAPED_SLASHES ) . "\n";
