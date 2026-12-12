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
 * Class Webhooks
 */
trait Webhooks {
	/**
	 * Holds data for sites.
	 *
	 * @var \stdClass
	 */
	public $sites;

	/**
	 * Holds data for repositories.
	 *
	 * @var array
	 */
	public $repos;

	/**
	 * Holds data for webhooks.
	 *
	 * @var array
	 */
	public $all_webhooks;

	/**
	 * Start processing JSON for webhooks.
	 *
	 * @return void
	 */
	final public function init() {
		$options = get_site_option( 'git_remote_updater', [] );
		$config  = $this->process_options( $options );
		$config  = $this->get_site_data( $config );
		$this->get_webhooks( $config );
		$this->get_all_webhooks();
	}

	/**
	 * Process options for config object.
	 *
	 * @param array $options Site options.
	 *
	 * @return \stdClass
	 */
	private function process_options( $options ) {
		$config = [];

		foreach ( $options as $option ) {
			$site                     = new \stdClass();
			$site->site               = new \stdClass();
			$site->site->host         = $option['site'];
			$site->site->rest_api_key = $option['api_key'];
			$config[]                 = $site;
		}

		return (object) $config;
	}

	/**
	 * Get remote REST namespace.
	 *
	 * @param string $site    Site URL.
	 * @param string $api_key REST API key.
	 *
	 * @return string
	 */
	private function get_namespace( $site, $api_key ) {
		$namespace = 'git-updater';
		$route     = 'namespace';
		$url       = "$site/wp-json/$namespace/$route";
		$url       = \add_query_arg( 'key', $api_key, $url );
		$response  = wp_remote_get( $url, [ 'redirection' => 0 ] );
		$code      = wp_remote_retrieve_response_code( $response );
		if ( 200 === $code ) {
			$response = wp_remote_retrieve_body( $response );
			$response = json_decode( $response );
		}
		$namespace = is_object( $response ) && isset( $response->namespace ) && is_string( $response->namespace )
			? $response->namespace
			: 'github-updater/v1';

		if ( ! $this->is_valid_namespace( $namespace ) ) {
			$namespace = 'github-updater/v1';
		}

		return $namespace;
	}

	/**
	 * Validate a remote-supplied REST namespace.
	 *
	 * @param string $candidate Namespace candidate.
	 *
	 * @return bool
	 */
	private function is_valid_namespace( $candidate ) {
		return is_string( $candidate )
			&& '' !== $candidate
			&& preg_match( '#^[A-Za-z0-9._/-]+$#', $candidate )
			&& false === strpos( $candidate, '..' )
			&& '/' !== substr( $candidate, 0, 1 )
			&& '/' !== substr( $candidate, -1 );
	}

	/**
	 * Get remote site repo data via REST API endpoint.
	 *
	 * @param \stdClass $config Parsed JSON file created from Git Updater.
	 *
	 * @return \stdClass
	 */
	final public function get_site_data( \stdClass $config ) {
		$json    = get_site_transient( 'git_remote_updater_repo_data' );
		$message = null;

		if ( ! $json ) {
			$json = [];
			foreach ( $config as $sites ) {
				$host = $sites->site->host;
				if ( ! Site_Url::is_allowed( $host ) ) {
					$message[] = "{$host}: Site URL must use HTTPS or HTTP on a local host.";
					continue;
				}

				$namespace       = $this->get_namespace( $host, $sites->site->rest_api_key );
				$namespace_route = "$namespace/repos";

				$rest_url = $host . '/wp-json/' . $namespace_route;
				$rest_url = add_query_arg( [ 'key' => $sites->site->rest_api_key ], $rest_url );
				$response = wp_remote_get( $rest_url, [ 'redirection' => 0 ] );
				if ( is_wp_error( $response ) ) {
					$message[] = "{$host}: {$response->get_error_message()}";
					continue;
				}
				$code = wp_remote_retrieve_response_code( $response );
				if ( 200 !== $code ) {
					continue;
				}
				$response = wp_remote_retrieve_body( $response );
				$response = json_decode( $response );

				if ( is_object( $response ) && \property_exists( $response, 'error' ) ) {
					$message[] = "{$host}: {$response->error}";
					continue;
				}

				$json[ $host ] = $response;
			}
			/**
			 * Filter to add slugs to be removed from updating.
			 *
			 * @since 0.3.6
			 *
			 * @param array $remove_slugs Array of slugs to remove from site data.
			 */
			$remove_slugs = apply_filters( 'git_remote_updater_remove_site_data', [] );
			if ( ! empty( $remove_slugs ) ) {
				$json = $this->remove_slugs_from_json( $json, $remove_slugs );
			}

			/**
			 * Filter the transient timeout.
			 * Useful for testing. Default is 600 seconds.
			 *
			 * @since 0.4.7
			 * @return int
			 */
			$timeout = apply_filters( 'git_remote_updater_repo_transient_timeout', 600 );
			set_site_transient( 'git_remote_updater_repo_data', $json, $timeout );

			// Display error feedback.
			if ( null !== $message ) {
				echo '<div class="error notice is-dismissible"><p>';
				foreach ( $message as $feedback ) {
					echo esc_html( $feedback ) . '<br>';
				}
				echo '</p></div>';
			}
		}

		return (object) $json;
	}

	/**
	 * Create array of webhooks (supports multiple instances).
	 *
	 * @param \stdClass $config JSON config as string.
	 *
	 * @return void
	 */
	final public function get_webhooks( \stdClass $config ) {
		$parsed_sites = [];
		$repos        = [];
		foreach ( $config as $configured_site => $sites ) {
			if ( empty( $sites ) ) {
				continue;
			}
			foreach ( $sites as $site ) {
				if ( ! is_object( $site ) || ! isset( $site->slugs ) || ! is_array( $site->slugs ) ) {
					continue;
				}
				foreach ( $site->slugs as $repo ) {
					$repo_sites = [];
					$url        = [];

					$endpoint = $this->get_endpoint( $site, $repo, (string) $configured_site );
					if ( '' === $endpoint ) {
						continue;
					}

					$parsed_sites[ $configured_site ][ $repo->type ][ $repo->slug ] = $endpoint;

					$repos[ $repo->slug ] = [
						'slug' => $repo->slug,
						'type' => $repo->type,
						'url'  => $endpoint,
					];

					$url   = isset( $this->repos[ $repo->slug ]['urls'] ) ? $this->repos[ $repo->slug ]['urls'] : [];
					$url[] = $endpoint;

					$repo_sites   = isset( $this->repos[ $repo->slug ]['sites'] ) ? $this->repos[ $repo->slug ]['sites'] : [];
					$repo_sites[] = $configured_site;
					$repo_sites   = array_unique( $repo_sites );

					$repos[ $repo->slug ]['urls']  = $url;
					$repos[ $repo->slug ]['sites'] = isset( $repos[ $repo->slug ]['sites'] ) ? array_merge( $repos[ $repo->slug ]['sites'], $repo_sites ) : $repo_sites;
				}
				$parsed_sites = array_merge( (array) $this->sites, $parsed_sites );
				$repos        = array_merge( (array) $this->repos, $repos );
			}
			$this->sites = $parsed_sites;
			$this->repos = $repos;
		}
	}

	/**
	 * Get RESTful endpoint pinned to the configured site.
	 *
	 * @param \stdClass $site            Object of site.
	 * @param \stdClass $repo            Object of repo.
	 * @param string    $configured_site Configured site URL.
	 *
	 * @return string $endpoint
	 */
	private function get_endpoint( $site, $repo, $configured_site ) {
		$restful_start = isset( $site->restful_start ) && is_string( $site->restful_start ) ? $site->restful_start : '';
		$endpoint      = $this->rebuild_endpoint( $configured_site, $restful_start );
		if ( '' === $endpoint ) {
			return '';
		}

		$type = isset( $repo->type ) ? (string) $repo->type : '';
		$slug = isset( $repo->slug ) ? (string) $repo->slug : '';
		if ( ! in_array( $type, [ 'plugin', 'theme' ], true ) || ! $this->is_valid_slug( $slug ) ) {
			return '';
		}

		$endpoint = add_query_arg( $type, $slug, $endpoint );

		if ( isset( $repo->branch ) ) {
			$branch = (string) $repo->branch;
			if ( ! $this->is_valid_ref( $branch ) ) {
				return '';
			}
			$endpoint = add_query_arg( 'branch', $branch, $endpoint );
		}

		if ( isset( $repo->branch, $repo->primary_branch, $repo->tag )
			&& $repo->primary_branch === $repo->branch
			&& $repo->tag
		) {
			$tag = (string) $repo->tag;
			if ( ! $this->is_valid_ref( $tag ) ) {
				return '';
			}
			$endpoint = remove_query_arg( 'branch', $endpoint );
			$endpoint = add_query_arg( 'tag', $tag, $endpoint );
		}

		$endpoint = add_query_arg( 'override', true, $endpoint );

		return $endpoint;
	}

	/**
	 * Rebuild a remote endpoint on the configured site's scheme, host and port.
	 *
	 * @param string $configured_site Configured site URL.
	 * @param string $restful_start   Remote-supplied webhook base.
	 *
	 * @return string
	 */
	private function rebuild_endpoint( $configured_site, $restful_start ) {
		$base = wp_parse_url( $configured_site );
		if ( ! is_array( $base ) || ! Site_Url::is_allowed( $configured_site ) ) {
			return '';
		}

		$remote = wp_parse_url( $restful_start );
		if ( ! is_array( $remote ) || empty( $remote['path'] ) ) {
			return '';
		}

		$path = (string) $remote['path'];
		if ( false !== strpos( $path, '\\' )
			|| preg_match( '/[\x00-\x1F\x7F]/', $path )
			|| preg_match( '#(^|/)\.\.(/|$)#', $path )
		) {
			return '';
		}

		$scheme = strtolower( $base['scheme'] );
		$host   = $base['host'];
		if ( false !== strpos( $host, ':' ) && '[' !== $host[0] ) {
			$host = '[' . $host . ']';
		}

		$default_port = 'https' === $scheme ? 443 : 80;
		if ( isset( $base['port'] ) && (int) $base['port'] !== $default_port ) {
			$host .= ':' . (int) $base['port'];
		}

		$endpoint = $scheme . '://' . $host . $path;
		if ( isset( $remote['query'] ) && '' !== $remote['query'] ) {
			$endpoint .= '?' . $remote['query'];
		}

		return $endpoint;
	}

	/**
	 * Validate a repository slug.
	 *
	 * @param string $slug Slug.
	 *
	 * @return bool
	 */
	private function is_valid_slug( $slug ) {
		return is_string( $slug )
			&& '' !== $slug
			&& preg_match( '/^[A-Za-z0-9_][A-Za-z0-9._-]*$/', $slug )
			&& false === strpos( $slug, '..' );
	}

	/**
	 * Validate a branch or tag name before it is relayed to a remote site.
	 *
	 * @param string $ref Branch or tag.
	 *
	 * @return bool
	 */
	private function is_valid_ref( $ref ) {
		if ( ! is_string( $ref ) || '' === $ref || '-' === $ref[0] ) {
			return false;
		}

		if ( preg_match( '#[\s\x00-\x1F\x7F~^:?*\[\\\\{}]#', $ref ) ) {
			return false;
		}

		if ( false !== strpos( $ref, '..' ) || false !== strpos( $ref, '//' ) ) {
			return false;
		}

		return '.' !== substr( $ref, -1 ) && '/' !== substr( $ref, -1 );
	}

	/**
	 * Parse the webhooks.
	 *
	 * @return void
	 */
	final public function get_all_webhooks() {
		$all_webhooks = null;
		foreach ( (array) $this->sites as $site => $repos ) {
			foreach ( $repos as $repo ) {
				foreach ( $repo as $url ) {
					$all_webhooks[ $site ][] = $url;
				}
			}
		}

		$this->all_webhooks = $all_webhooks;
	}

	/**
	 * Filter JSON data to remove specific slugs from updating.
	 *
	 * @param array $json         Array of sites data.
	 * @param array $remove_slugs Array of slugs to remove from updating.
	 *
	 * @return array
	 */
	private function remove_slugs_from_json( $json, $remove_slugs ) {
		if ( ! $json ) {
			return false;
		}
		foreach ( $json as $sites ) {
			if ( is_object( $sites ) && \property_exists( $sites, 'sites' ) ) {
				foreach ( $sites->sites->slugs as $key => $slug ) {
					if ( in_array( $slug->slug, $remove_slugs, true ) ) {
						unset( $sites->sites->slugs[ $key ] );
					}
				}
			}
		}

		return $json;
	}
}
