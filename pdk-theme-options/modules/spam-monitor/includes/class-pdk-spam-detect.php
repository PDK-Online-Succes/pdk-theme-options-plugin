<?php
/**
 * Spam-monitor: detectie zonder WordPress-afhankelijkheden (alleen statische methodes).
 * Normatief: docs/spam-monitor-brief.md §3 en D-SM-13/14.
 */

defined( 'ABSPATH' ) || exit;

class PDK_Spam_Detect {

	const GAMBLING = '/casino|(?<![a-z])bets?(?![a-z])|betting|free.?spins|no.?deposit|gokken|cruks|aams|fruitmachine|poker|roulette|blackjack|bookmaker|online.?slots?|slots?.?online/i';

	// Bots uit het incident van 2026-12, scripttools en sterk verouderde browsers (Firefox < 95, Chrome < 110).
	const BAD_UA = '/mdg-wp-|seosupertool|python-requests|curl\/|wget|go-http-client|firefox\/(?:[1-8]?\d|9[0-4])\.|chrome\/(?:[1-9]?\d|10\d)\./i';

	const WWW         = '/^www\./';
	const LINK        = '/<a\b[^>]*?\bhref\s*=\s*(["\'])(https?:\/\/[^"\']+)\1[^>]*>(.*?)<\/a>/is';
	const OFFSCREEN   = '/(?:^|;)(?:left|top):-?\d{4,}px/';
	const HIDDEN      = '/(?:^|;)(?:(?:left|top|text-indent):-\d{3,}px|display:none|visibility:hidden|(?:font-size|opacity|height|width):0(?:px|em|rem|\.0+)?(?:;|!|$))/';
	const MARKER      = '/sst-link-[0-9a-f]{8}/i';
	const ELEMENT     = '/<(\w+)\b[^>]*?\bstyle\s*=\s*(["\'])(.*?)\2[^>]*>.*?<\/\1>/is';
	const PROBE       = '/https?:\/\/[a-z0-9.-]+\.local\b[^"\'\s<]*/i';

	/** Staart van een Application password-regel: last_used en last_ip tellen niet mee in de hash (D-SM-13). */
	const HASH_SUFFIX = '/, laatst gebruikt (?:\d{4}-\d{2}-\d{2} \d{2}:\d{2}|nooit) vanaf [^\s)]*\)$/';

	/** Voorfilter voor post_content (OR). Sluitend: elke hit bevat sst-link-, href (vereist door LINK) of .local (D-SM-14). */
	const LIKES = [ '%sst-link-%', '%.local%', '%href%' ];

	/** Host in kleine letters, zonder www. */
	private static function host( string $url ): string {
		return (string) preg_replace( self::WWW, '', strtolower( (string) parse_url( $url, PHP_URL_HOST ) ) );
	}

	/** Externe links in $html als lijst van [ url, ankertekst ]. */
	private static function external_links( string $html, string $home_host ): array {
		$home = self::host( 'http://' . $home_host );
		$out  = [];
		if ( preg_match_all( self::LINK, $html, $m, PREG_SET_ORDER ) ) {
			foreach ( $m as $a ) {
				$host = self::host( $a[2] );
				if ( '' === $host || $host === $home || str_ends_with( $host, '.' . $home ) ) {
					continue;
				}
				$out[] = [ $a[2], trim( strip_tags( $a[3] ) ) ];
			}
		}
		return $out;
	}

	/** True als een inline style een element voor bezoekers verbergt. */
	private static function style_is_hidden( string $style ): bool {
		$s = strtolower( (string) preg_replace( '/\s+/', '', html_entity_decode( $style ) ) );
		// Buiten beeld geplaatst, zoals de sst-link-injectie: position:absolute;left:7705px;top:7705px.
		if ( str_contains( $s, 'position:absolute' ) && preg_match( self::OFFSCREEN, $s ) ) {
			return true;
		}
		return 1 === preg_match( self::HIDDEN, $s );
	}

	public static function session_suspicious( array $session, array $trusted ): bool {
		$ip = (string) ( $session['ip'] ?? '' );
		$ua = (string) ( $session['ua'] ?? '' );
		return 1 === preg_match( self::BAD_UA, $ua ) || ( [] !== $trusted && ! in_array( $ip, $trusted, true ) );
	}

	/** Scant HTML op geïnjecteerde spam. Geeft een lijst met unieke bevindingen (leeg = schoon). */
	public static function scan_html( string $html, string $home_host ): array {
		$hits = [];

		if ( preg_match_all( self::MARKER, $html, $m ) ) {
			$hits[] = 'sst-link-marker: ' . implode( ', ', array_unique( $m[0] ) );
		}

		// Element met verbergende inline style dat een externe link bevat (of zelf de link is).
		// ponytail: regex in plaats van een HTML-parser; geneste gelijke tags kunnen gemist worden.
		if ( preg_match_all( self::ELEMENT, $html, $els, PREG_SET_ORDER ) ) {
			foreach ( $els as $el ) {
				if ( ! self::style_is_hidden( $el[3] ) ) {
					continue;
				}
				foreach ( self::external_links( $el[0], $home_host ) as [ $url, $anchor ] ) {
					$hits[] = "verborgen link: {$url} ({$anchor})";
				}
			}
		}

		foreach ( self::external_links( $html, $home_host ) as [ $url, $anchor ] ) {
			if ( preg_match( self::GAMBLING, $url . ' ' . $anchor ) ) {
				$hits[] = "gokterm in link: {$url} ({$anchor})";
			}
		}

		// Testlinks waarmee de aanvaller controleert of de injectie werkt.
		if ( preg_match_all( self::PROBE, $html, $m ) ) {
			$hits[] = 'probe-link: ' . implode( ', ', array_unique( $m[0] ) );
		}

		return array_values( array_unique( $hits ) );
	}

	/** Hash-sleutel van een bevinding: alleen bij Application password-regels vervalt de last_used/last_ip-staart. */
	public static function hash_key( string $line ): string {
		if ( ! str_starts_with( $line, 'Application password "' ) ) {
			return $line;
		}
		return (string) preg_replace( self::HASH_SUFFIX, ')', $line, 1 );
	}
}
