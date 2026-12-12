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
 * Class Actions
 */
class Settings {

	/**
	 * Load hooks.
	 *
	 * @return void
	 */
	public function load_hooks() {
		$this->load_assets();
		add_action( is_multisite() ? 'network_admin_menu' : 'admin_menu', [ $this, 'add_plugin_menu' ] );
		add_action( 'admin_init', [ new Updater(), 'update' ] );
		add_action( 'admin_init', [ $this, 'update_settings' ] );
		add_action( 'network_admin_edit_git-remote-updater', [ $this, 'update_settings' ] );
	}

	/**
	 * Add options page.
	 */
	public function add_plugin_menu() {
		$capability = self::required_capability();
		$menu_icon  = 'dashicons-update';

		if ( function_exists( 'wp_is_valid_icon_name' )
			&& class_exists( 'WP_Icons_Registry' )
			&& \WP_Icons_Registry::get_instance()->is_registered( 'core-admin/update' )
		) {
			$menu_icon = 'core-admin/update';
		}

		add_menu_page(
			esc_html__( 'Git Remote Updater', 'git-remote-updater' ),
			esc_html_x( 'Git Remote Updater', 'Menu item', 'git-remote-updater' ),
			$capability,
			'git-remote-updater',
			[ $this, 'create_admin_page' ],
			$menu_icon,
			null
		);

		add_submenu_page(
			'git-remote-updater',
			esc_html__( 'Update', 'git-remote-updater' ),
			esc_html__( 'Update', 'git-remote-updater' ),
			$capability,
			'git-remote-updater',
			[ $this, 'create_admin_page' ]
		);

		add_submenu_page(
			'git-remote-updater',
			esc_html__( 'Settings', 'git-remote-updater' ),
			esc_html__( 'Settings', 'git-remote-updater' ),
			$capability,
			'git-remote-updater-settings',
			[ $this, 'create_admin_page' ]
		);
	}

	/**
	 * Options page callback.
	 */
	public function create_admin_page() {
		if ( ! $this->user_can_manage() ) {
			$this->deny();
		}

		$action = is_multisite() ? 'edit.php?action=git-remote-updater' : 'options.php';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$page = isset( $_GET['page'] ) && is_string( $_GET['page'] ) ? sanitize_title_with_dashes( wp_unslash( $_GET['page'] ) ) : 'git-remote-updater';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$error = isset( $_GET['git_remote_updater_error'] ) && is_string( $_GET['git_remote_updater_error'] ) ? sanitize_key( wp_unslash( $_GET['git_remote_updater_error'] ) ) : '';

		echo '<div class="wrap"><h2>';
		esc_html_e( 'Git Remote Updater', 'git-remote-updater' );
		echo '</h2>';

		if ( 'invalid_site' === $error ) {
			echo '<div class="notice notice-error is-dismissible"><p>';
			esc_html_e( 'The site URL must be a valid HTTPS URL, or HTTP for local sites, without credentials, query, or fragment.', 'git-remote-updater' );
			echo '</p></div>';
		}

		if ( 'git-remote-updater' === $page ) {
			( new Actions() )->display( $action );
		}
		if ( 'git-remote-updater-settings' === $page ) {
			( new Site_List_Table() )->render_list_table();
			$this->register_settings();
			echo '<form class="settings" method="post" action="' . esc_attr( $action ) . '">';
			settings_fields( 'git_remote_updater' );
			do_settings_sections( 'git_remote_updater' );
			submit_button( esc_html__( 'Add Site', 'git-remote-updater' ) );
			echo '</form>';
		}
	}

	/**
	 * Capability required to use this plugin.
	 *
	 * @return string
	 */
	public static function required_capability() {
		return is_multisite() ? 'manage_network_options' : 'manage_options';
	}

	/**
	 * Whether the current user may manage this plugin.
	 *
	 * @return bool
	 */
	private function user_can_manage() {
		return current_user_can( self::required_capability() );
	}

	/**
	 * Stop a request the current user is not allowed to make.
	 *
	 * @return void
	 */
	private function deny() {
		wp_die(
			esc_html__( 'Sorry, you are not allowed to do that.', 'git-remote-updater' ),
			'',
			[ 'response' => 403 ]
		);
	}

	/**
	 * Update settings for single site or network activated.
	 *
	 * @link http://wordpress.stackexchange.com/questions/64968/settings-api-in-multisite-missing-update-message
	 * @link http://benohead.com/wordpress-network-wide-plugin-settings/
	 */
	public function update_settings() {
		if ( ! isset( $_POST['_wpnonce'], $_POST['option_page'] )
			|| ! is_string( $_POST['_wpnonce'] )
			|| 'git_remote_updater' !== $_POST['option_page']
		) {
			return;
		}

		if ( ! $this->user_can_manage() ) {
			$this->deny();
		}

		if ( ! \wp_verify_nonce( \sanitize_key( \wp_unslash( $_POST['_wpnonce'] ) ), 'git_remote_updater-options' ) ) {
			$this->deny();
		}

		$site = isset( $_POST['git_remote_updater_site'] ) && is_string( $_POST['git_remote_updater_site'] )
			? sanitize_text_field( wp_unslash( $_POST['git_remote_updater_site'] ) )
			: null;
		$key  = isset( $_POST['git_remote_updater_key'] ) && is_string( $_POST['git_remote_updater_key'] )
			? sanitize_text_field( wp_unslash( $_POST['git_remote_updater_key'] ) )
			: '';

		if ( null === $site ) {
			$this->redirect( 'invalid_site' );
			return;
		}

		// Ignore an empty submission of both fields.
		if ( '' === $site && '' === $key ) {
			$this->redirect();
			return;
		}

		$new_options = $this->sanitize(
			[
				'site'    => $site,
				'api_key' => $key,
			]
		);

		if ( empty( $new_options ) ) {
			$this->redirect( 'invalid_site' );
			return;
		}

		$options   = get_site_option( 'git_remote_updater', [] );
		$duplicate = false;
		foreach ( $options as $option ) {
			if ( isset( $option['ID'] ) && $option['ID'] === $new_options[0]['ID'] ) {
				$duplicate = true;
				break;
			}
		}

		if ( ! $duplicate ) {
			$options[] = $new_options[0];
			update_site_option( 'git_remote_updater', $options );
			delete_site_transient( 'git_remote_updater_repo_data' );
		}

		$this->redirect();
	}

	/**
	 * Sanitize each setting field as needed.
	 *
	 * @param array $input Contains all settings fields as array keys.
	 *
	 * @return array
	 */
	public function sanitize( $input ) {
		$input = (array) $input;
		$site  = isset( $input['site'] ) && is_string( $input['site'] ) ? trim( $input['site'] ) : '';
		$key   = isset( $input['api_key'] ) && is_scalar( $input['api_key'] ) ? sanitize_text_field( (string) $input['api_key'] ) : '';

		if ( ! Site_Url::is_allowed( $site ) ) {
			return [];
		}

		$site = untrailingslashit( sanitize_url( $site ) );

		return [
			[
				'site'    => $site,
				'api_key' => $key,
				'ID'      => md5( $site ),
			],
		];
	}

	/**
	 * Redirect to where we came from.
	 *
	 * @param string $error Optional error code to display.
	 *
	 * @return void
	 */
	public function redirect( $error = '' ) {
		if ( ! ( ( isset( $_POST['git_remote_updater_nonce'] )
				&& is_string( $_POST['git_remote_updater_nonce'] )
				&& wp_verify_nonce( sanitize_key( wp_unslash( $_POST['git_remote_updater_nonce'] ) ), 'git_remote_updater_nonce' ) )
			|| ( isset( $_POST['_wpnonce'] )
				&& is_string( $_POST['_wpnonce'] )
				&& wp_verify_nonce( sanitize_key( wp_unslash( $_POST['_wpnonce'] ) ), 'git_remote_updater-options' ) ) )
		) {
			return;
		}

		$redirect_url = is_multisite() ? network_admin_url( 'admin.php' ) : admin_url( 'admin.php' );
		$query        = isset( $_POST['_wp_http_referer'] ) && is_string( $_POST['_wp_http_referer'] ) ? parse_url( html_entity_decode( sanitize_url( wp_unslash( $_POST['_wp_http_referer'] ) ) ), PHP_URL_QUERY ) : '';
		parse_str( (string) $query, $arr );

		$args = [
			'page'    => isset( $arr['page'] ) && is_string( $arr['page'] ) ? $arr['page'] : 'git-remote-updater',
			'updated' => true,
		];
		if ( '' !== $error ) {
			$args['git_remote_updater_error'] = $error;
		}

		$location = add_query_arg( $args, $redirect_url );
		wp_safe_redirect( $location );
		exit();
	}

	/**
	 * Load javascript and styles for the Update page.
	 *
	 * @return void
	 */
	public function load_assets() {
		// phpcs:ignore WordPress.Security.NonceVerification
		$page = isset( $_GET['page'] ) && is_string( $_GET['page'] ) ? sanitize_title_with_dashes( wp_unslash( $_GET['page'] ) ) : '';
		if ( 'git-remote-updater' === $page ) {
			add_action(
				'admin_enqueue_scripts',
				function () {
					// phpcs:ignore WordPress.WP.EnqueuedResourceParameters.NoExplicitVersion
					wp_register_script( 'git-remote-updater-actions', plugins_url( basename( dirname( __DIR__, 2 ) ) . '/js/git-remote-updater-switcher.js' ), [], false, true );
					wp_enqueue_script( 'git-remote-updater-actions' );
					// phpcs:ignore WordPress.WP.EnqueuedResourceParameters.NoExplicitVersion
					wp_register_style( 'git-remote-updater', plugins_url( basename( dirname( __DIR__, 2 ) ) . '/css/git-remote-updater.css' ), [], false );
					wp_enqueue_style( 'git-remote-updater' );
				}
			);
		}
	}

	/**
	 * Add settings sections.
	 */
	public function register_settings() {
		register_setting(
			'git_remote_updater',
			'git_remote_updater',
			[ $this, 'sanitize' ]
		);

		add_settings_section(
			'git_remote_updater',
			esc_html__( 'Add Site Data', 'git-remote-updater' ),
			[],
			'git_remote_updater'
		);

		add_settings_field(
			'site',
			esc_html__( 'Site URL', 'git-remote-updater' ),
			[ $this, 'get_site' ],
			'git_remote_updater',
			'git_remote_updater'
		);

		add_settings_field(
			'api_key',
			esc_html__( 'REST API key', 'git-remote-updater' ),
			[ $this, 'get_api_key' ],
			'git_remote_updater',
			'git_remote_updater'
		);
	}

	/**
	 * Site setting.
	 */
	public function get_site() {
		?>
		<label for="git_remote_updater_site">
			<input type="text" style="width:50%;" id="git_remote_updater_site" name="git_remote_updater_site" value="" autofocus>
			<br>
			<span class="description">
				<?php esc_html_e( 'HTTPS required, except HTTP for local sites. URI is case sensitive.', 'git-remote-updater' ); ?>
			</span>
		</label>
		<?php
	}

	/**
	 * API key setting.
	 */
	public function get_api_key() {
		?>
		<label for="git_remote_updater_key">
			<input type="password" style="width:50%;" id="git_remote_updater_key" name="git_remote_updater_key" value="" autocomplete="off">
		</label>
		<?php
	}
}
