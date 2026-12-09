<?php
/**
 * Mailcap voor de Spam-monitor-tests: vangt elke wp_mail() af (pre_wp_mail) en schrijft een JSONL-regel
 * { to, subject, body } naar $PDK_SM_MAILLOG (standaard sys_get_temp_dir()/pdk-sm-mail.jsonl). Er gaat geen echte mail uit.
 * ALLEEN laden via `wp --require=<dit bestand>`; nooit in mu-plugins of public_html plaatsen.
 */
// --require draait vóór WP geladen is: het filter wordt registreerd zodra WP klaar is.
$pdk_sm_log = getenv( 'PDK_SM_MAILLOG' ) ?: sys_get_temp_dir() . '/pdk-sm-mail.jsonl';
WP_CLI::add_hook( 'after_wp_load', static function () use ( $pdk_sm_log ) {
	add_filter( 'pre_wp_mail', static function ( $short, $atts ) use ( $pdk_sm_log ) {
		file_put_contents( $pdk_sm_log, json_encode( [
			'to'      => $atts['to'],
			'subject' => $atts['subject'],
			'body'    => $atts['message'],
		] ) . "\n", FILE_APPEND );
		return true;
	}, PHP_INT_MAX, 2 );
} );
