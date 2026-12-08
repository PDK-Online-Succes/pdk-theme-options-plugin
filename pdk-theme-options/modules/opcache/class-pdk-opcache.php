<?php
/**
 * Module: OPcache-controle
 *
 * Alleen-lezen weergave van de live OPcache-status van de PHP-omgeving die de request afhandelt,
 * met een oordeel per check. Normatief: docs/opcache-brief.md.
 *
 * Nooit opcache_reset/invalidate/compile_file en nooit opcache_get_status( true ).
 */

defined( 'ABSPATH' ) || exit;

class PDK_OPcache {

	public function __construct( PDK_Loader $loader ) {
		// Geen hooks: de tab roept render_inline() aan, de ability roept collect() aan.
	}

	/** Meldingen per niet-ok toestand (tab én ability). */
	private static function message( string $state, string $directive = '' ): ?string {
		switch ( $state ) {
			case 'extension_missing':
				return __( 'De OPcache-extensie is niet geladen op deze server.', 'pdk-theme-options' );
			case 'disabled':
				/* translators: %s: ini-directive (opcache.enable of opcache.enable_cli) */
				return sprintf( __( 'OPcache staat uit (%s = 0).', 'pdk-theme-options' ), $directive );
			case 'unavailable':
				return __( 'De OPcache-status is niet volledig op te vragen (disable_functions, opcache.restrict_api of opcache.file_cache_only).', 'pdk-theme-options' );
		}
		return null;
	}

	/**
	 * Verzamelt en beoordeelt. Alle bronnen zijn injecteerbaar via $src (tests); zonder sleutel telt de echte bron.
	 * Geeft het object uit docs/opcache-brief.md §4.
	 */
	public static function collect( array $src = [] ): array {
		$sapi = (string) ( $src['sapi'] ?? PHP_SAPI );
		$ext  = $src['extension_loaded'] ?? extension_loaded( 'Zend OPcache' );
		$ini  = $src['ini'] ?? 'ini_get';
		$can  = $src['callable'] ?? ( is_callable( 'opcache_get_status' ) && is_callable( 'opcache_get_configuration' ) );

		$load = array_key_exists( 'load', $src ) ? $src['load'] : ( function_exists( 'sys_getloadavg' ) ? sys_getloadavg() : null );
		$load = is_array( $load ) && 3 === count( $load ) ? array_map( 'floatval', array_values( $load ) ) : null;

		$out = static fn( string $state, string $directive = '' ): array => [
			'state'   => $state,
			'message' => self::message( $state, $directive ),
			'sapi'    => $sapi,
			'opcache' => null,
			'load'    => $load,
			'checks'  => new stdClass(), // JSON {} (brief §4).
			'advice'  => null,
		];

		if ( ! $ext ) {
			return $out( 'extension_missing' );
		}

		$directive = 'cli' === $sapi ? 'opcache.enable_cli' : 'opcache.enable';
		$on        = $ini( $directive );
		if ( ! $on ) {
			return $out( 'disabled', $directive );
		}

		if ( ! $can ) {
			return $out( 'unavailable' );
		}

		$status_fn = $src['status'] ?? static fn() => opcache_get_status( false );
		$config_fn = $src['config'] ?? static fn() => opcache_get_configuration();
		$status    = @$status_fn(); // @: restrict_api geeft een warning.
		$config    = @$config_fn();
		if ( ! is_array( $status ) || ! is_array( $config )
			|| ! is_array( $status['memory_usage'] ?? null ) || ! is_array( $status['opcache_statistics'] ?? null ) ) {
			return $out( 'unavailable' );
		}
		$dirs = is_array( $config['directives'] ?? null ) ? $config['directives'] : [];

		// Alle casts op één plek.
		$mem  = $status['memory_usage'];
		$stat = $status['opcache_statistics'];
		$int  = $status['interned_strings_usage'] ?? null;

		$o = [
			'cache_full'       => (bool) ( $status['cache_full'] ?? false ),
			'memory'           => [
				'used'                => (int) ( $mem['used_memory'] ?? 0 ),
				'free'                => (int) ( $mem['free_memory'] ?? 0 ),
				'wasted_percentage'   => (float) ( $mem['current_wasted_percentage'] ?? 0 ),
			],
			'interned_strings' => is_array( $int ) ? [
				'used'        => (int) ( $int['used_memory'] ?? 0 ),
				'buffer_size' => (int) ( $int['buffer_size'] ?? 0 ),
			] : null,
			'scripts'          => [
				'num_cached_scripts' => (int) ( $stat['num_cached_scripts'] ?? 0 ),
				'num_cached_keys'    => (int) ( $stat['num_cached_keys'] ?? 0 ),
				'max_cached_keys'    => (int) ( $stat['max_cached_keys'] ?? 0 ),
			],
			'hit_rate'         => (float) ( $stat['opcache_hit_rate'] ?? 0 ),
			'hits'             => (int) ( $stat['hits'] ?? 0 ),
			'misses'           => (int) ( $stat['misses'] ?? 0 ),
			'restarts'         => [
				'oom'    => (int) ( $stat['oom_restarts'] ?? 0 ),
				'hash'   => (int) ( $stat['hash_restarts'] ?? 0 ),
				'manual' => (int) ( $stat['manual_restarts'] ?? 0 ),
			],
			'start_time'       => (int) ( $stat['start_time'] ?? 0 ),
			'settings'         => [
				'memory_consumption'      => (int) ( $dirs['opcache.memory_consumption'] ?? 0 ), // bytes
				'interned_strings_buffer' => (int) ( $dirs['opcache.interned_strings_buffer'] ?? 0 ), // MB, zoals gerapporteerd
				'max_accelerated_files'   => (int) ( $dirs['opcache.max_accelerated_files'] ?? 0 ),
				'max_wasted_percentage'   => (float) ( $dirs['opcache.max_wasted_percentage'] ?? 0 ), // fractie, zoals gerapporteerd
				'validate_timestamps'     => (bool) ( $dirs['opcache.validate_timestamps'] ?? false ),
				'revalidate_freq'         => (int) ( $dirs['opcache.revalidate_freq'] ?? 0 ),
			],
		];

		// Oordelen (U3); een noemer <= 0 geeft 'unknown'.
		$keys     = $o['scripts'];
		$consume  = $o['settings']['memory_consumption'];
		$buffer   = $o['interned_strings']['buffer_size'] ?? 0;
		$checks   = [
			'cache_full'       => $o['cache_full'] ? 'red' : 'green',
			'oom_restarts'     => $o['restarts']['oom'] > 0 ? 'red' : 'green',
			'cached_keys'      => $keys['max_cached_keys'] <= 0 ? 'unknown' : ( 100 * $keys['num_cached_keys'] >= 95 * $keys['max_cached_keys'] ? 'red' : 'green' ),
			'wasted'           => $o['memory']['wasted_percentage'] >= 5 ? 'orange' : 'green',
			'hit_rate'         => $o['hit_rate'] < 95 ? 'orange' : 'green',
			'free_memory'      => $consume <= 0 ? 'unknown' : ( 10 * $o['memory']['free'] < $consume ? 'orange' : 'green' ),
			'interned_strings' => $buffer <= 0 ? 'unknown' : ( 10 * $o['interned_strings']['used'] >= 9 * $buffer ? 'orange' : 'green' ),
			'hash_restarts'    => $o['restarts']['hash'] > 0 ? 'orange' : 'green',
		];

		return [
			'state'   => 'ok',
			'message' => null,
			'sapi'    => $sapi,
			'opcache' => $o,
			'load'    => $load,
			'checks'  => $checks,
			'advice'  => self::advise( $o ),
		];
	}

	/**
	 * Advies voor de OPcache-instellingen (brief D-OC-12). Alleen voor state ok; nooit lager dan de huidige waarde.
	 * Geeft [ 'items' => [ setting, current, recommended, change, reason ]..., 'ini' => string, 'note' => string ].
	 */
	public static function advise( array $o ): array {
		$mb       = 1048576;
		$st       = $o['settings'];
		$cur_mem  = intdiv( $st['memory_consumption'], $mb );
		$cur_int  = $st['interned_strings_buffer'];
		$int      = $o['interned_strings'];
		$keys     = $o['scripts']['num_cached_keys'];
		$items    = [];
		$add      = static function ( string $setting, int $cur, int $rec, string $reason ) use ( &$items ): void {
			$items[] = [ 'setting' => $setting, 'current' => $cur, 'recommended' => $rec, 'change' => $rec !== $cur, 'reason' => $reason ];
		};
		$fmt      = static fn( int $bytes ): string => (string) round( $bytes / 1048576, 1 );

		// Interned strings (MB).
		$rec_int = $cur_int;
		if ( $int && $int['buffer_size'] > 0 ) {
			$hot = 10 * $int['used'] >= 9 * $int['buffer_size'];
			if ( $hot ) {
				$rec_int = max( $cur_int, min( 64, max( 16, 2 * $cur_int ) ) );
			}
			$reason_int = sprintf( '%s van %s MB gebruikt (%s 90%%)', $fmt( $int['used'] ), $fmt( $int['buffer_size'] ), $hot ? '≥' : '<' );
		} else {
			$reason_int = 'Geen interned-strings-gegevens beschikbaar.';
		}

		// Geheugen (MB): gebruikt + verspild + extra interned strings mag hooguit 60% van de cache zijn.
		$need = $o['memory']['used'] + (int) ceil( $o['memory']['wasted_percentage'] / 100 * $st['memory_consumption'] ) + ( $rec_int - $cur_int ) * $mb;
		$rec_mem = 1024;
		$capped  = true;
		foreach ( [ 128, 192, 256, 384, 512, 768, 1024 ] as $step ) {
			if ( 10 * $need <= 6 * $step * $mb ) {
				$rec_mem = $step;
				$capped  = false;
				break;
			}
		}
		$reason_mem = sprintf( 'Nodig ca. %s MB (gebruikt + verspild + extra interned strings); ', $fmt( $need ) )
			. ( $capped ? 'dat is meer dan 60% van 1024 MB; 1024 MB is het hoogste advies.' : sprintf( '%d MB houdt dat onder 60%%.', $rec_mem ) );
		if ( $o['cache_full'] || $o['restarts']['oom'] > 0 ) {
			$rec_mem     = max( $rec_mem, 2 * $cur_mem );
			$reason_mem .= ' Cache was vol of herstartte door geheugen: minimaal verdubbeld.';
		}
		$rec_mem = max( $rec_mem, $cur_mem );

		// max_accelerated_files: PHP rondt af naar het volgende priemgetal uit deze tabel.
		$primes = [ 223, 463, 983, 1979, 3907, 7963, 16229, 32531, 65407, 130987, 262237, 524521, 1048793 ];
		$slots  = static function ( int $n ) use ( $primes ): int {
			foreach ( $primes as $p ) {
				if ( $p >= $n ) {
					return $p;
				}
			}
			return end( $primes );
		};
		$cur_files = $st['max_accelerated_files'];
		$rec_files = $cur_files;
		if ( $slots( $cur_files ) < 2 * $keys ) {
			$rec_files = 100000;
			foreach ( [ 10000, 20000, 30000, 60000, 100000 ] as $step ) {
				if ( $slots( $step ) >= 2 * $keys ) {
					$rec_files = $step;
					break;
				}
			}
			$rec_files = max( $rec_files, $cur_files );
		}
		$reason_files = sprintf( '%d keys gecacht; %d slots beschikbaar, ruim 2× nodig (%d).', $keys, $slots( $rec_files ), 2 * $keys );
		if ( $slots( $rec_files ) < 2 * $keys ) {
			$reason_files = sprintf( '%d keys gecacht; zelfs 100000 geeft maar %d slots (2× nodig: %d).', $keys, $slots( $rec_files ), 2 * $keys );
		}

		// revalidate_freq (s).
		$cur_freq = $st['revalidate_freq'];
		$rec_freq = $st['validate_timestamps'] && $cur_freq < 60 ? 60 : $cur_freq;
		$reason_freq = $st['validate_timestamps']
			? ( $rec_freq !== $cur_freq ? sprintf( 'Timestamps worden elke %d s gecontroleerd; 60 s scheelt veel stat-calls.', $cur_freq ) : sprintf( 'Controle elke %d s is ruim genoeg.', $cur_freq ) )
			: 'validate_timestamps staat uit; revalidate_freq doet niets.';

		$add( 'memory_consumption', $cur_mem, $rec_mem, $reason_mem );
		$add( 'interned_strings_buffer', $cur_int, $rec_int, $reason_int );
		$add( 'max_accelerated_files', $cur_files, $rec_files, $reason_files );
		$add( 'revalidate_freq', $cur_freq, $rec_freq, $reason_freq );

		$ini = implode( "\n", array_map(
			static fn( array $i ): string => 'opcache.' . $i['setting'] . '=' . $i['recommended'],
			array_values( array_filter( $items, static fn( array $i ): bool => $i['change'] ) )
		) );

		return [
			'items' => $items,
			'ini'   => $ini,
			'note'  => __( 'Waarden zonder eenheid invoeren (geheugen in MB). memory_consumption, interned_strings_buffer en max_accelerated_files zijn PHP_INI_SYSTEM: alleen via de php.ini editor in Enhance (of de php.ini van de server), niet in .user.ini; PHP moet daarna herstarten. revalidate_freq is PHP_INI_ALL en mag ook in .user.ini. Controleer na het opslaan deze tab: de nieuwe waarden moeten onder "Ingesteld" staan.', 'pdk-theme-options' ),
		];
	}

	/** Echo't de tab-HTML (zonder formulier). */
	public static function render_inline( ?array $data = null ): void {
		$d = $data ?? self::collect();

		$labels = [
			'green'   => [ __( 'Goed', 'pdk-theme-options' ), '#00a32a' ],
			'orange'  => [ __( 'Let op', 'pdk-theme-options' ), '#b26200' ],
			'red'     => [ __( 'Probleem', 'pdk-theme-options' ), '#d63638' ],
			'unknown' => [ __( 'Onbekend', 'pdk-theme-options' ), '#50575e' ],
		];
		$mb      = static fn( int $b ): string => round( $b / 1048576 ) . ' MB';
		$load    = null === $d['load']
			? __( 'niet beschikbaar', 'pdk-theme-options' )
			: implode( ' / ', array_map( static fn( $v ): string => sprintf( '%.2F', $v ), $d['load'] ) );

		echo '<div class="pdk-opcache" style="margin-top:12px;">';
		echo '<p class="description">' . esc_html( sprintf( 'PHP SAPI: %s', $d['sapi'] ) ) . '</p>';

		if ( 'ok' !== $d['state'] ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html( (string) $d['message'] ) . '</p></div>';
		} else {
			$o = $d['opcache'];
			$c = $d['checks'];

			$st   = $o['settings'];
			$dash = '–';
			$mem  = $mb( $st['memory_consumption'] );

			// [ check-id|null, label, ingesteld, huidig ]
			$rows = [
				[ 'cache_full', __( 'Cache vol', 'pdk-theme-options' ), 'memory_consumption ' . $mem, $o['cache_full'] ? __( 'ja (te klein)', 'pdk-theme-options' ) : __( 'nee', 'pdk-theme-options' ) ],
				[ 'free_memory', __( 'Geheugen vrij', 'pdk-theme-options' ), 'memory_consumption ' . $mem, $mb( $o['memory']['free'] ) . ' vrij (' . $mb( $o['memory']['used'] ) . ' gebruikt)' ],
				[ 'wasted', __( 'Verspild geheugen', 'pdk-theme-options' ), 'max_wasted_percentage ' . round( $st['max_wasted_percentage'] * 100, 2 ) . '%', round( $o['memory']['wasted_percentage'], 2 ) . '%' ],
				[ 'interned_strings', __( 'Interned strings', 'pdk-theme-options' ), 'interned_strings_buffer ' . $st['interned_strings_buffer'] . ' MB', $o['interned_strings'] ? $mb( $o['interned_strings']['used'] ) . ' gebruikt' : __( 'niet beschikbaar', 'pdk-theme-options' ) ],
				[ 'cached_keys', __( 'Gecachte keys', 'pdk-theme-options' ), 'max_accelerated_files ' . $st['max_accelerated_files'], $o['scripts']['num_cached_keys'] . ' van max ' . $o['scripts']['max_cached_keys'] . ' keys' ],
				[ 'hit_rate', __( 'Hit rate', 'pdk-theme-options' ), $dash, sprintf( '%.2F%%', $o['hit_rate'] ) . ' (' . $o['hits'] . ' hits, ' . $o['misses'] . ' misses)' ],
				[ 'oom_restarts', __( 'Restarts: geheugen vol (oom)', 'pdk-theme-options' ), 'memory_consumption ' . $mem, (string) $o['restarts']['oom'] ],
				[ 'hash_restarts', __( 'Restarts: hash', 'pdk-theme-options' ), 'max_accelerated_files ' . $st['max_accelerated_files'], (string) $o['restarts']['hash'] ],
				[ null, __( 'Revalidate', 'pdk-theme-options' ), 'validate_timestamps ' . ( $st['validate_timestamps'] ? __( 'aan', 'pdk-theme-options' ) : __( 'uit', 'pdk-theme-options' ) ) . ', freq ' . $st['revalidate_freq'] . 's', $dash ],
				[ null, __( 'Gecachte scripts', 'pdk-theme-options' ), $dash, (string) $o['scripts']['num_cached_scripts'] ],
				[ null, __( 'Restarts: handmatig', 'pdk-theme-options' ), $dash, (string) $o['restarts']['manual'] ],
				[ null, __( 'Actief sinds', 'pdk-theme-options' ), $dash, wp_date( 'Y-m-d H:i', $o['start_time'] ) ],
			];

			echo '<table class="widefat striped" style="max-width:900px;"><thead><tr><th>' . esc_html( __( 'Controle', 'pdk-theme-options' ) )
				. '</th><th>' . esc_html( __( 'Ingesteld', 'pdk-theme-options' ) ) . '</th><th>' . esc_html( __( 'Huidig', 'pdk-theme-options' ) )
				. '</th><th>' . esc_html( __( 'Oordeel', 'pdk-theme-options' ) ) . '</th></tr></thead><tbody>';
			foreach ( $rows as [ $id, $label, $set, $now ] ) {
				$cells = '<td>' . esc_html( $label ) . '</td><td>' . esc_html( $set ) . '</td><td>' . esc_html( $now ) . '</td>';
				if ( null === $id ) {
					echo '<tr>' . $cells . '<td>' . esc_html( $dash ) . '</td></tr>';
					continue;
				}
				[ $text, $color ] = $labels[ $c[ $id ] ];
				echo '<tr data-check="' . esc_attr( $id ) . '">' . $cells
					. '<td><strong style="color:' . esc_attr( $color ) . ';">' . esc_html( $text ) . '</strong></td></tr>';
			}
			echo '</tbody></table>';

			$adv = $d['advice'] ?? self::advise( $o );
			echo '<h3 class="pdk-opcache-advice">' . esc_html( __( 'Advies', 'pdk-theme-options' ) ) . '</h3>';
			if ( '' === $adv['ini'] ) {
				echo '<p>' . esc_html( __( 'De huidige instellingen zijn goed; geen wijziging nodig.', 'pdk-theme-options' ) ) . '</p>';
			} else {
				$unit = [ 'memory_consumption' => ' MB', 'interned_strings_buffer' => ' MB', 'revalidate_freq' => ' s' ];
				echo '<table class="widefat striped" style="max-width:900px;"><thead><tr><th>' . esc_html( __( 'Instelling', 'pdk-theme-options' ) )
					. '</th><th>' . esc_html( __( 'Nu', 'pdk-theme-options' ) ) . '</th><th>' . esc_html( __( 'Advies', 'pdk-theme-options' ) )
					. '</th><th>' . esc_html( __( 'Waarom', 'pdk-theme-options' ) ) . '</th></tr></thead><tbody>';
				foreach ( $adv['items'] as $i ) {
					$u  = $unit[ $i['setting'] ] ?? '';
					$tr = $i['change'] ? ' style="font-weight:600;"' : '';
					echo '<tr data-advice="' . esc_attr( $i['setting'] ) . '"' . $tr . '><td>' . esc_html( $i['setting'] ) . '</td><td>' . esc_html( $i['current'] . $u )
						. '</td><td>' . esc_html( $i['recommended'] . $u ) . '</td><td>' . esc_html( $i['reason'] ) . '</td></tr>';
				}
				echo '</tbody></table>';
				// Enhance: php.ini editor → Add directive vraagt directive en waarde apart.
				echo '<p>' . esc_html( __( 'Invoeren in Enhance: php.ini editor van de website, per regel "Add directive":', 'pdk-theme-options' ) ) . '</p>';
				echo '<table class="widefat striped pdk-opcache-ini" style="max-width:520px;"><thead><tr><th>' . esc_html( __( 'Directive', 'pdk-theme-options' ) )
					. '</th><th>' . esc_html( __( 'Settings', 'pdk-theme-options' ) ) . '</th></tr></thead><tbody>';
				foreach ( $adv['items'] as $i ) {
					if ( $i['change'] ) {
						echo '<tr><td><code style="user-select:all;">' . esc_html( 'opcache.' . $i['setting'] ) . '</code></td><td><code style="user-select:all;">'
							. esc_html( (string) $i['recommended'] ) . '</code></td></tr>';
					}
				}
				echo '</tbody></table>';
				echo '<p class="description">' . esc_html( $adv['note'] ) . '</p>';
			}
		}

		echo '<p>' . esc_html( __( 'Load (1 / 5 / 15 min):', 'pdk-theme-options' ) ) . ' ' . esc_html( $load ) . '</p>';
		echo '</div>';
	}
}
