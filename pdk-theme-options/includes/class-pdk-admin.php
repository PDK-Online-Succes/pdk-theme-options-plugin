<?php
/**
 * Admin-instellingenpagina voor PDK Theme Options.
 *
 * Tabs die altijd zichtbaar zijn:
 *  - Modules         (overzicht + toggles)
 *  - Site Instellingen (favicon, klantgegevens — Carbon Fields migratie)
 *  - Rechten         (wie mag code-bestanden bewerken)
 *
 * Module-specifieke tabs (alleen zichtbaar als de module actief is):
 *  - PHP Functions, Custom CSS, Custom JS, Fonts, Vakantiemodus, Taalcontrole
 *
 * Login Pagina heeft geen instellingentab — vaste PDK-stijl.
 * Critical Error Status staat in de lijst met een vaste toggle — altijd actief.
 */

defined( 'ABSPATH' ) || exit;

class PDK_Admin {

	private PDK_Loader $loader;
	const PAGE_SLUG    = 'pdk-theme-options';
	const NONCE_ACTION = 'pdk_save_settings';

	/** Module-sleutels die een eigen tab krijgen (alleen als ingeschakeld). */
	private const MODULE_TABS = [
		'custom_functions' => 'PHP Functions',
		'custom_css'       => 'Custom CSS',
		'custom_js'        => 'Custom JS',
		'custom_fonts'     => 'Fonts',
		'vacation_mode'    => 'Vakantiemodus',
		'delivery_time'    => 'Levertijden',
		'language_checker' => 'Taalcontrole',
		'imgx'             => 'IMGX',
		'image_sizes'      => 'Afbeeldingsmaten',
		'oxygen_elements'  => 'Element Studio',
		'css_framework'    => 'CSS Framework',
		'seo_health_check' => 'SEO Health',
		'opcache'          => 'OPcache-controle',
		'spam_monitor'     => 'Spam-monitor',
	];

	/** Tabs met een code-editor → het bestand in de storage-map. */
	private const CODE_TABS = [
		'custom_functions' => 'custom-functions.php',
		'custom_css'       => 'custom-style.css',
		'custom_js'        => 'custom-script.js',
	];

	public function __construct( PDK_Loader $loader ) {
		$this->loader = $loader;
	}

	public function register_hooks(): void {
		$this->loader->add_action( 'admin_menu',                         $this, 'add_menu_page' );
		$this->loader->add_filter( 'submenu_file',                       $this, 'highlight_submenu' );
		$this->loader->add_action( 'admin_enqueue_scripts',              $this, 'enqueue_assets' );
		$this->loader->add_action( 'admin_post_pdk_save_settings',       $this, 'handle_save' );
		$this->loader->add_action( 'admin_post_pdk_save_fonts_display',  $this, 'handle_save_fonts_display' );
		$this->loader->add_action( 'admin_post_pdk_font_upload',         $this, 'handle_font_upload' );
		$this->loader->add_action( 'admin_post_pdk_library_upload',      $this, 'handle_library_upload' );
		$this->loader->add_action( 'admin_post_pdk_font_delete',         $this, 'handle_font_delete' );
		$this->loader->add_action( 'admin_notices',                      $this, 'show_integrity_notice' );
		$this->loader->add_action( 'admin_post_pdk_file_integrity',      $this, 'handle_integrity_action' );
		$this->loader->add_action( 'admin_post_pdk_image_sizes_save',    $this, 'handle_image_sizes_save' );
		$this->loader->add_action( 'admin_post_pdk_image_size_create',   $this, 'handle_image_size_create' );
		$this->loader->add_action( 'admin_post_pdk_image_size_delete',   $this, 'handle_image_size_delete' );
	}

	// -------------------------------------------------------------------------
	// Integriteit van de code-bestanden
	// -------------------------------------------------------------------------

	/**
	 * Waarschuwt zodra een code-bestand buiten de editor om is gewijzigd.
	 * Het bestand wordt tot die tijd niet meer geladen of uitgeserveerd.
	 */
	public function show_integrity_notice(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$tampered = pdk_tampered_files();
		if ( ! $tampered ) {
			return;
		}

		$ap_url = admin_url( 'admin-post.php' );
		?>
		<div class="notice notice-error">
			<p>
				<strong><?php esc_html_e( 'PDK Theme Options — bestand gewijzigd buiten de editor om', 'pdk-theme-options' ); ?></strong><br>
				<?php esc_html_e( 'De inhoud komt niet overeen met wat er via de editor is opgeslagen. Het bestand wordt niet geladen tot je hieronder kiest wat er moet gebeuren.', 'pdk-theme-options' ); ?>
			</p>
			<?php foreach ( $tampered as $filename ) : ?>
				<p>
					<code><?php echo esc_html( $filename ); ?></code>
					<a class="button button-small" href="<?php echo esc_url( add_query_arg(
						pdk_is_library_file( $filename )
							? [ 'page' => self::PAGE_SLUG, 'tab' => 'libraries', 'edit' => basename( $filename ), 'diff' => 1 ]
							: [ 'page' => self::PAGE_SLUG, 'tab' => array_search( $filename, self::CODE_TABS, true ), 'diff' => 1 ],
						admin_url( 'admin.php' )
					) ); ?>"><?php esc_html_e( 'Bekijk de wijziging', 'pdk-theme-options' ); ?></a>
					<?php if ( ! pdk_current_user_can_edit_code() ) : ?>
						— <?php esc_html_e( 'alleen een gebruiker met code-editor rechten kan dit afhandelen.', 'pdk-theme-options' ); ?>
					<?php endif; ?>
					<?php foreach ( pdk_current_user_can_edit_code() ? [ 'restore' => __( 'Herstel back-up', 'pdk-theme-options' ), 'accept' => __( 'Wijziging vertrouwen', 'pdk-theme-options' ) ] : [] as $op => $label ) : ?>
						<form method="post" action="<?php echo esc_url( $ap_url ); ?>" style="display:inline;margin-left:8px;">
							<?php wp_nonce_field( 'pdk_file_integrity' ); ?>
							<input type="hidden" name="action" value="pdk_file_integrity">
							<input type="hidden" name="op" value="<?php echo esc_attr( $op ); ?>">
							<input type="hidden" name="file" value="<?php echo esc_attr( $filename ); ?>">
							<button class="button button-small"><?php echo esc_html( $label ); ?></button>
						</form>
					<?php endforeach; ?>
				</p>
			<?php endforeach; ?>
		</div>
		<?php
	}

	/**
	 * "Herstel back-up" zet de laatst opgeslagen versie terug, "Wijziging
	 * vertrouwen" legt de huidige inhoud vast als nieuwe vingerafdruk.
	 * Beide vereisen de code-capability — niet alleen manage_options.
	 */
	public function handle_integrity_action(): void {
		check_admin_referer( 'pdk_file_integrity' );

		if ( ! pdk_current_user_can_edit_code() ) {
			wp_die( esc_html__( 'Je hebt geen rechten om code-bestanden te bewerken.', 'pdk-theme-options' ), 403 );
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing
		// pdk_storage_rel_path() laat de libraries-submap en gevalideerde
		// oxygen-elements/-paden door, de rest wordt tot een kale bestandsnaam
		// teruggebracht (een ongeldig oxygen-elements/-pad wordt '').
		$file = pdk_storage_rel_path( (string) wp_unslash( $_POST['file'] ?? '' ) );
		$op   = sanitize_key( $_POST['op'] ?? '' );
		// phpcs:enable

		if ( in_array( $file, pdk_watched_files(), true ) ) {
			$path = PDK_STORAGE_DIR . $file;

			if ( 'restore' === $op && file_exists( $path . '.bak' ) ) {
				$good = (string) file_get_contents( $path . '.bak' ); // phpcs:ignore
				if ( true === pdk_write_storage_file( $file, $good ) ) {
					// De schrijfactie zette de gehackte versie in .bak — terugdraaien,
					// zodat een tweede "Herstel" niet de hack terugzet.
					copy( $path, $path . '.bak' );
				}
			} elseif ( 'accept' === $op && file_exists( $path ) ) {
				pdk_store_file_hash( $file, (string) file_get_contents( $path ) ); // phpcs:ignore
			}
		}

		wp_safe_redirect( wp_get_referer() ?: admin_url() );
		exit;
	}

	public function add_menu_page(): void {
		add_menu_page(
			__( 'PDK Theme Options', 'pdk-theme-options' ),
			__( 'PDK Tools', 'pdk-theme-options' ),
			'manage_options',
			self::PAGE_SLUG,
			[ $this, 'render_settings_page' ],
			'dashicons-admin-tools',
			80
		);

		// Elke tab ook als submenu-item, zodat je er in één klik heen kunt.
		// Het eerste item krijgt de slug van de hoofdpagina en vervangt zo het
		// duplicaat dat add_menu_page() zelf aanmaakt.
		// get_admin_page_title() pakt het eerste submenu-item waarvan de slug
		// gelijk is aan ?page=, en dat is voor élke tab het eerste item. Daar
		// dus de paginatitel meegeven, anders staat op elke tab "Modules" boven.
		$first = true;
		foreach ( $this->get_tabs() as $slug => $label ) {
			add_submenu_page(
				self::PAGE_SLUG,
				$first ? __( 'PDK Theme Options', 'pdk-theme-options' ) : $label,
				$label,
				'manage_options',
				$first ? self::PAGE_SLUG : self::PAGE_SLUG . '&tab=' . $slug,
				[ $this, 'render_settings_page' ]
			);
			$first = false;
		}
	}

	/**
	 * WordPress bepaalt het actieve submenu-item op ?page=, en dat is voor elke
	 * tab hetzelfde — zonder dit staat altijd het eerste item actief.
	 */
	public function highlight_submenu( $submenu_file ) {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		if ( ! isset( $_GET['page'] ) || self::PAGE_SLUG !== sanitize_key( $_GET['page'] ) ) {
			return $submenu_file;
		}

		$tab = isset( $_GET['tab'] ) ? sanitize_key( $_GET['tab'] ) : '';
		// phpcs:enable

		$tabs = $this->get_tabs();

		return array_key_exists( $tab, $tabs ) && array_key_first( $tabs ) !== $tab
			? self::PAGE_SLUG . '&tab=' . $tab
			: self::PAGE_SLUG;
	}

	public function enqueue_assets( string $hook ): void {
		// Ctrl+S opslaan: op élke admin-pagina, niet alleen op de PDK-tabs.
		wp_enqueue_script(
			'pdk-admin-save',
			PDK_PLUGIN_URL . 'assets/js/admin-save.js',
			[],
			PDK_PLUGIN_VERSION,
			true
		);

		if ( 'toplevel_page_' . self::PAGE_SLUG !== $hook ) {
			return;
		}

		wp_enqueue_style(
			'pdk-admin',
			PDK_PLUGIN_URL . 'assets/css/admin.css',
			[],
			PDK_PLUGIN_VERSION
		);

		// Mediabibliotheek voor de favicon- en logo-velden.
		wp_enqueue_media();

		wp_enqueue_script(
			'pdk-admin',
			PDK_PLUGIN_URL . 'assets/js/admin.js',
			[ 'jquery' ],
			PDK_PLUGIN_VERSION,
			true
		);

		// CodeMirror 6-bundel: alleen op de tabs met een code-editor (671 kB).
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$huidige_tab = sanitize_key( $_GET['tab'] ?? '' );
		$code_editor = isset( self::CODE_TABS[ $huidige_tab ] )
			// De Libraries-tab heeft alleen een editor als er een bestand open staat.
			|| ( in_array( $huidige_tab, [ 'libraries', 'oxygen_elements' ], true ) && ! empty( $_GET['edit'] ) );
		// phpcs:enable

		if ( $code_editor ) {
			wp_enqueue_script(
				'pdk-code-editor',
				PDK_PLUGIN_URL . 'assets/js/editor.bundle.js',
				[],
				PDK_PLUGIN_VERSION,
				true
			);
		}

		// class_exists(): de module (en dus PDK_Image_Sizes_Batch) is alleen
		// geladen als hij aan staat — net als class_exists('PDK_Delivery_Time')
		// elders in dit bestand. Zonder die check zou een handmatige
		// ?tab=image_sizes op een uitgeschakelde module een fatale fout geven.
		if ( 'image_sizes' === $huidige_tab && class_exists( 'PDK_Image_Sizes_Batch' ) ) {
			wp_enqueue_style(
				'pdk-image-sizes-admin',
				PDK_PLUGIN_URL . 'modules/image-sizes/assets/css/image-sizes-admin.css',
				[],
				PDK_PLUGIN_VERSION
			);
			wp_enqueue_script(
				'pdk-image-sizes-admin',
				PDK_PLUGIN_URL . 'modules/image-sizes/assets/js/image-sizes-admin.js',
				[],
				PDK_PLUGIN_VERSION,
				true
			);
			// AC-003 eist dat dit het ENIGE niet-core scripthandle op deze tab is —
			// de batch-UI zit daarom in hetzelfde bestand, niet in een tweede handle.
			$batch_state = PDK_Image_Sizes_Batch::current_state();
			wp_localize_script( 'pdk-image-sizes-admin', 'pdkImageSizesBatch', [
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( PDK_Image_Sizes_Batch::NONCE_ACTION ),
				'state'   => $batch_state ? PDK_Image_Sizes_Batch::shape_for_browser( $batch_state ) : null,
				'i18n'    => [
					'running'      => __( 'Bezig…', 'pdk-theme-options' ),
					'done'         => __( 'Klaar.', 'pdk-theme-options' ),
					'cancelled'    => __( 'Gestopt.', 'pdk-theme-options' ),
					'failed'       => __( 'Het verzoek is mislukt. Kijk in je serverfoutlog.', 'pdk-theme-options' ),
					'alreadyBusy'  => __( 'Er loopt al een hergeneratie.', 'pdk-theme-options' ),
				],
			] );
		}

		wp_localize_script( 'pdk-admin', 'pdkAdmin', [
			'nonce'       => wp_create_nonce( 'pdk_admin_js' ),
			'savedText'   => __( 'Opgeslagen!', 'pdk-theme-options' ),
			'mediaTitle'  => __( 'Afbeelding kiezen', 'pdk-theme-options' ),
			'mediaButton' => __( 'Deze gebruiken', 'pdk-theme-options' ),
		] );
	}

	// -------------------------------------------------------------------------
	// Opslaan
	// -------------------------------------------------------------------------

	public function handle_save(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Geen toegang.', 'pdk-theme-options' ), 403 );
		}

		check_admin_referer( self::NONCE_ACTION );

		// phpcs:disable WordPress.Security.NonceVerification.Missing
		$tab = isset( $_POST['pdk_tab'] ) ? sanitize_key( $_POST['pdk_tab'] ) : 'modules';

		switch ( $tab ) {
			case 'modules':
				$this->save_modules();
				break;
			case 'site_settings':
				$this->save_site_settings();
				break;
			case 'vacation_mode':
				$this->save_vacation_mode();
				break;
			case 'delivery_time':
				if ( class_exists( 'PDK_Delivery_Time' ) ) {
					PDK_Delivery_Time::save();
				}
				break;
			case 'custom_fonts':
				$this->save_custom_fonts();
				break;
			case 'libraries':
				$this->save_libraries();
				break;
			case 'oxygen_elements':
				if ( class_exists( 'PDK_Oxygen_Elements' ) ) {
					$this->save_oxygen_element_file(); // doet zelf altijd een redirect.
				}
				break;
			case 'css_framework':
				if ( class_exists( 'PDK_CSS_Framework' ) ) {
					$this->save_css_framework(); // bij een fout een redirect met error.
				}
				break;
			case 'spam_monitor':
				if ( class_exists( 'PDK_Spam_Monitor' ) ) {
					$this->save_spam_monitor(); // bij een fout een redirect met error.
				}
				break;
			case 'security':
				$this->save_security();
				break;
			case 'permissions':
				$this->save_permissions();
				break;
			case 'custom_functions':
			case 'custom_css':
			case 'custom_js':
				$this->save_code_file( $tab );
				return; // save_code_file doet zelf een redirect bij fouten.
		}
		// phpcs:enable

		wp_safe_redirect( add_query_arg(
			[ 'page' => self::PAGE_SLUG, 'tab' => $tab, 'saved' => '1' ],
			admin_url( 'admin.php' )
		) );
		exit;
	}

	private function save_spam_monitor(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput
		$post  = isset( $_POST['spam_monitor'] ) && is_array( $_POST['spam_monitor'] ) ? wp_unslash( $_POST['spam_monitor'] ) : [];
		$input = [];
		foreach ( [ 'email', 'trusted_ips' ] as $key ) {
			if ( isset( $post[ $key ] ) && is_string( $post[ $key ] ) ) {
				$input[ $key ] = $post[ $key ];
			}
		}

		$result = PDK_Spam_Monitor::save( $input );
		if ( $result['errors'] ) {
			wp_safe_redirect( add_query_arg(
				[ 'page' => self::PAGE_SLUG, 'tab' => 'spam_monitor', 'error' => rawurlencode( __( 'Niets opgeslagen: ', 'pdk-theme-options' ) . implode( ' ', $result['errors'] ) ) ],
				admin_url( 'admin.php' )
			) );
			exit;
		}
	}

	private function save_css_framework(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput
		$post  = isset( $_POST['css_framework'] ) && is_array( $_POST['css_framework'] ) ? wp_unslash( $_POST['css_framework'] ) : [];
		$input = $post;

		// Een vinkje dat ontbreekt is false; lege paren-velden doen niet mee.
		$input['flow_enabled'] = ( isset( $post['flow_enabled'] ) && '' !== $post['flow_enabled'] ) ? $post['flow_enabled'] : '0';
		$pairs                 = $post['space_pairs'] ?? [];
		$input['space_pairs']  = is_array( $pairs )
			? array_values( array_filter( $pairs, static fn( $p ) => ! is_string( $p ) || '' !== trim( $p, " 	" ) ) )
			: $pairs;

		$result = PDK_CSS_Framework::save( $input );
		if ( $result['errors'] ) {
			$delen = [];
			foreach ( $result['errors'] as $veld => $melding ) {
				$delen[] = $veld . ' ' . $melding;
			}
			wp_safe_redirect( add_query_arg(
				[ 'page' => self::PAGE_SLUG, 'tab' => 'css_framework', 'error' => rawurlencode( __( 'Niets opgeslagen: ', 'pdk-theme-options' ) . implode( ' ', $delen ) ) ],
				admin_url( 'admin.php' )
			) );
			exit;
		}

		// Opgeslagen, maar de Oxygen-sync faalde: saved=1 plus een waarschuwing (D16).
		if ( 'error' === ( $result['oxygen']['status'] ?? '' ) ) {
			wp_safe_redirect( add_query_arg(
				[
					'page'    => self::PAGE_SLUG,
					'tab'     => 'css_framework',
					'saved'   => '1',
					'warning' => rawurlencode( __( 'Instellingen opgeslagen, Oxygen-sync mislukt: ', 'pdk-theme-options' ) . ( $result['oxygen']['message'] ?? '' ) ),
				],
				admin_url( 'admin.php' )
			) );
			exit;
		}
	}

	private function save_modules(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		$labels = PDK_Settings::module_labels();
		$data   = [];

		foreach ( array_keys( $labels ) as $module ) {
			// Altijd-actieve modules hebben geen checkbox in de POST (disabled
			// checkboxen posten niets) — niet overschrijven met "uit".
			if ( PDK_Settings::module_always_on( $module ) ) {
				continue;
			}

			// Toggle is uitgeschakeld zolang de afhankelijkheid ontbreekt —
			// de opgeslagen voorkeur niet overschrijven met "uit".
			if ( PDK_Settings::module_unavailable( $module ) ) {
				continue;
			}

			$data[ $module ]['enabled'] = ! empty( $_POST['modules'][ $module ]['enabled'] );
		}

		PDK_Settings::update( $data );
		// phpcs:enable
	}

	private function save_site_settings(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		$hours  = [];
		$posted = (array) ( $_POST['site_settings']['opening_hours'] ?? [] );

		foreach ( PDK_Settings::get_defaults()['site_settings']['opening_hours'] as $index => $day ) {
			$open  = sanitize_text_field( wp_unslash( $posted[ $index ]['open'] ?? '' ) );
			$close = sanitize_text_field( wp_unslash( $posted[ $index ]['close'] ?? '' ) );

			$hours[ $index ] = [
				'closed' => ! empty( $posted[ $index ]['closed'] ),
				'open'   => preg_match( '/^\d{2}:\d{2}$/', $open ) ? $open : '',
				'close'  => preg_match( '/^\d{2}:\d{2}$/', $close ) ? $close : '',
			];
		}

		$periods = [];
		foreach ( (array) ( $_POST['site_settings']['periods'] ?? [] ) as $row ) {
			if ( ! empty( $row['delete'] ) ) {
				continue;
			}

			$from = sanitize_text_field( wp_unslash( $row['from'] ?? '' ) );
			if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $from ) ) {
				continue; // Lege of ongeldige rij overslaan.
			}

			$to = sanitize_text_field( wp_unslash( $row['to'] ?? '' ) );
			if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $to ) || $to < $from ) {
				$to = $from;
			}

			$open  = sanitize_text_field( wp_unslash( $row['open'] ?? '' ) );
			$close = sanitize_text_field( wp_unslash( $row['close'] ?? '' ) );

			// Eén van de twee tijden ingevuld is geen halve openstelling —
			// dan geldt de periode als volledig gesloten.
			if ( ! preg_match( '/^\d{2}:\d{2}$/', $open ) || ! preg_match( '/^\d{2}:\d{2}$/', $close ) ) {
				$open  = '';
				$close = '';
			}

			$periods[] = [
				'from'       => $from,
				'to'         => $to,
				'label'      => sanitize_text_field( wp_unslash( $row['label'] ?? '' ) ),
				'open'       => $open,
				'close'      => $close,
				'close_shop' => ! empty( $row['close_shop'] ),
			];
		}

		// Bewust géén PDK_Settings::update(): die merget recursief, waardoor
		// verwijderde periode-rijen zouden blijven staan. array_merge vervangt
		// de hele lijst.
		$options = (array) PDK_Settings::get();

		$options['site_settings'] = array_merge( (array) ( $options['site_settings'] ?? [] ), [
				'favicon_url'         => esc_url_raw( $_POST['site_settings']['favicon_url'] ?? '' ),
				'disable_page_editor' => ! empty( $_POST['site_settings']['disable_page_editor'] ),
				'client_logo'         => esc_url_raw( $_POST['site_settings']['client_logo'] ?? '' ),
				'company_name'        => sanitize_text_field( $_POST['site_settings']['company_name'] ?? '' ),
				'company_street'      => sanitize_text_field( $_POST['site_settings']['company_street'] ?? '' ),
				'company_number'      => sanitize_text_field( $_POST['site_settings']['company_number'] ?? '' ),
				'company_zipcode'     => sanitize_text_field( $_POST['site_settings']['company_zipcode'] ?? '' ),
				'company_city'        => sanitize_text_field( $_POST['site_settings']['company_city'] ?? '' ),
				'company_phone'       => sanitize_text_field( $_POST['site_settings']['company_phone'] ?? '' ),
				'company_email'       => sanitize_email( $_POST['site_settings']['company_email'] ?? '' ),
				'social_facebook'     => esc_url_raw( $_POST['site_settings']['social_facebook'] ?? '' ),
				'social_instagram'    => esc_url_raw( $_POST['site_settings']['social_instagram'] ?? '' ),
				'social_linkedin'     => esc_url_raw( $_POST['site_settings']['social_linkedin'] ?? '' ),
				'social_twitter'      => esc_url_raw( $_POST['site_settings']['social_twitter'] ?? '' ),
				'social_youtube'      => esc_url_raw( $_POST['site_settings']['social_youtube'] ?? '' ),
				'social_tiktok'       => esc_url_raw( $_POST['site_settings']['social_tiktok'] ?? '' ),
				'opening_hours'      => $hours,
				'periods'            => $periods,
		] );

		update_option( PDK_Settings::OPTION_KEY, $options );
		// phpcs:enable
	}

	private function save_vacation_mode(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		PDK_Settings::update( [
			'vacation_mode' => [
				'message'             => wp_kses_post( $_POST['vacation_mode']['message'] ?? '' ),
				'disable_checkout'    => ! empty( $_POST['vacation_mode']['disable_checkout'] ),
				'disable_add_to_cart' => ! empty( $_POST['vacation_mode']['disable_add_to_cart'] ),
				// Periodes worden opgeslagen bij Site Instellingen → Afwijkende dagen.
			],
		] );
		// phpcs:enable
	}

	private function save_custom_fonts(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		PDK_Settings::update( [
			'custom_fonts' => [
				'display' => sanitize_key( $_POST['custom_fonts']['display'] ?? 'swap' ),
			],
		] );
		// phpcs:enable
	}

	private function save_permissions(): void {
		// wp-config is leidend — dan valt hier niets te wijzigen.
		if ( null !== pdk_config_code_editors() ) {
			return;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing
		$allowed_users = array_map( 'absint', (array) ( $_POST['allowed_users'] ?? [] ) );

		// Haal de cap weg bij ROLLEN. Oudere installaties hebben hem op de
		// administrator-rol staan; remove_cap() op een gebruiker haalt een
		// rol-cap niet weg, waardoor uitvinken van een beheerder niets deed.
		foreach ( array_keys( wp_roles()->roles ) as $role_name ) {
			$role = get_role( $role_name );
			if ( $role && $role->has_cap( PDK_CAP_EDIT_CODE ) ) {
				$role->remove_cap( PDK_CAP_EDIT_CODE );
			}
		}

		// Verwijder cap van ALLE niet-primaire gebruikers.
		$all_users = get_users( [ 'fields' => 'ID' ] );
		foreach ( $all_users as $uid ) {
			$user = get_userdata( $uid );
			if ( $user ) {
				$user->remove_cap( PDK_CAP_EDIT_CODE );
			}
		}

		// Hergeef cap aan geselecteerde gebruikers.
		foreach ( $allowed_users as $uid ) {
			$user = get_userdata( $uid );
			if ( $user ) {
				$user->add_cap( PDK_CAP_EDIT_CODE );
			}
		}
		// phpcs:enable
	}

	private function save_code_file( string $tab ): void {
		if ( ! pdk_current_user_can_edit_code() ) {
			wp_die( esc_html__( 'Je hebt geen rechten om code-bestanden te bewerken.', 'pdk-theme-options' ), 403 );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$content = wp_unslash( $_POST['file_content'] ?? '' );

		$result = pdk_write_storage_file( self::CODE_TABS[ $tab ], $content );

		if ( is_wp_error( $result ) ) {
			wp_safe_redirect( add_query_arg(
				[ 'page' => self::PAGE_SLUG, 'tab' => $tab, 'error' => rawurlencode( $result->get_error_message() ) ],
				admin_url( 'admin.php' )
			) );
			exit;
		}

		wp_safe_redirect( add_query_arg(
			[ 'page' => self::PAGE_SLUG, 'tab' => $tab, 'saved' => '1' ],
			admin_url( 'admin.php' )
		) );
		exit;
	}

	// -------------------------------------------------------------------------
	// Font-handlers (display-instelling, upload, verwijderen)
	// -------------------------------------------------------------------------

	public function handle_save_fonts_display(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Geen toegang.', 'pdk-theme-options' ), 403 );
		}

		check_admin_referer( 'pdk_save_fonts_display' );

		$allowed_outputs = [ 'inline', 'file' ];
		$css_output      = sanitize_key( $_POST['custom_fonts']['css_output'] ?? 'inline' ); // phpcs:ignore
		if ( ! in_array( $css_output, $allowed_outputs, true ) ) {
			$css_output = 'inline';
		}

		PDK_Settings::update( [
			'custom_fonts' => [
				'display'    => sanitize_key( $_POST['custom_fonts']['display'] ?? 'swap' ), // phpcs:ignore
				'css_output' => $css_output,
			],
		] );

		wp_safe_redirect( add_query_arg(
			[ 'page' => self::PAGE_SLUG, 'tab' => 'custom_fonts', 'saved' => '1' ],
			admin_url( 'admin.php' )
		) );
		exit;
	}

	public function handle_font_upload(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Geen toegang.', 'pdk-theme-options' ), 403 );
		}

		check_admin_referer( 'pdk_font_upload' );

		$redirect = add_query_arg(
			[ 'page' => self::PAGE_SLUG, 'tab' => 'custom_fonts' ],
			admin_url( 'admin.php' )
		);

		if ( empty( $_FILES['pdk_font'] ) || $_FILES['pdk_font']['error'] !== UPLOAD_ERR_OK ) {
			wp_safe_redirect( add_query_arg( 'error', rawurlencode( __( 'Geen bestand ontvangen of uploadfout.', 'pdk-theme-options' ) ), $redirect ) );
			exit;
		}

		$allowed = class_exists( 'PDK_Custom_Fonts' ) ? PDK_Custom_Fonts::allowed_extensions() : [ 'woff2', 'woff', 'ttf', 'otf' ];
		$ext     = strtolower( pathinfo( $_FILES['pdk_font']['name'], PATHINFO_EXTENSION ) );

		if ( ! in_array( $ext, $allowed, true ) ) {
			wp_safe_redirect( add_query_arg(
				'error',
				rawurlencode( sprintf( __( 'Ongeldig bestandstype. Toegestaan: %s.', 'pdk-theme-options' ), implode( ', ', $allowed ) ) ),
				$redirect
			) );
			exit;
		}

		// Bestandsnaam saneren: alleen a-z, A-Z, 0-9, koppeltekens, underscore, punt.
		$clean_name = preg_replace( '/[^a-zA-Z0-9._-]/', '', basename( $_FILES['pdk_font']['name'] ) );
		if ( ! $clean_name ) {
			wp_safe_redirect( add_query_arg( 'error', rawurlencode( __( 'Ongeldige bestandsnaam.', 'pdk-theme-options' ) ), $redirect ) );
			exit;
		}

		$font_dir = class_exists( 'PDK_Custom_Fonts' ) ? PDK_Custom_Fonts::font_dir() : WP_CONTENT_DIR . '/uploads/fonts/';

		if ( ! wp_mkdir_p( $font_dir ) ) {
			wp_safe_redirect( add_query_arg( 'error', rawurlencode( __( 'Kan de fontmap niet aanmaken.', 'pdk-theme-options' ) ), $redirect ) );
			exit;
		}

		$destination = $font_dir . $clean_name;

		if ( ! move_uploaded_file( $_FILES['pdk_font']['tmp_name'], $destination ) ) {
			wp_safe_redirect( add_query_arg( 'error', rawurlencode( __( 'Uploaden mislukt (schrijfrechten?).', 'pdk-theme-options' ) ), $redirect ) );
			exit;
		}

		wp_safe_redirect( add_query_arg( 'saved', '1', $redirect ) );
		exit;
	}

	public function handle_font_delete(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Geen toegang.', 'pdk-theme-options' ), 403 );
		}

		check_admin_referer( 'pdk_font_delete' );

		$redirect = add_query_arg(
			[ 'page' => self::PAGE_SLUG, 'tab' => 'custom_fonts' ],
			admin_url( 'admin.php' )
		);

		$font_dir  = class_exists( 'PDK_Custom_Fonts' ) ? PDK_Custom_Fonts::font_dir() : WP_CONTENT_DIR . '/uploads/fonts/';
		$allowed   = class_exists( 'PDK_Custom_Fonts' ) ? PDK_Custom_Fonts::allowed_extensions() : [ 'woff2', 'woff', 'ttf', 'otf' ];
		$filename  = sanitize_file_name( $_POST['pdk_font_file'] ?? '' ); // phpcs:ignore
		$ext       = strtolower( pathinfo( $filename, PATHINFO_EXTENSION ) );
		$full_path = $font_dir . $filename;

		// Controleer: geldige extensie, geen padtraversal, bestand bestaat in fontmap.
		if (
			! in_array( $ext, $allowed, true ) ||
			! str_starts_with( realpath( $full_path ) ?: '', realpath( $font_dir ) ?: '' ) ||
			! is_file( $full_path )
		) {
			wp_safe_redirect( add_query_arg( 'error', rawurlencode( __( 'Ongeldig bestand.', 'pdk-theme-options' ) ), $redirect ) );
			exit;
		}

		@unlink( $full_path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

		wp_safe_redirect( add_query_arg( 'saved', '1', $redirect ) );
		exit;
	}

	// -------------------------------------------------------------------------
	// Render
	// -------------------------------------------------------------------------

	public function render_settings_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$tab = isset( $_GET['tab'] ) ? sanitize_key( $_GET['tab'] ) : 'modules';

		// Als de gevraagde tab een uitgeschakelde module is, val terug op modules.
		if ( array_key_exists( $tab, self::MODULE_TABS ) && ! PDK_Settings::is_module_enabled( $tab ) ) {
			$tab = 'modules';
		}

		// Tabs met eigen forms (geen wrapper-form nodig — anders geneste forms).
		$standalone_tabs = [ 'language_checker', 'custom_fonts', 'libraries', 'imgx', 'image_sizes', 'oxygen_elements', 'seo_health_check', 'opcache', 'spam_monitor' ];
		$use_form        = ! in_array( $tab, $standalone_tabs, true );
		?>
		<div class="wrap pdk-wrap">
			<h1><?php echo esc_html( get_admin_page_title() ); ?></h1>

			<?php $this->render_notices(); ?>

			<nav class="nav-tab-wrapper">
				<?php $this->render_tabs( $tab ); ?>
			</nav>

			<?php if ( $use_form ) : ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="pdk-settings-form">
				<?php wp_nonce_field( self::NONCE_ACTION ); ?>
				<input type="hidden" name="action"  value="pdk_save_settings">
				<input type="hidden" name="pdk_tab" value="<?php echo esc_attr( $tab ); ?>">

				<div class="pdk-tab-content">
					<?php $this->render_tab_content( $tab ); ?>
				</div>

				<?php submit_button( __( 'Instellingen opslaan', 'pdk-theme-options' ) ); ?>
			</form>
			<?php else : ?>
			<div class="pdk-tab-content" style="margin-top:1em;">
				<?php $this->render_tab_content( $tab ); ?>
			</div>
			<?php endif; ?>
		</div>
		<?php
	}

	private function render_notices(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		if ( ! empty( $_GET['saved'] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Instellingen opgeslagen.', 'pdk-theme-options' ) . '</p></div>';
		}
		if ( ! empty( $_GET['error'] ) && is_string( $_GET['error'] ) ) {
			echo '<div class="notice notice-error is-dismissible"><p>' . esc_html( rawurldecode( $_GET['error'] ) ) . '</p></div>';
		}
		if ( ! empty( $_GET['warning'] ) && is_string( $_GET['warning'] ) ) {
			echo '<div class="notice notice-warning is-dismissible"><p>' . esc_html( rawurldecode( $_GET['warning'] ) ) . '</p></div>';
		}
		// phpcs:enable
	}

	/**
	 * De zichtbare tabs als slug => label, voor zowel de tab-navigatie als het
	 * submenu. Module-specifieke tabs zitten er ALLEEN in als de module actief is.
	 */
	private function get_tabs(): array {
		// Altijd zichtbare tabs.
		$tabs = [
			'modules'       => __( 'Modules', 'pdk-theme-options' ),
			'site_settings' => __( 'Site Instellingen', 'pdk-theme-options' ),
			'security'      => __( 'Security', 'pdk-theme-options' ),
			'permissions'   => __( 'Rechten', 'pdk-theme-options' ),
		];

		// Module-tabs: alleen tonen als de module ingeschakeld is.
		$module_tab_labels = [
			'custom_functions' => __( 'PHP Functions', 'pdk-theme-options' ),
			'custom_css'       => __( 'Custom CSS', 'pdk-theme-options' ),
			'custom_js'        => __( 'Custom JS', 'pdk-theme-options' ),
			'custom_fonts'     => __( 'Fonts', 'pdk-theme-options' ),
			'libraries'        => __( 'Libraries', 'pdk-theme-options' ),
			'vacation_mode'    => __( 'Vakantiemodus', 'pdk-theme-options' ),
			'delivery_time'    => __( 'Levertijden', 'pdk-theme-options' ),
			'language_checker' => __( 'Language Cleaner', 'pdk-theme-options' ),
			'imgx'             => __( 'IMGX', 'pdk-theme-options' ),
			'image_sizes'      => __( 'Afbeeldingsmaten', 'pdk-theme-options' ),
			'oxygen_elements'  => __( 'Element Studio', 'pdk-theme-options' ),
			'css_framework'    => __( 'CSS Framework', 'pdk-theme-options' ),
			'seo_health_check' => __( 'SEO Health', 'pdk-theme-options' ),
			'opcache'          => __( 'OPcache-controle', 'pdk-theme-options' ),
			'spam_monitor'     => __( 'Spam-monitor', 'pdk-theme-options' ),
		];

		foreach ( $module_tab_labels as $module => $label ) {
			if ( PDK_Settings::is_module_enabled( $module ) ) {
				$tabs[ $module ] = $label;
			}
		}

		return $tabs;
	}

	/** Rendert de tab-navigatie. */
	private function render_tabs( string $current ): void {
		foreach ( $this->get_tabs() as $slug => $label ) {
			$class = ( $slug === $current ) ? 'nav-tab nav-tab-active' : 'nav-tab';
			$url   = add_query_arg( [ 'page' => self::PAGE_SLUG, 'tab' => $slug ], admin_url( 'admin.php' ) );
			printf(
				'<a href="%s" class="%s">%s</a>',
				esc_url( $url ),
				esc_attr( $class ),
				esc_html( $label )
			);
		}
	}

	private function render_tab_content( string $tab ): void {
		switch ( $tab ) {
			case 'modules':
				$this->render_tab_modules();
				break;
			case 'site_settings':
				$this->render_tab_site_settings();
				break;
			case 'security':
				$this->render_tab_security();
				break;
			case 'permissions':
				$this->render_tab_permissions();
				break;
			case 'custom_functions':
				$this->render_tab_code_editor( 'custom-functions.php', 'php' );
				break;
			case 'custom_css':
				$this->render_tab_code_editor( 'custom-style.css', 'css' );
				break;
			case 'custom_js':
				$this->render_tab_code_editor( 'custom-script.js', 'javascript' );
				break;
			case 'custom_fonts':
				$this->render_tab_fonts();
				break;
			case 'libraries':
				$this->render_tab_libraries();
				break;
			case 'vacation_mode':
				$this->render_tab_vacation();
				break;
			case 'delivery_time':
				if ( class_exists( 'PDK_Delivery_Time' ) ) {
					PDK_Delivery_Time::render_inline();
				}
				break;
			case 'language_checker':
				$this->render_tab_language_checker();
				break;
			case 'imgx':
				if ( class_exists( 'PDK_ImgX' ) ) {
					PDK_ImgX::render_inline();
				}
				break;
			case 'image_sizes':
				$this->render_tab_image_sizes();
				break;
			case 'oxygen_elements':
				$this->render_tab_oxygen_elements();
				break;
			case 'css_framework':
				if ( class_exists( 'PDK_CSS_Framework' ) ) {
					PDK_CSS_Framework::render_inline();
				}
				break;
			case 'seo_health_check':
				if ( class_exists( 'PDK_SEO_Health_Check' ) ) {
					PDK_SEO_Health_Check::render_inline();
				}
				break;
			case 'opcache':
				if ( class_exists( 'PDK_OPcache' ) ) {
					PDK_OPcache::render_inline();
				}
				break;
			case 'spam_monitor':
				if ( class_exists( 'PDK_Spam_Monitor' ) ) {
					PDK_Spam_Monitor::render_inline();
				}
				break;
		}
	}

	// -------------------------------------------------------------------------
	// Tab: Modules
	// -------------------------------------------------------------------------

	private function render_tab_modules(): void {
		$labels       = PDK_Settings::module_labels();
		$descriptions = PDK_Settings::module_descriptions();
		?>
		<p class="description" style="margin:12px 0 16px;">
			<?php esc_html_e( 'Schakel modules in of uit. Ingeschakelde modules krijgen een eigen tabblad voor verdere instellingen.', 'pdk-theme-options' ); ?>
		</p>

		<table class="form-table pdk-modules-table">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Module', 'pdk-theme-options' ); ?></th>
					<th><?php esc_html_e( 'Omschrijving', 'pdk-theme-options' ); ?></th>
					<th><?php esc_html_e( 'Actief', 'pdk-theme-options' ); ?></th>
				</tr>
			</thead>
			<tbody>
			<?php foreach ( $labels as $module => $label ) :
				$always_on   = PDK_Settings::module_always_on( $module );
				$unavailable = PDK_Settings::module_unavailable( $module );
			?>
				<tr<?php echo $unavailable ? ' style="opacity:.6;"' : ''; ?>>
					<td><strong><?php echo esc_html( $label ); ?></strong></td>
					<td>
						<?php echo esc_html( $descriptions[ $module ] ?? '' ); ?>
						<?php if ( $unavailable ) : ?>
							<br><span style="color:#d63638;font-weight:600;"><?php printf( esc_html__( '%s is niet actief — deze module kan niet worden ingeschakeld.', 'pdk-theme-options' ), esc_html( PDK_Settings::module_missing_dependency( $module ) ) ); ?></span>
						<?php endif; ?>
					</td>
					<td>
						<label class="pdk-toggle">
							<input
								type="checkbox"
								name="modules[<?php echo esc_attr( $module ); ?>][enabled]"
								value="1"
								<?php checked( PDK_Settings::is_module_enabled( $module ) ); ?>
								<?php disabled( $always_on || $unavailable ); ?>
							>
							<span class="pdk-toggle-slider"></span>
						</label>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	// -------------------------------------------------------------------------
	// Tab: Site Instellingen (Carbon Fields migratie)
	// -------------------------------------------------------------------------

	private function render_tab_site_settings(): void {
		$s = array_merge(
			PDK_Settings::get_defaults()['site_settings'],
			(array) PDK_Settings::get( 'site_settings' )
		);

		// Sub-tabs: alle secties blijven in hetzelfde formulier staan (één keer
		// opslaan bewaart álles) — JS toont alleen de actieve sectie.
		$sections = [
			'basis'            => __( 'Basis', 'pdk-theme-options' ),
			'klantgegevens'    => __( 'Klantgegevens', 'pdk-theme-options' ),
			'openingstijden'   => __( 'Openingstijden', 'pdk-theme-options' ),
			'afwijkende-dagen' => __( 'Afwijkende dagen', 'pdk-theme-options' ),
			'social'           => __( 'Social Media', 'pdk-theme-options' ),
		];
		?>
		<nav class="nav-tab-wrapper pdk-subtabs" style="margin:12px 0 0;">
			<?php foreach ( $sections as $slug => $label ) : ?>
				<a href="#<?php echo esc_attr( $slug ); ?>" class="nav-tab" data-subtab="<?php echo esc_attr( $slug ); ?>"><?php echo esc_html( $label ); ?></a>
			<?php endforeach; ?>
		</nav>

		<div class="pdk-subtab" id="basis">
		<table class="form-table">
			<tr>
				<th><?php esc_html_e( 'Favicon', 'pdk-theme-options' ); ?></th>
				<td>
					<?php $this->render_media_field(
						'favicon_url',
						$s['favicon_url'],
						__( 'Kies een .ico, .png of .svg uit de mediabibliotheek, of vul een externe URL in.', 'pdk-theme-options' )
					); ?>
				</td>
			</tr>
			<tr>
				<th><?php esc_html_e( 'Pagina-editor uitschakelen', 'pdk-theme-options' ); ?></th>
				<td>
					<label>
						<input type="checkbox" name="site_settings[disable_page_editor]" value="1" <?php checked( $s['disable_page_editor'] ); ?>>
						<?php esc_html_e( 'Gutenberg uitschakelen voor paginatype "Pagina"', 'pdk-theme-options' ); ?>
					</label>
				</td>
			</tr>
		</table>

		</div><!-- /basis -->

		<div class="pdk-subtab" id="klantgegevens">
		<table class="form-table">
			<tr>
				<th><?php esc_html_e( 'Logo', 'pdk-theme-options' ); ?></th>
				<td>
					<?php $this->render_media_field(
						'client_logo',
						$s['client_logo'],
						__( 'Opvraagbaar in thema via pdk_client_logo_url()', 'pdk-theme-options' )
					); ?>
				</td>
			</tr>
			<tr>
				<th><?php esc_html_e( 'Bedrijfsnaam', 'pdk-theme-options' ); ?></th>
				<td><input type="text" name="site_settings[company_name]" value="<?php echo esc_attr( $s['company_name'] ); ?>" class="regular-text"></td>
			</tr>
			<tr>
				<th><?php esc_html_e( 'Straat', 'pdk-theme-options' ); ?></th>
				<td>
					<input type="text" name="site_settings[company_street]" value="<?php echo esc_attr( $s['company_street'] ?? '' ); ?>" class="regular-text" style="width:60%;">
					<input type="text" name="site_settings[company_number]" value="<?php echo esc_attr( $s['company_number'] ?? '' ); ?>" placeholder="<?php esc_attr_e( 'Nr', 'pdk-theme-options' ); ?>" style="width:20%;margin-left:4px;">
				</td>
			</tr>
			<tr>
				<th><?php esc_html_e( 'Postcode', 'pdk-theme-options' ); ?></th>
				<td>
					<input type="text" name="site_settings[company_zipcode]" value="<?php echo esc_attr( $s['company_zipcode'] ?? '' ); ?>" style="width:30%;margin-right:8px;" placeholder="1234 AB">
					<input type="text" name="site_settings[company_city]" value="<?php echo esc_attr( $s['company_city'] ?? '' ); ?>" placeholder="<?php esc_attr_e( 'Plaatsnaam', 'pdk-theme-options' ); ?>" style="width:50%;">
				</td>
			</tr>
			<tr>
				<th><?php esc_html_e( 'Telefoonnummer', 'pdk-theme-options' ); ?></th>
				<td><input type="text" name="site_settings[company_phone]" value="<?php echo esc_attr( $s['company_phone'] ?? '' ); ?>" class="regular-text"></td>
			</tr>
			<tr>
				<th><?php esc_html_e( 'E-mailadres', 'pdk-theme-options' ); ?></th>
				<td><input type="email" name="site_settings[company_email]" value="<?php echo esc_attr( $s['company_email'] ?? '' ); ?>" class="regular-text"></td>
			</tr>
		</table>

		<p class="description">
			<?php esc_html_e( 'Opvragen in je thema: pdk_site_setting("company_name"), pdk_company_address() voor het volledige adres.', 'pdk-theme-options' ); ?>
		</p>

		</div><!-- /klantgegevens -->

		<div class="pdk-subtab" id="openingstijden">
		<p class="description" style="margin-bottom:12px;">
			<?php esc_html_e( 'Toon ze met de shortcode [openingstijden] of in een template met do_action( \'pdk_openingstijden\' ). Vink "Gesloten" aan voor een dag zonder openingstijden.', 'pdk-theme-options' ); ?>
		</p>
		<?php $hours = class_exists( 'PDK_Site_Settings' ) ? PDK_Site_Settings::opening_hours() : []; ?>
		<table class="widefat" style="max-width:600px;margin-bottom:20px;">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Dag', 'pdk-theme-options' ); ?></th>
					<th><?php esc_html_e( 'Van', 'pdk-theme-options' ); ?></th>
					<th><?php esc_html_e( 'Tot', 'pdk-theme-options' ); ?></th>
					<th><?php esc_html_e( 'Gesloten', 'pdk-theme-options' ); ?></th>
				</tr>
			</thead>
			<tbody>
			<?php foreach ( pdk_day_labels() as $index => $label ) :
				$day = $hours[ $index ] ?? [ 'closed' => false, 'open' => '', 'close' => '' ];
			?>
				<tr>
					<td><?php echo esc_html( $label ); ?></td>
					<td><input type="time" name="site_settings[opening_hours][<?php echo esc_attr( $index ); ?>][open]" value="<?php echo esc_attr( $day['open'] ); ?>"></td>
					<td><input type="time" name="site_settings[opening_hours][<?php echo esc_attr( $index ); ?>][close]" value="<?php echo esc_attr( $day['close'] ); ?>"></td>
					<td><input type="checkbox" name="site_settings[opening_hours][<?php echo esc_attr( $index ); ?>][closed]" value="1" <?php checked( ! empty( $day['closed'] ) ); ?>></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>

		</div><!-- /openingstijden -->

		<div class="pdk-subtab" id="afwijkende-dagen">
		<p class="description" style="margin-bottom:12px;">
			<?php esc_html_e( 'Periodes die afwijken van de vaste weekindeling: kerst, oud en nieuw, een zomerperiode of een bedrijfsvakantie. Eén keer invullen — de openingstijden, de levertijden en de vakantiemodus gebruiken allemaal deze lijst.', 'pdk-theme-options' ); ?>
		</p>
		<p class="description" style="margin-bottom:12px;">
			<strong><?php esc_html_e( 'Openingstijden leeg laten', 'pdk-theme-options' ); ?></strong>
			<?php esc_html_e( '= die dagen volledig gesloten, en er wordt niet verzonden. Vul je wél tijden in, dan gelden die afwijkende tijden en gaat het verzenden gewoon door. "Tot"-datum is alleen nodig bij een periode van meerdere dagen.', 'pdk-theme-options' ); ?>
		</p>
		<?php
		$periods   = class_exists( 'PDK_Site_Settings' ) ? PDK_Site_Settings::periods() : [];
		$periods[] = [ 'from' => '', 'to' => '', 'label' => '', 'open' => '', 'close' => '', 'close_shop' => false ]; // altijd één lege invoerrij
		?>
		<table class="widefat" style="max-width:1000px;margin-bottom:10px;">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Van datum', 'pdk-theme-options' ); ?></th>
					<th><?php esc_html_e( 'Tot datum', 'pdk-theme-options' ); ?></th>
					<th><?php esc_html_e( 'Omschrijving', 'pdk-theme-options' ); ?></th>
					<th><?php esc_html_e( 'Open van', 'pdk-theme-options' ); ?></th>
					<th><?php esc_html_e( 'Tot', 'pdk-theme-options' ); ?></th>
					<th><?php esc_html_e( 'Webshop sluiten', 'pdk-theme-options' ); ?></th>
					<th><?php esc_html_e( 'Verwijderen', 'pdk-theme-options' ); ?></th>
				</tr>
			</thead>
			<tbody id="pdk-periods">
			<?php foreach ( $periods as $i => $row ) : ?>
				<tr>
					<td><input type="date" name="site_settings[periods][<?php echo esc_attr( $i ); ?>][from]" value="<?php echo esc_attr( $row['from'] ); ?>"></td>
					<td><input type="date" name="site_settings[periods][<?php echo esc_attr( $i ); ?>][to]" value="<?php echo esc_attr( $row['to'] ); ?>"></td>
					<td><input type="text" class="regular-text" name="site_settings[periods][<?php echo esc_attr( $i ); ?>][label]" value="<?php echo esc_attr( $row['label'] ); ?>" placeholder="<?php esc_attr_e( 'bv. Kerst', 'pdk-theme-options' ); ?>"></td>
					<td><input type="time" name="site_settings[periods][<?php echo esc_attr( $i ); ?>][open]" value="<?php echo esc_attr( $row['open'] ); ?>"></td>
					<td><input type="time" name="site_settings[periods][<?php echo esc_attr( $i ); ?>][close]" value="<?php echo esc_attr( $row['close'] ); ?>"></td>
					<td><input type="checkbox" name="site_settings[periods][<?php echo esc_attr( $i ); ?>][close_shop]" value="1" <?php checked( ! empty( $row['close_shop'] ) ); ?>></td>
					<td>
						<?php if ( ! empty( $row['from'] ) ) : ?>
							<input type="checkbox" name="site_settings[periods][<?php echo esc_attr( $i ); ?>][delete]" value="1">
						<?php endif; ?>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<p>
			<button type="button" class="button" id="pdk-periods-add-row">+ <?php esc_html_e( 'Rij toevoegen', 'pdk-theme-options' ); ?></button>
		</p>
		<p class="description">
			<?php esc_html_e( '"Webshop sluiten" schakelt de vakantiemodus in tijdens die periode — bestellen wordt dan geblokkeerd. Laat dit uit voor een gewone sluitingsdag zoals kerst, waarop de webshop gewoon bestellingen mag aannemen en alleen de levertijd opschuift. De module Vakantiemodus moet daarvoor wel aan staan.', 'pdk-theme-options' ); ?>
		</p>
		<script>
		( function () {
			var counter = <?php echo (int) count( $periods ); ?>;
			var tbody   = document.getElementById( 'pdk-periods' );

			document.getElementById( 'pdk-periods-add-row' ).addEventListener( 'click', function () {
				var rows = tbody.querySelectorAll( 'tr' );
				var row  = rows[ rows.length - 1 ].cloneNode( true );

				row.querySelectorAll( 'input' ).forEach( function ( input ) {
					input.name = input.name.replace( /\[\d+\]/, '[' + counter + ']' );
					if ( input.type === 'checkbox' ) {
						input.checked = false;
					} else {
						input.value = '';
					}
				} );

				tbody.appendChild( row );
				counter++;
			} );
		} )();
		</script>

		</div><!-- /afwijkende-dagen -->

		<div class="pdk-subtab" id="social">
		<table class="form-table">
			<?php
			$socials = [
				'social_facebook'  => 'Facebook',
				'social_instagram' => 'Instagram',
				'social_linkedin'  => 'LinkedIn',
				'social_twitter'   => 'X / Twitter',
				'social_youtube'   => 'YouTube',
				'social_tiktok'    => 'TikTok',
			];
			foreach ( $socials as $key => $label ) :
			?>
			<tr>
				<th><?php echo esc_html( $label ); ?></th>
				<td><input type="url" name="site_settings[<?php echo esc_attr( $key ); ?>]" value="<?php echo esc_url( $s[ $key ] ); ?>" class="regular-text" placeholder="https://"></td>
			</tr>
			<?php endforeach; ?>
		</table>
		</div><!-- /social -->
		<?php
	}

	/**
	 * URL-veld met mediabibliotheek-kiezer. De waarde blijft een URL, zodat
	 * pdk_client_logo_url() en de favicon-output ongewijzigd blijven werken.
	 */
	private function render_media_field( string $key, string $value, string $description ): void {
		?>
		<div class="pdk-media-field">
			<img src="<?php echo esc_url( $value ); ?>" class="pdk-media-preview" alt="" <?php echo $value ? '' : 'style="display:none;"'; ?>>
			<p>
				<input type="url" name="site_settings[<?php echo esc_attr( $key ); ?>]" value="<?php echo esc_url( $value ); ?>" class="regular-text">
				<button type="button" class="button pdk-media-pick"><?php esc_html_e( 'Kies uit mediabibliotheek', 'pdk-theme-options' ); ?></button>
				<button type="button" class="button-link pdk-media-clear"><?php esc_html_e( 'Verwijderen', 'pdk-theme-options' ); ?></button>
			</p>
			<p class="description"><?php echo esc_html( $description ); ?></p>
		</div>
		<?php
	}

	// -------------------------------------------------------------------------
	// Tab: Code Editor (PHP / CSS / JS)
	// -------------------------------------------------------------------------

	private function render_tab_code_editor( string $filename, string $lang ): void {
		if ( ! pdk_current_user_can_edit_code() ) {
			echo '<div class="notice notice-error" style="margin:16px 0;"><p>';
			esc_html_e( 'Je hebt geen rechten om dit bestand te bewerken. Vraag een bevoegde gebruiker om je toe te voegen via de Rechten-tab.', 'pdk-theme-options' );
			echo '</p></div>';
			// Verberg de submit-knop via JS-class op het form.
			echo '<style>.pdk-settings-form #submit{display:none}</style>';
			return;
		}

		$path     = PDK_STORAGE_DIR . $filename;
		$content  = file_exists( $path ) ? file_get_contents( $path ) : ''; // phpcs:ignore
		$baseline = file_exists( $path . '.bak' ) ? file_get_contents( $path . '.bak' ) : null; // phpcs:ignore
		$tampered = pdk_file_is_tampered( $filename );

		// Vanuit de integriteitsmelding komt men binnen met ?diff=1 — dan opent
		// de vergelijking meteen, zodat je ziet wat er is bijgeschreven.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$open_diff = $tampered || ! empty( $_GET['diff'] );
		?>
		<?php if ( $tampered ) : ?>
			<div class="notice notice-error inline" style="margin:0 0 12px;">
				<p><?php esc_html_e( 'Dit bestand is buiten de editor om gewijzigd en wordt niet geladen. Vergelijk hieronder met de laatst opgeslagen versie.', 'pdk-theme-options' ); ?></p>
			</div>
		<?php endif; ?>
		<p class="description">
			<?php
			printf(
				esc_html__( 'Bestand: %s — wordt niet overschreven bij plugin-updates.', 'pdk-theme-options' ),
				'<code>' . esc_html( $path ) . '</code>'
			);
			?>
			<?php if ( null !== $baseline ) : ?>
				<button
					type="button"
					class="button button-small"
					data-pdk-diff-toggle
					data-label-on="<?php esc_attr_e( 'Vergelijk met laatst opgeslagen versie', 'pdk-theme-options' ); ?>"
					data-label-off="<?php esc_attr_e( 'Terug naar de editor', 'pdk-theme-options' ); ?>"
					hidden
				><?php echo esc_html( $open_diff ? __( 'Terug naar de editor', 'pdk-theme-options' ) : __( 'Vergelijk met laatst opgeslagen versie', 'pdk-theme-options' ) ); ?></button>
			<?php endif; ?>
		</p>
		<div class="pdk-editor" data-diff="<?php echo $open_diff && null !== $baseline ? '1' : '0'; ?>">
			<textarea
				name="file_content"
				id="pdk-code-editor"
				class="pdk-code-editor"
				data-lang="<?php echo esc_attr( $lang ); ?>"
				rows="30"
				spellcheck="false"
			><?php echo esc_textarea( $content ); ?></textarea>
			<?php if ( null !== $baseline ) : ?>
				<textarea class="pdk-code-baseline" hidden readonly><?php echo esc_textarea( $baseline ); ?></textarea>
			<?php endif; ?>
		</div>
		<?php
	}

	// -------------------------------------------------------------------------
	// Tab: Fonts
	// -------------------------------------------------------------------------

	private function render_tab_fonts(): void {
		$display  = PDK_Settings::get_with_default( 'custom_fonts', 'display' ) ?: 'swap';
		$fonts    = class_exists( 'PDK_Custom_Fonts' ) ? PDK_Custom_Fonts::scan_fonts() : [];
		$font_dir = class_exists( 'PDK_Custom_Fonts' ) ? PDK_Custom_Fonts::font_dir() : WP_CONTENT_DIR . '/uploads/fonts/';
		$ap_url   = esc_url( admin_url( 'admin-post.php' ) );
		?>

		<!-- Sectie 1: Instellingen -->
		<h2><?php esc_html_e( 'Instellingen', 'pdk-theme-options' ); ?></h2>
		<?php $css_output = PDK_Settings::get_with_default( 'custom_fonts', 'css_output' ) ?: 'inline'; ?>
		<form method="post" action="<?php echo $ap_url; // phpcs:ignore ?>">
			<?php wp_nonce_field( 'pdk_save_fonts_display' ); ?>
			<input type="hidden" name="action" value="pdk_save_fonts_display">
			<table class="form-table" style="margin-bottom:0;">
				<tr>
					<th style="width:220px;"><?php esc_html_e( 'Font-display', 'pdk-theme-options' ); ?></th>
					<td>
						<select name="custom_fonts[display]">
							<?php foreach ( [ 'auto', 'block', 'swap', 'fallback', 'optional' ] as $d ) : ?>
								<option value="<?php echo esc_attr( $d ); ?>" <?php selected( $display, $d ); ?>><?php echo esc_html( $d ); ?></option>
							<?php endforeach; ?>
						</select>
						<p class="description"><?php esc_html_e( 'Aanbevolen: swap (geen onzichtbare tekst tijdens laden).', 'pdk-theme-options' ); ?></p>
					</td>
				</tr>
				<tr>
					<th><?php esc_html_e( 'CSS-uitvoer', 'pdk-theme-options' ); ?></th>
					<td>
						<select name="custom_fonts[css_output]">
							<option value="inline" <?php selected( $css_output, 'inline' ); ?>><?php esc_html_e( 'Inline (in &lt;head&gt;)', 'pdk-theme-options' ); ?></option>
							<option value="file"   <?php selected( $css_output, 'file' ); ?>><?php esc_html_e( 'Extern bestand (gecached)', 'pdk-theme-options' ); ?></option>
						</select>
						<p class="description"><?php esc_html_e( 'Extern bestand is sneller door browser-caching. Vereist schrijfrechten op uploads/fonts/.', 'pdk-theme-options' ); ?></p>
					</td>
				</tr>
			</table>
			<?php submit_button( __( 'Opslaan', 'pdk-theme-options' ), 'secondary', 'submit', false ); ?>
		</form>

		<hr style="margin:1.5em 0;">

		<!-- Sectie 2: Geïnstalleerde fonts -->
		<h2><?php esc_html_e( 'Geïnstalleerde fonts', 'pdk-theme-options' ); ?></h2>

		<?php if ( empty( $fonts ) ) : ?>
			<p class="description">
				<?php printf(
					esc_html__( 'Geen fonts gevonden in %s', 'pdk-theme-options' ),
					'<code>' . esc_html( $font_dir ) . '</code>'
				); ?>
			</p>
		<?php else : ?>
			<?php foreach ( $fonts as $family => $variants ) : ?>
			<div style="margin-bottom:1.5em;padding:16px;background:#fff;border:1px solid #dcdcde;border-radius:4px;">
				<h3 style="margin:0 0 4px;">
					<span style="font-family:'<?php echo esc_attr( $family ); ?>',sans-serif;font-size:1.6em;">
						<?php echo esc_html( $family ); ?>
					</span>
					<span style="color:#888;font-size:.8em;font-weight:normal;margin-left:8px;">
						(<?php echo count( $variants ); ?> <?php echo count( $variants ) === 1 ? esc_html__( 'variant', 'pdk-theme-options' ) : esc_html__( 'varianten', 'pdk-theme-options' ); ?>)
					</span>
				</h3>
				<p style="font-family:'<?php echo esc_attr( $family ); ?>',sans-serif;color:#555;margin:4px 0 12px;font-size:.95em;">
					<?php esc_html_e( 'The quick brown fox jumps over the lazy dog — 0123456789', 'pdk-theme-options' ); ?>
				</p>
				<table class="widefat" style="margin:0;">
					<thead><tr>
						<th><?php esc_html_e( 'Gewicht', 'pdk-theme-options' ); ?></th>
						<th><?php esc_html_e( 'Naam', 'pdk-theme-options' ); ?></th>
						<th><?php esc_html_e( 'Bestandsnaam', 'pdk-theme-options' ); ?></th>
						<th><?php esc_html_e( 'Formaat', 'pdk-theme-options' ); ?></th>
						<th><?php esc_html_e( 'Grootte', 'pdk-theme-options' ); ?></th>
						<th></th>
					</tr></thead>
					<tbody>
					<?php foreach ( $variants as $v ) :
						$weight_label = class_exists( 'PDK_Custom_Fonts' ) ? PDK_Custom_Fonts::weight_label( $v['weight'], $v['style'] ) : $v['weight'];
					?>
						<tr>
							<td><?php echo esc_html( $v['weight'] ); ?></td>
							<td><?php echo esc_html( $weight_label ); ?></td>
							<td><code style="font-size:.85em;"><?php echo esc_html( $v['file'] ); ?></code></td>
							<td><?php echo esc_html( strtoupper( pathinfo( $v['file'], PATHINFO_EXTENSION ) ) ); ?></td>
							<td style="white-space:nowrap;"><?php echo esc_html( size_format( $v['size'] ) ); ?></td>
							<td>
								<form method="post" action="<?php echo $ap_url; // phpcs:ignore ?>" style="margin:0;">
									<?php wp_nonce_field( 'pdk_font_delete' ); ?>
									<input type="hidden" name="action"         value="pdk_font_delete">
									<input type="hidden" name="pdk_font_file"  value="<?php echo esc_attr( $v['file'] ); ?>">
									<button type="submit" class="button button-small" style="color:#d63638;border-color:#d63638;"
										onclick="return confirm('<?php esc_attr_e( 'Weet je zeker dat je dit font wilt verwijderen?', 'pdk-theme-options' ); ?>')">
										<?php esc_html_e( 'Verwijderen', 'pdk-theme-options' ); ?>
									</button>
								</form>
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			</div>
			<?php endforeach; ?>
		<?php endif; ?>

		<hr style="margin:1.5em 0;">

		<!-- Sectie 3: Font uploaden -->
		<h2><?php esc_html_e( 'Font uploaden', 'pdk-theme-options' ); ?></h2>
		<p class="description" style="margin-bottom:12px;">
			<?php printf(
				esc_html__( 'Ondersteunde formaten: %s. Bestandsnaamconventie: %s', 'pdk-theme-options' ),
				'<code>woff2, woff, ttf, otf</code>',
				'<code>FamilyName-Bold.woff2</code>'
			); ?>
		</p>
		<form method="post" action="<?php echo $ap_url; // phpcs:ignore ?>" enctype="multipart/form-data">
			<?php wp_nonce_field( 'pdk_font_upload' ); ?>
			<input type="hidden" name="action" value="pdk_font_upload">
			<p>
				<input type="file" name="pdk_font" accept=".woff2,.woff,.ttf,.otf" required style="margin-right:8px;">
				<?php submit_button( __( 'Uploaden', 'pdk-theme-options' ), 'secondary', 'submit', false ); ?>
			</p>
		</form>
		<p class="description">
			<?php printf(
				esc_html__( 'Bestanden worden opgeslagen in: %s', 'pdk-theme-options' ),
				'<code>' . esc_html( $font_dir ) . '</code>'
			); ?>
		</p>
		<?php
	}

	// -------------------------------------------------------------------------
	// Tab: Vakantiemodus
	// -------------------------------------------------------------------------

	private function render_tab_vacation(): void {
		$s = array_merge(
			PDK_Settings::get_defaults()['vacation_mode'],
			(array) PDK_Settings::get( 'vacation_mode' )
		);
		?>
		<table class="form-table">
			<tr>
				<th><?php esc_html_e( 'Melding', 'pdk-theme-options' ); ?></th>
				<td>
					<textarea name="vacation_mode[message]" rows="4" class="large-text"><?php echo esc_textarea( $s['message'] ); ?></textarea>
					<p class="description"><?php esc_html_e( 'HTML is toegestaan.', 'pdk-theme-options' ); ?></p>
				</td>
			</tr>
			<tr>
				<th><?php esc_html_e( 'Winkelwagen blokkeren', 'pdk-theme-options' ); ?></th>
				<td><label><input type="checkbox" name="vacation_mode[disable_add_to_cart]" value="1" <?php checked( $s['disable_add_to_cart'] ); ?>> <?php esc_html_e( '"In winkelwagen"-knoppen uitschakelen', 'pdk-theme-options' ); ?></label></td>
			</tr>
			<tr>
				<th><?php esc_html_e( 'Checkout blokkeren', 'pdk-theme-options' ); ?></th>
				<td><label><input type="checkbox" name="vacation_mode[disable_checkout]" value="1" <?php checked( $s['disable_checkout'] ); ?>> <?php esc_html_e( 'Afrekenproces uitschakelen (redirect naar winkel)', 'pdk-theme-options' ); ?></label></td>
			</tr>
			<tr>
				<th><?php esc_html_e( 'Periode', 'pdk-theme-options' ); ?></th>
				<td>
					<?php
					$periods_url = esc_url( add_query_arg(
						[ 'page' => self::PAGE_SLUG, 'tab' => 'site_settings' ],
						admin_url( 'admin.php' )
					) ) . '#afwijkende-dagen';

					$closures = class_exists( 'PDK_Site_Settings' )
						? array_filter( PDK_Site_Settings::periods(), static fn( array $p ): bool => $p['close_shop'] )
						: [];

					if ( $closures ) :
						?>
						<ul style="margin:0 0 8px;">
						<?php foreach ( $closures as $p ) : ?>
							<li>
								<strong><?php echo esc_html( $p['label'] ?: __( '(zonder omschrijving)', 'pdk-theme-options' ) ); ?></strong>
								— <?php echo esc_html( $p['from'] === $p['to'] ? $p['from'] : $p['from'] . ' t/m ' . $p['to'] ); ?>
							</li>
						<?php endforeach; ?>
						</ul>
						<p class="description">
							<?php
							printf(
								/* translators: %s: link naar Site Instellingen → Afwijkende dagen */
								esc_html__( 'De webshop sluit automatisch tijdens deze periodes. Beheren bij %s.', 'pdk-theme-options' ),
								'<a href="' . $periods_url . '">' . esc_html__( 'Site Instellingen → Afwijkende dagen', 'pdk-theme-options' ) . '</a>'
							);
							?>
						</p>
					<?php else : ?>
						<p class="description" style="color:#d63638;font-weight:600;">
							<?php esc_html_e( 'Er is geen periode met "Webshop sluiten" ingesteld — de webshop is daarom nú dicht zolang deze module aan staat.', 'pdk-theme-options' ); ?>
						</p>
						<p class="description">
							<?php
							printf(
								/* translators: %s: link naar Site Instellingen → Afwijkende dagen */
								esc_html__( 'Wil je vooruit plannen in plaats van direct sluiten? Voeg een periode toe bij %s en vink daar "Webshop sluiten" aan.', 'pdk-theme-options' ),
								'<a href="' . $periods_url . '">' . esc_html__( 'Site Instellingen → Afwijkende dagen', 'pdk-theme-options' ) . '</a>'
							);
							?>
						</p>
					<?php endif; ?>
				</td>
			</tr>
		</table>
		<?php
	}

	// -------------------------------------------------------------------------
	// Tab: Taalcontrole (inline — geen aparte Tools-pagina meer)
	// -------------------------------------------------------------------------

	private function render_tab_language_checker(): void {
		// Delegeer aan de Language Checker module als die geladen is.
		if ( class_exists( 'PDK_Language_Checker' ) ) {
			PDK_Language_Checker::render_inline();
		}
	}

	// -------------------------------------------------------------------------
	// Tab: Rechten
	// -------------------------------------------------------------------------

	// -------------------------------------------------------------------------
	// Libraries-tab: losse JS/CSS-bestanden (Glide.js, Swiper, Splide, …)
	// -------------------------------------------------------------------------

	/**
	 * Uploaden en aan/uit zetten van JS- en CSS-bestanden.
	 *
	 * Een JS-bestand uploaden is code op de site zetten, dus dat vraagt dezelfde
	 * rechten als de code-editor — niet alleen manage_options.
	 */
	private function render_tab_libraries(): void {
		$mag_uploaden = current_user_can( PDK_CAP_EDIT_CODE );
		$bestanden    = PDK_Libraries::scan();
		$ap_url       = esc_url( admin_url( 'admin-post.php' ) );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$bewerken = basename( (string) wp_unslash( $_GET['edit'] ?? '' ) );

		if ( '' !== $bewerken && in_array( $bewerken, $bestanden, true ) ) {
			$this->render_library_editor( $bewerken );
			return;
		}
		?>
		<p>
			<?php esc_html_e( 'Upload hier kant-en-klare JS- en CSS-bestanden — bijvoorbeeld Glide.js, Swiper of Splide. Meerdere bestanden tegelijk mag. Elk ingeschakeld bestand laadt op alle frontend-pagina\'s: CSS in de head, JS in de footer. Hoort er een .map bij, upload die dan mee: die wordt nooit ingeladen, maar voorkomt een 404 in de browserconsole.', 'pdk-theme-options' ); ?>
		</p>
		<p class="description">
			<?php
			printf(
				/* translators: %s: map waarin de bestanden staan */
				esc_html__( 'De bestanden staan in %s, dus buiten de pluginmap: een plugin-update raakt ze niet. Laadvolgorde is alfabetisch — zet er een cijfer voor (10-swiper.min.js, 20-slider-init.js) als de volgorde uitmaakt.', 'pdk-theme-options' ),
				'<code>' . esc_html( PDK_Libraries::dir() ) . '</code>'
			);
			?>
		</p>

		<?php if ( ! $mag_uploaden ) : ?>
			<div class="notice notice-warning inline" style="margin:16px 0;">
				<p><?php esc_html_e( 'Je mag deze bestanden niet wijzigen. Uploaden en verwijderen vraagt code-editor rechten — zie de Rechten-tab.', 'pdk-theme-options' ); ?></p>
			</div>
		<?php else : ?>
			<form method="post" action="<?php echo $ap_url; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>" enctype="multipart/form-data" style="margin:16px 0;">
				<?php wp_nonce_field( 'pdk_library_upload' ); ?>
				<input type="hidden" name="action" value="pdk_library_upload">
				<input type="file" name="pdk_library[]" accept=".js,.css,.map" multiple required>
				<?php submit_button( __( 'Uploaden', 'pdk-theme-options' ), 'secondary', 'submit', false ); ?>
			</form>
		<?php endif; ?>

		<?php if ( ! $bestanden ) : ?>
			<p><em><?php esc_html_e( 'Nog geen bestanden geüpload.', 'pdk-theme-options' ); ?></em></p>
			<?php return; ?>
		<?php endif; ?>

		<form method="post" action="<?php echo $ap_url; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>">
			<?php wp_nonce_field( self::NONCE_ACTION ); ?>
			<input type="hidden" name="action"  value="pdk_save_settings">
			<input type="hidden" name="pdk_tab" value="libraries">

			<table class="widefat striped" style="max-width:800px;">
				<thead>
					<tr>
						<th style="width:80px;"><?php esc_html_e( 'Laden', 'pdk-theme-options' ); ?></th>
						<th><?php esc_html_e( 'Bestand', 'pdk-theme-options' ); ?></th>
						<th style="width:90px;"><?php esc_html_e( 'Grootte', 'pdk-theme-options' ); ?></th>
						<th style="width:110px;"><?php esc_html_e( 'Actie', 'pdk-theme-options' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $bestanden as $bestand ) : ?>
						<tr>
							<td>
								<?php if ( PDK_Libraries::is_enqueueable( $bestand ) ) : ?>
									<input
										type="checkbox"
										name="libraries_enabled[]"
										value="<?php echo esc_attr( $bestand ); ?>"
										<?php checked( PDK_Libraries::is_enabled( $bestand ) ); ?>
										<?php disabled( ! $mag_uploaden ); ?>
									>
								<?php else : ?>
									<span style="color:#888;" title="<?php esc_attr_e( 'Een sourcemap wordt nooit ingeladen; hij staat er alleen voor de browserconsole.', 'pdk-theme-options' ); ?>">—</span>
								<?php endif; ?>
							</td>
							<td>
								<code><?php echo esc_html( $bestand ); ?></code>
								<?php if ( pdk_file_is_tampered( PDK_Libraries::rel_path( $bestand ) ) ) : ?>
									<span style="color:#b32d2e;font-weight:600;margin-left:8px;"><?php esc_html_e( 'gewijzigd buiten de editor — wordt niet geladen', 'pdk-theme-options' ); ?></span>
								<?php endif; ?>
								<a href="<?php echo esc_url( PDK_Libraries::url() . $bestand ); ?>" target="_blank" rel="noopener" style="margin-left:8px;"><?php esc_html_e( 'bekijk', 'pdk-theme-options' ); ?></a>
							</td>
							<td><?php echo esc_html( size_format( (int) filesize( PDK_Libraries::dir() . $bestand ) ) ); ?></td>
							<td>
								<?php if ( $mag_uploaden ) : ?>
									<a href="<?php echo esc_url( add_query_arg(
										[ 'page' => self::PAGE_SLUG, 'tab' => 'libraries', 'edit' => $bestand ],
										admin_url( 'admin.php' )
									) ); ?>"><?php esc_html_e( 'Bewerken', 'pdk-theme-options' ); ?></a>
									|
									<button
										type="submit"
										class="button-link delete"
										style="color:#b32d2e;"
										name="pdk_delete_file"
										value="<?php echo esc_attr( $bestand ); ?>"
										onclick="return confirm('<?php echo esc_js( __( 'Dit bestand definitief verwijderen?', 'pdk-theme-options' ) ); ?>');"
									><?php esc_html_e( 'Verwijderen', 'pdk-theme-options' ); ?></button>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>

			<?php if ( $mag_uploaden ) : ?>
				<?php submit_button( __( 'Opslaan', 'pdk-theme-options' ) ); ?>
			<?php endif; ?>
		</form>
		<?php
	}

	/**
	 * Eén library-bestand bewerken, met dezelfde beveiliging als de code-tabs:
	 * vingerafdruk bij opslaan, .bak van de vorige versie, en niet uitserveren
	 * zodra het bestand buiten de editor om verandert.
	 */
	private function render_library_editor( string $bestand ): void {
		$terug = add_query_arg(
			[ 'page' => self::PAGE_SLUG, 'tab' => 'libraries' ],
			admin_url( 'admin.php' )
		);

		$lang = 'css' === strtolower( pathinfo( $bestand, PATHINFO_EXTENSION ) ) ? 'css' : 'javascript';
		?>
		<p>
			<a href="<?php echo esc_url( $terug ); ?>">&larr; <?php esc_html_e( 'Terug naar de lijst', 'pdk-theme-options' ); ?></a>
		</p>
		<h2 style="margin-top:0;"><code><?php echo esc_html( $bestand ); ?></code></h2>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="pdk-settings-form">
			<?php wp_nonce_field( self::NONCE_ACTION ); ?>
			<input type="hidden" name="action"  value="pdk_save_settings">
			<input type="hidden" name="pdk_tab" value="libraries">
			<input type="hidden" name="pdk_edit_file" value="<?php echo esc_attr( $bestand ); ?>">

			<?php $this->render_tab_code_editor( PDK_Libraries::rel_path( $bestand ), $lang ); ?>

			<?php submit_button( __( 'Bestand opslaan', 'pdk-theme-options' ) ); ?>
		</form>
		<?php
	}

	private function save_libraries(): void {
		if ( ! current_user_can( PDK_CAP_EDIT_CODE ) ) {
			wp_die( esc_html__( 'Geen toegang.', 'pdk-theme-options' ), 403 );
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing
		$bewerkt = basename( (string) wp_unslash( $_POST['pdk_edit_file'] ?? '' ) );

		if ( '' !== $bewerkt ) {
			$this->save_library_file( $bewerkt, (string) wp_unslash( $_POST['file_content'] ?? '' ) );
			return;
		}
		// phpcs:enable

		// phpcs:disable WordPress.Security.NonceVerification.Missing
		// De verwijderknop zit in hetzelfde formulier — die heeft voorrang.
		$te_verwijderen = sanitize_text_field( wp_unslash( $_POST['pdk_delete_file'] ?? '' ) );

		if ( '' !== $te_verwijderen ) {
			$this->delete_library_file( $te_verwijderen );
			return;
		}

		$aangevinkt = array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['libraries_enabled'] ?? [] ) );
		// phpcs:enable

		// Opgeslagen wordt wat NIET laadt, zodat een nieuwe upload meteen werkt.
		// Sourcemaps hebben geen vinkje en horen dus ook niet in die lijst.
		$laadbaar = array_filter( PDK_Libraries::scan(), [ 'PDK_Libraries', 'is_enqueueable' ] );
		$uit      = array_values( array_diff( $laadbaar, $aangevinkt ) );

		// Niet via PDK_Settings::update(): array_replace_recursive() voegt lijsten
		// per index samen, waardoor een weer ingeschakeld bestand uit zou blijven.
		$options                           = (array) get_option( PDK_Settings::OPTION_KEY, [] );
		$options['libraries']['disabled']  = $uit;
		update_option( PDK_Settings::OPTION_KEY, $options );
	}

	/** Schrijft de editor-inhoud weg en gaat terug naar dat bestand. */
	private function save_library_file( string $bestand, string $content ): void {
		$redirect = add_query_arg(
			[ 'page' => self::PAGE_SLUG, 'tab' => 'libraries', 'edit' => $bestand ],
			admin_url( 'admin.php' )
		);

		if ( ! in_array( $bestand, PDK_Libraries::scan(), true ) ) {
			$this->redirect_with_error( __( 'Onbekend bestand.', 'pdk-theme-options' ), $redirect );
		}

		$result = pdk_write_storage_file( PDK_Libraries::rel_path( $bestand ), $content );

		if ( is_wp_error( $result ) ) {
			$this->redirect_with_error( $result->get_error_message(), $redirect );
		}

		wp_safe_redirect( add_query_arg( 'saved', '1', $redirect ) );
		exit;
	}

	public function handle_library_upload(): void {
		if ( ! current_user_can( PDK_CAP_EDIT_CODE ) ) {
			wp_die( esc_html__( 'Geen toegang.', 'pdk-theme-options' ), 403 );
		}

		check_admin_referer( 'pdk_library_upload' );

		$redirect = add_query_arg(
			[ 'page' => self::PAGE_SLUG, 'tab' => 'libraries' ],
			admin_url( 'admin.php' )
		);

		// Het veld is een multi-upload, dus PHP levert arrays per eigenschap.
		$upload = (array) ( $_FILES['pdk_library'] ?? [] );

		if ( empty( $upload['name'] ) ) {
			$this->redirect_with_error( __( 'Geen bestand ontvangen.', 'pdk-theme-options' ), $redirect );
		}

		pdk_ensure_storage_dir();

		if ( ! wp_mkdir_p( PDK_Libraries::dir() ) ) {
			$this->redirect_with_error( __( 'Kan de libraries-map niet aanmaken.', 'pdk-theme-options' ), $redirect );
		}

		$geplaatst = 0;
		$mislukt   = [];

		foreach ( array_keys( (array) $upload['name'] ) as $i ) {
			$fout = $this->store_library_upload(
				(string) $upload['name'][ $i ],
				(string) $upload['tmp_name'][ $i ],
				(int) $upload['error'][ $i ]
			);

			if ( '' === $fout ) {
				$geplaatst++;
				continue;
			}

			$mislukt[] = $fout;
		}

		if ( $mislukt ) {
			$this->redirect_with_error(
				sprintf(
					/* translators: 1: aantal geplaatste bestanden, 2: opsomming van fouten */
					_n( '%1$d bestand geplaatst. %2$s', '%1$d bestanden geplaatst. %2$s', $geplaatst, 'pdk-theme-options' ),
					$geplaatst,
					implode( ' ', $mislukt )
				),
				$redirect
			);
		}

		wp_safe_redirect( add_query_arg( 'saved', '1', $redirect ) );
		exit;
	}

	/**
	 * Zet één geüpload bestand in de libraries-map.
	 *
	 * @return string Lege string bij succes, anders de foutmelding voor dit bestand.
	 */
	private function store_library_upload( string $origineel, string $tmp, int $error ): string {
		// Bewust geen sanitize_file_name(): die maakt van glide.min.js een
		// glide.min_.js. Alleen a-z, 0-9, punt, koppelteken en underscore
		// overhouden is genoeg — de extensie wordt hieronder afgedwongen.
		$naam = (string) preg_replace( '/[^a-zA-Z0-9._-]/', '', basename( $origineel ) );
		$toon = '' !== $naam ? $naam : __( 'naamloos bestand', 'pdk-theme-options' );

		if ( UPLOAD_ERR_OK !== $error ) {
			/* translators: %s: bestandsnaam */
			return sprintf( __( '%s: uploadfout.', 'pdk-theme-options' ), $toon );
		}

		if ( '' === $naam || str_starts_with( $naam, '.' ) ) {
			/* translators: %s: bestandsnaam */
			return sprintf( __( '%s: ongeldige bestandsnaam.', 'pdk-theme-options' ), $toon );
		}

		if ( ! in_array( PDK_Libraries::extension( $naam ), PDK_Libraries::allowed_extensions(), true ) ) {
			return sprintf(
				/* translators: 1: bestandsnaam, 2: toegestane extensies */
				__( '%1$s: ongeldig bestandstype, toegestaan is %2$s.', 'pdk-theme-options' ),
				$toon,
				implode( ', ', PDK_Libraries::allowed_extensions() )
			);
		}

		if ( ! is_uploaded_file( $tmp ) || ! move_uploaded_file( $tmp, PDK_Libraries::dir() . $naam ) ) {
			/* translators: %s: bestandsnaam */
			return sprintf( __( '%s: opslaan mislukt (schrijfrechten?).', 'pdk-theme-options' ), $toon );
		}

		// Was deze naam ooit uitgezet? Een nieuwe upload telt als een frisse start.
		PDK_Libraries::forget_disabled( $naam );

		// Vingerafdruk van wat er net geüpload is — vanaf nu telt elke wijziging
		// buiten de editor om als manipulatie.
		pdk_store_file_hash(
			PDK_Libraries::rel_path( $naam ),
			(string) file_get_contents( PDK_Libraries::dir() . $naam ) // phpcs:ignore
		);

		return '';
	}

	/** Verwijdert één bestand uit de libraries-map en gaat terug naar de tab. */
	private function delete_library_file( string $bestand ): void {
		$redirect = add_query_arg(
			[ 'page' => self::PAGE_SLUG, 'tab' => 'libraries' ],
			admin_url( 'admin.php' )
		);

		// Alleen bestanden die er echt staan — geen ../-trucs.
		if ( ! in_array( $bestand, PDK_Libraries::scan(), true ) ) {
			$this->redirect_with_error( __( 'Onbekend bestand.', 'pdk-theme-options' ), $redirect );
		}

		wp_delete_file( PDK_Libraries::dir() . $bestand );

		// Geen weesregels laten staan in de uit-lijst.
		PDK_Libraries::forget_disabled( $bestand );

		wp_safe_redirect( add_query_arg( 'saved', '1', $redirect ) );
		exit;
	}

	/** Terug naar de tab met een foutmelding. Beëindigt het request. */
	private function redirect_with_error( string $melding, string $redirect ): void {
		wp_safe_redirect( add_query_arg( 'error', rawurlencode( $melding ), $redirect ) );
		exit;
	}

	// -------------------------------------------------------------------------
	// Tab: Afbeeldingsmaten
	// -------------------------------------------------------------------------

	/** URL van de tab, met optionele extra query-args. */
	private function image_sizes_tab_url( array $args = [] ): string {
		return add_query_arg(
			array_merge( [ 'page' => self::PAGE_SLUG, 'tab' => 'image_sizes' ], $args ),
			admin_url( 'admin.php' )
		);
	}

	private function render_tab_image_sizes(): void {
		$registered = PDK_Image_Sizes::registered();
		$custom     = PDK_Image_Sizes::custom();
		$ap_url     = esc_url( admin_url( 'admin-post.php' ) );
		?>
		<h2><?php esc_html_e( 'Geregistreerde maten', 'pdk-theme-options' ); ?></h2>
		<table class="widefat" style="max-width:900px;margin-bottom:24px;">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Sleutel', 'pdk-theme-options' ); ?></th>
					<th><?php esc_html_e( 'Breedte', 'pdk-theme-options' ); ?></th>
					<th><?php esc_html_e( 'Hoogte', 'pdk-theme-options' ); ?></th>
					<th><?php esc_html_e( 'Bijsnijden', 'pdk-theme-options' ); ?></th>
					<th><?php esc_html_e( 'Status', 'pdk-theme-options' ); ?></th>
					<th></th>
				</tr>
			</thead>
			<tbody>
			<?php foreach ( $registered as $key => $def ) :
				$is_custom = PDK_Image_Sizes::is_custom( $key );
				$is_locked = PDK_Image_Sizes::is_locked( $key );
			?>
				<tr>
					<td>
						<code><?php echo esc_html( $key ); ?></code>
						<?php if ( $is_custom ) : ?>
							<span class="pdk-sizes-badge"><?php esc_html_e( 'eigen', 'pdk-theme-options' ); ?></span>
						<?php endif; ?>
					</td>
					<td><?php echo esc_html( (string) ( $def['width'] ?? 0 ) ); ?></td>
					<td><?php echo esc_html( (string) ( $def['height'] ?? 0 ) ); ?></td>
					<td><?php echo ! empty( $def['crop'] ) ? esc_html__( 'Ja', 'pdk-theme-options' ) : esc_html__( 'Nee', 'pdk-theme-options' ); ?></td>
					<td>
						<?php if ( $is_locked ) : ?>
							<?php esc_html_e( 'Actief (vergrendeld)', 'pdk-theme-options' ); ?>
						<?php elseif ( PDK_Image_Sizes::is_enabled( $key ) ) : ?>
							<?php esc_html_e( 'Actief', 'pdk-theme-options' ); ?>
						<?php else : ?>
							<?php esc_html_e( 'Uitgeschakeld', 'pdk-theme-options' ); ?>
						<?php endif; ?>
					</td>
					<td>
						<?php if ( $is_custom ) : ?>
							<form method="post" action="<?php echo $ap_url; ?>" onsubmit="return confirm('<?php echo esc_js( __( 'Deze eigen maat verwijderen? Bestaande bestanden blijven staan.', 'pdk-theme-options' ) ); ?>');">
								<?php wp_nonce_field( 'pdk_image_size_delete' ); ?>
								<input type="hidden" name="action" value="pdk_image_size_delete">
								<input type="hidden" name="key" value="<?php echo esc_attr( $key ); ?>">
								<button type="submit" class="button button-small"><?php esc_html_e( 'Verwijderen', 'pdk-theme-options' ); ?></button>
							</form>
						<?php endif; ?>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>

		<h2><?php esc_html_e( 'Actief / Uitgeschakeld', 'pdk-theme-options' ); ?></h2>
		<p class="pdk-sizes-locked-note">
			<?php esc_html_e( '"thumbnail" is vergrendeld: wp-admin en vrijwel elk thema leunen op deze maat, daarom kan hij niet worden uitgeschakeld.', 'pdk-theme-options' ); ?>
		</p>
		<form method="post" action="<?php echo $ap_url; ?>">
			<?php wp_nonce_field( 'pdk_image_sizes_save' ); ?>
			<input type="hidden" name="action" value="pdk_image_sizes_save">

			<div class="pdk-sizes-duallist">
				<div>
					<label for="pdk-sizes-active"><strong><?php esc_html_e( 'Actief', 'pdk-theme-options' ); ?></strong></label><br>
					<select id="pdk-sizes-active" multiple size="10">
						<?php foreach ( $registered as $key => $def ) :
							if ( ! PDK_Image_Sizes::is_enabled( $key ) ) {
								continue;
							}
							$locked = PDK_Image_Sizes::is_locked( $key );
						?>
							<option value="<?php echo esc_attr( $key ); ?>" <?php disabled( $locked ); ?>>
								<?php echo esc_html( $key ); ?><?php echo $locked ? ' (' . esc_html__( 'vergrendeld', 'pdk-theme-options' ) . ')' : ''; ?>
							</option>
						<?php endforeach; ?>
					</select>
				</div>
				<div class="pdk-sizes-duallist-buttons">
					<button type="button" id="pdk-sizes-to-disabled" class="button" aria-label="<?php esc_attr_e( 'Naar Uitgeschakeld', 'pdk-theme-options' ); ?>"><span aria-hidden="true">&raquo;</span></button>
					<button type="button" id="pdk-sizes-to-active" class="button" aria-label="<?php esc_attr_e( 'Naar Actief', 'pdk-theme-options' ); ?>"><span aria-hidden="true">&laquo;</span></button>
					<button type="button" id="pdk-sizes-all-to-disabled" class="button" aria-label="<?php esc_attr_e( 'Alles naar Uitgeschakeld', 'pdk-theme-options' ); ?>"><span aria-hidden="true">&raquo;&raquo;</span></button>
					<button type="button" id="pdk-sizes-all-to-active" class="button" aria-label="<?php esc_attr_e( 'Alles naar Actief', 'pdk-theme-options' ); ?>"><span aria-hidden="true">&laquo;&laquo;</span></button>
				</div>
				<div>
					<label for="pdk-sizes-disabled"><strong><?php esc_html_e( 'Uitgeschakeld', 'pdk-theme-options' ); ?></strong></label><br>
					<select id="pdk-sizes-disabled" name="image_sizes_disabled[]" multiple size="10">
						<?php foreach ( $registered as $key => $def ) :
							if ( PDK_Image_Sizes::is_enabled( $key ) ) {
								continue;
							}
						?>
							<option value="<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $key ); ?></option>
						<?php endforeach; ?>
					</select>
				</div>
			</div>

			<?php submit_button( __( 'Instellingen opslaan', 'pdk-theme-options' ) ); ?>
		</form>

		<h2><?php esc_html_e( 'Eigen maat aanmaken', 'pdk-theme-options' ); ?></h2>
		<p class="description">
			<?php esc_html_e( 'Krijgt de sleutel pdk_<naam>. Een eigen maat is niet te bewerken: verwijder hem en maak een nieuwe aan.', 'pdk-theme-options' ); ?>
		</p>
		<form method="post" action="<?php echo $ap_url; ?>" style="max-width:500px;">
			<?php wp_nonce_field( 'pdk_image_size_create' ); ?>
			<input type="hidden" name="action" value="pdk_image_size_create">
			<table class="form-table">
				<tr>
					<th><label for="pdk-size-name"><?php esc_html_e( 'Naam', 'pdk-theme-options' ); ?></label></th>
					<td><input type="text" id="pdk-size-name" name="name" class="regular-text" required></td>
				</tr>
				<tr>
					<th><label for="pdk-size-width"><?php esc_html_e( 'Breedte (px)', 'pdk-theme-options' ); ?></label></th>
					<td><input type="number" id="pdk-size-width" name="width" min="0" step="1"></td>
				</tr>
				<tr>
					<th><label for="pdk-size-height"><?php esc_html_e( 'Hoogte (px)', 'pdk-theme-options' ); ?></label></th>
					<td><input type="number" id="pdk-size-height" name="height" min="0" step="1"></td>
				</tr>
				<tr>
					<th><?php esc_html_e( 'Bijsnijden', 'pdk-theme-options' ); ?></th>
					<td><label><input type="checkbox" name="crop" value="1"> <?php esc_html_e( 'Ja, bijsnijden naar exacte afmeting', 'pdk-theme-options' ); ?></label></td>
				</tr>
			</table>
			<?php submit_button( __( 'Maat aanmaken', 'pdk-theme-options' ) ); ?>
		</form>

		<h2><?php esc_html_e( 'Bibliotheek hergenereren', 'pdk-theme-options' ); ?></h2>
		<p class="description">
			<?php esc_html_e( '"Ontbrekende maten" verwerkt alleen bijlagen waar een actieve maat nog ontbreekt. "Alle maten" bouwt bij elke bijlage de volledige maatset opnieuw op. Beide gebruiken batches van 3 bijlagen; je kunt tussentijds stoppen en later hervatten.', 'pdk-theme-options' ); ?>
		</p>
		<?php if ( ! PDK_Settings::is_module_enabled( 'imgx' ) ) : ?>
			<p class="description">
				<?php esc_html_e( 'IMGX staat uit: nieuwe maten krijgen geen WebP/AVIF. Zet IMGX aan en draai daar "Ontbrekende afbeeldingen genereren" om dat alsnog te doen.', 'pdk-theme-options' ); ?>
			</p>
		<?php endif; ?>
		<p class="pdk-sizes-batch-actions">
			<button type="button" class="button button-primary" data-pdk-sizes-run="missing">
				<?php esc_html_e( 'Ontbrekende maten genereren', 'pdk-theme-options' ); ?>
			</button>
			<button type="button" class="button" data-pdk-sizes-run="all">
				<?php esc_html_e( 'Alle maten opnieuw genereren', 'pdk-theme-options' ); ?>
			</button>
			<button type="button" class="button pdk-sizes-batch-cancel" hidden>
				<?php esc_html_e( 'Stoppen', 'pdk-theme-options' ); ?>
			</button>
		</p>
		<div class="pdk-sizes-batch-progress" hidden>
			<div class="pdk-sizes-batch-bar"><span style="width:0%"></span></div>
			<p class="pdk-sizes-batch-text" role="status" aria-live="polite"></p>
			<ul class="pdk-sizes-batch-errors"></ul>
		</div>
		<?php
	}

	public function handle_image_sizes_save(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Geen toegang.', 'pdk-theme-options' ), 403 );
		}

		check_admin_referer( 'pdk_image_sizes_save' );

		if ( ! class_exists( 'PDK_Image_Sizes' ) ) {
			$this->redirect_with_error(
				__( 'De module Afbeeldingsmaten staat uit.', 'pdk-theme-options' ),
				add_query_arg( [ 'page' => self::PAGE_SLUG, 'tab' => 'modules' ], admin_url( 'admin.php' ) )
			);
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$posted   = array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['image_sizes_disabled'] ?? [] ) );
		$disabled = PDK_Image_Sizes::sanitize_disabled_list( $posted ); // AC-007: thumbnail kan hier nooit in blijven staan.

		// Niet via PDK_Settings::update(): array_replace_recursive() voegt lijsten
		// per index samen, waardoor een weer geactiveerde maat uit zou blijven
		// staan. Zelfde reden als save_libraries() hierboven.
		$options                            = (array) get_option( PDK_Settings::OPTION_KEY, [] );
		$options['image_sizes']['disabled'] = $disabled;
		update_option( PDK_Settings::OPTION_KEY, $options );

		wp_safe_redirect( $this->image_sizes_tab_url( [ 'saved' => '1' ] ) );
		exit;
	}

	public function handle_image_size_create(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Geen toegang.', 'pdk-theme-options' ), 403 );
		}

		check_admin_referer( 'pdk_image_size_create' );

		if ( ! class_exists( 'PDK_Image_Sizes' ) ) {
			$this->redirect_with_error(
				__( 'De module Afbeeldingsmaten staat uit.', 'pdk-theme-options' ),
				add_query_arg( [ 'page' => self::PAGE_SLUG, 'tab' => 'modules' ], admin_url( 'admin.php' ) )
			);
		}

		$redirect = $this->image_sizes_tab_url();

		// phpcs:disable WordPress.Security.NonceVerification.Missing
		$name   = sanitize_text_field( wp_unslash( $_POST['name'] ?? '' ) );
		$width  = isset( $_POST['width'] ) ? (int) wp_unslash( $_POST['width'] ) : 0;
		$height = isset( $_POST['height'] ) ? (int) wp_unslash( $_POST['height'] ) : 0;
		$crop   = ! empty( $_POST['crop'] );
		// phpcs:enable

		$key = PDK_Image_Sizes::generate_key( $name );

		if ( '' === $key ) {
			$this->redirect_with_error( __( 'Geef een geldige naam op.', 'pdk-theme-options' ), $redirect );
		}

		if ( ! PDK_Image_Sizes::has_valid_dimensions( $width, $height ) ) {
			$this->redirect_with_error( __( 'Vul een breedte of hoogte groter dan 0 in.', 'pdk-theme-options' ), $redirect );
		}

		// D-1-fix: zowel de kale naam als de voorvoegde sleutel controleren —
		// anders botst een eigen maat genaamd "large" nooit met de core-maat.
		$collision = PDK_Image_Sizes::colliding_key( sanitize_key( $name ), $key );

		if ( '' !== $collision ) {
			$this->redirect_with_error(
				sprintf(
					/* translators: %s: de botsende maatsleutel. */
					__( 'De sleutel "%s" bestaat al — kies een andere naam. Een bestaande maat is niet te bewerken; verwijder hem eerst.', 'pdk-theme-options' ),
					$collision
				),
				$redirect
			);
		}

		PDK_Settings::update( [
			'image_sizes' => [
				'custom' => [
					$key => [
						'width'  => max( 0, $width ),
						'height' => max( 0, $height ),
						'crop'   => $crop,
					],
				],
			],
		] );

		wp_safe_redirect( add_query_arg( 'saved', '1', $redirect ) );
		exit;
	}

	public function handle_image_size_delete(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Geen toegang.', 'pdk-theme-options' ), 403 );
		}

		check_admin_referer( 'pdk_image_size_delete' );

		if ( ! class_exists( 'PDK_Image_Sizes' ) ) {
			$this->redirect_with_error(
				__( 'De module Afbeeldingsmaten staat uit.', 'pdk-theme-options' ),
				add_query_arg( [ 'page' => self::PAGE_SLUG, 'tab' => 'modules' ], admin_url( 'admin.php' ) )
			);
		}

		$redirect = $this->image_sizes_tab_url();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$key = sanitize_key( wp_unslash( $_POST['key'] ?? '' ) );

		// Alleen eigen maten zijn verwijderbaar — core- en thema-maten weigeren (AC-012).
		if ( ! PDK_Image_Sizes::is_custom( $key ) ) {
			$this->redirect_with_error( __( 'Alleen eigen maten (voorvoegsel pdk_) kunnen verwijderd worden.', 'pdk-theme-options' ), $redirect );
		}

		$options = (array) get_option( PDK_Settings::OPTION_KEY, [] );
		unset( $options['image_sizes']['custom'][ $key ] );
		update_option( PDK_Settings::OPTION_KEY, $options );

		wp_safe_redirect( add_query_arg( 'saved', '1', $redirect ) );
		exit;
	}

	/**
	 * Security-tab: verplichte plugins, XML-RPC en de REST-afscherming.
	 *
	 * De rest van de security-module (header-firewall, blacklists, MU-integriteit)
	 * heeft bewust geen instellingen — die staan vast in de code.
	 */
	private function render_tab_security(): void {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';

		$alle      = get_plugins();
		$vereist   = (array) ( PDK_Settings::get( 'security', 'required_plugins' ) ?: [] );
		$actief    = (array) get_option( 'active_plugins', [] );
		$ontbreekt = PDK_Security::missing_required_plugins();
		?>
		<h2 style="margin-top:0;"><?php esc_html_e( 'Plugins die actief moeten blijven', 'pdk-theme-options' ); ?></h2>
		<p>
			<?php esc_html_e( 'Vink de plugins aan die op deze site altijd actief moeten blijven. Zodra er één uit gaat, krijgt de beheerder een mail en verschijnt er een melding in de admin.', 'pdk-theme-options' ); ?>
		</p>
		<p class="description">
			<?php esc_html_e( 'De plugin wordt niet automatisch heractiveerd — dat blijft een bewuste handeling.', 'pdk-theme-options' ); ?>
		</p>

		<?php if ( $ontbreekt ) : ?>
			<div class="notice notice-error inline" style="margin:16px 0;">
				<p>
					<?php
					printf(
						/* translators: %s: komma-gescheiden lijst met plugin-slugs */
						esc_html__( 'Nu niet actief: %s', 'pdk-theme-options' ),
						'<strong>' . esc_html( implode( ', ', $ontbreekt ) ) . '</strong>'
					);
					?>
				</p>
			</div>
		<?php endif; ?>

		<table class="form-table">
			<tr>
				<th style="width:220px;"><?php esc_html_e( 'Moeten actief blijven', 'pdk-theme-options' ); ?></th>
				<td>
					<?php foreach ( $alle as $basename => $data ) : ?>
						<?php $slug = strtok( $basename, '/' ); ?>
						<label style="display:flex;align-items:center;gap:8px;margin-bottom:6px;">
							<input
								type="checkbox"
								name="security_required[]"
								value="<?php echo esc_attr( $slug ); ?>"
								<?php checked( in_array( $slug, $vereist, true ) ); ?>
							>
							<span>
								<?php echo esc_html( $data['Name'] ); ?>
								<code style="color:#888;"><?php echo esc_html( $slug ); ?></code>
								<?php if ( ! in_array( $basename, $actief, true ) ) : ?>
									<span style="color:#d63638;">— <?php esc_html_e( 'niet actief', 'pdk-theme-options' ); ?></span>
								<?php endif; ?>
							</span>
						</label>
					<?php endforeach; ?>
				</td>
			</tr>
		</table>

		<h2><?php esc_html_e( 'XML-RPC en REST API', 'pdk-theme-options' ); ?></h2>
		<p class="description">
			<?php esc_html_e( 'Beide staan standaard aan. Zet ze alleen uit als een koppeling ze echt nodig heeft.', 'pdk-theme-options' ); ?>
		</p>

		<table class="form-table">
			<tr>
				<th style="width:220px;"><?php esc_html_e( 'XML-RPC', 'pdk-theme-options' ); ?></th>
				<td>
					<label style="display:flex;align-items:center;gap:8px;">
						<input type="checkbox" name="security_xmlrpc_disable" value="1"
							<?php checked( (bool) PDK_Settings::get_with_default( 'security', 'xmlrpc_disable' ) ); ?>>
						<span><?php esc_html_e( 'XML-RPC volledig uitzetten', 'pdk-theme-options' ); ?></span>
					</label>
					<p class="description">
						<?php esc_html_e( 'Sluit ook pingback.ping en verwijdert de X-Pingback-header en de RSD-link. Zet dit uit als de Jetpack- of WordPress-app nog via XML-RPC koppelt.', 'pdk-theme-options' ); ?>
					</p>
				</td>
			</tr>
			<tr>
				<th><?php esc_html_e( 'REST API', 'pdk-theme-options' ); ?></th>
				<td>
					<label style="display:flex;align-items:center;gap:8px;">
						<input type="checkbox" name="security_rest_require_login" value="1"
							<?php checked( (bool) PDK_Settings::get_with_default( 'security', 'rest_require_login' ) ); ?>>
						<span><?php esc_html_e( 'Gevoelige REST-routes achter de login zetten', 'pdk-theme-options' ); ?></span>
					</label>
					<p class="description">
						<?php esc_html_e( 'Sluit niet heel /wp-json af, alleen de routes hieronder. Betaalwebhooks, checkout-blocks en formulieren blijven dus gewoon werken. In PHP en niet in .htaccess: werkt ook op nginx en sluit de beheerder niet buiten zijn eigen editor.', 'pdk-theme-options' ); ?>
					</p>
				</td>
			</tr>
			<tr>
				<th><?php esc_html_e( 'Beschermde routes', 'pdk-theme-options' ); ?></th>
				<td>
					<textarea name="security_rest_protect_routes" rows="4" class="large-text code"
						placeholder="/wp/v2/"><?php echo esc_textarea( implode( "\n", (array) PDK_Settings::get_with_default( 'security', 'rest_protect_routes' ) ) ); ?></textarea>
					<p class="description">
						<?php esc_html_e( 'Eén route-prefix per regel; alles dat daarmee begint vraagt om inloggen. Standaard /wp/v2/ — daar zit /wp/v2/users, dat zonder afscherming je gebruikersnamen weggeeft voor een brute force. Al het andere blijft open.', 'pdk-theme-options' ); ?>
					</p>
					<p class="description">
						<?php esc_html_e( 'Voeg alleen iets toe als je zeker weet dat de site het niet nodig heeft — een te ruim prefix legt stilletjes een betaalwebhook of formulier plat. Wat er geweigerd is, zie je onderaan deze pagina.', 'pdk-theme-options' ); ?>
					</p>
				</td>
			</tr>
			<tr>
				<th><?php esc_html_e( 'IP-whitelist', 'pdk-theme-options' ); ?></th>
				<td>
					<textarea name="security_rest_allow_ips" rows="4" class="large-text code"
						placeholder="203.0.113.7"><?php echo esc_textarea( implode( "\n", (array) PDK_Settings::get_with_default( 'security', 'rest_allow_ips' ) ) ); ?></textarea>
					<p class="description">
						<?php
						printf(
							/* translators: %s: het IP-adres van de huidige bezoeker */
							esc_html__( 'Eén IP-adres per regel; deze mogen de beschermde routes zonder inloggen gebruiken. Jouw huidige IP: %s. Werkt niet achter Cloudflare of een reverse proxy — dan ziet WordPress alleen het IP van de proxy.', 'pdk-theme-options' ),
							'<code>' . esc_html( isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '?' ) . '</code>'
						);
						?>
					</p>
				</td>
			</tr>
		</table>

		<?php $geweigerd = PDK_Security::blocked_routes(); ?>
		<h2><?php esc_html_e( 'Geweigerde REST-routes', 'pdk-theme-options' ); ?></h2>
		<p class="description">
			<?php esc_html_e( 'Wat er de laatste tijd is tegengehouden, hoogstens één keer per uur per route. Veel /wp/v2/users betekent dat iemand gebruikersnamen aan het verzamelen is — dat is dit precies wat het hoort te doen. Staat er iets tussen dat de site zelf nodig heeft, haal dan het bijbehorende prefix weg bij de beschermde routes.', 'pdk-theme-options' ); ?>
		</p>

		<?php if ( ! $geweigerd ) : ?>
			<p><em><?php esc_html_e( 'Nog niets geweigerd.', 'pdk-theme-options' ); ?></em></p>
		<?php else : ?>
			<table class="widefat striped" style="max-width:640px;">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Route', 'pdk-theme-options' ); ?></th>
						<th style="width:180px;"><?php esc_html_e( 'Laatst geweigerd', 'pdk-theme-options' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $geweigerd as $route => $tijd ) : ?>
						<tr>
							<td><code><?php echo esc_html( $route ); ?></code></td>
							<td>
								<?php
								printf(
									/* translators: %s: tijdsduur, bijvoorbeeld "3 uur" */
									esc_html__( '%s geleden', 'pdk-theme-options' ),
									esc_html( human_time_diff( (int) $tijd ) )
								);
								?>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
			<p>
				<label style="display:flex;align-items:center;gap:8px;">
					<input type="checkbox" name="security_clear_blocked" value="1">
					<span><?php esc_html_e( 'Deze lijst leegmaken bij opslaan', 'pdk-theme-options' ); ?></span>
				</label>
			</p>
		<?php endif; ?>
		<?php
	}

	private function save_security(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		$posted = array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['security_required'] ?? [] ) );

		require_once ABSPATH . 'wp-admin/includes/plugin.php';

		// Alleen slugs die echt geïnstalleerd zijn — meteen de sanitisatie.
		$installed = array_map( static fn( $basename ) => strtok( (string) $basename, '/' ), array_keys( get_plugins() ) );
		$vereist   = array_values( array_intersect( $installed, $posted ) );

		// Een prefix zonder beginslash matcht nooit — `wp/v2/` staat er dan wel,
		// maar beschermt niets. Slash erbij in plaats van stilzwijgend niks doen.
		$routes = array_values( array_unique( array_map(
			static fn( $route ) => '/' . ltrim( $route, '/' ),
			self::split_lines( (string) wp_unslash( $_POST['security_rest_protect_routes'] ?? '' ) )
		) ) );
		$ips    = array_values( array_filter(
			self::split_lines( (string) wp_unslash( $_POST['security_rest_allow_ips'] ?? '' ) ),
			static fn( $ip ) => (bool) filter_var( $ip, FILTER_VALIDATE_IP )
		) );

		// Niet via PDK_Settings::update(): array_replace_recursive() voegt lijsten
		// per index samen, waardoor een uitgevinkte plugin zou blijven staan.
		$options             = (array) get_option( PDK_Settings::OPTION_KEY, [] );
		$options['security'] = [
			'required_plugins'    => $vereist,
			'xmlrpc_disable'      => ! empty( $_POST['security_xmlrpc_disable'] ),
			'rest_require_login'  => ! empty( $_POST['security_rest_require_login'] ),
			'rest_protect_routes' => $routes,
			'rest_allow_ips'      => $ips,
		];
		update_option( PDK_Settings::OPTION_KEY, $options );

		if ( ! empty( $_POST['security_clear_blocked'] ) ) {
			PDK_Security::clear_blocked_routes();
		}
		// phpcs:enable
	}

	/** Textarea naar een lijst: per regel geschoond, leeg eruit, geen dubbelen. */
	private static function split_lines( string $tekst ): array {
		$regels = array_map( 'sanitize_text_field', preg_split( '/\R/', $tekst ) ?: [] );

		return array_values( array_unique( array_filter( array_map( 'trim', $regels ), 'strlen' ) ) );
	}

	private function render_tab_permissions(): void {
		$all_users = get_users( [ 'orderby' => 'display_name' ] );
		$locked    = pdk_config_code_editors();
		?>
		<?php if ( null !== $locked ) : ?>
			<div class="notice notice-info inline" style="margin:0 0 16px;">
				<p>
					<strong><?php esc_html_e( 'Vastgezet in wp-config.php', 'pdk-theme-options' ); ?></strong> —
					<?php esc_html_e( 'de constante PDK_CODE_EDITORS bepaalt wie code mag bewerken. Niemand kan dat hier of via de database wijzigen; pas wp-config.php aan.', 'pdk-theme-options' ); ?>
				</p>
				<p><code>define( 'PDK_CODE_EDITORS', '<?php echo esc_html( implode( ',', $locked ) ); ?>' );</code></p>
			</div>
		<?php endif; ?>
		<p>
			<?php esc_html_e( 'Selecteer welke gebruikers de custom PHP-, CSS- en JS-bestanden mogen bewerken. Administrators krijgen deze rechten NIET automatisch — ze moeten hier expliciet worden aangewezen.', 'pdk-theme-options' ); ?>
		</p>
		<p class="description" style="color:#d63638;font-weight:600;">
			<?php esc_html_e( 'Beveiligingstip: wijs zo min mogelijk gebruikers aan. Code-toegang geeft directe schrijfrechten op de server.', 'pdk-theme-options' ); ?>
		</p>
		<table class="form-table">
			<tr>
				<th><?php esc_html_e( 'Code-editors', 'pdk-theme-options' ); ?></th>
				<td>
					<?php foreach ( $all_users as $user ) : ?>
						<label style="display:flex;align-items:center;gap:8px;margin-bottom:6px;">
							<input
								type="checkbox"
								name="allowed_users[]"
								value="<?php echo esc_attr( $user->ID ); ?>"
								<?php checked( user_can( $user->ID, PDK_CAP_EDIT_CODE ) ); ?>
								<?php disabled( null !== $locked ); ?>
							>
							<span>
								<?php echo esc_html( $user->display_name ); ?>
								<span style="color:#888;">( <?php echo esc_html( $user->user_email ); ?> — <?php echo esc_html( implode( ', ', $user->roles ) ); ?> )</span>
							</span>
						</label>
					<?php endforeach; ?>
				</td>
			</tr>
		</table>
		<?php
	}

	// -------------------------------------------------------------------------
	// Tab: Element Studio (overzicht en bestanden bewerken; aanmaken gebeurt in de builder)
	// -------------------------------------------------------------------------

	/** Schrijft de editor-inhoud van een Element Studio-bestand weg en gaat terug naar dat bestand. */
	private function save_oxygen_element_file(): void {
		if ( ! current_user_can( PDK_CAP_EDIT_CODE ) ) {
			wp_die( esc_html__( 'Geen toegang.', 'pdk-theme-options' ), 403 );
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing
		$bewerkt = (string) wp_unslash( $_POST['pdk_edit_file'] ?? '' );
		$content = (string) wp_unslash( $_POST['file_content'] ?? '' );
		// phpcs:enable

		$redirect = add_query_arg(
			[ 'page' => self::PAGE_SLUG, 'tab' => 'oxygen_elements', 'edit' => $bewerkt ],
			admin_url( 'admin.php' )
		);

		$rel = PDK_Oxygen_Elements::file_rel_path( $bewerkt );
		if ( null === $rel ) {
			$this->redirect_with_error( __( 'Onbekend bestand.', 'pdk-theme-options' ), $redirect );
		}

		$result = pdk_write_storage_file( $rel, $content );

		if ( is_wp_error( $result ) ) {
			$this->redirect_with_error( $result->get_error_message(), $redirect );
		}

		wp_safe_redirect( add_query_arg( 'saved', '1', $redirect ) );
		exit;
	}

	/** Eén Element Studio-bestand bewerken; zelfde editor als de Libraries-tab. */
	private function render_oxygen_element_editor( string $bestand, string $rel ): void {
		$terug = add_query_arg( [ 'page' => self::PAGE_SLUG, 'tab' => 'oxygen_elements' ], admin_url( 'admin.php' ) );
		// De bundel kent alleen php, css en javascript; php-modus kleurt ook HTML en Twig-tags redelijk.
		$lang = str_ends_with( $bestand, 'css' ) || str_ends_with( $bestand, 'css.twig' ) ? 'css' : 'php';
		?>
		<p>
			<a href="<?php echo esc_url( $terug ); ?>">&larr; <?php esc_html_e( 'Terug naar de lijst', 'pdk-theme-options' ); ?></a>
		</p>
		<h2 style="margin-top:0;"><code><?php echo esc_html( $bestand ); ?></code></h2>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="pdk-settings-form">
			<?php wp_nonce_field( self::NONCE_ACTION ); ?>
			<input type="hidden" name="action"  value="pdk_save_settings">
			<input type="hidden" name="pdk_tab" value="oxygen_elements">
			<input type="hidden" name="pdk_edit_file" value="<?php echo esc_attr( $bestand ); ?>">

			<?php $this->render_tab_code_editor( $rel, $lang ); ?>

			<?php submit_button( __( 'Bestand opslaan', 'pdk-theme-options' ) ); ?>
		</form>
		<?php
	}

	private function render_tab_oxygen_elements(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$bewerken = (string) wp_unslash( $_GET['edit'] ?? '' );
		$rel      = '' !== $bewerken ? PDK_Oxygen_Elements::file_rel_path( $bewerken ) : null;
		if ( null !== $rel ) {
			$this->render_oxygen_element_editor( $bewerken, $rel );
			return;
		}

		$found     = PDK_Oxygen_Elements::scan();
		$dir       = PDK_Oxygen_Elements::dir();
		$mag_edit  = pdk_current_user_can_edit_code();
		// Eerst berekenen: relative_path() zet PDK_Oxygen_Elements::$error, dat hieronder getoond wordt.
		$paden = [];
		foreach ( PDK_Oxygen_Elements::TYPES as $t => $_ ) {
			$paden[ $t ] = PDK_Oxygen_Elements::relative_path( $t );
		}
		$edit_link = function ( string $edit ) use ( $mag_edit ): string {
			if ( ! $mag_edit ) {
				return '';
			}
			$url = add_query_arg( [ 'page' => self::PAGE_SLUG, 'tab' => 'oxygen_elements', 'edit' => $edit ], admin_url( 'admin.php' ) );
			return '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Bewerken', 'pdk-theme-options' ) . '</a>';
		};
		?>
		<h2><?php esc_html_e( 'Element Studio', 'pdk-theme-options' ); ?></h2>

		<?php if ( ! is_writable( $dir ) ) : ?>
			<div class="notice notice-error inline"><p>
				<?php printf( esc_html__( 'De map %s is niet schrijfbaar; Element Studio kan er niets opslaan.', 'pdk-theme-options' ), '<code>' . esc_html( $dir ) . '</code>' ); ?>
			</p></div>
		<?php endif; ?>

		<?php if ( PDK_Oxygen_Elements::$error ) : ?>
			<div class="notice notice-error inline"><p><?php echo esc_html( PDK_Oxygen_Elements::$error ); ?></p></div>
		<?php endif; ?>

		<p class="description">
			<?php esc_html_e( 'Open een pagina in de Oxygen-builder, druk op Ctrl+Alt+E (macOS: Cmd+Alt+E) of kies Element Studio in het instellingenmenu, klik "New element" en kies als opslaglocatie "PDK Elementen". De bestanden komen hier terecht:', 'pdk-theme-options' ); ?>
			<code><?php echo esc_html( $dir ); ?></code>
		</p>
		<p class="description">
			<?php esc_html_e( 'Deze map staat in uploads/pdk-theme-options/oxygen-elements/, net als de andere klantbestanden: buiten de pluginmap en buiten de Oxygen-mappen, dus plugin- en Oxygen-updates raken hem niet. Zet hem in versiebeheer: de Delete-knop in Element Studio verwijdert bestanden zonder prullenbak.', 'pdk-theme-options' ); ?>
		</p>

		<?php
		$titels = [
			'element' => __( 'Elementen', 'pdk-theme-options' ),
			'macro'   => __( 'Macro\'s', 'pdk-theme-options' ),
			'preset'  => __( 'Presets', 'pdk-theme-options' ),
		];
		foreach ( $titels as $type => $titel ) :
		?>
			<h3><?php echo esc_html( $titel ); ?> <span style="font-weight:normal;color:#646970;">(<?php echo count( $found[ $type ] ); ?>)</span></h3>
			<?php if ( empty( $found[ $type ] ) ) : ?>
				<p class="description"><?php esc_html_e( 'Nog niets opgeslagen.', 'pdk-theme-options' ); ?></p>
			<?php else : ?>
				<table class="widefat striped" style="max-width:900px;margin-bottom:24px;">
					<thead><tr>
						<th><?php esc_html_e( 'Naam', 'pdk-theme-options' ); ?></th>
						<th><?php echo 'element' === $type ? esc_html__( 'Slug', 'pdk-theme-options' ) : esc_html__( 'Bestand', 'pdk-theme-options' ); ?></th>
						<th><?php esc_html_e( 'Grootte', 'pdk-theme-options' ); ?></th>
						<th></th>
					</tr></thead>
					<tbody>
					<?php foreach ( $found[ $type ] as $naam ) : ?>
						<?php
						$sub  = PDK_Oxygen_Elements::TYPES[ $type ];
						$edit = 'element' === $type ? '' : $sub . '/' . $naam . ( 'macro' === $type ? '.twig' : '.php' );
						?>
						<tr>
							<td><strong><?php echo esc_html( str_replace( '_', ' ', $naam ) ); ?></strong></td>
							<td><code><?php
								echo 'element' === $type
									? esc_html( PDK_Oxygen_Elements::slug( $naam ) )
									: esc_html( ( $paden[ $type ] ?? $dir . $sub ) . '/' . basename( $edit ) );
							?></code></td>
							<td><?php echo '' !== $edit ? esc_html( size_format( (int) filesize( $dir . $edit ) ) ) : ''; ?></td>
							<td><?php echo '' !== $edit ? $edit_link( $edit ) : ''; // phpcs:ignore WordPress.Security.EscapeOutput ?></td>
						</tr>
						<?php if ( 'element' === $type ) : ?>
							<?php foreach ( PDK_Oxygen_Elements::ELEMENT_FILES as $bestand ) : ?>
								<?php $pad = $dir . 'elements/' . $naam . '/' . $bestand; ?>
								<?php if ( is_file( $pad ) ) : ?>
									<tr>
										<td style="padding-left:32px;"><code><?php echo esc_html( $bestand ); ?></code></td>
										<td></td>
										<td><?php echo esc_html( size_format( (int) filesize( $pad ) ) ); ?></td>
										<td><?php echo $edit_link( 'elements/' . $naam . '/' . $bestand ); // phpcs:ignore WordPress.Security.EscapeOutput ?></td>
									</tr>
								<?php endif; ?>
							<?php endforeach; ?>
						<?php endif; ?>
					<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		<?php endforeach; ?>
		<?php
	}
}
