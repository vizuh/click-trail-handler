<?php
/**
 * E2E only (spec 048 FR-012): record 120 fixture conversions through the plugin's own store, so the
 * `per_page: 5000` / `--limit=5000` calls have more than 100 rows to clamp. Run with
 * `wp eval-file`; prints `{ "recorded": n, "visible": n }`. Fixture values only: no visitor id, no
 * identity, no real host. Creates no other data.
 *
 * @package ClickTrail
 */

if ( ! class_exists( '\CLICUTCL\Database\Touch_Events_Store' ) ) {
	fwrite( STDERR, "ClickTrail is not active.\n" );
	exit( 1 );
}

\CLICUTCL\Database\Installer::run();

$ct_e2e_blog_id = get_current_blog_id();
$ct_e2e_now     = time();
for ( $ct_e2e_i = 1; $ct_e2e_i <= 120; $ct_e2e_i++ ) {
	$ct_e2e_purchase = 0 === $ct_e2e_i % 2;
	\CLICUTCL\Database\Touch_Events_Store::record(
		array(
			'event_name'  => $ct_e2e_purchase ? 'purchase' : 'form_submission',
			'event_id'    => sprintf( 'ct-e2e-agent-%04d', $ct_e2e_i ),
			'timestamp'   => $ct_e2e_now - ( $ct_e2e_i * 3600 ),
			'source'      => 'server',
			'page'        => array(),
			'wa'          => array(),
			'form'        => array(),
			'commerce'    => $ct_e2e_purchase ? array(
				'value'    => 10 + $ct_e2e_i,
				'currency' => 'EUR',
			) : array(),
			'attribution' => array(
				'ft_source'   => 0 === $ct_e2e_i % 3 ? 'newsletter' : 'google',
				'ft_medium'   => 0 === $ct_e2e_i % 3 ? 'email' : 'cpc',
				'ft_campaign' => 'ct-e2e-agent',
				'lt_source'   => 0 === $ct_e2e_i % 3 ? 'newsletter' : 'google',
				'lt_medium'   => 0 === $ct_e2e_i % 3 ? 'email' : 'cpc',
				'lt_campaign' => 'ct-e2e-agent',
			),
			'identity'    => array(),
			'consent'     => array(),
			'meta'        => array(),
		),
		true,
		$ct_e2e_blog_id,
		'server',
		$ct_e2e_purchase ? 'woocommerce' : 'contact-form-7'
	);
}

$ct_e2e_page = \CLICUTCL\Admin\Conversions_Query::page( \CLICUTCL\Admin\Conversions_Query::normalize_filters( array() ), 1, 100 );
echo wp_json_encode(
	array(
		'recorded' => 120,
		'visible'  => (int) $ct_e2e_page['total'],
	)
) . "\n";
