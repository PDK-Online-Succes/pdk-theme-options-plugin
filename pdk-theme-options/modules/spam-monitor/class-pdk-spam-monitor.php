<?php
/**
 * Module: Spam-monitor
 *
 * Detecteert verborgen/geïnjecteerde spamlinks, application passwords, verdachte beheerderssessies,
 * wijzigingen in de beheerders en onbekende pluginmappen. Alleen detectie en melding: er wordt niets
 * verwijderd of geblokkeerd. Normatief: docs/spam-monitor-brief.md.
 *
 * Opties (autoload uit): pdk_sm_admins, pdk_sm_last_hash, pdk_sm_last_scan = { time, findings }.
 * Cron: pdk_sm_daily. WP-CLI: wp pdk-scan. Constanten in wp-config.php gaan voor: PDK_SM_EMAIL, PDK_SM_TRUSTED_IPS.
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/includes/class-pdk-spam-detect.php';

class PDK_Spam_Monitor {

	const SCAN_ACTION = 'pdk_spam_scan';

	public function __construct( PDK_Loader $loader ) {
		$loader->add_action( 'init', $this, 'ensure_scheduled' );
		$loader->add_action( 'pdk_sm_daily', $this, 'daily', 10, 0 );
		// Precies 2 argumenten: het platte wachtwoord (3e argument) komt zo nooit binnen.
		$loader->add_action( 'wp_create_application_password', $this, 'on_application_password', 10, 2 );
		$loader->add_action( 'upgrader_process_complete', $this, 'on_upgrader_complete', 10, 2 );
		$loader->add_action( 'admin_post_' . self::SCAN_ACTION, $this, 'handle_scan', 10, 0 );

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			WP_CLI::add_command( 'pdk-scan', [ $this, 'cli' ] );
		}
	}

	// -------------------------------------------------------------------------
	// Instellingen
	// -------------------------------------------------------------------------

	/** Meldadres: constante, anders het opgeslagen adres, anders admin_email. */
	public static function email(): string {
		if ( defined( 'PDK_SM_EMAIL' ) ) {
			return (string) PDK_SM_EMAIL;
		}
		$stored = PDK_Settings::get( 'spam_monitor', 'email' );
		return is_string( $stored ) && '' !== trim( $stored ) ? trim( $stored ) : (string) get_option( 'admin_email' );
	}

	/** Vertrouwde IP's: de constante (ook als die leeg is), anders de opgeslagen lijst. Exacte vergelijking, geen CIDR. */
	public static function trusted_ips(): array {
		if ( defined( 'PDK_SM_TRUSTED_IPS' ) ) {
			return array_values( array_filter( array_map( 'trim', explode( ',', (string) PDK_SM_TRUSTED_IPS ) ) ) );
		}
		$stored = PDK_Settings::get( 'spam_monitor', 'trusted_ips' );
		return is_array( $stored ) ? array_values( array_filter( $stored, 'is_string' ) ) : [];
	}

	/**
	 * Slaat meldadres en/of vertrouwde IP's op. Een ontbrekende sleutel blijft ongemoeid.
	 * Eén fout betekent: niets opgeslagen. Geeft [ 'errors' => [ veld => melding ] ].
	 */
	public static function save( array $input ): array {
		$errors = [];
		$new    = [];

		if ( isset( $input['email'] ) ) {
			$email = trim( (string) $input['email'] );
			if ( '' !== $email && ! is_email( $email ) ) {
				/* translators: %s: ingevoerd e-mailadres */
				$errors['email'] = sprintf( __( 'Ongeldig e-mailadres: %s.', 'pdk-theme-options' ), $email );
			} else {
				$new['email'] = $email;
			}
		}

		if ( isset( $input['trusted_ips'] ) ) {
			$ips = [];
			$bad = [];
			foreach ( preg_split( '/[,\r\n]+/', (string) $input['trusted_ips'] ) as $part ) {
				$part = trim( $part );
				if ( '' === $part ) {
					continue;
				}
				if ( false === filter_var( $part, FILTER_VALIDATE_IP ) ) {
					$bad[] = $part;
				} elseif ( ! in_array( $part, $ips, true ) ) {
					$ips[] = $part;
				}
			}
			if ( $bad ) {
				/* translators: %s: ongeldige IP-adressen */
				$errors['trusted_ips'] = sprintf( __( 'Ongeldig IP-adres: %s.', 'pdk-theme-options' ), implode( ', ', $bad ) );
			} else {
				$new['trusted_ips'] = $ips;
			}
		}

		if ( $errors ) {
			return [ 'errors' => $errors ];
		}

		// Bewust géén PDK_Settings::update(): die merget lijsten per index, waardoor
		// een kortere lijst oude IP's zou houden. Hier vervangt de sub-array.
		$options                 = (array) PDK_Settings::get();
		$options['spam_monitor'] = array_merge( (array) ( $options['spam_monitor'] ?? [] ), $new );
		update_option( PDK_Settings::OPTION_KEY, $options );

		return [ 'errors' => [] ];
	}

	// -------------------------------------------------------------------------
	// Scan
	// -------------------------------------------------------------------------

	/**
	 * Voert alle controles uit en geeft de bevindingen (leeg = schoon). Schrijft pdk_sm_admins,
	 * maar niet pdk_sm_last_scan: dat doet de aanroeper.
	 */
	public static function scan(): array {
		global $wpdb;
		$home     = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$findings = [];

		// 1. Inhoud van posts, pagina's en templates. Revisies niet: daar blijft oude spam in staan.
		$where = implode( ' OR ', array_fill( 0, count( PDK_Spam_Detect::LIKES ), 'post_content LIKE %s' ) );
		$last  = 0;
		do {
			$rows = $wpdb->get_results( $wpdb->prepare(
				"SELECT ID, post_type, post_status, post_title, post_content FROM {$wpdb->posts}
				 WHERE ID > %d AND post_type NOT IN ('revision','nav_menu_item') AND ({$where}) ORDER BY ID LIMIT 200",
				array_merge( [ $last ], PDK_Spam_Detect::LIKES )
			) );
			foreach ( $rows as $r ) {
				$last = (int) $r->ID;
				foreach ( PDK_Spam_Detect::scan_html( (string) $r->post_content, $home ) as $hit ) {
					$findings[] = "Post {$r->ID} ({$r->post_type}, {$r->post_status}) \"{$r->post_title}\": {$hit}";
				}
			}
		} while ( 200 === count( $rows ) );

		// 2. Widgets.
		foreach ( $wpdb->get_results( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE 'widget\\_%'" ) as $o ) {
			foreach ( PDK_Spam_Detect::scan_html( (string) $o->option_value, $home ) as $hit ) {
				$findings[] = "Widget {$o->option_name}: {$hit}";
			}
		}

		// 3. Testposts van de aanvaller (worden normaal direct weer verwijderd), in elke status.
		foreach ( $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE post_name LIKE 'seo-super-tool-probe-%'" ) as $id ) {
			$findings[] = "Probe-post gevonden: ID {$id}";
		}

		// 4. Application passwords: toegang die een wachtwoordreset en 2FA omzeilt.
		//    Alleen naam, tijden en IP worden gelezen, nooit het wachtwoord zelf.
		foreach ( $wpdb->get_results( "SELECT user_id, meta_value FROM {$wpdb->usermeta} WHERE meta_key = '_application_passwords'" ) as $m ) {
			foreach ( (array) maybe_unserialize( $m->meta_value ) as $ap ) {
				$ap         = (array) $ap;
				$created    = (int) ( $ap['created'] ?? 0 );
				$last_used  = (int) ( $ap['last_used'] ?? 0 );
				$findings[] = sprintf(
					'Application password "%s" bij user %d (aangemaakt %s, laatst gebruikt %s vanaf %s)',
					$ap['name'] ?? '?',
					(int) $m->user_id,
					$created ? gmdate( 'Y-m-d H:i', $created ) : '?',
					$last_used ? gmdate( 'Y-m-d H:i', $last_used ) : 'nooit',
					! empty( $ap['last_ip'] ) ? $ap['last_ip'] : '-'
				);
			}
		}

		// 5. Beheerderssessies met een verdachte user-agent, of vanaf een IP buiten de vertrouwde lijst.
		$trusted = self::trusted_ips();
		$admins  = get_users( [ 'role' => 'administrator', 'orderby' => 'ID' ] );
		foreach ( $admins as $u ) {
			foreach ( WP_Session_Tokens::get_instance( $u->ID )->get_all() as $s ) {
				if ( PDK_Spam_Detect::session_suspicious( $s, $trusted ) ) {
					$findings[] = sprintf(
						'Sessie %s: IP %s, ingelogd %s, UA %s',
						$u->user_login,
						$s['ip'] ?? '',
						gmdate( 'Y-m-d H:i', (int) ( $s['login'] ?? 0 ) ),
						$s['ua'] ?? ''
					);
				}
			}
		}

		// 6. Wijziging in de lijst met beheerders. De eerste run is de baseline; daarna altijd opslaan.
		$list = implode( ', ', array_map( static fn( $u ): string => "{$u->user_login} <{$u->user_email}>", $admins ) );
		$prev = get_option( 'pdk_sm_admins' );
		if ( false !== $prev && $prev !== $list ) {
			$findings[] = "Beheerders gewijzigd. Was: {$prev} | Nu: {$list}";
		}
		update_option( 'pdk_sm_admins', $list, false );

		// 7. Mappen in /plugins zonder geldige plugin, zoals de lege map na een mislukte upload.
		//    PDK zelf draait als MU-plugin of staat in get_plugins(), en geeft dus geen bevinding.
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$known = array_map( 'dirname', array_keys( get_plugins() ) );
		foreach ( glob( WP_PLUGIN_DIR . '/*', GLOB_ONLYDIR ) ?: [] as $dir ) {
			if ( ! in_array( basename( $dir ), $known, true ) ) {
				$findings[] = 'Onbekende pluginmap: ' . basename( $dir );
			}
		}

		return $findings;
	}

	private static function store_scan( array $findings ): void {
		update_option( 'pdk_sm_last_scan', [ 'time' => time(), 'findings' => $findings ], false );
	}

	// -------------------------------------------------------------------------
	// Cron en meldingen
	// -------------------------------------------------------------------------

	public function ensure_scheduled(): void {
		if ( ! wp_next_scheduled( 'pdk_sm_daily' ) ) {
			wp_schedule_event( time() + 300, 'daily', 'pdk_sm_daily' );
		}
	}

	/** Dagelijkse scan: alleen mailen als de bevindingen (zonder last_used/last_ip) anders zijn dan bij de vorige scan. */
	public function daily( ?array $findings = null ): void {
		$findings ??= self::scan();
		$hash       = md5( implode( "\n", array_map( [ PDK_Spam_Detect::class, 'hash_key' ], $findings ) ) );
		if ( $findings && get_option( 'pdk_sm_last_hash' ) !== $hash ) {
			wp_mail(
				self::email(),
				'[PDK Spam Monitor] Verdachte zaken op ' . home_url(),
				implode( "\n\n", $findings ) . "\n\nOpnieuw controleren: wp pdk-scan"
			);
		}
		update_option( 'pdk_sm_last_hash', $hash, false );
		self::store_scan( $findings );
	}

	public function on_application_password( $user_id, $item ): void {
		$name = self::one_line( (string) ( is_array( $item ) ? $item['name'] ?? '?' : '?' ) );
		self::alert( sprintf( 'Application password "%s" aangemaakt voor user %d', $name, (int) $user_id ) );
	}

	public function on_upgrader_complete( $upgrader, $extra ): void {
		if ( is_array( $extra ) && 'plugin' === ( $extra['type'] ?? null ) && 'install' === ( $extra['action'] ?? null ) ) {
			self::alert( 'Plugin geïnstalleerd' );
		}
	}

	/** Directe melding in platte tekst, zonder eigen content-type. */
	private static function alert( string $what ): void {
		$user = wp_get_current_user();
		$env  = static fn( string $key ): string => isset( $_SERVER[ $key ] ) ? self::one_line( (string) $_SERVER[ $key ] ) : '-';
		wp_mail(
			self::email(),
			'[PDK Spam Monitor] ' . $what . ' - ' . home_url(),
			sprintf(
				"%s\n\nSite: %s\nGebruiker: %s\nIP: %s\nUser-agent: %s\nTijd: %s",
				$what,
				home_url(),
				$user->exists() ? $user->user_login : '-',
				$env( 'REMOTE_ADDR' ),
				$env( 'HTTP_USER_AGENT' ),
				current_time( 'mysql' )
			)
		);
	}

	/** Regeleinden en andere stuurtekens weg: tekst van buiten komt in een onderwerp of koptekst. */
	private static function one_line( string $text ): string {
		return (string) preg_replace( '/[\x00-\x1F\x7F]+/', ' ', $text );
	}

	// -------------------------------------------------------------------------
	// "Nu scannen" en WP-CLI
	// -------------------------------------------------------------------------

	/** admin-post: scant, slaat de scan op (geen mail, hash ongemoeid) en gaat terug naar de tab. */
	public function handle_scan( ?array $findings = null ): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Geen toegang.', 'pdk-theme-options' ), 403 );
		}
		check_admin_referer( self::SCAN_ACTION );

		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( 300 );
		}
		self::store_scan( $findings ?? self::scan() );

		wp_safe_redirect( add_query_arg(
			[ 'page' => 'pdk-theme-options', 'tab' => 'spam_monitor' ],
			admin_url( 'admin.php' )
		) );
		exit;
	}

	public function cli(): void {
		$this->cli_report( self::scan() );
	}

	/** Slaat de scan op en meldt: exit 0 zonder bevindingen, anders één regel per bevinding en exit 1. */
	public function cli_report( array $findings ): void {
		self::store_scan( $findings );
		if ( ! $findings ) {
			WP_CLI::success( 'Niets verdachts gevonden.' );
			return;
		}
		foreach ( $findings as $line ) {
			// Stuurtekens (bijv. ESC-reeksen uit een user-agent) onschadelijk maken; de opslag blijft ongewijzigd.
			WP_CLI::line( (string) preg_replace( '/[\x00-\x08\x0B-\x1F\x7F]/', '?', $line ) );
		}
		WP_CLI::halt( 1 );
	}

	// -------------------------------------------------------------------------
	// Tab
	// -------------------------------------------------------------------------

	/** Echo't de tab-HTML: twee losse formulieren (geen wrapper-form). */
	public static function render_inline( ?array $last_scan = null ): void {
		$last = $last_scan ?? get_option( 'pdk_sm_last_scan' );
		$sm   = (array) PDK_Settings::get( 'spam_monitor' );
		$ips  = $sm['trusted_ips'] ?? [];

		echo '<div class="pdk-spam-monitor">';

		// 1. Laatste scan en "Nu scannen".
		echo '<h2>' . esc_html__( 'Laatste scan', 'pdk-theme-options' ) . '</h2>';
		if ( ! is_array( $last ) ) {
			echo '<p>' . esc_html__( 'Nog geen scan uitgevoerd.', 'pdk-theme-options' ) . '</p>';
		} else {
			$findings = array_values( array_filter( (array) ( $last['findings'] ?? [] ), 'is_string' ) );
			echo '<p>' . esc_html( sprintf(
				/* translators: 1: datum en tijd, 2: aantal bevindingen */
				__( 'Scan van %1$s: %2$d bevinding(en).', 'pdk-theme-options' ),
				wp_date( 'Y-m-d H:i', (int) ( $last['time'] ?? 0 ) ),
				count( $findings )
			) ) . '</p>';
			if ( ! $findings ) {
				echo '<p>' . esc_html__( 'Niets verdachts gevonden.', 'pdk-theme-options' ) . '</p>';
			} else {
				// Tekst van de aanvaller: alleen geëscaped, nooit als link of HTML.
				echo '<ul class="pdk-sm-findings">';
				foreach ( $findings as $line ) {
					echo '<li>' . esc_html( $line ) . '</li>';
				}
				echo '</ul>';
			}
		}

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( self::SCAN_ACTION );
		echo '<input type="hidden" name="action" value="' . esc_attr( self::SCAN_ACTION ) . '">';
		submit_button( __( 'Nu scannen', 'pdk-theme-options' ), 'secondary', 'submit', false );
		echo '</form>';
		echo '<p class="description">' . esc_html__( 'De scan loopt direct en kan op een grote site lang duren; op de server gaat het ook met wp pdk-scan. Tijden in de bevindingen zijn UTC.', 'pdk-theme-options' ) . '</p>';

		// 2. Instellingen.
		echo '<h2>' . esc_html__( 'Instellingen', 'pdk-theme-options' ) . '</h2>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'pdk_save_settings' );
		echo '<input type="hidden" name="action" value="pdk_save_settings">';
		echo '<input type="hidden" name="pdk_tab" value="spam_monitor">';
		echo '<table class="form-table"><tbody>';

		echo '<tr><th scope="row"><label for="pdk-sm-email">' . esc_html__( 'Meldadres', 'pdk-theme-options' ) . '</label></th><td>';
		echo '<input type="email" id="pdk-sm-email" class="regular-text" name="spam_monitor[email]" value="' . esc_attr( (string) ( $sm['email'] ?? '' ) ) . '"'
			. ( defined( 'PDK_SM_EMAIL' ) ? ' disabled="disabled"' : '' ) . '>';
		if ( defined( 'PDK_SM_EMAIL' ) ) {
			self::render_constant_note( 'PDK_SM_EMAIL', (string) PDK_SM_EMAIL );
		}
		echo '<p class="description">' . esc_html__( 'Leeg: het beheerdersadres van de site.', 'pdk-theme-options' ) . '</p>';
		echo '</td></tr>';

		echo '<tr><th scope="row"><label for="pdk-sm-ips">' . esc_html__( 'Vertrouwde IP\'s', 'pdk-theme-options' ) . '</label></th><td>';
		echo '<textarea id="pdk-sm-ips" class="large-text code" rows="4" name="spam_monitor[trusted_ips]"'
			. ( defined( 'PDK_SM_TRUSTED_IPS' ) ? ' disabled="disabled"' : '' ) . '>'
			. esc_textarea( implode( "\n", is_array( $ips ) ? array_filter( $ips, 'is_string' ) : [] ) ) . '</textarea>';
		if ( defined( 'PDK_SM_TRUSTED_IPS' ) ) {
			self::render_constant_note( 'PDK_SM_TRUSTED_IPS', implode( ', ', self::trusted_ips() ) );
		}
		echo '<p class="description">' . esc_html__( 'Eén IP-adres per regel of kommagescheiden (IPv4 en IPv6, zonder CIDR). Beheerderssessies vanaf een ander IP worden gemeld. Leeg: alleen verdachte user-agents worden gemeld.', 'pdk-theme-options' ) . '</p>';
		echo '</td></tr>';

		echo '</tbody></table>';
		submit_button( __( 'Instellingen opslaan', 'pdk-theme-options' ) );
		echo '</form>';
		echo '</div>';
	}

	private static function render_constant_note( string $constant, string $value ): void {
		echo '<p class="description">' . esc_html( sprintf(
			/* translators: 1: naam van de constante, 2: waarde */
			__( 'Ingesteld in wp-config.php (%1$s): %2$s', 'pdk-theme-options' ),
			$constant,
			'' === $value ? __( '(leeg)', 'pdk-theme-options' ) : $value
		) ) . '</p>';
	}
}
