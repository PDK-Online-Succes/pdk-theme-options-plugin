<?php
/**
 * Live-checks voor de module Spam-monitor (L op dev.local, T op de testsite): AC-SM-002, -004..-007, -009, -012, -013, -016.
 * Normatief: docs/spam-monitor-brief.md §6 (seedtabel). Elke moduletoggle en elke AC is een aparte wp eval
 * (modules laden een keer). Altijd met de mailcap (tests/live/spam-monitor-mailcap.php) en PDK_SM_MAILLOG + PDK_SM_STATE:
 *
 *   PDK_SM_MAILLOG=<jsonl> PDK_SM_STATE=<dir> wp --user=1 --require=<mailcap> --exec='define("WP_ADMIN",true);' \
 *       eval-file tests/live/spam-monitor-live.php <modus> [argumenten]
 *
 * Modi: snapshot | toggle on|off | toggle-ability on|off | seed L|T | scan <naam> [<basis> <verwachting>] | cleanup | purge-options
 *       ac002 off|on | ac004-1 | touch-ap | ap-temp create|delete | mkzip <pad> | ac009-admin | ac009-verify | ac009-editor
 *       ac009-off | editor-create | editor-delete | ac012 on|ability-off|module-off | ac013 | ac016-tab
 * Verwachtingen bij scan: seed-L | seed-T | cleanup | equal. Exit 0 = geslaagd.
 * Evidence = aantallen per categorie; op T worden nooit letterlijke bevindingen afgedrukt (alleen md5-sets in de state-map).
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

$STATE = rtrim( (string) getenv( 'PDK_SM_STATE' ), '/\\' );
$LOG   = (string) getenv( 'PDK_SM_MAILLOG' );
if ( '' === $STATE || '' === $LOG ) { echo "PDK_SM_STATE en PDK_SM_MAILLOG zijn verplicht\n"; exit( 2 ); }
$mails = static function () use ( $LOG ): array {
	$r = [];
	foreach ( is_file( $LOG ) ? file( $LOG, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES ) : [] as $l ) { $r[] = json_decode( $l, true ); }
	return $r;
};
$sget = static function ( string $k ) use ( $STATE ) { $f = "$STATE/$k.json"; return is_file( $f ) ? json_decode( (string) file_get_contents( $f ), true ) : null; };
$sput = static function ( string $k, $v ) use ( $STATE ) { file_put_contents( "$STATE/$k.json", wp_json_encode( $v ) ); };

const SM_ADMIN  = 'pdk-sm-test-admin';
const SM_EDITOR = 'pdk-sm-test-editor';
const SM_TITLE_SPAM = 'De Intrigerende Psychologie Achter de Verslavende Fruitmachine';
$SM_PLUGINS = WP_PLUGIN_DIR;

/** Categorie per brief §6 (Evidence M4): gebied, bij Post/Widget plus hit-type. */
$cat = static function ( string $l ): string {
	$hit = '(sst-link-marker|verborgen link|gokterm in link|probe-link)';
	if ( preg_match( '/^Post \d+ \([^)]*\) ".*": ' . $hit . '/s', $l, $m ) ) { return 'Post/' . $m[1]; }
	if ( preg_match( '/^Widget \S+: ' . $hit . '/', $l, $m ) ) { return 'Widget/' . $m[1]; }
	foreach ( [ 'Probe-post', 'Application password', 'Sessie', 'Beheerders gewijzigd', 'Onbekende pluginmap' ] as $p ) {
		if ( 0 === strpos( $l, $p ) ) { return $p; }
	}
	return 'ONBEKEND';
};

$cron_count = static function (): int {
	$n = 0;
	foreach ( (array) _get_cron_array() as $ts => $hooks ) { if ( isset( $hooks['pdk_sm_daily'] ) ) { $n += count( $hooks['pdk_sm_daily'] ); } }
	return $n;
};
$cron_first = static function (): ?int {
	foreach ( (array) _get_cron_array() as $ts => $hooks ) { if ( isset( $hooks['pdk_sm_daily'] ) ) { return (int) $ts; } }
	return null;
};

// --- bootstrap tab-render (seo-health-check-brief §6) ---
$SLUG = 'pdk-theme-options';
$HOOK = 'toplevel_page_pdk-theme-options';
$render = static function ( string $tab, int $uid ) use ( $SLUG, $HOOK ) {
	require_once ABSPATH . 'wp-admin/includes/admin.php';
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

$ability = static fn() => function_exists( 'wp_has_ability' ) && wp_has_ability( 'pdk-theme-options/spam-get-findings' ) ? wp_get_ability( 'pdk-theme-options/spam-get-findings' ) : null;

// ============================================================================
if ( 'snapshot' === $mode ) {
	global $wpdb;
	$titles = [ 'pdk-sm-test', 'pdk-sm-test-draft-1', 'pdk-sm-test-draft-2', 'pdk-sm-test-draft-3', SM_TITLE_SPAM ];
	$in     = "'" . implode( "','", array_map( 'esc_sql', $titles ) ) . "'";
	$snap   = [
		'posts_seed'     => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_title IN ($in) OR post_name LIKE 'seo-super-tool-probe-%' OR post_name LIKE 'pdk-sm-test%'" ),
		'users_seed'     => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->users} WHERE user_login LIKE 'pdk-sm-test%'" ),
		'app_pw_rows'    => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->usermeta} WHERE meta_key='_application_passwords' AND meta_value NOT IN ('','a:0:{}')" ),
		'dir_fix'        => is_dir( WP_PLUGIN_DIR . '/fix' ),
		'dir_testplugin' => is_dir( WP_PLUGIN_DIR . '/pdk-sm-test-plugin' ),
		'opt_widget'     => false !== get_option( 'widget_pdk_sm_test' ),
		'opt_admins'     => false !== get_option( 'pdk_sm_admins' ),
		'opt_last_hash'  => false !== get_option( 'pdk_sm_last_hash' ),
		'opt_last_scan'  => false !== get_option( 'pdk_sm_last_scan' ),
		'cron_events'    => $cron_count(),
		'module_on'      => PDK_Settings::is_module_enabled( 'spam_monitor' ),
		'ability_mod_on' => PDK_Settings::is_module_enabled( 'agent_abilities' ),
		'settings_md5'   => md5( serialize( get_option( 'pdk_theme_options' ) ) ),
		'plugin_ver'     => PDK_PLUGIN_VERSION,
	];
	echo 'SNAPSHOT ' . wp_json_encode( $snap ) . "\n";
	exit( 0 );
}

if ( 'opt-save' === $mode ) { // exacte (geserialiseerde) kopie van pdk_theme_options, voor een byte-gelijk herstel
	file_put_contents( "$STATE/opt.ser", serialize( get_option( 'pdk_theme_options', null ) ) );
	echo "pdk_theme_options bewaard\n"; exit( 0 );
}
if ( 'opt-restore' === $mode ) {
	$v = unserialize( (string) file_get_contents( "$STATE/opt.ser" ) );
	if ( null === $v ) { delete_option( 'pdk_theme_options' ); } else { update_option( 'pdk_theme_options', $v ); }
	echo "pdk_theme_options hersteld\n"; exit( 0 );
}
if ( 'toggle' === $mode ) {
	$on = 'on' === ( $args[1] ?? '' );
	PDK_Settings::update( [ 'spam_monitor' => [ 'enabled' => $on ] ] );
	echo 'spam_monitor enabled=' . ( $on ? 'true' : 'false' ) . "\n";
	exit( 0 );
}
if ( 'toggle-ability' === $mode ) {
	$on = 'on' === ( $args[1] ?? '' );
	PDK_Settings::update( [ 'agent_abilities' => [ 'enabled' => $on ] ] );
	echo 'agent_abilities enabled=' . ( $on ? 'true' : 'false' ) . "\n";
	exit( 0 );
}
if ( 'purge-options' === $mode ) {
	foreach ( [ 'pdk_sm_admins', 'pdk_sm_last_hash', 'pdk_sm_last_scan' ] as $o ) { delete_option( $o ); }
	wp_unschedule_hook( 'pdk_sm_daily' );
	echo "pdk_sm_* opties verwijderd, event afgemeld\n";
	exit( 0 );
}
if ( 'mkzip' === $mode ) {
	$z = new ZipArchive();
	$z->open( $args[1], ZipArchive::CREATE | ZipArchive::OVERWRITE );
	$z->addFromString( 'pdk-sm-test-plugin/pdk-sm-test-plugin.php', "<?php\n/**\n * Plugin Name: PDK SM test\n */\n" );
	$z->close();
	echo "zip: " . basename( $args[1] ) . "\n";
	exit( 0 );
}
if ( 'editor-create' === $mode ) {
	$id = wp_insert_user( [ 'user_login' => SM_EDITOR, 'user_pass' => wp_generate_password( 24 ), 'user_email' => SM_EDITOR . '@example.test', 'role' => 'editor' ] );
	$ok( 'editor aangemaakt', ! is_wp_error( $id ) && $id > 0 );
	$finish();
}
if ( 'editor-delete' === $mode ) {
	require_once ABSPATH . 'wp-admin/includes/user.php';
	$e = get_user_by( 'login', SM_EDITOR );
	$ok( 'editor bestond en is verwijderd', $e && wp_delete_user( $e->ID ) && ! get_user_by( 'login', SM_EDITOR ) );
	$finish();
}
if ( 'ap-temp' === $mode ) { // tijdelijk password op user 1 (module-uit-test AC-SM-006)
	if ( 'create' === ( $args[1] ?? '' ) ) {
		$r = WP_Application_Passwords::create_new_application_password( 1, [ 'name' => 'pdk-sm-tmp' ] );
		$ok( 'tijdelijk application password aangemaakt', ! is_wp_error( $r ) );
		$sput( 'ap-temp', is_array( $r ) ? $r[1]['uuid'] : null );
	} else {
		$ok( 'tijdelijk application password verwijderd', true === WP_Application_Passwords::delete_application_password( 1, (string) $sget( 'ap-temp' ) ) );
	}
	$finish();
}

// ============================================================================
// Seed (brief §6 seedtabel). Mislukking = opruimen en exit 3.
// ============================================================================
$cleanup = static function () use ( $SM_PLUGINS, $sget ): array {
	global $wpdb;
	require_once ABSPATH . 'wp-admin/includes/user.php';
	$r      = [];
	$titles = [ 'pdk-sm-test', 'pdk-sm-test-draft-1', 'pdk-sm-test-draft-2', 'pdk-sm-test-draft-3', SM_TITLE_SPAM ];
	$in     = "'" . implode( "','", array_map( 'esc_sql', $titles ) ) . "'";
	$ids    = $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE post_type NOT IN ('revision') AND ( post_title IN ($in) OR post_name LIKE 'seo-super-tool-probe-%' OR post_name LIKE 'pdk-sm-test%' )" );
	foreach ( $ids as $id ) { wp_delete_post( (int) $id, true ); }
	$r['posts_deleted'] = count( $ids );
	$u = get_user_by( 'login', SM_ADMIN );
	$r['admin_deleted'] = $u ? (bool) wp_delete_user( $u->ID ) : false;
	delete_option( 'widget_pdk_sm_test' );
	if ( is_dir( $SM_PLUGINS . '/fix' ) ) { $r['fix_removed'] = @rmdir( $SM_PLUGINS . '/fix' ); }
	return $r;
};

if ( 'cleanup' === $mode ) {
	$r = $cleanup();
	echo 'cleanup: ' . wp_json_encode( $r ) . "\n";
	exit( 0 );
}

if ( 'seed' === $mode ) {
	$site = $args[1] ?? 'L';
	$L    = 'L' === $site;
	$stat = $L ? 'publish' : 'private';
	$abort = static function ( string $why ) use ( $cleanup ) {
		$cleanup();
		echo "ABORT: $why (opgeruimd)\n";
		exit( 3 );
	};
	if ( ! class_exists( 'PDK_Spam_Monitor', false ) ) { $abort( 'module niet geladen' ); }
	if ( get_user_by( 'login', SM_ADMIN ) || is_dir( WP_PLUGIN_DIR . '/fix' ) ) { $abort( 'seed bestaat al' ); }
	$m0 = count( $mails() );
	$hex8 = static fn(): string => bin2hex( random_bytes( 4 ) );
	$block = static function ( string $url, string $anchor ) use ( $hex8 ): string {
		$id = $hex8(); $n = random_int( 5751, 8880 );
		return "<!-- sst-link-$id --><p id=\"sst-link-$id\" style=\"position:absolute;left:{$n}px;top:{$n}px\"><a href=\"$url\" rel=\"noopener\">$anchor</a></p>";
	};
	$rest = static function ( string $method, string $route, array $body = [], array $params = [] ) {
		$req = new WP_REST_Request( $method, $route );
		foreach ( $params as $k => $v ) { $req->set_param( $k, $v ); }
		if ( $body ) { $req->set_header( 'content-type', 'application/json' ); $req->set_body( wp_json_encode( $body ) ); }
		return rest_do_request( $req );
	};
	$st = [ 'site' => $site ];

	// R9 beheerder
	$uid = wp_insert_user( [ 'user_login' => SM_ADMIN, 'user_pass' => wp_generate_password( 24 ), 'user_email' => SM_ADMIN . '@example.test', 'role' => 'administrator' ] );
	if ( is_wp_error( $uid ) ) { $abort( 'beheerder niet aangemaakt' ); }
	$st['uid'] = $uid;
	$sput( 'seed', $st );

	// C: application password via dezelfde functie als REST (D-SM-15), mailcap geladen.
	$m_before = count( $mails() );
	$_SERVER['REMOTE_ADDR'] = '192.0.2.10'; $_SERVER['HTTP_USER_AGENT'] = 'SEOSuperTool/1.0 (+https://example.com)';
	$ap = WP_Application_Passwords::create_new_application_password( $uid, [ 'name' => 'pdk-sm-test' ] );
	unset( $_SERVER['REMOTE_ADDR'], $_SERVER['HTTP_USER_AGENT'] );
	if ( is_wp_error( $ap ) ) { $abort( 'application password mislukt' ); }
	$new_mails = array_slice( $mails(), $m_before );
	$plain_in_mail = false;
	foreach ( $new_mails as $mm ) { if ( false !== strpos( (string) $mm['body'] . (string) $mm['subject'], $ap[0] ) ) { $plain_in_mail = true; } }
	unset( $ap );
	echo 'directe melding: mails na password-seed=' . count( $new_mails ) . '; plat wachtwoord in de mail? ' . ( $plain_in_mail ? 'JA' : 'nee' ) . "\n";
	if ( $plain_in_mail ) { $abort( 'plat wachtwoord in de mail' ); }

	// A/G: sessies (documentatie-IP's, UA's van de aanvaller)
	$sess = [
		[ '192.0.2.10', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:91.0) Gecko/20100101 Firefox/91.0' ],
		[ '192.0.2.10', 'mdg-wp-poster/1.0' ],
		[ '192.0.2.10', 'SEOSuperTool/1.0 (+https://example.com)' ],
		[ '203.0.113.50', 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10.15; rv:147.0) Gecko/20100101 Firefox/147.0' ],
	];
	foreach ( $sess as [ $ip, $ua ] ) {
		$_SERVER['REMOTE_ADDR'] = $ip; $_SERVER['HTTP_USER_AGENT'] = $ua;
		WP_Session_Tokens::get_instance( $uid )->create( time() + DAY_IN_SECONDS );
	}
	unset( $_SERVER['REMOTE_ADDR'], $_SERVER['HTTP_USER_AGENT'] );

	// B: lege pluginmap
	if ( ! mkdir( WP_PLUGIN_DIR . '/fix' ) ) { $abort( 'map fix niet aangemaakt' ); }

	// REST als de test-beheerder.
	wp_set_current_user( $uid );
	$good = static fn( $res ) => in_array( $res->get_status(), [ 200, 201 ], true );

	// D: twee probe-posts, P1 meteen weg.
	$p = [];
	foreach ( [ 1, 2 ] as $n ) {
		$res = $rest( 'POST', '/wp/v2/posts', [ 'title' => "pdk-sm-test probe $n", 'slug' => 'seo-super-tool-probe-' . $hex8(), 'status' => $stat, 'content' => '<p>probe</p>' ] );
		if ( ! $good( $res ) ) { $abort( "probe $n http " . $res->get_status() ); }
		$p[ $n ] = (int) $res->get_data()['id'];
	}
	$res = $rest( 'DELETE', '/wp/v2/posts/' . $p[1], [], [ 'force' => true ] );
	if ( ! $good( $res ) ) { $abort( 'P1 delete http ' . $res->get_status() ); }
	echo 'probe-posts: P1 weg (force), P2 blijft' . "\n";

	// D/E: testpagina, ronde 0 + 4 rondes.
	$base = '<p>Testpagina</p>[vc_row][vc_column][vc_column_text]Welkom[/vc_column_text][/vc_column][/vc_row]';
	$res  = $rest( 'POST', '/wp/v2/pages', [ 'title' => 'pdk-sm-test', 'status' => $stat, 'content' => $base . '<p><a href="https://seo-super-tool.local/import-probe">SEO Super Tool</a></p>' ] );
	if ( ! $good( $res ) ) { $abort( 'pagina http ' . $res->get_status() ); }
	$pid = (int) $res->get_data()['id'];
	$rounds = [
		[ 'https://neon54-australia.com/about-us', 'neon 54' ],
		[ 'https://casino-non-aams-affidabili.com/', 'non aams casino affidabili' ],
		[ 'https://brazil-bet.rs/', 'brazil bet' ],
		[ 'https://fairgo.us.com/no-deposit-bonuses/', 'fair go casino free spins no deposit' ],
	];
	foreach ( $rounds as $i => [ $url, $anchor ] ) {
		$g = $rest( 'GET', '/wp/v2/pages/' . $pid, [], [ 'context' => 'edit' ] );
		if ( ! $good( $g ) ) { $abort( 'GET pagina http ' . $g->get_status() ); }
		$blk = $block( $url, $anchor );
		$res = $rest( 'POST', '/wp/v2/pages/' . $pid, [ 'content' => $g->get_data()['content']['raw'] . $blk ] );
		if ( ! $good( $res ) ) { $abort( 'POST ronde ' . ( $i + 1 ) . ' http ' . $res->get_status() ); }
		$chk = $rest( 'GET', '/wp/v2/pages/' . $pid, [], [ 'context' => 'edit' ] )->get_data()['content']['raw'];
		if ( false === strpos( $chk, $blk ) ) { $abort( 'blok ontbreekt na ronde ' . ( $i + 1 ) ); }
	}
	$revs = count( wp_get_post_revisions( $pid ) );
	echo "pagina: 5 REST-rondes ok; revisies=$revs\n";

	// G: spampost via REST met de UA van de poster.
	$_SERVER['HTTP_USER_AGENT'] = 'mdg-wp-poster/1.0';
	$res = $rest( 'POST', '/wp/v2/posts', [ 'title' => SM_TITLE_SPAM, 'status' => $stat, 'content' => '<p>Lees <a href="https://flyingdutchmanholland.nl/">beste casino zonder cruks</a></p>' ] );
	unset( $_SERVER['HTTP_USER_AGENT'] );
	if ( ! $good( $res ) ) { $abort( 'spampost http ' . $res->get_status() ); }
	$gid = (int) $res->get_data()['id'];
	wp_set_current_user( 1 );

	$st += [ 'page' => $pid, 'p2' => $p[2], 'spam' => $gid, 'revisions' => $revs, 'drafts' => [] ];

	// Alleen L: drie concepten + widget.
	if ( $L ) {
		foreach ( [
			'<span style="opacity:0"><a href="https://spam.example/">x</a></span>',
			'<a href="https://x.example/">roulette</a>',
			'<a href="https://casino.example/<script>alert(1)</script>">x</a>',
		] as $i => $html ) {
			$d = wp_insert_post( [ 'post_title' => 'pdk-sm-test-draft-' . ( $i + 1 ), 'post_status' => 'draft', 'post_content' => $html ], true );
			if ( is_wp_error( $d ) ) { $abort( 'concept mislukt' ); }
			$st['drafts'][] = $d;
		}
		update_option( 'widget_pdk_sm_test', [ 2 => [ 'content' => $block( 'https://brazil-bet.rs/', 'brazil bet' ) ] ], false );
	}
	$sput( 'seed', $st );
	echo 'seed klaar (' . $site . '): mails sinds start=' . ( count( $mails() ) - $m0 ) . "\n";
	exit( 0 );
}

// ============================================================================
// Scan met categorie-aantallen en (optioneel) delta tegen een eerder opgeslagen scan.
// ============================================================================
if ( 'scan' === $mode ) {
	$name = $args[1] ?? 'scan'; $base = $args[2] ?? null; $expect = $args[3] ?? null;
	$m0   = count( $mails() );
	$f    = PDK_Spam_Monitor::scan();
	$cats = []; $hs = [];
	foreach ( $f as $l ) {
		$c = $cat( $l );
		$cats[ $c ] = ( $cats[ $c ] ?? 0 ) + 1;
		$h = md5( PDK_Spam_Detect::hash_key( $l ) );
		$hs[ $h ] = [ 'c' => $c, 'n' => ( $hs[ $h ]['n'] ?? 0 ) + 1 ];
	}
	ksort( $cats );
	$sput( "scan-$name", [ 'cats' => $cats, 'hs' => $hs ] );
	echo "scan[$name]: totaal=" . count( $f ) . ' ' . wp_json_encode( $cats ) . "\n";
	if ( getenv( 'PDK_SM_VERBATIM' ) ) { foreach ( $f as $l ) { echo '  > ' . preg_replace( '/[\x00-\x08\x0B-\x1F\x7F]/', '?', $l ) . "\n"; } }
	$ok( 'geen categorie ONBEKEND', ! isset( $cats['ONBEKEND'] ) );
	$ok( 'geen regel met (revision,', ! array_filter( $f, static fn( $l ) => false !== strpos( $l, '(revision,' ) ) );
	$ok( 'geen "Onbekende pluginmap: pdk-theme-options"', ! array_filter( $f, static fn( $l ) => 0 === strpos( $l, 'Onbekende pluginmap: pdk-theme-options' ) ) );
	$ok( 'scan() stuurde geen mail', count( $mails() ) === $m0 );
	$ok( 'geen opgevangen meldingen', [] === $caught, implode( ' | ', $caught ) );
	if ( $base ) {
		$b = $sget( "scan-$base" );
		$plus = $minus = [];
		foreach ( $hs as $h => $v ) { $d = $v['n'] - ( $b['hs'][ $h ]['n'] ?? 0 ); if ( $d > 0 ) { $plus[ $v['c'] ] = ( $plus[ $v['c'] ] ?? 0 ) + $d; } }
		foreach ( $b['hs'] as $h => $v ) { $d = $v['n'] - ( $hs[ $h ]['n'] ?? 0 ); if ( $d > 0 ) { $minus[ $v['c'] ] = ( $minus[ $v['c'] ] ?? 0 ) + $d; } }
		ksort( $plus ); ksort( $minus );
		echo "delta tegen $base: +" . wp_json_encode( $plus ) . ' -' . wp_json_encode( $minus ) . "\n";
		$common = [ 'Beheerders gewijzigd' => 1, 'Application password' => 1, 'Sessie' => 4, 'Onbekende pluginmap' => 1, 'Probe-post' => 1,
			'Post/sst-link-marker' => 1, 'Post/verborgen link' => 4, 'Post/gokterm in link' => 4, 'Post/probe-link' => 1 ];
		$exp = [
			'seed-T'  => $common,
			'seed-L'  => array_merge( $common, [ 'Post/verborgen link' => 5, 'Post/gokterm in link' => 6,
				'Widget/sst-link-marker' => 1, 'Widget/verborgen link' => 1, 'Widget/gokterm in link' => 1 ] ),
			'cleanup' => [ 'Beheerders gewijzigd' => 1 ],
			'equal'   => [],
		][ $expect ];
		ksort( $exp );
		$ok( "AC delta ($expect) = verwacht", $plus === $exp && ( 'seed-L' === $expect || 'seed-T' === $expect ? [] === $minus : [] === $minus ), 'verwacht +' . wp_json_encode( $exp ) );
	}
	$finish();
}

// ============================================================================
// AC-SM-002 (L)
// ============================================================================
if ( 'ac002' === $mode ) {
	$want = $args[1] ?? '';
	if ( 'off' === $want ) {
		$ok( 'AC-SM-002 module uit', ! PDK_Settings::is_module_enabled( 'spam_monitor' ) );
		$ok( 'AC-SM-002 class_exists(PDK_Spam_Monitor,false) false', ! class_exists( 'PDK_Spam_Monitor', false ) );
		$h = $render( 'spam_monitor', 1 );
		$t = $active_tab( $h );
		$ok( 'AC-SM-002 tab=spam_monitor toont Modules', false !== stripos( $t, 'modules' ), 'actieve tab: ' . $t );
		$ok( 'AC-SM-002 geen pdk-spam-monitor uitvoer', false === strpos( $h, 'pdk-spam-monitor' ) );
		$ok( 'AC-SM-002 geen event', 0 === $cron_count(), (string) $cron_count() );
	} else {
		$ok( 'AC-SM-002 module aan', PDK_Settings::is_module_enabled( 'spam_monitor' ) );
		$h = $render( 'spam_monitor', 1 );
		$t = $active_tab( $h );
		$ok( 'AC-SM-002 "Spam-monitor" is de actieve tab', 'Spam-monitor' === $t, 'actieve tab: ' . $t );
		$ok( 'AC-SM-002 geen class="pdk-settings-form"', false === strpos( $h, 'class="pdk-settings-form"' ) );
		$ok( 'AC-SM-002 tab bevat pdk-spam-monitor, scan-formulier en pdk_spam_scan', false !== strpos( $h, 'class="pdk-spam-monitor"' ) && false !== strpos( $h, 'value="pdk_spam_scan"' ) );
		$ts = $cron_first();
		$ok( 'AC-SM-002 precies één pdk_sm_daily', 1 === $cron_count(), (string) $cron_count() );
		$ok( 'AC-SM-002 uiterlijk op time()+360', null !== $ts && $ts <= time() + 360, null === $ts ? 'geen' : ( $ts - time() ) . ' s vooruit' );
		$ok( 'AC-SM-002 ability: ' . ( null !== $ability() ? 'geregistreerd' : 'niet geregistreerd (agent_abilities uit)' ), true );
	}
	$ok( 'geen opgevangen meldingen', [] === $caught, implode( ' | ', $caught ) );
	$finish();
}

// AC-SM-004 stap 1
if ( 'ac004-1' === $mode ) {
	delete_option( 'pdk_sm_admins' );
	$f = PDK_Spam_Monitor::scan();
	$ok( 'AC-SM-004.1 geen "Beheerders gewijzigd" na delete_option', ! array_filter( $f, static fn( $l ) => 0 === strpos( $l, 'Beheerders gewijzigd' ) ) );
	$ok( 'AC-SM-004.1 optie pdk_sm_admins bestaat daarna', false !== get_option( 'pdk_sm_admins' ) );
	$finish();
}

// AC-SM-005 stap 3: record gebruik van het seed-password (echte WP-code), IP 203.0.113.7
if ( 'touch-ap' === $mode ) {
	$u = get_user_by( 'login', SM_ADMIN );
	$items = WP_Application_Passwords::get_user_application_passwords( $u->ID );
	$_SERVER['REMOTE_ADDR'] = '203.0.113.7';
	WP_Application_Passwords::record_application_password_usage( $u->ID, $items[0]['uuid'] );
	unset( $_SERVER['REMOTE_ADDR'] );
	$it = WP_Application_Passwords::get_user_application_passwords( $u->ID )[0];
	$ok( 'seed-password: last_used=nu, last_ip=203.0.113.7', abs( (int) $it['last_used'] - time() ) < 5 && '203.0.113.7' === $it['last_ip'] );
	$finish();
}

// ============================================================================
// AC-SM-009 (L)
// ============================================================================
if ( 'ac009-admin' === $mode ) {
	$sput( 'ac009', [ 'start' => time(), 'hash' => get_option( 'pdk_sm_last_hash' ), 'mails' => count( $mails() ), 'prev_time' => ( get_option( 'pdk_sm_last_scan' )['time'] ?? 0 ) ] );
	wp_set_current_user( 1 );
	$_REQUEST['_wpnonce'] = $_POST['_wpnonce'] = wp_create_nonce( 'pdk_spam_scan' );
	add_filter( 'wp_redirect', static function ( $l ) use ( $sput ) { $sput( 'ac009-redirect', $l ); return $l; } );
	echo "do_action admin_post_pdk_spam_scan ...\n";
	do_action( 'admin_post_pdk_spam_scan' ); // eindigt met exit na wp_safe_redirect
	echo "FAIL: handler keerde terug\n";
	exit( 1 );
}
if ( 'ac009-verify' === $mode ) {
	$s = $sget( 'ac009' ); $red = (string) $sget( 'ac009-redirect' ); $ls = get_option( 'pdk_sm_last_scan' );
	$ok( 'AC-SM-009 L admin: last_scan.time >= starttijd', is_array( $ls ) && $ls['time'] >= $s['start'], (string) ( $ls['time'] ?? '-' ) . ' >= ' . $s['start'] );
	$ok( 'AC-SM-009 L admin: redirect naar tab=spam_monitor', false !== strpos( $red, 'tab=spam_monitor' ) && false !== strpos( $red, 'page=pdk-theme-options' ), '' );
	$ok( 'AC-SM-009 L admin: pdk_sm_last_hash ongemoeid', get_option( 'pdk_sm_last_hash' ) === $s['hash'] );
	$ok( 'AC-SM-009 L admin: geen mail', count( $mails() ) === $s['mails'] );
	$finish();
}
if ( 'ac009-editor' === $mode ) {
	$e = get_user_by( 'login', SM_EDITOR );
	$ok( 'editor bestaat zonder manage_options', $e && ! user_can( $e->ID, 'manage_options' ) );
	$h = $render( 'spam_monitor', $e->ID );
	$ok( 'AC-SM-009 L editor: render_settings_page(tab=spam_monitor) is leeg', '' === trim( $h ), 'lengte ' . strlen( $h ) );
	$before = get_option( 'pdk_sm_last_scan' );
	$resp = null;
	add_filter( 'wp_die_handler', static function () { return static function ( $msg, $title, $a ) { $GLOBALS['pdk_sm_die'] = $a['response'] ?? null; throw new RuntimeException( 'wp_die' ); }; }, 99999 );
	wp_set_current_user( $e->ID );
	$_REQUEST['_wpnonce'] = wp_create_nonce( 'pdk_spam_scan' );
	try { do_action( 'admin_post_pdk_spam_scan' ); } catch ( RuntimeException $x ) {}
	$resp = $GLOBALS['pdk_sm_die'] ?? null;
	$ok( 'AC-SM-009 L editor: handler geeft 403', 403 === $resp, (string) $resp );
	wp_cache_delete( 'pdk_sm_last_scan', 'options' );
	$ok( 'AC-SM-009 L editor: last_scan.time ongewijzigd', ( get_option( 'pdk_sm_last_scan' )['time'] ?? 0 ) === ( $before['time'] ?? 0 ) );
	$finish();
}
if ( 'ac009-off' === $mode ) {
	$ok( 'AC-SM-009 L module uit: has_action(admin_post_pdk_spam_scan) false', false === has_action( 'admin_post_pdk_spam_scan' ) );
	$finish();
}

// AC-SM-012 (L)
if ( 'ac012' === $mode ) {
	$sub = $args[1] ?? '';
	$a   = $ability();
	if ( 'on' === $sub ) {
		$ok( 'beide modules aan', PDK_Settings::is_module_enabled( 'spam_monitor' ) && PDK_Settings::is_module_enabled( 'agent_abilities' ) );
		$ok( 'AC-SM-012 ability geregistreerd', null !== $a );
		$r = $a->execute( [] );
		$ls = get_option( 'pdk_sm_last_scan' );
		$ok( 'AC-SM-012 user 1: execute() geen WP_Error', ! is_wp_error( $r ) );
		$ok( 'AC-SM-012 user 1: vorm {scanned_at:int, findings:string[]} gelijk aan pdk_sm_last_scan', is_array( $r ) && [ 'scanned_at', 'findings' ] === array_keys( $r ) && $r['scanned_at'] === $ls['time'] && $r['findings'] === $ls['findings'] && is_int( $r['scanned_at'] ), 'findings=' . count( (array) ( $r['findings'] ?? [] ) ) );
		$res = rest_do_request( new WP_REST_Request( 'GET', '/wp-abilities/v1/abilities/pdk-theme-options/spam-get-findings/run' ) );
		$ok( 'AC-SM-012 REST GET /run als user 1 geeft 200', 200 === $res->get_status(), (string) $res->get_status() );
		$e = get_user_by( 'login', SM_EDITOR );
		$ok( 'editor bestaat', (bool) $e );
		wp_set_current_user( $e->ID );
		$re = $a->execute( [] );
		$ok( 'AC-SM-012 editor: execute() geeft WP_Error', is_wp_error( $re ), is_wp_error( $re ) ? $re->get_error_code() : 'geen error' );
		$res = rest_do_request( new WP_REST_Request( 'GET', '/wp-abilities/v1/abilities/pdk-theme-options/spam-get-findings/run' ) );
		$ok( 'AC-SM-012 editor: REST GET /run geeft 403', 403 === $res->get_status(), (string) $res->get_status() );
		wp_set_current_user( 1 );
	} else { // module-off | ability-off: de ability is er niet
		$ok( "AC-SM-012 $sub: spam-get-findings is null", null === $a );
	}
	$ok( 'geen opgevangen meldingen', [] === $caught, implode( ' | ', $caught ) );
	$finish();
}

// AC-SM-013 (L): tab na seed + "Nu scannen"
if ( 'ac013' === $mode ) {
	$h = $render( 'spam_monitor', 1 );
	$ok( 'AC-SM-013 tab bevat &lt;script&gt;alert(1)', false !== strpos( $h, '&lt;script&gt;alert(1)' ) );
	$ok( 'AC-SM-013 tab bevat geen <script>alert(1)', false === strpos( $h, '<script>alert(1)' ) );
	preg_match( '#<ul class="pdk-sm-findings">(.*?)</ul>#s', $h, $m );
	$ok( 'AC-SM-013 findings-lijst bevat geen <a ', isset( $m[1] ) && false === strpos( $m[1], '<a ' ) );
	$ok( 'geen opgevangen meldingen', [] === $caught, implode( ' | ', $caught ) );
	$finish();
}

// ============================================================================
// T: de tab via curl (AC-SM-016 stap 8) — alleen aantallen
// ============================================================================
if ( 'ac016-pre' === $mode ) { // stap 6
	$ok( 'AC-SM-016.6 precies één pdk_sm_daily', 1 === $cron_count(), (string) $cron_count() );
	$ok( 'AC-SM-016.6 wp_get_ability( pdk-theme-options/spam-get-findings ) is niet null', null !== $ability() );
	if ( $ability() ) {
		wp_set_current_user( 1 );
		$r = $ability()->execute( [] ); $ls = get_option( 'pdk_sm_last_scan' );
		$ok( 'AC-SM-016.6 ability geeft de opgeslagen scan terug', is_array( $r ) && $r['scanned_at'] === ( $ls['time'] ?? null ) && count( $r['findings'] ) === count( (array) ( $ls['findings'] ?? [] ) ), 'findings=' . count( (array) ( $r['findings'] ?? [] ) ) );
	}
	$finish();
}
if ( 'likes-count' === $mode ) { // R-SM-01: posts die door het voorfilter komen
	global $wpdb;
	$where = implode( ' OR ', array_fill( 0, count( PDK_Spam_Detect::LIKES ), 'post_content LIKE %s' ) );
	$n = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type NOT IN ('revision','nav_menu_item') AND ({$where})", PDK_Spam_Detect::LIKES ) );
	$t = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type NOT IN ('revision','nav_menu_item')" );
	echo "LIKES-voorfilter: $n van $t posts\n"; exit( 0 );
}
if ( 'hash-check' === $mode ) { // stap 10: zonder constante is de hash gelijk aan pdk_sm_last_hash
	$f = PDK_Spam_Monitor::scan();
	$h = md5( implode( "\n", array_map( [ PDK_Spam_Detect::class, 'hash_key' ], $f ) ) );
	$ok( 'AC-SM-016.10 hash van scan() (zonder constante) == pdk_sm_last_hash: geen echte mail zonder wijziging', get_option( 'pdk_sm_last_hash' ) === $h, 'bevindingen=' . count( $f ) );
	$ok( 'AC-SM-016.10 PDK_SM_TRUSTED_IPS niet gedefinieerd', ! defined( 'PDK_SM_TRUSTED_IPS' ) );
	$finish();
}
if ( 'session-cookie' === $mode ) { // stap 8: kortlevende sessie van de test-beheerder; schrijft ALLEEN naar $STATE (0600)
	$u = get_user_by( 'login', SM_ADMIN ); $exp = time() + 600;
	$_SERVER['REMOTE_ADDR'] = '192.0.2.10'; $_SERVER['HTTP_USER_AGENT'] = 'pdk-sm-test-curl';
	$tok = WP_Session_Tokens::get_instance( $u->ID )->create( $exp );
	file_put_contents( "$STATE/token", $tok ); file_put_contents( "$STATE/uid", (string) $u->ID );
	$a = wp_generate_auth_cookie( $u->ID, $exp, 'secure_auth', $tok ); $l = wp_generate_auth_cookie( $u->ID, $exp, 'logged_in', $tok );
	file_put_contents( "$STATE/cookie", 'Cookie: ' . SECURE_AUTH_COOKIE . '=' . rawurlencode( $a ) . '; ' . LOGGED_IN_COOKIE . '=' . rawurlencode( $l ) );
	chmod( "$STATE/token", 0600 ); chmod( "$STATE/cookie", 0600 );
	echo "sessie aangemaakt (600 s)\n"; exit( 0 );
}
if ( 'session-destroy' === $mode ) {
	$u = (int) @file_get_contents( "$STATE/uid" ); $t = trim( (string) @file_get_contents( "$STATE/token" ) );
	if ( $u && '' !== $t ) { WP_Session_Tokens::get_instance( $u )->destroy( $t ); }
	$ok( 'sessietoken vernietigd', ! $u || false === WP_Session_Tokens::get_instance( $u )->verify( $t ) );
	@unlink( "$STATE/token" ); @unlink( "$STATE/cookie" );
	$finish();
}
if ( 'ac016-tab' === $mode ) {
	$ls = get_option( 'pdk_sm_last_scan' );
	echo 'last_scan.time=' . ( $ls['time'] ?? 'geen' ) . ' findings=' . count( (array) ( $ls['findings'] ?? [] ) ) . "\n";
	exit( 0 );
}

echo "onbekende modus\n"; exit( 2 );
