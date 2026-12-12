<?php
/**
 * Asserts the expected post-fix evidence for each regression scenario.
 *
 * Every closure receives the harness state dumped by wp-stubs.php plus the
 * child's stdout/stderr/exit code, and returns [bool $passed, string $detail].
 *
 * @package git-remote-updater
 */

/**
 * Collect recorded request URLs.
 *
 * @param array $state Harness state.
 *
 * @return string[]
 */
function poc_urls( $state ) {
	return isset( $state['http'] ) ? array_column( $state['http'], 'url' ) : [];
}

/**
 * Collect configured site URLs from the option.
 *
 * @param array $state Harness state.
 *
 * @return string[]
 */
function poc_option_sites( $state ) {
	return isset( $state['options']['git_remote_updater'] )
		? array_column( $state['options']['git_remote_updater'], 'site' )
		: [];
}

return [

	'sr01_nonce_only_authz' => function ( $state ) {
		$sites = poc_option_sites( $state );
		$caps  = isset( $state['cap_checks'] ) ? $state['cap_checks'] : [];
		$class = isset( $state['exception']['class'] ) ? $state['exception']['class'] : '';
		$ok    = 2 === count( $sites )
			&& in_array( 'manage_options', $caps, true )
			&& 'PocWpDie' === $class;

		return [
			$ok,
			$ok
				? 'low-privilege user with a nonce was rejected (403) and nothing changed'
				: 'expected rejection with no write; sites=' . json_encode( $sites )
					. ' caps=' . json_encode( $caps ) . ' exception=' . $class,
		];
	},

	'sr01_admin_allowed' => function ( $state ) {
		$sites = poc_option_sites( $state );
		$caps  = isset( $state['cap_checks'] ) ? $state['cap_checks'] : [];
		$ok    = [ 'https://b.example' ] === $sites
			&& in_array( 'manage_options', $caps, true )
			&& empty( $state['exception'] );

		return [
			$ok,
			$ok
				? 'capable user can still delete a site (positive control)'
				: 'admin path regressed; sites=' . json_encode( $sites ) . ' exception=' . json_encode( $state['exception'] ),
		];
	},

	'sr02_restful_start_ssrf' => function ( $state ) {
		$urls = poc_urls( $state );
		$ok   = ! empty( $urls );
		foreach ( $urls as $url ) {
			if ( 0 !== strpos( $url, 'https://victim.example/' ) || false !== strpos( $url, '169.254.169.254' ) ) {
				$ok = false;
			}
		}

		return [
			$ok,
			$ok
				? 'webhook stayed on the configured host: ' . implode( ', ', $urls )
				: 'unexpected outbound URL(s): ' . json_encode( $urls ),
		];
	},

	'sr03_namespace_injection' => function ( $state ) {
		$urls      = poc_urls( $state );
		$repos_url = isset( $urls[1] ) ? $urls[1] : '';
		$ok        = count( $urls ) >= 2
			&& false !== strpos( $repos_url, '/wp-json/github-updater/v1/repos' )
			&& false !== strpos( $repos_url, 'key=secretkey' )
			&& false === strpos( $repos_url, '../../evil' );

		return [
			$ok,
			$ok
				? 'hostile namespace fell back to github-updater/v1: ' . $repos_url
				: 'unexpected repos URL: ' . $repos_url,
		];
	},

	'sr04_ref_propagation' => function ( $state ) {
		$endpoint = isset( $state['notes']['endpoint'] ) ? $state['notes']['endpoint'] : null;
		$ok       = '' === $endpoint || null === $endpoint;

		return [
			$ok,
			$ok
				? 'hostile branch ref produced no webhook (skipped)'
				: 'hostile ref still produced an endpoint: ' . $endpoint,
		];
	},

	'sr05_unbounded_retry' => function ( $state ) {
		$calls = isset( $state['http'] ) ? count( $state['http'] ) : 0;
		$ok    = 3 === $calls && empty( $state['exception'] );

		return [
			$ok,
			$ok
				? 'failing webhook retried exactly 3 times, then gave up'
				: 'expected exactly 3 attempts; calls=' . $calls . ' exception=' . json_encode( $state['exception'] ),
		];
	},

	'sr06_unescaped_output' => function ( $state ) {
		$default = isset( $state['notes']['column_default_site'] ) ? $state['notes']['column_default_site'] : '';
		$custom  = isset( $state['notes']['column_site'] ) ? $state['notes']['column_site'] : '';
		$ok      = false !== strpos( $default, '&lt;img' )
			&& false === strpos( $default, '<img' )
			&& false !== strpos( $custom, '&lt;img' )
			&& false === strpos( $custom, '<img' );

		return [
			$ok,
			$ok
				? 'list-table columns encode stored markup'
				: 'expected encoded output; default=' . $default . ' custom=' . $custom,
		];
	},

	'sr07_plaintext_key' => function ( $state ) {
		$masked = isset( $state['notes']['column_api_key'] ) ? $state['notes']['column_api_key'] : '';
		$stored = isset( $state['notes']['stored_api_key'] ) ? $state['notes']['stored_api_key'] : '';
		$ok     = 'abc-key' !== $masked
			&& false === strpos( $masked, 'abc-key' )
			&& false !== strpos( $masked, '-key' )
			&& 'abc-key' === $stored
			&& in_array( 'api_key', isset( $state['notes']['columns'] ) ? $state['notes']['columns'] : [], true );

		return [
			$ok,
			$ok
				? 'REST API key masked in the UI (still stored plaintext, documented residual)'
				: 'unexpected key rendering: masked=' . $masked . ' stored=' . $stored,
		];
	},

	'sr08_stale_transient' => function ( $state ) {
		$sites = poc_option_sites( $state );
		sort( $sites );
		$deleted = isset( $state['deleted_transients'] ) ? $state['deleted_transients'] : [];
		$ok      = [ 'https://b.example', 'https://c.example' ] === $sites
			&& in_array( 'git_remote_updater_repo_data', $deleted, true )
			&& ! isset( $state['transients']['git_remote_updater_repo_data'] );

		return [
			$ok,
			$ok
				? 'site add + delete invalidated the repo transient'
				: 'unexpected state: sites=' . json_encode( $sites ) . ' deleted=' . json_encode( $deleted ),
		];
	},

	'sr10_array_typeerror' => function ( $state ) {
		$marks = isset( $state['marks'] ) ? $state['marks'] : [];
		$error_mark = false;
		foreach ( $marks as $mark ) {
			if ( false !== strpos( $mark, 'git_remote_updater_error=invalid_site' ) ) {
				$error_mark = true;
			}
		}
		$ok = empty( $state['exception'] )
			&& empty( poc_option_sites( $state ) )
			&& $error_mark;

		return [
			$ok,
			$ok
				? 'array-shaped site input was rejected cleanly (no TypeError, no write)'
				: 'unexpected state: exception=' . json_encode( $state['exception'] )
					. ' sites=' . json_encode( poc_option_sites( $state ) ),
		];
	},

	'sr11_http_local_allowed' => function ( $state ) {
		$sites   = poc_option_sites( $state );
		$deleted = isset( $state['deleted_transients'] ) ? $state['deleted_transients'] : [];
		$ok      = [ 'http://localhost:8080' ] === $sites
			&& in_array( 'git_remote_updater_repo_data', $deleted, true )
			&& empty( $state['exception'] );

		return [
			$ok,
			$ok
				? 'local HTTP site saved and cache invalidated'
				: 'unexpected state: sites=' . json_encode( $sites ) . ' deleted=' . json_encode( $deleted ),
		];
	},

	'sr11_http_public_rejected' => function ( $state ) {
		$error_mark = false;
		foreach ( isset( $state['marks'] ) ? $state['marks'] : [] as $mark ) {
			if ( false !== strpos( $mark, 'git_remote_updater_error=invalid_site' ) ) {
				$error_mark = true;
			}
		}
		$ok = empty( poc_option_sites( $state ) ) && $error_mark;

		return [
			$ok,
			$ok
				? 'public HTTP site rejected with an error notice'
				: 'unexpected state: sites=' . json_encode( poc_option_sites( $state ) ),
		];
	},

	'sr12_local_endpoint_scheme' => function ( $state ) {
		$endpoint = isset( $state['notes']['endpoint'] ) ? $state['notes']['endpoint'] : '';
		$ok       = 0 === strpos( $endpoint, 'http://127.0.0.1:8080/wp-json/git-updater/v1/update?' )
			&& false === strpos( $endpoint, 'attacker.example' )
			&& false !== strpos( $endpoint, 'override=1' );

		return [
			$ok,
			$ok
				? 'local endpoint kept http://127.0.0.1:8080 and ignored the remote host'
				: 'unexpected endpoint: ' . $endpoint,
		];
	},

	'sr12_metadata_rejected' => function ( $state ) {
		$allowed = isset( $state['notes']['allowed'] ) ? $state['notes']['allowed'] : [];
		$ok      = false === ( $allowed['metadata'] ?? null )
			&& true === ( $allowed['loopback'] ?? null )
			&& true === ( $allowed['private'] ?? null )
			&& true === ( $allowed['test'] ?? null )
			&& false === ( $allowed['public'] ?? null )
			&& true === ( $allowed['https'] ?? null )
			&& true === ( $allowed['ipv6_loopback'] ?? null )
			&& true === ( $allowed['ipv6_ula'] ?? null )
			&& false === ( $allowed['lookalike'] ?? null )
			&& false === ( $allowed['public_172'] ?? null );

		return [
			$ok,
			$ok
				? 'local-host allowlist accepts loopback/private/test and rejects metadata/public/plain HTTP'
				: 'unexpected allowlist: ' . json_encode( $allowed ),
		];
	},

];
