<?php
if ( ! defined( 'ABSPATH' ) ) exit; // Exit if accessed directly

if ( ! class_exists( 'WP_GSF_Abandoned_Customers' ) ) {

    class WP_GSF_Abandoned_Customers {
    
        const ABANDONED_KEY = 'gsf_wp_abandoned_customer_sessions';
        const ABANDONED_DELAY = 1800; //3600;
        const ABANDONED_SCHEDULE_TIME = 300; //3600;
        const ABANDONED_HOOK = 'gsf_process_abandoned_customers';
        const WEBHOOK_CACHE_KEY = 'gsf_has_active_webhook';
        const WEBHOOK_CACHE_TTL = 12 * HOUR_IN_SECONDS;

        // Limits that keep the tracked-sessions option small (it used to grow without limit)
        const MAX_SESSIONS = 5000; // keep only the newest N sessions
        const SESSION_MAX_AGE = 2 * DAY_IN_SECONDS; // drop sessions not seen for this long
        const WRITE_THROTTLE = 60; // do not rewrite the option for the same session more often than this

        // One-time cleanup of the old autoloaded option on existing stores
        const CLEANUP_FLAG = 'gsf_abandoned_sessions_cleanup_version';
        const CLEANUP_VERSION = '1';

        public function __construct() {
            // Add webhooks
            add_filter( 'woocommerce_webhook_topics', [ $this, 'gsf_wp_webhook_topics' ], 10, 1 );
            add_filter( 'woocommerce_valid_webhook_resources', [ $this, 'gsf_wp_valid_webhook_resources' ], 10, 1 );
            add_filter( 'woocommerce_valid_webhook_events', [ $this, 'gsf_wp_valid_webhook_events' ], 10, 1 );
            add_filter( 'woocommerce_webhook_topic_hooks', [ $this, 'gsf_wp_webhook_topic_hooks' ], 10, 1 );

            // Process Webhooks
            add_action('init', [ $this, 'schedule_gsf_cron' ]);
            add_filter( 'woocommerce_cart_updated', [ $this, 'gsf_wp_woocommerce_cart_updated' ] );
            add_action( self::ABANDONED_HOOK, [ $this, 'process_abandoned_customers' ] );
			add_filter( 'woocommerce_webhook_payload', [ $this, 'gsf_modify_webhook_payload' ], 10, 4 );
			
			// Save customer Data in WC session
			add_filter( 'woocommerce_checkout_update_order_review', [ $this, 'gsf_update_session_for_customer_detail' ], 10, 1 );
			add_filter( 'woocommerce_thankyou', [ $this, 'gsf_update_session_id' ], 20, 1 );

            // For Classic Checkout Script
			add_filter( 'wp_footer', [ $this, 'save_customers_data_script' ], 20 );

			// Invalidate the cached webhook check whenever webhooks change
			add_action( 'woocommerce_new_webhook', [ $this, 'gsf_clear_webhook_cache' ] );
			add_action( 'woocommerce_webhook_updated', [ $this, 'gsf_clear_webhook_cache' ] );
			add_action( 'woocommerce_webhook_deleted', [ $this, 'gsf_clear_webhook_cache' ] );

        }

        // Clear the cached active-webhook flag so the next check re-queries
        public function gsf_clear_webhook_cache() {
            delete_transient( self::WEBHOOK_CACHE_KEY );

            // Re-check immediately: if the last active webhook is gone, drop the cron
            // and the tracked sessions (nothing will process them any more).
            if ( ! $this->gsf_has_active_webhook() ) {
                self::gsf_unschedule_abandoned_cron();
                self::gsf_delete_abandoned_sessions();
            }

        }

        // Delete the tracked-sessions option if it exists.
        // Static so plugin deactivation can call it without booting the class.
        public static function gsf_delete_abandoned_sessions() {
            if ( false !== get_option( self::ABANDONED_KEY, false ) ) {
                delete_option( self::ABANDONED_KEY );
            }
        }

        // Remove stale entries, keep only the newest MAX_SESSIONS, and save the option
        // with autoload off so it is not loaded on every page (alloptions).
        private static function gsf_save_abandoned_sessions( $sessions ) {
            if ( ! is_array( $sessions ) ) {
                $sessions = [];
            }

            $now      = time();
            $sessions = array_filter( $sessions, function ( $last_update ) use ( $now ) {
                return ( $now - (int) $last_update ) < self::SESSION_MAX_AGE;
            } );

            if ( count( $sessions ) > self::MAX_SESSIONS ) {
                arsort( $sessions, SORT_NUMERIC ); // newest first, keys kept
                $sessions = array_slice( $sessions, 0, self::MAX_SESSIONS, true );
            }

            if ( empty( $sessions ) ) {
                self::gsf_delete_abandoned_sessions();
                return;
            }

            // Passing autoload=false also switches an existing autoloaded option off (value changes on each save)
            update_option( self::ABANDONED_KEY, $sessions, false );
        }

        // Runs once per store: trim the option left by older versions and re-save it with autoload off.
        private function gsf_maybe_cleanup_abandoned_sessions() {
            if ( get_option( self::CLEANUP_FLAG ) === self::CLEANUP_VERSION ) {
                return;
            }

            $sessions = get_option( self::ABANDONED_KEY, false );
            if ( false !== $sessions ) {
                // Delete first so the option is re-added with autoload off even if the trimmed value is unchanged
                delete_option( self::ABANDONED_KEY );
                if ( $this->gsf_has_active_webhook() ) {
                    self::gsf_save_abandoned_sessions( $sessions );
                }
            }

            update_option( self::CLEANUP_FLAG, self::CLEANUP_VERSION );
        }

        public function gsf_wp_webhook_topics($topics) {
            $topics['gsf.abandoned_customer'] = 'Abandoned Customer';
            return $topics;
        }
        public function gsf_wp_valid_webhook_resources($resources) {
            $resources[] = 'gsf';
            return $resources;
        }
        public function gsf_wp_valid_webhook_events($events) {
            $events[] = 'abandoned_customer';
            return $events;
        }
        public function gsf_wp_webhook_topic_hooks($topic_hooks) {
            $topic_hooks['gsf.abandoned_customer'] = array('gsf_wp_abandoned_customer_hook');
            return $topic_hooks;
        }




        public function gsf_custom_cron_intervals($schedules){
            $schedules['five_minutes'] = [
                'interval' => self::ABANDONED_SCHEDULE_TIME,
                'display'  => 'Every 5 Minutes',
            ];
            return $schedules;
        }

        // Check whether an active webhook exists for the abandoned customer topic.
        // Result is cached in a 12h transient and invalidated on webhook changes.
        private function gsf_has_active_webhook() {
            $cached = get_transient( self::WEBHOOK_CACHE_KEY );
            if ( $cached !== false ) {
                return $cached === 'yes';
            }

            $has_webhook = false;

            if ( class_exists( 'WC_Data_Store' ) ) {
                $data_store  = WC_Data_Store::load( 'webhook' );
                $webhook_ids = $data_store->get_webhooks_ids( 'active' );

                foreach ( $webhook_ids as $webhook_id ) {
                    $webhook = wc_get_webhook( $webhook_id );
                    if ( $webhook && $webhook->get_topic() === 'gsf.abandoned_customer' ) {
                        $has_webhook = true;
                        break;
                    }
                }
            }

            set_transient( self::WEBHOOK_CACHE_KEY, $has_webhook ? 'yes' : 'no', self::WEBHOOK_CACHE_TTL );

            return $has_webhook;
        }
        // Cancel the recurring action (and any pending occurrence) if one exists.
        // Recurring actions re-queue themselves, so a leftover chain has to be
        // unscheduled explicitly - returning early from the callback is not enough.
        public static function gsf_unschedule_abandoned_cron() {
            if ( ! function_exists( 'as_unschedule_all_actions' ) ) return;

            if ( function_exists( 'as_has_scheduled_action' ) ) {
                if ( ! as_has_scheduled_action( self::ABANDONED_HOOK ) ) return;
            } elseif ( ! as_next_scheduled_action( self::ABANDONED_HOOK ) ) {
                return;
            }

            as_unschedule_all_actions( self::ABANDONED_HOOK );
        }

        public function schedule_gsf_cron() {
            $this->gsf_maybe_cleanup_abandoned_sessions();

            if ( ! function_exists( 'as_schedule_recurring_action' ) ) return;

            if ( ! $this->gsf_has_active_webhook() ) {
                self::gsf_unschedule_abandoned_cron();
                self::gsf_delete_abandoned_sessions();
                return;
            }

            if ( ! as_next_scheduled_action( self::ABANDONED_HOOK ) ) {
                as_schedule_recurring_action( time(),  self::ABANDONED_SCHEDULE_TIME, self::ABANDONED_HOOK );
            }
        }
        public function gsf_wp_woocommerce_cart_updated() {
            if (is_admin()) return;

            $session = WC()->session;
            if (!$session) return;
            if (!$session->cart) return;

            $session_id = $session->get_customer_id();
            if ( empty( $session_id ) ) {
                $cookie     = $session->get_session_cookie();
                $session_id = is_array( $cookie ) && isset( $cookie[0] ) ? $cookie[0] : '';
            }
            if ( empty( $session_id ) ) return;

            // Kept for every cart so the order can be linked back to the session
            $session->set( 'gsf_session_id', $session_id );

            // Only track sessions when an abandoned-customer webhook will process them
            if ( ! $this->gsf_has_active_webhook() ) return;

            $now                = time();
            $abandoned_sessions = get_option( self::ABANDONED_KEY, [] );
            if ( ! is_array( $abandoned_sessions ) ) {
                $abandoned_sessions = [];
            }

            // This event fires on many requests; skip the write if this session was saved moments ago
            if ( isset( $abandoned_sessions[ $session_id ] ) && ( $now - (int) $abandoned_sessions[ $session_id ] ) < self::WRITE_THROTTLE ) {
                return;
            }

            $abandoned_sessions[ $session_id ] = $now;
            self::gsf_save_abandoned_sessions( $abandoned_sessions );
        }

        public function process_abandoned_customers(){
            // No active webhook: stop the recurring chain instead of idling every 5 minutes.
            if ( ! $this->gsf_has_active_webhook() ) {
                self::gsf_unschedule_abandoned_cron();
                self::gsf_delete_abandoned_sessions();
                return;
            }

            $abandoned_sessions = get_option(self::ABANDONED_KEY, []);
            if (empty($abandoned_sessions) || ! is_array($abandoned_sessions)) return;

            $ready_sessions = [];

            // Filter sessions that are past threshold
            foreach ($abandoned_sessions as $session_id => $last_update) {
                if (time() - $last_update >= self::ABANDONED_DELAY) {
                    $ready_sessions[] = $session_id;
                }
            }

            if (empty($ready_sessions)) return;

            if ( ! class_exists( 'WC_Session_Handler' ) ) return;

            // Read sessions through WooCommerce's session API (uses the object cache) instead of querying the sessions table directly
            $session_handler = new WC_Session_Handler();

            foreach ($ready_sessions as $session_id) {
                $session_data = $session_handler->get_session( (string) $session_id, false );

                // Session no longer exists (expired/cleared): stop tracking it
                if ( empty( $session_data ) || ! is_array( $session_data ) ) {
                    unset($abandoned_sessions[$session_id]);
                    continue;
                }

                // Nothing to report (empty cart / no customer): stop tracking it.
                // If the visitor comes back and updates the cart, it is tracked again.
                if ( empty( $session_data['cart'] ) || empty( $session_data['customer'] ) ) {
                    unset($abandoned_sessions[$session_id]);
                    continue;
                }

                // Fingerprint of the cart contents for this session
                $session_cart_hash = md5( maybe_serialize( $session_data['cart'] ) );

                // Fire webhook
                do_action('gsf_wp_abandoned_customer_hook', [
                    'gsf_session_id' => (string) $session_id,
                    'session_hash'   => $session_cart_hash,
                    'customer'       => maybe_unserialize($session_data['customer']),
                    'cart'           => maybe_unserialize($session_data['cart']),
                ]);

                // Remove processed session from option
                unset($abandoned_sessions[$session_id]);
            }

            // Save back updated option (also drops old entries and keeps autoload off)
            self::gsf_save_abandoned_sessions( $abandoned_sessions );
        }
		
		public function gsf_modify_webhook_payload($payload, $resource, $resource_id, $webhook_id) {
			if ($resource === 'gsf') {
				// You can modify payload here if needed
				return $resource_id; // your custom payload
			}
			return $payload;
		}
		
		public function gsf_update_session_for_customer_detail($posted_data){
			if ( ! WC()->session ) return;

			$data = [];
			parse_str( $posted_data, $data );
			if ( empty( $data ) ) return;

			// Update WC_Customer object
			$customer = WC()->customer;
			if ( ! $customer ) return;

			// --- Billing fields ---
			$customer->set_billing_first_name( $data['billing_first_name'] ?? $customer->get_billing_first_name() );
			$customer->set_billing_last_name( $data['billing_last_name'] ?? $customer->get_billing_last_name() );

			// Only set the billing email when it is a valid address. 
			$billing_email = isset( $data['billing_email'] ) ? sanitize_email( $data['billing_email'] ) : '';
			if ( $billing_email && is_email( $billing_email ) ) {
				$customer->set_billing_email( $billing_email );
			}

			$customer->set_billing_phone( $data['billing_phone'] ?? $customer->get_billing_phone() );

			// --- Determine shipping fields based on admin option ---
			$ship_option = get_option( 'woocommerce_ship_to_destination', 'shipping' );

			if ( $ship_option === 'force' ) {
				// Force shipping = billing
				$customer->set_shipping_first_name( $customer->get_billing_first_name() );
				$customer->set_shipping_last_name( $customer->get_billing_last_name() );
				$customer->set_shipping_phone( $customer->get_billing_phone() );

			} elseif ( $ship_option === 'billing' ) {
				// Default to billing address if shipping not provided
				$customer->set_shipping_first_name( $data['shipping_first_name'] ?? $customer->get_billing_first_name() );
				$customer->set_shipping_last_name( $data['shipping_last_name'] ?? $customer->get_billing_last_name() );
				$customer->set_shipping_phone( $data['shipping_phone'] ?? $customer->get_billing_phone() );

			} else {
				// 'shipping' = Default to shipping address
				$customer->set_shipping_first_name( $data['shipping_first_name'] ?? $customer->get_shipping_first_name() );
				$customer->set_shipping_last_name( $data['shipping_last_name'] ?? $customer->get_shipping_last_name() );
				$customer->set_shipping_phone( $data['shipping_phone'] ?? $customer->get_shipping_phone() );
			}
			
			$ship_to_diff = isset($data['ship_to_different_address']) && $data['ship_to_different_address'] == '1';
            WC()->session->set('ship_to_different_address', $ship_to_diff ? '1' : '0');
		}

        public function gsf_update_session_id($order_id){
            if ( ! $order_id )
            return;

            $session = WC()->session;
            if ( $session ) {
                $session_id = WC()->session->get( 'gsf_session_id' );
                // Use the order API so the meta is saved in the active order storage (HPOS or posts)
                $order = wc_get_order( $order_id );
                if ( $order ) {
                    $order->update_meta_data( '_gsf_session_id', $session_id );
                    $order->save();
                }
            }
        }

        // Detect if classic checkout shortcode is used
        public function is_classic_checkout() {
            global $post;

            if (!is_a($post, 'WP_Post')) {
                return false;
            }

            return has_shortcode($post->post_content, 'woocommerce_checkout');
        }

        // Script for Classic Checkout
        public function save_customers_data_script(){
            if (!$this->is_classic_checkout()) return;

            if ( ! WC()->session ) return;
            $ship_to_diff = WC()->session->get('ship_to_different_address');

            ?>
            <script>
            jQuery(function($){
                // Trigger checkout refresh
                $('#billing_first_name,#billing_last_name,#billing_email,#billing_phone,#shipping_first_name,#shipping_last_name,#shipping_phone,#ship-to-different-address-checkbox')
                .on('change', function(){
                    $(document.body).trigger('update_checkout');
                });

                <?php if ($ship_to_diff === '1') : ?>
                    $('#ship-to-different-address-checkbox').prop('checked', true).trigger('change');
                <?php endif; ?>

            });
            </script>
            <?php
        }

    

    }
    new WP_GSF_Abandoned_Customers();
}
