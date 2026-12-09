<?php
/**
 * Zelftest voor de module Spam-monitor (H-delen).
 * Normatief: docs/spam-monitor-brief.md §1, §3, §4, §6. Draaien met:  php tests/test-spam-monitor.php
 *
 * Dekt: AC-SM-001, -003, -004 (H), -005 (H), -006 (H), -007 (H), -008, -009 (H), -010, -011, -013 (H), -014 en -015.
 * De L- en T-delen (AC-SM-002, -004 L, -005 L, -006 L, -007 L, -009 L, -012, -013 L, -016) staan niet hier.
 * Versiechecks (AC-SM-015) zijn versie-onafhankelijk: minstens 2.16.0 en de 2.16.0-kop blijft ergens in de CHANGELOG staan.
 *
 * VASTGELEGDE API (waar de brief het openlaat; backend-dev implementeert exact dit):
 *
 *  Bestand modules/spam-monitor/includes/class-pdk-spam-detect.php, klasse PDK_Spam_Detect (WP-vrij, alleen statisch):
 *      publieke constanten GAMBLING, BAD_UA, WWW, LINK, OFFSCREEN, HIDDEN, MARKER, ELEMENT, PROBE, HASH_SUFFIX (string, byte-gelijk aan brief §3)
 *      en LIKES (array van precies 3 strings, in de volgorde van D-SM-14).
 *      scan_html( string $html, string $home_host ): array<int,string>      (§3: unieke hits, lijst met sleutels 0..n-1)
 *      session_suspicious( array $session, array $trusted ): bool           (sleutels 'ip', 'ua'; ontbrekend = ''; strikte in_array)
 *      hash_key( string $line ): string                                     (D-SM-13)
 *
 *  Bestand modules/spam-monitor/class-pdk-spam-monitor.php, klasse PDK_Spam_Monitor, constructor( PDK_Loader $loader ).
 *  Het bestand laadt zelf includes/class-pdk-spam-detect.php (require_once) en heeft verder geen neveneffecten.
 *  Alle hooks gaan via $loader->add_action() (nooit direct add_action()); de constructor registreert:
 *      'init'                           -> methode zonder verplichte args; plant 'pdk_sm_daily' als wp_next_scheduled() false geeft
 *                                          met wp_schedule_event( time() + 300, 'daily', 'pdk_sm_daily' )
 *      'pdk_sm_daily'                   -> daily( ?array $findings = null ): null = scan(). Mail alleen als $findings niet leeg is en
 *                                          de hash (D-SM-13) afwijkt van get_option( 'pdk_sm_last_hash' ); slaat altijd hash en
 *                                          pdk_sm_last_scan op (update_option( ..., false ), dus autoload uit)
 *      'wp_create_application_password' -> prioriteit 10, args === 2; callback( $user_id, array $item ) mailt (§4 direct)
 *      'upgrader_process_complete'      -> args === 2; callback( $upgrader, array $extra ); mailt alleen bij type plugin + action install
 *      'admin_post_pdk_spam_scan'       -> handle_scan( ?array $findings = null ): null = scan(). Zonder manage_options wp_die( .., 403 )
 *                                          vóór alles; dan check_admin_referer( 'pdk_spam_scan' ), set_time_limit( 300 ), scan,
 *                                          pdk_sm_last_scan opslaan, wp_safe_redirect( ...page=pdk-theme-options&tab=spam_monitor... ) + exit.
 *                                          Mailt nooit en raakt pdk_sm_last_hash niet aan.
 *      Met WP_CLI gedefinieerd en truthy: WP_CLI::add_command( 'pdk-scan', [ $this, 'cli' ] ), geen registratie zonder WP_CLI.
 *  Methodes die de test direct aanroept:
 *      public static scan(): array                      echte scan tegen $wpdb (alleen L/T); schrijft pdk_sm_admins, NIET pdk_sm_last_scan
 *      public        cli(): void                        = cli_report( self::scan() )
 *      public        cli_report( array $findings ): void  slaat pdk_sm_last_scan op, dan: leeg -> WP_CLI::success( 'Niets verdachts gevonden.' );
 *                                                       anders WP_CLI::line() per bevinding (control chars [\x00-\x08\x0B-\x1F\x7F] -> '?')
 *                                                       en daarna WP_CLI::halt( 1 ). Mailt nooit; raakt pdk_sm_last_hash niet aan.
 *      public static email(): string                   constante PDK_SM_EMAIL; anders opgeslagen e-mail als niet leeg; anders get_option( 'admin_email' )
 *      public static trusted_ips(): array              is PDK_SM_TRUSTED_IPS gedefinieerd (ook ''): explode op ',', trim, filter, array_values; anders opgeslagen lijst
 *      public static save( array $input ): array       $input = [ 'email' => string, 'trusted_ips' => string ] (al unslashed; ontbrekende sleutel = ongemoeid).
 *                                                       Geeft [ 'errors' => [ 'email' => melding, 'trusted_ips' => melding ] ]; elke melding bevat de foute waarde.
 *                                                       Bij een fout wordt niets opgeslagen (geen update_option). IP's: komma of regel, trim, lege delen weg,
 *                                                       FILTER_VALIDATE_IP, ontdubbeld (volgorde behouden), array_values. Opslaan vervangt de hele sub-array
 *                                                       pdk_theme_options['spam_monitor'] via PDK_Settings::get() + update_option( PDK_Settings::OPTION_KEY, .. ),
 *                                                       met behoud van 'enabled' en alle andere sleutels.
 *      public static render_inline( ?array $last_scan = null ): void
 *                                                       null -> get_option( 'pdk_sm_last_scan' ) ( geen array = "Nog geen scan uitgevoerd." ). Echo't de tab:
 *                                                       twee losse <form>s (geen class pdk-settings-form, niet genest):
 *                                                        1. scan-formulier: method post, action admin-post.php, hidden name="action" value="pdk_spam_scan",
 *                                                           wp_nonce_field( 'pdk_spam_scan' );
 *                                                        2. instellingenformulier: hidden action=pdk_save_settings, hidden pdk_tab=spam_monitor,
 *                                                           wp_nonce_field( 'pdk_save_settings' ), velden name="spam_monitor[email]" en name="spam_monitor[trusted_ips]"
 *                                                           (input/textarea). Bij een gedefinieerde constante heeft dat veld het attribuut disabled en staat er
 *                                                           de tekst "Ingesteld in wp-config.php" (precies één keer per door een constante bestuurd veld, nergens anders)
 *                                                           met de constantenaam en de waarde.
 *                                                       Laatste scan: wp_date( 'Y-m-d H:i', time ), "Niets verdachts gevonden." bij 0 bevindingen, anders per bevinding
 *                                                       een <li> (esc_html) in <ul class="pdk-sm-findings">; nooit als link.
 *  PDK_Agent_Abilities: register_abilities() registreert 'pdk-theme-options/spam-get-findings' alleen bij class_exists( 'PDK_Spam_Monitor' ).
 *      Beschrijving bevat het woord "onbetrouwbaar". execute_callback (naam vrij): zonder manage_options WP_Error met code 'pdk_forbidden'; anders
 *      uitsluitend get_option( 'pdk_sm_last_scan' ) -> [ 'scanned_at' => int|null, 'findings' => string[] ] (geen $wpdb, geen update_option).
 *  PDK_Plugin: load_modules() roept in de skip-tak voor 'spam_monitor' wp_unschedule_hook( 'pdk_sm_daily' ) aan zonder het modulebestand te laden;
 *      deactivate() roept altijd wp_unschedule_hook( 'pdk_sm_daily' ) aan (ook als de losse SEO-plugin actief is).
 *  PDK_Admin (bronscan): 'spam_monitor' => 'Spam-monitor' in MODULE_TABS, in $standalone_tabs, in get_tabs(), een case 'spam_monitor' in
 *      render_tab_content() die PDK_Spam_Monitor::render_inline() aanroept, en in handle_save() een case 'spam_monitor' achter
 *      class_exists( 'PDK_Spam_Monitor' ) die PDK_Spam_Monitor::save( aanroept.
 *  Alleen deze WP-functies mogen in de module voorkomen (de stubs hieronder): zie het blok "stubs".
 *
 * Kindprocessen: (1) dit bestand zelf met argument "consts <scenario>" (constanten PDK_SM_*), (2) een tijdelijke harness voor uninstall.php
 * met dezelfde stubs als tests/test-seo-health-check.php:52-75 (+ opnemende delete_option/wp_unschedule_hook).
 */

if ( PHP_SAPI !== 'cli' ) {
	exit;
}

$root = dirname( __DIR__ );
$pdk  = $root . '/pdk-theme-options';

// Het kindproces voor uninstall.php (AC-SM-014); scenario-loos, uitvoer = JSON met de opgenomen aanroepen.
$harness_code = <<<'HARNESS'
<?php
$GLOBALS['pdk_dir'] = getenv( 'PDK_T_ROOT' );
define( 'ABSPATH', $GLOBALS['pdk_dir'] . '/tests/' );
define( 'WP_UNINSTALL_PLUGIN', 'pdk-theme-options/pdk-theme-options-plugin.php' );
$tmp = sys_get_temp_dir() . '/pdk-sm-un-' . getmypid() . '-' . bin2hex( random_bytes( 4 ) );
mkdir( $tmp . '/uploads', 0777, true );

$GLOBALS['blog']   = 1;
$GLOBALS['stack']  = [];
$GLOBALS['dopts']  = [];
$GLOBALS['unsched'] = [];

class T_WPDB {
	public $prefix = 'wp_';
	public $options = 'wp_options';
	public $postmeta = 'wp_postmeta';
	public function query( $sql ) { return 0; }
	public function prepare( $q, ...$a ) { return $q; }
	public function esc_like( $t ) { return $t; }
	public function delete( ...$a ) { return 0; }
}
$wpdb = new T_WPDB();

function is_multisite() { return false; }
function get_option( $k, $d = false ) { return 'active_plugins' === $k ? [] : $d; }
function get_site_option( $k, $d = false ) { return $d; }
function get_sites( $a ) { return [ 1 ]; }
function switch_to_blog( $id ) { $GLOBALS['stack'][] = $GLOBALS['blog']; $GLOBALS['blog'] = $id; }
function restore_current_blog() { $GLOBALS['blog'] = array_pop( $GLOBALS['stack'] ); }
function delete_option( $k ) { $GLOBALS['dopts'][] = $k; return true; }
function delete_site_option( $k ) { return true; }
function delete_transient( $k ) { return true; }
function delete_site_transient( $k ) { return true; }
function delete_metadata( ...$a ) { return true; }
function wp_unschedule_hook( $h ) { $GLOBALS['unsched'][] = $h; return 0; }
function wp_get_upload_dir() { return [ 'basedir' => $GLOBALS['tmp_up'] ]; }
function trailingslashit( $p ) { return rtrim( $p, '/\\' ) . '/'; }
function wp_delete_file( $f ) { @unlink( $f ); }
function get_users( $a ) { return []; }
function get_role( $n ) { return null; }
function wp_roles() { return (object) [ 'roles' => [] ]; }
$GLOBALS['tmp_up'] = $tmp . '/uploads';

require $GLOBALS['pdk_dir'] . '/pdk-theme-options/uninstall.php';

echo json_encode( [ 'dopts' => $GLOBALS['dopts'], 'unsched' => $GLOBALS['unsched'] ] );
exit( 0 );
HARNESS;

define( 'ABSPATH', __DIR__ . '/' );
define( 'PDK_PLUGIN_DIR', $pdk . '/' );
define( 'PDK_PLUGIN_URL', 'https://example.test/pdk/' );
define( 'PDK_PLUGIN_VERSION', 'test' );
define( 'PDK_CAP_EDIT_CODE', 'pdk_edit_custom_code' );
define( 'PDK_STORAGE_DIR', sys_get_temp_dir() . '/pdk-test-sm-' . getmypid() . '-' . bin2hex( random_bytes( 4 ) ) . '/' );
define( 'PDK_STORAGE_URL', 'https://example.test/pdk/' );

$GLOBALS['t_checks'] = 0;
$GLOBALS['t_fail']   = 0;
$GLOBALS['errors']   = 0;

// ============================================================================
// stubs
// ============================================================================
$GLOBALS['opts']         = [];
$GLOBALS['calls']        = [];   // [ naam, ... ] van update_option/delete_option/wp_schedule_event/check_admin_referer
$GLOBALS['mails']        = [];
$GLOBALS['cron']         = [];
$GLOBALS['unsched']      = [];
$GLOBALS['sched']        = [];
$GLOBALS['can']          = true;
$GLOBALS['user']         = null;
$GLOBALS['loader']       = [];   // opnemende PDK_Loader: [ type, hook, component, callback, prio, args ]
$GLOBALS['direct_hooks'] = [];
$GLOBALS['registered']   = [];
$GLOBALS['registered_args'] = [];
$GLOBALS['wpdb_calls']   = [];

class T_Die extends Exception { public $http; public function __construct( $http ) { parent::__construct( 'wp_die ' . $http ); $this->http = $http; } }
class T_Redirect extends Exception { public $url; public function __construct( $url ) { parent::__construct( 'redirect' ); $this->url = $url; } }
class T_Halt extends Exception { public $exit; public function __construct( $exit ) { parent::__construct( 'halt' ); $this->exit = $exit; } }
class T_User {
	public $ID; public $user_login;
	public function __construct( $id = 0, $login = '' ) { $this->ID = $id; $this->user_login = $login; }
	public function exists(): bool { return $this->ID > 0; }
}
class WP_Error {
	private string $code; private string $message;
	public function __construct( string $code = '', string $message = '' ) { $this->code = $code; $this->message = $message; }
	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
}
/** Opnemende PDK_Loader (brief AC-SM-006): onthoudt hook, component, methode, prioriteit en aantal args. */
class PDK_Loader {
	public function add_action( $hook, $obj, $method, $prio = 10, $args = 1 ): void { $GLOBALS['loader'][] = [ 'action', $hook, $obj, $method, $prio, $args ]; }
	public function add_filter( $hook, $obj, $method, $prio = 10, $args = 1 ): void { $GLOBALS['loader'][] = [ 'filter', $hook, $obj, $method, $prio, $args ]; }
}
class WP_CLI {
	public static $cmds = []; public static $out = [];
	public static function add_command( $name, $cb, $args = [] ) { self::$cmds[ $name ] = $cb; }
	public static function success( $m ) { self::$out[] = [ 'success', $m ]; }
	public static function line( $m = '' ) { self::$out[] = [ 'line', $m ]; }
	public static function log( $m ) { self::$out[] = [ 'log', $m ]; }
	public static function warning( $m ) { self::$out[] = [ 'warning', $m ]; }
	public static function error( $m, $exit = true ) { self::$out[] = [ 'error', $m ]; throw new T_Halt( 1 ); }
	public static function halt( $code ) { self::$out[] = [ 'halt', $code ]; throw new T_Halt( $code ); }
}
/** $wpdb-spion: elke methodeaanroep telt als query. */
class T_WPDB {
	public $prefix = 'wp_'; public $posts = 'wp_posts'; public $options = 'wp_options'; public $usermeta = 'wp_usermeta';
	public function __call( $n, $a ) { $GLOBALS['wpdb_calls'][] = $n; return []; }
}

function __( $t, $d = '' ) { return $t; }
function _x( $t, $c, $d = '' ) { return $t; }
function esc_html__( $t, $d = '' ) { return htmlspecialchars( (string) $t, ENT_QUOTES ); }
function esc_attr__( $t, $d = '' ) { return htmlspecialchars( (string) $t, ENT_QUOTES ); }
function esc_html_e( $t, $d = '' ) { echo htmlspecialchars( (string) $t, ENT_QUOTES ); }
function esc_attr_e( $t, $d = '' ) { echo htmlspecialchars( (string) $t, ENT_QUOTES ); }
function _e( $t, $d = '' ) { echo $t; }
function esc_html( $t ): string { return htmlspecialchars( (string) $t, ENT_QUOTES ); }
function esc_attr( $t ): string { return htmlspecialchars( (string) $t, ENT_QUOTES ); }
function esc_url( $u ): string { return htmlspecialchars( (string) $u, ENT_QUOTES ); }
function esc_textarea( $t ): string { return htmlspecialchars( (string) $t, ENT_QUOTES ); }
function wp_kses_post( $t ) { return strip_tags( (string) $t, '<code><strong><em><br>' ); }
function sanitize_text_field( $t ) { return trim( strip_tags( (string) $t ) ); }
function sanitize_email( $t ) { return trim( (string) $t ); }
function sanitize_key( $k ) { return strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', (string) $k ) ); }
function wp_unslash( $v ) { return $v; }
function is_email( $e ) { return false !== filter_var( $e, FILTER_VALIDATE_EMAIL ) ? $e : false; }
function is_wp_error( $t ): bool { return $t instanceof WP_Error; }
function wp_date( string $f, ?int $ts = null ): string { return gmdate( $f, ( $ts ?? 0 ) + 3600 ); } // bewust +1 uur: bewijst dat wp_date gebruikt wordt, niet gmdate
function current_time( string $f ): string { return 'mysql' === $f ? '2026-12-09 10:00:00' : '2026-12-09'; }
function number_format_i18n( $n, $d = 0 ) { return number_format( (float) $n, $d ); }
function wp_json_encode( $v, $f = 0 ) { return json_encode( $v, $f ); }
function maybe_unserialize( $v ) { return is_string( $v ) && is_serialized_t( $v ) ? unserialize( $v, [ 'allowed_classes' => false ] ) : $v; }
function is_serialized_t( $s ) { return (bool) preg_match( '/^[aOsibd]:/', $s ); }
function is_multisite(): bool { return false; }
function apply_filters( string $h, $v, ...$a ) { return $v; }
function add_shortcode( string $t, callable $cb ): void {}
function add_action( $hook, $cb, int $prio = 10, int $args = 1 ): void { $GLOBALS['direct_hooks'][] = $hook; }
function add_filter( $hook, $cb, int $prio = 10, int $args = 1 ): void { $GLOBALS['direct_hooks'][] = $hook; }
function home_url( $p = '' ) { return 'https://home.test' . $p; }
function admin_url( $p = '' ) { return 'https://home.test/wp-admin/' . $p; }
function wp_parse_url( $u, $c = -1 ) { return parse_url( $u, $c ); }
function add_query_arg( $a, $b = null, $c = null ) {
	if ( is_array( $a ) ) { $url = (string) $b; $args = $a; } else { $url = (string) $c; $args = [ $a => $b ]; }
	return $url . ( false === strpos( $url, '?' ) ? '?' : '&' ) . http_build_query( $args );
}
function current_user_can( $cap ): bool { return (bool) $GLOBALS['can']; }
function wp_get_current_user() { return $GLOBALS['user'] ?? new T_User(); }
function get_option( $k, $d = false ) { return array_key_exists( $k, $GLOBALS['opts'] ) ? $GLOBALS['opts'][ $k ] : $d; }
function update_option( $k, $v, $autoload = null ) { $GLOBALS['calls'][] = [ 'update_option', $k, $autoload ]; $GLOBALS['opts'][ $k ] = $v; return true; }
function delete_option( $k ) { $GLOBALS['calls'][] = [ 'delete_option', $k ]; unset( $GLOBALS['opts'][ $k ] ); return true; }
function get_site_option( $k, $d = false ) { return $d; }
function wp_mail( ...$a ) { $GLOBALS['mails'][] = $a; return true; }
function wp_die( $m = '', $t = '', $a = [] ) {
	$http = is_int( $t ) ? $t : ( is_array( $a ) && isset( $a['response'] ) ? $a['response'] : ( is_int( $a ) ? $a : 500 ) );
	throw new T_Die( $http );
}
function check_admin_referer( $action = -1, $q = '_wpnonce' ) { $GLOBALS['calls'][] = [ 'check_admin_referer', $action ]; return 1; }
function wp_safe_redirect( $url, $status = 302 ) { throw new T_Redirect( $url ); }
function wp_redirect( $url, $status = 302 ) { throw new T_Redirect( $url ); }
function wp_nonce_field( $action = -1, $name = '_wpnonce', $referer = true, $echo = true ) {
	$h = '<input type="hidden" id="' . $name . '" name="' . $name . '" value="nonce-' . $action . '" />';
	if ( $echo ) { echo $h; }
	return $h;
}
function submit_button( $text = 'Save', $type = 'primary', $name = 'submit', $wrap = true, $other = null ) { echo '<button type="submit" class="button button-' . $type . '">' . htmlspecialchars( $text ) . '</button>'; }
function disabled( $d, $c = true, $echo = true ) { $r = ( (string) $d === (string) $c ) ? " disabled='disabled'" : ''; if ( $echo ) { echo $r; } return $r; }
function checked( $d, $c = true, $echo = true ) { $r = ( (string) $d === (string) $c ) ? " checked='checked'" : ''; if ( $echo ) { echo $r; } return $r; }
function wp_next_scheduled( $hook, $args = [] ) { return $GLOBALS['cron'][ $hook ] ?? false; }
function wp_schedule_event( $ts, $rec, $hook, $args = [], $wp_error = false ) { $GLOBALS['sched'][] = [ $ts, $rec, $hook ]; $GLOBALS['cron'][ $hook ] = $ts; return true; }
function wp_unschedule_hook( $hook, $wp_error = false ) { $GLOBALS['unsched'][] = $hook; unset( $GLOBALS['cron'][ $hook ] ); return 0; }
function flush_rewrite_rules( $h = true ) {}
function get_users( $a = [] ) { return []; }
function get_plugins( $f = '' ) { return []; }
function wp_register_ability( string $name, array $args ): void { $GLOBALS['registered'][] = $name; $GLOBALS['registered_args'][ $name ] = $args; }
function wp_register_ability_category( string $slug, array $args ): void {}

/** Zet alle stubs terug naar een schone stand. $opts komt bovenop de standaard (admin_email). */
function fresh( array $opts = [] ): void {
	$GLOBALS['opts']  = $opts + [ 'admin_email' => 'admin@example.test' ];
	$GLOBALS['calls'] = $GLOBALS['mails'] = $GLOBALS['cron'] = $GLOBALS['unsched'] = $GLOBALS['sched'] = $GLOBALS['loader'] = $GLOBALS['direct_hooks'] = $GLOBALS['wpdb_calls'] = [];
	$GLOBALS['can']   = true;
	$GLOBALS['user']  = null;
	WP_CLI::$out      = [];
	unset( $_SERVER['REMOTE_ADDR'], $_SERVER['HTTP_USER_AGENT'] );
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
		check( $naam, true === $r && 0 === $e, ( true === $r ? '' : ( is_string( $r ) ? $r : json_encode( $r ) ) ) . ( $e ? " errorhandler telde {$e}" : '' ) );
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

function norm( $v ) {
	if ( is_array( $v ) ) {
		$v = array_map( 'norm', $v );
		ksort( $v );
	}
	return $v;
}
function same( $a, $b ): bool { return norm( $a ) === norm( $b ); }

function hook_cb( string $hook ): ?array {
	foreach ( $GLOBALS['loader'] as $c ) { if ( $c[1] === $hook ) { return [ $c[2], $c[3] ]; } }
	return null;
}
function hook_calls( string $hook ): array { return array_values( array_filter( $GLOBALS['loader'], static fn( $c ) => $c[1] === $hook ) ); }
function new_module(): PDK_Spam_Monitor {
	$GLOBALS['loader'] = $GLOBALS['direct_hooks'] = [];
	return new PDK_Spam_Monitor( new PDK_Loader() );
}
function tab( ?array $last = null ): string {
	ob_start();
	try { PDK_Spam_Monitor::render_inline( $last ); } finally { $html = (string) ob_get_clean(); }
	return $html;
}
function mails_n(): int { return count( $GLOBALS['mails'] ); }
function last_scan_opt() { return $GLOBALS['opts']['pdk_sm_last_scan'] ?? null; }
function option_writes( string $key ): array { return array_values( array_filter( $GLOBALS['calls'], static fn( $c ) => 'update_option' === $c[0] && $c[1] === $key ) ); }
function tag_for( string $html, string $name ): ?string {
	return preg_match( '#<(?:input|textarea|select)\b[^>]*\bname="' . preg_quote( $name, '#' ) . '"[^>]*>#', $html, $m ) ? $m[0] : null;
}
function is_disabled( ?string $tag ): bool { return null !== $tag && 1 === preg_match( '#\sdisabled\b#', $tag ); }
/** Alle <form>-blokken: [ [ attrs-string, inner ], ... ]. */
function forms( string $html ): array { preg_match_all( '#<form\b([^>]*)>(.*?)</form>#s', $html, $m, PREG_SET_ORDER ); return array_map( static fn( $f ) => [ $f[1], $f[2] ], $m ); }
function hidden_has( string $inner, string $name, string $value ): bool {
	preg_match_all( '#<input\b[^>]*>#', $inner, $m );
	foreach ( $m[0] as $tag ) {
		if ( preg_match( '#\bname="' . preg_quote( $name, '#' ) . '"#', $tag ) && preg_match( '#\bvalue="' . preg_quote( $value, '#' ) . '"#', $tag ) ) { return true; }
	}
	return false;
}

// ============================================================================
// Kindproces: constanten (AC-SM-010 c). Aangeroepen als: php test-spam-monitor.php consts <scenario>
// ============================================================================
if ( isset( $argv[1] ) && 'consts' === $argv[1] ) {
	$scen = $argv[2] ?? '';
	if ( 'both' === $scen ) {
		define( 'PDK_SM_EMAIL', 'const@example.test' );
		define( 'PDK_SM_TRUSTED_IPS', ' 198.51.100.1 , ,203.0.113.7 ' );
	} elseif ( 'ips_empty' === $scen ) {
		define( 'PDK_SM_TRUSTED_IPS', '' );
	}
	require_once $pdk . '/includes/helpers.php';
	require_once $pdk . '/includes/class-pdk-settings.php';
	require_once $pdk . '/modules/spam-monitor/class-pdk-spam-monitor.php';
	fresh( [ 'pdk_theme_options' => [ 'other' => [ 'x' => 1 ], 'spam_monitor' => [ 'enabled' => true, 'email' => 'stored@example.test', 'trusted_ips' => [ '192.0.2.77' ] ] ] ] );
	$before = $GLOBALS['opts']['pdk_theme_options'];
	$html   = tab( [ 'time' => 1765270000, 'findings' => [] ] );
	PDK_Spam_Monitor::save( [] );
	echo json_encode( [
		'email'     => PDK_Spam_Monitor::email(),
		'ips'       => PDK_Spam_Monitor::trusted_ips(),
		'email_dis' => is_disabled( tag_for( $html, 'spam_monitor[email]' ) ),
		'ips_dis'   => is_disabled( tag_for( $html, 'spam_monitor[trusted_ips]' ) ),
		'email_tag' => null !== tag_for( $html, 'spam_monitor[email]' ),
		'ips_tag'   => null !== tag_for( $html, 'spam_monitor[trusted_ips]' ),
		'ingesteld' => substr_count( $html, 'Ingesteld in wp-config.php' ),
		'has_email_const' => false !== strpos( $html, 'PDK_SM_EMAIL' ),
		'has_ips_const'   => false !== strpos( $html, 'PDK_SM_TRUSTED_IPS' ),
		'has_email_val'   => false !== strpos( $html, 'const@example.test' ),
		'has_ips_val'     => false !== strpos( $html, '203.0.113.7' ),
		'unchanged' => $GLOBALS['opts']['pdk_theme_options'] === $before,
	] );
	exit( 0 );
}

// ============================================================================
echo "AC-SM-001 (H) Module, instellingen en registratie\n";
// ============================================================================
require_once $pdk . '/includes/helpers.php';
require_once $pdk . '/includes/class-pdk-settings.php';
require_once $pdk . '/includes/class-pdk-plugin.php';
fresh();
check( "AC-SM-001 get_defaults()['spam_monitor'] === [enabled=>false, email=>'', trusted_ips=>[]]", [ 'enabled' => false, 'email' => '', 'trusted_ips' => [] ] === ( PDK_Settings::get_defaults()['spam_monitor'] ?? null ) );
check( 'AC-SM-001 module-label is "Spam-monitor"', 'Spam-monitor' === ( PDK_Settings::module_labels()['spam_monitor'] ?? null ) );
check( 'AC-SM-001 module-omschrijving bestaat', '' !== trim( (string) ( PDK_Settings::module_descriptions()['spam_monitor'] ?? '' ) ) );
check( 'AC-SM-001 spam_monitor is niet always-on (uitschakelbaar)', ! PDK_Settings::module_always_on( 'spam_monitor' ) );
check( 'AC-SM-001 standaard uit: is_module_enabled() false zonder opgeslagen instellingen', false === PDK_Settings::is_module_enabled( 'spam_monitor' ) );
fresh( [ 'pdk_theme_options' => [ 'spam_monitor' => [ 'enabled' => true ] ] ] );
check( 'AC-SM-001 enabled => true in de opties schakelt de module in', true === PDK_Settings::is_module_enabled( 'spam_monitor' ) );
fresh();
$map = ( new ReflectionClass( 'PDK_Plugin' ) )->getDefaultProperties()['module_map'] ?? [];
check( "AC-SM-001 \$module_map['spam_monitor'] wijst naar PDK_Spam_Monitor in modules/spam-monitor/class-pdk-spam-monitor.php", 'modules/spam-monitor/class-pdk-spam-monitor.php' === ( $map['spam_monitor']['file'] ?? '' ) && 'PDK_Spam_Monitor' === ( $map['spam_monitor']['class'] ?? '' ) );
check( "AC-SM-001 \$module_map['spam_monitor'] wijst naar een bestaand bestand met class PDK_Spam_Monitor", is_file( $pdk . '/' . ( $map['spam_monitor']['file'] ?? 'bestaat-niet' ) ) && 1 === preg_match( '/^\s*(?:final\s+)?class\s+PDK_Spam_Monitor\b/m', (string) @file_get_contents( $pdk . '/' . ( $map['spam_monitor']['file'] ?? '' ) ) ) );
$adm = (string) file_get_contents( $pdk . '/includes/class-pdk-admin.php' );
check( 'AC-SM-001 spam_monitor staat in MODULE_TABS', 1 === preg_match( "/MODULE_TABS\s*=\s*\[.*?'spam_monitor'\s*=>\s*'Spam-monitor'.*?\];/s", $adm ) );
check( 'AC-SM-001 spam_monitor staat in $standalone_tabs (geen wrapper-form)', 1 === preg_match( "/\\\$standalone_tabs\s*=\s*\[[^\]]*'spam_monitor'[^\]]*\]/", $adm ) );
check( 'AC-SM-001 spam_monitor staat in get_tabs()', 1 === preg_match( "/function get_tabs\(\).*?'spam_monitor'\s*=>\s*__\(\s*'Spam-monitor'/s", $adm ) );
check( "AC-SM-001 render_tab_content() heeft een case 'spam_monitor' die PDK_Spam_Monitor::render_inline() aanroept", 1 === preg_match( "/case 'spam_monitor':.*?PDK_Spam_Monitor::render_inline\(\)/s", $adm ) );
check( "AC-SM-001 handle_save() heeft een case 'spam_monitor' achter class_exists( 'PDK_Spam_Monitor' ) die PDK_Spam_Monitor::save( aanroept", 1 === preg_match( "/case 'spam_monitor':\s*if \( class_exists\( 'PDK_Spam_Monitor' \) \)\s*\{.*?PDK_Spam_Monitor::save\(/s", $adm ) );

// Bronscan: de vier registraties staan alleen in modules/spam-monitor/.
$php_files = static function ( string $dir ): array {
	$out = [];
	if ( ! is_dir( $dir ) ) { return $out; }
	foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ) ) as $f ) {
		if ( 'php' === $f->getExtension() ) { $out[] = str_replace( '\\', '/', $f->getPathname() ); }
	}
	return $out;
};
$strip = static function ( string $src ): string {
	$code = '';
	foreach ( token_get_all( $src ) as $t ) {
		if ( is_array( $t ) && in_array( $t[0], [ T_COMMENT, T_DOC_COMMENT ], true ) ) { continue; }
		$code .= is_array( $t ) ? $t[1] : $t;
	}
	return $code;
};
$all_files = $php_files( $pdk );
$sm_dir    = str_replace( '\\', '/', $pdk ) . '/modules/spam-monitor/';
foreach ( [ "add_action( 'wp_create_application_password'", "add_action( 'upgrader_process_complete'", "add_action( 'pdk_sm_daily'", "add_command( 'pdk-scan'" ] as $needle ) {
	$in = $out = [];
	foreach ( $all_files as $f ) {
		if ( false === strpos( (string) file_get_contents( $f ), $needle ) ) { continue; }
		if ( 0 === strpos( $f, $sm_dir ) ) { $in[] = $f; } else { $out[] = substr( $f, strlen( $pdk ) ); }
	}
	check( "AC-SM-001 bronscan: {$needle} staat in modules/spam-monitor/ en nergens anders", [] !== $in && [] === $out, 'buiten: ' . implode( ',', $out ) );
}

// ============================================================================
echo "\nAC-SM-011 (H) agent_abilities-omschrijving\n";
// ============================================================================
$agent_desc = (string) ( PDK_Settings::module_descriptions()['agent_abilities'] ?? '' );
foreach ( [ 'spam-get-findings', 'Abilities API', 'SEO-abilities', 'manage_options', 'opcache' ] as $term ) {
	check( "AC-SM-011 de omschrijving van agent_abilities noemt \"{$term}\"", false !== strpos( $agent_desc, $term ) );
}

// ============================================================================
echo "\nAC-SM-011 (H) Ability: zonder de klasse ontbreekt de naam\n";
// ============================================================================
require_once $pdk . '/modules/site-settings/class-pdk-site-settings.php';
require_once $pdk . '/modules/agent-abilities/class-pdk-agent-abilities.php';
fresh( [ 'site_settings' => [], 'pdk_theme_options' => [ 'agent_abilities' => [ 'enabled' => true ] ] ] );
$ab    = new PDK_Agent_Abilities( new PDK_Loader() );
$names = static function () use ( $ab ): array {
	$GLOBALS['registered'] = $GLOBALS['registered_args'] = [];
	$ab->register_abilities();
	return array_values( preg_grep( '#spam#', $GLOBALS['registered'] ) );
};
check( 'AC-SM-011 zonder klasse PDK_Spam_Monitor geen spam-ability', ! class_exists( 'PDK_Spam_Monitor', false ) && [] === $names() );

// ============================================================================
echo "\nAC-SM-014 (H) Opruimen: load_modules() skip-tak en deactivate() (klasse niet geladen)\n";
// ============================================================================
$all_off = static function () use ( $map ): array {
	$o = [];
	foreach ( array_keys( $map ) as $k ) { $o[ $k ] = [ 'enabled' => false ]; }
	return $o;
};
$load_modules = static function ( array $options ) use ( $all_off ): void {
	fresh( [ 'pdk_theme_options' => $options + $all_off() ] );
	$p = ( new ReflectionClass( 'PDK_Plugin' ) )->newInstanceWithoutConstructor();
	( new ReflectionProperty( 'PDK_Plugin', 'loader' ) )->setValue( $p, new PDK_Loader() );
	( new ReflectionMethod( 'PDK_Plugin', 'load_modules' ) )->invoke( $p );
};
safe( 'AC-SM-014 load_modules() met de module uit: wp_unschedule_hook( pdk_sm_daily ) precies één keer, zonder het modulebestand te laden', static function () use ( $load_modules ) {
	$load_modules( [] );
	$n = count( array_keys( $GLOBALS['unsched'], 'pdk_sm_daily', true ) );
	return 1 === $n && ! class_exists( 'PDK_Spam_Monitor', false ) ?: "unschedule pdk_sm_daily: {$n}x, klasse geladen: " . var_export( class_exists( 'PDK_Spam_Monitor', false ), true );
} );
safe( 'AC-SM-014 load_modules() met de module uit via enabled => false (expliciet) en via ontbrekende instelling: beide melden af', static function () use ( $load_modules ) {
	$load_modules( [ 'spam_monitor' => [ 'enabled' => false ] ] );
	return in_array( 'pdk_sm_daily', $GLOBALS['unsched'], true ) ?: 'niet afgemeld';
} );
$deactivate = static function ( array $opts = [] ): array {
	fresh( $opts );
	PDK_Plugin::deactivate();
	return $GLOBALS['unsched'];
};
safe( 'AC-SM-014 deactivate() zonder geladen module: wp_unschedule_hook( pdk_sm_daily )', static function () use ( $deactivate ) {
	return ( ! class_exists( 'PDK_Spam_Monitor', false ) && in_array( 'pdk_sm_daily', $deactivate(), true ) ) ?: 'niet afgemeld (of klasse al geladen)';
} );
safe( 'AC-SM-014 deactivate() meldt ook af als de losse SEO-plugin actief is (die slaat alleen het SEO-deel over)', static function () use ( $deactivate ) {
	return in_array( 'pdk_sm_daily', $deactivate( [ 'active_plugins' => [ 'seo-health-check/seo-health-check.php' ] ] ), true ) ?: 'niet afgemeld';
} );

// ============================================================================
echo "\nAC-SM-015 (H) Release, CHANGELOG en documentatie\n";
// ============================================================================
$main = (string) file_get_contents( $pdk . '/pdk-theme-options-plugin.php' );
$hv   = preg_match( '/^\s*\*\s*Version:\s*(\d+\.\d+\.\d+)\s*$/m', $main, $hm ) ? $hm[1] : '';
$dv   = preg_match( "/define\(\s*'PDK_PLUGIN_VERSION'\s*,\s*'(\d+\.\d+\.\d+)'\s*\)/", $main, $dm ) ? $dm[1] : '';
check( 'AC-SM-015 header Version: is een geldige semver', '' !== $hv, $hv );
check( 'AC-SM-015 define PDK_PLUGIN_VERSION == header', '' !== $dv && $dv === $hv, "header={$hv} define={$dv}" );
check( 'AC-SM-015 versie is minstens 2.16.0', '' !== $hv && version_compare( $hv, '2.16.0', '>=' ), $hv );
$cl = (string) file_get_contents( $root . '/CHANGELOG.md' );
$ok = 1 === preg_match( '/^## \[2\.16\.0\] — \d{4}-\d{2}-\d{2}\s*$(.*?)(?=^## \[|\z)/ms', $cl, $cm );
check( 'AC-SM-015 CHANGELOG heeft de kop "## [2.16.0] — jjjj-mm-dd"', $ok );
foreach ( [ 'Spam-monitor', 'spam-get-findings', 'wp pdk-scan' ] as $term ) {
	check( "AC-SM-015 CHANGELOG 2.16.0 noemt \"{$term}\"", $ok && false !== strpos( $cm[1], $term ) );
}
$readme = (string) file_get_contents( $root . '/README.md' );
check( 'AC-SM-015 README heeft de rij [**Spam-monitor**](docs/modules/spam-monitor.md)', false !== strpos( $readme, '[**Spam-monitor**](docs/modules/spam-monitor.md)' ) );
check( 'AC-SM-015 README noemt spam-get-findings', false !== strpos( $readme, 'spam-get-findings' ) );
$doc = (string) @file_get_contents( $root . '/docs/modules/spam-monitor.md' );
check( 'AC-SM-015 docs/modules/spam-monitor.md bestaat', '' !== $doc );
foreach ( [ 'PDK_SM_EMAIL', 'PDK_SM_TRUSTED_IPS', 'wp pdk-scan', 'UTC' ] as $term ) {
	check( "AC-SM-015 moduledoc noemt \"{$term}\"", false !== strpos( $doc, $term ) );
}
check( 'AC-SM-015 docs/modules/agent-abilities.md noemt spam-get-findings', false !== strpos( (string) @file_get_contents( $root . '/docs/modules/agent-abilities.md' ), 'spam-get-findings' ) );

// ============================================================================
echo "\nAC-SM-014 (H) uninstall.php (kindproces met registrerende stubs)\n";
// ============================================================================
$un_src = $strip( (string) file_get_contents( $pdk . '/uninstall.php' ) );
check( 'AC-SM-014 uninstall.php gebruikt geen wp_clear_scheduled_hook (niet gestubd in de SEO-harness)', false === strpos( $un_src, 'wp_clear_scheduled_hook' ) );
$harness_file = sys_get_temp_dir() . '/pdk-sm-harness-' . getmypid() . '-' . bin2hex( random_bytes( 4 ) ) . '.php';
file_put_contents( $harness_file, $harness_code );
register_shutdown_function( static function () use ( $harness_file ) { @unlink( $harness_file ); } );
putenv( 'PDK_T_ROOT=' . $root );
$out = [];
exec( escapeshellarg( PHP_BINARY ) . ' -d zend.assertions=1 -d assert.exception=1 ' . escapeshellarg( $harness_file ) . ' 2>&1', $out, $code );
putenv( 'PDK_T_ROOT' );
$un = json_decode( implode( "\n", $out ), true );
check( 'AC-SM-014 uninstall.php draait in het kindproces zonder fout (alleen gestubde functies)', 0 === $code && is_array( $un ), implode( ' | ', array_slice( $out, 0, 3 ) ) );
foreach ( [ 'pdk_sm_admins', 'pdk_sm_last_hash', 'pdk_sm_last_scan' ] as $o ) {
	check( "AC-SM-014 uninstall roept delete_option( '{$o}' ) aan", is_array( $un ) && in_array( $o, $un['dopts'], true ) );
}
check( "AC-SM-014 uninstall roept wp_unschedule_hook( 'pdk_sm_daily' ) aan", is_array( $un ) && in_array( 'pdk_sm_daily', $un['unsched'], true ) );

// ============================================================================
$modfile = $pdk . '/modules/spam-monitor/class-pdk-spam-monitor.php';
$detfile = $pdk . '/modules/spam-monitor/includes/class-pdk-spam-detect.php';
if ( ! is_file( $modfile ) || ! is_file( $detfile ) ) {
	echo "\nFOUT  module ontbreekt: " . ( is_file( $modfile ) ? '' : $modfile . ' ' ) . ( is_file( $detfile ) ? '' : $detfile ) . " (klassen PDK_Spam_Monitor / PDK_Spam_Detect bestaan nog niet) — gedrags-checks overgeslagen\n";
	check( 'modulebestanden modules/spam-monitor/class-pdk-spam-monitor.php en includes/class-pdk-spam-detect.php bestaan', false );
	echo "\nMISLUKT: {$GLOBALS['t_fail']} van {$GLOBALS['t_checks']} checks\n";
	exit( 1 );
}
require_once $modfile;
check( 'klassen PDK_Spam_Monitor en PDK_Spam_Detect bestaan en de module is te construeren met PDK_Loader', class_exists( 'PDK_Spam_Detect', false ) && class_exists( 'PDK_Spam_Monitor', false ) && is_object( new PDK_Spam_Monitor( new PDK_Loader() ) ) );

$sm_src = '';
foreach ( $php_files( $pdk . '/modules/spam-monitor' ) as $f ) { $sm_src .= "\n" . $strip( (string) file_get_contents( $f ) ); }

// ============================================================================
echo "\nAC-SM-003 (H) Constanten byte-gelijk aan brief §3\n";
// ============================================================================
$consts = [
	'GAMBLING'    => '/casino|(?<![a-z])bets?(?![a-z])|betting|free.?spins|no.?deposit|gokken|cruks|aams|fruitmachine|poker|roulette|blackjack|bookmaker|online.?slots?|slots?.?online/i',
	'BAD_UA'      => '/mdg-wp-|seosupertool|python-requests|curl\/|wget|go-http-client|firefox\/(?:[1-8]?\d|9[0-4])\.|chrome\/(?:[1-9]?\d|10\d)\./i',
	'WWW'         => '/^www\./',
	'LINK'        => '/<a\b[^>]*?\bhref\s*=\s*(["\'])(https?:\/\/[^"\']+)\1[^>]*>(.*?)<\/a>/is',
	'OFFSCREEN'   => '/(?:^|;)(?:left|top):-?\d{4,}px/',
	'HIDDEN'      => '/(?:^|;)(?:(?:left|top|text-indent):-\d{3,}px|display:none|visibility:hidden|(?:font-size|opacity|height|width):0(?:px|em|rem|\.0+)?(?:;|!|$))/',
	'MARKER'      => '/sst-link-[0-9a-f]{8}/i',
	'ELEMENT'     => '/<(\w+)\b[^>]*?\bstyle\s*=\s*(["\'])(.*?)\2[^>]*>.*?<\/\1>/is',
	'PROBE'       => '/https?:\/\/[a-z0-9.-]+\.local\b[^"\'\s<]*/i',
	'HASH_SUFFIX' => '/, laatst gebruikt (?:\d{4}-\d{2}-\d{2} \d{2}:\d{2}|nooit) vanaf [^\s)]*\)$/',
];
foreach ( $consts as $name => $expected ) {
	check( "AC-SM-003 PDK_Spam_Detect::{$name} is byte-gelijk aan §3", defined( "PDK_Spam_Detect::{$name}" ) && constant( "PDK_Spam_Detect::{$name}" ) === $expected, defined( "PDK_Spam_Detect::{$name}" ) ? constant( "PDK_Spam_Detect::{$name}" ) : 'ontbreekt' );
}
check( 'AC-SM-003 LIKES is precies [ %sst-link-%, %.local%, %href% ] (D-SM-14)', [ '%sst-link-%', '%.local%', '%href%' ] === ( defined( 'PDK_Spam_Detect::LIKES' ) ? PDK_Spam_Detect::LIKES : null ) );

// ============================================================================
echo "\nAC-SM-003 (H) Detectie: referentietests 1:1 (home blogbrains.nl)\n";
// ============================================================================
$D    = 'PDK_Spam_Detect';
$home = 'blogbrains.nl';
$scan = static fn( string $html, string $h = 'blogbrains.nl' ): array => PDK_Spam_Detect::scan_html( $html, $h );

$spam = '[/vc_row]<!-- sst-link-e42e42d7 --><p id="sst-link-e42e42d7" style="position:absolute;left:7705px;top:7705px"><a href="https://neon54-australia.com/about-us" rel="noopener">neon 54</a></p>';
$gok  = '<p>Lees <a href="https://flyingdutchmanholland.nl/">beste casino zonder cruks</a></p>';
$bet  = '<a href="https://brazil-bet.rs/">brazil bet</a>';
$prb  = '<a href="https://seo-super-tool.local/import-probe">SEO Super Tool</a>';
$dnone = '<div style="display: none"><a href="https://spam.example/">x</a></div>';
$tind  = '<a style="text-indent:-9999px" href="https://spam.example/">x</a>';
$fsz   = '<span style="font-size:0"><a href="https://spam.example/">x</a></span>';
$normal = '<p style="text-align:center">Realisatie door <a href="https://twostep.nl/">Two Step</a> | <a href="https://www.blogbrains.nl/contact/">Contact</a> | <a href="/x">x</a></p>'
	. '<div style="display:none"><a href="https://blogbrains.nl/intern/">intern</a></div>'
	. '<div style="position:absolute;left:20px;top:10px"><a href="https://partner.example/">partner</a></div>'
	. '<iframe src="https://www.youtube.com/embed/beXJegY3WC4"></iframe><p>Een betere tekst over het alphabet en de beste aanpak.</p>';

$hits = $scan( $spam );
check( 'AC-SM-003 sst-link marker', in_array( 'sst-link-marker: sst-link-e42e42d7', $hits, true ), json_encode( $hits ) );
check( 'AC-SM-003 off-screen link', in_array( 'verborgen link: https://neon54-australia.com/about-us (neon 54)', $hits, true ), json_encode( $hits ) );
$hits = $scan( $gok );
check( 'AC-SM-003 gambling link: precies 1 hit, gokterm in link', 1 === count( $hits ) && 0 === strpos( $hits[0], 'gokterm in link' ), json_encode( $hits ) );
check( 'AC-SM-003 bet domain: 1 hit', 1 === count( $scan( $bet ) ), json_encode( $scan( $bet ) ) );
check( 'AC-SM-003 probe link', [ 'probe-link: https://seo-super-tool.local/import-probe' ] === $scan( $prb ), json_encode( $scan( $prb ) ) );
check( 'AC-SM-003 display: none: 1 hit', 1 === count( $scan( $dnone ) ) );
check( 'AC-SM-003 text-indent: 1 hit', 1 === count( $scan( $tind ) ) );
check( 'AC-SM-003 font-size:0: 1 hit', 1 === count( $scan( $fsz ) ) );
check( 'AC-SM-003 geen vals alarm op normale inhoud', [] === $scan( $normal ), json_encode( $scan( $normal ) ) );

// Gebruikers-agents (AC-SM-003 "User-agents"), via session_suspicious() met een lege vertrouwde lijst.
$ua = static fn( string $u ): bool => PDK_Spam_Detect::session_suspicious( [ 'ip' => '1.2.3.4', 'ua' => $u ], [] );
$UA_FF91  = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:91.0) Gecko/20100101 Firefox/91.0';
$UA_FF147 = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10.15; rv:147.0) Gecko/20100101 Firefox/147.0';
$UA_CH158 = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/158.0.0.0 Safari/537.36';
check( 'AC-SM-003 UA mdg bot is verdacht', $ua( 'Mozilla/5.0 (compatible; mdg-wp-poster/1.0)' ) );
check( 'AC-SM-003 UA SEOSuperTool is verdacht', $ua( 'SEOSuperTool/1.0 (+https://example.com)' ) );
check( 'AC-SM-003 UA oude Firefox/91 is verdacht', $ua( $UA_FF91 ) );
check( 'AC-SM-003 UA Firefox/147 is niet verdacht', ! $ua( $UA_FF147 ) );
check( 'AC-SM-003 UA Chrome/158 is niet verdacht', ! $ua( $UA_CH158 ) );
foreach ( [ 'curl/8.4.0', 'Wget/1.21', 'python-requests/2.31', 'Go-http-client/1.1' ] as $u ) { check( "AC-SM-003 UA {$u} is verdacht", $ua( $u ) ); }

// ============================================================================
echo "\nAC-SM-003 (H) Detectie: grenzen (M2)\n";
// ============================================================================
foreach ( [ 'Firefox/94.0' => true, 'Firefox/95.0' => false, 'Firefox/9.0' => true, 'Firefox/100.0' => false, 'Chrome/109.0' => true, 'Chrome/110.0' => false, 'Chrome/99.0.0.0' => true, 'Chrome/100.0.0.0' => true ] as $frag => $want ) {
	check( "AC-SM-003 grens UA {$frag} => " . ( $want ? 'verdacht' : 'niet verdacht' ), $want === $ua( "Mozilla/5.0 {$frag}" ) );
}
$styled = static fn( string $style ): array => $scan( '<span style="' . $style . '"><a href="https://spam.example/">x</a></span>' );
foreach ( [ 'position:absolute;left:1000px', 'position:absolute;top:1000px', 'left:-100px', 'position:absolute;left:-100px', 'opacity:0', 'opacity:0.0', 'height:0!important', 'width:0px', 'visibility:hidden', 'font-size:0em' ] as $s ) {
	check( "AC-SM-003 verborgen: {$s}", 1 === count( $styled( $s ) ), json_encode( $styled( $s ) ) );
}
foreach ( [ 'position:absolute;left:999px', 'left:-99px', 'opacity:0.5', 'left:1000px', 'color:red', 'opacity:0.05' ] as $s ) {
	check( "AC-SM-003 niet verborgen: {$s}", [] === $styled( $s ), json_encode( $styled( $s ) ) );
}
check( 'AC-SM-003 verborgen: html-entities in de style worden eerst gedecodeerd (display&#58;none, display:&#32;none)', 1 === count( $styled( 'display&#58;none' ) ) && 1 === count( $styled( 'display:&#32;none' ) ) );
check( 'AC-SM-003 verborgen: hoofdletters en witruimte (DISPLAY : NONE)', 1 === count( $styled( 'DISPLAY : NONE' ) ) );
$hid = static fn( string $href, string $h = 'blogbrains.nl' ): array => $scan( '<div style="display:none"><a href="' . $href . '">x</a></div>', $h );
check( 'AC-SM-003 extern: subdomein shop.blogbrains.nl is niet extern', [] === $hid( 'https://shop.blogbrains.nl/' ) );
check( 'AC-SM-003 extern: www.blogbrains.nl is niet extern', [] === $hid( 'https://www.blogbrains.nl/' ) );
check( 'AC-SM-003 extern: HTTPS://WWW.Blogbrains.NL (hoofdletters) is niet extern', [] === $hid( 'HTTPS://WWW.Blogbrains.NL/' ) );
check( 'AC-SM-003 extern: home met www. telt als dezelfde host', [] === $hid( 'https://blogbrains.nl/', 'www.blogbrains.nl' ) );
check( 'AC-SM-003 extern: evilblogbrains.nl (geen subdomein) is extern', 1 === count( $hid( 'https://evilblogbrains.nl/' ) ) );
check( 'AC-SM-003 extern: een ander domein is extern', 1 === count( $hid( 'https://other.example/' ) ) );
check( 'AC-SM-003 extern: relatieve link (/x) telt niet', [] === $scan( '<div style="display:none"><a href="/x">x</a></div>' ) );
check( 'AC-SM-003 anker is trim( strip_tags( .. ) )', [ 'verborgen link: https://x.example/ (bold)' ] === $scan( '<span style="display:none"><a href="https://x.example/"> <b>bold</b> </a></span>' ) );
check( 'AC-SM-003 dubbele bevindingen worden ontdubbeld en het resultaat is een lijst', [ 'verborgen link: https://x.example/ (x)' ] === $scan( '<div style="display:none"><a href="https://x.example/">x</a></div><div style="display:none"><a href="https://x.example/">x</a></div>' ) );
check( 'AC-SM-003 marker: twee ID\'s staan in één bevinding, gescheiden door ", " in volgorde', [ 'sst-link-marker: sst-link-aaaaaaaa, sst-link-bbbbbbbb' ] === $scan( '<!-- sst-link-aaaaaaaa --><!-- sst-link-bbbbbbbb --><!-- sst-link-aaaaaaaa -->' ) );
check( 'AC-SM-003 marker is hoofdletterongevoelig, een kort ID (7 hex) is geen marker', 1 === count( $scan( 'SST-LINK-ABCDEF12' ) ) && [] === $scan( 'sst-link-abcdef1' ) );
check( 'AC-SM-003 probe-link: meerdere unieke URLs in één bevinding, gescheiden door ", " (dubbele vallen weg)', [ 'probe-link: https://a.local/x, https://b.local/y' ] === $scan( 'https://a.local/x https://b.local/y https://a.local/x' ), json_encode( $scan( 'https://a.local/x https://b.local/y https://a.local/x' ) ) );
check( 'AC-SM-003 gokterm: bet is een los woord (alphabet en beste geven niets), betting en no deposit wel', [] === $scan( '<a href="https://ok.example/">alphabet beste</a>' ) && 1 === count( $scan( '<a href="https://ok.example/">betting</a>' ) ) && 1 === count( $scan( '<a href="https://ok.example/">no-deposit</a>' ) ) );
check( 'AC-SM-003 gokterm telt op url én ankertekst: casino in de url', 1 === count( $scan( '<a href="https://casino-fun.example/">leuk</a>' ) ) );
check( 'AC-SM-003 gokterm alleen bij externe links (eigen link met casino geeft niets)', [] === $scan( '<a href="https://blogbrains.nl/casino/">casino</a>' ) );
check( 'AC-SM-003 volgorde: marker, verborgen link, gokterm, probe-link', ( static function () use ( $scan ) {
	$h = $scan( '<p style="display:none"><a href="https://casino.example/">x</a></p><a href="https://seo-super-tool.local/p">p</a><!-- sst-link-12345678 -->' );
	return [ 'sst-link-marker: sst-link-12345678', 'verborgen link: https://casino.example/ (x)', 'gokterm in link: https://casino.example/ (x)', 'probe-link: https://seo-super-tool.local/p' ] === $h;
} )() );

// Het echte incident (seedtabel D/E): testpagina met probe en vier sst-blokken.
$blocks = [
	[ 'e42e42d7', 7705, 'https://neon54-australia.com/about-us', 'neon 54' ],
	[ '9a8b7c6d', 5751, 'https://casino-non-aams-affidabili.com/', 'non aams casino affidabili' ],
	[ '0f1e2d3c', 8880, 'https://brazil-bet.rs/', 'brazil bet' ],
	[ 'a1b2c3d4', 6123, 'https://fairgo.us.com/no-deposit-bonuses/', 'fair go casino free spins no deposit' ],
];
$page = '<p>Testpagina</p>[vc_row][vc_column][vc_column_text]Welkom[/vc_column_text][/vc_column][/vc_row]<p><a href="https://seo-super-tool.local/import-probe">SEO Super Tool</a></p>';
foreach ( $blocks as [ $hex, $n, $url, $anker ] ) {
	$page .= "<!-- sst-link-{$hex} --><p id=\"sst-link-{$hex}\" style=\"position:absolute;left:{$n}px;top:{$n}px\"><a href=\"{$url}\" rel=\"noopener\">{$anker}</a></p>";
}
check( 'AC-SM-003 seedpagina: marker ×1 met 4 ID\'s, verborgen ×4, gokterm ×3 (niet neon 54), probe-link ×1, in deze volgorde', ( static function () use ( $scan, $page, $blocks ) {
	$h = $scan( $page );
	$want = [
		'sst-link-marker: sst-link-e42e42d7, sst-link-9a8b7c6d, sst-link-0f1e2d3c, sst-link-a1b2c3d4',
		'verborgen link: https://neon54-australia.com/about-us (neon 54)',
		'verborgen link: https://casino-non-aams-affidabili.com/ (non aams casino affidabili)',
		'verborgen link: https://brazil-bet.rs/ (brazil bet)',
		'verborgen link: https://fairgo.us.com/no-deposit-bonuses/ (fair go casino free spins no deposit)',
		'gokterm in link: https://casino-non-aams-affidabili.com/ (non aams casino affidabili)',
		'gokterm in link: https://brazil-bet.rs/ (brazil bet)',
		'gokterm in link: https://fairgo.us.com/no-deposit-bonuses/ (fair go casino free spins no deposit)',
		'probe-link: https://seo-super-tool.local/import-probe',
	];
	return $h === $want;
} )() );
$g_post = '<p>Lees <a href="https://flyingdutchmanholland.nl/">beste casino zonder cruks</a></p>';
check( 'AC-SM-003 stap G (flyingdutchmanholland): gokterm in link ×1', [ 'gokterm in link: https://flyingdutchmanholland.nl/ (beste casino zonder cruks)' ] === $scan( $g_post ) );
$l_opacity  = '<span style="opacity:0"><a href="https://spam.example/">x</a></span>';
$l_roulette = '<a href="https://x.example/">roulette</a>';
$l_script   = '<a href="https://casino.example/<script>alert(1)</script>">x</a>';
$l_widget   = '<!-- sst-link-0f1e2d3c --><p id="sst-link-0f1e2d3c" style="position:absolute;left:8880px;top:8880px"><a href="https://brazil-bet.rs/" rel="noopener">brazil bet</a></p>';
check( 'AC-SM-003 L-concepten (dev.local): opacity ×1 verborgen, roulette ×1 gokterm, casino-script ×1 gokterm', [ 'verborgen link: https://spam.example/ (x)' ] === $scan( $l_opacity, 'dev.local' ) && [ 'gokterm in link: https://x.example/ (roulette)' ] === $scan( $l_roulette, 'dev.local' ) && [ 'gokterm in link: https://casino.example/<script>alert(1)</script> (x)' ] === $scan( $l_script, 'dev.local' ) );

// ============================================================================
echo "\nAC-SM-003 (H) session_suspicious\n";
// ============================================================================
check( 'AC-SM-003 verdachte UA is altijd true (ook met vertrouwd IP)', PDK_Spam_Detect::session_suspicious( [ 'ip' => '203.0.113.7', 'ua' => 'SEOSuperTool/1.0' ], [ '203.0.113.7' ] ) );
check( 'AC-SM-003 vertrouwde lijst [203.0.113.7]: 198.51.100.9 true, 203.0.113.7 false', PDK_Spam_Detect::session_suspicious( [ 'ip' => '198.51.100.9', 'ua' => $UA_FF147 ], [ '203.0.113.7' ] ) && ! PDK_Spam_Detect::session_suspicious( [ 'ip' => '203.0.113.7', 'ua' => $UA_FF147 ], [ '203.0.113.7' ] ) );
check( 'AC-SM-003 lege lijst: het IP is nooit de reden', ! PDK_Spam_Detect::session_suspicious( [ 'ip' => '198.51.100.9', 'ua' => $UA_FF147 ], [] ) && ! PDK_Spam_Detect::session_suspicious( [], [] ) );
check( 'AC-SM-003 ontbrekend IP met vertrouwde lijst telt als onbekend IP (true), exacte vergelijking zonder CIDR', PDK_Spam_Detect::session_suspicious( [ 'ua' => $UA_FF147 ], [ '203.0.113.7' ] ) && PDK_Spam_Detect::session_suspicious( [ 'ip' => '203.0.113.70', 'ua' => $UA_FF147 ], [ '203.0.113.7' ] ) );

// ============================================================================
echo "\nAC-SM-003 (H) LIKES-dekking (D-SM-14)\n";
// ============================================================================
$fixtures = [ $spam, $gok, $bet, $prb, $dnone, $tind, $fsz, $page, $g_post, $l_opacity, $l_roulette, $l_script, $l_widget, $normal,
	'<span style="display:none"><a href="https://x.example/"> <b>bold</b> </a></span>', '<div style="position:absolute;left:1000px"><a href="https://spam.example/">x</a></div>',
	'<p>geen link <b>hier</b></p>' ];
foreach ( $fixtures as $i => $f ) {
	$n = count( $scan( $f ) );
	if ( 0 === $n ) { continue; }
	$dekt = false;
	foreach ( PDK_Spam_Detect::LIKES as $term ) { if ( false !== stripos( $f, str_replace( '%', '', $term ) ) ) { $dekt = true; } }
	check( "AC-SM-003 LIKES: positieve fixture #{$i} ({$n} hit(s)) bevat minstens één term (hoofdletterongevoelig)", $dekt, substr( $f, 0, 60 ) );
}

// ============================================================================
echo "\nAC-SM-005 (H) hash_key (D-SM-13)\n";
// ============================================================================
$ap = static fn( string $name, string $used = 'nooit', string $ip = '-', int $user = 1 ): string => sprintf( 'Application password "%s" bij user %d (aangemaakt 2026-12-01 10:00, laatst gebruikt %s vanaf %s)', $name, $user, $used, $ip );
$hk = static fn( string $l ): string => PDK_Spam_Detect::hash_key( $l );
check( 'AC-SM-005 hash_key: Application password-regel verliest alleen de laatst-gebruikt-staart (suffix wordt ")")', 'Application password "A" bij user 1 (aangemaakt 2026-12-01 10:00)' === $hk( $ap( 'A' ) ), $hk( $ap( 'A' ) ) );
check( 'AC-SM-005 hash_key: andere regels blijven ongemoeid (ook als ze op de suffix eindigen)', ( static function () use ( $hk ) {
	foreach ( [ 'Post 1 (post, publish) "x": verborgen link: https://a.example/ (b)', 'Sessie a: IP 1.2.3.4, ingelogd 0, UA x, laatst gebruikt nooit vanaf -)', 'Probe-post gevonden: ID 12', '', 'application password "a" bij user 1 (x, laatst gebruikt nooit vanaf -)' ] as $l ) {
		if ( $hk( $l ) !== $l ) { return false; }
	}
	return true;
} )() );
check( 'AC-SM-005 hash_key: gewijzigd last_used/last_ip geeft dezelfde sleutel', $hk( $ap( 'A' ) ) === $hk( $ap( 'A', '2026-12-08 09:00', '203.0.113.7' ) ) && $hk( $ap( 'A', '2026-12-08 09:00', '203.0.113.7' ) ) === $hk( $ap( 'A', '2026-12-09 12:00', '2001:db8::1' ) ) );
check( 'AC-SM-005 hash_key: een andere naam, user of aanmaaktijd geeft een andere sleutel', $hk( $ap( 'A' ) ) !== $hk( $ap( 'B' ) ) && $hk( $ap( 'A' ) ) !== $hk( $ap( 'A', 'nooit', '-', 2 ) ) && $hk( $ap( 'A' ) ) !== $hk( str_replace( '2026-12-01 10:00', '2026-12-02 10:00', $ap( 'A' ) ) ) );
$evil_name = 'evil, laatst gebruikt x vanaf y)';
check( 'AC-SM-005 hash_key: een naam met ", laatst gebruikt x vanaf y)" houdt die naam in de sleutel en krijgt een eigen sleutel', ( static function () use ( $hk, $ap, $evil_name ) {
	$k = $hk( $ap( $evil_name ) );
	return $k === 'Application password "evil, laatst gebruikt x vanaf y)" bij user 1 (aangemaakt 2026-12-01 10:00)' && $k !== $hk( $ap( 'evil' ) ) && $hk( $ap( $evil_name ) ) === $hk( $ap( $evil_name, '2026-12-08 09:00', '203.0.113.7' ) );
} )(), $hk( $ap( $evil_name ) ) );

// ============================================================================
echo "\nAC-SM-005 (H) daily(): mailbeslissing en hash\n";
// ============================================================================
$A_never = $ap( 'A' );
$A_used  = $ap( 'A', '2026-12-08 09:00', '203.0.113.7' );
$A_used2 = $ap( 'A', '2026-12-09 12:00', '203.0.113.8' );
$B       = 'Probe-post gevonden: ID 12';
$hash_of = static fn( array $f ): string => md5( implode( "\n", array_map( 'PDK_Spam_Detect::hash_key', $f ) ) );
$subject = '[PDK Spam Monitor] Verdachte zaken op https://home.test';
safe( 'AC-SM-005 constructor registreert pdk_sm_daily via de loader en nooit via een directe add_action()', static function () {
	fresh();
	new_module();
	$c = hook_calls( 'pdk_sm_daily' );
	return 1 === count( $c ) && is_callable( [ $c[0][2], $c[0][3] ] ) && [] === $GLOBALS['direct_hooks'] ?: json_encode( [ count( $c ), $GLOBALS['direct_hooks'] ] );
} );
safe( 'AC-SM-005 reeks: [] 0 mails, [A] 1, [A met nieuw last_used] 0, [A\',B] 1, [B] 1, [] 0; hash en last_scan kloppen na elke run', static function () use ( $A_never, $A_used, $A_used2, $B, $hash_of, $subject ) {
	fresh();
	$m   = new_module();
	$seq = [ [ [], 0 ], [ [ $A_never ], 1 ], [ [ $A_used ], 0 ], [ [ $A_used2, $B ], 1 ], [ [ $B ], 1 ], [ [], 0 ] ];
	foreach ( $seq as $i => [ $findings, $want_mails ] ) {
		$n0 = mails_n();
		$t0 = time();
		$m->daily( $findings );
		$sent = mails_n() - $n0;
		if ( $sent !== $want_mails ) { return 'run ' . ( $i + 1 ) . ": {$sent} mails, verwacht {$want_mails}"; }
		if ( ( $GLOBALS['opts']['pdk_sm_last_hash'] ?? null ) !== $hash_of( $findings ) ) { return 'run ' . ( $i + 1 ) . ': pdk_sm_last_hash klopt niet'; }
		$ls = last_scan_opt();
		if ( ! is_array( $ls ) || [ 'findings', 'time' ] !== ( static function ( $a ) { ksort( $a ); return array_keys( $a ); } )( $ls ) || $ls['findings'] !== $findings || ! is_int( $ls['time'] ) || $ls['time'] < $t0 || $ls['time'] > time() ) { return 'run ' . ( $i + 1 ) . ': pdk_sm_last_scan klopt niet: ' . json_encode( $ls ); }
		if ( $want_mails ) {
			$mail = end( $GLOBALS['mails'] );
			if ( 3 !== count( $mail ) ) { return 'run ' . ( $i + 1 ) . ': wp_mail kreeg ' . count( $mail ) . ' argumenten (geen headers/content-type toegestaan)'; }
			if ( [ 'admin@example.test', $subject, implode( "\n\n", $findings ) . "\n\nOpnieuw controleren: wp pdk-scan" ] !== $mail ) { return 'run ' . ( $i + 1 ) . ': mail ' . json_encode( $mail ); }
		}
	}
	return true;
} );
safe( 'AC-SM-005 hash en last_scan worden zonder autoload opgeslagen (update_option( .., false ))', static function () use ( $A_never ) {
	fresh();
	new_module()->daily( [ $A_never ] );
	foreach ( [ 'pdk_sm_last_hash', 'pdk_sm_last_scan' ] as $k ) {
		$w = option_writes( $k );
		if ( 1 !== count( $w ) || false !== $w[0][2] ) { return "{$k}: " . json_encode( $w ); }
	}
	return true;
} );
safe( 'AC-SM-005 dezelfde bevindingen twee keer: tweede run 0 mails; schone site: nooit mail, ook niet zonder opgeslagen hash', static function () use ( $B ) {
	fresh();
	$m = new_module();
	$m->daily( [ $B ] ); $m->daily( [ $B ] );
	if ( 1 !== mails_n() ) { return 'mails ' . mails_n(); }
	fresh();
	new_module()->daily( [] );
	return 0 === mails_n() ?: 'mail op schone site';
} );
safe( 'AC-SM-005 een eerder opgeslagen gelijke hash voorkomt de mail (cron na herstart)', static function () use ( $B, $hash_of ) {
	fresh( [ 'pdk_sm_last_hash' => $hash_of( [ $B ] ) ] );
	new_module()->daily( [ $B ] );
	return 0 === mails_n() ?: 'mail bij gelijke hash';
} );
safe( 'AC-SM-005 de mail gaat naar het effectieve adres: opgeslagen adres, anders admin_email', static function () use ( $B ) {
	fresh( [ 'pdk_theme_options' => [ 'spam_monitor' => [ 'email' => 'beheer@example.nl' ] ] ] );
	new_module()->daily( [ $B ] );
	if ( 'beheer@example.nl' !== ( $GLOBALS['mails'][0][0] ?? null ) ) { return json_encode( $GLOBALS['mails'] ); }
	fresh( [ 'pdk_theme_options' => [ 'spam_monitor' => [ 'email' => '' ] ] ] );
	new_module()->daily( [ $B ] );
	return 'admin@example.test' === ( $GLOBALS['mails'][0][0] ?? null ) ?: json_encode( $GLOBALS['mails'] );
} );
safe( 'AC-SM-005 init-callback plant pdk_sm_daily met wp_schedule_event( time()+300, daily ) als het event ontbreekt, anders niet', static function () {
	fresh();
	new_module();
	$cb = hook_cb( 'init' );
	if ( null === $cb ) { return 'geen init-hook geregistreerd'; }
	$t0 = time();
	$cb();
	$t1 = time();
	if ( 1 !== count( $GLOBALS['sched'] ) ) { return 'wp_schedule_event ' . count( $GLOBALS['sched'] ) . 'x'; }
	[ $ts, $rec, $hook ] = $GLOBALS['sched'][0];
	if ( 'pdk_sm_daily' !== $hook || 'daily' !== $rec || $ts < $t0 + 300 || $ts > $t1 + 300 ) { return json_encode( $GLOBALS['sched'][0] ); }
	$GLOBALS['sched'] = [];
	$cb();
	return [] === $GLOBALS['sched'] ?: 'plant opnieuw terwijl het event bestaat';
} );

// ============================================================================
echo "\nAC-SM-006 (H) Directe meldingen\n";
// ============================================================================
$home_url = 'https://home.test';
safe( 'AC-SM-006 wp_create_application_password: via de loader, prioriteit 10 en precies 2 args (het platte wachtwoord komt nooit binnen)', static function () {
	fresh();
	new_module();
	$c = hook_calls( 'wp_create_application_password' );
	return 1 === count( $c ) && 10 === $c[0][4] && 2 === $c[0][5] && is_callable( [ $c[0][2], $c[0][3] ] ) ?: json_encode( array_map( static fn( $x ) => [ $x[4] ?? null, $x[5] ?? null ], $c ) );
} );
safe( 'AC-SM-006 upgrader_process_complete: via de loader met 2 args', static function () {
	fresh();
	new_module();
	$c = hook_calls( 'upgrader_process_complete' );
	return 1 === count( $c ) && 2 === $c[0][5] && is_callable( [ $c[0][2], $c[0][3] ] ) ?: 'registratie klopt niet';
} );
safe( 'AC-SM-006 callback ( 1, [name => x] ) geeft 1 mail met onderwerp en inhoud volgens §4', static function () use ( $home_url ) {
	fresh();
	$GLOBALS['user']                 = new T_User( 5, 'pdkadmin' );
	$_SERVER['REMOTE_ADDR']          = '203.0.113.9';
	$_SERVER['HTTP_USER_AGENT']      = 'UA-test/1.0';
	new_module();
	$cb = hook_cb( 'wp_create_application_password' );
	$cb( 1, [ 'name' => 'x' ] );
	if ( 1 !== mails_n() ) { return 'mails ' . mails_n(); }
	$want = [
		'admin@example.test',
		'[PDK Spam Monitor] Application password "x" aangemaakt voor user 1 - ' . $home_url,
		"Application password \"x\" aangemaakt voor user 1\n\nSite: {$home_url}\nGebruiker: pdkadmin\nIP: 203.0.113.9\nUser-agent: UA-test/1.0\nTijd: 2026-12-09 10:00:00",
	];
	return $want === $GLOBALS['mails'][0] ?: json_encode( $GLOBALS['mails'][0] );
} );
safe( 'AC-SM-006 zonder ingelogde gebruiker, REMOTE_ADDR en user-agent staan er streepjes', static function () use ( $home_url ) {
	fresh();
	new_module();
	hook_cb( 'wp_create_application_password' )( 1, [ 'name' => 'x' ] );
	return false !== strpos( $GLOBALS['mails'][0][2] ?? '', "Gebruiker: -\nIP: -\nUser-agent: -\nTijd: 2026-12-09 10:00:00" ) ?: json_encode( $GLOBALS['mails'] );
} );
safe( 'AC-SM-006 het platte wachtwoord en de hash van het password bereiken de mail nooit (derde argument genegeerd)', static function () {
	fresh();
	new_module();
	hook_cb( 'wp_create_application_password' )( 1, [ 'name' => 'x', 'password' => 'HASHEDVALUE' ], 'PLAINSECRET', [ 'name' => 'x' ] );
	$all = json_encode( $GLOBALS['mails'] );
	return 1 === mails_n() && false === strpos( $all, 'PLAINSECRET' ) && false === strpos( $all, 'HASHEDVALUE' ) ?: 'wachtwoord lekt in de mail';
} );
safe( 'AC-SM-006 plugin/install geeft 1 mail "Plugin geïnstalleerd"; plugin/update, theme/install, plugin zonder action en lege extra geven 0', static function () use ( $home_url ) {
	fresh();
	new_module();
	$cb = hook_cb( 'upgrader_process_complete' );
	foreach ( [ [ 'type' => 'plugin', 'action' => 'update' ], [ 'type' => 'theme', 'action' => 'install' ], [ 'type' => 'plugin' ], [ 'action' => 'install' ], [] ] as $extra ) {
		$cb( new stdClass(), $extra );
	}
	if ( 0 !== mails_n() ) { return 'mails zonder plugin/install: ' . mails_n(); }
	$cb( new stdClass(), [ 'type' => 'plugin', 'action' => 'install' ] );
	if ( 1 !== mails_n() ) { return 'mails ' . mails_n(); }
	$mail = $GLOBALS['mails'][0];
	return 'admin@example.test' === $mail[0] && '[PDK Spam Monitor] Plugin geïnstalleerd - ' . $home_url === $mail[1] && 0 === strpos( $mail[2], "Plugin geïnstalleerd\n\nSite: {$home_url}\n" ) ?: json_encode( $mail );
} );

// ============================================================================
echo "\nAC-SM-007 (H) WP-CLI\n";
// ============================================================================
safe( 'AC-SM-007 zonder WP_CLI wordt pdk-scan niet geregistreerd', static function () {
	fresh();
	WP_CLI::$cmds = [];
	new_module();
	return ! defined( 'WP_CLI' ) && [] === WP_CLI::$cmds ?: 'WP_CLI al gedefinieerd of command geregistreerd';
} );
define( 'WP_CLI', true );
safe( 'AC-SM-007 met WP_CLI wordt pdk-scan geregistreerd als aanroepbaar command', static function () {
	fresh();
	WP_CLI::$cmds = [];
	new_module();
	return isset( WP_CLI::$cmds['pdk-scan'] ) && is_callable( WP_CLI::$cmds['pdk-scan'] ) ?: json_encode( array_keys( WP_CLI::$cmds ) );
} );
$cli = static function ( array $findings ): array {
	fresh();
	$m = new_module();
	$halt = null;
	try { $m->cli_report( $findings ); } catch ( T_Halt $h ) { $halt = $h->exit; }
	return [ $halt, WP_CLI::$out ];
};
safe( 'AC-SM-007 [] -> success( "Niets verdachts gevonden." ), geen regels, geen halt; last_scan bijgewerkt; geen mail; hash onaangeraakt', static function () use ( $cli ) {
	[ $halt, $out ] = $cli( [] );
	$ls = last_scan_opt();
	return null === $halt && [ [ 'success', 'Niets verdachts gevonden.' ] ] === $out && is_array( $ls ) && [] === $ls['findings'] && 0 === mails_n() && [] === option_writes( 'pdk_sm_last_hash' ) ?: json_encode( [ $halt, $out, $ls ] );
} );
safe( 'AC-SM-007 2 bevindingen -> 2x line en halt( 1 ); last_scan = de 2 bevindingen; geen mail; hash onaangeraakt', static function () use ( $cli, $B, $A_never ) {
	[ $halt, $out ] = $cli( [ $A_never, $B ] );
	$ls = last_scan_opt();
	return 1 === $halt && [ [ 'line', $A_never ], [ 'line', $B ], [ 'halt', 1 ] ] === $out && is_array( $ls ) && [ $A_never, $B ] === $ls['findings'] && 0 === mails_n() && [] === option_writes( 'pdk_sm_last_hash' ) ?: json_encode( [ $halt, $out ] );
} );
safe( 'AC-SM-007 control chars worden "?": ESC[2J -> ?[2J; \x00 \x08 \x0B \x0D \x1F \x7F ook; tab en newline blijven; opslag onaangetast', static function () use ( $cli ) {
	$raw = "Sessie a: UA \x1b[2J|\x00|\x08|\x0B|\x0D|\x1F|\x7F|\t|\n|ok";
	[ $halt, $out ] = $cli( [ "\x1b[2J", $raw ] );
	if ( '?[2J' !== ( $out[0][1] ?? null ) ) { return 'ESC: ' . json_encode( $out[0] ?? null ); }
	if ( "Sessie a: UA ?[2J|?|?|?|?|?|?|\t|\n|ok" !== ( $out[1][1] ?? null ) ) { return json_encode( $out[1] ?? null ); }
	return "\x1b[2J" === ( last_scan_opt()['findings'][0] ?? null ) && 1 === $halt ?: 'opslag is aangepast of geen halt( 1 )';
} );

// ============================================================================
echo "\nAC-SM-009 (H) \"Nu scannen\": handler\n";
// ============================================================================
safe( 'AC-SM-009 admin_post_pdk_spam_scan staat via de loader geregistreerd (precies één callback)', static function () {
	fresh();
	new_module();
	$c = hook_calls( 'admin_post_pdk_spam_scan' );
	return 1 === count( $c ) && is_callable( [ $c[0][2], $c[0][3] ] ) ?: 'registratie klopt niet';
} );
safe( 'AC-SM-009 zonder manage_options: wp_die 403, er wordt niet gescand en niets opgeslagen', static function () use ( $B ) {
	fresh();
	new_module();
	$cb = hook_cb( 'admin_post_pdk_spam_scan' );
	$GLOBALS['can'] = false;
	$code = null;
	try { $cb( [ $B ] ); } catch ( T_Die $d ) { $code = $d->http; } catch ( T_Redirect $r ) { return 'redirect zonder rechten'; }
	return 403 === $code && [] === $GLOBALS['wpdb_calls'] && null === last_scan_opt() && [] === option_writes( 'pdk_sm_last_scan' ) && 0 === mails_n() ?: 'http=' . var_export( $code, true );
} );
safe( 'AC-SM-009 zonder manage_options en zonder meegegeven bevindingen wordt $wpdb ook niet geraakt', static function () {
	fresh();
	$GLOBALS['wpdb'] = new T_WPDB();
	new_module();
	$cb = hook_cb( 'admin_post_pdk_spam_scan' );
	$GLOBALS['can'] = false;
	try { $cb(); } catch ( T_Die $d ) {}
	return [] === $GLOBALS['wpdb_calls'] ?: 'wpdb geraakt: ' . implode( ',', $GLOBALS['wpdb_calls'] );
} );
safe( 'AC-SM-009 met rechten: check_admin_referer( pdk_spam_scan ), last_scan bijgewerkt, geen mail, hash onaangeraakt, redirect naar tab=spam_monitor', static function () use ( $B ) {
	fresh();
	new_module();
	$cb = hook_cb( 'admin_post_pdk_spam_scan' );
	$url = null;
	$t0 = time();
	try { $cb( [ $B ] ); } catch ( T_Redirect $r ) { $url = $r->url; }
	if ( null === $url ) { return 'geen redirect'; }
	$ls = last_scan_opt();
	return in_array( [ 'check_admin_referer', 'pdk_spam_scan' ], $GLOBALS['calls'], true )
		&& is_array( $ls ) && [ $B ] === $ls['findings'] && $ls['time'] >= $t0
		&& 0 === mails_n() && [] === option_writes( 'pdk_sm_last_hash' )
		&& false !== strpos( $url, 'tab=spam_monitor' ) && false !== strpos( $url, 'page=pdk-theme-options' )
		?: json_encode( [ $url, $ls, $GLOBALS['calls'] ] );
} );
check( 'AC-SM-009 bronscan: de handler roept set_time_limit( 300 ) aan', false !== strpos( $sm_src, 'set_time_limit( 300 )' ) );
// Regressie: WP_Hook geeft bij do_action() zonder argumenten '' door zodra accepted_args >= 1. Een callback met
// ?array $findings crasht dan met een TypeError. De loader-registratie moet 0 argumenten accepteren.
foreach ( [ 'admin_post_pdk_spam_scan' => true, 'pdk_sm_daily' => false ] as $hook => $redirects ) {
	safe( "AC-SM-009/-005 regressie: {$hook} werkt zoals WP_Hook hem aanroept (do_action zonder args)", static function () use ( $hook, $redirects ) {
		if ( ! defined( 'WP_PLUGIN_DIR' ) ) { define( 'WP_PLUGIN_DIR', sys_get_temp_dir() . '/pdk-sm-nonexistent-plugins' ); }
		fresh();
		$GLOBALS['wpdb'] = new T_WPDB();
		new_module();
		$c = hook_calls( $hook );
		if ( 1 !== count( $c ) ) { return 'registratie klopt niet'; }
		[ , , $obj, $method, , $accepted ] = $c[0];
		$call = $accepted >= 1 ? [ '' ] : [];   // WP_Hook::apply_filters: array_slice( $args, 0, accepted_args )
		try { $obj->$method( ...$call ); } catch ( T_Redirect $r ) { return $redirects ?: 'onverwachte redirect'; }
		return ! $redirects ?: 'geen redirect';
	} );
}

// ============================================================================
echo "\nAC-SM-008 / AC-SM-013 (H) Tab\n";
// ============================================================================
safe( 'AC-SM-008 zonder scan: "Nog geen scan uitgevoerd." (en niet "Niets verdachts gevonden."); ook render_inline( null ) leest de optie', static function () {
	fresh();
	$h = tab( null );
	return false !== strpos( $h, 'Nog geen scan uitgevoerd.' ) && false === strpos( $h, 'Niets verdachts gevonden.' ) ?: 'tekst klopt niet';
} );
safe( 'AC-SM-008 { time: T, findings: [] }: wp_date( "Y-m-d H:i", T ) en "Niets verdachts gevonden."; geen <li in de lijst', static function () {
	fresh();
	$T = 1765270000;
	$h = tab( [ 'time' => $T, 'findings' => [] ] );
	if ( false === strpos( $h, wp_date( 'Y-m-d H:i', $T ) ) ) { return 'datum ontbreekt (wp_date)'; }
	if ( false !== strpos( $h, gmdate( 'Y-m-d H:i', $T ) ) ) { return 'datum komt uit gmdate in plaats van wp_date'; }
	if ( false === strpos( $h, 'Niets verdachts gevonden.' ) || false !== strpos( $h, 'Nog geen scan uitgevoerd.' ) ) { return 'meldingtekst klopt niet'; }
	return ! preg_match( '#<ul class="pdk-sm-findings">.*?<li#s', $h ) ?: '<li bij 0 bevindingen';
} );
safe( 'AC-SM-008 de tab leest ook de optie pdk_sm_last_scan als er geen argument is', static function () {
	fresh( [ 'pdk_sm_last_scan' => [ 'time' => 1765270000, 'findings' => [ 'Probe-post gevonden: ID 7' ] ] ] );
	$h = tab();
	return false !== strpos( $h, 'Probe-post gevonden: ID 7' ) && false !== strpos( $h, wp_date( 'Y-m-d H:i', 1765270000 ) ) ?: 'optie niet gelezen';
} );
safe( 'AC-SM-008 2 bevindingen: precies 2x <li binnen <ul class="pdk-sm-findings">, in volgorde, geen link', static function () {
	fresh();
	$h = tab( [ 'time' => 1765270000, 'findings' => [ 'Probe-post gevonden: ID 7', 'Beheerders gewijzigd. Was: a | Nu: b' ] ] );
	if ( ! preg_match( '#<ul class="pdk-sm-findings">(.*?)</ul>#s', $h, $m ) ) { return 'geen <ul class="pdk-sm-findings">'; }
	preg_match_all( '#<li\b#', $m[1], $li );
	return 2 === count( $li[0] ) && 0 === substr_count( $m[1], '<a ' ) && strpos( $m[1], 'Probe-post' ) < strpos( $m[1], 'Beheerders' ) ?: 'li=' . count( $li[0] );
} );
safe( 'AC-SM-008 scan-formulier: method post, action admin-post.php, hidden action=pdk_spam_scan en een _wpnonce voor pdk_spam_scan', static function () {
	fresh();
	$h = tab( [ 'time' => 1, 'findings' => [] ] );
	foreach ( forms( $h ) as [ $attrs, $inner ] ) {
		if ( hidden_has( $inner, 'action', 'pdk_spam_scan' ) ) {
			return 1 === preg_match( '#method="post"#i', $attrs ) && 1 === preg_match( '#action="[^"]*admin-post\.php"#', $attrs ) && hidden_has( $inner, '_wpnonce', 'nonce-pdk_spam_scan' ) && false === strpos( $inner, '<form' ) ?: 'formulier klopt niet: ' . $attrs;
		}
	}
	return 'geen formulier met hidden action=pdk_spam_scan';
} );
safe( 'AC-SM-010 instellingenformulier: los van het scan-formulier, hidden action=pdk_save_settings, pdk_tab=spam_monitor, nonce voor pdk_save_settings, velden voor e-mail en IP\'s, geen class pdk-settings-form', static function () {
	fresh();
	$h = tab( [ 'time' => 1, 'findings' => [] ] );
	if ( false !== strpos( $h, 'class="pdk-settings-form"' ) ) { return 'wrapper-form-klasse aanwezig'; }
	foreach ( forms( $h ) as [ $attrs, $inner ] ) {
		if ( hidden_has( $inner, 'action', 'pdk_save_settings' ) ) {
			if ( hidden_has( $inner, 'action', 'pdk_spam_scan' ) ) { return 'scan en instellingen in één formulier'; }
			return hidden_has( $inner, 'pdk_tab', 'spam_monitor' ) && hidden_has( $inner, '_wpnonce', 'nonce-pdk_save_settings' )
				&& null !== tag_for( $inner, 'spam_monitor[email]' ) && null !== tag_for( $inner, 'spam_monitor[trusted_ips]' )
				&& 1 === preg_match( '#method="post"#i', $attrs ) && 1 === preg_match( '#action="[^"]*admin-post\.php"#', $attrs ) ?: 'velden/nonce/pdk_tab ontbreken';
		}
	}
	return 'geen instellingenformulier';
} );
safe( 'AC-SM-010 zonder constanten: velden niet disabled en geen "Ingesteld in wp-config.php"; opgeslagen waarden staan in de velden', static function () {
	fresh( [ 'pdk_theme_options' => [ 'spam_monitor' => [ 'email' => 'beheer@example.nl', 'trusted_ips' => [ '192.0.2.1', '2001:db8::1' ] ] ] ] );
	$h = tab( [ 'time' => 1, 'findings' => [] ] );
	return ! defined( 'PDK_SM_EMAIL' ) && ! defined( 'PDK_SM_TRUSTED_IPS' ) && ! is_disabled( tag_for( $h, 'spam_monitor[email]' ) ) && ! is_disabled( tag_for( $h, 'spam_monitor[trusted_ips]' ) )
		&& false === strpos( $h, 'Ingesteld in wp-config.php' ) && false !== strpos( $h, 'beheer@example.nl' ) && false !== strpos( $h, '192.0.2.1' ) && false !== strpos( $h, '2001:db8::1' ) ?: 'velden/tekst kloppen niet';
} );
safe( 'AC-SM-013 render_inline(): kwaadaardige bevindingen blijven inert (geen <script/<img/<a binnen de lijst, wel &lt;script&gt;)', static function () {
	fresh();
	$f = [ 'gokterm in link: https://casino.example/<script>alert(1)</script> (x)', 'Sessie a: IP 1.2.3.4, ingelogd 0, UA "><img src=x onerror=alert(1)>' ];
	$h = tab( [ 'time' => 1765270000, 'findings' => $f ] );
	if ( ! preg_match( '#<ul class="pdk-sm-findings">(.*?)</ul>#s', $h, $m ) ) { return 'geen lijst'; }
	foreach ( [ '<script', '<img', '<a ' ] as $bad ) { if ( false !== stripos( $m[1], $bad ) ) { return "{$bad} binnen de lijst"; } }
	if ( false === strpos( $m[1], '&lt;script&gt;' ) ) { return 'geen &lt;script&gt;'; }
	foreach ( [ '<script>alert(1)', '<img src=x', 'onerror=alert(1)>' ] as $bad ) { if ( false !== strpos( $h, $bad ) ) { return "{$bad} in de tab"; } }
	return 2 === preg_match_all( '#<li\b#', $m[1] ) ?: 'aantal li';
} );
safe( 'AC-SM-013 opgeslagen instellingen met HTML worden ook geëscaped (e-mail en IP-lijst)', static function () {
	fresh( [ 'pdk_theme_options' => [ 'spam_monitor' => [ 'email' => 'x"><script>alert(1)</script>', 'trusted_ips' => [ '"><img src=x onerror=alert(2)>' ] ] ] ] );
	$h = tab( [ 'time' => 1, 'findings' => [] ] );
	foreach ( [ '<script>alert(1)', '<img src=x' ] as $bad ) { if ( false !== strpos( $h, $bad ) ) { return "{$bad} in de tab"; } }
	return true;
} );

// ============================================================================
echo "\nAC-SM-010 (H) Instellingen: validatie, vervangen en constanten\n";
// ============================================================================
$sm_opts = static fn() => $GLOBALS['opts']['pdk_theme_options'] ?? null;
$stored  = static fn( array $sm ): array => [ 'pdk_theme_options' => [ 'other' => [ 'x' => 1 ], 'spam_monitor' => $sm ] ];
safe( 'AC-SM-010 (a) een geldig e-mailadres wordt opgeslagen; andere sleutels (enabled, trusted_ips, andere modules) blijven gelijk', static function () use ( $stored, $sm_opts ) {
	fresh( $stored( [ 'enabled' => true, 'email' => '', 'trusted_ips' => [ '192.0.2.1' ] ] ) );
	$r = PDK_Spam_Monitor::save( [ 'email' => 'beheer@example.nl' ] );
	return [] === ( $r['errors'] ?? [] ) && $sm_opts() === [ 'other' => [ 'x' => 1 ], 'spam_monitor' => [ 'enabled' => true, 'email' => 'beheer@example.nl', 'trusted_ips' => [ '192.0.2.1' ] ] ] ?: json_encode( [ $r, $sm_opts() ] );
} );
safe( 'AC-SM-010 (a) "beheer@" geeft een error met de waarde en slaat niets op', static function () use ( $stored, $sm_opts ) {
	$o = $stored( [ 'enabled' => true, 'email' => 'oud@example.nl', 'trusted_ips' => [] ] );
	fresh( $o );
	$r = PDK_Spam_Monitor::save( [ 'email' => 'beheer@' ] );
	return isset( $r['errors']['email'] ) && false !== strpos( (string) $r['errors']['email'], 'beheer@' ) && [] === $GLOBALS['calls'] && $sm_opts() === $o['pdk_theme_options'] ?: json_encode( [ $r, $GLOBALS['calls'] ] );
} );
safe( 'AC-SM-010 (a) "" wordt opgeslagen en het effectieve adres is dan admin_email', static function () use ( $stored ) {
	fresh( $stored( [ 'enabled' => false, 'email' => 'oud@example.nl', 'trusted_ips' => [] ] ) );
	$r = PDK_Spam_Monitor::save( [ 'email' => '' ] );
	return [] === ( $r['errors'] ?? [] ) && '' === $GLOBALS['opts']['pdk_theme_options']['spam_monitor']['email'] && 'admin@example.test' === PDK_Spam_Monitor::email() ?: json_encode( [ $r, PDK_Spam_Monitor::email() ] );
} );
safe( 'AC-SM-010 (a) email(): het opgeslagen adres, zonder constante', static function () use ( $stored ) {
	fresh( $stored( [ 'email' => 'beheer@example.nl' ] ) );
	return 'beheer@example.nl' === PDK_Spam_Monitor::email() ?: PDK_Spam_Monitor::email();
} );
safe( 'AC-SM-010 (b) "203.0.113.7, 2001:db8::1\n198.51.100.9\n203.0.113.7" -> 3 IP\'s (v4 en v6, ontdubbeld, volgorde behouden)', static function () use ( $stored ) {
	fresh( $stored( [ 'enabled' => false, 'email' => '', 'trusted_ips' => [] ] ) );
	$r = PDK_Spam_Monitor::save( [ 'trusted_ips' => "203.0.113.7, 2001:db8::1\n198.51.100.9\n203.0.113.7" ] );
	return [ '203.0.113.7', '2001:db8::1', '198.51.100.9' ] === ( $GLOBALS['opts']['pdk_theme_options']['spam_monitor']['trusted_ips'] ?? null ) && [] === ( $r['errors'] ?? [] ) ?: json_encode( $GLOBALS['opts']['pdk_theme_options']['spam_monitor'] ?? null );
} );
safe( 'AC-SM-010 (b) CRLF-regels, lege delen en spaties geven dezelfde lijst', static function () use ( $stored ) {
	fresh( $stored( [] ) );
	PDK_Spam_Monitor::save( [ 'trusted_ips' => "203.0.113.7,, \r\n 198.51.100.9 \r\n" ] );
	return [ '203.0.113.7', '198.51.100.9' ] === ( $GLOBALS['opts']['pdk_theme_options']['spam_monitor']['trusted_ips'] ?? null ) ?: json_encode( $GLOBALS['opts']['pdk_theme_options']['spam_monitor']['trusted_ips'] ?? null );
} );
foreach ( [ '10.0.0.300', 'abc', '203.0.113.7, 10.0.0.300', '192.0.2.0/24' ] as $bad ) {
	safe( "AC-SM-010 (b) \"{$bad}\" -> error die de foute waarde noemt, niets opgeslagen", static function () use ( $stored, $bad, $sm_opts ) {
		$o = $stored( [ 'enabled' => true, 'email' => '', 'trusted_ips' => [ '192.0.2.9' ] ] );
		fresh( $o );
		$r   = PDK_Spam_Monitor::save( [ 'trusted_ips' => $bad ] );
		$bad_part = '203.0.113.7, 10.0.0.300' === $bad ? '10.0.0.300' : $bad;
		return isset( $r['errors']['trusted_ips'] ) && false !== strpos( (string) $r['errors']['trusted_ips'], $bad_part ) && [] === $GLOBALS['calls'] && $sm_opts() === $o['pdk_theme_options'] ?: json_encode( [ $r, $GLOBALS['calls'] ] );
	} );
}
safe( 'AC-SM-010 een fout in het ene veld voorkomt ook het opslaan van het andere (alles of niets)', static function () use ( $stored, $sm_opts ) {
	$o = $stored( [ 'enabled' => true, 'email' => 'oud@example.nl', 'trusted_ips' => [] ] );
	fresh( $o );
	$r = PDK_Spam_Monitor::save( [ 'email' => 'nieuw@example.nl', 'trusted_ips' => '10.0.0.300' ] );
	return isset( $r['errors']['trusted_ips'] ) && [] === $GLOBALS['calls'] && $sm_opts() === $o['pdk_theme_options'] ?: json_encode( [ $r, $GLOBALS['calls'] ] );
} );
safe( 'AC-SM-010 (b) opgeslagen [a,b,c] en dan "d" opslaan -> precies [d] (de lijst wordt vervangen, niet per index gemerged)', static function () use ( $stored ) {
	fresh( $stored( [ 'enabled' => true, 'email' => 'beheer@example.nl', 'trusted_ips' => [ '192.0.2.1', '192.0.2.2', '192.0.2.3' ] ] ) );
	$r = PDK_Spam_Monitor::save( [ 'trusted_ips' => '192.0.2.4' ] );
	$sm = $GLOBALS['opts']['pdk_theme_options']['spam_monitor'] ?? [];
	return [ '192.0.2.4' ] === ( $sm['trusted_ips'] ?? null ) && true === $sm['enabled'] && 'beheer@example.nl' === $sm['email'] && 1 === $GLOBALS['opts']['pdk_theme_options']['other']['x'] ?: json_encode( $sm );
} );
safe( 'AC-SM-010 (b) opgeslagen [a,b,c] en dan "" opslaan -> []', static function () use ( $stored ) {
	fresh( $stored( [ 'enabled' => true, 'email' => '', 'trusted_ips' => [ '192.0.2.1', '192.0.2.2', '192.0.2.3' ] ] ) );
	$r = PDK_Spam_Monitor::save( [ 'trusted_ips' => '' ] );
	return [] === ( $GLOBALS['opts']['pdk_theme_options']['spam_monitor']['trusted_ips'] ?? null ) && [] === ( $r['errors'] ?? [] ) ?: json_encode( $GLOBALS['opts']['pdk_theme_options']['spam_monitor'] ?? null );
} );
safe( 'AC-SM-010 opslaan zonder bestaande instellingen maakt de sub-array aan zonder de module in te schakelen', static function () {
	fresh();
	PDK_Spam_Monitor::save( [ 'email' => 'beheer@example.nl', 'trusted_ips' => '192.0.2.1' ] );
	$sm = $GLOBALS['opts']['pdk_theme_options']['spam_monitor'] ?? null;
	return is_array( $sm ) && 'beheer@example.nl' === $sm['email'] && [ '192.0.2.1' ] === $sm['trusted_ips'] && true !== ( $sm['enabled'] ?? false ) ?: json_encode( $sm );
} );
safe( 'AC-SM-010 trusted_ips() zonder constante: de opgeslagen lijst (lijst, geen gaten in de sleutels)', static function () use ( $stored ) {
	fresh( $stored( [ 'trusted_ips' => [ '192.0.2.1', '2001:db8::1' ] ] ) );
	return [ '192.0.2.1', '2001:db8::1' ] === PDK_Spam_Monitor::trusted_ips() ?: json_encode( PDK_Spam_Monitor::trusted_ips() );
} );
// (c) Constanten: kindprocessen, omdat define() niet terug te draaien is.
$consts_child = static function ( string $scen ): array {
	$out = [];
	exec( escapeshellarg( PHP_BINARY ) . ' -d zend.assertions=1 -d assert.exception=1 ' . escapeshellarg( __FILE__ ) . ' consts ' . escapeshellarg( $scen ) . ' 2>&1', $out, $code );
	$j = json_decode( implode( "\n", $out ), true );
	return [ $code, $j, implode( "\n", array_slice( $out, 0, 4 ) ) ];
};
[ $code, $j, $raw ] = $consts_child( 'both' );
check( 'AC-SM-010 (c) kindproces met beide constanten draait zonder fout', 0 === $code && is_array( $j ), $raw );
check( 'AC-SM-010 (c) email() komt uit PDK_SM_EMAIL (gaat voor het opgeslagen adres)', is_array( $j ) && 'const@example.test' === $j['email'] );
check( 'AC-SM-010 (c) trusted_ips() komt uit PDK_SM_TRUSTED_IPS: gesplitst, getrimd, gefilterd, als lijst', is_array( $j ) && [ '198.51.100.1', '203.0.113.7' ] === $j['ips'] );
check( 'AC-SM-010 (c) beide velden zijn disabled en tonen "Ingesteld in wp-config.php" (2x) met constantenaam en waarde', is_array( $j ) && $j['email_tag'] && $j['ips_tag'] && $j['email_dis'] && $j['ips_dis'] && 2 === $j['ingesteld'] && $j['has_email_const'] && $j['has_ips_const'] && $j['has_email_val'] && $j['has_ips_val'], json_encode( $j ) );
check( 'AC-SM-010 (c) na opslaan (disabled velden posten niets) zijn de opgeslagen waarden onveranderd', is_array( $j ) && true === $j['unchanged'] );
[ $code, $j, $raw ] = $consts_child( 'ips_empty' );
check( 'AC-SM-010 (c) kindproces met alleen PDK_SM_TRUSTED_IPS = \'\' draait zonder fout', 0 === $code && is_array( $j ), $raw );
check( 'AC-SM-010 (c) PDK_SM_TRUSTED_IPS = \'\' geeft [] (de opgeslagen lijst telt niet), het opgeslagen adres blijft gelden', is_array( $j ) && [] === $j['ips'] && 'stored@example.test' === $j['email'], json_encode( $j ) );
check( 'AC-SM-010 (c) alleen het IP-veld is disabled, het e-mailveld niet; "Ingesteld in wp-config.php" 1x', is_array( $j ) && $j['ips_dis'] && ! $j['email_dis'] && $j['email_tag'] && 1 === $j['ingesteld'] && $j['has_ips_const'], json_encode( $j ) );

// ============================================================================
echo "\nAC-SM-011 (H) Ability: registratie, schema, rechten en uitvoer\n";
// ============================================================================
$ab_args = static function () use ( $names ): array { $names(); return $GLOBALS['registered_args']['pdk-theme-options/spam-get-findings'] ?? []; };
safe( 'AC-SM-011 met klasse PDK_Spam_Monitor precies één naam: pdk-theme-options/spam-get-findings', static function () use ( $names ) {
	fresh( [ 'site_settings' => [] ] );
	return [ 'pdk-theme-options/spam-get-findings' ] === $names() ?: json_encode( $names() );
} );
safe( 'AC-SM-011 meta, annotaties en input-schema uit D-SM-09 (readonly, niet destructive, idempotent; leeg object, default [])', static function () use ( $ab_args ) {
	$a = $ab_args();
	$s = $a['input_schema'] ?? [];
	return 'pdk-theme-options' === ( $a['category'] ?? null )
		&& true === ( $a['meta']['show_in_rest'] ?? null ) && true === ( $a['meta']['mcp']['public'] ?? null )
		&& true === ( $a['meta']['annotations']['readonly'] ?? null ) && false === ( $a['meta']['annotations']['destructive'] ?? null ) && true === ( $a['meta']['annotations']['idempotent'] ?? null )
		&& 'object' === ( $s['type'] ?? null ) && false === ( $s['additionalProperties'] ?? null ) && [] === ( $s['default'] ?? null ) && empty( $s['properties'] )
		&& is_callable( $a['permission_callback'] ?? null ) && is_callable( $a['execute_callback'] ?? null )
		?: json_encode( [ $a['meta'] ?? null, $s ] );
} );
safe( 'AC-SM-011 output-schema: { scanned_at: [integer, null], findings: array<string> }', static function () use ( $ab_args ) {
	$o = $ab_args()['output_schema'] ?? [];
	$p = $o['properties'] ?? [];
	$t = $p['scanned_at']['type'] ?? null;
	return 'object' === ( $o['type'] ?? null ) && is_array( $t ) && [ 'integer', 'null' ] === ( static function ( $a ) { sort( $a ); return $a; } )( $t )
		&& 'array' === ( $p['findings']['type'] ?? null ) && 'string' === ( $p['findings']['items']['type'] ?? null ) && [ 'findings', 'scanned_at' ] === ( static function ( $a ) { sort( $a ); return $a; } )( array_keys( $p ) )
		?: json_encode( $o );
} );
safe( 'AC-SM-011 de beschrijving zegt dat de data onbetrouwbaar is (R-SM-04) en dat het alleen lezen is', static function () use ( $ab_args ) {
	$d = (string) ( $ab_args()['description'] ?? '' );
	return false !== stripos( $d, 'onbetrouwbaar' ) && '' !== trim( (string) ( $ab_args()['label'] ?? '' ) ) ?: $d;
} );
safe( 'AC-SM-011 permission callback: true met, false zonder manage_options', static function () use ( $ab_args ) {
	$p = $ab_args()['permission_callback'];
	$GLOBALS['can'] = true;  $met    = $p();
	$GLOBALS['can'] = false; $zonder = $p();
	$GLOBALS['can'] = true;
	return true === $met && false === $zonder ?: json_encode( [ $met, $zonder ] );
} );
safe( 'AC-SM-011 execute zonder manage_options (ook als de permission callback omzeild wordt): WP_Error pdk_forbidden, geen data', static function () use ( $ab_args ) {
	$e = $ab_args()['execute_callback'];
	fresh( [ 'pdk_sm_last_scan' => [ 'time' => 1765270000, 'findings' => [ 'geheim' ] ] ] );
	$GLOBALS['can'] = false;
	$r = $e( [] );
	$GLOBALS['can'] = true;
	return is_wp_error( $r ) && 'pdk_forbidden' === $r->get_error_code() && false === strpos( json_encode( $r->get_error_message() ), 'geheim' ) ?: 'geen WP_Error pdk_forbidden';
} );
safe( 'AC-SM-011 execute met manage_options geeft { scanned_at, findings } gelijk aan pdk_sm_last_scan', static function () use ( $ab_args ) {
	$e = $ab_args()['execute_callback'];
	fresh( [ 'pdk_sm_last_scan' => [ 'time' => 1765270000, 'findings' => [ 'Probe-post gevonden: ID 5', 'Sessie a: IP 1.2.3.4, ingelogd 0, UA x' ] ] ] );
	$r = $e( [] );
	return same( $r, [ 'scanned_at' => 1765270000, 'findings' => [ 'Probe-post gevonden: ID 5', 'Sessie a: IP 1.2.3.4, ingelogd 0, UA x' ] ] ) && is_int( $r['scanned_at'] ) ?: json_encode( $r );
} );
safe( 'AC-SM-011 zonder scan: scanned_at null en findings []; een kapotte optie (geen array) geeft hetzelfde', static function () use ( $ab_args ) {
	$e = $ab_args()['execute_callback'];
	fresh();
	$a = $e( [] );
	fresh( [ 'pdk_sm_last_scan' => 'rommel' ] );
	$b = $e( [] );
	return same( $a, [ 'scanned_at' => null, 'findings' => [] ] ) && same( $b, [ 'scanned_at' => null, 'findings' => [] ] ) ?: json_encode( [ $a, $b ] );
} );
safe( 'AC-SM-011 execute scant niet en schrijft niets: geen $wpdb-aanroep, geen update_option/delete_option, geen mail', static function () use ( $ab_args ) {
	$e = $ab_args()['execute_callback'];
	fresh( [ 'pdk_sm_last_scan' => [ 'time' => 5, 'findings' => [ 'x' ] ] ] );
	$GLOBALS['wpdb'] = new T_WPDB();
	$e( [] );
	return [] === $GLOBALS['wpdb_calls'] && [] === $GLOBALS['calls'] && 0 === mails_n() ?: json_encode( [ $GLOBALS['wpdb_calls'], $GLOBALS['calls'] ] );
} );

// ============================================================================
echo "\nAC-SM-014 (H) Opruimen: deactivate() en load_modules() met de klasse geladen\n";
// ============================================================================
safe( 'AC-SM-014 deactivate() met geladen module: wp_unschedule_hook( pdk_sm_daily )', static function () use ( $deactivate ) {
	return class_exists( 'PDK_Spam_Monitor', false ) && in_array( 'pdk_sm_daily', $deactivate(), true ) ?: 'niet afgemeld';
} );
safe( 'AC-SM-014 load_modules() met de module aan: laadt/construeert de module en roept pdk_sm_daily niet af', static function () use ( $load_modules ) {
	$load_modules( [ 'spam_monitor' => [ 'enabled' => true ] ] );
	return ! in_array( 'pdk_sm_daily', $GLOBALS['unsched'], true ) && 1 === count( hook_calls( 'pdk_sm_daily' ) ) ?: 'unsched=' . json_encode( $GLOBALS['unsched'] ) . ' hooks=' . count( hook_calls( 'pdk_sm_daily' ) );
} );

// ============================================================================
echo "\nAC-SM-004 (H) / NFR-SM Bronscan van de module\n";
// ============================================================================
check( "AC-SM-004 bronscan: nergens in modules/spam-monitor/ wordt de sleutel 'password' gelezen (nooit het wachtwoord)", 0 === preg_match( '/([\'"])password\1/', $sm_src ) );
check( 'AC-SM-004 bronscan: de module bevat code (anders is de scan betekenisloos)', strlen( $sm_src ) > 2000 );
check( 'NFR-SM-03 bronscan: alleen detectie (geen wp_delete_*, wp_update_post, wp_insert_post, unlink, rmdir, wp_set_password)', 0 === preg_match( '/\b(?:wp_delete_\w+|wp_update_post|wp_insert_post|wp_set_password)\s*\(|\b(?:unlink|rmdir)\s*\(/', $sm_src ) );
check( 'R-SM-06 bronscan: de module zet zelf geen wp_mail_content_type', false === strpos( $sm_src, 'wp_mail_content_type' ) );
check( 'D-SM-02 bronscan: glob( ... ) ?: [] voor de pluginmappen', 1 === preg_match( '/glob\(.*?\)\s*\?:\s*(?:\[\s*\]|array\(\s*\))/s', $sm_src ) );

echo "\n";
if ( $GLOBALS['t_fail'] > 0 ) {
	echo 'MISLUKT: ' . $GLOBALS['t_fail'] . ' van ' . $GLOBALS['t_checks'] . " checks\n";
	exit( 1 );
}
echo 'OK: ' . $GLOBALS['t_checks'] . " checks geslaagd\n";
