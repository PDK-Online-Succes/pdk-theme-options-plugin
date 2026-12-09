<?php
/**
 * Centrale toegang tot plugin-opties.
 */

defined( 'ABSPATH' ) || exit;

class PDK_Settings {

	const OPTION_KEY = 'pdk_theme_options';

	/**
	 * Modules die WooCommerce nodig hebben. Zonder actieve WooCommerce worden ze
	 * nooit geladen en tonen ze geen tab — dat voorkomt fatale fouten door
	 * ontbrekende WC-functies.
	 */
	const WC_MODULES = [ 'vacation_mode', 'delivery_time', 'sku_restriction' ];

	/**
	 * Modules die altijd draaien, buiten $module_map om geladen
	 * (zie PDK_Plugin::init()) en dus niet uit te schakelen.
	 */
	const ALWAYS_ON_MODULES = [ 'security', 'critical_error_status', 'site_settings' ];

	public static function module_requires_wc( string $module ): bool {
		return in_array( $module, self::WC_MODULES, true );
	}

	public static function module_always_on( string $module ): bool {
		return in_array( $module, self::ALWAYS_ON_MODULES, true );
	}

	/** Modules die Oxygen 6 (of Breakdance) nodig hebben — Oxygen Classic 4.x telt niet. */
	const OXYGEN6_MODULES = [ 'oxygen_elements' ];

	public static function module_requires_oxygen6( string $module ): bool {
		return in_array( $module, self::OXYGEN6_MODULES, true );
	}

	/** Module is ingeschakeld maar kan niet draaien (ontbrekende afhankelijkheid). */
	public static function module_unavailable( string $module ): bool {
		return '' !== self::module_missing_dependency( $module );
	}

	/** Naam van de ontbrekende afhankelijkheid, of '' als alles er is. */
	public static function module_missing_dependency( string $module ): string {
		if ( self::module_requires_wc( $module ) && ! pdk_woocommerce_active() ) {
			return 'WooCommerce';
		}
		if ( self::module_requires_oxygen6( $module ) && ! pdk_oxygen6_active() ) {
			return 'Oxygen 6';
		}
		return '';
	}

	/** @return mixed */
	public static function get( string $module = '', string $key = '' ) {
		$options = get_option( self::OPTION_KEY, [] );

		if ( '' === $module ) {
			return $options;
		}

		$module_opts = $options[ $module ] ?? [];

		if ( '' === $key ) {
			return $module_opts;
		}

		return $module_opts[ $key ] ?? null;
	}

	/** Controleert of een module actief is, met terugval op de standaardwaarde. */
	public static function is_module_enabled( string $module ): bool {
		if ( self::module_always_on( $module ) ) {
			return true;
		}

		// Afhankelijkheid ontbreekt → module telt als uit, ongeacht de instelling.
		if ( self::module_unavailable( $module ) ) {
			return false;
		}

		$defaults = self::get_defaults();
		$default  = $defaults[ $module ]['enabled'] ?? false;
		$saved    = self::get( $module, 'enabled' );

		return null !== $saved ? (bool) $saved : $default;
	}

	/** @return mixed */
	public static function get_with_default( string $module, string $key ) {
		$saved = self::get( $module, $key );

		if ( null !== $saved ) {
			return $saved;
		}

		return self::get_defaults()[ $module ][ $key ] ?? null;
	}

	public static function update( array $data ): bool {
		$current = get_option( self::OPTION_KEY, [] );
		$merged  = array_replace_recursive( $current, $data );

		return update_option( self::OPTION_KEY, $merged );
	}

	public static function get_defaults(): array {
		return [
			// ----------------------------------------------------------------
			// Security — de module zelf is niet uitschakelbaar; de header-firewall
			// en de blacklists staan vast in de code. Instelbaar zijn: welke
			// plugins actief moeten blijven, XML-RPC en de REST-afscherming.
			// ----------------------------------------------------------------
			'security' => [
				'required_plugins'    => [],
				'xmlrpc_disable'      => true,
				'rest_require_login'  => true,
				/**
				 * Route-prefixen die inloggen vereisen. Al het andere blijft open.
				 *
				 * Bewust een blocklist en geen allowlist. Wat een aanvaller aan de
				 * REST API heeft is `/wp/v2/users` — gebruikersnamen ophalen voor
				 * een brute force — en de rest van de core-content. Dat is één
				 * prefix die nooit verandert.
				 *
				 * Andersom zou het een lijst worden die élke betaalgateway,
				 * formulier-plugin en checkout-block moet kennen. Mollie verhuisde
				 * zijn webhook van `?wc-api=` naar `/wp-json/mollie/v1/webhook`;
				 * bij een allowlist zijn dat stilgevallen betalingen tot iemand
				 * belt. Bij een blocklist gebeurt er niets.
				 */
				'rest_protect_routes' => [ '/wp/v2/' ],
				// IP's die de beschermde routes zonder inloggen mogen gebruiken.
				'rest_allow_ips'      => [],
			],

			// ----------------------------------------------------------------
			// Site-brede instellingen (Carbon Fields migratie)
			// ----------------------------------------------------------------
			'site_settings' => [
				'favicon_url'         => '',
				'disable_page_editor' => false,
				'client_logo'         => '',
				'company_name'        => '',
				'company_street'      => '',
				'company_number'      => '',
				'company_zipcode'     => '',
				'company_city'        => '',
				'company_phone'       => '',
				'company_email'       => '',
				'social_facebook'     => '',
				'social_instagram'    => '',
				'social_linkedin'     => '',
				'social_twitter'      => '',
				'social_youtube'      => '',
				'social_tiktok'       => '',
				// Openingstijden per weekdag: 1 = maandag t/m 7 = zondag.
				'opening_hours'       => [
					1 => [ 'closed' => false, 'open' => '07:00', 'close' => '17:30' ],
					2 => [ 'closed' => false, 'open' => '07:00', 'close' => '17:30' ],
					3 => [ 'closed' => false, 'open' => '07:00', 'close' => '17:30' ],
					4 => [ 'closed' => false, 'open' => '07:00', 'close' => '17:30' ],
					5 => [ 'closed' => false, 'open' => '07:00', 'close' => '17:30' ],
					6 => [ 'closed' => false, 'open' => '08:00', 'close' => '12:30' ],
					7 => [ 'closed' => true,  'open' => '',      'close' => '' ],
				],
				/**
				 * Afwijkende periodes (kerst, zomerperiode, bedrijfsvakantie).
				 * Eén bron voor openingstijden, levertijden én vakantiemodus.
				 *
				 * Per rij: from/to (Y-m-d), label, open/close (leeg = gesloten),
				 * close_shop (webshop sluiten via de vakantiemodus).
				 */
				'periods'             => [],
			],

			// ----------------------------------------------------------------
			// Modules
			// ----------------------------------------------------------------
			'custom_functions' => [
				'enabled' => false,
			],
			'custom_css' => [
				'enabled' => false,
			],
			'custom_js' => [
				'enabled' => false,
			],
			'custom_fonts' => [
				'enabled'    => false,
				'display'    => 'swap',
				'css_output' => 'inline',
			],
			'libraries' => [
				'enabled' => false,
				// Bestandsnamen die NIET geladen worden; al het andere in de map wel,
				// zodat een nieuwe upload meteen werkt.
				'disabled' => [],
			],
			// Login page: geen configureerbare opties — vaste PDK-stijl.
			'login_page' => [
				'enabled' => false,
			],
			'vacation_mode' => [
				'enabled'             => false,
				'message'             => 'Wij zijn tijdelijk gesloten. Bedankt voor uw geduld.',
				'disable_checkout'    => true,
				'disable_add_to_cart' => true,
				// Periodes staan in site_settings.periods — zie PDK_Site_Settings.
			],
			'sku_restriction' => [
				'enabled' => false,
			],
			'delivery_time' => [
				'enabled'     => false,
				'days'        => [
					1 => [ 'enabled' => true,  'cutoff' => '22:00' ],
					2 => [ 'enabled' => true,  'cutoff' => '22:00' ],
					3 => [ 'enabled' => true,  'cutoff' => '22:00' ],
					4 => [ 'enabled' => true,  'cutoff' => '22:00' ],
					5 => [ 'enabled' => true,  'cutoff' => '22:00' ],
					6 => [ 'enabled' => false, 'cutoff' => '17:00' ],
					7 => [ 'enabled' => true,  'cutoff' => '17:00' ],
				],
				// Niet-verzenddagen komen uit site_settings.periods — zie PDK_Site_Settings.
				'text_before' => 'Voor {cutoff} uur besteld, {dag} verzonden (indien op voorraad)',
				'text_after'  => 'Na {cutoff} uur besteld? Verzending op {volgende_dag}.',
			],
			// critical_error_status heeft geen toggle — altijd actief.
			'language_checker' => [
				'enabled' => false,
			],
			'agent_abilities' => [
				'enabled' => false,
			],
			// IMGX slaat zijn eigen instellingen op in de option `imgx_settings`
			// (Settings API). Hier staat alleen de aan/uit-schakelaar.
			'imgx' => [
				'enabled' => false,
			],
			// Element Studio: geen instellingen — de locatie staat vast in de code.
			'oxygen_elements' => [
				'enabled' => false,
			],
			// CSS Framework: fluid tokens, basisstijlen en layoutklassen (docs/css-framework-brief.md §3).
			'css_framework' => [
				'enabled'            => false,
				'min_viewport'       => 400,
				'max_viewport'       => 1440,
				'font_min'           => 18,
				'font_max'           => 20,
				'ratio_min'          => 1.2,
				'ratio_max'          => 1.25,
				'steps_up'           => 5,
				'steps_down'         => 2,
				'leading_body'       => 0.25,
				'leading_heading'    => 0.25,
				'lh_heading_ratio'   => 1.1,
				'lh_body_ratio'      => 1.3,
				'site_width'         => 90,
				'measure'            => 65,
				'gutter'             => 's-m',
				'popout_space'       => '2xl',
				'grid_min'           => 30,
				'space_pairs'        => [ 's-l' ],
				'flow_enabled'       => true,
				'flow_space'         => 's',
				'flow_heading_space' => 'l',
			],
			// SEO Health Check: eigen opties (`seohc_*`), hier alleen de aan/uit-schakelaar.
			'seo_health_check' => [
				'enabled' => false,
			],
			// OPcache-controle: alleen-lezen, geen eigen opties.
			'opcache' => [
				'enabled' => false,
			],
			// Spam-monitor: meldadres en vertrouwde IP's (constanten PDK_SM_* gaan voor).
			'spam_monitor' => [
				'enabled'     => false,
				'email'       => '',
				'trusted_ips' => [],
			],
			// Uitgeschakelde maten (blocklist, zie PDK_Image_Sizes::disabled()) en
			// eigen maten (sleutel => breedte/hoogte/crop, altijd voorvoegsel `pdk_`).
			'image_sizes' => [
				'enabled'  => false,
				'disabled' => [],
				'custom'   => [],
			],
		];
	}

	/**
	 * Alle modules die op de Modules-tab getoond worden — inclusief de drie
	 * altijd-actieve (zie ALWAYS_ON_MODULES), met een vaste, disabled toggle.
	 */
	public static function module_labels(): array {
		return [
			'security'                => __( 'Security', 'pdk-theme-options' ),
			'critical_error_status'   => __( 'Critical Error Status', 'pdk-theme-options' ),
			'site_settings'           => __( 'Site Instellingen', 'pdk-theme-options' ),
			'custom_functions'        => __( 'Custom PHP Functions', 'pdk-theme-options' ),
			'custom_css'              => __( 'Custom CSS', 'pdk-theme-options' ),
			'custom_js'               => __( 'Custom JavaScript', 'pdk-theme-options' ),
			'custom_fonts'            => __( 'Custom Fonts', 'pdk-theme-options' ),
			'libraries'               => __( 'Libraries (JS/CSS)', 'pdk-theme-options' ),
			'login_page'              => __( 'Login Pagina (PDK-stijl)', 'pdk-theme-options' ),
			'vacation_mode'           => __( 'Vakantiemodus', 'pdk-theme-options' ),
			'delivery_time'           => __( 'Levertijden', 'pdk-theme-options' ),
			'sku_restriction'         => __( 'SKU Beperken & Valideren', 'pdk-theme-options' ),
			'language_checker'        => __( 'Language Cleaner', 'pdk-theme-options' ),
			'agent_abilities'         => __( 'AI-agent toegang (MCP)', 'pdk-theme-options' ),
			'imgx'                    => __( 'IMGX — WebP/AVIF afbeeldingen', 'pdk-theme-options' ),
			'image_sizes'             => __( 'Afbeeldingsmaten', 'pdk-theme-options' ),
			'oxygen_elements'         => __( 'Oxygen Element Studio', 'pdk-theme-options' ),
			'css_framework'           => __( 'CSS Framework', 'pdk-theme-options' ),
			'seo_health_check'        => __( 'SEO Health Check', 'pdk-theme-options' ),
			'opcache'                 => __( 'OPcache-controle', 'pdk-theme-options' ),
			'spam_monitor'            => __( 'Spam-monitor', 'pdk-theme-options' ),
		];
	}

	public static function module_descriptions(): array {
		return [
			'security'                => __( 'Header-firewall, XML-RPC- en REST-afscherming. Altijd actief, niet uit te schakelen — instelbaar op de Security-tab.', 'pdk-theme-options' ),
			'critical_error_status'   => __( 'Geeft HTTP 500 terug bij een fatale fout, in plaats van een witte pagina. Altijd actief, niet uit te schakelen.', 'pdk-theme-options' ),
			'site_settings'           => __( 'Favicon, klantgegevens en openingstijden. Altijd actief, niet uit te schakelen — instelbaar op de Site Instellingen-tab.', 'pdk-theme-options' ),
			'custom_functions'        => __( 'Eigen PHP-functies toevoegen zonder het thema te bewerken.', 'pdk-theme-options' ),
			'custom_css'              => __( 'Eigen CSS-stijlen laden op de frontend.', 'pdk-theme-options' ),
			'custom_js'               => __( 'Eigen JavaScript-code laden op de frontend.', 'pdk-theme-options' ),
			'custom_fonts'            => __( 'Lettertypen beheren vanuit de uploads/fonts/ map.', 'pdk-theme-options' ),
			'libraries'               => __( 'Kant-en-klare JS- en CSS-bestanden uploaden en op de frontend laden — bijvoorbeeld Glide.js, Swiper of Splide.', 'pdk-theme-options' ),
			'login_page'              => __( 'Vaste PDK-huisstijl toepassen op de WordPress-loginpagina. Geen aanpasbare instellingen.', 'pdk-theme-options' ),
			'vacation_mode'           => __( 'Webshop sluiten met een aangepaste melding, gepland via Afwijkende dagen (vereist WooCommerce).', 'pdk-theme-options' ),
			'delivery_time'           => __( 'Levertijd per weekdag met cutoff-tijd, shortcode [levertijd] (vereist WooCommerce).', 'pdk-theme-options' ),
			'sku_restriction'         => __( 'SKU\'s beperken tot a-z, A-Z, 0-9, punt en koppelteken; automatisch opschonen en duplicaten blokkeren (vereist WooCommerce).', 'pdk-theme-options' ),
			'language_checker'        => __( 'Taalbestanden beheren en verweesde vertalingen opschonen.', 'pdk-theme-options' ),
			'agent_abilities'         => __( 'Eigen PHP, CSS en JS lees- en schrijfbaar maken voor een AI-agent via de Abilities API (WordPress 6.9+, bijvoorbeeld met de Agent Connector-plugin). De agent moet inloggen als gebruiker met code-editor rechten — zie de Rechten-tab. Met de module SEO Health Check aan komen er ook SEO-abilities bij (scanresultaten lezen, scannen, meta, alt-tekst en koppen aanpassen); die vereisen manage_options (beheerder). Met de module OPcache-controle aan komt de ability opcache-get-status erbij (ook manage_options). Met de module Spam-monitor aan komt de ability spam-get-findings erbij: de laatste scanresultaten, alleen lezen (ook manage_options).', 'pdk-theme-options' ),
			'imgx'                    => __( 'WebP- en AVIF-versies naast je bestaande JPEG- en PNG-bestanden zetten en uitserveren via <picture>. De originelen worden nooit gewijzigd.', 'pdk-theme-options' ),
			'image_sizes'             => __( 'Geregistreerde afbeeldingsmaten bekijken, aan/uit zetten en eigen maten aanmaken. Uitzetten stopt alleen nieuwe generatie — bestaande bestanden blijven staan.', 'pdk-theme-options' ),
			'oxygen_elements'         => __( 'Eigen opslaglocatie "PDK Elementen" voor Element Studio in Oxygen 6: elementen, macro\'s en presets die je in de builder maakt, komen in wp-content/uploads/pdk-theme-options/oxygen-elements/ (net als custom-functions.php) en overleven plugin- en Oxygen-updates.', 'pdk-theme-options' ),
			'css_framework'           => __( 'Fluid typografie en ruimte (Utopia-stijl, clamp en cqi), basisstijlen voor koppen en p, flow-regel en layoutklassen (section-breedte, breakout, auto-grid) als één gegenereerd CSS-bestand.', 'pdk-theme-options' ),
			'seo_health_check'        => __( 'Scant berichten en pagina’s op on-page SEO-problemen (titels, beschrijvingen, alt-teksten, koppen, dunne content, kapotte interne links), met paginascores, geplande scans en launch checks. Alleen voor beheerders. Gebruik niet tegelijk met de losse plugin SEO Health Check.', 'pdk-theme-options' ),
			'opcache'                 => __( 'Toont de live OPcache-status van de server (geheugen, hit rate, restarts, load) met een oordeel per check. Alleen lezen, alleen voor beheerders.', 'pdk-theme-options' ),
			'spam_monitor'            => __( 'Zoekt naar geïnjecteerde spamlinks, nieuwe application passwords, verdachte beheerderssessies, wijzigingen in de beheerders en onbekende pluginmappen. Dagelijkse scan met een mail bij nieuwe bevindingen, directe melding bij een nieuw application password of een geïnstalleerde plugin, en het WP-CLI-commando wp pdk-scan. Alleen detectie: er wordt niets verwijderd of geblokkeerd.', 'pdk-theme-options' ),
		];
	}
}
