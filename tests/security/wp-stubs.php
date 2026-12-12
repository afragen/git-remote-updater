<?php
/**
 * Minimal WordPress API stubs for the security PoC harness.
 *
 * These stubs reproduce only the behaviour the plugin under test relies on.
 * They never perform network I/O: wp_remote_get() records the request and
 * returns a queued response, so every PoC is deterministic and offline.
 *
 * State lives in $GLOBALS['poc'] and is dumped as JSON by poc_dump_result()
 * in a shutdown handler, which means it is still captured when the plugin
 * calls exit() (Settings::redirect() does exactly that).
 *
 * @package git-remote-updater
 */

if ( ! defined( 'WPINC' ) ) {
	define( 'WPINC', 'wp-includes' );
}
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/fake-wp/' );
}

ini_set( 'display_errors', 'stderr' ); // phpcs:ignore WordPress.PHP.IniSet.display_errors_Disallowed
error_reporting( E_ALL );

/**
 * Exception used to abort a deliberately endless loop.
 */
class PocAbort extends Exception {}

/**
 * Exception thrown in place of wp_die().
 */
class PocWpDie extends Exception {}

/**
 * Stand-in for WP_Error.
 */
class WP_Error {
	/**
	 * Error codes mapped to messages.
	 *
	 * @var array
	 */
	public $errors = [];

	/**
	 * Error data.
	 *
	 * @var array
	 */
	public $error_data = [];

	/**
	 * Constructor.
	 *
	 * @param string $code    Error code.
	 * @param string $message Error message.
	 * @param mixed  $data    Optional data.
	 */
	public function __construct( $code = '', $message = '', $data = '' ) {
		if ( '' !== $code ) {
			$this->errors[ $code ][] = $message;
			if ( '' !== $data ) {
				$this->error_data[ $code ] = $data;
			}
		}
	}

	/**
	 * First message for a code (or the first code).
	 *
	 * @param string $code Error code.
	 *
	 * @return string
	 */
	public function get_error_message( $code = '' ) {
		$code = '' === $code ? $this->get_error_code() : $code;

		return isset( $this->errors[ $code ][0] ) ? $this->errors[ $code ][0] : '';
	}

	/**
	 * First error code.
	 *
	 * @return string
	 */
	public function get_error_code() {
		$codes = array_keys( $this->errors );

		return isset( $codes[0] ) ? $codes[0] : '';
	}
}

/**
 * Minimal WP_List_Table base class.
 *
 * Declared before the plugin class loads so Site_List_Table does not try to
 * require wp-admin/includes/class-wp-list-table.php.
 */
class WP_List_Table {
	/**
	 * Table arguments.
	 *
	 * @var array
	 */
	public $_args = [];

	/**
	 * Table items.
	 *
	 * @var array
	 */
	public $items = [];

	/**
	 * Column headers.
	 *
	 * @var array
	 */
	public $_column_headers = [];

	/**
	 * Pagination arguments.
	 *
	 * @var array
	 */
	public $pagination = [];

	/**
	 * Constructor.
	 *
	 * @param array $args Table arguments.
	 */
	public function __construct( $args = [] ) {
		$this->_args = $args;
	}

	/**
	 * Current page number.
	 *
	 * @return int
	 */
	public function get_pagenum() {
		return 1;
	}

	/**
	 * Record pagination arguments.
	 *
	 * @param array $args Pagination arguments.
	 *
	 * @return void
	 */
	public function set_pagination_args( $args ) {
		$this->pagination = $args;
	}

	/**
	 * Current bulk action.
	 *
	 * @return string|false
	 */
	public function current_action() {
		return isset( $_REQUEST['action'] ) ? $_REQUEST['action'] : false;
	}

	/**
	 * Row actions markup.
	 *
	 * @param array $actions        Row actions.
	 * @param bool  $always_visible Unused.
	 *
	 * @return string
	 */
	public function row_actions( $actions, $always_visible = false ) {
		return '<div class="row-actions">' . implode( ' | ', $actions ) . '</div>';
	}

	/**
	 * Render the table.
	 *
	 * @return void
	 */
	public function display() {
		if ( method_exists( $this, 'prepare_items' ) ) {
			$this->prepare_items();
		}
		echo 'TABLE';
	}
}

$GLOBALS['poc'] = [
	'case'               => '',
	'http'               => [],
	'http_queue'         => [],
	'http_always_error'  => false,
	'http_call_limit'    => 0,
	'options'            => [],
	'transients'         => [],
	'deleted_transients' => [],
	'nonce_calls'        => [],
	'nonce_valid'        => true,
	'cap_checks'         => [],
	'user_can'           => false,
	'actions'            => [],
	'filters'            => [],
	'marks'              => [],
	'notes'              => [],
	'exception'          => null,
];

/**
 * Dump harness state as JSON. Runs on shutdown so it survives exit().
 *
 * @return void
 */
function poc_dump_result() {
	$state = $GLOBALS['poc'];
	unset( $state['http_queue'] );

	echo "\nRESULT " . json_encode( $state ) . "\n";
}
register_shutdown_function( 'poc_dump_result' );

/**
 * Record a harness marker.
 *
 * @param string $marker Marker text.
 *
 * @return void
 */
function poc_mark( $marker ) {
	$GLOBALS['poc']['marks'][] = $marker;
}

/*
 * -----------------------------------------------------------------------------
 * Options and transients.
 * -----------------------------------------------------------------------------
 */

/**
 * Get a site option.
 *
 * @param string $key     Option name.
 * @param mixed  $default Default value.
 *
 * @return mixed
 */
function get_site_option( $key, $default = false ) {
	return array_key_exists( $key, $GLOBALS['poc']['options'] ) ? $GLOBALS['poc']['options'][ $key ] : $default;
}

/**
 * Update a site option.
 *
 * @param string $key   Option name.
 * @param mixed  $value Option value.
 *
 * @return bool
 */
function update_site_option( $key, $value ) {
	$GLOBALS['poc']['options'][ $key ] = $value;
	poc_mark( 'update_site_option:' . $key );

	return true;
}

/**
 * Set a site transient.
 *
 * @param string $key        Transient name.
 * @param mixed  $value      Value.
 * @param int    $expiration TTL.
 *
 * @return bool
 */
function set_site_transient( $key, $value, $expiration = 0 ) {
	$GLOBALS['poc']['transients'][ $key ] = [
		'value'      => $value,
		'expiration' => $expiration,
	];
	poc_mark( 'set_site_transient:' . $key );

	return true;
}

/**
 * Get a site transient.
 *
 * @param string $key Transient name.
 *
 * @return mixed
 */
function get_site_transient( $key ) {
	return isset( $GLOBALS['poc']['transients'][ $key ] ) ? $GLOBALS['poc']['transients'][ $key ]['value'] : false;
}

/**
 * Delete a site transient.
 *
 * @param string $key Transient name.
 *
 * @return bool
 */
function delete_site_transient( $key ) {
	$GLOBALS['poc']['deleted_transients'][] = $key;
	unset( $GLOBALS['poc']['transients'][ $key ] );

	return true;
}

/*
 * -----------------------------------------------------------------------------
 * Authorization and nonces.
 * -----------------------------------------------------------------------------
 */

/**
 * Capability check stub. Records every call.
 *
 * @param string $capability Capability.
 * @param mixed  ...$args    Unused.
 *
 * @return bool
 */
function current_user_can( $capability, ...$args ) {
	$GLOBALS['poc']['cap_checks'][] = $capability;

	return $GLOBALS['poc']['user_can'];
}

/**
 * Nonce verification stub.
 *
 * @param string $nonce  Nonce value.
 * @param string $action Nonce action.
 *
 * @return int|false
 */
function wp_verify_nonce( $nonce, $action = -1 ) {
	$GLOBALS['poc']['nonce_calls'][] = [
		'nonce'  => $nonce,
		'action' => $action,
	];

	return $GLOBALS['poc']['nonce_valid'] ? 1 : false;
}

/**
 * Admin referer stub. The real function dies on failure; here it returns a bool.
 *
 * @param string $action    Nonce action.
 * @param string $query_arg POST key.
 *
 * @return bool
 */
function check_admin_referer( $action = -1, $query_arg = '_wpnonce' ) {
	$GLOBALS['poc']['nonce_calls'][] = [
		'nonce'                 => isset( $_POST[ $query_arg ] ) ? $_POST[ $query_arg ] : null, // phpcs:ignore WordPress.Security.NonceVerification.Missing
		'action'                => $action,
		'check_admin_referer'   => true,
	];

	return (bool) $GLOBALS['poc']['nonce_valid'];
}

/**
 * Build a nonce URL.
 *
 * @param string $actionurl URL.
 * @param string $action    Nonce action.
 * @param string $name      Query arg name.
 *
 * @return string
 */
function wp_nonce_url( $actionurl, $action = -1, $name = '_wpnonce' ) {
	$sep = false === strpos( $actionurl, '?' ) ? '?' : '&';

	return $actionurl . $sep . $name . '=pocnonce';
}

/**
 * Emit a nonce field.
 *
 * @param string $action Nonce action.
 * @param string $name   Field name.
 *
 * @return void
 */
function wp_nonce_field( $action = -1, $name = '_wpnonce' ) {
	echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="pocnonce">';
}

/*
 * -----------------------------------------------------------------------------
 * HTTP API.
 * -----------------------------------------------------------------------------
 */

/**
 * wp_remote_get() stub. Records the request and never touches the network.
 *
 * @param string $url  Request URL.
 * @param array  $args Request arguments.
 *
 * @return array|WP_Error
 */
function wp_remote_get( $url, $args = [] ) {
	$GLOBALS['poc']['http'][] = [
		'url'  => $url,
		'args' => $args,
	];

	if ( $GLOBALS['poc']['http_always_error'] ) {
		if ( $GLOBALS['poc']['http_call_limit'] > 0
			&& count( $GLOBALS['poc']['http'] ) >= $GLOBALS['poc']['http_call_limit']
		) {
			throw new PocAbort( 'aborted after ' . count( $GLOBALS['poc']['http'] ) . ' HTTP calls' );
		}

		return new WP_Error( 'http_request_failed', 'cURL error 7: Failed to connect' );
	}

	if ( ! empty( $GLOBALS['poc']['http_queue'] ) ) {
		return array_shift( $GLOBALS['poc']['http_queue'] );
	}

	return [
		'response' => [
			'code'    => 200,
			'message' => 'OK',
		],
		'body'     => '{}',
	];
}

/**
 * Response code from a stubbed response.
 *
 * @param array|WP_Error $response Response.
 *
 * @return int|string
 */
function wp_remote_retrieve_response_code( $response ) {
	if ( is_wp_error( $response ) ) {
		return '';
	}

	return isset( $response['response']['code'] ) ? $response['response']['code'] : '';
}

/**
 * Body from a stubbed response.
 *
 * @param array|WP_Error $response Response.
 *
 * @return string
 */
function wp_remote_retrieve_body( $response ) {
	if ( is_wp_error( $response ) ) {
		return '';
	}

	return isset( $response['body'] ) ? $response['body'] : '';
}

/**
 * Is this a WP_Error?
 *
 * @param mixed $thing Value.
 *
 * @return bool
 */
function is_wp_error( $thing ) {
	return $thing instanceof WP_Error;
}

/**
 * Apply filters stub.
 *
 * @param string $hook  Hook name.
 * @param mixed  $value Value.
 * @param mixed  ...$args Extra args.
 *
 * @return mixed
 */
function apply_filters( $hook, $value, ...$args ) {
	poc_mark( 'apply_filters:' . $hook );
	if ( array_key_exists( $hook, $GLOBALS['poc']['filters'] ) ) {
		$callback = $GLOBALS['poc']['filters'][ $hook ];

		return is_callable( $callback ) ? $callback( $value, ...$args ) : $callback;
	}

	return $value;
}

/*
 * -----------------------------------------------------------------------------
 * Sanitization, escaping and URLs.
 * -----------------------------------------------------------------------------
 */

/**
 * Unslash stub (deep).
 *
 * @param mixed $value Value.
 *
 * @return mixed
 */
function wp_unslash( $value ) {
	if ( is_array( $value ) ) {
		return array_map( 'wp_unslash', $value );
	}

	return is_string( $value ) ? stripslashes( $value ) : $value;
}

/**
 * sanitize_key() stub.
 *
 * @param string $key Key.
 *
 * @return string
 */
function sanitize_key( $key ) {
	return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
}

/**
 * sanitize_text_field() stub.
 *
 * @param string $text Text.
 *
 * @return string
 */
function sanitize_text_field( $text ) {
	return trim( strip_tags( (string) $text ) );
}

/**
 * sanitize_url() stub. Mirrors esc_url()'s first operation, which throws a
 * TypeError on array input under PHP 8.
 *
 * @param string $url       URL.
 * @param array  $protocols Unused.
 *
 * @return string
 */
function sanitize_url( $url, $protocols = null ) {
	return str_replace( ' ', '%20', ltrim( $url ) );
}

/**
 * sanitize_title_with_dashes() stub.
 *
 * @param string $title Title.
 *
 * @return string
 */
function sanitize_title_with_dashes( $title ) {
	return trim( strtolower( preg_replace( '/[^a-z0-9_\-]+/i', '-', (string) $title ) ), '-' );
}

/**
 * untrailingslashit() stub.
 *
 * @param string $value Value.
 *
 * @return string
 */
function untrailingslashit( $value ) {
	return rtrim( (string) $value, '/\\' );
}

/**
 * add_query_arg() stub. Appends arguments without merging existing keys.
 *
 * @param mixed ...$args One of (array, url), (key, value, url).
 *
 * @return string
 */
function add_query_arg( ...$args ) {
	if ( is_array( $args[0] ) ) {
		$params = $args[0];
		$url    = isset( $args[1] ) ? $args[1] : '';
	} else {
		$params = [ $args[0] => isset( $args[1] ) ? $args[1] : '' ];
		$url    = isset( $args[2] ) ? $args[2] : '';
	}

	$url      = (string) $url;
	$fragment = '';
	if ( false !== ( $hash = strpos( $url, '#' ) ) ) {
		$fragment = substr( $url, $hash );
		$url      = substr( $url, 0, $hash );
	}

	$sep = false === strpos( $url, '?' ) ? '?' : '&';
	foreach ( $params as $key => $value ) {
		if ( is_bool( $value ) ) {
			$value = (int) $value;
		} elseif ( is_array( $value ) || is_object( $value ) ) {
			$value = implode( ',', (array) $value );
		}
		$url .= $sep . rawurlencode( (string) $key ) . '=' . rawurlencode( (string) $value );
		$sep  = '&';
	}

	return $url . $fragment;
}

/**
 * remove_query_arg() stub.
 *
 * @param string $key URL key.
 * @param string $url URL.
 *
 * @return string
 */
function remove_query_arg( $key, $url ) {
	$url      = (string) $url;
	$fragment = '';
	if ( false !== ( $hash = strpos( $url, '#' ) ) ) {
		$fragment = substr( $url, $hash );
		$url      = substr( $url, 0, $hash );
	}

	$parts = explode( '?', $url, 2 );
	if ( count( $parts ) < 2 ) {
		return $url . $fragment;
	}

	parse_str( $parts[1], $query );
	unset( $query[ $key ] );
	$qs = http_build_query( $query );

	return $parts[0] . ( '' !== $qs ? '?' . $qs : '' ) . $fragment;
}

/**
 * esc_html() stub.
 *
 * @param string $text Text.
 *
 * @return string
 */
function esc_html( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
}

/**
 * esc_attr() stub.
 *
 * @param string $text Text.
 *
 * @return string
 */
function esc_attr( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
}

/**
 * esc_url() stub.
 *
 * @param string $url URL.
 *
 * @return string
 */
function esc_url( $url ) {
	$url = trim( (string) $url );
	$url = preg_replace( '/[\x00-\x20"\'<>\\\\^`{|}]/', '', $url );

	return htmlspecialchars( $url, ENT_QUOTES, 'UTF-8' );
}

/**
 * esc_url_raw() stub.
 *
 * @param string $url URL.
 *
 * @return string
 */
function esc_url_raw( $url ) {
	return esc_url( $url );
}

/**
 * esc_html__() stub.
 *
 * @param string $text   Text.
 * @param string $domain Unused.
 *
 * @return string
 */
function esc_html__( $text, $domain = null ) {
	return esc_html( $text );
}

/**
 * esc_html_e() stub.
 *
 * @param string $text   Text.
 * @param string $domain Unused.
 *
 * @return void
 */
function esc_html_e( $text, $domain = null ) {
	echo esc_html( $text );
}

/**
 * esc_html_x() stub.
 *
 * @param string $text    Text.
 * @param string $context Unused.
 * @param string $domain  Unused.
 *
 * @return string
 */
function esc_html_x( $text, $context = null, $domain = null ) {
	return esc_html( $text );
}

/**
 * esc_attr__() stub.
 *
 * @param string $text   Text.
 * @param string $domain Unused.
 *
 * @return string
 */
function esc_attr__( $text, $domain = null ) {
	return esc_attr( $text );
}

/**
 * esc_attr_e() stub.
 *
 * @param string $text   Text.
 * @param string $domain Unused.
 *
 * @return void
 */
function esc_attr_e( $text, $domain = null ) {
	echo esc_attr( $text );
}

/**
 * __() stub.
 *
 * @param string $text   Text.
 * @param string $domain Unused.
 *
 * @return string
 */
function __( $text, $domain = null ) {
	return $text;
}

/**
 * _e() stub.
 *
 * @param string $text   Text.
 * @param string $domain Unused.
 *
 * @return void
 */
function _e( $text, $domain = null ) {
	echo $text;
}

/**
 * wp_kses_post() stub.
 *
 * @param string $content Content.
 *
 * @return string
 */
function wp_kses_post( $content ) {
	return (string) $content;
}

/**
 * wp_kses() stub.
 *
 * @param string $content Content.
 * @param array  $allowed Allowed HTML.
 *
 * @return string
 */
function wp_kses( $content, $allowed ) {
	return (string) $content;
}

/**
 * wp_kses_allowed_html() stub.
 *
 * @param string $context Unused.
 *
 * @return array
 */
function wp_kses_allowed_html( $context = 'post' ) {
	return [];
}

/**
 * selected() stub.
 *
 * @param string $selected Selected value.
 * @param string $current  Current value.
 * @param bool   $display  Echo or return.
 *
 * @return string
 */
function selected( $selected, $current = false, $display = true ) {
	$out = (string) $selected === (string) $current ? " selected='selected'" : '';
	if ( $display ) {
		echo $out;
	}

	return $out;
}

/*
 * -----------------------------------------------------------------------------
 * Misc WordPress helpers.
 * -----------------------------------------------------------------------------
 */

/**
 * is_multisite() stub.
 *
 * @return bool
 */
function is_multisite() {
	return ! empty( $GLOBALS['poc']['is_multisite'] );
}

/**
 * admin_url() stub.
 *
 * @param string $path Path.
 *
 * @return string
 */
function admin_url( $path = '' ) {
	return 'https://example.test/wp-admin/' . $path;
}

/**
 * network_admin_url() stub.
 *
 * @param string $path Path.
 *
 * @return string
 */
function network_admin_url( $path = '' ) {
	return 'https://example.test/wp-admin/network/' . $path;
}

/**
 * plugins_url() stub.
 *
 * @param string $path   Path.
 * @param string $plugin Unused.
 *
 * @return string
 */
function plugins_url( $path = '', $plugin = '' ) {
	return 'https://example.test/wp-content/plugins/git-remote-updater/' . $path;
}

/**
 * wp_safe_redirect() stub.
 *
 * @param string $location URL.
 * @param int    $status   Status.
 *
 * @return bool
 */
function wp_safe_redirect( $location, $status = 302 ) {
	poc_mark( 'wp_safe_redirect:' . $location );

	return true;
}

/**
 * wp_parse_url() stub.
 *
 * @param string $url       URL.
 * @param int    $component Component constant.
 *
 * @return array|string|int|false
 */
function wp_parse_url( $url, $component = -1 ) {
	if ( ! is_string( $url ) ) {
		return false;
	}

	return parse_url( $url, $component );
}

/**
 * absint() stub.
 *
 * @param mixed $maybeint Value.
 *
 * @return int
 */
function absint( $maybeint ) {
	return abs( (int) $maybeint );
}

/**
 * wp_die() stub. Throws so tests notice unexpectedly reached death paths.
 *
 * @param string $message Message.
 * @param string $title   Title.
 * @param array  $args    Arguments.
 *
 * @return void
 *
 * @throws PocWpDie Always.
 */
function wp_die( $message = '', $title = '', $args = [] ) {
	throw new PocWpDie( is_string( $message ) ? $message : 'wp_die' );
}

/**
 * add_action() stub.
 *
 * @param string $hook      Hook.
 * @param mixed  $callback  Callback.
 * @param int    $priority  Priority.
 * @param int    $args      Args.
 *
 * @return bool
 */
function add_action( $hook, $callback, $priority = 10, $args = 1 ) {
	$GLOBALS['poc']['actions'][] = [ $hook, $callback ];
	poc_mark( 'add_action:' . $hook );

	return true;
}

/**
 * add_filter() stub.
 *
 * @param string $hook     Hook.
 * @param mixed  $callback Callback.
 * @param int    $priority Priority.
 * @param int    $args     Args.
 *
 * @return bool
 */
function add_filter( $hook, $callback, $priority = 10, $args = 1 ) {
	$GLOBALS['poc']['actions'][] = [ $hook, $callback ];
	poc_mark( 'add_filter:' . $hook );

	return true;
}

/**
 * add_menu_page() stub.
 *
 * @return string
 */
function add_menu_page() {
	poc_mark( 'add_menu_page' );

	return 'git-remote-updater';
}

/**
 * add_submenu_page() stub.
 *
 * @return string
 */
function add_submenu_page() {
	poc_mark( 'add_submenu_page' );

	return 'git-remote-updater';
}

/**
 * register_setting() stub.
 *
 * @return void
 */
function register_setting() {
	poc_mark( 'register_setting' );
}

/**
 * add_settings_section() stub.
 *
 * @return void
 */
function add_settings_section() {
	poc_mark( 'add_settings_section' );
}

/**
 * add_settings_field() stub.
 *
 * @return void
 */
function add_settings_field() {
	poc_mark( 'add_settings_field' );
}

/**
 * settings_fields() stub.
 *
 * @return void
 */
function settings_fields() {
	poc_mark( 'settings_fields' );
}

/**
 * do_settings_sections() stub.
 *
 * @return void
 */
function do_settings_sections() {
	poc_mark( 'do_settings_sections' );
}

/**
 * submit_button() stub.
 *
 * @return void
 */
function submit_button() {
	poc_mark( 'submit_button' );
}

/**
 * wp_register_script() stub.
 *
 * @return void
 */
function wp_register_script() {
	poc_mark( 'wp_register_script' );
}

/**
 * wp_enqueue_script() stub.
 *
 * @return void
 */
function wp_enqueue_script() {
	poc_mark( 'wp_enqueue_script' );
}

/**
 * wp_register_style() stub.
 *
 * @return void
 */
function wp_register_style() {
	poc_mark( 'wp_register_style' );
}

/**
 * wp_enqueue_style() stub.
 *
 * @return void
 */
function wp_enqueue_style() {
	poc_mark( 'wp_enqueue_style' );
}

// Load the plugin classes from the project's Composer autoloader.
require_once dirname( __DIR__, 2 ) . '/vendor/autoload.php';
