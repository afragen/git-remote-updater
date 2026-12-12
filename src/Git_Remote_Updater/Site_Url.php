<?php
/**
 * Git Remote Updater
 *
 * @author  Andy Fragen
 * @license MIT
 * @link    https://github.com/afragen/git-remote-updater
 * @package git-remote-updater
 */

namespace Fragen\Git_Remote_Updater;

/*
 * Exit if called directly.
 * PHP version check and exit.
 */
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Class Site_Url
 *
 * Validates configured site URLs. HTTPS is required except for local and
 * private-network development sites, where HTTP is permitted.
 */
class Site_Url {

	/**
	 * Whether a configured site URL is acceptable.
	 *
	 * @param string $url Site URL.
	 *
	 * @return bool
	 */
	public static function is_allowed( $url ) {
		if ( ! is_string( $url ) || '' === $url ) {
			return false;
		}

		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts )
			|| empty( $parts['scheme'] )
			|| empty( $parts['host'] )
		) {
			return false;
		}

		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['query'] ) || isset( $parts['fragment'] ) ) {
			return false;
		}

		$scheme = strtolower( $parts['scheme'] );
		if ( 'https' === $scheme ) {
			return true;
		}
		if ( 'http' === $scheme ) {
			return self::is_local_host( $parts['host'] );
		}

		return false;
	}

	/**
	 * Whether a host is local or on a private network.
	 *
	 * Classification is by literal host name; DNS is not resolved.
	 *
	 * @param string $host Host.
	 *
	 * @return bool
	 */
	public static function is_local_host( $host ) {
		$host = strtolower( rtrim( (string) $host, '.' ) );
		if ( '' === $host ) {
			return false;
		}

		if ( 'localhost' === $host || self::ends_with( $host, '.localhost' ) ) {
			return true;
		}

		foreach ( [ '.test', '.local', '.internal', '.home.arpa' ] as $suffix ) {
			if ( self::ends_with( $host, $suffix ) ) {
				return true;
			}
		}

		$ip = trim( $host, '[]' );

		if ( filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
			$long = ip2long( $ip );
			if ( false === $long ) {
				return false;
			}

			return 0x7F000000 === ( $long & 0xFF000000 ) // 127.0.0.0/8.
				|| 0x0A000000 === ( $long & 0xFF000000 ) // 10.0.0.0/8.
				|| 0xAC100000 === ( $long & 0xFFF00000 ) // 172.16.0.0/12.
				|| 0xC0A80000 === ( $long & 0xFFFF0000 ); // 192.168.0.0/16.
		}

		if ( filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
			if ( '::1' === $ip ) {
				return true;
			}

			$binary = inet_pton( $ip );
			if ( false === $binary ) {
				return false;
			}

			return 0xFC === ( ord( $binary[0] ) & 0xFE ); // fc00::/7.
		}

		return false;
	}

	/**
	 * Whether a string ends with a suffix.
	 *
	 * @param string $haystack Haystack.
	 * @param string $needle   Needle.
	 *
	 * @return bool
	 */
	private static function ends_with( $haystack, $needle ) {
		$length = strlen( $needle );

		return $length <= strlen( $haystack ) && substr( $haystack, -$length ) === $needle;
	}
}
