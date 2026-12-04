<?php

/**
 * The public-facing functionality of the plugin.
 *
 * Defines the plugin name, version, and two hooks to
 * enqueue the admin-specific stylesheet and JavaScript.
 *
 * @package    CartBounty - Save and recover abandoned carts for WooCommerce
 * @subpackage CartBounty - Save and recover abandoned carts for WooCommerce/public
 * @author     Streamline.lv
 */
class CartBounty_Public{
	
	/**
	 * The ID of this plugin.
	 *
	 * @since    1.0
	 * @access   private
	 * @var      string    $plugin_name    The ID of this plugin.
	 */
	private $plugin_name;

	/**
	 * The version of this plugin.
	 *
	 * @since    1.0
	 * @access   private
	 * @var      string    $version    The current version of this plugin.
	 */
	private $version;

	/**
	 * @since    8.9
	 * @access   protected
	 * @var      CartBounty_Admin    $admin    Provides methods to control and extend the plugin's admin area.
	 */
	protected $admin = null;

	/**
	 * @since 8.9
	 * @access protected
	 * @return CartBounty_Admin
	 */
	protected function admin(){
		
		if( $this->admin === null ){
			$this->admin = new CartBounty_Admin( CARTBOUNTY_PLUGIN_NAME_SLUG, CARTBOUNTY_VERSION_NUMBER );
		}

		return $this->admin;
	}

	/**
	 * Initialize the class and set its properties.
	 *
	 * @since    1.0
	 * @param    string    $plugin_name       The name of the plugin.
	 * @param    string    $version    The version of this plugin.
	 */
	public function __construct( $plugin_name, $version ){
		$this->plugin_name = $plugin_name;
		$this->version = $version;
	}

	/**
	 * Register the stylesheets for the public area.
	 *
	 * @since    3.0
	 */
	public function enqueue_styles(){
		if($this->tool_enabled( 'exit_intent' )){ //If Exit Intent Enabled
			wp_enqueue_style( $this->plugin_name, plugin_dir_url( __FILE__ ) . 'css/cartbounty-public.css', array(), $this->version, 'all' );
			wp_style_add_data( $this->plugin_name, 'rtl', 'replace' );
		}
	}

	/**
	 * Register the javascripts for the public area.
	 *
	 * @since    3.0
	 */
	public function enqueue_scripts(){

		if( !class_exists( 'WooCommerce' ) ) return; //If WooCommerce does not exist

		$admin = $this->admin();
		$admin_ajax = admin_url( 'admin-ajax.php' );
		$email_validation = apply_filters( 'cartbounty_email_validation', '^[^\s@]+@[^\s@]+\.[^\s@]{2,}$');

		if( $this->tool_enabled( 'exit_intent' ) ){ //If Exit Intent Enabled
			$ei_settings = $admin->get_settings( 'exit_intent' );
			$hours = 1;

			if( $ei_settings['test_mode'] ){ //If test mode is enabled
				$hours = 0;
			}

			$data_ei = array(
				'hours' 		=> $hours,
				'product_count' => $this->get_cart_product_count(),
			);

			wp_enqueue_script( $this->plugin_name . '-exit-intent', plugin_dir_url( __FILE__ ) . 'js/cartbounty-public-exit-intent.js', array( 'jquery' ), $this->version, false );
			wp_localize_script( $this->plugin_name . '-exit-intent', 'cartbounty_ei', $data_ei ); //Sending variable over to JS file
		}

		$data_co = array(
			'save_custom_fields' 		=> apply_filters( 'cartbounty_save_custom_fields', true ),
			'checkout_fields' 			=> $this->get_checkout_fields(),
			'custom_email_selectors' 	=> $this->get_custom_email_selectors(),
			'custom_phone_selectors' 	=> $this->get_custom_phone_selectors(),
			'custom_button_selectors' 	=> $this->get_custom_add_to_cart_button_selectors(),
			'consent_field' 			=> $admin->get_consent_field_data( 'field_name' ),
			'email_validation' 			=> $email_validation,
			'phone_validation' 			=> apply_filters( 'cartbounty_phone_validation', '^[+0-9\s]\s?\d[0-9\s-.]{6,30}$'),
			'nonce' 					=> wp_create_nonce( 'user_data' ),
			'ajaxurl' => $admin_ajax
		);

		wp_enqueue_script( $this->plugin_name, plugin_dir_url( __FILE__ ) . 'js/cartbounty-public.js', array( 'jquery' ), $this->version, false );
		wp_localize_script( $this->plugin_name, 'cartbounty_co', $data_co );
	}

	/**
	 * Method that takes care of saving and updating carts
	 *
	 * @since    5.0
	 */
	function save_cart(){
		$anonymous = true;
		$user_ip = $this->get_user_ip();

		if( isset( $_GET['cartbounty'] ) ) return;

		if( !WC()->cart ) return;

		if( $this->is_bot() ) return;

		$admin = $this->admin();

		if( $this->cart_recoverable() ){ //If cart is recoverable
			$anonymous = false;
			$this->update_logged_customer_id(); //If current user had an abandoned cart before - restore session ID (in case of user switching)
		}

		if( $admin->get_settings( 'settings', 'exclude_anonymous_carts' ) && $anonymous ) return;

		$cart = $this->read_cart();
		$cart_status = $this->get_saved_cart_status( $cart, $user_ip );
		$user_data = $this->get_user_data();

		if( $cart_status == 'saved' ){ //If cart has already been saved
			$result = $this->update_cart( $cart, $user_data, $anonymous, $user_ip );

		}elseif( $cart_status == 'duplicate' ){
			$result = false;

		}else{
			$result = $this->create_new_cart( $cart, $user_data, $anonymous, $user_ip );
		}

		if( isset( $_POST["action"] ) ){ //In case we are saving cart data via Ajax coming from CartBounty tools - try and return the result
			if( $_POST["action"] == 'cartbounty_save' ){
				if( $result ){
					wp_send_json_success();

				}else{
					wp_send_json_error();
				}
			}
		}
	}

	/**
	 * Method creates a new cart
	 *
	 * @since    5.0
	 * @return   boolean
	 * @param    array      $cart     		Cart contents
	 * @param    array      $user_data      User's data
	 * @param    boolean    $anonymous    	If the cart is anonymous or not
	 * @param    string     $user_ip    	User's IP address
	 */
	function create_new_cart( $cart = array(), $user_data = array(), $anonymous = false, $user_ip = '' ){
		global $wpdb;
		$admin = $this->admin();
		$cart_table = $wpdb->prefix . CARTBOUNTY_TABLE_NAME;

		//In case if the cart has no items in it, we must delete the cart
		if( $this->maybe_clear_cart_data( $cart ) ){
			return;
		}

		if( $anonymous ){ //If dealing with anonymous cart
			//Inserting row into database
			$wpdb->query(
				$wpdb->prepare(
					"INSERT INTO $cart_table
					( location, cart_contents, cart_hash, cart_meta, cart_total, currency, time, session_id, ip_address )
					VALUES ( %s, %s, %s, %s, %0.2f, %s, %s, %s, %s )",
					array(
						'location'		=> maybe_serialize( $user_data['location'] ),
						'cart_contents'	=> maybe_serialize( $cart['cart_contents'] ),
						'cart_hash'		=> sanitize_text_field( $cart['cart_hash'] ),
						'cart_meta'		=> maybe_serialize( $cart['cart_meta'] ),
						'total'			=> sanitize_text_field( $cart['cart_total'] ),
						'currency'		=> sanitize_text_field( $cart['cart_currency'] ),
						'time'			=> sanitize_text_field( $cart['current_time'] ),
						'session_id'	=> sanitize_text_field( $cart['session_id'] ),
						'ip_address'	=> sanitize_text_field( $user_ip )
					)
				)
			);
			$this->increase_anonymous_cart_count();

		}else{
			$other_fields = NULL;
			$cart_source = $this->get_cart_source();
			$source = $cart_source['source'];
			$email_consent = false;

			if( empty( $source ) ){ //If source not coming from Tools
				$source = '';
			}

			if( !empty( $user_data['other_fields'] ) ){
				$other_fields = maybe_serialize( $user_data['other_fields'] );
			}
			//Inserting row into Database
			$wpdb->query(
				$wpdb->prepare(
					"INSERT INTO $cart_table
					( name, surname, email, phone, email_consent, location, cart_contents, cart_hash, cart_meta, cart_total, currency, time, session_id, other_fields, ip_address, saved_via )
					VALUES ( %s, %s, %s, %s, %d, %s, %s, %s, %s, %0.2f, %s, %s, %s, %s, %s, NULLIF(%s, '') )",
					array(
						'name'			=> sanitize_text_field( $user_data['name'] ),
						'surname'		=> sanitize_text_field( $user_data['surname'] ),
						'email'			=> sanitize_email( $user_data['email'] ),
						'phone'			=> filter_var( $user_data['phone'], FILTER_SANITIZE_NUMBER_INT),
						'email_consent'	=> sanitize_text_field( $email_consent ),
						'location'		=> maybe_serialize( $user_data['location'] ),
						'cart_contents'	=> maybe_serialize( $cart['cart_contents'] ),
						'cart_hash'		=> sanitize_text_field( $cart['cart_hash'] ),
						'cart_meta'		=> maybe_serialize( $cart['cart_meta'] ),
						'total'			=> sanitize_text_field( $cart['cart_total'] ),
						'currency'		=> sanitize_text_field( $cart['cart_currency'] ),
						'time'			=> sanitize_text_field( $cart['current_time'] ),
						'session_id'	=> sanitize_text_field( $cart['session_id'] ),
						'other_fields'	=> $other_fields,
						'ip_address'	=> sanitize_text_field( $user_ip ),
						'saved_via'		=> $source
					)
				)
			);
			$this->increase_recoverable_cart_count();
		}
		$this->set_cartbounty_session( $cart['session_id'] );

		return true;
	}

	/**
	 * Method updates a cart
	 *
	 * @since    5.0
	 * @return   boolean
	 * @param    array      $cart     		Cart contents
	 * @param    array      $user_data      User's data
	 * @param    boolean    $anonymous   	If the cart is anonymous or not
	 * @param    string     $user_ip    	User's IP address
	 */
	function update_cart( $cart = array(), $user_data = array(), $anonymous = false, $user_ip = '' ){
		//In case if the cart has no items in it, we must delete the cart
		if( $this->maybe_clear_cart_data( $cart ) ){
			return;
		}

		if( $anonymous ){ //In case of anonymous cart
			$this->update_cart_data( $cart, $user_ip );

		}else{
			$save_user_data = false;

			if( isset( $_POST["action"] ) ){

				if( $_POST["action"] == 'cartbounty_save' ){
					$save_user_data = true;
				}
			}

			if( is_user_logged_in() || $save_user_data ){
				$this->update_cart_and_user_data( $cart, $user_data, $user_ip );

			}else{
				$this->update_cart_data( $cart, $user_ip );
			}
		}

		$this->set_cartbounty_session( $cart['session_id'] );
		return true;
	}

	/**
	 * Method checks current shopping cart status by looking for an existing active cart in the past 2 hours by session ID
	 * or for a duplicate cart with the same IP address and cart content hash in the last 10 minutes.
	 * Cooldown period introduced to prevent creating new abandoned carts during the same session after user has already placed a new order or
	 * in case the session_id value gets changed quickly for each page reload and we would end up with multiple identical abandoned carts for the same user.
	 * New cart for the same user in the same session will be created once the cooldown period has ended.
	 *
	 * Returns:
	 * - saved     If current session has an active cart that can be updated
	 * - duplicate If the same IP address and cart content hash have been saved recently, but there is no active cart for current session
	 * - new       If no active or duplicate cart has been found
	 *
	 * @since    8.11
	 * @return   string
	 * @param    array      $cart                Cart data
	 * @param    string     $user_ip             Visitor's IP address
	 * @param    boolean    $ignore_cooldown     If cooldown should be ignored or not. Used when resetting abandoned cart data for registered users
	 */
	public function get_saved_cart_status( $cart = array(), $user_ip = '', $ignore_cooldown = false ){
		$status = 'new';

		if( empty( $cart['session_id'] ) ){
			return $status;
		}

		global $wpdb;
		$admin = $this->admin();
		$cart_table = $wpdb->prefix . CARTBOUNTY_TABLE_NAME;
		$time = $admin->get_time_intervals();
		$cooldown_period = 0;
		$ip_cooldown = apply_filters( 'cartbounty_cart_ip_cooldown_period', $time['ten_minutes'] );

		if( !$ignore_cooldown ){
			$cooldown_period = apply_filters( 'cartbounty_cart_cooldown_period', $time['two_hours'] );
		}

		//Making sure that both ip_cooldown and cooldown_period periods are valid DATETIME strings in case apply_filters passing incorrect values
		if( strtotime( $ip_cooldown ) === false ){
			$ip_cooldown = $time['ten_minutes'];
		}

		if( strtotime( $cooldown_period ) === false ){
			$cooldown_period = $time['two_hours'];
		}

		//Checking if current session has an active cart that can be updated
		$cart_id = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id
				FROM $cart_table
				WHERE session_id = %s
				AND (
					type = %d OR
					type = %d OR
					type = %d
				)
				AND time > %s
				LIMIT 1",
				$cart['session_id'],
				$admin->get_cart_type( 'abandoned' ),
				$admin->get_cart_type( 'recovered_pending' ),
				$admin->get_cart_type( 'excluded' ),
				$cooldown_period
			)
		);

		if( !empty( $cart_id ) ){
			$status = 'saved';
			return $status;
		}

		//Checking if the same IP address and cart contents have been saved recently
		if( !empty( $user_ip ) ){
			$duplicate_cart_id = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT id
					FROM $cart_table
					WHERE ip_address = %s
					AND cart_hash = %s
					AND time > %s
					LIMIT 1",
					$user_ip,
					$cart['cart_hash'],
					$ip_cooldown
				)
			);

			if( !empty( $duplicate_cart_id ) ){
				$status = 'duplicate';
			}
		}

		return $status;
	}

	/**
	 * Method updates only cart related data excluding customer details
	 *
	 * @since    5.0
	 * @param    Array    	$cart    		Cart contents including cart session ID
	 * @param    string     $user_ip    	User's IP address
	 */
	function update_cart_data( $cart, $user_ip = '' ){
		global $wpdb;
		$admin = $this->admin();
		$cart_table = $wpdb->prefix . CARTBOUNTY_TABLE_NAME;
		
		$updated_rows = $wpdb->query(
			$wpdb->prepare(
				"UPDATE $cart_table
				SET cart_contents = %s,
				cart_hash = %s,
				cart_meta = %s,
				cart_total = %0.2f,
				currency = %s,
				time = %s,
				ip_address = %s
				WHERE session_id = %s AND
				type = %d",
				maybe_serialize( $cart['cart_contents'] ),
				sanitize_text_field( $cart['cart_hash'] ),
				maybe_serialize( $cart['cart_meta'] ),
				sanitize_text_field( $cart['cart_total'] ),
				sanitize_text_field( $cart['cart_currency'] ),
				sanitize_text_field( $cart['current_time'] ),
				sanitize_text_field( $user_ip ),
				$cart['session_id'],
				$admin->get_cart_type( 'abandoned' )
			)
		);

		$this->delete_duplicate_carts( $cart['session_id'], $updated_rows );
	}

	/**
	 * Method updates both customer data and contents of the cart
	 *
	 * @since    5.0
	 * @param    Array    	$cart    		Cart contents including cart session ID
	 * @param    Array    	$user_data    	User's data
	 * @param    string     $user_ip    	User's IP address
	 */
	function update_cart_and_user_data( $cart, $user_data, $user_ip = '' ){
		global $wpdb;
		$admin = $this->admin();
		$cart_table = $wpdb->prefix . CARTBOUNTY_TABLE_NAME;
		$other_fields = NULL;
		$cart_source = $this->get_cart_source();
		$source = $cart_source['source'];
		$email_consent = $user_data['email_consent'];

		if( empty( $source ) ){ //If source not coming from Tools
			$source = '';
		}

		if( !empty( $user_data['other_fields'] ) ){
			$other_fields = maybe_serialize( $user_data['other_fields'] );
		}

		//phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Updates cart and customer data in CartBounty's custom table.
		$updated_rows = $wpdb->query(
			$wpdb->prepare(
				"UPDATE $cart_table
				SET name = %s,
				surname = %s,
				email = %s,
				phone = %s,
				email_consent = %d,
				location = %s,
				cart_contents = %s,
				cart_hash = %s,
				cart_meta = %s,
				cart_total = %0.2f,
				currency = %s,
				time = %s,
				other_fields = %s,
				ip_address = %s,
				saved_via = NULLIF(%s, '')
				WHERE session_id = %s AND
				type = %d",
				sanitize_text_field( $user_data['name'] ),
				sanitize_text_field( $user_data['surname'] ),
				sanitize_email( $user_data['email'] ),
				filter_var( $user_data['phone'], FILTER_SANITIZE_NUMBER_INT),
				sanitize_text_field( $email_consent ),
				maybe_serialize( $user_data['location'] ),
				maybe_serialize( $cart['cart_contents'] ),
				sanitize_text_field( $cart['cart_hash'] ),
				maybe_serialize( $cart['cart_meta'] ),
				sanitize_text_field( $cart['cart_total'] ),
				sanitize_text_field( $cart['cart_currency'] ),
				sanitize_text_field( $cart['current_time'] ),
				$other_fields,
				sanitize_text_field( $user_ip ),
				$source,
				$cart['session_id'],
				$admin->get_cart_type( 'abandoned' )
			)
		);

		$this->delete_duplicate_carts( $cart['session_id'], $updated_rows );
		$this->increase_recoverable_cart_count();
		
		if( !empty( $_POST['source'] ) ){ //Restore checkout fields if data was captured using CartBounty Tools
			$this->update_woocommerce_customer( $user_data ); //Make customer data captured by CartBounty Tools available to WooCommerce checkout
		}
	}

	/**
	 * Method shows if the current user can be identifiable and the cart can be recovered later
	 *
	 * @since    5.0
	 * @return   Boolean
	 */
	function cart_recoverable(){
		$recoverable = false;

		if( is_user_logged_in() || isset( $_POST["action"] ) || $this->cart_identifiable() ){
			$recoverable = true;
		}

		if( isset( $_POST["source"] ) ){

			if( $_POST["source"] == 'cartbounty_anonymous_bot_test' ){
				$recoverable = false;
			}
		}

		return $recoverable;
	}

	/**
	 * Method returns True in case the current user has got a cart that contains a phone or email
	 *
	 * @since    5.0
	 * @return   Boolean
	 */
	function cart_identifiable(){
		global $wpdb;
		$cart_table = $wpdb->prefix . CARTBOUNTY_TABLE_NAME;
		$identifiable = false;
		$admin = $this->admin();
		$where_sentence = $admin->get_where_sentence('recoverable');
		$cart = $this->read_cart();

		//Checking if we have this abandoned cart in our database already
		//phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- SQL conditions are generated internally from predefined SQL fragments and hardcoded integer cart types.
		$result = $wpdb->get_var($wpdb->prepare(
			"SELECT id
			FROM $cart_table
			WHERE session_id = %s
			$where_sentence",
			$cart['session_id']
		));

		if($result){
			$identifiable = true;
		}

		return $identifiable;
	}

	/**
	 * Method returns available user's data
	 *
	 * @since    5.0
	 * @return   Array
	 */
	function get_user_data(){
		$admin = $this->admin();
		$user_data = array(
			'name'			=> '',
			'surname'		=> '',
			'email'			=> '',
			'phone'			=> '',
			'email_consent'	=> '',
			'location'		=> '',
			'other_fields'	=> '',
		);
		$location = array(
			'country' 	=> '',
			'city' 		=> '',
			'postcode' 	=> ''
		);
		$other_fields = array();
		$email_consent_field_name = $admin->get_consent_field_name();

		if( is_user_logged_in() && !isset( $_POST["action"] ) ){ //If user has signed in and the request is not triggered by checkout fields or Exit Intent
			$customer = new WC_Customer( get_current_user_id() );

			if( $customer->get_billing_first_name() ){
				$user_data['name'] = sanitize_text_field( $customer->get_billing_first_name() );

			}else{
				$user_data['name'] = sanitize_text_field( $customer->get_first_name() );
			}

			if( $customer->get_billing_last_name() ){
				$user_data['surname'] = sanitize_text_field( $customer->get_billing_last_name() );

			}else{
				$user_data['surname'] = sanitize_text_field( $customer->get_last_name() );
			}

			if( $customer->get_billing_email() ){
				$user_data['email'] = sanitize_email( $customer->get_billing_email() );

			}else{
				$user_data['email'] = sanitize_email( $customer->get_email() );
			}

			if( $customer->get_billing_phone() ){
				$user_data['phone'] = sanitize_text_field( $customer->get_billing_phone() );
			}

			if( $customer->get_billing_country() ){
				$location['country'] = sanitize_text_field( $customer->get_billing_country() );
			}

			if( $customer->get_billing_city() ){
				$location['city'] = sanitize_text_field( $customer->get_billing_city() );
			}

			if( $customer->get_billing_postcode() ){
				$location['postcode'] = sanitize_text_field( $customer->get_billing_postcode() );
			}

			$other_fields['billing_company'] = sanitize_text_field( $customer->get_billing_company() );
			$other_fields['billing_address_1'] = sanitize_text_field( $customer->get_billing_address_1() );
			$other_fields['billing_address_2'] = sanitize_text_field( $customer->get_billing_address_2() );
			$other_fields['billing_state'] = sanitize_text_field( $customer->get_billing_state() );
			$other_fields['shipping_first_name'] = sanitize_text_field( $customer->get_shipping_first_name() );
			$other_fields['shipping_last_name'] = sanitize_text_field( $customer->get_shipping_last_name() );
			$other_fields['shipping_company'] = sanitize_text_field( $customer->get_shipping_company() );
			$other_fields['shipping_address_1'] = sanitize_text_field( $customer->get_shipping_address_1() );
			$other_fields['shipping_address_2'] = sanitize_text_field( $customer->get_shipping_address_2() );
			$other_fields['shipping_city'] = sanitize_text_field( $customer->get_shipping_city() );
			$other_fields['shipping_state'] = sanitize_text_field( $customer->get_shipping_state() );
			$other_fields['shipping_postcode'] = sanitize_text_field( $customer->get_shipping_postcode() );
			$other_fields['shipping_country'] = sanitize_text_field( $customer->get_shipping_country() );

			if( method_exists( $customer, 'get_shipping_phone' ) ){
				$other_fields['shipping_phone'] = sanitize_text_field( $customer->get_shipping_phone() );
			}

			if( $customer->get_meta( $email_consent_field_name ) ){
				$user_data['email_consent'] = 1;
			}

		}else{

			if( check_ajax_referer( 'user_data', 'nonce', false ) ){ //If security check passed or user has logged in

				if( isset( $_POST['customer'] ) && is_array( $_POST['customer'] ) ){
					$customer = wp_unslash( $_POST['customer'] );

					//Validate checkout field names and values
					foreach( $customer as $key => $value ){
						
						if( !is_string( $key ) || !preg_match( '/\A[a-zA-Z0-9_-]+\z/', $key ) || !is_string( $value ) ){ //Field names containing quotes, braces or percent-encoded characters
							unset( $customer[$key] );
						}
					}

					//In case of data coming from block checkout and user has only provided Shipping details - change shipping fields to billing fields
					if( !preg_grep( '/^billing-/', array_keys( $customer ) ) && preg_grep( '/^shipping-/', array_keys( $customer ) ) ){
						
						foreach( $customer as $key => $value ){
							
							if( strpos( $key, 'shipping-' ) === 0 ){
								$new_key = str_replace( 'shipping-', 'billing-', $key );
								$customer[$new_key] = $value;
								unset( $customer[$key] );
							}
						}

						$other_fields['converted-shipping-to-billing'] = true;
					}

					foreach( $customer as $key => $value ){

						if( $key == 'billing-first_name' || $key == 'billing_first_name' ){
							$user_data['name'] = sanitize_text_field( $value );

						}elseif( $key == 'billing-last_name' || $key == 'billing_last_name' ){
							$user_data['surname'] = sanitize_text_field( $value );
						
						}elseif( $key == 'email' || $key == 'billing_email' ){
							$user_data['email'] = sanitize_email( $value );

						}elseif( $key == 'billing-phone' || $key == 'billing_phone' || $key == 'phone' ){
							$user_data['phone'] = sanitize_text_field( $value );

						}elseif( $key == $email_consent_field_name ){
							$user_data['email_consent'] = sanitize_text_field( $value );

						}elseif( $key == 'billing-country' || $key == 'billing_country' ){
							$location['country'] = sanitize_text_field( $value );

						}elseif( $key == 'billing-city' || $key == 'billing_city' ){
							$location['city'] = sanitize_text_field( $value );

						}elseif( $key == 'billing-postcode' || $key == 'billing_postcode' ){
							$location['postcode'] = sanitize_text_field( $value );

						}else{
							$other_fields[$key] = sanitize_text_field( $value );
						}
					}
				}
			}
		}

		if( empty( $location['country'] ) ){ //Try to locate country in case unknown
			$country = WC_Geolocation::geolocate_ip();
			$location['country'] = sanitize_text_field( $country['country'] );
		}

		$user_data['location'] = $location;
		$user_data['other_fields'] = $other_fields;
		return $user_data;
	}

	/**
	 * Check if visitor is a bot
	 * Checking only "Add to cart" actions in case of guest users
	 *
	 * @since    8.4
	 * @return   boolean
	 */
	function is_bot(){

		if( is_user_logged_in() ) return;

		if( current_filter() != 'woocommerce_add_to_cart' ) return;

		$bot = false;

		if( !apply_filters( 'cartbounty_disable_input_bot_test', false ) ){
			
			if( ( !isset( $_POST['cartbounty_bot_test'] ) || sanitize_text_field( $_POST['cartbounty_bot_test'] ) != '1' ) ){ 
				$bot = true;
			}
		}

		return $bot;
	}

	/**
	 * Method sets CartBounty session id value
	 *
	 * @since    5.0
	 */
	function set_cartbounty_session($session_id){
		if(!WC()->session->get('cartbounty_session_id')){ //In case browser session is not set, we make sure it gets set
			WC()->session->set('cartbounty_session_id', $session_id); //Storing session_id in WooCommerce session
		}
	}

	/**
	 * Method updates abandoned cart session from unknown session customer_id to known one in case if the user logs in
	 *
	 * @since    4.4
	 */
	function update_logged_customer_id(){

		if( !is_user_logged_in() ) return; //Exit if user is not logged in

		if( !WC()->session ) return; //Exit if WooCommerce session does not exist

		$customer_id = WC()->session->get_customer_id();
		$cartbounty_session_id = WC()->session->get( 'cartbounty_session_id' );

		if( $cartbounty_session_id === NULL || $cartbounty_session_id === $customer_id ) return; //Exit if CartBounty session does not exist or already matches customer ID

		global $wpdb;
		$cart_table = $wpdb->prefix . CARTBOUNTY_TABLE_NAME;

		//Updating session ID to match the one of a logged in user
		//phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Updates the saved cart session ID to match the logged in customer.
		$result = $wpdb->update(
			$cart_table,
			array( 'session_id' => $customer_id ),
			array( 'session_id' => $cartbounty_session_id ),
			array( '%s' ),
			array( '%s' )
		);

		WC()->session->set( 'cartbounty_session_id', $customer_id ); //Updating CartBounty session ID

		$cart = $this->read_cart();
		$user_data = $this->get_user_data();
		$user_ip = $this->get_user_ip();

		$this->update_cart_and_user_data( $cart, $user_data, $user_ip ); //Updating abandoned cart with logged in customer data
	}

	/**
	 * Method deletes duplicate abandoned carts from the database
	 *
	 * @since    4.4
	 * @param    $session_id			Session ID
	 * @param    $duplicate_count		Number of duplicate carts
	 */
	private function delete_duplicate_carts( $session_id, $duplicate_count ){
		global $wpdb;
		$cart_table = $wpdb->prefix . CARTBOUNTY_TABLE_NAME;

		if($duplicate_count){ //If we have updated at least one row
			if($duplicate_count > 1){ //Checking if we have updated more than a single row to know if there were duplicates
				$admin = $this->admin();
				$where_sentence = $admin->get_where_sentence('anonymous');
				//First delete all duplicate anonymous carts
				//phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- SQL conditions are generated internally from predefined SQL fragments and hardcoded integer cart types.
				$deleted_duplicate_anonymous_carts = $wpdb->query(
					$wpdb->prepare(
						"DELETE FROM $cart_table
						WHERE session_id = %s
						$where_sentence",
						$session_id
					)
				);

				$limit = $duplicate_count - $deleted_duplicate_anonymous_carts - 1;
				if($limit < 1){
					$limit = 0;
				}

				//phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Removes duplicate carts from CartBounty's custom table.
				$wpdb->query( //Leaving one cart remaining that can be identified
					$wpdb->prepare(
						"DELETE FROM $cart_table
						WHERE session_id = %s AND
						type != %d
						ORDER BY id DESC
						LIMIT %d",
						$session_id,
						$admin->get_cart_type('recovered'),
						$limit
					)
				);
			}
		}
	}

	/**
	 * Method builds and returns an array of cart products and their quantities, car total value, currency, time, session id
	 *
	 * @since    3.0
	 * @return   Array
	 */
	function read_cart(){

		if( !WC()->cart ) return; //Exit if WooCommerce cart has not been initialized

		//Retrieving cart total value and currency
		$cart_total = WC()->cart->total;
		$cart_currency = $this->get_selected_currency();
		$current_time = current_time( 'mysql', true ); //Retrieving current time
		$session_id = WC()->session->get( 'cartbounty_session_id' ); //Check if the session is already set
		
		if( empty( $session_id ) ){ //If session value does not exist - set one now
			$session_id = WC()->session->get_customer_id(); //Retrieving customer ID from WooCommerce sessions variable
		}

		if( WC()->session->get( 'cartbounty_from_link' ) && WC()->session->get( 'cartbounty_session_id' ) ){
			$session_id = WC()->session->get( 'cartbounty_session_id' );
		}

		//Retrieving cart
		$products = WC()->cart->get_cart_contents();
		$product_array = array();
				
		foreach( $products as $key => $product ){
			$item = wc_get_product( $product['data']->get_id() );
			$product_title = wp_strip_all_tags( $item->get_title() );
			$product_quantity = $product['quantity'];
			$product_variation_price = '';
			$product_tax = '';
			$variation_attributes = array();
			$product_variation_id = '';
			$product_attributes = '';

			if( isset( $product['line_total'] ) ){
				$product_variation_price = $product['line_total'];
			}

			if( isset( $product['line_tax'] ) ){ //If we have taxes, add them to the price
				$product_tax = $product['line_tax'];
			}

			//Handling product variations
			if( isset( $product['variation'] ) ){
				
				if( is_array( $product['variation'] ) ){
					foreach( $product['variation'] as $key => $variation ){
						$variation_attributes[$key] = $variation;
					}
				}
			}

			if( isset( $product['variation_id'] ) ){ //If user has chosen a variation
				$product_variation_id = $product['variation_id'];
				$product_attributes = $this->get_attribute_names( $variation_attributes, $product['product_id'] );
			}

			$product_data = array(
				'product_title' 				=> $product_title . $product_attributes,
				'quantity' 						=> $product_quantity,
				'product_id'					=> $product['product_id'],
				'product_variation_id' 			=> $product_variation_id,
				'product_variation_price' 		=> $product_variation_price,
				'product_variation_attributes' 	=> $variation_attributes,
				'product_tax' 					=> $product_tax
			);

			$product_array[] = $product_data;
		}

		return $results_array = array(
			'cart_total' 	=> $cart_total,
			'cart_currency' => $cart_currency,
			'current_time' 	=> $current_time,
			'session_id' 	=> $session_id,
			'cart_contents' => $product_array,
			'cart_hash' 	=> md5( maybe_serialize( $product_array ) ),
			'cart_meta' 	=> WC()->cart->get_cart_contents()
		);
	}

	/**
	 * Returns currently selected currency
	 * First going through session variable to check if currency has been set here since some currency switcher plugins may store this here
	 * After that look inside cart data for currency information since some plugins store it there
	 * Supporting these plugins by default:
	 * - WooPayments: Integrated WooCommerce Payments (built-in currency switcher)				[wcpay_currency]
	 * - YayCurrency – WooCommerce Multi-Currency Switcher 										[yay_currency_code]
	 *
	 * @since    8.7
	 * @return   string
	 */
	function get_selected_currency(){
		$currency_keys = array(
			'wcpay_currency',
		);

		foreach( $currency_keys as $key ){

			if( is_user_logged_in() ){ //For signed-in customers
				$currency = get_user_meta( get_current_user_id(), $key, true );
			
			}else{
				$currency = WC()->session->get( $key );
			}

			if( $currency ){
				return $currency;
			}
		}

		if( did_action( 'wp_loaded' ) ){
			//In case of YayCurrency, we must look inside cart data for stored currency code
			foreach( WC()->cart->get_cart() as $cart_item ){
				
				if( isset( $cart_item['yay_currency_code'] ) ){
					return $cart_item['yay_currency_code'];
				}
			}
		}

		return get_woocommerce_currency();
	}

	/**
	 * Retrieve product attribute names as comma sepparated string
	 *
	 * @since    8.1
	 * @return   string
	 * @param    array    	$variation_attributes   Product variation attributes
	 * @param    integer    $product_id   			Product number
	 */
	public function get_attribute_names( $variation_attributes, $product_id = '' ){
		$attribute_names = '';
		$labels = array();
		
		if( is_array( $variation_attributes ) ){
			foreach( $variation_attributes as $attribute_name => $attribute_value ){

				$attribute_name = str_replace( 'attribute_', '', $attribute_name );
				$product_terms = wc_get_product_terms( $product_id, $attribute_name );

				if( is_array( $product_terms ) ){
					foreach( $product_terms as $key => $term ){

						if( $term->slug == $attribute_value ){
							$labels[] = $term->name;
							break;
						}
					}
				}
			}
		}

		if( !empty( $labels ) ){
			$attribute_names = ': ' . implode( ', ', $labels );
		}

		return $attribute_names;
	}
	
	/**
	 * Method restores previous Checkout form data for users who are not registered
	 *
	 * @since    2.0
	 * @return   Input field values
	 */
	public function restore_classic_checkout_fields(){

		if( !class_exists( 'WooCommerce' ) ) return; //If WooCommerce does not exist

		if( !is_checkout() ) return; //Exit if not on checkout page

		if( has_block( 'woocommerce/checkout' ) ) return; //Stop block checkout detected

		if( is_user_logged_in() ) return; //Let WooCommerce restore registered customer data

		if( !apply_filters( 'cartbounty_restore_classic_checkout', true ) ) return;

		$saved_cart = $this->get_saved_cart();

		if( !$saved_cart ) return;

		$admin = $this->admin();
		$get_consent_field_data = $admin->get_consent_field_data( 'field_name' );
		$other_fields = array();

		if( is_serialized( $saved_cart->other_fields ) ){
			$other_fields = @unserialize( $saved_cart->other_fields, array( 'allowed_classes' => false ) );
		}

		if( is_array( $other_fields ) ){
			$other_fields = array_filter( $other_fields, 'is_scalar' ); //Removing objects and nested arrays from the resulting checkout fields while preserving strings and boolean values

		}else{
			$other_fields = array();
		}

		$location_data = $admin->get_cart_location( $saved_cart->location );

		if( empty( $_POST['billing_first_name'] ) ){
			$_POST['billing_first_name'] = esc_html( $saved_cart->name );
		}

		if( empty( $_POST['billing_last_name'] ) ){
			$_POST['billing_last_name'] = esc_html( $saved_cart->surname );
		}

		if( empty( $_POST['billing_email'] ) ){
			$_POST['billing_email'] = esc_html( $saved_cart->email );
		}

		if( empty( $_POST['billing_phone'] ) ){
			$_POST['billing_phone'] = esc_html( $saved_cart->phone );
		}

		if( empty( $_POST[$get_consent_field_data] ) ){
			$_POST[$get_consent_field_data] = $admin->get_customers_consent( $saved_cart );
		}

		if( empty( $_POST['billing_country'] ) ){
			$_POST['billing_country'] = esc_html( $location_data['country'] );
		}

		if( empty( $_POST['billing_city'] ) ){
			$_POST['billing_city'] = esc_html( $location_data['city'] );
		}

		if( empty( $_POST['billing_postcode'] ) ){
			$_POST['billing_postcode'] = esc_html( $location_data['postcode'] );
		}

		if( is_array( $other_fields ) ){
			
			foreach( $other_fields as $key => $value ){
				
				if( empty( $_POST[$key] ) ){

					if( $key == 'ship-to-different-address-checkbox' ){
					
						if( $value ){
							add_filter( 'woocommerce_ship_to_different_address_checked', '__return_true' );
						}

					}elseif( $key == 'createaccount' ){

						if( $value ){
							add_filter( 'woocommerce_create_account_default_checked', '__return_true' );
						}
					}

					$_POST[$key] = esc_html( $value );
				}
			}
		}

		//Restore FunnelKit separate billing address selection
		if( function_exists( 'WFACP_Core' ) && is_array( $other_fields ) ){

			//Check if the customer previously selected a separate billing address
			$restore_different_billing = !empty( $other_fields['billing_same_as_shipping'] );

			//For older carts without the FunnelKit checkbox saved, compare billing and shipping addresses
			if( !isset( $other_fields['billing_same_as_shipping'] ) && !empty( $other_fields['billing_address_1'] ) && !empty( $other_fields['shipping_address_1'] ) ){

				//If addresses differ, assume the customer used a separate billing address
				if( $other_fields['billing_address_1'] !== $other_fields['shipping_address_1'] ){
					$restore_different_billing = true;
				}
			}

			if( $restore_different_billing ){

				//Restore the checkbox selection unless the customer has already submitted a new value
				if( !isset( $_POST['billing_same_as_shipping'] ) ){
					$_POST['billing_same_as_shipping'] = '1';
				}

				//FunnelKit uses its own filter to determine the checkbox state when rendering the checkout
				add_filter( 'wfacp_check_different_shipping', array( $this, 'restore_funnelkit_address_toggle' ), 10, 3 );
			}
		}
	}

	/**
	 * Method restores WooCommerce block checkout input fields
	 *
	 * @since    8.4
	 */
	public function restore_block_checkout_fields(){

		if( !class_exists( 'WooCommerce' ) ) return; //If WooCommerce does not exist

		if( is_admin() ) return; //Do not restore checkout fields in administration area

		if( is_user_logged_in() ) return; //Let WooCommerce restore registered customer data

		if( !apply_filters( 'cartbounty_restore_block_checkout', true ) ) return;

		if( !WC()->session || !WC()->customer || !WC()->cart ) return;

		$saved_cart = $this->get_saved_cart();

		if( !$saved_cart ) return;

		$this->update_woocommerce_customer( $saved_cart );
	}

	/**
	 * Method restores FunnelKit billing address selection
	 *
	 * @since    8.11
	 * @param    mixed     $value    Default field value
	 * @param    string    $key      Field name
	 * @param    array     $field    Field settings
	 * @return   mixed
	 */
	public function restore_funnelkit_address_toggle( $value, $key, $field ){

		if( $key == 'billing_same_as_shipping' && !empty( $_POST[$key] ) ){ //Only override the checkbox when CartBounty has restored its selected state
			return 1;
		}

		return $value;
	}

	/**
	 * Method updates WooCommerce customer data with saved CartBounty customer information
	 *
	 * Used for restoring Block checkout fields and making customer data captured
	 * by CartBounty Tools immediately available to WooCommerce checkout.
	 *
	 * @since    8.11
	 * @return   boolean
	 * @param    object|array|boolean    $saved_cart    Saved CartBounty customer data
	 */
	public function update_woocommerce_customer( $saved_cart = false ){

		if( !class_exists( 'WooCommerce' ) ) return false; //If WooCommerce does not exist

		if( is_user_logged_in() ) return false; //Let WooCommerce use registered customer data

		if( !WC()->session || !WC()->customer ) return false;

		if( !$saved_cart ){
			$saved_cart = $this->get_saved_cart();
		}

		if( !$saved_cart ) return false;

		$saved_cart = (object)$saved_cart;

		$admin = $this->admin();
		$customer = WC()->customer;
		$other_fields = array();
		$location_data = array(
			'country' 	=> '',
			'city' 		=> '',
			'postcode' 	=> '',
		);

		//Restore location data
		if( !empty( $saved_cart->location ) ){

			if( is_array( $saved_cart->location ) ){
				$location_data = wp_parse_args( $saved_cart->location, $location_data );

			}else{
				$location_data = wp_parse_args( $admin->get_cart_location( $saved_cart->location ), $location_data );
			}
		}

		//Restore additional checkout fields
		if( !empty( $saved_cart->other_fields ) ){
			$other_fields = $saved_cart->other_fields;

			if( is_serialized( $other_fields ) ){
				$other_fields = @unserialize( $other_fields, array( 'allowed_classes' => false ) );
			}

			if( is_array( $other_fields ) ){
				$other_fields = array_filter( $other_fields, 'is_scalar' ); //Removing objects and nested arrays from the resulting checkout fields while preserving strings and boolean values
			
			}else{
				$other_fields = array();
			}
		}

		$customer_data = array();

		//Restore main billing customer details
		if( !empty( $saved_cart->name ) ){
			$customer_data['billing_first_name'] = sanitize_text_field( $saved_cart->name );
		}

		if( !empty( $saved_cart->surname ) ){
			$customer_data['billing_last_name'] = sanitize_text_field( $saved_cart->surname );
		}

		if( !empty( $saved_cart->email ) ){
			$customer_data['billing_email'] = sanitize_email( $saved_cart->email );
		}

		if( !empty( $saved_cart->phone ) ){
			$customer_data['billing_phone'] = sanitize_text_field( $saved_cart->phone );
		}

		if( !empty( $location_data['country'] ) ){
			$customer_data['billing_country'] = sanitize_text_field( $location_data['country'] );
		}

		if( !empty( $location_data['city'] ) ){
			$customer_data['billing_city'] = sanitize_text_field( $location_data['city'] );
		}

		if( !empty( $location_data['postcode'] ) ){
			$customer_data['billing_postcode'] = sanitize_text_field( $location_data['postcode'] );
		}

		/*
		 * When Block checkout only provided shipping fields, CartBounty converts them
		 * to billing fields while saving the abandoned cart and adds this marker.
		 */
		$use_same_address_for_billing = !empty( $other_fields['converted-shipping-to-billing'] );

		//If no separate shipping fields were captured, assume billing and shipping addresses are the same
		if( !$use_same_address_for_billing ){

			$shipping_fields = preg_grep( '/^shipping[-_]/', array_keys( $other_fields ) );

			if( empty( $shipping_fields ) ){
				$use_same_address_for_billing = true;
			}
		}

		//Restore remaining billing and shipping customer fields
		$allowed_fields = array(
			'billing_first_name',
			'billing_last_name',
			'billing_company',
			'billing_address_1',
			'billing_address_2',
			'billing_city',
			'billing_state',
			'billing_postcode',
			'billing_country',
			'billing_phone',
			'billing_email',
			'shipping_first_name',
			'shipping_last_name',
			'shipping_company',
			'shipping_address_1',
			'shipping_address_2',
			'shipping_city',
			'shipping_state',
			'shipping_postcode',
			'shipping_country',
			'shipping_phone',
		);

		foreach( $other_fields as $key => $value ){

			$key = str_replace( '-', '_', $key ); //Convert Block checkout field format to WC_Customer format

			if( in_array( $key, $allowed_fields, true ) && $value !== '' ){
				$customer_data[$key] = sanitize_text_field( $value );
			}
		}

		/*
		 * If billing and shipping addresses are the same, copy billing customer data
		 * to shipping fields so Block checkout can populate its primary address form.
		 */
		if( $use_same_address_for_billing ){

			$billing_shipping_fields = array(
				'billing_first_name'	=> 'shipping_first_name',
				'billing_last_name'		=> 'shipping_last_name',
				'billing_company'		=> 'shipping_company',
				'billing_address_1'		=> 'shipping_address_1',
				'billing_address_2'		=> 'shipping_address_2',
				'billing_city'			=> 'shipping_city',
				'billing_state'			=> 'shipping_state',
				'billing_postcode'		=> 'shipping_postcode',
				'billing_country'		=> 'shipping_country',
				'billing_phone'			=> 'shipping_phone',
			);

			foreach( $billing_shipping_fields as $billing_key => $shipping_key ){

				if( !empty( $customer_data[$billing_key] ) ){
					$customer_data[$shipping_key] = $customer_data[$billing_key];
				}
			}
		}

		if( empty( $customer_data ) ) return false;

		$customer->set_props( $customer_data );
		$customer->save();

		return true;
	}

	/**
	 * Method handles WooCommerce guest to registered customer session transition
	 *
	 * When a customer who returned from a CartBounty recovery link signs in,
	 * update the abandoned cart session ID.
	 *
	 * @since    8.11
	 * @param    string    $guest_session_id    Previous WooCommerce guest session ID
	 * @param    string    $user_session_id     Registered WooCommerce customer ID
	 */
	public function handle_customer_login( $guest_session_id, $user_session_id ){

		if( !WC()->session ) return;

		if( !WC()->session->get( 'cartbounty_from_link' ) ) return; //Only handle customers who returned from a CartBounty recovery link

		//Remove previously saved WooCommerce persistent cart to prevent it from being merged with restored CartBounty cart
		delete_user_meta( (int)$user_session_id, '_woocommerce_persistent_cart_' . get_current_blog_id() );
		$cartbounty_session_id = WC()->session->get( 'cartbounty_session_id' );

		if( !empty( $cartbounty_session_id ) && (string)$cartbounty_session_id !== (string)$user_session_id ){

			global $wpdb;
			$cart_table = $wpdb->prefix . CARTBOUNTY_TABLE_NAME;

			//Update abandoned cart session ID to match the logged in customer
			//phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Updates abandoned cart session ID after customer login.
			$wpdb->update(
				$cart_table,
				array( 'session_id' => $user_session_id ),
				array( 'session_id' => $cartbounty_session_id ),
				array( '%s' ),
				array( '%s' )
			);

			WC()->session->set( 'cartbounty_session_id', $user_session_id );
		}
	}

	/**
	 * Retrieving current user's saved abandoned cart
	 *
	 * @since    8.1
	 * @return   array
	 */
	function get_saved_cart(){
		global $wpdb;
		$admin = $this->admin();
		$cart_table = $wpdb->prefix . CARTBOUNTY_TABLE_NAME;
		
		$this->update_logged_customer_id(); //If current user had an abandoned cart before - restore session ID in case of user switching

		$cart = $this->read_cart();

		if( !isset( $cart['session_id'] ) ) return;

		//Retrieve a single, latest edited abandoned cart with current customer ID
		//phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Retrieves the latest saved cart from CartBounty's custom table.
		$saved_cart = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT *
				FROM $cart_table
				WHERE session_id = %s
				ORDER BY time DESC",
				$cart['session_id']
			)
		);

		return $saved_cart;
	}


	/**
	 * Method saves and updates total count of captured recoverable abandoned carts
	 *
	 * @since    5.0
	 */
	function increase_recoverable_cart_count(){

		if( !WC()->session ) return; //If session does not exist, exit

		if( WC()->session->get( 'cartbounty_recoverable_count_increased' ) ) return; //Exit function in case we already have run this once

		WC()->session->set( 'cartbounty_recoverable_count_increased', true );

		if( WC()->session->get( 'cartbounty_from_link' ) ) return; //Exit if user returned from link - it means we have increased this before

		$admin = $this->admin();
		$misc_settings = $admin->get_settings( 'misc_settings' );
		$misc_settings['recoverable_carts'] = $misc_settings['recoverable_carts'] + 1;
		update_option( 'cartbounty_misc_settings', $misc_settings );

		if( WC()->session->get( 'cartbounty_anonymous_count_increased' ) ){ //In case we previously increased anonymous cart count, we must now reduce it as it has been turned to recoverable
			$this->decrease_anonymous_cart_count( 1 );
		}
	}

	/**
	 * Method saves and updates total count of captured anonymous carts
	 *
	 * @since    5.0
	 */
	function increase_anonymous_cart_count(){

		if( !WC()->session ) return; //If session does not exist, exit

		if( WC()->session->get( 'cartbounty_anonymous_count_increased' ) ) return; //Exit in case we already have run this once

		$admin = $this->admin();
		$misc_settings = $admin->get_settings( 'misc_settings' );
		$misc_settings['anonymous_carts'] = $misc_settings['anonymous_carts'] + 1;
		update_option( 'cartbounty_misc_settings', $misc_settings );

		WC()->session->set( 'cartbounty_anonymous_count_increased', 1 );
	}

	/**
	 * Method saves and updates total count of recovered carts
	 *
	 * @since    7.0
	 */
	function increase_recovered_cart_count(){

		if( !WC()->session ) return; //If session does not exist, exit function

		if( WC()->session->get( 'cartbounty_recovered_count_increased' ) ) return; //Exit function in case we already have run this once

		WC()->session->set( 'cartbounty_recovered_count_increased', 1 );

		$admin = $this->admin();
		$misc_settings = $admin->get_settings( 'misc_settings' );
		$misc_settings['recovered_carts'] = $misc_settings['recovered_carts'] + 1;
		update_option( 'cartbounty_misc_settings', $misc_settings );
	}

	/**
	 * Method decreases the total count of captured abandoned carts
	 *
	 * @since    5.0
	 * @param    integer 	$count    			Cart count
	 */
	function decrease_recoverable_cart_count( $count ){
		if( !class_exists( 'WooCommerce' ) ) return; //If WooCommerce does not exist

		$admin = $this->admin();
		$misc_settings = $admin->get_settings( 'misc_settings' );
		$misc_settings['recoverable_carts'] = $misc_settings['recoverable_carts'] - $count;
		update_option( 'cartbounty_misc_settings', $misc_settings ); //Decreasing the count by one abandoned cart

		if( WC()->session ) {
			WC()->session->__unset( 'cartbounty_recoverable_count_increased' );
			$this->increase_anonymous_cart_count(); //Since this is no longer a recoverable cart - must make sure we update anonymous cart count
		}
	}

	/**
	 * Method decreases the total count of captured anonymous carts
	 *
	 * @since    5.0
	 * @param    $count    Cart number - integer 
	 */
	function decrease_anonymous_cart_count( $count ){
		if( !class_exists( 'WooCommerce' ) ) return; //If WooCommerce does not exist

		$admin = $this->admin();
		$misc_settings = $admin->get_settings( 'misc_settings' );
		$misc_settings['anonymous_carts'] = $misc_settings['anonymous_carts'] - $count;

		update_option( 'cartbounty_misc_settings', $misc_settings );

		if( WC()->session ){
			WC()->session->__unset( 'cartbounty_anonymous_count_increased' );
		}
	}

	/**
	 * Outputting email form if anonymous user who is not logged in wants to leave with a full shopping cart
	 *
	 * @since    3.0
	 */
	function display_exit_intent_form(){
		if( !class_exists( 'WooCommerce' ) ) return; //If WooCommerce does not exist

		if( !$this->tool_enabled( 'exit_intent' ) || !WC()->cart ) return; //If Exit Intent disabled or WooCommerce cart does not exist

		$admin = $this->admin();
		$user_is_admin = $admin->user_is_admin();
		$this->build_exit_intent_output( $user_is_admin ); //Creating the Exit Intent output
		echo "<script>localStorage.setItem( 'cartbounty_product_count', " . (int) $this->get_cart_product_count() . " )</script>";
	}

	/**
	 * Building the Exit Intent output
	 *
	 * @since    3.0
	 * @return   string
	 * @param    $current_user_is_admin    If the current user has Admin rights or not - boolean
	 */
	function build_exit_intent_output( $current_user_is_admin ){
		global $wpdb;
		$admin = $this->admin();
		$cart_table = $wpdb->prefix . CARTBOUNTY_TABLE_NAME;
		$cart = $this->read_cart();
		$heading = $admin->get_tools_defaults('heading', 'exit_intent');
		$content = $admin->get_tools_defaults('content', 'exit_intent');
		$ei_settings = $admin->get_settings( 'exit_intent' );
		$main_color = $ei_settings['main_color'];
		$inverse_color = $ei_settings['inverse_color'];
		$where_sentence = $admin->get_where_sentence('recoverable');

		$tools_consent = $admin->get_tools_consent();
		$consent_settings = $admin->get_consent_settings();
		$email_consent_enabled = $consent_settings['email'];
		$consent_enabled = false;

		if( trim( $ei_settings['heading'] ) != '' ){ //If the value is not empty and does not contain only whitespaces
			$heading = $admin->sanitize_field( $ei_settings['heading'] );
		}

		if( trim( $ei_settings['content'] ) != '' ){ //If the value is not empty and does not contain only whitespaces
			$content = $admin->sanitize_field( $ei_settings['content'] );
		}

		if(!$main_color){
			$main_color = '#e3e3e3';
		}
		if(!$inverse_color){
			$inverse_color = $this->invert_color($main_color);
		}

		//Retrieve a single row with current customer ID
		//phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- SQL conditions are generated internally from predefined SQL fragments and hardcoded integer cart types.
		$row = $wpdb->get_row($wpdb->prepare(
			"SELECT *
			FROM $cart_table
			WHERE session_id = %s
			$where_sentence",
			$cart['session_id'])
		);

		if($row && !$current_user_is_admin){ //Exit if cart already saved and the current user is not admin
			return;
		}
		
		//Prepare Exit Intent image
		$image_id = $ei_settings['image'];
		$image_url = $this->get_plugin_url() . '/public/assets/abandoned-shopping-cart.gif';
		if($image_id){
			$image = wp_get_attachment_image_src( $image_id, 'full' );
			if(is_array($image)){
				$image_url = $image[0];
			}
		}

		if( ( $email_consent_enabled ) ){
			$consent_enabled = true;
		}

		$args = array(
			'image_url' 		=> $image_url,
			'heading' 			=> $heading,
			'content' 			=> $content,
			'main_color' 		=> $main_color,
			'inverse_color' 	=> $inverse_color,
			'consent_enabled' 	=> $consent_enabled,
			'tools_consent' 	=> $tools_consent,
			'title' 			=> esc_html__( 'You were not leaving your cart just like that, right?', 'woo-save-abandoned-carts' ),
			'alt' 				=> esc_html__( 'You were not leaving your cart just like that, right?', 'woo-save-abandoned-carts' ),
		);

		return $this->get_template( 'cartbounty-exit-intent.php', $args );
	}

	/**
	 * Checking if we Exit Intent is enabled
	 *
	 * @since    3.0
	 * @return   boolean
	 * @param    string    $tool    Tool that is being checked
	 */
	function tool_enabled( $tool ){
		$admin = $this->admin();

		switch ( $tool ) {
			case 'exit_intent':
				$ei_settings = $admin->get_settings( 'exit_intent' );
				$tool_enabled = $ei_settings['status'];
				$test_mode_on = $ei_settings['test_mode'];
				break;
		}

		$user_is_admin = $admin->user_is_admin();

		if( $test_mode_on && $user_is_admin ){
			//Outputting tool for Testing purposes to Administrators
			return true;

		}elseif( $tool_enabled && !$test_mode_on && !is_user_logged_in() ){
			//Outputting tool for all users who are not logged in
			return true;
			
		}else{
			//Tool is not enabled
			return false;
		}
	}

	/**
	 * Getting inverse color from the given one
	 *
	 * @since    3.0
	 * @return   string
	 * @param    $color    Color code - string
	 */
	function invert_color( $color ){
	    $color = str_replace('#', '', $color);
	    if (strlen($color) != 6){ return '000000'; }
	    $rgb = '';
	    for ($x=0;$x<3;$x++){
	        $c = 255 - hexdec(substr($color,(2*$x),2));
	        $c = ($c < 0) ? 0 : dechex($c);
	        $rgb .= (strlen($c) < 2) ? '0'.$c : $c;
	    }
	    return '#'.$rgb;
	}

	/**
	 * Get the plugin url.
	 *
	 * @since    3.0
	 * @return   string
	 */
	public function get_plugin_url() {
		return plugins_url( '/', dirname(__FILE__) );
	}

	/**
	 * Locating template file.
	 * Method returns the path to the template
	 *
	 * Search Order:
	 * 1. /themes/theme/templates/emails/$template_name
	 * 2. /themes/theme/templates/$template_name
	 * 3. /themes/theme/$template_name
	 * 4. /plugins/woo-save-abandoned-carts/templates/$template_name
	 *
	 * @since    3.0
	 * @return   string
	 * @param 	 string    $template_name - template to load.
	 * @param 	 string    $string $template_path - path to templates.
	 * @param    string    $default_path - default path to template files.
	 */
	function get_template_path( $template_name, $template_path = '', $default_path = '' ){
		$search_array = array();

		// Set variable to search folder of theme.
		if( !$template_path ){
			$template_path = 'templates/';
		}

		//Add paths to look for template files
		$search_array[] = $template_path . 'emails/' . $template_name; 
		$search_array[] = $template_path . $template_name;
		$search_array[] = $template_name;

		// Search template file in theme folder.
		$template = locate_template( $search_array );

		// Set default plugin templates path.
		if( !$default_path ){
			$default_path = plugin_dir_path( __FILE__ ) . '../templates/'; // Path to the template folder
		}

		// Get plugins template file.
		if( !$template ){
			$template = $default_path . $template_name;
		}

		return apply_filters( 'cartbounty_get_template_path', $template, $template_name, $template_path, $default_path );
	}

	/**
	 * Get the template.
	 *
	 * @since    3.0
	 *
	 * @param    string    $template_name - template to load.
	 * @param    array     $args - args passed for the template file.
	 * @param    string    $string $template_path - path to templates.
	 * @param    string	   $default_path - default path to template files.
	 */
	function get_template( $template_name, $args = array(), $template_path = '', $default_path = '' ) {
		if ( is_array( $args ) && isset( $args ) ){
			extract( $args );
		}
		$template_file = $this->get_template_path($template_name, $template_path, $default_path);
		
		if ( !file_exists( $template_file ) ){ //Handling error output in case template file does not exist
			_doing_it_wrong( __FUNCTION__, sprintf( 'Template file %s does not exist.', esc_html( $template_file ) ), '6.1' );

			return;
		}
		include $template_file;
	}

	/**
	 * Check what is the source of the saved abandoned cart and return it
	 * Source types NULL = checkout, 1 = Exit Intent, 3 = Custom email or phone field
	 *
	 * @since    7.3
	 * @return 	 Array
	 */
	function get_cart_source(){
		$source = '';

		if(WC()->session){ //If session exists

			if(!WC()->session->get('cartbounty_saved_via')){ //If we do not know how the cart was initially saved
				
				if(isset($_POST['source'])){ //Check if data coming from a source or not
					switch ( $_POST['source'] ) {
						case 'cartbounty_exit_intent':
							$source = 1;
							break;

						case 'cartbounty_custom_field':
							$source = 3;
							break;
					}

					if(!empty($source)){
						WC()->session->set('cartbounty_saved_via', $source);
					}
				}
				
			}else{ //In case we already know how the cart was initially saved - retrieve the information from session
				$source = WC()->session->get('cartbounty_saved_via');
			}
		}
		return array(
			'source' 	=> $source
		);
	}

	/**
	 * Get product count isnide shopping cart
	 *
	 * @since    7.1.3
	 * @return   integer
	 */
	function get_cart_product_count(){
		$count = 0;

		if( WC()->cart ){
			$count = WC()->cart->get_cart_contents_count();
		}

		return $count;
	}

	/**
	 * Get a list of WooCommerce checkout fields that should be saved
	 *
	 * @since    8.4
	 * @return   string
	 */
	function get_checkout_fields(){
		$admin = $this->admin();
		$consent_field = $admin->get_consent_field_data( 'field_name' );
		$selectors = array(
			"email",
			"billing_email",
			"billing-country",
			"billing_country",
			"billing-first_name",
			"billing_first_name",
			"billing-last_name",
			"billing_last_name",
			"billing-company",
			"billing_company",
			"billing-address_1",
			"billing_address_1",
			"billing-address_2",
			"billing_address_2",
			"billing-city",
			"billing_city",
			"billing-state",
			"billing_state",
			"billing-postcode",
			"billing_postcode",
			"billing-phone",
			"billing_phone",
			"shipping-country",
			"shipping_country",
			"shipping-first_name",
			"shipping_first_name",
			"shipping-last_name",
			"shipping_last_name",
			"shipping-company",
			"shipping_company",
			"shipping-address_1",
			"shipping_address_1",
			"shipping-address_2",
			"shipping_address_2",
			"shipping-city",
			"shipping_city",
			"shipping-state",
			"shipping_state",
			"shipping-postcode",
			"shipping_postcode",
			"shipping-phone",
			"shipping_phone",
			"checkbox-control-1",
			"ship-to-different-address-checkbox",
			"checkbox-control-0",
			"createaccount",
			"checkbox-control-2",
			"order-notes textarea",
			"order_comments",
		);

		if( $consent_field ){
			$selectors[] = $consent_field;
		}

		return '#' . implode(', #', apply_filters( 'cartbounty_checkout_fields', $selectors ) );
	}

	/**
	 * Get custom email field selectors (required for adding email to abandoned cart data input field data from 3rd party plugins)
	 * Ability to use a filter to edit this list
	 *
	 * Supporting these plugins by default:
	 * - CartBounty custom email field option									[cartbounty]
	 * - WooCommerce MyAccount login form										[woocommerce]
	 * - WPForms Lite by by WPForms												[wpforms]
	 * - Popup Builder by Looking Forward Software Incorporated					[sgpb]
	 * - Popup Maker by Popup Maker												[pum]
	 * - Ninja Forms by Saturday Drive											[ninja]
	 * - Contact Form 7 by Takayuki Miyoshi										[wpcf7]
	 * - Fluent Forms by Contact Form - WPManageNinja LLC						[fluentform]
	 * - Newsletter, SMTP, Email marketing and Subscribe forms by Brevo			[sib]
	 * - MailPoet by MailPoet													[mailpoet]
	 * - Newsletter by Stefano Lissa & The Newsletter Team						[tnp]
	 * - OptinMonster by OptinMonster Popup Builder Team						[optinmonster]
	 * - OptiMonk: Popups, Personalization & A/B Testing by OptiMonk			[optimonk]
	 * - Poptin by Poptin														[poptin]
	 * - Gravity Forms by Gravity Forms											[gform]
	 * - Popup Anything by WP OnlineSupport, Essential Plugin					[paoc]
	 * - Popup Box by Popup Box Team											[ays]
	 * - Hustle by WPMU DEV														[hustle]
	 * - Popups for Divi by divimode.com										[popdivi]
	 * - Brave Conversion Engine by Brave										[brave]
	 * - Popup by Supsystic by supsystic.com									[ppspopup]
	 * - Login/Signup Popup by XootiX											[xoologin]
	 *
	 * @since    7.3
	 * @return   string
	 */
	function get_custom_email_selectors(){
		$selectors = apply_filters( 'cartbounty_custom_email_selectors',
			array(
				'cartbounty' 	=> '.cartbounty-custom-email-field',
				'woocommerce' 	=> '.login #username',
				'wpforms' 		=> '.wpforms-container input[type="email"]',
				'sgpb' 			=> '.sgpb-form input[type="email"]',
				'pum' 			=> '.pum-container input[type="email"]',
				'ninja'			=> '.nf-form-cont input[type="email"]',
				'wpcf7'			=> '.wpcf7 input[type="email"]',
				'fluentform'	=> '.fluentform input[type="email"]',
				'sib'			=> '.sib_signup_form input[type="email"]',
				'mailpoet'		=> '.mailpoet_form input[type="email"]',
				'tnp'			=> '.tnp input[type="email"]',
				'optinmonster'	=> '.om-element input[type="email"]',
				'optimonk'		=> '.om-holder input[type="email"]',
				'poptin'		=> '.poptin-popup input[type="email"]',
				'gform'			=> '.gform_wrapper input[type="email"]',
				'paoc'			=> '.paoc-popup input[type="email"]',
				'ays'			=> '.ays-pb-form input[type="email"]',
				'hustle'		=> '.hustle-form input[type="email"]',
				'popdivi'		=> '.et_pb_section input[type="email"]',
				'brave'			=> '.brave_form_form input[type="email"]',
				'ppspopup'		=> '.ppsPopupShell input[type="email"]',
				'xoologin'		=> '.xoo-el-container input[type="email"], .xoo-el-container input[name="xoo-el-username"]',
			)
		);

		return implode( ', ', $selectors );
	}

	/**
	 * Get custom phone field selectors (required for adding phone to abandoned cart data input field data from 3rd party plugins)
	 * Ability to use a filter to edit this list
	 *
	 * Supporting these plugins by default:
	 * - CartBounty custom email field option									[cartbounty]
	 * - WPForms Lite by by WPForms												[wpforms]
	 * - Popup Builder by Looking Forward Software Incorporated					[sgpb]
	 * - Ninja Forms by Saturday Drive											[ninja]
	 * - Contact Form 7 by Takayuki Miyoshi										[wpcf7]
	 * - Fluent Forms by Contact Form - WPManageNinja LLC						[fluentform]
	 * - OptinMonster by OptinMonster Popup Builder Team						[optinmonster]
	 * - OptiMonk: Popups, Personalization & A/B Testing by OptiMonk			[optimonk]
	 * - Poptin by Poptin														[poptin]
	 * - Gravity Forms by Gravity Forms											[gform]
	 * - Popup Anything by WP OnlineSupport, Essential Plugin					[paoc]
	 * - Popup Box by Popup Box Team											[ays]
	 * - Hustle by WPMU DEV														[hustle]
	 * - Popups for Divi by divimode.com										[popdivi]
	 * - Login/Signup Popup by XootiX											[xoologin]
	 *
	 * @since    8.3
	 * @return   string
	 */
	function get_custom_phone_selectors(){
		$selectors = apply_filters( 'cartbounty_custom_phone_selectors',
			array(
				'cartbounty' 	=> '.cartbounty-custom-phone-field',
				'wpforms' 		=> '.wpforms-container input[type="tel"]',
				'sgpb' 			=> '.sgpb-form input[type="tel"]',
				'ninja'			=> '.nf-form-cont input[type="tel"]',
				'wpcf7'			=> '.wpcf7 input[type="tel"]',
				'fluentform'	=> '.fluentform input[type="tel"]',
				'optinmonster'	=> '.om-element input[type="tel"]',
				'optimonk'		=> '.om-holder input[type="tel"]',
				'poptin'		=> '.poptin-popup input[type="tel"]',
				'gform'			=> '.gform_wrapper input[type="tel"]',
				'paoc'			=> '.paoc-popup input[type="tel"]',
				'ays'			=> '.ays-pb-form input[type="tel"]',
				'hustle'		=> '.hustle-form input[name="phone"]',
				'popdivi'		=> '.et_pb_section input[type="tel"]',
				'xoologin'		=> '.xoo-el-container input[type="tel"]',
			)
		);

		return implode( ', ', $selectors );
	}

	/**
	 * Get custom "Add to cart" button selectors
	 * Ability to use a filter to edit this list
	 *
	 * Supporting these plugins by default:
	 * - CartBounty custom add to cart button class								[cartbounty]
	 * - WooCommerce 															[woocommerce]
	 * - YITH WooCommerce Frequently Bought Together by YITH					[yith-wfbt]
	 *
	 * @since    10.7
	 * @return   string
	 */
	function get_custom_add_to_cart_button_selectors(){
		$selectors = apply_filters( 'cartbounty_custom_add_to_cart_button_selectors',
			array(
				'cartbounty' 	=> '.cartbounty-add-to-cart',
				'woocommerce' 	=> '.add_to_cart_button, .ajax_add_to_cart, .single_add_to_cart_button',
				'yith-wfbt' 	=> '.yith-wfbt-submit-button',
			)
		);

		return implode( ', ', $selectors );
	}

	/**
	 * Get user IP address
	 * Allows third-party plugins to control whether the visitor's IP address should be saved.
	 * HTTP_X_FORWARDED_FOR can contain a chain of comma-separated
	 * addresses. The first one usually is the original client, but it can't be trusted for authenticity
	 *
	 * @since    8.8
	 * @return   string
	 */
	function get_user_ip(){

		//Allow consent management plugins to prevent IP address storage until visitor consent is given
		if( !apply_filters( 'cartbounty_save_ip_address', true ) ) return ''; //Exit if saving IP address is disabled

		$ip = '';

		$headers = array(
			'HTTP_CLIENT_IP',
			'HTTP_X_FORWARDED_FOR',
			'HTTP_X_FORWARDED',
			'HTTP_X_CLUSTER_CLIENT_IP',
			'HTTP_FORWARDED_FOR',
			'HTTP_FORWARDED',
			'REMOTE_ADDR',
		);

		foreach( $headers as $header ) {
			
			if ( array_key_exists( $header, $_SERVER ) ){
				$address_chain = explode( ',', $_SERVER[$header] );
				$ip = trim( $address_chain[0] );

				break;
			}
		}

		if( !filter_var( $ip, FILTER_VALIDATE_IP ) ) { //Check if a valid IP provided
			$ip = '';
		}

		return $ip;
	}

	/**
	 * Method checks if WooCommerce cart is empty and clears abandoned cart data only during actual cart removal events
	 *
	 * @since    8.11
	 * @return   boolean
	 * @param    array      $cart      Cart data
	 */
	function maybe_clear_cart_data( $cart = array() ){
		
		if( !empty( $cart['cart_contents'] ) ){
			return false;
		}

		if( current_filter() === 'woocommerce_cart_item_removed' || current_filter() === 'woocommerce_cart_item_removed_from_session' || current_filter() === 'woocommerce_cart_emptied' ){
			$admin = $this->admin();
			$admin->clear_cart_data();
		}

		return true;
	}
}