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

use Fragen\Git_Updater\Icons;

/*
 * Exit if called directly.
 * PHP version check and exit.
 */
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Class Actions_Row
 */
class Settings_Row {
	use Webhooks;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->init();
		$this->can_run();
	}

	/**
	 * Are there basic data to run?
	 *
	 * @return void
	 */
	private function can_run() {
		if ( empty( $this->sites ) || empty( $this->repos ) ) {
			wp_die( esc_html__( 'Please add a site config to your Settings.', 'git-remote-updater' ) );
		}
	}

	/**
	 * Get icon markup for a repository type.
	 *
	 * Uses Git Updater's Icons class, which renders the WordPress 7.2+
	 * core-admin SVG and falls back to Dashicons on older WordPress.
	 *
	 * @param string $type Repository type, `plugin` or `theme`.
	 *
	 * @return string
	 */
	private function get_icon( $type ) {
		$dashicons = [
			'plugin' => 'admin-plugins',
			'theme'  => 'admin-appearance',
		];

		if ( ! isset( $dashicons[ $type ] ) ) {
			return '&nbsp;';
		}

		$icon = class_exists( Icons::class )
			? Icons::get( $type )
			: '<span class="dashicons dashicons-' . $dashicons[ $type ] . '"></span>';

		return $icon . '&nbsp;&nbsp;';
	}

	/**
	 * Get the KSES allowlist used for row markup, including SVG elements and attributes.
	 *
	 * @return array
	 */
	private function allowed_html() {
		return class_exists( Icons::class ) ? Icons::allowed_html() : wp_kses_allowed_html( 'post' );
	}

	/**
	 * Add row to Action page for sites.
	 *
	 * @return void
	 */
	public function add_site_rows() {
		$this->can_run();
		echo '<tr><th>';
		esc_html_e( 'Site', 'git-remote-updater' );
		echo '</th><th>';
		esc_html_e( 'Repositories', 'git-remote-updater' );
		echo '</th><th>';
		esc_html_e( 'Action', 'git-remote-updater' );
		echo '</th></tr>';

		foreach ( $this->sites as $site => $elements ) {
			wp_nonce_field( 'git_remote_updater_nonce', 'git_remote_updater_nonce' );
			echo '<tr valign="top">';
			echo '<th scope="row">';
			echo wp_kses_post( $site );
			echo '</th><td>';

			foreach ( $elements as $type => $repo ) {
				$icon = $this->get_icon( $type );
				foreach ( $repo as $slug => $url ) {
					echo '<p>' . wp_kses( $icon . '&nbsp;' . esc_html( $slug ), $this->allowed_html() ) . '</p>';
				}
			}

			echo '<td style="vertical-align:top">';
			echo '<input type="submit" class="button button-secondary" name="' . esc_attr( $site ) . '" value="' . esc_html__( 'Update', 'git-remote-updater' ) . '">';
			echo '</td>';
			echo '</tr>';
		}
	}

	/**
	 * Add row to Actions page for repositories.
	 *
	 * @return void
	 */
	public function add_repo_rows() {
		$this->can_run();
		echo '<tr><th>';
		esc_html_e( 'Repository', 'git-remote-updater' );
		echo '</th><th>';
		esc_html_e( 'Sites', 'git-remote-updater' );
		echo '</th><th>';
		esc_html_e( 'Action', 'git-remote-updater' );
		echo '</th></tr>';

		ksort( $this->repos );
		foreach ( $this->repos as $slug => $elements ) {
			wp_nonce_field( 'git_remote_updater_nonce', 'git_remote_updater_nonce' );
			$sites = $elements['sites'];
			unset( $elements['sites'] );
			$type = $elements['type'];
			$icon = $this->get_icon( $type );
			echo '<tr valign="top">';
			echo '<th scope="row">';
			echo wp_kses( $icon . '&nbsp;' . esc_html( $slug ), $this->allowed_html() );
			echo '</th><td>';

			foreach ( $sites as $site ) {
				echo '<p>' . wp_kses_post( $site ) . '</p>';
			}

			echo '</td><td style="vertical-align:top">';
			echo '<input type="submit" class="button button-secondary" name="' . esc_attr( $type ) . ' ' . esc_attr( $slug ) . '" value="' . esc_html__( 'Update', 'git-remote-updater' ) . '">';
			echo '</td></tr>';
		}
	}
}
