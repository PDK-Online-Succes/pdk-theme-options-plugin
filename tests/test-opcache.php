<?php
/**
 * Zelftest voor de module OPcache-controle (H-delen).
 * Normatief: docs/opcache-brief.md §1, §3, §4, §6. Draaien met:  php tests/test-opcache.php
 *
 * Dekt: AC-OC-001, -004 t/m -009, -010, -011 (H) en -012. De L- en T-delen (AC-OC-002, -003, -011 L, -013) staan niet hier.
 *
 * VASTGELEGDE API (waar de brief het openlaat; backend-dev implementeert exact dit):
 *
 *  Bestand modules/opcache/class-pdk-opcache.php, klasse PDK_OPcache, constructor( PDK_Loader $loader ) (zoals alle modules).
 *
 *  PDK_OPcache::collect( array $src = [] ): array
 *      De verzamellaag (D-OC-04) en de pure evaluatie in één statische functie; geeft precies het §4-object terug
 *      (state, message, sapi, opcache, load, checks). Elke sleutel van $src is optioneel; ontbreekt hij, dan telt de echte bron:
 *        'extension_loaded' bool                 echte: extension_loaded( 'Zend OPcache' )
 *        'sapi'             string               echte: PHP_SAPI
 *        'ini'              callable(string):mixed   echte: 'ini_get'; wordt aangeroepen met de enable-directive voor deze SAPI
 *                                                    (cli -> 'opcache.enable_cli', anders 'opcache.enable'); "disabled" als ! $waarde
 *        'callable'         bool                 echte: is_callable van opcache_get_status EN opcache_get_configuration
 *        'status'           callable():mixed     echte: opcache_get_status( false ); wordt ALTIJD met @ aangeroepen
 *        'config'           callable():mixed     echte: opcache_get_configuration(); gebruikt wordt ['directives']
 *        'load'             array|false|null     echte: sys_getloadavg() na function_exists; false/null -> load = null
 *      Alle waarden uit status/config worden op één plek gecast (int, float, bool); nooit een TypeError, nooit een
 *      deling door nul (noemer <= 0 -> check 'unknown').
 *      Meldingen: zie $MSG hieronder; bij 'disabled' bevat de melding de gebruikte directive (opcache.enable of opcache.enable_cli).
 *
 *  PDK_OPcache::render_inline( ?array $data = null ): void
 *      Echo't de tab-HTML (zonder formulier). $data = uitvoer van collect(); null -> collect(). Eisen aan de HTML:
 *        - elk oordeel staat in een rij  <tr data-check="<check-id>" ...>...</tr>  met het tekstlabel
 *          Goed (green) / Let op (orange) / Probleem (red) / Onbekend (unknown);
 *        - bij state != ok: de melding (esc_html), de load, en géén data-check-rijen en géén " MB";
 *        - load als sprintf( '%.2f' ) per waarde ("0.52"), of de tekst "niet beschikbaar" bij load === null;
 *        - formaten uit D-OC-08 (zie AC-OC-004 hieronder).
 *
 *  PDK_Agent_Abilities: register_abilities() registreert 'pdk-theme-options/opcache-get-status' alleen bij class_exists( 'PDK_OPcache' ).
 *      execute_callback = [ $this, 'opcache_get_status' ] (naam vrij, zolang hij via registered_args bereikbaar is): zonder
 *      current_user_can( 'manage_options' ) een WP_Error, anders PDK_OPcache::collect().
 *
 *  PDK_Admin (bronscan): 'opcache' in MODULE_TABS, in $standalone_tabs, in get_tabs() en een case 'opcache' in render_tab_content().
 */

if ( PHP_SAPI !== 'cli' ) {
	exit;
}

$root = dirname( __DIR__ );
$pdk  = $root . '/pdk-theme-options';

define( 'ABSPATH', __DIR__ );
define( 'PDK_CAP_EDIT_CODE', 'pdk_edit_custom_code' );
define( 'PDK_STORAGE_DIR', sys_get_temp_dir() . '/pdk-test-oc-' . getmypid() . '-' . bin2hex( random_bytes( 4 ) ) . '/' );
define( 'PDK_STORAGE_URL', 'https://example.test/pdk/' );
define( 'PDK_PLUGIN_VERSION', 'test' );

$GLOBALS['can_edit']    = true;
$GLOBALS['errors']      = 0;
$GLOBALS['t_checks']    = 0;
$GLOBALS['t_fail']      = 0;
$GLOBALS['registered']  = [];

function current_user_can( string $cap ): bool { return (bool) $GLOBALS['can_edit']; }
function __( string $text, string $domain = '' ): string { return $text; }
function esc_html( $text ): string { return htmlspecialchars( (string) $text, ENT_QUOTES ); }
function esc_attr( $text ): string { return htmlspecialchars( (string) $text, ENT_QUOTES ); }
function esc_url( string $url ): string { return $url; }
function wp_date( string $format, ?int $ts = null ): string { return gmdate( $format, $ts ?? 0 ); }
function wp_mkdir_p( string $dir ): bool { return is_dir( $dir ) || mkdir( $dir, 0777, true ); }
function add_query_arg( $key, $value, $url ) { return $url . '?' . $key . '=' . $value; }
function is_wp_error( $thing ): bool { return $thing instanceof WP_Error; }
function wp_specialchars_decode( string $text ): string { return htmlspecialchars_decode( $text, ENT_QUOTES ); }
function current_time( string $format ): string { return '2026-08-16'; }
function wp_timezone(): DateTimeZone { return new DateTimeZone( 'Europe/Amsterdam' ); }
function is_multisite(): bool { return false; }
function apply_filters( string $hook, $value, ...$args ) { return $value; }
function add_shortcode( string $tag, callable $cb ): void {}
function add_action( string $hook, $cb, int $prio = 10, int $args = 1 ): void {}
function add_filter( string $hook, $cb, int $prio = 10, int $args = 1 ): void {}
function get_option( string $key, $default = false ) { return 'active_plugins' === $key ? [] : ( $GLOBALS['options'] ?? $default ); }
function update_option( string $key, $value, $autoload = null ): bool { $GLOBALS['options'] = $value; return true; }
function wp_register_ability( string $name, array $args ): void {
	$GLOBALS['registered'][]             = $name;
	$GLOBALS['registered_args'][ $name ] = $args;
}

class WP_Error {
	private string $code;
	private string $message;
	public function __construct( string $code = '', string $message = '' ) { $this->code = $code; $this->message = $message; }
	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
}
class PDK_Loader {
	public function add_action( $hook, $obj, $method, $prio = 10, $args = 1 ): void {}
	public function add_filter( $hook, $obj, $method, $prio = 10, $args = 1 ): void {}
}

function check( string $naam, bool $ok, string $extra = '' ): void {
	$GLOBALS['t_checks']++;
	if ( ! $ok ) {
		$GLOBALS['t_fail']++;
		echo "  FOUT  {$naam}" . ( '' !== $extra ? "  [{$extra}]" : '' ) . "\n";
		return;
	}
	echo "  ok    {$naam}\n";
}

/** Voert $fn uit; een Throwable telt als falen. De errorhandler-regel (brief §6) staat in $GLOBALS['errors']. */
function safe( string $naam, callable $fn ): void {
	$GLOBALS['errors'] = 0;
	try {
		$r = $fn();
		$e = $GLOBALS['errors'];
		check( $naam, true === $r && 0 === $e, ( true === $r ? '' : (string) $r ) . ( $e ? " errorhandler telde {$e}" : '' ) );
	} catch ( Throwable $t ) {
		check( $naam, false, get_class( $t ) . ': ' . $t->getMessage() );
	}
}

// Errorhandler-regel: telt alleen meldingen waarvoor error_reporting() & $errno waar is (dus niet die achter een @).
set_error_handler( static function ( int $no, string $str ) {
	if ( error_reporting() & $no ) {
		$GLOBALS['errors']++;
		echo "    (melding: {$str})\n";
	}
	return true;
} );

/** Recursief op sleutel sorteren, zodat de volgorde van sleutels niet meetelt maar typen wel (===). */
function norm( $v ) {
	if ( is_array( $v ) ) {
		$v = array_map( 'norm', $v );
		ksort( $v );
	}
	return $v;
}
function same( $a, $b ): bool { return norm( $a ) === norm( $b ); }

/** Tab-HTML. */
function tab( array $data ): string {
	ob_start();
	try {
		PDK_OPcache::render_inline( $data );
	} finally {
		$html = (string) ob_get_clean();
	}
	return $html;
}

/** Het oordeel-label in de rij van één check, of null als de rij ontbreekt. */
function row( string $html, string $id ): ?string {
	return preg_match( '#<tr[^>]*data-check="' . preg_quote( $id, '#' ) . '"[^>]*>(.*?)</tr>#s', $html, $m ) ? $m[1] : null;
}

const LABELS = [ 'green' => 'Goed', 'orange' => 'Let op', 'red' => 'Probleem', 'unknown' => 'Onbekend' ];

// ---- Fixtures (opcache_get_status( false ) en opcache_get_configuration()) ----
function fx_status( array $over = [] ): array {
	$s = [
		'opcache_enabled'  => true,
		'cache_full'       => false,
		'memory_usage'     => [ 'used_memory' => 73400320, 'free_memory' => 13421773, 'wasted_memory' => 100, 'current_wasted_percentage' => 3.14159 ],
		'interned_strings_usage' => [ 'buffer_size' => 8388608, 'used_memory' => 7549747, 'free_memory' => 838861, 'number_of_strings' => 9000 ],
		'opcache_statistics' => [
			'num_cached_scripts' => 842, 'num_cached_keys' => 1500, 'max_cached_keys' => 16229,
			'hits' => 1234567, 'misses' => 4321, 'opcache_hit_rate' => 99.456,
			'oom_restarts' => 0, 'hash_restarts' => 0, 'manual_restarts' => 7, 'start_time' => 1700000000, 'last_restart_time' => 0,
		],
	];
	foreach ( $over as $k => $v ) {
		if ( is_array( $v ) && isset( $s[ $k ] ) && is_array( $s[ $k ] ) ) {
			$s[ $k ] = $v + $s[ $k ];
		} elseif ( null === $v ) {
			unset( $s[ $k ] );
		} else {
			$s[ $k ] = $v;
		}
	}
	return $s;
}
function fx_config( array $dir = [] ): array {
	return [ 'directives' => $dir + [ 'opcache.memory_consumption' => 134217728, 'opcache.interned_strings_buffer' => 8, 'opcache.max_accelerated_files' => 10000, 'opcache.max_wasted_percentage' => 0.05, 'opcache.validate_timestamps' => true, 'opcache.revalidate_freq' => 2, 'opcache.enable' => true ], 'version' => [], 'blacklist' => [] ];
}
/** Volledig groene web-request ($over = status-overrides, $src = overrides voor de bronnen). */
function fx_src( array $over = [], array $src = [], array $cfg = [] ): array {
	return $src + [
		'extension_loaded' => true,
		'sapi'             => 'fpm-fcgi',
		'ini'              => static fn( string $d ) => '1',
		'callable'         => true,
		'status'           => static fn() => fx_status( $over ),
		'config'           => static fn() => fx_config( $cfg ),
		'load'             => [ 0.52, 0.48, 0.40 ],
	];
}

$MSG = [
	'extension_missing' => 'De OPcache-extensie is niet geladen op deze server.',
	'unavailable'       => 'De OPcache-status is niet volledig op te vragen (disable_functions, opcache.restrict_api of opcache.file_cache_only).',
];
$CHECK_IDS = [ 'cache_full', 'oom_restarts', 'cached_keys', 'wasted', 'hit_rate', 'free_memory', 'interned_strings', 'hash_restarts' ];

// ============================================================================
echo "AC-OC-001 (H) Module, instellingen en tab-registratie\n";
// ============================================================================
require_once $pdk . '/includes/helpers.php';
require_once $pdk . '/includes/class-pdk-settings.php';
require_once $pdk . '/includes/class-pdk-plugin.php';
check( "AC-OC-001 get_defaults()['opcache']['enabled'] === false", false === ( PDK_Settings::get_defaults()['opcache']['enabled'] ?? null ) );
check( 'AC-OC-001 module-label is "OPcache-controle"', 'OPcache-controle' === ( PDK_Settings::module_labels()['opcache'] ?? null ) );
check( 'AC-OC-001 module-omschrijving bestaat', '' !== trim( (string) ( PDK_Settings::module_descriptions()['opcache'] ?? '' ) ) );
$map = ( new ReflectionClass( 'PDK_Plugin' ) )->getDefaultProperties()['module_map'] ?? [];
check( "AC-OC-001 \$module_map['opcache'] wijst naar PDK_OPcache in modules/opcache/class-pdk-opcache.php", 'modules/opcache/class-pdk-opcache.php' === ( $map['opcache']['file'] ?? '' ) && 'PDK_OPcache' === ( $map['opcache']['class'] ?? '' ) );
check( "AC-OC-001 \$module_map['opcache'] wijst naar een bestaand bestand", is_file( $pdk . '/' . ( $map['opcache']['file'] ?? 'bestaat-niet' ) ) );
$adm = (string) file_get_contents( $pdk . '/includes/class-pdk-admin.php' );
check( 'AC-OC-001 opcache staat in MODULE_TABS', 1 === preg_match( "/MODULE_TABS\s*=\s*\[.*?'opcache'\s*=>\s*'OPcache-controle'.*?\];/s", $adm ) );
check( 'AC-OC-001 opcache staat in $standalone_tabs (geen wrapper-form)', 1 === preg_match( "/\\\$standalone_tabs\s*=\s*\[[^\]]*'opcache'[^\]]*\]/", $adm ) );
check( 'AC-OC-001 opcache staat in get_tabs()', 1 === preg_match( "/function get_tabs\(\).*?'opcache'\s*=>\s*__\(\s*'OPcache-controle'/s", $adm ) );
check( "AC-OC-001 render_tab_content() heeft een case 'opcache' die PDK_OPcache::render_inline() aanroept", 1 === preg_match( "/case 'opcache':.*?PDK_OPcache::render_inline\(\)/s", $adm ) );
check( "AC-OC-001 de omschrijving van agent_abilities noemt de OPcache-ability", false !== stripos( (string) ( PDK_Settings::module_descriptions()['agent_abilities'] ?? '' ), 'opcache' ) );

// ============================================================================
echo "\nAC-OC-010 (H) Ability: zonder de klasse ontbreekt de naam\n";
// ============================================================================
require_once $pdk . '/modules/site-settings/class-pdk-site-settings.php';
require_once $pdk . '/modules/agent-abilities/class-pdk-agent-abilities.php';
$GLOBALS['options'] = [ 'site_settings' => [], 'agent_abilities' => [ 'enabled' => true ] ];
$ab = new PDK_Agent_Abilities( new PDK_Loader() );
$names = static function () use ( $ab ): array {
	$GLOBALS['registered'] = $GLOBALS['registered_args'] = [];
	$ab->register_abilities();
	return array_values( preg_grep( '#opcache#', $GLOBALS['registered'] ) );
};
check( 'AC-OC-010 zonder klasse PDK_OPcache geen opcache-ability', ! class_exists( 'PDK_OPcache', false ) && [] === $names() );

// ============================================================================
echo "\nAC-OC-012 (H) Release, CHANGELOG en documentatie\n";
// ============================================================================
$main = (string) file_get_contents( $pdk . '/pdk-theme-options-plugin.php' );
$hv   = preg_match( '/^\s*\*\s*Version:\s*(\d+\.\d+\.\d+)\s*$/m', $main, $hm ) ? $hm[1] : '';
$dv   = preg_match( "/define\(\s*'PDK_PLUGIN_VERSION'\s*,\s*'(\d+\.\d+\.\d+)'\s*\)/", $main, $dm ) ? $dm[1] : '';
check( 'AC-OC-012 header Version: is een geldige semver', '' !== $hv, $hv );
check( "AC-OC-012 define PDK_PLUGIN_VERSION == header", '' !== $dv && $dv === $hv, "header={$hv} define={$dv}" );
check( 'AC-OC-012 versie is minstens 2.15.0', '' !== $hv && version_compare( $hv, '2.15.0', '>=' ), $hv );
$cl = (string) file_get_contents( $root . '/CHANGELOG.md' );
$ok = 1 === preg_match( '/^## \[2\.15\.0\] — \d{4}-\d{2}-\d{2}\s*$(.*?)(?=^## \[|\z)/ms', $cl, $cm );
check( 'AC-OC-012 CHANGELOG heeft de kop "## [2.15.0] — jjjj-mm-dd"', $ok );
check( 'AC-OC-012 CHANGELOG 2.15.0 noemt "OPcache-controle"', $ok && false !== strpos( $cm[1], 'OPcache-controle' ) );
check( 'AC-OC-012 CHANGELOG 2.15.0 noemt opcache-get-status', $ok && false !== strpos( $cm[1], 'opcache-get-status' ) );
check( 'AC-OC-012 README heeft de rij [**OPcache-controle**](docs/modules/opcache.md)', false !== strpos( (string) file_get_contents( $root . '/README.md' ), '[**OPcache-controle**](docs/modules/opcache.md)' ) );
$doc = (string) @file_get_contents( $root . '/docs/modules/opcache.md' );
check( 'AC-OC-012 docs/modules/opcache.md bestaat en noemt enable_cli', '' !== $doc && false !== strpos( $doc, 'enable_cli' ) );
check( 'AC-OC-012 docs/modules/agent-abilities.md noemt opcache-get-status', false !== strpos( (string) @file_get_contents( $root . '/docs/modules/agent-abilities.md' ), 'opcache-get-status' ) );

// ============================================================================
$modfile = $pdk . '/modules/opcache/class-pdk-opcache.php';
if ( ! is_file( $modfile ) ) {
	echo "\nFOUT  module ontbreekt: {$modfile} (klasse PDK_OPcache bestaat nog niet) — gedrags-checks overgeslagen\n";
	check( 'module-bestand modules/opcache/class-pdk-opcache.php bestaat', false, $modfile );
	echo "\nMISLUKT: {$GLOBALS['t_fail']} van {$GLOBALS['t_checks']} checks\n";
	exit( 1 );
}
require_once $modfile;
check( 'klasse PDK_OPcache bestaat en is te construeren met PDK_Loader', class_exists( 'PDK_OPcache', false ) && is_object( new PDK_OPcache( new PDK_Loader() ) ) );

// ============================================================================
echo "\nAC-OC-004 (H) Waarden volgens de spec\n";
// ============================================================================
$expect_ok = [
	'state'   => 'ok', 'message' => null, 'sapi' => 'fpm-fcgi',
	'opcache' => [
		'cache_full'       => false,
		'memory'           => [ 'used' => 73400320, 'free' => 13421773, 'wasted_percentage' => 3.14159 ],
		'interned_strings' => [ 'used' => 7549747, 'buffer_size' => 8388608 ],
		'scripts'          => [ 'num_cached_scripts' => 842, 'num_cached_keys' => 1500, 'max_cached_keys' => 16229 ],
		'hit_rate' => 99.456, 'hits' => 1234567, 'misses' => 4321,
		'restarts' => [ 'oom' => 0, 'hash' => 0, 'manual' => 7 ],
		'start_time' => 1700000000,
		'settings' => [ 'memory_consumption' => 134217728, 'interned_strings_buffer' => 8, 'max_accelerated_files' => 10000, 'max_wasted_percentage' => 0.05, 'validate_timestamps' => true, 'revalidate_freq' => 2 ],
	],
	'load'    => [ 0.52, 0.48, 0.40 ],
	'checks'  => array_fill_keys( $CHECK_IDS, 'green' ),
];
safe( 'AC-OC-004 collect() geeft exact de §4-sleutels en fixture-waarden (typen strikt)', static function () use ( $expect_ok ) {
	$d = PDK_OPcache::collect( fx_src() );
	$e = $expect_ok + [ 'advice' => $d['advice'] ]; // advice: inhoud getest bij D-OC-12.
		return same( $d, $e ) && is_array( $d['advice'] ) ? true : json_encode( $d );
} );
safe( 'AC-OC-004 numerieke strings uit de bron worden gecast naar int/float/bool (één plek)', static function () use ( $expect_ok ) {
	$raw = fx_status( [
		'cache_full'         => '0',
		'memory_usage'       => [ 'used_memory' => '73400320', 'free_memory' => '13421773', 'current_wasted_percentage' => '3.14159' ],
		'interned_strings_usage' => [ 'buffer_size' => '8388608', 'used_memory' => '7549747' ],
		'opcache_statistics' => [ 'num_cached_scripts' => '842', 'num_cached_keys' => '1500', 'max_cached_keys' => '16229', 'hits' => '1234567', 'misses' => '4321', 'opcache_hit_rate' => '99.456', 'manual_restarts' => '7', 'start_time' => '1700000000' ],
	] );
	$d = PDK_OPcache::collect( fx_src( [], [ 'status' => static fn() => $raw ], [ 'opcache.memory_consumption' => '134217728', 'opcache.interned_strings_buffer' => '8', 'opcache.max_accelerated_files' => '10000', 'opcache.max_wasted_percentage' => '0.05', 'opcache.validate_timestamps' => '1', 'opcache.revalidate_freq' => '2' ] ) );
	$e = $expect_ok + [ 'advice' => $d['advice'] ]; // advice: inhoud getest bij D-OC-12.
		return same( $d, $e ) && is_array( $d['advice'] ) ? true : json_encode( $d );
} );
safe( 'AC-OC-004 de tab toont elk D-OC-08-veld in het juiste formaat', static function () {
	$html = tab( PDK_OPcache::collect( fx_src() ) );
	$want = [
		'70 MB' => 'used', '13 MB' => 'free', '3.14%' => 'wasted', '128 MB' => 'memory_consumption', '7 MB' => 'interned used', '8 MB' => 'interned buffer',
		'842' => 'scripts', '1500' => 'keys', '16229' => 'max keys', '99.46%' => 'hit rate', '1234567' => 'hits', '4321' => 'misses',
		'freq 2s' => 'revalidate_freq', 'validate_timestamps aan' => 'validate_timestamps', 'max_wasted_percentage 5%' => 'wasted setting', '3.14%' => 'wasted huidig', wp_date( 'Y-m-d H:i', 1700000000 ) => 'actief sinds', 'nee' => 'cache_full nee',
	];
	foreach ( $want as $s => $wat ) {
		if ( false === strpos( $html, $s ) ) { return "ontbreekt: {$wat} ({$s})"; }
	}
	return true;
} );
safe( 'AC-OC-004 de tab heeft de kolommen Controle, Ingesteld, Huidig, Oordeel en per check-rij een Ingesteld-cel met directive en waarde', static function () {
	global $CHECK_IDS;
	$html = tab( PDK_OPcache::collect( fx_src() ) );
	if ( ! preg_match( '#<thead><tr><th>Controle</th><th>Ingesteld</th><th>Huidig</th><th>Oordeel</th></tr></thead>#', $html ) ) { return 'kopregel klopt niet'; }
	$set = [
		'cache_full' => 'memory_consumption 128 MB', 'free_memory' => 'memory_consumption 128 MB', 'wasted' => 'max_wasted_percentage 5%',
		'interned_strings' => 'interned_strings_buffer 8 MB', 'cached_keys' => 'max_accelerated_files 10000', 'hit_rate' => '–',
		'oom_restarts' => 'memory_consumption 128 MB', 'hash_restarts' => 'max_accelerated_files 10000',
	];
	foreach ( $CHECK_IDS as $id ) {
		$r = row( $html, $id );
		if ( null === $r || 4 !== substr_count( $r, '<td>' ) ) { return "rij {$id}: geen vier cellen"; }
		if ( ! preg_match( '#^<td>[^<]*</td><td>([^<]*)</td>#', $r, $m ) || $set[ $id ] !== $m[1] ) { return "rij {$id}: Ingesteld = " . ( $m[1] ?? '?' ); }
	}
	if ( false === strpos( $html, '<td>Revalidate</td><td>validate_timestamps aan, freq 2s</td>' ) ) { return 'Revalidate-rij'; }
	if ( 8 !== substr_count( $html, 'data-check=' ) ) { return 'aantal data-check-rijen'; }
	return true;
} );
safe( 'AC-OC-004 cache_full = true toont "ja (te klein)"', static function () {
	return false !== strpos( tab( PDK_OPcache::collect( fx_src( [ 'cache_full' => true ] ) ) ), 'ja (te klein)' ) ?: 'ontbreekt';
} );
safe( 'AC-OC-004 render_inline( null ) draait op de echte bronnen zonder melding of fatal', static function () {
	ob_start();
	try { PDK_OPcache::render_inline(); } finally { $h = (string) ob_get_clean(); }
	return '' !== trim( $h ) ?: 'lege uitvoer';
} );
safe( 'AC-OC-004 statisch: opcache_get_status( komt in de modulemap alleen voor met false; geen reset/invalidate (NFR-OC-01)', static function () {
	global $pdk;
	$files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $pdk . '/modules/opcache', FilesystemIterator::SKIP_DOTS ) );
	$n = 0;
	foreach ( $files as $f ) {
		if ( 'php' !== $f->getExtension() ) { continue; }
		$code = '';
		foreach ( token_get_all( (string) file_get_contents( $f->getPathname() ) ) as $t ) {
			if ( is_array( $t ) && in_array( $t[0], [ T_COMMENT, T_DOC_COMMENT ], true ) ) { continue; }
			$code .= is_array( $t ) ? $t[1] : $t;
		}
		preg_match_all( '/opcache_get_status\s*\(\s*([^)]*)\)/', $code, $m );
		foreach ( $m[1] as $arg ) {
			$n++;
			if ( 'false' !== strtolower( trim( $arg ) ) ) { return "opcache_get_status( {$arg} ) in " . $f->getFilename(); }
		}
		if ( preg_match( '/opcache_(reset|invalidate|compile_file)\s*\(/', $code ) ) { return 'schrijf-call in ' . $f->getFilename(); }
	}
	return $n >= 1 ?: 'opcache_get_status( false ) niet gevonden';
} );

// ============================================================================
echo "\nAC-OC-005 (H) Load\n";
// ============================================================================
safe( 'AC-OC-005 geïnjecteerd [0.52, 0.48, 0.40] -> drie floats in de uitvoer en in de tab', static function () {
	$d = PDK_OPcache::collect( fx_src() );
	if ( $d['load'] !== [ 0.52, 0.48, 0.40 ] ) { return json_encode( $d['load'] ); }
	$html = tab( $d );
	foreach ( [ '0.52', '0.48', '0.40' ] as $s ) { if ( false === strpos( $html, $s ) ) { return "tab mist {$s}"; } }
	return true;
} );
safe( 'AC-OC-005 geïnjecteerd false -> load = null en "niet beschikbaar"', static function () {
	$d = PDK_OPcache::collect( fx_src( [], [ 'load' => false ] ) );
	return null === $d['load'] && false !== strpos( tab( $d ), 'niet beschikbaar' ) ?: 'load=' . json_encode( $d['load'] );
} );
safe( 'AC-OC-005 geïnjecteerd null (functie bestaat niet) -> load = null en "niet beschikbaar"', static function () {
	$d = PDK_OPcache::collect( fx_src( [], [ 'load' => null ] ) );
	return null === $d['load'] && false !== strpos( tab( $d ), 'niet beschikbaar' ) ?: 'load=' . json_encode( $d['load'] );
} );
safe( 'AC-OC-005 load staat er ook als state != ok', static function () {
	$d = PDK_OPcache::collect( fx_src( [], [ 'extension_loaded' => false ] ) );
	return [ 0.52, 0.48, 0.40 ] === $d['load'] ?: json_encode( $d['load'] );
} );

// ============================================================================
echo "\nAC-OC-006 (H) Oordeel per check, alle grenzen\n";
// ============================================================================
// [ check-id, naam, status-overrides, config-overrides, verwacht oordeel ]
$cases = [
	[ 'cache_full',       'cache_full false',         [ 'cache_full' => false ], [], 'green' ],
	[ 'cache_full',       'cache_full true',          [ 'cache_full' => true ], [], 'red' ],
	[ 'oom_restarts',     'oom 0',                    [ 'opcache_statistics' => [ 'oom_restarts' => 0 ] ], [], 'green' ],
	[ 'oom_restarts',     'oom 1',                    [ 'opcache_statistics' => [ 'oom_restarts' => 1 ] ], [], 'red' ],
	[ 'cached_keys',      '94/100',                   [ 'opcache_statistics' => [ 'num_cached_keys' => 94, 'max_cached_keys' => 100 ] ], [], 'green' ],
	[ 'cached_keys',      '95/100',                   [ 'opcache_statistics' => [ 'num_cached_keys' => 95, 'max_cached_keys' => 100 ] ], [], 'red' ],
	[ 'cached_keys',      '15417/16229',              [ 'opcache_statistics' => [ 'num_cached_keys' => 15417, 'max_cached_keys' => 16229 ] ], [], 'green' ],
	[ 'cached_keys',      '15418/16229',              [ 'opcache_statistics' => [ 'num_cached_keys' => 15418, 'max_cached_keys' => 16229 ] ], [], 'red' ],
	[ 'wasted',           'wasted 4.99',              [ 'memory_usage' => [ 'current_wasted_percentage' => 4.99 ] ], [], 'green' ],
	[ 'wasted',           'wasted 5.0',               [ 'memory_usage' => [ 'current_wasted_percentage' => 5.0 ] ], [], 'orange' ],
	[ 'hit_rate',         'hit rate 95.0',            [ 'opcache_statistics' => [ 'opcache_hit_rate' => 95.0 ] ], [], 'green' ],
	[ 'hit_rate',         'hit rate 94.99',           [ 'opcache_statistics' => [ 'opcache_hit_rate' => 94.99 ] ], [], 'orange' ],
	[ 'free_memory',      'free 13421773',            [ 'memory_usage' => [ 'free_memory' => 13421773 ] ], [ 'opcache.memory_consumption' => 134217728 ], 'green' ],
	[ 'free_memory',      'free 13421772',            [ 'memory_usage' => [ 'free_memory' => 13421772 ] ], [ 'opcache.memory_consumption' => 134217728 ], 'orange' ],
	[ 'interned_strings', 'interned 7549747/8388608', [ 'interned_strings_usage' => [ 'used_memory' => 7549747, 'buffer_size' => 8388608 ] ], [], 'green' ],
	[ 'interned_strings', 'interned 7549748/8388608', [ 'interned_strings_usage' => [ 'used_memory' => 7549748, 'buffer_size' => 8388608 ] ], [], 'orange' ],
	[ 'hash_restarts',    'hash 0',                   [ 'opcache_statistics' => [ 'hash_restarts' => 0 ] ], [], 'green' ],
	[ 'hash_restarts',    'hash 1',                   [ 'opcache_statistics' => [ 'hash_restarts' => 1 ] ], [], 'orange' ],
];
foreach ( $cases as [ $id, $naam, $over, $cfg, $verwacht ] ) {
	safe( "AC-OC-006 {$id}: {$naam} -> {$verwacht}", static function () use ( $id, $over, $cfg, $verwacht, $CHECK_IDS ) {
		$d = PDK_OPcache::collect( fx_src( $over, [], $cfg ) );
		if ( 'ok' !== $d['state'] ) { return 'state ' . $d['state']; }
		if ( array_keys( $d['checks'] ) !== array_keys( array_flip( $CHECK_IDS ) ) && array_diff( $CHECK_IDS, array_keys( $d['checks'] ) ) ) { return 'checks: ' . json_encode( $d['checks'] ); }
		foreach ( $CHECK_IDS as $c ) {
			$w = $c === $id ? $verwacht : 'green';
			if ( ( $d['checks'][ $c ] ?? null ) !== $w ) { return "checks[{$c}] = " . json_encode( $d['checks'][ $c ] ?? null ) . ", verwacht {$w}"; }
		}
		$html = tab( $d );
		$r    = row( $html, $id );
		if ( null === $r ) { return 'geen <tr data-check="' . $id . '"> in de tab'; }
		foreach ( LABELS as $kleur => $label ) {
			if ( ( $kleur === $verwacht ) !== ( false !== strpos( $r, $label ) ) ) { return "rij {$id}: label {$label} " . ( $kleur === $verwacht ? 'ontbreekt' : 'hoort er niet' ); }
		}
		return true;
	} );
}
safe( 'AC-OC-006 een noemer <= 0 geeft unknown, geen deling door nul (max_cached_keys = 0)', static function () {
	$d = PDK_OPcache::collect( fx_src( [ 'opcache_statistics' => [ 'num_cached_keys' => 5, 'max_cached_keys' => 0 ] ] ) );
	return 'unknown' === $d['checks']['cached_keys'] ?: json_encode( $d['checks'] );
} );

// ============================================================================
echo "\nAC-OC-007 (H) Interned-strings-blok ontbreekt\n";
// ============================================================================
safe( 'AC-OC-007 zonder interned_strings_usage: opcache.interned_strings null, check unknown, rest groen, tab "Onbekend"', static function () use ( $CHECK_IDS ) {
	$d = PDK_OPcache::collect( fx_src( [ 'interned_strings_usage' => null ] ) );
	if ( 'ok' !== $d['state'] ) { return 'state ' . $d['state']; }
	if ( ! array_key_exists( 'interned_strings', $d['opcache'] ) || null !== $d['opcache']['interned_strings'] ) { return 'interned_strings != null'; }
	foreach ( $CHECK_IDS as $c ) {
		$w = 'interned_strings' === $c ? 'unknown' : 'green';
		if ( $d['checks'][ $c ] !== $w ) { return "checks[{$c}] = {$d['checks'][ $c ]}"; }
	}
	$r = row( tab( $d ), 'interned_strings' );
	return null !== $r && false !== strpos( $r, 'Onbekend' ) ?: 'rij of label Onbekend ontbreekt';
} );

// ============================================================================
echo "\nAC-OC-008 (H) Nette toestanden\n";
// ============================================================================
$assert_non_ok = static function ( array $d, string $state, string $msg_has, ?string $msg_exact = null ) {
	if ( $state !== $d['state'] ) { return 'state ' . $d['state']; }
	if ( null !== $msg_exact && $msg_exact !== $d['message'] ) { return 'message: ' . json_encode( $d['message'] ); }
	if ( ! is_string( $d['message'] ) || false === strpos( $d['message'], $msg_has ) ) { return 'message mist ' . $msg_has . ': ' . json_encode( $d['message'] ); }
	if ( null !== $d['opcache'] || [] !== (array) $d['checks'] ) { return 'opcache/checks niet leeg'; }
	if ( false === strpos( json_encode( $d ), '"checks":{}' ) ) { return 'checks serialiseert niet naar {}: ' . json_encode( $d ); }
	$html = tab( $d );
	if ( false === strpos( $html, esc_html( $d['message'] ) ) ) { return 'tab toont de melding niet'; }
	if ( false !== strpos( $html, 'data-check=' ) || false !== strpos( $html, ' MB' ) ) { return 'tab toont waarden of oordelen'; }
	if ( false === strpos( $html, '0.52' ) ) { return 'tab toont de load niet'; }
	return true;
};
safe( 'AC-OC-008 (a) extensie niet geladen -> extension_missing + exacte melding', static function () use ( $assert_non_ok, $MSG ) {
	return $assert_non_ok( PDK_OPcache::collect( fx_src( [], [ 'extension_loaded' => false ] ) ), 'extension_missing', $MSG['extension_missing'], $MSG['extension_missing'] );
} );
safe( 'AC-OC-008 (b) fpm-fcgi, opcache.enable = "0" -> disabled, melding noemt opcache.enable (niet enable_cli)', static function () use ( $assert_non_ok ) {
	$d = PDK_OPcache::collect( fx_src( [], [ 'ini' => static fn( string $k ) => 'opcache.enable' === $k ? '0' : '1' ] ) );
	$r = $assert_non_ok( $d, 'disabled', 'opcache.enable' );
	return true !== $r ? $r : ( false === strpos( (string) $d['message'], 'enable_cli' ) ?: 'melding noemt enable_cli' );
} );
safe( 'AC-OC-008 (b) de enable-directive wordt per SAPI opgevraagd: fpm-fcgi vraagt alleen opcache.enable', static function () {
	$asked = [];
	PDK_OPcache::collect( fx_src( [], [ 'ini' => static function ( string $k ) use ( &$asked ) { $asked[] = $k; return '1'; } ] ) );
	return [ 'opcache.enable' ] === $asked ?: json_encode( $asked );
} );
safe( 'AC-OC-008 (b2) cli, enable = "1", enable_cli = "0" (testsite) -> disabled, melding noemt opcache.enable_cli', static function () use ( $assert_non_ok ) {
	$ini = static fn( string $k ) => 'opcache.enable_cli' === $k ? '0' : '1';
	return $assert_non_ok( PDK_OPcache::collect( fx_src( [], [ 'sapi' => 'cli', 'ini' => $ini ] ) ), 'disabled', 'opcache.enable_cli' );
} );
safe( 'AC-OC-008 (b2) cli, enable = "0" maar enable_cli = "1" -> geen disabled (alleen enable_cli telt onder CLI)', static function () {
	$d = PDK_OPcache::collect( fx_src( [], [ 'sapi' => 'cli', 'ini' => static fn( string $k ) => 'opcache.enable_cli' === $k ? '1' : '0' ] ) );
	return 'ok' === $d['state'] && 'cli' === $d['sapi'] ?: $d['state'];
} );
safe( 'AC-OC-008 (b) ini_get geeft false (directive onbekend) -> disabled', static function () {
	return 'disabled' === PDK_OPcache::collect( fx_src( [], [ 'ini' => static fn( string $k ) => false ] ) )['state'] ?: 'niet disabled';
} );
safe( 'AC-OC-008 (c) statusbron met PHP-warning en false -> unavailable, warning niet in de uitvoer, errorhandler telt niets', static function () use ( $assert_non_ok, $MSG ) {
	$src = fx_src( [], [ 'status' => static function () { trigger_error( 'WARNING-UIT-OPCACHE-ZICHTBAAR?', E_USER_WARNING ); return false; } ] );
	$d   = PDK_OPcache::collect( $src );
	$r   = $assert_non_ok( $d, 'unavailable', 'disable_functions', $MSG['unavailable'] );
	return true !== $r ? $r : ( false === strpos( tab( $d ) . json_encode( $d ), 'ZICHTBAAR' ) ?: 'warning lekt door' );
} );
safe( 'AC-OC-008 (d) status-array zonder memory_usage -> unavailable', static function () use ( $assert_non_ok, $MSG ) {
	return $assert_non_ok( PDK_OPcache::collect( fx_src( [ 'memory_usage' => null ] ) ), 'unavailable', 'file_cache_only', $MSG['unavailable'] );
} );
safe( 'AC-OC-008 (d) status-array zonder opcache_statistics -> unavailable', static function () use ( $assert_non_ok ) {
	return $assert_non_ok( PDK_OPcache::collect( fx_src( [ 'opcache_statistics' => null ] ) ), 'unavailable', 'restrict_api' );
} );
safe( 'AC-OC-008 configuratie is geen array (restrict_api) -> unavailable', static function () use ( $assert_non_ok ) {
	return $assert_non_ok( PDK_OPcache::collect( fx_src( [], [ 'config' => static fn() => false ] ) ), 'unavailable', 'restrict_api' );
} );
safe( 'AC-OC-008 een niet aanroepbare functie (disable_functions) -> unavailable, zonder de bronnen aan te roepen', static function () use ( $assert_non_ok ) {
	$called = false;
	$d = PDK_OPcache::collect( fx_src( [], [ 'callable' => false, 'status' => static function () use ( &$called ) { $called = true; return false; } ] ) );
	$r = $assert_non_ok( $d, 'unavailable', 'disable_functions' );
	return true !== $r ? $r : ( ! $called ?: 'status-bron is toch aangeroepen' );
} );
safe( 'AC-OC-008 volgorde: extension_missing gaat voor disabled; disabled gaat voor unavailable', static function () {
	$a = PDK_OPcache::collect( fx_src( [], [ 'extension_loaded' => false, 'ini' => static fn( string $k ) => '0' ] ) );
	$b = PDK_OPcache::collect( fx_src( [], [ 'callable' => false, 'ini' => static fn( string $k ) => '0' ] ) );
	return 'extension_missing' === $a['state'] && 'disabled' === $b['state'] ?: "{$a['state']} / {$b['state']}";
} );

// ============================================================================
echo "\nAC-OC-009 (H) Escaping en types: <script>x</script>\"' in elk veld\n";
// ============================================================================
safe( 'AC-OC-009 elk veld (ook directives, sapi, ini) met <script>x</script>"\' geeft geen TypeError en een tab zonder <script', static function () {
	$evil  = '<script>x</script>"\'';
	$leaf  = static fn( array $a ): array => array_fill_keys( array_keys( $a ), $evil );
	$st    = fx_status();
	$bad   = [
		'opcache_enabled' => $evil, 'cache_full' => $evil,
		'memory_usage'           => $leaf( $st['memory_usage'] ),
		'interned_strings_usage' => $leaf( $st['interned_strings_usage'] ),
		'opcache_statistics'     => $leaf( $st['opcache_statistics'] ),
	];
	$cfg   = [ 'directives' => array_fill_keys( [ 'opcache.memory_consumption', 'opcache.interned_strings_buffer', 'opcache.max_accelerated_files', 'opcache.max_wasted_percentage', 'opcache.validate_timestamps', 'opcache.revalidate_freq', 'opcache.enable', 'opcache.enable_cli' ], $evil ), 'version' => $evil ];
	$d     = PDK_OPcache::collect( [
		'extension_loaded' => true, 'sapi' => $evil, 'ini' => static fn( string $k ) => $evil, 'callable' => true,
		'status' => static fn() => $bad, 'config' => static fn() => $cfg, 'load' => [ 0.1, 0.2, 0.3 ],
	] );
	if ( 'ok' !== $d['state'] ) { return 'state ' . $d['state']; }
	return false === stripos( tab( $d ), '<script' ) ?: 'tab bevat <script';
} );
safe( 'AC-OC-009 zelfde fixture in toestand disabled en unavailable: geen <script in de tab', static function () {
	$evil = '<script>x</script>"\'';
	foreach ( [ [ 'ini' => static fn( string $k ) => '0' ], [ 'callable' => false ] ] as $o ) {
		$d = PDK_OPcache::collect( $o + [ 'extension_loaded' => true, 'sapi' => $evil, 'ini' => static fn( string $k ) => $evil, 'callable' => true, 'status' => static fn() => $evil, 'config' => static fn() => $evil, 'load' => [ 0.1, 0.2, 0.3 ] ] );
		if ( false !== stripos( tab( $d ), '<script' ) ) { return 'tab bevat <script (state ' . $d['state'] . ')'; }
	}
	return true;
} );

// ============================================================================
echo "\nAC-OC-010 / AC-OC-011 (H) Ability: registratie, rechten en uitvoer\n";
// ============================================================================
safe( 'AC-OC-010 met klasse PDK_OPcache precies één naam: pdk-theme-options/opcache-get-status', static function () use ( $names ) {
	return [ 'pdk-theme-options/opcache-get-status' ] === $names() ?: json_encode( $names() );
} );
safe( 'AC-OC-010 meta, annotaties en input-schema uit D-OC-09', static function () use ( $names ) {
	$names();
	$a = $GLOBALS['registered_args']['pdk-theme-options/opcache-get-status'] ?? [];
	$s = $a['input_schema'] ?? [];
	return 'pdk-theme-options' === ( $a['category'] ?? null )
		&& true === ( $a['meta']['show_in_rest'] ?? null )
		&& true === ( $a['meta']['mcp']['public'] ?? null )
		&& true === ( $a['meta']['annotations']['readonly'] ?? null )
		&& false === ( $a['meta']['annotations']['destructive'] ?? null )
		&& true === ( $a['meta']['annotations']['idempotent'] ?? null )
		&& 'object' === ( $s['type'] ?? null ) && false === ( $s['additionalProperties'] ?? null )
		&& [] === ( $s['default'] ?? null ) && empty( $s['properties'] )
		&& is_callable( $a['permission_callback'] ?? null ) && is_callable( $a['execute_callback'] ?? null )
		?: json_encode( [ $a['meta'] ?? null, $s ] );
} );
safe( 'AC-OC-010 permission callback: true met, false zonder manage_options', static function () use ( $names ) {
	$names();
	$p = $GLOBALS['registered_args']['pdk-theme-options/opcache-get-status']['permission_callback'];
	$GLOBALS['can_edit'] = true;  $met   = $p();
	$GLOBALS['can_edit'] = false; $zonder = $p();
	$GLOBALS['can_edit'] = true;
	return true === $met && false === $zonder ?: json_encode( [ $met, $zonder ] );
} );
safe( 'AC-OC-010 execute callback geeft zonder manage_options een WP_Error, ook als de permission callback omzeild wordt', static function () use ( $names ) {
	$names();
	$e = $GLOBALS['registered_args']['pdk-theme-options/opcache-get-status']['execute_callback'];
	$GLOBALS['can_edit'] = false; $r = $e( [] );
	$GLOBALS['can_edit'] = true;
	return is_wp_error( $r ) ?: 'geen WP_Error';
} );
safe( 'AC-OC-011 execute callback met manage_options geeft een §4-object (echte bronnen: sapi = cli, geldige state, geen fatal)', static function () use ( $names ) {
	$names();
	$e = $GLOBALS['registered_args']['pdk-theme-options/opcache-get-status']['execute_callback'];
	$GLOBALS['can_edit'] = true;
	$r = $e( [] );
	if ( ! is_array( $r ) ) { return 'geen array'; }
	return [ 'advice', 'checks', 'load', 'message', 'opcache', 'sapi', 'state' ] === ( static function ( $a ) { ksort( $a ); return array_keys( $a ); } )( $r )
		&& 'cli' === $r['sapi'] && in_array( $r['state'], [ 'ok', 'extension_missing', 'disabled', 'unavailable' ], true ) ?: json_encode( $r );
} );
safe( 'AC-OC-011 de §4-vorm: precies de sleutels en typen, acht checks met geldige waarden', static function () use ( $CHECK_IDS ) {
	$d = PDK_OPcache::collect( fx_src() );
	$o = $d['opcache'];
	$k = static function ( array $a ): array { ksort( $a ); return array_keys( $a ); };
	$types = is_bool( $o['cache_full'] ) && is_int( $o['memory']['used'] ) && is_int( $o['memory']['free'] ) && is_float( $o['memory']['wasted_percentage'] ) && is_int( $o['settings']['memory_consumption'] )
		&& is_int( $o['interned_strings']['used'] ) && is_int( $o['interned_strings']['buffer_size'] )
		&& is_int( $o['scripts']['num_cached_scripts'] ) && is_int( $o['scripts']['num_cached_keys'] ) && is_int( $o['scripts']['max_cached_keys'] )
		&& is_float( $o['hit_rate'] ) && is_int( $o['hits'] ) && is_int( $o['misses'] )
		&& is_int( $o['restarts']['oom'] ) && is_int( $o['restarts']['hash'] ) && is_int( $o['restarts']['manual'] )
		&& is_int( $o['start_time'] ) && is_int( $o['settings']['memory_consumption'] ) && is_int( $o['settings']['interned_strings_buffer'] ) && is_int( $o['settings']['max_accelerated_files'] )
			&& is_float( $o['settings']['max_wasted_percentage'] ) && is_bool( $o['settings']['validate_timestamps'] ) && is_int( $o['settings']['revalidate_freq'] )
		&& is_array( $d['load'] ) && 3 === count( $d['load'] ) && array_filter( $d['load'], 'is_float' ) === $d['load'];
	return $k( $d ) === [ 'advice', 'checks', 'load', 'message', 'opcache', 'sapi', 'state' ]
			&& $k( $d['advice'] ) === [ 'ini', 'items', 'note' ]
			&& $k( $d['advice']['items'][0] ) === [ 'change', 'current', 'reason', 'recommended', 'setting' ]
		&& $k( $o ) === [ 'cache_full', 'hit_rate', 'hits', 'interned_strings', 'memory', 'misses', 'restarts', 'scripts', 'settings', 'start_time' ]
		&& $k( $o['memory'] ) === [ 'free', 'used', 'wasted_percentage' ]
			&& $k( $o['settings'] ) === [ 'interned_strings_buffer', 'max_accelerated_files', 'max_wasted_percentage', 'memory_consumption', 'revalidate_freq', 'validate_timestamps' ]
		&& $k( $o['scripts'] ) === [ 'max_cached_keys', 'num_cached_keys', 'num_cached_scripts' ]
		&& $k( $o['restarts'] ) === [ 'hash', 'manual', 'oom' ]
		&& 8 === count( $d['checks'] ) && [] === array_diff( $CHECK_IDS, array_keys( $d['checks'] ) )
		&& [] === array_diff( $d['checks'], [ 'green', 'orange', 'red', 'unknown' ] )
		&& $types ?: json_encode( $d );
} );
safe( 'AC-OC-011 elke niet-ok-toestand: opcache null, checks [], message gelijk aan de melding, sapi aanwezig', static function () use ( $MSG ) {
	$gevallen = [
		'extension_missing' => [ [ 'extension_loaded' => false ], $MSG['extension_missing'] ],
		'unavailable (c)'   => [ [ 'status' => static fn() => false ], $MSG['unavailable'] ],
		'unavailable (d)'   => [ [ 'status' => static fn() => [ 'cache_full' => false ] ], $MSG['unavailable'] ],
		'unavailable (fn)'  => [ [ 'callable' => false ], $MSG['unavailable'] ],
	];
	foreach ( $gevallen as $naam => [ $src, $msg ] ) {
		$d = PDK_OPcache::collect( fx_src( [], $src ) );
		if ( null !== $d['opcache'] || null !== $d['advice'] || [] !== (array) $d['checks'] || $msg !== $d['message'] || 'fpm-fcgi' !== $d['sapi'] ) { return "{$naam}: " . json_encode( $d ); }
	}
	$d = PDK_OPcache::collect( fx_src( [], [ 'ini' => static fn( string $k ) => '0' ] ) );
	if ( 'disabled' !== $d['state'] || null !== $d['opcache'] || [] !== (array) $d['checks'] || false === strpos( (string) $d['message'], 'OPcache staat uit' ) ) { return 'disabled: ' . json_encode( $d ); }
	$d = PDK_OPcache::collect( fx_src( [], [ 'sapi' => 'cli', 'ini' => static fn( string $k ) => 'opcache.enable_cli' === $k ? '0' : '1' ] ) );
	return 'disabled' === $d['state'] && null !== $d['message'] && false !== strpos( $d['message'], 'opcache.enable_cli' ) && 'cli' === $d['sapi'] ?: 'disabled (cli): ' . json_encode( $d );
} );

// ============================================================================
echo "\nD-OC-12 (H) Advies\n";
// ============================================================================
/** Testsite-cijfers (brief D-OC-12). */
function fx_site( array $over = [], array $cfg = [] ): array {
	return fx_src( $over + [
		'memory_usage'           => [ 'used_memory' => 103044664, 'free_memory' => 30053688, 'current_wasted_percentage' => 0.834 ],
		'interned_strings_usage' => [ 'buffer_size' => 8388608, 'used_memory' => 8388592 ],
		'opcache_statistics'     => [ 'num_cached_keys' => 2951, 'max_cached_keys' => 16229 ],
	], [], $cfg );
}
function adv( array $src ): array {
	$a = PDK_OPcache::collect( $src )['advice'];
	$m = [];
	foreach ( $a['items'] as $i ) { $m[ $i['setting'] ] = $i; }
	return [ $m, $a ];
}
safe( 'D-OC-12 testsite: memory 128->192, interned 8->16, max_accelerated_files 10000 blijft, revalidate_freq 2->60', static function () {
	[ $m, $a ] = adv( fx_site() );
	$got = array_map( static fn( $i ) => [ $i['current'], $i['recommended'], $i['change'] ], $m );
	$want = [ 'memory_consumption' => [ 128, 192, true ], 'interned_strings_buffer' => [ 8, 16, true ], 'max_accelerated_files' => [ 10000, 10000, false ], 'revalidate_freq' => [ 2, 60, true ] ];
	if ( $got !== $want ) { return json_encode( $got ); }
	if ( "opcache.memory_consumption=192\nopcache.interned_strings_buffer=16\nopcache.revalidate_freq=60" !== $a['ini'] ) { return json_encode( $a['ini'] ); }
	return false !== strpos( $m['interned_strings_buffer']['reason'], '8 van 8 MB gebruikt (≥ 90%)' ) ?: $m['interned_strings_buffer']['reason'];
} );
safe( 'D-OC-12 ini-blok bevat alleen gewijzigde regels; note noemt PHP_INI_SYSTEM en .user.ini', static function () {
	[ , $a ] = adv( fx_site() );
	if ( false !== strpos( $a['ini'], 'max_accelerated_files' ) ) { return 'ongewijzigde regel in ini'; }
	return false !== strpos( $a['note'], 'PHP_INI_SYSTEM' ) && false !== strpos( $a['note'], '.user.ini' ) && false !== strpos( $a['note'], 'PHP_INI_ALL' ) ?: $a['note'];
} );
safe( 'D-OC-12 cache_full -> geheugen minstens 2x huidig', static function () {
	[ $m ] = adv( fx_src( [ 'cache_full' => true ] ) );
	return $m['memory_consumption']['recommended'] >= 256 && $m['memory_consumption']['change'] ?: json_encode( $m['memory_consumption'] );
} );
safe( 'D-OC-12 oom_restarts > 0 -> geheugen minstens 2x huidig', static function () {
	[ $m ] = adv( fx_src( [ 'opcache_statistics' => [ 'oom_restarts' => 2 ] ] ) );
	return $m['memory_consumption']['recommended'] >= 256 ?: json_encode( $m['memory_consumption'] );
} );
safe( 'D-OC-12 keys 9000 bij 10000 -> 20000; keys 2951 bij 10000 blijft', static function () {
	[ $m ] = adv( fx_src( [ 'opcache_statistics' => [ 'num_cached_keys' => 9000, 'max_cached_keys' => 16229 ] ] ) );
	return 20000 === $m['max_accelerated_files']['recommended'] && $m['max_accelerated_files']['change'] ?: json_encode( $m['max_accelerated_files'] );
} );
safe( 'D-OC-12 keys boven wat 100000 aankan -> 100000 met reden; nooit lager dan huidig', static function () {
	[ $m ] = adv( fx_src( [ 'opcache_statistics' => [ 'num_cached_keys' => 50000, 'max_cached_keys' => 65407 ] ] ) );
	if ( 100000 !== $m['max_accelerated_files']['recommended'] || false === strpos( $m['max_accelerated_files']['reason'], '100000' ) ) { return json_encode( $m['max_accelerated_files'] ); }
	[ $m ] = adv( fx_src( [ 'opcache_statistics' => [ 'num_cached_keys' => 70000 ] ], [], [ 'opcache.max_accelerated_files' => 200000 ] ) );
	return 200000 === $m['max_accelerated_files']['recommended'] ?: json_encode( $m['max_accelerated_files'] );
} );
safe( 'D-OC-12 revalidate_freq: 60 of validate_timestamps uit blijft, 59 -> 60', static function () {
	[ $a ] = adv( fx_src( [], [], [ 'opcache.revalidate_freq' => 60 ] ) );
	[ $b ] = adv( fx_src( [], [], [ 'opcache.revalidate_freq' => 2, 'opcache.validate_timestamps' => false ] ) );
	[ $c ] = adv( fx_src( [], [], [ 'opcache.revalidate_freq' => 59 ] ) );
	return ! $a['revalidate_freq']['change'] && ! $b['revalidate_freq']['change'] && 60 === $c['revalidate_freq']['recommended'] ?: 'revalidate';
} );
safe( 'D-OC-12 60%-grens: need = 60% van 128 MB blijft 128, een byte meer geeft 192', static function () {
	$cons = 134217728;
	$lim  = intdiv( 6 * $cons, 10 ); // 80530636 (afgerond naar beneden: 10*need <= 6*cons)
	$mk   = static fn( int $used ) => fx_src( [ 'memory_usage' => [ 'used_memory' => $used, 'current_wasted_percentage' => 0.0 ] ] );
	[ $a ] = adv( $mk( $lim ) );
	[ $b ] = adv( $mk( $lim + 1 ) );
	return 128 === $a['memory_consumption']['recommended'] && 192 === $b['memory_consumption']['recommended'] ?: $a['memory_consumption']['recommended'] . '/' . $b['memory_consumption']['recommended'];
} );
safe( 'D-OC-12 meer dan 60% van 1024 MB -> 1024 met reden', static function () {
	[ $m ] = adv( fx_src( [ 'memory_usage' => [ 'used_memory' => 900 * 1048576, 'current_wasted_percentage' => 0.0 ] ], [], [ 'opcache.memory_consumption' => 1073741824 ] ) );
	return 1024 === $m['memory_consumption']['recommended'] && false !== strpos( $m['memory_consumption']['reason'], '1024 MB is het hoogste advies' ) ?: json_encode( $m['memory_consumption'] );
} );
safe( 'D-OC-12 nooit lager dan huidig: 512 MB met weinig gebruik blijft 512', static function () {
	[ $m ] = adv( fx_src( [], [], [ 'opcache.memory_consumption' => 536870912, 'opcache.interned_strings_buffer' => 128 ] ) );
	return 512 === $m['memory_consumption']['recommended'] && 128 === $m['interned_strings_buffer']['recommended'] && ! $m['memory_consumption']['change'] ?: json_encode( $m );
} );
safe( 'D-OC-12 gezonde fixture: geen wijzigingen, lege ini, tab zegt dat het goed is', static function () {
	$src = fx_src( [], [], [ 'opcache.revalidate_freq' => 60 ] );
	[ $m, $a ] = adv( $src );
	foreach ( $m as $i ) { if ( $i['change'] ) { return 'wijziging: ' . $i['setting']; } }
	$html = tab( PDK_OPcache::collect( $src ) );
	return '' === $a['ini'] && false !== strpos( $html, 'De huidige instellingen zijn goed; geen wijziging nodig.' ) && false === strpos( $html, 'pdk-opcache-ini' ) ?: 'tab/ini';
} );
safe( 'D-OC-12 tab toont de sectie Advies met tabel, Enhance-tabel (Directive/Settings) met alleen gewijzigde regels en de note', static function () {
	$html = tab( PDK_OPcache::collect( fx_site() ) );
	$cell = static fn( string $k, string $v ): string => '<tr><td><code style="user-select:all;">' . $k . '</code></td><td><code style="user-select:all;">' . $v . '</code></td></tr>';
	foreach ( [ '<h3 class="pdk-opcache-advice">Advies</h3>', '<th>Instelling</th><th>Nu</th><th>Advies</th><th>Waarom</th>', 'Enhance', '<th>Directive</th><th>Settings</th>',
		$cell( 'opcache.memory_consumption', '192' ), $cell( 'opcache.interned_strings_buffer', '16' ), $cell( 'opcache.revalidate_freq', '60' ), 'PHP_INI_SYSTEM' ] as $s ) {
		if ( false === strpos( $html, $s ) ) { return "ontbreekt: {$s}"; }
	}
	if ( false !== strpos( $html, 'opcache.max_accelerated_files</code>' ) ) { return 'ongewijzigde directive in Enhance-tabel'; }
	return 4 === substr_count( $html, 'data-advice=' ) && 3 === substr_count( $html, 'font-weight:600' ) ?: 'rijen';
} );
safe( 'D-OC-12 niet-ok: advice null en geen Advies in de tab', static function () {
	$d = PDK_OPcache::collect( fx_src( [], [ 'extension_loaded' => false ] ) );
	return null === $d['advice'] && false === strpos( tab( $d ), 'Advies' ) ?: 'advice bij niet-ok';
} );

echo "\n";
if ( $GLOBALS['t_fail'] > 0 ) {
	echo 'MISLUKT: ' . $GLOBALS['t_fail'] . ' van ' . $GLOBALS['t_checks'] . " checks\n";
	exit( 1 );
}
echo 'OK: ' . $GLOBALS['t_checks'] . " checks geslaagd\n";
