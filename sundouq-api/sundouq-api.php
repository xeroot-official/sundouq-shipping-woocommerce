<?php
/**
 * Plugin Name:       Sundouq Shipping (API v2)
 * Plugin URI:        https://github.com/xeroot-official/sundouq-shipping-woocommerce
 * Description:       Sends WooCommerce orders to Sundouq's current fulfilment API with bearer-token authentication, and records every request and response on the order. Replaces the legacy sundouq-integration plugin.
 * Version:           1.3.1
 * Author:            Xeroot
 * Author URI:        https://xeroot.net
 * Text Domain:       sundouq-api
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * WC requires at least: 7.0
 * WC tested up to:   9.5
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'Sundouq_API' ) ) :

final class Sundouq_API {

	const VERSION       = '1.3.1';
	const OPTION        = 'sundouq_api_settings';
	const CITIES_OPTION = 'sundouq_api_cities';
	const TOKEN_INFO    = 'sundouq_api_token_info';
	const TOKEN_TRANSIENT = 'sundouq_api_token';
	const META_SENT     = '_sundouq_reference';
	const META_STATE_ID = '_sundouq_state_id';
	const META_LAST     = '_sundouq_last_response';
	const META_CANCELLED = '_sundouq_cancelled';
	const META_STATUS       = '_sundouq_status_number';
	const META_STATUS_NAME  = '_sundouq_status';
	const META_STATUS_TIME  = '_sundouq_status_updated';
	const META_TRACKING     = '_sundouq_tracking_number';
	const META_TRACKING_URL = '_sundouq_tracking_url';
	const META_COURIER_URL  = '_sundouq_courier_url';
	const META_WAYBILL      = '_sundouq_waybill_url';
	const LEGACY_TRANSIENT = 'sundouq_api_deactivated';
	const META_ERROR       = '_sundouq_last_error';
	const META_RETRY       = '_sundouq_retry_count';
	const META_NOTIFIED    = '_sundouq_notified_status';
	const CRON_RETRY       = 'sundouq_api_retry_send';

	private static $instance = null;

	/** Status and redacted body of the most recent /api/Auth call in this request. */
	private $last_auth = array();

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'admin_menu', array( $this, 'admin_menu' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_notices', array( $this, 'admin_notices' ) );
		add_action( 'admin_post_sundouq_api_test', array( $this, 'handle_test' ) );
		add_action( 'admin_post_sundouq_api_refresh_cities', array( $this, 'handle_refresh_cities' ) );
		add_action( 'woocommerce_order_status_processing', array( $this, 'maybe_send_on_processing' ), 20, 2 );
		add_filter( 'woocommerce_order_actions', array( $this, 'order_actions' ) );
		add_action( 'woocommerce_order_action_sundouq_api_send', array( $this, 'manual_send' ) );
		add_action( 'woocommerce_order_action_sundouq_api_cancel', array( $this, 'manual_cancel' ) );
		add_action( 'woocommerce_order_status_cancelled', array( $this, 'cancel_on_status' ), 20, 1 );
		add_action( 'woocommerce_order_status_refunded', array( $this, 'cancel_on_status' ), 20, 1 );
		add_action( 'woocommerce_order_action_sundouq_api_refresh', array( $this, 'manual_refresh' ) );
		add_action( 'rest_api_init', array( $this, 'register_webhook' ) );
		add_action( 'woocommerce_order_details_after_order_table', array( $this, 'render_tracking_line' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), array( $this, 'action_links' ) );
		add_action( self::CRON_RETRY, array( $this, 'run_retry' ), 10, 1 );
		add_action( 'admin_post_sundouq_api_admin_send', array( $this, 'handle_admin_send' ) );
		add_action( 'admin_post_sundouq_api_admin_retry', array( $this, 'handle_admin_retry' ) );
		add_action( 'admin_post_sundouq_api_admin_cancel', array( $this, 'handle_admin_cancel' ) );
		add_shortcode( 'sundouq_tracking', array( $this, 'tracking_page' ) );
	}

	/* ---------------------------------------------------------------------
	 * Activation
	 * ------------------------------------------------------------------ */

	public static function activate() {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$self  = plugin_basename( __FILE__ );
		$found = array();
		foreach ( (array) get_plugins() as $file => $data ) {
			if ( $file === $self ) {
				continue;
			}
			$haystack = strtolower(
				$file . ' ' .
				( isset( $data['Name'] ) ? $data['Name'] : '' ) . ' ' .
				( isset( $data['Description'] ) ? $data['Description'] : '' )
			);
			if ( false !== strpos( $haystack, 'sundouq' ) || false !== strpos( $haystack, 'sandouq' ) ) {
				if ( is_plugin_active( $file ) ) {
					$found[] = $file;
				}
			}
		}
		if ( $found ) {
			deactivate_plugins( $found, true );
			set_transient( self::LEGACY_TRANSIENT, $found, 5 * MINUTE_IN_SECONDS );
		}

		self::import_legacy_settings();
	}

	/**
	 * Copy the API key and client ID out of the old plugin's stored options so
	 * they are not lost when its settings screen goes away. Only fills fields
	 * that are still empty, and only with values that look right.
	 */
	private static function import_legacy_settings() {
		global $wpdb;

		$saved = get_option( self::OPTION, array() );
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}
		if ( ! empty( $saved['api_key'] ) && ! empty( $saved['client_id'] ) ) {
			return;
		}

		$rows = $wpdb->get_results(
			"SELECT option_name, option_value FROM {$wpdb->options}
			 WHERE ( option_name LIKE '%sundouq%' OR option_name LIKE '%sandouq%' )
			 AND option_name <> '" . esc_sql( self::OPTION ) . "'
			 LIMIT 50"
		);
		if ( ! $rows ) {
			return;
		}

		$api_key   = '';
		$client_id = '';
		$base_url  = '';

		foreach ( $rows as $row ) {
			$name  = strtolower( (string) $row->option_name );
			$value = maybe_unserialize( $row->option_value );

			// The old plugin keeps each setting in its own option, so the
			// option name carries the meaning: sundouq_api_key,
			// sundouq_client_id, sundouq_api_url.
			if ( is_scalar( $value ) ) {
				$scalar = trim( (string) $value );
				if ( '' !== $scalar ) {
					if ( '' === $api_key && preg_match( '/(^|_)api_?key$/', $name ) ) {
						$api_key = $scalar;
					} elseif ( '' === $client_id && preg_match( '/(^|_)client_?id$/', $name ) ) {
						$client_id = $scalar;
					} elseif ( '' === $base_url && preg_match( '/(api|base)_?url$/', $name ) ) {
						$base_url = $scalar;
					}
				}
				continue;
			}

			if ( is_array( $value ) ) {
				if ( '' === $api_key ) {
					$api_key = self::dig_value( $value, array( 'api_key', 'apikey', 'api-key', 'x_api_key' ) );
				}
				if ( '' === $client_id ) {
					$client_id = self::dig_value( $value, array( 'client_id', 'clientid', 'client-id', 'x_client_id' ) );
				}
				if ( '' === $base_url ) {
					$base_url = self::dig_value( $value, array( 'api_url', 'base_url', 'endpoint', 'url' ) );
				}
			}
		}

		$saved['api_key']   = ( '' !== $api_key && strlen( $api_key ) >= 8 ) ? $api_key : ( isset( $saved['api_key'] ) ? $saved['api_key'] : '' );
		$saved['client_id'] = ( '' !== $client_id && preg_match( '/^[0-9]+$/', $client_id ) ) ? $client_id : ( isset( $saved['client_id'] ) ? $saved['client_id'] : '' );

		if ( '' !== $base_url && false !== strpos( $base_url, 'fulfillmentapi.sundouq.group' ) ) {
			$saved['base_url'] = 'https://fulfillmentapi.sundouq.group';
		}

		if ( '' !== $saved['api_key'] || '' !== $saved['client_id'] ) {
			update_option( self::OPTION, $saved );
		}
	}

	private static function dig_value( $value, $keys ) {
		if ( is_array( $value ) ) {
			foreach ( $value as $k => $v ) {
				if ( is_string( $k ) && in_array( strtolower( $k ), $keys, true ) && is_scalar( $v ) ) {
					$v = trim( (string) $v );
					if ( '' !== $v ) {
						return $v;
					}
				}
			}
			foreach ( $value as $v ) {
				$found = self::dig_value( $v, $keys );
				if ( '' !== $found ) {
					return $found;
				}
			}
		}
		return '';
	}

	public static function declare_hpos() {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
		}
	}

	/* ---------------------------------------------------------------------
	 * Settings
	 * ------------------------------------------------------------------ */

	public function defaults() {
		return array(
			'base_url'           => 'https://fulfillmentapi.sundouq.group',
			'username'           => '',
			'password'           => '',
			'client_id'          => '',
			'api_key'            => '',
			'country_code'       => 'SA',
			'country_name'       => 'Saudi Arabia',
			'default_state_id'   => 959,
			'send_on_processing' => 'yes',
			'dry_run'            => 'no',
			'debug_log'          => 'yes',
			'update_status'      => 'yes',
			'map_delivering'     => '',
			'map_delivered'      => 'completed',
			'notify_customer'    => 'yes',
			'retry_delay'        => 15,
		);
	}

	public function settings() {
		$saved = get_option( self::OPTION, array() );
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}
		return wp_parse_args( $saved, $this->defaults() );
	}

	/**
	 * Effective credentials, allowing wp-config.php constants to override the
	 * values saved in the settings screen.
	 */
	private function creds() {
		$s = $this->settings();
		$c = array(
			'username'  => defined( 'SUNDOUQ_API_USERNAME' ) ? SUNDOUQ_API_USERNAME : $s['username'],
			'password'  => defined( 'SUNDOUQ_API_PASSWORD' ) ? SUNDOUQ_API_PASSWORD : $s['password'],
			'client_id' => defined( 'SUNDOUQ_API_CLIENT_ID' ) ? SUNDOUQ_API_CLIENT_ID : $s['client_id'],
			'api_key'   => defined( 'SUNDOUQ_API_KEY' ) ? SUNDOUQ_API_KEY : $s['api_key'],
			'base_url'  => defined( 'SUNDOUQ_API_BASE_URL' ) ? SUNDOUQ_API_BASE_URL : $s['base_url'],
		);
		$c['base_url'] = untrailingslashit( trim( (string) $c['base_url'] ) );
		if ( '' === $c['base_url'] ) {
			$c['base_url'] = 'https://fulfillmentapi.sundouq.group';
		}
		$c['client_id'] = trim( (string) $c['client_id'] );
		$c['api_key']   = trim( (string) $c['api_key'] );
		$c['username']  = trim( (string) $c['username'] );
		$c['password']  = (string) $c['password'];
		return $c;
	}

	private function has_credentials() {
		$c = $this->creds();
		return ( '' !== $c['username'] && '' !== $c['password'] && '' !== $c['client_id'] && '' !== $c['api_key'] );
	}

	public function register_settings() {
		register_setting( 'sundouq_api', self::OPTION, array( 'sanitize_callback' => array( $this, 'sanitize' ) ) );
	}

	public function sanitize( $input ) {
		$current = $this->settings();
		if ( ! is_array( $input ) ) {
			$input = array();
		}

		$out               = $current;
		$base              = isset( $input['base_url'] ) ? trim( (string) $input['base_url'] ) : '';
		$out['base_url']   = '' !== $base ? esc_url_raw( $base ) : 'https://fulfillmentapi.sundouq.group';
		$out['username']   = isset( $input['username'] ) ? sanitize_text_field( $input['username'] ) : '';
		$out['client_id']  = isset( $input['client_id'] ) ? preg_replace( '/[^0-9]/', '', (string) $input['client_id'] ) : '';
		$out['api_key']    = isset( $input['api_key'] ) ? trim( (string) $input['api_key'] ) : '';

		$password = isset( $input['password'] ) ? (string) $input['password'] : '';
		if ( '' === trim( $password ) ) {
			$out['password'] = $current['password'];
		} else {
			$out['password'] = $password;
		}

		$cc = isset( $input['country_code'] ) ? strtoupper( preg_replace( '/[^A-Za-z]/', '', (string) $input['country_code'] ) ) : 'SA';
		$out['country_code']       = '' !== $cc ? substr( $cc, 0, 2 ) : 'SA';
		$out['country_name']       = isset( $input['country_name'] ) ? sanitize_text_field( $input['country_name'] ) : 'Saudi Arabia';
		$out['default_state_id']   = isset( $input['default_state_id'] ) ? absint( $input['default_state_id'] ) : 959;
		$out['send_on_processing'] = empty( $input['send_on_processing'] ) ? 'no' : 'yes';
		$out['dry_run']            = empty( $input['dry_run'] ) ? 'no' : 'yes';
		$out['debug_log']          = empty( $input['debug_log'] ) ? 'no' : 'yes';
		$out['update_status']      = empty( $input['update_status'] ) ? 'no' : 'yes';
		$out['map_delivering']     = isset( $input['map_delivering'] ) ? sanitize_title( $input['map_delivering'] ) : '';
		$out['map_delivered']      = isset( $input['map_delivered'] ) ? sanitize_title( $input['map_delivered'] ) : 'completed';
		$out['notify_customer']    = empty( $input['notify_customer'] ) ? 'no' : 'yes';
		$delay                     = isset( $input['retry_delay'] ) ? absint( $input['retry_delay'] ) : 15;
		$out['retry_delay']        = ( $delay >= 0 && $delay <= 1440 ) ? $delay : 15;

		$changed = ( $out['username'] !== $current['username'] )
			|| ( $out['password'] !== $current['password'] )
			|| ( $out['client_id'] !== $current['client_id'] )
			|| ( $out['api_key'] !== $current['api_key'] )
			|| ( $out['base_url'] !== $current['base_url'] );

		if ( $changed ) {
			$this->forget_token();
		}

		return $out;
	}

	private function forget_token() {
		delete_transient( self::TOKEN_TRANSIENT );
		delete_option( self::TOKEN_INFO );
	}

	/* ---------------------------------------------------------------------
	 * HTTP
	 * ------------------------------------------------------------------ */

	private function request( $method, $path, $body = null, $token = null ) {
		$creds = $this->creds();
		$url   = $creds['base_url'] . $path;

		$args = array(
			'method'  => $method,
			'timeout' => 45,
			'headers' => array(
				'X-Api-Key'    => $creds['api_key'],
				'X-Client-Id'  => $creds['client_id'],
				'Content-Type' => 'application/json',
				'Accept'       => 'application/json',
			),
		);

		if ( $token ) {
			$args['headers']['Authorization'] = 'Bearer ' . $token;
		}

		if ( null !== $body ) {
			$args['body'] = wp_json_encode( $body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION );
		}

		$response = wp_remote_request( $url, $args );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		return array(
			'url'    => $url,
			'method' => $method,
			'status' => (int) wp_remote_retrieve_response_code( $response ),
			'body'   => (string) wp_remote_retrieve_body( $response ),
		);
	}

	/**
	 * Replace anything credential-shaped before it reaches a note, a log or a screen.
	 */
	public function redact( $text ) {
		$text = (string) $text;

		$secrets = array();
		$creds   = $this->creds();
		if ( '' !== $creds['password'] ) {
			$secrets[] = $creds['password'];
		}
		if ( '' !== $creds['api_key'] ) {
			$secrets[] = $creds['api_key'];
		}
		$cached = get_transient( self::TOKEN_TRANSIENT );
		if ( is_string( $cached ) && '' !== $cached ) {
			$secrets[] = $cached;
		}

		foreach ( $secrets as $secret ) {
			if ( strlen( $secret ) >= 6 ) {
				$text = str_replace( $secret, '[redacted]', $text );
			}
		}

		$text = preg_replace( '/("token"\s*:\s*")([^"]*)(")/i', '${1}[redacted]${3}', $text );
		$text = preg_replace( '/(Bearer\s+)([A-Za-z0-9\-\._~\+\/]{12,}=*)/i', '${1}[redacted]', $text );

		return $text;
	}

	/**
	 * Turn a response body into something short enough for an order note.
	 */
	private function clip( $text, $max = 3500 ) {
		$text = (string) $text;
		if ( strlen( $text ) > $max ) {
			$text = substr( $text, 0, $max ) . '… [truncated]';
		}
		return $text;
	}

	/* ---------------------------------------------------------------------
	 * Auth token
	 * ------------------------------------------------------------------ */

	/**
	 * Return a bearer token, or WP_Error.
	 */
	public function get_token( $force = false ) {
		if ( ! $force ) {
			$cached = get_transient( self::TOKEN_TRANSIENT );
			if ( is_string( $cached ) && '' !== $cached ) {
				return $cached;
			}
		}

		$creds = $this->creds();
		if ( '' === $creds['username'] || '' === $creds['password'] || '' === $creds['client_id'] || '' === $creds['api_key'] ) {
			return new WP_Error( 'sundouq_missing_credentials', 'Sundouq API credentials are not filled in yet (username, password, client ID, API key).' );
		}

		$res = $this->request(
			'POST',
			'/api/Auth',
			array(
				'username' => $creds['username'],
				'password' => $creds['password'],
			),
			null
		);

		if ( is_wp_error( $res ) ) {
			return new WP_Error( 'sundouq_auth_http', 'Could not reach Sundouq: ' . $res->get_error_message() );
		}

		$this->last_auth = array(
			'status' => (int) $res['status'],
			'body'   => $this->redact( $res['body'] ),
		);

		$data  = json_decode( $res['body'], true );
		$inner = $this->payload_of( $data );
		$token = '';
		if ( isset( $inner['token'] ) ) {
			$token = (string) $inner['token'];
		}

		if ( '' === $token ) {
			return new WP_Error(
				'sundouq_auth_failed',
				sprintf( 'Sign-in call returned HTTP %d without a token.', $res['status'] ),
				array(
					'status' => $res['status'],
					'body'   => $this->redact( $res['body'] ),
				)
			);
		}

		$expires = $this->parse_expiry( isset( $inner['expiredToken'] ) ? (string) $inner['expiredToken'] : '' );
		$ttl     = $expires - time() - 300;
		if ( $ttl < 60 ) {
			$ttl = 60;
		}
		if ( $ttl > 7 * DAY_IN_SECONDS ) {
			$ttl = 7 * DAY_IN_SECONDS;
		}

		set_transient( self::TOKEN_TRANSIENT, $token, $ttl );
		update_option(
			self::TOKEN_INFO,
			array(
				'expires_at'  => $expires,
				'obtained_at' => time(),
				'email'       => isset( $inner['email'] ) ? sanitize_text_field( (string) $inner['email'] ) : '',
			),
			false
		);

		return $token;
	}

	/**
	 * expiredToken arrives as dd/mm/yyyy. Fall back to one day out.
	 */
	private function parse_expiry( $value ) {
		$value = trim( (string) $value );
		if ( preg_match( '#^(\d{1,2})/(\d{1,2})/(\d{4})$#', $value, $m ) ) {
			$ts = mktime( 0, 0, 0, (int) $m[2], (int) $m[1], (int) $m[3] );
			if ( $ts && $ts > time() ) {
				return $ts;
			}
		}
		return time() + DAY_IN_SECONDS;
	}

	/* ---------------------------------------------------------------------
	 * Order → payload
	 * ------------------------------------------------------------------ */

	public function build_payload( $order ) {
		$settings = $this->settings();
		$billing  = $order->get_address( 'billing' );
		$shipping = $order->get_address( 'shipping' );

		$use = $shipping;
		if ( empty( $use['address_1'] ) && ! empty( $billing['address_1'] ) ) {
			$use = $billing;
		}

		$full_name = trim( (string) $use['first_name'] . ' ' . (string) $use['last_name'] );
		if ( '' === $full_name ) {
			$full_name = trim( (string) $billing['first_name'] . ' ' . (string) $billing['last_name'] );
		}
		if ( '' === $full_name ) {
			$full_name = trim( $order->get_formatted_billing_full_name() );
		}

		$phone = trim( (string) $use['phone'] );
		if ( '' === $phone ) {
			$phone = trim( (string) $billing['phone'] );
		}

		$email = trim( (string) $billing['email'] );
		if ( '' === $email ) {
			$email = trim( (string) $use['email'] );
		}

		$products = array();
		foreach ( $order->get_items() as $item ) {
			$product = $item->get_product();
			$sku     = $product ? (string) $product->get_sku() : '';
			if ( '' === $sku ) {
				$pid = $item->get_variation_id() ? $item->get_variation_id() : $item->get_product_id();
				$sku = 'DE-' . $pid;
			}
			$sku        = (string) apply_filters( 'sundouq_api_product_sku', $sku, $item, $order );
			$products[] = array(
				'SKU'              => $sku,
				'Quantity'         => (int) $item->get_quantity(),
				'SpecialPackaging' => false,
			);
		}

		$street = trim( (string) $use['address_1'] );
		if ( '' === $street ) {
			$street = trim( (string) $billing['address_1'] );
		}
		$line2 = trim( (string) $use['address_2'] );
		if ( '' === $line2 ) {
			$line2 = trim( (string) $billing['address_2'] );
		}

		$building  = (string) $order->get_meta( '_sundouq_building' );
		$apartment = (string) $order->get_meta( '_sundouq_apartment' );
		if ( '' === $building && '' === $apartment && '' !== $line2 ) {
			$parsed    = $this->parse_building_apartment( $line2 );
			$building  = $parsed[0];
			$apartment = $parsed[1];
		}

		$landmark = (string) $order->get_meta( '_sundouq_landmark' );
		$lat      = (float) $order->get_meta( '_sundouq_latitude' );
		$lng      = (float) $order->get_meta( '_sundouq_longitude' );

		$city = trim( (string) $use['city'] );
		if ( '' === $city ) {
			$city = trim( (string) $billing['city'] );
		}

		$country_code = strtoupper( trim( (string) $use['country'] ) );
		if ( '' === $country_code ) {
			$country_code = strtoupper( trim( (string) $billing['country'] ) );
		}
		if ( '' === $country_code ) {
			$country_code = strtoupper( (string) $settings['country_code'] );
		}

		$state_text = trim( (string) $use['state'] );
		if ( '' === $state_text ) {
			$state_text = trim( (string) $billing['state'] );
		}

		$resolved = $this->resolve_state( $city, $state_text, $country_code, $order );
		$state_id = (int) $resolved[0];
		$state_by = $resolved[1];

		$full_address = trim( implode( ', ', array_filter( array( $street, $line2, $city ) ) ) );

		$is_cod   = ( 'cod' === $order->get_payment_method() );
		$reference = (string) apply_filters( 'sundouq_api_reference_id', (string) $order->get_id(), $order );

		$payload = array(
			'ReferenceId'       => $reference,
			'Products'          => $products,
			'SpecialPackaging'  => false,
			'COD'               => (bool) $is_cod,
			'CustomerFullName'  => $full_name,
			'CustomerPhone'     => $phone,
			'CustomerEmail'     => $email,
			'Address'           => array(
				'CountryCode' => $country_code,
				'CountryName' => (string) $settings['country_name'],
				'StateId'     => $state_id,
				'City'        => $city,
				'Street'      => $street,
				'FullAddress' => $full_address,
				'Building'    => (string) $building,
				'Apartment'   => (string) $apartment,
				'Landmark'    => (string) $landmark,
				'Latitude'    => (float) $lat,
				'Longitude'   => (float) $lng,
				'ZIPCode'     => trim( (string) $use['postcode'] ),
			),
			'Note'              => trim( (string) $order->get_customer_note() ),
		);

		if ( $is_cod ) {
			$payload['CodAmount'] = (float) $order->get_total();
		}

		$payload = apply_filters( 'sundouq_api_order_payload', $payload, $order );

		$missing = array();
		if ( '' === $full_name ) {
			$missing[] = 'CustomerFullName';
		}
		if ( '' === $phone ) {
			$missing[] = 'CustomerPhone';
		}
		if ( '' === $email ) {
			$missing[] = 'CustomerEmail';
		}
		if ( '' === $city ) {
			$missing[] = 'Address.City';
		}
		if ( '' === $full_address ) {
			$missing[] = 'Address.FullAddress';
		}
		if ( empty( $products ) ) {
			$missing[] = 'Products';
		}
		if ( $state_id <= 0 ) {
			$missing[] = 'Address.StateId';
		}

		if ( $missing ) {
			return new WP_Error(
				'sundouq_missing_fields',
				'Required order fields are empty: ' . implode( ', ', $missing ) . '. Fill them on the order and send again.',
				array( 'missing' => $missing )
			);
		}

		return array(
			'payload'    => $payload,
			'reference'  => $reference,
			'state_by'   => $state_by,
			'state_id'   => $state_id,
			'city'       => $city,
		);
	}

	/**
	 * Split a free-text second address line into building / apartment.
	 */
	private function parse_building_apartment( $line ) {
		$line = trim( (string) $line );
		$building  = '';
		$apartment = '';

		if ( preg_match( '/(?:building|bldg|bldg\.|مبنى|عمارة|عماره)\s*[:#\-]?\s*([0-9A-Za-z\-\/]+)/iu', $line, $m ) ) {
			$building = $m[1];
		}
		if ( preg_match( '/(?:apt|apartment|flat|unit|شقة|شقه)\s*[:#\-]?\s*([0-9A-Za-z\-\/]+)/iu', $line, $m ) ) {
			$apartment = $m[1];
		}
		if ( '' === $building && preg_match( '#^\s*(\d+)\s*[/\-]\s*(\d+)\s*$#', $line, $m ) ) {
			$building  = $m[1];
			$apartment = $m[2];
		}
		if ( '' === $building && '' === $apartment ) {
			$building = $line;
		}

		return array( $building, $apartment );
	}

	/**
	 * Map the order's city / state text to Sundouq's numeric StateId using the
	 * cached country + city list.
	 */
	private function resolve_state( $city, $state_text, $country_code, $order = null ) {
		if ( $order ) {
			$override = (int) $order->get_meta( self::META_STATE_ID );
			if ( $override > 0 ) {
				return array( $override, 'order override' );
			}
		}

		$needle_city  = $this->normalize_name( $city );
		$needle_state = $this->normalize_name( $state_text );
		$map          = get_option( self::CITIES_OPTION, array() );

		if ( is_array( $map ) && ! empty( $map['states'] ) && is_array( $map['states'] ) ) {
			$map_country = isset( $map['country_code'] ) ? strtoupper( (string) $map['country_code'] ) : '';
			if ( '' === $map_country || $map_country === strtoupper( (string) $country_code ) ) {
				foreach ( array( 'city', 'state' ) as $pass ) {
					$needle = ( 'city' === $pass ) ? $needle_city : $needle_state;
					if ( '' === $needle ) {
						continue;
					}
					foreach ( $map['states'] as $state ) {
						$names = array(
							$this->normalize_name( isset( $state['nameEn'] ) ? $state['nameEn'] : '' ),
							$this->normalize_name( isset( $state['nameAr'] ) ? $state['nameAr'] : '' ),
						);
						if ( in_array( $needle, $names, true ) && ! empty( $state['id'] ) ) {
							return array( (int) $state['id'], ( 'city' === $pass ) ? 'city match' : 'state match' );
						}
					}
				}
			}
		}

		$settings = $this->settings();
		return array( (int) $settings['default_state_id'], 'default' );
	}

	private function normalize_name( $value ) {
		$value = trim( (string) $value );
		if ( '' === $value ) {
			return '';
		}
		if ( function_exists( 'mb_strtolower' ) ) {
			$value = mb_strtolower( $value, 'UTF-8' );
		} else {
			$value = strtolower( $value );
		}
		$value = str_replace( array( 'ـ', 'أ', 'إ', 'آ', 'ى', 'ة' ), array( '', 'ا', 'ا', 'ا', 'ي', 'ه' ), $value );
		$value = preg_replace( '/\s+/u', ' ', $value );
		$value = trim( $value );
		$value = preg_replace( '/^ال/u', '', $value );
		return trim( $value );
	}

	/* ---------------------------------------------------------------------
	 * Sending
	 * ------------------------------------------------------------------ */

	public function maybe_send_on_processing( $order_id, $order = null ) {
		$settings = $this->settings();
		if ( 'yes' !== $settings['send_on_processing'] ) {
			return;
		}
		$this->send_order( $order_id, 'auto' );
	}

	public function manual_send( $order ) {
		if ( ! $order instanceof WC_Order ) {
			$order = wc_get_order( $order );
		}
		if ( ! $order ) {
			return;
		}
		$this->send_order( $order->get_id(), 'manual' );
	}

	/**
	 * Build and post one order. Returns true, an array (dry run) or WP_Error.
	 */
	public function send_order( $order_id, $context = 'auto' ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return new WP_Error( 'sundouq_no_order', 'Order not found.' );
		}

		$settings = $this->settings();

		if ( 'auto' === $context ) {
			$already = (string) $order->get_meta( self::META_SENT );
			if ( '' !== $already ) {
				$this->note( $order, sprintf( 'Skipped: order was already sent with reference %s.', $already ) );
				return new WP_Error( 'sundouq_already_sent', 'Order was already sent to Sundouq.' );
			}
		}

		$built = $this->build_payload( $order );
		if ( is_wp_error( $built ) ) {
			$this->note( $order, 'Not sent. ' . $built->get_error_message(), 'error' );
			return $built;
		}

		$payload   = $built['payload'];
		$reference = $built['reference'];

		if ( 'default' === $built['state_by'] ) {
			$this->note(
				$order,
				sprintf(
					'Warning: city "%s" was not found in Sundouq\'s city list, so StateId %d (the configured default) was used. Correct the city or set the StateId on the order if that is wrong.',
					$built['city'],
					$built['state_id']
				),
				'error'
			);
		}

		$payload_json = wp_json_encode( $payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION );

		if ( 'yes' === $settings['dry_run'] ) {
			$this->note( $order, "Dry run is on, nothing was sent. Payload that would be posted to /api/Order/Create:\n" . $this->clip( $this->redact( $payload_json ), 6000 ) );
			return array( 'dry_run' => true, 'payload' => $payload );
		}

		$token = $this->get_token( false );
		if ( is_wp_error( $token ) ) {
			$detail = '';
			if ( ! empty( $this->last_auth ) ) {
				$detail = sprintf( ' POST /api/Auth: HTTP %d. Response: %s', $this->last_auth['status'], $this->clip( $this->last_auth['body'] ) );
			}
			$this->note( $order, 'Sign-in failed.' . $detail . ' ' . $token->get_error_message(), 'error' );
			$order->update_meta_data( self::META_LAST, 'auth: ' . $token->get_error_code() );
			$order->save();
			return $token;
		}

		if ( ! empty( $this->last_auth ) ) {
			$this->note( $order, sprintf( 'Sign-in POST /api/Auth: HTTP %d. Response: %s', $this->last_auth['status'], $this->clip( $this->last_auth['body'] ) ) );
		} else {
			$this->note( $order, 'Using the saved Sundouq token; no new sign-in was needed.' );
		}

		$result = $this->request( 'POST', '/api/Order/Create', $payload, $token );

		if ( is_wp_error( $result ) ) {
			$this->note( $order, 'Create call failed at the network level: ' . $result->get_error_message(), 'error' );
			return $result;
		}

		// A cached token can be revoked early; refresh once and retry.
		if ( 401 === $result['status'] ) {
			$token = $this->get_token( true );
			if ( ! is_wp_error( $token ) ) {
				$result = $this->request( 'POST', '/api/Order/Create', $payload, $token );
				if ( is_wp_error( $result ) ) {
					$this->note( $order, 'Create retry failed at the network level: ' . $result->get_error_message(), 'error' );
					return $result;
				}
			}
		}

		$body   = $result['body'];
		$status = $result['status'];
		$data   = json_decode( $body, true );
		$flag   = $this->field( $data, 'isSuccess' );
		$ok     = ( $status >= 200 && $status < 300 ) && ( ! is_array( $data ) || null === $flag || true === $flag );

		$summary = sprintf(
			'POST /api/Order/Create (ReferenceId %s): HTTP %d. Response: %s',
			$reference,
			$status,
			$this->clip( $this->redact( $body ) )
		);

		$order->update_meta_data( self::META_LAST, $this->clip( $this->redact( $body ), 2000 ) );

		if ( $ok ) {
			$order->update_meta_data( self::META_SENT, $reference );
			$order->delete_meta_data( self::META_ERROR );
			$event = $this->parse_status_event( $this->payload_of( $data ) );
			if ( ! empty( $event ) ) {
				$this->apply_status( $order, $event, 'create' );
			}
			$order->add_order_note( '[Sundouq] ' . $summary );
			$this->log( 'Order ' . $order->get_id() . ' accepted. ' . $summary );
			$order->save();
			return true;
		}

		// Their API can answer with an error after it has already stored the
		// order. Read it back before calling it a failure, so nothing is sent twice.
		$read = $this->read_order( $reference );
		$read_payload = is_wp_error( $read ) ? array() : $this->payload_of( $read['data'] );
		if ( ! is_wp_error( $read ) && 200 === (int) $read['status'] && ! empty( $read_payload ) ) {
			$order->update_meta_data( self::META_SENT, $reference );
			$order->delete_meta_data( self::META_ERROR );
			$this->apply_status( $order, $this->parse_status_event( $read_payload ), 'read-back' );
			$order->add_order_note(
				sprintf(
					'[Sundouq] The create call answered HTTP %d, but the order exists at Sundouq (read back). Marked as sent and not retried. Their answer was: %s',
					$status,
					$this->clip( $this->redact( $body ) )
				)
			);
			$order->save();
			return true;
		}

		$their_message = $this->api_message( $body );
		$this->note( $order, 'Order was NOT accepted. ' . $summary, 'error' );
		$this->record_failure( $order, $status, $body );

		if ( 409 === $status ) {
			$this->note( $order, sprintf( 'Sundouq says reference %s was already used%s. Change the ReferenceId filter or read the existing order before sending again.', $reference, '' !== $their_message ? ' ("' . $their_message . '")' : '' ), 'error' );
		}

		$order->save();
		return new WP_Error( 'sundouq_rejected', sprintf( 'Sundouq rejected the order (HTTP %d).', $status ), array( 'status' => $status, 'body' => $body ) );
	}

	private function note( $order, $message, $type = 'info' ) {
		$order->add_order_note( '[Sundouq] ' . $this->clip( $message ), 0, false );
		$this->log( 'Order ' . $order->get_id() . ': ' . $message, $type );
	}

	private function log( $message, $type = 'info' ) {
		$settings = $this->settings();
		if ( 'yes' !== $settings['debug_log'] ) {
			return;
		}
		if ( ! function_exists( 'wc_get_logger' ) ) {
			return;
		}
		$level = ( 'error' === $type ) ? 'error' : 'info';
		wc_get_logger()->log( $level, $this->redact( $message ), array( 'source' => 'sundouq-api' ) );
	}

	/* ---------------------------------------------------------------------
	 * Customer messages
	 * ------------------------------------------------------------------ */

	/** English or Arabic, following the site language. */
	private function t( $en, $ar ) {
		return ( 0 === strpos( (string) get_locale(), 'ar' ) ) ? $ar : $en;
	}

	/**
	 * Email the customer the new step and the tracking number, once per step.
	 */
	private function notify_customer( $order, $number, $tracking ) {
		$settings = $this->settings();
		if ( 'yes' !== $settings['notify_customer'] || $number <= 0 ) {
			return;
		}
		$email = (string) $order->get_billing_email();
		if ( ! is_email( $email ) ) {
			return;
		}
		if ( (string) $number === (string) $order->get_meta( self::META_NOTIFIED ) ) {
			return;
		}

		$label   = $this->status_label( $number, (string) $order->get_meta( self::META_STATUS_NAME ) );
		$subject = sprintf(
			$this->t( 'Your order %1$s: %2$s', 'أوردرك %1$s: %2$s' ),
			$order->get_order_number(),
			$label
		);

		$body  = '<div style="font-family:Arial,Helvetica,sans-serif;font-size:14px;line-height:1.8;color:#222222">';
		$body .= '<h2 style="font-size:18px;margin:0 0 12px">' . esc_html( $subject ) . '</h2>';
		$body .= '<p>' . esc_html( $this->t( 'Order number', 'رقم الأوردر' ) ) . ': <strong>' . esc_html( $order->get_order_number() ) . '</strong></p>';
		$body .= '<p>' . esc_html( $this->t( 'Status', 'الحالة' ) ) . ': <strong>' . esc_html( $label ) . '</strong>';
		$when  = (int) $order->get_meta( self::META_STATUS_TIME );
		if ( $when ) {
			$body .= ' (' . esc_html( wp_date( 'j M Y H:i', $when ) ) . ')';
		}
		$body .= '</p>';
		if ( '' !== (string) $tracking ) {
			$body .= '<p>' . esc_html( $this->t( 'Tracking number', 'رقم التتبع' ) ) . ': <strong>' . esc_html( $tracking ) . '</strong></p>';
		}
		$url = (string) $order->get_meta( self::META_TRACKING_URL );
		if ( '' === $url ) {
			$url = (string) $order->get_meta( self::META_COURIER_URL );
		}
		if ( '' !== $url ) {
			$body .= '<p><a href="' . esc_url( $url ) . '">' . esc_html( $this->t( 'Follow the shipment', 'تابع الشيبمنت' ) ) . '</a></p>';
		}
		$view = (string) $order->get_view_order_url();
		if ( '' !== $view ) {
			$body .= '<p><a href="' . esc_url( $view ) . '">' . esc_html( $this->t( 'Your order in the shop', 'أوردرك في المتجر' ) ) . '</a></p>';
		}
		$body .= '</div>';

		$subject = (string) apply_filters( 'sundouq_api_email_subject', $subject, $order, $number );
		$body    = (string) apply_filters( 'sundouq_api_email_body', $body, $order, $number );

		$sent = false;
		if ( function_exists( 'WC' ) && WC()->mailer() ) {
			$sent = (bool) WC()->mailer()->send( $email, $subject, $body, 'Content-Type: text/html; charset=UTF-8' );
		}
		if ( $sent ) {
			$order->update_meta_data( self::META_NOTIFIED, (string) $number );
			$order->save();
			$this->note( $order, sprintf( 'Customer emailed the shipment update (%s) to %s.', $label, $email ) );
		} else {
			$this->note( $order, 'The customer email could not be sent. Check the WooCommerce email settings.', 'error' );
		}
	}

	/* ---------------------------------------------------------------------
	 * Public tracking page
	 * ------------------------------------------------------------------ */

	/** Simple per-IP throttle for the public form. */
	private function tracking_blocked() {
		$ip  = isset( $_SERVER['REMOTE_ADDR'] ) ? (string) $_SERVER['REMOTE_ADDR'] : 'unknown';
		$key = 'sundouq_track_' . md5( $ip );
		$n   = (int) get_transient( $key );
		if ( $n >= 20 ) {
			return true;
		}
		set_transient( $key, $n + 1, 10 * MINUTE_IN_SECONDS );
		return false;
	}

	/**
	 * [sundouq_tracking] - the order number and the tracking code, nothing else.
	 */
	public function tracking_page( $atts = array() ) {
		$order_number = '';
		$code         = '';
		$error        = '';
		$panel        = '';

		if ( isset( $_POST['sundouq_track'] ) ) {
			$nonce = isset( $_POST['sundouq_track_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['sundouq_track_nonce'] ) ) : '';
			if ( ! wp_verify_nonce( $nonce, 'sundouq_track' ) ) {
				$error = $this->t( 'Please try again.', 'حاول تاني.' );
			} elseif ( $this->tracking_blocked() ) {
				$error = $this->t( 'Too many tries. Wait a few minutes and try again.', 'محاولات كتير. استنى شوية وجرب تاني.' );
			} else {
				$order_number = isset( $_POST['sundouq_order'] ) ? sanitize_text_field( wp_unslash( $_POST['sundouq_order'] ) ) : '';
				$code         = isset( $_POST['sundouq_code'] ) ? sanitize_text_field( wp_unslash( $_POST['sundouq_code'] ) ) : '';
				$panel        = $this->tracking_result( $order_number, $code, $error );
			}
		}

		ob_start();
		?>
		<form class="sundouq-tracking-form" method="post">
			<p>
				<label for="sundouq_order"><?php echo esc_html( $this->t( 'Order number', 'رقم الأوردر' ) ); ?></label><br>
				<input type="text" id="sundouq_order" name="sundouq_order" value="<?php echo esc_attr( $order_number ); ?>" required>
			</p>
			<p>
				<label for="sundouq_code"><?php echo esc_html( $this->t( 'Tracking code', 'كود التتبع' ) ); ?></label><br>
				<input type="text" id="sundouq_code" name="sundouq_code" value="<?php echo esc_attr( $code ); ?>" required>
			</p>
			<?php wp_nonce_field( 'sundouq_track', 'sundouq_track_nonce' ); ?>
			<p><button type="submit" name="sundouq_track" value="1"><?php echo esc_html( $this->t( 'Track', 'تتبع' ) ); ?></button></p>
		</form>
		<?php
		if ( '' !== $error ) {
			echo '<p class="sundouq-tracking-error">' . esc_html( $error ) . '</p>';
		}
		echo $panel; // Escaped inside tracking_result().
		return (string) ob_get_clean();
	}

	private function tracking_result( $order_number, $code, &$error ) {
		$order_number = trim( (string) $order_number );
		$code         = strtoupper( preg_replace( '/[[:space:]]+/', '', (string) $code ) );
		if ( '' === $order_number || '' === $code ) {
			$error = $this->t( 'Enter the order number and the tracking code.', 'اكتب رقم الأوردر وكود التتبع.' );
			return '';
		}

		$order  = $this->find_order_by_reference( $order_number );
		$stored = $order ? strtoupper( preg_replace( '/[[:space:]]+/', '', (string) $order->get_meta( self::META_TRACKING ) ) ) : '';
		if ( ! $order || '' === $stored || ! hash_equals( $stored, $code ) ) {
			$error = $this->t( 'No shipment matches that order number and tracking code.', 'مفيش شيبمنت مطابق لرقم الأوردر وكود التتبع.' );
			return '';
		}

		$label  = $this->shipment_label( $order );
		$when   = (int) $order->get_meta( self::META_STATUS_TIME );

		$out  = '<div class="sundouq-tracking-result">';
		$out .= '<h3>' . esc_html( $this->t( 'Shipment', 'الشيبمنت' ) ) . '</h3>';
		$out .= '<p>' . esc_html( $this->t( 'Order number', 'رقم الأوردر' ) ) . ': <strong>' . esc_html( $order->get_order_number() ) . '</strong></p>';
		$out .= '<p>' . esc_html( $this->t( 'Status', 'الحالة' ) ) . ': <strong>' . esc_html( $label ) . '</strong></p>';
		if ( $when ) {
			$out .= '<p>' . esc_html( $this->t( 'Last update', 'آخر تحديث' ) ) . ': ' . esc_html( wp_date( 'j M Y H:i', $when ) ) . '</p>';
		}
		$out .= '<p>' . esc_html( $this->t( 'Tracking number', 'رقم التتبع' ) ) . ': <strong>' . esc_html( (string) $order->get_meta( self::META_TRACKING ) ) . '</strong></p>';
		$url  = (string) $order->get_meta( self::META_TRACKING_URL );
		if ( '' === $url ) {
			$url = (string) $order->get_meta( self::META_COURIER_URL );
		}
		if ( '' !== $url ) {
			$out .= '<p><a href="' . esc_url( $url ) . '" target="_blank" rel="noopener">' . esc_html( $this->t( 'Follow the shipment', 'تابع الشيبمنت' ) ) . '</a></p>';
		}
		$out .= '</div>';
		return $out;
	}

	/* ---------------------------------------------------------------------
	 * Shipments screen (shop managers only)
	 * ------------------------------------------------------------------ */

	private function sent_orders( $limit, $error_only ) {
		return wc_get_orders(
			array(
				'limit'      => $limit,
				'status'     => 'any',
				'orderby'    => 'date',
				'order'      => 'DESC',
				'meta_query' => array(
					array(
						'key'     => $error_only ? self::META_ERROR : self::META_SENT,
						'compare' => 'EXISTS',
					),
				),
			)
		);
	}

	private function admin_notice_text( $notice ) {
		$map = array(
			'sent'      => array( 'Order sent to Sundouq. Read the order notes for their answer.', 'الأوردر اتبعت لصندوق. شوف ملاحظات الأوردر للرد.' ),
			'failed'    => array( 'The call failed. The reason is in the order notes and in the Last error column.', 'النداء فشل. السبب في ملاحظات الأوردر وعمود آخر خطأ.' ),
			'cancelled' => array( 'Cancel sent to Sundouq. Read the order notes for their answer.', 'طلب الإلغاء اتبعت لصندوق. شوف ملاحظات الأوردر للرد.' ),
			'missing'   => array( 'That order no longer exists.', 'الأوردر ده مش موجود.' ),
		);
		$text = isset( $map[ $notice ] ) ? $map[ $notice ] : array( 'Done.', 'تم.' );
		return $this->t( $text[0], $text[1] );
	}

	public function render_shipments_page() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html( $this->t( 'You are not allowed to see this page.', 'مش مسموح لك تشوف الصفحة دي.' ) ) );
		}
		$notice = isset( $_GET['sundouq_notice'] ) ? sanitize_text_field( wp_unslash( $_GET['sundouq_notice'] ) ) : '';
		$orders = $this->sent_orders( 200, false );
		$errors = $this->sent_orders( 50, true );
		?>
		<div class="wrap">
			<h1><?php echo esc_html( $this->t( 'Sundouq shipments', 'شيبمنتات صندوق' ) ); ?></h1>
			<?php if ( '' !== $notice ) : ?>
				<div class="notice <?php echo ( 'failed' === $notice || 'missing' === $notice ) ? 'notice-error' : 'notice-success'; ?> is-dismissible">
					<p><?php echo esc_html( $this->admin_notice_text( $notice ) ); ?></p>
				</div>
			<?php endif; ?>
			<p><?php echo esc_html( $this->t( 'Every order this plugin sent to Sundouq, newest first. Send and Retry post it again; Cancel cancels the shipment at Sundouq. The buttons do the same as the order screen actions.', 'كل أوردر البلجن بعته لصندوق، الأحدث الأول. Send و Retry يبعتوا تاني، و Cancel يلغي الشيبمنت عند صندوق. نفس أزرار شاشة الأوردر.' ) ); ?></p>
			<table class="widefat striped">
				<thead>
					<tr>
						<th><?php echo esc_html( $this->t( 'Order', 'الأوردر' ) ); ?></th>
						<th><?php echo esc_html( $this->t( 'Date', 'التاريخ' ) ); ?></th>
						<th><?php echo esc_html( $this->t( 'Shop status', 'حالة المتجر' ) ); ?></th>
						<th><?php echo esc_html( $this->t( 'Reference', 'المرجع' ) ); ?></th>
						<th><?php echo esc_html( $this->t( 'Sundouq status', 'حالة صندوق' ) ); ?></th>
						<th><?php echo esc_html( $this->t( 'Tracking', 'التتبع' ) ); ?></th>
						<th><?php echo esc_html( $this->t( 'Last error', 'آخر خطأ' ) ); ?></th>
						<th><?php echo esc_html( $this->t( 'Actions', 'إجراءات' ) ); ?></th>
					</tr>
				</thead>
				<tbody>
				<?php if ( empty( $orders ) ) : ?>
					<tr><td colspan="8"><?php echo esc_html( $this->t( 'Nothing has been sent to Sundouq yet.', 'مفيش حاجة اتبعتت لصندوق لسه.' ) ); ?></td></tr>
				<?php else : ?>
					<?php foreach ( $orders as $order ) : ?>
						<?php
						$sent   = (string) $order->get_meta( self::META_SENT );
						$number = (int) $order->get_meta( self::META_STATUS );
						$label  = $this->shipment_label( $order );
						$error  = (string) $order->get_meta( self::META_ERROR );
						$track  = (string) $order->get_meta( self::META_TRACKING );
						$created = $order->get_date_created();
						?>
						<tr>
							<td><a href="<?php echo esc_url( $order->get_edit_order_url() ); ?>">#<?php echo esc_html( $order->get_order_number() ); ?></a></td>
							<td><?php echo esc_html( $created ? $created->date_i18n( 'j M Y H:i' ) : '' ); ?></td>
							<td><?php echo esc_html( wc_get_order_status_name( $order->get_status() ) ); ?></td>
							<td><?php echo esc_html( $sent ); ?></td>
							<td><?php echo esc_html( $label ); ?></td>
							<td><?php echo esc_html( $track ); ?></td>
							<td><?php echo esc_html( $error ); ?></td>
							<td>
								<?php if ( '' === $sent ) : ?>
									<?php $this->action_button( 'send', $order, $this->t( 'Send', 'إرسال' ), 'button button-small' ); ?>
								<?php endif; ?>
								<?php if ( '' !== $error ) : ?>
									<?php $this->action_button( 'retry', $order, $this->t( 'Retry', 'إعادة' ), 'button button-small' ); ?>
								<?php endif; ?>
								<?php if ( '' !== $sent && '' === (string) $order->get_meta( self::META_CANCELLED ) ) : ?>
									<?php $this->action_button( 'cancel', $order, $this->t( 'Cancel', 'إلغاء' ), 'button button-small' ); ?>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
				<?php endif; ?>
				</tbody>
			</table>

			<h2><?php echo esc_html( $this->t( 'Failures', 'الفشل' ) ); ?></h2>
			<?php if ( empty( $errors ) ) : ?>
				<p><?php echo esc_html( $this->t( 'No failures recorded.', 'مفيش فشل متسجل.' ) ); ?></p>
			<?php else : ?>
				<table class="widefat striped">
					<thead>
						<tr>
							<th><?php echo esc_html( $this->t( 'Order', 'الأوردر' ) ); ?></th>
							<th><?php echo esc_html( $this->t( 'Reason', 'السبب' ) ); ?></th>
							<th><?php echo esc_html( $this->t( 'Actions', 'إجراءات' ) ); ?></th>
						</tr>
					</thead>
					<tbody>
					<?php foreach ( $errors as $order ) : ?>
						<tr>
							<td><a href="<?php echo esc_url( $order->get_edit_order_url() ); ?>">#<?php echo esc_html( $order->get_order_number() ); ?></a></td>
							<td><?php echo esc_html( (string) $order->get_meta( self::META_ERROR ) ); ?></td>
							<td><?php $this->action_button( 'retry', $order, $this->t( 'Retry', 'إعادة' ), 'button button-small' ); ?></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		</div>
		<?php
	}

	private function action_button( $what, $order, $label, $class ) {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block;margin:0 4px 4px 0">
			<input type="hidden" name="action" value="sundouq_api_admin_<?php echo esc_attr( $what ); ?>">
			<input type="hidden" name="order_id" value="<?php echo esc_attr( $order->get_id() ); ?>">
			<?php wp_nonce_field( 'sundouq_admin_' . $what . '_' . $order->get_id() ); ?>
			<button type="submit" class="<?php echo esc_attr( $class ); ?>"><?php echo esc_html( $label ); ?></button>
		</form>
		<?php
	}

	public function handle_admin_send() {
		$this->admin_order_action( 'send' );
	}

	public function handle_admin_retry() {
		$this->admin_order_action( 'retry' );
	}

	public function handle_admin_cancel() {
		$this->admin_order_action( 'cancel' );
	}

	private function admin_order_action( $what ) {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html( $this->t( 'You are not allowed to do that.', 'مش مسموح لك بالعملية دي.' ) ) );
		}
		$order_id = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
		check_admin_referer( 'sundouq_admin_' . $what . '_' . $order_id );
		$order = $order_id ? wc_get_order( $order_id ) : false;
		if ( ! $order ) {
			wp_safe_redirect( add_query_arg( array( 'page' => 'sundouq-shipments', 'sundouq_notice' => 'missing' ), admin_url( 'admin.php' ) ) );
			exit;
		}

		if ( 'cancel' === $what ) {
			$result = $this->cancel_order( $order_id, 'manual' );
			$notice = is_wp_error( $result ) ? 'failed' : 'cancelled';
		} else {
			if ( 'retry' === $what ) {
				$order->delete_meta_data( self::META_ERROR );
				$order->update_meta_data( self::META_RETRY, 0 );
				$order->save();
			}
			$result = $this->send_order( $order_id, 'manual' );
			$notice = is_wp_error( $result ) ? 'failed' : 'sent';
		}

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'           => 'sundouq-shipments',
					'sundouq_notice' => $notice,
					'sundouq_order'  => $order_id,
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/* ---------------------------------------------------------------------
	 * Failures and one automatic retry
	 * ------------------------------------------------------------------ */

	private function record_failure( $order, $status, $body ) {
		$message = $this->api_message( $body );
		$text    = sprintf( 'HTTP %d', (int) $status );
		if ( '' !== $message ) {
			$text .= ': ' . $message;
		}
		$order->update_meta_data( self::META_ERROR, $text );
		$order->save();
		$this->schedule_retry( $order );
	}

	/**
	 * One retry only, as a single scheduled event, and never for an order
	 * that already exists at Sundouq.
	 */
	private function schedule_retry( $order ) {
		$settings = $this->settings();
		$delay    = (int) $settings['retry_delay'];
		if ( $delay < 1 ) {
			return;
		}
		if ( '' !== (string) $order->get_meta( self::META_SENT ) ) {
			return;
		}
		if ( (int) $order->get_meta( self::META_RETRY ) >= 1 ) {
			return;
		}
		$args = array( (int) $order->get_id() );
		if ( wp_next_scheduled( self::CRON_RETRY, $args ) ) {
			return;
		}
		wp_schedule_single_event( time() + ( $delay * MINUTE_IN_SECONDS ), self::CRON_RETRY, $args );
		$this->note( $order, sprintf( 'One automatic retry is scheduled in %d minutes.', $delay ) );
	}

	public function run_retry( $order_id ) {
		$order = wc_get_order( absint( $order_id ) );
		if ( ! $order ) {
			return;
		}
		if ( '' !== (string) $order->get_meta( self::META_SENT ) ) {
			return;
		}
		$count = (int) $order->get_meta( self::META_RETRY );
		if ( $count >= 1 ) {
			return;
		}
		$order->update_meta_data( self::META_RETRY, $count + 1 );
		$order->save();
		$this->note( $order, 'Automatic retry: sending the order again (1 of 1).' );
		$this->send_order( $order->get_id(), 'retry' );
	}

	/* ---------------------------------------------------------------------
	 * Order screen
	 * ------------------------------------------------------------------ */

	public function order_actions( $actions ) {
		$actions['sundouq_api_send']   = 'Send to Sundouq (API v2)';
		$actions['sundouq_api_cancel']  = 'Cancel on Sundouq';
		$actions['sundouq_api_refresh'] = 'Check status at Sundouq';
		return $actions;
	}

	/* ---------------------------------------------------------------------
	 * Cancelling at Sundouq
	 * ------------------------------------------------------------------ */

	public function manual_cancel( $order ) {
		if ( ! $order instanceof WC_Order ) {
			$order = wc_get_order( $order );
		}
		if ( ! $order ) {
			return;
		}
		$this->cancel_order( $order->get_id(), 'manual' );
	}

	public function cancel_on_status( $order_id ) {
		$this->cancel_order( $order_id, 'auto' );
	}

	/**
	 * POST /api/Order/Cancel/{ReferenceId} - no body, bearer token only.
	 */
	public function cancel_order( $order_id, $context = 'auto' ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return new WP_Error( 'sundouq_no_order', 'Order not found.' );
		}

		$reference = (string) $order->get_meta( self::META_SENT );

		if ( '' === $reference ) {
			if ( 'manual' === $context ) {
				$this->note( $order, 'Nothing to cancel: this order was never sent to Sundouq.' );
			}
			return new WP_Error( 'sundouq_not_sent', 'Order was never sent to Sundouq.' );
		}

		if ( '' !== (string) $order->get_meta( self::META_CANCELLED ) ) {
			if ( 'manual' === $context ) {
				$this->note( $order, sprintf( 'Already cancelled at Sundouq for reference %s; nothing was sent again.', $reference ) );
			}
			return true;
		}

		$token = $this->get_token( false );
		if ( is_wp_error( $token ) ) {
			$this->note( $order, 'Cancel failed at sign-in. ' . $token->get_error_message(), 'error' );
			return $token;
		}

		$path = '/api/Order/Cancel/' . rawurlencode( $reference );
		$res  = $this->request( 'POST', $path, null, $token );

		if ( is_wp_error( $res ) ) {
			$this->note( $order, 'Cancel call failed at the network level: ' . $res->get_error_message(), 'error' );
			return $res;
		}

		if ( 401 === $res['status'] ) {
			$token = $this->get_token( true );
			if ( ! is_wp_error( $token ) ) {
				$res = $this->request( 'POST', $path, null, $token );
			}
			if ( is_wp_error( $res ) ) {
				$this->note( $order, 'Cancel retry failed at the network level: ' . $res->get_error_message(), 'error' );
				return $res;
			}
		}

		$summary = sprintf(
			'POST /api/Order/Cancel/%s: HTTP %d. Response: %s',
			$reference,
			$res['status'],
			$this->clip( $this->redact( $res['body'] ) )
		);

		$order->update_meta_data( self::META_LAST, $this->clip( $this->redact( $res['body'] ), 2000 ) );

		if ( $res['status'] >= 200 && $res['status'] < 300 ) {
			$order->update_meta_data( self::META_CANCELLED, time() );
			$order->add_order_note( '[Sundouq] Order cancelled at Sundouq. ' . $summary );
			$this->log( 'Order ' . $order->get_id() . ' cancelled at Sundouq. ' . $summary );
			$order->save();
			return true;
		}

		// Same trap as on create: they may cancel the order and still answer
		// with an error. Read it back and believe the order, not the status code.
		$read = $this->read_order( $reference );
		$read_payload = is_wp_error( $read ) ? array() : $this->payload_of( $read['data'] );
		$read_event   = $this->parse_status_event( $read_payload );
		if ( ! is_wp_error( $read ) && ! empty( $read_payload ) ) {
			if ( isset( $read_event['order_status_number'] ) && 6 === (int) $read_event['order_status_number'] ) {
				$order->update_meta_data( self::META_CANCELLED, time() );
				$this->apply_status( $order, $read_event, 'read-back' );
				$order->add_order_note(
					sprintf(
						'[Sundouq] The cancel call answered HTTP %d, but the order is cancelled at Sundouq (read back). Nothing more was sent. Their answer was: %s',
						$res['status'],
						$this->clip( $this->redact( $res['body'] ) )
					)
				);
				$order->save();
				return true;
			}
		}

		$their_message = $this->api_message( $res['body'] );
		if ( 409 === $res['status'] ) {
			$this->note( $order, sprintf( 'Sundouq refused the cancel with HTTP 409%s, so the shipment cannot be cancelled in its current state. %s', '' !== $their_message ? ' ("' . $their_message . '")' : '', $summary ), 'error' );
			$order->save();
			return new WP_Error( 'sundouq_cancel_conflict', 'Sundouq says the shipment can no longer be cancelled.' );
		}

		$cannot_confirm = '';
		if ( ! is_wp_error( $read ) && 200 === (int) $read['status'] && ! isset( $read_event['order_status_number'] ) ) {
			$cannot_confirm = sprintf( ' Their read answer (HTTP %d) carries no status, so the cancel cannot be confirmed through the API; check the shipment on their tracking page before treating it as failed.', (int) $read['status'] );
		}
		$this->note( $order, 'Cancel was NOT accepted. ' . $summary . $cannot_confirm, 'error' );
		$order->save();
		return new WP_Error( 'sundouq_cancel_failed', sprintf( 'Sundouq refused the cancel (HTTP %d).', $res['status'] ) );
	}

	/* ---------------------------------------------------------------------
	 * Reading the order back from Sundouq
	 * ------------------------------------------------------------------ */

	/**
	 * GET /api/Order/{ReferenceId}. Returns status, raw body and decoded data.
	 */
	private function read_order( $reference ) {
		$token = $this->get_token( false );
		if ( is_wp_error( $token ) ) {
			return $token;
		}

		$path = '/api/Order/' . rawurlencode( $reference );
		$res  = $this->request( 'GET', $path, null, $token );

		if ( is_wp_error( $res ) ) {
			return $res;
		}

		if ( 401 === $res['status'] ) {
			$token = $this->get_token( true );
			if ( ! is_wp_error( $token ) ) {
				$res = $this->request( 'GET', $path, null, $token );
			}
			if ( is_wp_error( $res ) ) {
				return $res;
			}
		}

		$data = json_decode( $res['body'], true );

		return array(
			'status' => (int) $res['status'],
			'body'   => (string) $res['body'],
			'data'   => is_array( $data ) ? $data : array(),
		);
	}

	/**
	 * Read one key from a decoded answer whatever its casing. Their endpoints
	 * disagree: /api/Auth answers camelCase, the Order endpoints answer
	 * PascalCase ("Data", "IsSuccess", "Message").
	 */
	private function field( $array, $key ) {
		if ( ! is_array( $array ) ) {
			return null;
		}
		if ( array_key_exists( $key, $array ) ) {
			return $array[ $key ];
		}
		$wanted = strtolower( (string) $key );
		foreach ( $array as $k => $v ) {
			if ( strtolower( (string) $k ) === $wanted ) {
				return $v;
			}
		}
		return null;
	}

	/** The Data object of any answer, whatever its casing. */
	private function payload_of( $body ) {
		$data = $this->field( $body, 'data' );
		return is_array( $data ) ? $data : array();
	}

	/**
	 * Pull the fields we care about out of whatever their read returns.
	 */
	private function parse_status_event( $payload ) {
		$event = array();
		if ( ! is_array( $payload ) ) {
			return $event;
		}

		foreach ( array( 'order_status_number', 'orderStatusNumber', 'status_number', 'statusNumber', 'statusCode' ) as $key ) {
			if ( isset( $payload[ $key ] ) && is_numeric( $payload[ $key ] ) ) {
				$event['order_status_number'] = (int) $payload[ $key ];
				break;
			}
		}
		foreach ( array( 'order_status', 'orderStatus', 'status', 'Status', 'status_name' ) as $key ) {
			if ( isset( $payload[ $key ] ) && is_string( $payload[ $key ] ) && '' !== trim( $payload[ $key ] ) ) {
				$event['order_status'] = trim( $payload[ $key ] );
				break;
			}
		}
		foreach ( array( 'tracking_number', 'trackingNumber' ) as $key ) {
			if ( ! empty( $payload[ $key ] ) && is_string( $payload[ $key ] ) ) {
				$event['tracking_number'] = $payload[ $key ];
				break;
			}
		}
		foreach ( array( 'tracking_url', 'trackingUrl' ) as $key ) {
			if ( ! empty( $payload[ $key ] ) && is_string( $payload[ $key ] ) ) {
				$event['tracking_url'] = $payload[ $key ];
				break;
			}
		}
		foreach ( array( 'waybill_url', 'waybillUrl' ) as $key ) {
			if ( ! empty( $payload[ $key ] ) && is_string( $payload[ $key ] ) ) {
				$event['waybill_url'] = $payload[ $key ];
				break;
			}
		}
		foreach ( array( 'TrakingCargo', 'trackingCargo', 'cargo_url' ) as $key ) {
			if ( ! empty( $payload[ $key ] ) && is_string( $payload[ $key ] ) ) {
				$event['TrakingCargo'] = $payload[ $key ];
				break;
			}
		}

		if ( ! isset( $event['order_status_number'] ) && isset( $event['order_status'] ) ) {
			$event['order_status_number'] = $this->status_number_from_name( $event['order_status'] );
		}

		return $event;
	}

	private function status_number_from_name( $name ) {
		$key = strtolower( trim( (string) $name ) );
		$map = array(
			'in_progress'  => 1,
			'in progress'  => 1,
			'processing'   => 1,
			'received'     => 1,
			'completed'    => 2,
			'prepared'     => 2,
			'ready'        => 2,
			'delivering'   => 3,
			'in_transit'   => 3,
			'in transit'   => 3,
			'shipped'      => 3,
			'out_for_delivery' => 3,
			'delivered'    => 4,
			'cancelled'    => 6,
			'canceled'     => 6,
			'return'       => 8,
			'returned'     => 8,
		);
		return isset( $map[ $key ] ) ? $map[ $key ] : 0;
	}

	/**
	 * Their "Message" field, for notes that quote them instead of guessing.
	 */
	private function api_message( $body ) {
		$data = json_decode( (string) $body, true );
		if ( is_array( $data ) ) {
			foreach ( array( 'Message', 'message' ) as $key ) {
				if ( ! empty( $data[ $key ] ) && is_string( $data[ $key ] ) ) {
					return sanitize_text_field( $data[ $key ] );
				}
			}
		}
		return '';
	}

	/* ---------------------------------------------------------------------
	 * Status, tracking and the customer view
	 * ------------------------------------------------------------------ */

	public function manual_refresh( $order ) {
		if ( ! $order instanceof WC_Order ) {
			$order = wc_get_order( $order );
		}
		if ( ! $order ) {
			return;
		}
		$this->check_status( $order->get_id(), true );
	}

	/**
	 * Read the order from Sundouq and apply whatever status it carries.
	 */
	public function check_status( $order_id, $verbose = false ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return new WP_Error( 'sundouq_no_order', 'Order not found.' );
		}

		$reference = (string) $order->get_meta( self::META_SENT );
		if ( '' === $reference ) {
			if ( $verbose ) {
				$this->note( $order, 'Nothing to check: this order was never sent to Sundouq.' );
			}
			return new WP_Error( 'sundouq_not_sent', 'Order was never sent to Sundouq.' );
		}

		$read = $this->read_order( $reference );
		if ( is_wp_error( $read ) ) {
			$this->note( $order, 'Status check failed: ' . $read->get_error_message(), 'error' );
			return $read;
		}

		$payload = $this->payload_of( $read['data'] );
		$event   = $this->parse_status_event( $payload );

		if ( ! empty( $event['order_status_number'] ) || ! empty( $event['tracking_number'] ) ) {
			$this->apply_status( $order, $event, 'read-back' );
			if ( $verbose && empty( $event['order_status_number'] ) ) {
				$this->note(
					$order,
					sprintf(
						'GET /api/Order/%s: HTTP %d. Tracking %s. Their read answer carries no status field, so status changes come from the webhook. Body: %s',
						$reference,
						$read['status'],
						(string) $order->get_meta( self::META_TRACKING ),
						$this->clip( $this->redact( $read['body'] ) )
					)
				);
			}
			return $event;
		}

		if ( $verbose ) {
			$this->note(
				$order,
				sprintf(
					'GET /api/Order/%s: HTTP %d. Their answer carries no status yet, so status changes come from the webhook. Body: %s',
					$reference,
					$read['status'],
					$this->clip( $this->redact( $read['body'] ) )
				)
			);
		}

		return array();
	}

	/**
	 * What to show for an order: the last status Sundouq reported, or the
	 * truth we do know when no event has arrived yet.
	 */
	private function shipment_label( $order ) {
		$number = (int) $order->get_meta( self::META_STATUS );
		if ( $number > 0 ) {
			return $this->status_label( $number, (string) $order->get_meta( self::META_STATUS_NAME ) );
		}
		if ( '' !== (string) $order->get_meta( self::META_CANCELLED ) ) {
			return $this->t( 'Cancelled at Sundouq', 'ملغي عند صندوق' );
		}
		return $this->t( 'No status event yet', 'لسه مفيش تحديث حالة' );
	}

	private function status_label( $number, $name = '' ) {
		$labels = array(
			1 => 'Being prepared',
			2 => 'Prepared',
			3 => 'On its way',
			4 => 'Delivered',
			6 => 'Cancelled',
			8 => 'Returned to warehouse',
		);
		if ( isset( $labels[ (int) $number ] ) ) {
			return $labels[ (int) $number ];
		}
		return '' !== (string) $name ? (string) $name : 'Unknown';
	}

	/**
	 * Store a status event, note a change, and move the Woo status when clear.
	 */
	private function apply_status( $order, $event, $source ) {
		$number = isset( $event['order_status_number'] ) ? (int) $event['order_status_number'] : 0;
		$name   = isset( $event['order_status'] ) ? sanitize_text_field( (string) $event['order_status'] ) : '';

		if ( $number <= 0 && '' !== $name ) {
			$number = $this->status_number_from_name( $name );
		}
		if ( $number <= 0 && empty( $event['tracking_number'] ) ) {
			return false;
		}

		$previous = (int) $order->get_meta( self::META_STATUS );
		$changed  = ( $number > 0 && $number !== $previous );

		if ( ! empty( $event['tracking_number'] ) ) {
			$order->update_meta_data( self::META_TRACKING, sanitize_text_field( (string) $event['tracking_number'] ) );
		}
		if ( ! empty( $event['tracking_url'] ) ) {
			$order->update_meta_data( self::META_TRACKING_URL, esc_url_raw( (string) $event['tracking_url'] ) );
		}
		if ( ! empty( $event['waybill_url'] ) ) {
			$order->update_meta_data( self::META_WAYBILL, esc_url_raw( (string) $event['waybill_url'] ) );
		}
		if ( ! empty( $event['TrakingCargo'] ) ) {
			$order->update_meta_data( self::META_COURIER_URL, esc_url_raw( (string) $event['TrakingCargo'] ) );
		}
		if ( $number > 0 ) {
			$order->update_meta_data( self::META_STATUS, $number );
			$order->update_meta_data( self::META_STATUS_NAME, $this->status_label( $number, $name ) );
			$order->update_meta_data( self::META_STATUS_TIME, time() );
		}
		if ( 6 === $number ) {
			$order->update_meta_data( self::META_CANCELLED, time() );
		}
		$order->save();

		if ( $changed ) {
			$tracking = (string) $order->get_meta( self::META_TRACKING );
			$this->note(
				$order,
				sprintf(
					'Sundouq status: %s (%d)%s, from %s.',
					$this->status_label( $number, $name ),
					$number,
					'' !== $tracking ? ', tracking ' . $tracking : '',
					$source
				)
			);
			$this->maybe_update_woo_status( $order, $number );
			$this->notify_customer( $order, $number, $tracking );
		}

		return true;
	}

	private function maybe_update_woo_status( $order, $number ) {
		$settings = $this->settings();
		if ( 'yes' !== $settings['update_status'] ) {
			return;
		}

		$target = '';
		if ( 4 === $number ) {
			$target = (string) $settings['map_delivered'];
		} elseif ( 3 === $number ) {
			$target = (string) $settings['map_delivering'];
		} elseif ( 6 === $number ) {
			$target = 'cancelled';
		}

		if ( '' === $target ) {
			return;
		}

		$current = $order->get_status();
		if ( $current === $target ) {
			return;
		}
		// Never walk a finished order backwards.
		if ( in_array( $current, array( 'completed', 'cancelled', 'refunded' ), true ) ) {
			return;
		}

		$order->update_status( $target, '', true );
		$this->note( $order, sprintf( 'WooCommerce status set to %s after Sundouq reported %s.', $target, $this->status_label( $number, '' ) ) );
	}

	/**
	 * The customer sees the shipment on the order page in My Account.
	 */
	public function render_tracking_line( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$tracking = (string) $order->get_meta( self::META_TRACKING );
		$number   = (int) $order->get_meta( self::META_STATUS );
		$url      = (string) $order->get_meta( self::META_TRACKING_URL );
		$courier  = (string) $order->get_meta( self::META_COURIER_URL );
		$waybill  = (string) $order->get_meta( self::META_WAYBILL );

		if ( '' === $tracking && $number <= 0 ) {
			return;
		}

		echo '<section class="sundouq-tracking"><h2 class="woocommerce-order-details__title">Shipment</h2><p>';
		if ( $number > 0 ) {
			echo 'Status: <strong>' . esc_html( $this->status_label( $number, (string) $order->get_meta( self::META_STATUS_NAME ) ) ) . '</strong>';
			$when = (int) $order->get_meta( self::META_STATUS_TIME );
			if ( $when ) {
				echo ' <span class="sundouq-tracking__date">(' . esc_html( wp_date( 'j M Y H:i', $when ) ) . ')</span>';
			}
		}
		if ( '' !== $tracking ) {
			if ( $number > 0 ) {
				echo '<br>';
			}
			echo 'Tracking number: ';
			$link = '' !== $url ? $url : $courier;
			if ( '' !== $link ) {
				echo '<a href="' . esc_url( $link ) . '" target="_blank" rel="noopener">' . esc_html( $tracking ) . '</a>';
			} else {
				echo esc_html( $tracking );
			}
		}
		if ( '' !== $waybill ) {
			echo '<br><a href="' . esc_url( $waybill ) . '" target="_blank" rel="noopener">Shipping label</a>';
		}
		echo '</p></section>';
	}

	/* ---------------------------------------------------------------------
	 * Webhook receiver
	 * ------------------------------------------------------------------ */

	public function webhook_url() {
		return rest_url( 'sundouq-api/v1/webhook' );
	}

	public function register_webhook() {
		register_rest_route(
			'sundouq-api/v1',
			'/webhook',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'handle_webhook' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	public function handle_webhook( $request ) {
		$creds  = $this->creds();
		$key    = (string) $request->get_header( 'x-api-key' );
		$client = (string) $request->get_header( 'x-client-id' );

		if (
			'' === (string) $creds['api_key'] ||
			'' === (string) $creds['client_id'] ||
			! hash_equals( (string) $creds['api_key'], $key ) ||
			! hash_equals( (string) $creds['client_id'], $client )
		) {
			$this->log( 'Webhook rejected: X-Api-Key / X-Client-Id did not match the saved settings.', 'error' );
			return new WP_REST_Response( array( 'received' => false, 'error' => 'unauthorized' ), 401 );
		}

		$body = $request->get_json_params();
		if ( ! is_array( $body ) ) {
			$body = array();
		}

		$reference = isset( $body['ReferenceId'] ) ? sanitize_text_field( (string) $body['ReferenceId'] ) : '';
		if ( '' === $reference ) {
			return new WP_REST_Response( array( 'received' => false, 'error' => 'ReferenceId missing' ), 400 );
		}

		$order = $this->find_order_by_reference( $reference );
		if ( ! $order ) {
			$this->log( 'Webhook for reference ' . $reference . ' but no matching order.', 'error' );
			return new WP_REST_Response( array( 'received' => false, 'error' => 'unknown ReferenceId' ), 404 );
		}

		$this->apply_status( $order, $body, 'webhook' );

		return new WP_REST_Response( array( 'received' => true, 'reference' => $reference ), 200 );
	}

	private function find_order_by_reference( $reference ) {
		$orders = wc_get_orders(
			array(
				'limit'      => 1,
				'meta_key'   => self::META_SENT,
				'meta_value' => $reference,
				'status'     => 'any',
			)
		);

		if ( ! empty( $orders ) ) {
			return $orders[0];
		}

		if ( ctype_digit( (string) $reference ) ) {
			$order = wc_get_order( (int) $reference );
			if ( $order ) {
				return $order;
			}
		}

		return null;
	}

	/* ---------------------------------------------------------------------
	 * Admin
	 * ------------------------------------------------------------------ */

	public function action_links( $links ) {
		$links[] = '<a href="' . esc_url( admin_url( 'admin.php?page=sundouq-api' ) ) . '">Settings</a>';
		return $links;
	}

	public function admin_menu() {
		add_submenu_page(
			'woocommerce',
			'Sundouq API',
			'Sundouq API',
			'manage_woocommerce',
			'sundouq-api',
			array( $this, 'render_page' )
		);
		add_submenu_page(
			'woocommerce',
			'Sundouq shipments',
			'Sundouq shipments',
			'manage_woocommerce',
			'sundouq-shipments',
			array( $this, 'render_shipments_page' )
		);
	}

	public function admin_notices() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		$deactivated = get_transient( self::LEGACY_TRANSIENT );
		if ( $deactivated ) {
			printf(
				'<div class="notice notice-success is-dismissible"><p><strong>Sundouq API:</strong> the old integration was switched off (files kept): %s</p></div>',
				esc_html( implode( ', ', (array) $deactivated ) )
			);
		}

		$flash = get_transient( 'sundouq_api_flash_' . get_current_user_id() );
		if ( is_array( $flash ) ) {
			delete_transient( 'sundouq_api_flash_' . get_current_user_id() );
			printf(
				'<div class="notice notice-%s is-dismissible"><p>%s</p></div>',
				esc_attr( 'error' === $flash['type'] ? 'error' : 'success' ),
				esc_html( $flash['message'] )
			);
		}

		if ( ! $this->has_credentials() ) {
			printf(
				'<div class="notice notice-warning"><p><strong>Sundouq API:</strong> credentials are missing. <a href="%s">Fill them in</a> before orders can be sent.</p></div>',
				esc_url( admin_url( 'admin.php?page=sundouq-api' ) )
			);
		}

		$legacy_active = $this->active_legacy_plugins();
		if ( $legacy_active ) {
			printf(
				'<div class="notice notice-warning"><p><strong>Sundouq API:</strong> an older Sundouq plugin is still active and may send duplicate orders: %s</p></div>',
				esc_html( implode( ', ', $legacy_active ) )
			);
		}
	}

	private function active_legacy_plugins() {
		$cached = get_transient( 'sundouq_api_legacy_check' );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$self  = plugin_basename( __FILE__ );
		$found = array();
		foreach ( (array) get_plugins() as $file => $data ) {
			if ( $file === $self ) {
				continue;
			}
			$haystack = strtolower( $file . ' ' . ( isset( $data['Name'] ) ? $data['Name'] : '' ) );
			if ( ( false !== strpos( $haystack, 'sundouq' ) || false !== strpos( $haystack, 'sandouq' ) ) && is_plugin_active( $file ) ) {
				$found[] = $file;
			}
		}
		set_transient( 'sundouq_api_legacy_check', $found, 5 * MINUTE_IN_SECONDS );
		return $found;
	}

	private function flash( $type, $message ) {
		set_transient(
			'sundouq_api_flash_' . get_current_user_id(),
			array( 'type' => $type, 'message' => $message ),
			2 * MINUTE_IN_SECONDS
		);
	}

	private function back_to_settings() {
		wp_safe_redirect( admin_url( 'admin.php?page=sundouq-api' ) );
		exit;
	}

	public function handle_test() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( 'Not allowed.' );
		}
		check_admin_referer( 'sundouq_api_test' );

		$token = $this->get_token( true );
		if ( is_wp_error( $token ) ) {
			$this->flash( 'error', 'Sign-in failed: ' . $token->get_error_message() );
			$this->back_to_settings();
		}

		$res = $this->request( 'GET', '/api/Countries', null, $token );
		if ( is_wp_error( $res ) ) {
			$this->flash( 'error', 'Sign-in worked, but GET /api/Countries failed: ' . $res->get_error_message() );
			$this->back_to_settings();
		}

		$data  = json_decode( $res['body'], true );
		$count = ( is_array( $data ) && isset( $data['data'] ) && is_array( $data['data'] ) ) ? count( $data['data'] ) : 0;

		if ( 200 === $res['status'] ) {
			$this->flash( 'success', sprintf( 'Sign-in worked. GET /api/Countries returned HTTP 200 with %d countries. The API, the key and the routing are fine.', $count ) );
		} else {
			$this->flash( 'error', sprintf( 'Sign-in worked, but GET /api/Countries returned HTTP %d. Body: %s', $res['status'], $this->clip( $this->redact( $res['body'] ), 500 ) ) );
		}
		$this->back_to_settings();
	}

	public function handle_refresh_cities() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( 'Not allowed.' );
		}
		check_admin_referer( 'sundouq_api_refresh_cities' );

		$settings = $this->settings();
		$token    = $this->get_token( false );
		if ( is_wp_error( $token ) ) {
			$this->flash( 'error', 'Sign-in failed: ' . $token->get_error_message() );
			$this->back_to_settings();
		}

		$res = $this->request( 'GET', '/api/Countries', null, $token );
		if ( is_wp_error( $res ) || 200 !== $res['status'] ) {
			$this->flash( 'error', 'Could not read the country list.' );
			$this->back_to_settings();
		}

		$data      = json_decode( $res['body'], true );
		$countries = ( is_array( $data ) && isset( $data['data'] ) && is_array( $data['data'] ) ) ? $data['data'] : array();
		$wanted    = strtoupper( (string) $settings['country_code'] );
		$country   = null;
		foreach ( $countries as $item ) {
			if ( isset( $item['code'] ) && strtoupper( (string) $item['code'] ) === $wanted ) {
				$country = $item;
				break;
			}
		}
		if ( ! $country || empty( $country['id'] ) ) {
			$this->flash( 'error', sprintf( 'Country %s was not found in Sundouq\'s list.', $wanted ) );
			$this->back_to_settings();
		}

		$states_res = $this->request( 'GET', '/api/States/' . (int) $country['id'], null, $token );
		if ( is_wp_error( $states_res ) || 200 !== $states_res['status'] ) {
			$this->flash( 'error', 'Could not read the city list for ' . $wanted . '.' );
			$this->back_to_settings();
		}

		$states_data = json_decode( $states_res['body'], true );
		$states      = ( is_array( $states_data ) && isset( $states_data['data'] ) && is_array( $states_data['data'] ) ) ? $states_data['data'] : array();

		update_option(
			self::CITIES_OPTION,
			array(
				'country_code' => $wanted,
				'country_id'   => (int) $country['id'],
				'country_name' => isset( $country['nameEn'] ) ? $country['nameEn'] : '',
				'states'       => $states,
				'fetched_at'   => time(),
			),
			false
		);

		$this->flash( 'success', sprintf( 'City list refreshed: %d cities for %s. City names on orders now resolve to the matching StateId automatically.', count( $states ), $wanted ) );
		$this->back_to_settings();
	}

	public function render_page() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		$settings = $this->settings();
		$creds    = $this->creds();
		$token    = get_transient( self::TOKEN_TRANSIENT );
		$info     = get_option( self::TOKEN_INFO, array() );
		$cities   = get_option( self::CITIES_OPTION, array() );
		?>
		<div class="wrap">
			<h1>Sundouq API (v2)</h1>

			<p>
				Sends WooCommerce orders to
				<code><?php echo esc_html( $creds['base_url'] ); ?>/api/Order/Create</code>
				using a bearer token from <code>/api/Auth</code>.
				The old integration posted to a different, unauthenticated endpoint, which Sundouq now refuses.
			</p>

			<table class="widefat striped" style="max-width:820px;margin:12px 0 20px">
				<tbody>
					<tr>
						<td style="width:220px"><strong>Sign-in token</strong></td>
						<td>
							<?php
							if ( is_string( $token ) && '' !== $token ) {
								echo 'Valid';
								if ( ! empty( $info['expires_at'] ) ) {
									echo ' until ' . esc_html( wp_date( 'j M Y', (int) $info['expires_at'] ) );
								}
								if ( ! empty( $info['email'] ) ) {
									echo ' for ' . esc_html( $info['email'] );
								}
								echo '.';
							} else {
								echo 'None yet. It is fetched automatically on the first send.';
							}
							?>
						</td>
					</tr>
					<tr>
						<td><strong>City list</strong></td>
						<td>
							<?php
							if ( ! empty( $cities['states'] ) && is_array( $cities['states'] ) ) {
								printf(
									'%d cities for %s, fetched %s.',
									count( $cities['states'] ),
									esc_html( $cities['country_code'] ),
									esc_html( wp_date( 'j M Y H:i', (int) $cities['fetched_at'] ) )
								);
							} else {
								echo 'Not fetched yet. City names fall back to the default StateId below.';
							}
							?>
						</td>
					</tr>
					<tr>
						<td><strong>Automatic sending</strong></td>
						<td>
							<?php echo 'yes' === $settings['send_on_processing'] ? 'On: an order is sent when it moves to <em>Processing</em>.' : 'Off: orders are only sent from the order screen action.'; ?>
							<?php echo 'yes' === $settings['dry_run'] ? '<br><strong>Dry run is ON</strong>: the payload is written to the order note and nothing is sent.' : ''; ?>
						</td>
					</tr>
				</tbody>
			</table>

			<form method="post" action="options.php">
				<?php settings_fields( 'sundouq_api' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="sundouq_base_url">API base URL</label></th>
						<td>
							<input type="text" class="regular-text" id="sundouq_base_url" name="<?php echo esc_attr( self::OPTION ); ?>[base_url]" value="<?php echo esc_attr( $settings['base_url'] ); ?>" autocomplete="off">
							<p class="description">Current API: <code>https://fulfillmentapi.sundouq.group</code>. The legacy host <code>fulfillment.sundouq.group</code> is not used.</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="sundouq_username">Store username</label></th>
						<td>
							<input type="text" class="regular-text" id="sundouq_username" name="<?php echo esc_attr( self::OPTION ); ?>[username]" value="<?php echo esc_attr( $settings['username'] ); ?>" autocomplete="off">
							<p class="description">The store user's login on Sundouq (usually the email). Used only for <code>/api/Auth</code>.</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="sundouq_password">Store password</label></th>
						<td>
							<input type="password" class="regular-text" id="sundouq_password" name="<?php echo esc_attr( self::OPTION ); ?>[password]" value="" autocomplete="new-password" placeholder="<?php echo '' !== $settings['password'] ? 'saved, leave empty to keep it' : ''; ?>">
							<p class="description">Leave empty to keep the saved password.</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="sundouq_client_id">Client ID</label></th>
						<td>
							<input type="text" class="regular-text" id="sundouq_client_id" name="<?php echo esc_attr( self::OPTION ); ?>[client_id]" value="<?php echo esc_attr( $settings['client_id'] ); ?>" autocomplete="off">
							<p class="description">Sent as the <code>X-Client-Id</code> header.</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="sundouq_api_key">API key</label></th>
						<td>
							<input type="text" class="regular-text" id="sundouq_api_key" name="<?php echo esc_attr( self::OPTION ); ?>[api_key]" value="<?php echo esc_attr( $settings['api_key'] ); ?>" autocomplete="off">
							<p class="description">Sent as the <code>X-Api-Key</code> header. Both this and the Client ID are on Sundouq's API key page; if the old plugin already had them, they were copied here when this plugin was activated.</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="sundouq_country_code">Country</label></th>
						<td>
							<input type="text" size="6" id="sundouq_country_code" name="<?php echo esc_attr( self::OPTION ); ?>[country_code]" value="<?php echo esc_attr( $settings['country_code'] ); ?>">
							<input type="text" class="regular-text" id="sundouq_country_name" name="<?php echo esc_attr( self::OPTION ); ?>[country_name]" value="<?php echo esc_attr( $settings['country_name'] ); ?>">
							<p class="description">Country code and name sent in the address block.</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="sundouq_default_state_id">Default StateId</label></th>
						<td>
							<input type="number" id="sundouq_default_state_id" name="<?php echo esc_attr( self::OPTION ); ?>[default_state_id]" value="<?php echo esc_attr( $settings['default_state_id'] ); ?>" class="small-text">
							<p class="description">Used only when the order's city does not match the city list. 959 = الرياض / Riyadh, 960 = Jeddah.</p>
						</td>
					</tr>
					<tr>
						<th scope="row">Status from Sundouq</th>
						<td>
							<label><input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[update_status]" value="1" <?php checked( 'yes', $settings['update_status'] ); ?>> Change the WooCommerce status when Sundouq reports a new step</label>
							<p class="description">
								Status for <em>delivering</em>:
								<input type="text" class="regular-text" name="<?php echo esc_attr( self::OPTION ); ?>[map_delivering]" value="<?php echo esc_attr( $settings['map_delivering'] ); ?>" placeholder="leave empty to only note it">
								&nbsp; Status for <em>delivered</em>:
								<input type="text" class="regular-text" name="<?php echo esc_attr( self::OPTION ); ?>[map_delivered]" value="<?php echo esc_attr( $settings['map_delivered'] ); ?>" placeholder="completed">
							</p>
							<p class="description">Use the slug without the <code>wc-</code> prefix, for example <code>completed</code> or <code>on-delivery</code>. Cancelled always follows Sundouq.</p>
						</td>
					</tr>
					<tr>
						<th scope="row">Behaviour</th>
						<td>
							<label><input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[send_on_processing]" value="1" <?php checked( 'yes', $settings['send_on_processing'] ); ?>> Send automatically when an order moves to Processing</label><br>
							<label><input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[dry_run]" value="1" <?php checked( 'yes', $settings['dry_run'] ); ?>> Dry run: write the payload to the order note, send nothing</label><br>
							<label><input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[debug_log]" value="1" <?php checked( 'yes', $settings['debug_log'] ); ?>> Also write to the WooCommerce log (WooCommerce → Status → Logs, source <code>sundouq-api</code>)</label>
						</td>
					</tr>
				</table>
				<h2>Customer messages and retries</h2>
				<table class="form-table">
					<tr>
						<th scope="row">Shipment email</th>
						<td>
							<label><input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[notify_customer]" value="1" <?php checked( 'yes', $settings['notify_customer'] ); ?>> Email the customer the status and the tracking number when the shipment moves</label>
							<p class="description">One email per status step, sent through WooCommerce's mailer, so the store's own SMTP settings apply. WhatsApp is not sent by this plugin: it needs a separate provider with an approved template, so treat that as a separate project.</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="sundouq_retry_delay">Retry a failed send</label></th>
						<td>
							<input type="number" min="0" max="1440" id="sundouq_retry_delay" name="<?php echo esc_attr( self::OPTION ); ?>[retry_delay]" value="<?php echo esc_attr( $settings['retry_delay'] ); ?>" class="small-text"> minutes
							<p class="description">One retry only, scheduled once after a failed send. It is never attempted for an order that already exists at Sundouq. 0 turns it off.</p>
						</td>
					</tr>
				</table>
				<?php submit_button( 'Save settings' ); ?>
			</form>

			<hr>

			<h2>Checks</h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block;margin-right:10px">
				<?php wp_nonce_field( 'sundouq_api_test' ); ?>
				<input type="hidden" name="action" value="sundouq_api_test">
				<button type="submit" class="button">Test sign-in and read countries</button>
			</form>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block">
				<?php wp_nonce_field( 'sundouq_api_refresh_cities' ); ?>
				<input type="hidden" name="action" value="sundouq_api_refresh_cities">
				<button type="submit" class="button">Refresh city list</button>
			</form>

			<h2 style="margin-top:28px">Status from Sundouq</h2>
			<p>
				Sundouq sends order updates to a link you add in their dashboard. This is the address to use:
			</p>
			<p>
				<input type="text" class="large-text code" readonly value="<?php echo esc_attr( $this->webhook_url() ); ?>" onclick="this.select();">
			</p>
			<p class="description">
				In Sundouq, open the API key page and add one link per event, all with this same address:
				<strong>Order status</strong>, <strong>Order cancelled</strong> and <strong>Order returned</strong>.
				Their request carries your <code>X-Api-Key</code> and <code>X-Client-Id</code>; this plugin answers 401 to anything else and 200 to a real event.
			</p>
			<p>
				Each change writes an order note and the shipment line on the customer's order page in My Account. The order screen action
				<em>Check status at Sundouq</em> reads the order back by hand, for a missed event.
			</p>

			<h2 style="margin-top:28px">Public tracking page</h2>
			<p>
				Put the shortcode <code>[sundouq_tracking]</code> on any page. The customer types the order number and the tracking code
				and sees the status, the dates and the tracking number only - no name, no address, no products, and no login.
				Tries are throttled per IP address.
			</p>
			<p>
				Every order sent to Sundouq, with its status, its failures and send / retry / cancel buttons, is on
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=sundouq-shipments' ) ); ?>">WooCommerce &rarr; Sundouq shipments</a>.
				That screen is for shop managers only.
			</p>

			<h2 style="margin-top:28px">How sending works</h2>
			<ol>
				<li>An order moves to <em>Processing</em> (or you pick <em>Send to Sundouq (API v2)</em> in the order's action list).</li>
				<li>The plugin signs in at <code>/api/Auth</code> and keeps the token until it expires.</li>
				<li>It posts the order to <code>/api/Order/Create</code> with <code>ReferenceId</code> = the WooCommerce order ID.</li>
				<li>Both the HTTP status and the full response body are written to the order notes, with the token and password removed.</li>
				<li>An order that Sundouq accepted is never sent again automatically; the manual action can resend it.</li>
				<li><em>Cancel on Sundouq</em> cancels the shipment there, and an order moved to Cancelled or Refunded is cancelled there automatically.</li>
			</ol>
			<p>
				Per-order overrides, if the address needs them: custom fields <code>_sundouq_building</code>, <code>_sundouq_apartment</code>,
				<code>_sundouq_landmark</code>, <code>_sundouq_latitude</code>, <code>_sundouq_longitude</code>, <code>_sundouq_state_id</code>.
			</p>
		</div>
		<?php
	}
}

endif;

register_activation_hook( __FILE__, array( 'Sundouq_API', 'activate' ) );
add_action( 'before_woocommerce_init', array( 'Sundouq_API', 'declare_hpos' ) );

add_action(
	'plugins_loaded',
	function () {
		if ( class_exists( 'WooCommerce' ) ) {
			Sundouq_API::instance();
		}
	},
	20
);
