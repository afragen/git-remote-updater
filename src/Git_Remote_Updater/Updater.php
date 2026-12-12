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
 * Class Updater
 */
class Updater {
	use Webhooks;

	/**
	 * Use wp_remote_get() on individual webhooks.
	 *
	 * @return void
	 */
	public function update() {
		if ( ! isset( $_POST['git_remote_updater_nonce'] ) ) {
			return;
		}

		if ( ! current_user_can( Settings::required_capability() ) ) {
			wp_die(
				esc_html__( 'Sorry, you are not allowed to do that.', 'git-remote-updater' ),
				'',
				[ 'response' => 403 ]
			);
		}

		check_admin_referer( 'git_remote_updater_nonce', 'git_remote_updater_nonce' );

		$this->init();
		$message  = null;
		$webhooks = [];
		$update   = array_search( 'Update', $_POST, true );
		if ( ! is_string( $update ) ) {
			( new Settings() )->redirect();
			return;
		}

		$type   = false !== strpos( $update, 'plugin_' ) ? 'plugin' : null;
		$type   = false !== strpos( $update, 'theme_' ) ? 'theme' : $type;
		$update = 'plugin' === $type ? str_replace( 'plugin_', '', $update ) : $update;
		$update = 'theme' === $type ? str_replace( 'theme_', '', $update ) : $update;
		$site   = null === $type ? str_replace( '_', '.', $update ) : null;

		if ( null !== $site ) {
			$webhooks = isset( $this->all_webhooks[ $site ] ) && is_array( $this->all_webhooks[ $site ] )
				? $this->all_webhooks[ $site ]
				: [];
		} else {
			$urls     = isset( $this->repos[ $update ]['urls'] ) ? $this->repos[ $update ]['urls'] : [];
			$webhooks = is_array( $urls ) ? $urls : [];
		}

		$max_attempts = apply_filters( 'git_remote_updater_webhook_attempts', 3 );
		$max_attempts = is_numeric( $max_attempts ) ? (int) $max_attempts : 3;
		$max_attempts = max( 1, min( 5, $max_attempts ) );

		foreach ( $webhooks as $webhook ) {
			if ( ! is_string( $webhook ) || '' === $webhook ) {
				continue;
			}
			$args     = [
				'timeout'     => 10,
				'redirection' => 0,
			];
			$response = null;
			for ( $attempt = 0; $attempt < $max_attempts; $attempt++ ) {
				$response = wp_remote_get( $webhook, $args );
				if ( ! is_wp_error( $response ) ) {
					break;
				}
			}
			$message[] = $this->parse_response( $response, $webhook );
		}
		if ( null !== $message ) {
			set_site_transient( 'git_remote_updater_feedback', $message, 10 );
		}
		( new Settings() )->redirect();
	}

	/**
	 * Parse wp_remote_get() response for feedback reporting.
	 *
	 * @param array|\WP_Error $response JSON response to wp_remote_get().
	 * @param string          $webhook  URL of webhook.
	 *
	 * @return array $message
	 */
	private function parse_response( $response, $webhook ) {
		$message = [];
		$parsed  = wp_parse_url( $webhook );
		$site    = is_array( $parsed ) && isset( $parsed['host'] ) ? $parsed['host'] : '';
		$query   = is_array( $parsed ) && isset( $parsed['query'] ) ? $parsed['query'] : '';
		$args    = [];
		parse_str( $query, $args );
		$repo = '';
		if ( isset( $args['plugin'] ) && is_scalar( $args['plugin'] ) ) {
			$repo = (string) $args['plugin'];
		} elseif ( isset( $args['theme'] ) && is_scalar( $args['theme'] ) ) {
			$repo = (string) $args['theme'];
		}

		if ( is_wp_error( $response ) ) {
			$error     = $response->errors;
			$message[] = isset( $error['http_request_failed'] ) ? 'WP_Error - ' . $error['http_request_failed'][0] : '';
		} else {
			$body    = wp_remote_retrieve_body( $response );
			$data    = json_decode( $body, true );
			$message = isset( $data['data']['messages'] ) && is_array( $data['data']['messages'] ) ? $data['data']['messages'] : [];
			$code    = isset( $response['response']['code'] ) ? (int) $response['response']['code'] : 0;
			if ( 200 !== $code ) {
				$status = trim( $code . ' ' . ( isset( $response['response']['message'] ) ? $response['response']['message'] : '' ) );
				array_unshift( $message, $status );
			}
		}
		array_unshift( $message, "{$site}: {$repo}" );

		return $message;
	}
}
