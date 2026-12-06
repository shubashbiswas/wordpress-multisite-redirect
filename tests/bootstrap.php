<?php
require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/wp-stubs.php';

spl_autoload_register( function ( string $class_name ): void {
	$prefix   = 'GRR\\';
	$base_dir = dirname( __DIR__ ) . '/includes/';

	if ( 0 !== strncmp( $prefix, $class_name, strlen( $prefix ) ) ) {
		return;
	}

	$relative_class = substr( $class_name, strlen( $prefix ) );
	$parts          = explode( '\\', $relative_class );
	$leaf           = array_pop( $parts );
	$sub_dir        = ! empty( $parts ) ? strtolower( implode( '/', $parts ) ) . '/' : '';
	$slug           = strtolower( str_replace( '_', '-', $leaf ) );

	$class_map = $base_dir . $sub_dir . 'class-' . $slug . '.php';
	$iface_map = $base_dir . $sub_dir . 'interface-' . $slug . '.php';

	if ( file_exists( $class_map ) ) {
		require_once $class_map;
	} elseif ( file_exists( $iface_map ) ) {
		require_once $iface_map;
	}
} );
