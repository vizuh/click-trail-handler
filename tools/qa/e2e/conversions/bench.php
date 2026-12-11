<?php
use CLICUTCL\Admin\Conversions_Query as Q;
foreach ( array( array(), array( 'search' => 'camp-7' ), array( 'status' => 'unattributed' ), array( 'from' => '2026-12-01', 'to' => '2026-12-05' ) ) as $f ) {
	$t = microtime( true ); $p = Q::page( Q::normalize_filters( $f ), 1, 20 ); $p2 = Q::page( Q::normalize_filters( $f ), 200, 20 );
	printf( "%-40s total=%d p1+p200=%.1fms\n", wp_json_encode( $f ), $p['total'], ( microtime( true ) - $t ) * 1000 );
}
$t = microtime( true ); $n = Q::each( Q::normalize_filters( array() ), function ( $r ) {} ); printf( "each() all rows=%d %.1fms\n", $n, ( microtime( true ) - $t ) * 1000 );
$t = microtime( true ); Q::has_attributed_conversion(); printf( "has_attributed %.1fms\n", ( microtime( true ) - $t ) * 1000 );
