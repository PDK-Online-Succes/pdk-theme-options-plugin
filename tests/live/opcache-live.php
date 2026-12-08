<?php
/**
 * Live-checks (dev.local, WP-CLI) voor de OPcache-controle-module: AC-OC-002, AC-OC-003, AC-OC-011 (L).
 * Elke moduletoggle is een aparte wp eval (modules laden een keer). Draaien:
 *
 *   wpl --user=1 --exec='define("WP_ADMIN", true);' eval-file tests/live/opcache-live.php <modus>
 *
 * Modi: editor-create | editor-delete | tab-off | tab-on | ability-on | ability-null
 * (tab-on = AC-OC-002 aan + AC-OC-003 editor; ability-on = AC-OC-011 user 1 + editor + REST 403;
 *  ability-null = ability moet null zijn). Exit 0 = geslaagd.
 */
if ( ! defined( 'ABSPATH' ) ) { exit( 1 ); }

$mode = $args[0] ?? '';
$fail = 0;
$out  = [];
$ok   = static function ( $n, $c, $d = '' ) use ( &$fail, &$out ) {
	$out[] = ( $c ? 'PASS' : 'FAIL' ) . '  ' . $n . ( '' !== $d ? '  [' . $d . ']' : '' );
	if ( ! $c ) { $fail++; }
};
$finish = static function () use ( &$fail, &$mode, &$out ) {
	echo implode( "\n", $out ) . "\n" . ( $fail ? "RESULT[{$mode}]: {$fail} FAIL\n" : "RESULT[{$mode}]: ALL PASS\n" );
	exit( $fail ? 1 : 0 );
};
$caught = [];
set_error_handler( static function ( $no, $str, $file, $line ) use ( &$caught ) {
	if ( ! ( error_reporting() & $no ) ) { return false; }
	$caught[] = "[{$no}] {$str} @ " . basename( $file ) . ":{$line}";
	return true;
} );

$LOGIN = 'opcache-tmp-editor';
$editor = get_user_by( 'login', $LOGIN );

if ( 'editor-create' === $mode ) {
	$id = wp_insert_user( [ 'user_login' => $LOGIN, 'user_pass' => wp_generate_password( 24 ), 'user_email' => 'opcache-tmp@example.test', 'role' => 'editor' ] );
	$ok( 'editor aangemaakt', ! is_wp_error( $id ) && $id > 0, is_wp_error( $id ) ? $id->get_error_message() : (string) $id );
	$finish();
}
if ( 'editor-delete' === $mode ) {
	require_once ABSPATH . 'wp-admin/includes/user.php';
	$ok( 'editor bestond', (bool) $editor );
	$ok( 'editor verwijderd', $editor && wp_delete_user( $editor->ID ) );
	$ok( 'editor weg', ! get_user_by( 'login', $LOGIN ) );
	$finish();
}

// wp_has_ability eerst: wp_get_ability() op een onbekende naam geeft een _doing_it_wrong-notice van WP-core.
$ability = static fn() => function_exists( 'wp_has_ability' ) && wp_has_ability( 'pdk-theme-options/opcache-get-status' ) ? wp_get_ability( 'pdk-theme-options/opcache-get-status' ) : null;

if ( 'ability-null' === $mode ) {
	$ok( 'opcache module: ' . ( PDK_Settings::is_module_enabled( 'opcache' ) ? 'aan' : 'uit' ) . ', agent_abilities: ' . ( PDK_Settings::is_module_enabled( 'agent_abilities' ) ? 'aan' : 'uit' ), true );
	$ok( 'AC-OC-011 L: ability is null', null === $ability() );
	$ok( 'geen opgevangen meldingen', [] === $caught, implode( ' | ', $caught ) );
	$finish();
}

// --- bootstrap (seo-health-check-brief §6) ---
$ok( 'WP_ADMIN actief', is_admin() );
require_once ABSPATH . 'wp-admin/includes/admin.php';
$SLUG = 'pdk-theme-options';
$HOOK = 'toplevel_page_pdk-theme-options';
$render = static function ( string $tab, int $uid ) use ( $SLUG, $HOOK ) {
	$_GET = $_REQUEST = [ 'page' => $SLUG, 'tab' => $tab ];
	$_SERVER['REQUEST_URI'] = '/wp-admin/admin.php?' . http_build_query( $_GET );
	$GLOBALS['pagenow'] = 'admin.php'; $GLOBALS['plugin_page'] = $SLUG; $GLOBALS['hook_suffix'] = $HOOK;
	wp_set_current_user( $uid );
	do_action( 'admin_menu' ); do_action( 'admin_init' );
	set_current_screen( $HOOK );
	do_action( 'load-' . $HOOK ); do_action( 'admin_enqueue_scripts', $HOOK );
	ob_start();
	do_action( $HOOK );
	$html = ob_get_clean();
	wp_set_current_user( 1 );
	return $html;
};
$active_tab = static function ( string $html ): string {
	return preg_match( '#nav-tab-active[^>]*>([^<]+)<#', $html, $m ) ? trim( html_entity_decode( $m[1] ) ) : '?';
};

if ( 'tab-off' === $mode ) {
	$ok( 'AC-OC-002 module uit', ! PDK_Settings::is_module_enabled( 'opcache' ) );
	$ok( 'AC-OC-002 class_exists(PDK_OPcache,false) false', ! class_exists( 'PDK_OPcache', false ) );
	$html = $render( 'opcache', 1 );
	$tab  = $active_tab( $html );
	$ok( 'AC-OC-002 tab=opcache rendert de Modules-tab', 'Modules' === $tab || false !== stripos( $tab, 'modules' ), 'actieve tab: ' . $tab );
	$ok( 'AC-OC-002 geen OPcache-uitvoer', false === strpos( $html, 'pdk-opcache' ) );
	$ok( 'geen opgevangen meldingen', [] === $caught, implode( ' | ', $caught ) );
	$finish();
}

if ( 'tab-on' === $mode ) {
	$ok( 'AC-OC-002 module aan', PDK_Settings::is_module_enabled( 'opcache' ) );
	$html = $render( 'opcache', 1 );
	$tab  = $active_tab( $html );
	$ok( 'AC-OC-002 "OPcache-controle" is de actieve tab', 'OPcache-controle' === $tab, 'actieve tab: ' . $tab );
	$ok( 'AC-OC-002 geen class="pdk-settings-form"', false === strpos( $html, 'class="pdk-settings-form"' ) );
	$ok( 'AC-OC-002 geen id="submit"', false === strpos( $html, 'id="submit"' ) );
	$data = PDK_OPcache::collect();
	$has_values = false !== strpos( $html, 'data-check="cache_full"' ) && false !== strpos( $html, 'Goed' ) || false !== strpos( $html, 'Let op' ) || false !== strpos( $html, 'Probleem' );
	$has_msg    = null !== $data['message'] && false !== strpos( $html, esc_html( $data['message'] ) );
	$ok( 'AC-OC-002 waarden met oordelen of melding uit §4', 'ok' === $data['state'] ? $has_values : $has_msg, 'state=' . $data['state'] . ' sapi=' . $data['sapi'] );
	preg_match_all( '#<tr data-check="([a-z_]+)">.*?<strong[^>]*>([^<]+)</strong>#s', $html, $m, PREG_SET_ORDER );
	echo 'tab-oordelen: ' . implode( ',', array_map( static fn( $x ) => $x[1] . '=' . $x[2], $m ) ) . "\n";
	$ok( 'geen opgevangen meldingen', [] === $caught, implode( ' | ', $caught ) );
	// AC-OC-003
	$ok( 'AC-OC-003 editor bestaat', (bool) $editor );
	$ok( 'AC-OC-003 editor heeft geen manage_options', $editor && ! user_can( $editor->ID, 'manage_options' ) );
	$h2 = $editor ? $render( 'opcache', $editor->ID ) : 'x';
	$ok( 'AC-OC-003 editor: render_settings_page(tab=opcache) is leeg', '' === trim( $h2 ), 'lengte ' . strlen( $h2 ) );
	$finish();
}

if ( 'ability-on' === $mode ) {
	$ok( 'beide modules aan', PDK_Settings::is_module_enabled( 'opcache' ) && PDK_Settings::is_module_enabled( 'agent_abilities' ) );
	$a = $ability();
	$ok( 'AC-OC-011 L: ability geregistreerd', null !== $a );
	$r = $a->execute( [] );
	$ok( 'AC-OC-011 L user 1: execute geeft geen WP_Error', ! is_wp_error( $r ), is_wp_error( $r ) ? $r->get_error_message() : '' );
	if ( is_array( $r ) ) {
		$ok( 'sapi = cli', 'cli' === $r['sapi'], $r['sapi'] );
		$ok( 'state in {disabled, ok}, niet unavailable', in_array( $r['state'], [ 'disabled', 'ok' ], true ), $r['state'] );
		$ok( 'top-level sleutels exact §4', [ 'state', 'message', 'sapi', 'opcache', 'load', 'checks' ] === array_keys( $r ) );
		if ( 'ok' === $r['state'] ) {
			$ok( 'opcache-sleutels exact §4', [ 'cache_full', 'memory', 'interned_strings', 'scripts', 'hit_rate', 'hits', 'misses', 'restarts', 'start_time', 'revalidate_freq' ] === array_keys( $r['opcache'] ) );
			$ok( 'acht checks', 8 === count( $r['checks'] ) && ! array_diff( $r['checks'], [ 'green', 'orange', 'red', 'unknown' ] ), implode( ',', $r['checks'] ) );
			$ok( 'message null', null === $r['message'] );
		} else {
			$ok( 'disabled: opcache null, checks {}, message noemt enable_cli', null === $r['opcache'] && [] === $r['checks'] && false !== strpos( (string) $r['message'], 'opcache.enable_cli' ), (string) $r['message'] );
		}
		$ok( 'load null of drie floats', null === $r['load'] || ( 3 === count( $r['load'] ) && is_float( $r['load'][0] ) ), wp_json_encode( $r['load'] ) );
		echo 'ability-uitvoer: state=' . $r['state'] . ' json=' . substr( wp_json_encode( $r ), 0, 900 ) . "\n";
	}
	// editor
	$ok( 'editor bestaat', (bool) $editor );
	if ( $editor ) {
		wp_set_current_user( $editor->ID );
		$re = $a->execute( [] );
		$ok( 'AC-OC-011 L editor: execute geeft WP_Error', is_wp_error( $re ), is_wp_error( $re ) ? $re->get_error_code() : 'geen error' );
		$req = new WP_REST_Request( 'GET', '/wp-abilities/v1/abilities/pdk-theme-options/opcache-get-status/run' );
		$res = rest_do_request( $req );
		$ok( 'AC-OC-011 L editor: REST GET /run geeft 403', 403 === $res->get_status(), (string) $res->get_status() );
		wp_set_current_user( 1 );
		$req = new WP_REST_Request( 'GET', '/wp-abilities/v1/abilities/pdk-theme-options/opcache-get-status/run' );
		$res = rest_do_request( $req );
		$ok( 'REST GET als user 1 geeft 200 en state', 200 === $res->get_status() && isset( $res->get_data()['state'] ), (string) $res->get_status() );
	}
	$ok( 'geen opgevangen meldingen', [] === $caught, implode( ' | ', $caught ) );
	$finish();
}
echo "onbekende modus\n"; exit( 2 );
