<?php 
if ( ! defined( 'ABSPATH' ) ) exit; // Exit if accessed directly

function getShopDataGSF($option_key){
      $shop_details = [];    
      if(!empty($option_key)){
          $shop_details[$option_key] = get_option($option_key);
      } else {
          $shop_details = wp_load_alloptions();
      } 
    return $shop_details;
}

function getUserDataGSF(){
    $current_users = []; 
    if (isUserLoggedInGSF()) { 
      $current_user_data = wp_get_current_user();
    } else {
      $users = get_users( array(
        'role'    => 'administrator',
        'orderby' => 'registered',
        'order'   => 'ASC',
        'number'  => 1,
        'fields'  => array( 'ID', 'user_email', 'display_name' ),
      ) );
        if(count($users) > 0){
          $current_user_data = isset($users[0]) ? $users[0] : [];
        }

        if(empty($current_user_data)){
          $all_users = get_users( array(
            'orderby' => 'ID',
            'order'   => 'ASC',
            'number'  => 1,
            'fields'  => array( 'ID', 'user_email', 'display_name' ),
          ) );
          $current_user_data = isset($all_users[0]) ? $all_users[0] : [];
        }
    }

    $dismissed = [];
    if(isset($current_user_data->ID)){
      $dismissed = get_user_meta( $current_user_data->ID, '_gsf_dismissed_notices', true );
    }
     
    $current_users['id']           = isset($current_user_data->ID)?$current_user_data->ID : 1;
    $current_users['user_email']   = isset($current_user_data->user_email)?$current_user_data->user_email : "";
    $current_users['display_name'] = isset($current_user_data->display_name)?$current_user_data->display_name : ""; 
    $current_users['dismissed_notification'] = $dismissed;
    return $current_users; 
}

function getRemoteDataContentHtmlGSF(){
    $client      = new WP_GSF_HttpClient();
    $resultsData = $client->callAPI("get-description-html");
    return $resultsData;
}

function getPluginVersionGSF() {
  if ( ! function_exists( 'get_plugins' ) ) {
     require_once ABSPATH . 'wp-admin/includes/plugin.php';
  }
  $plugin_data = get_plugins();
  if(is_array($plugin_data) && isset($plugin_data['shopping-feed-for-google/shopping-feed-for-google.php']['Version'])){
    $current_plugin_version = $plugin_data['shopping-feed-for-google/shopping-feed-for-google.php']['Version'];
  } else {
    $current_plugin_version = WP_GSF_PLUGIN_VERSION;
  }
  return $current_plugin_version;
}

function getWpShopSecretKeyGSF(){

  $shop_secret = get_option('wp_gsf_shop_secret', null);
  
  if ($shop_secret !==  null) { 
    $shop_secret = unserialize($shop_secret); 
  }

  return $shop_secret;
}

function setErrorMessageGSF($error_message = ""){
    if(!is_admin()){ return; }
    if(empty($error_message)){
        $error_message = WP_NOTIFICATION_ERROR_MSG;
    }
    // Set error transient if not 
    $display_errors = get_transient('show_gsf_errors');
    if(empty($display_errors)){
      set_transient('show_gsf_errors',$error_message,60);
      do_action('show_gsf_admin_notices');
    }
}

function registerStoreGSF(){
  global $wpdb;
  
    $store_country_code = "";
    $store_province_code = "";

    // The country code /province_code
    $store_raw_country = get_option( 'woocommerce_default_country' );

    if(isset($store_raw_country))
    {
        // Split the country code/province_code
        $split_country = explode( ":", $store_raw_country );

        // Country code and province_code separated:
        $store_country_code   = isset($split_country[0])?$split_country[0]:'';
        $store_province_code  = isset($split_country[1])?$split_country[1]:'';
    }
    $user_detail = getUserDataGSF();

    $shopData = array(
        'user_id'         => $user_detail['id'],
        'shop_url'        => WP_BASE_URL,
        'shop_email'      => $user_detail['user_email'],
        'shop_owner'      => $user_detail['display_name'],
        'shop_name'       => get_bloginfo('name'),
        'currency'        => get_woocommerce_currency(),
        'country_code'    => $store_country_code,
        'province_code'   => $store_province_code,
        'city'            => get_option( 'woocommerce_store_city' ),
        'address1'        => get_option( 'woocommerce_store_address' ),
        'gmt_offset_timezone' => get_option('gmt_offset'),
        'string_timezone' => get_option('timezone_string'),
        'zip_code' => get_option('woocommerce_store_postcode')
    );
    
    $client = new WP_GSF_HttpClient();
    $resultsData = $client->callAPI("register-store",$shopData);
    
    if($resultsData){
        update_option('wp_gsf_shop_secret', serialize($resultsData->shop_secret));
        update_option('woocommerce_api_enabled', 'yes');
    }
}

// AJAX handler for "gsf_wp_action" - admin only, nonce protected
function ajaxRegisterStoreGSF(){
    check_ajax_referer( 'wp_create_nonce' );

    if ( ! current_user_can( 'manage_options' ) ) {
        wp_send_json_error( array( 'message' => 'Unauthorized' ), 403 );
    }

    registerStoreGSF();
    wp_send_json_success();
}

function isDependencyAvailableGSF(){
    $active_plugins = apply_filters( 'active_plugins', get_option( 'active_plugins' ) );

    if (is_array($active_plugins) && in_array( 'woocommerce/woocommerce.php', $active_plugins ) ) {
      return true;
    } else {
      deactivate_plugins( plugin_basename( __FILE__ ) );
      $link = admin_url( 'plugin-install.php?s=woocommerce&tab=search&type=term' );
      wp_die(
        esc_html( WP_GSF_PLUGIN_NAME ) . ' ' . esc_html__( 'can not activate because WooCommerce is not installed or active. Please activate WooCommerce if already installed or', 'shopping-feed-for-google' )
        . ' <a href="' . esc_url( $link ) . '">' . esc_html__( 'Install WooCommerce!', 'shopping-feed-for-google' ) . '</a>'
      );
      return false;
    }

}

function isUserLoggedInGSF() {
    
    if ( ! function_exists( 'wp_get_current_user' ) ) {
         include_once(ABSPATH . 'wp-includes/pluggable.php');
    }
    
    $user = wp_get_current_user();
    if($user->exists()){
        return true;
    } else {
        return false;
    }

}

function addGoogleVerificationTokenGSF() {
  $google_token_string = stripslashes(get_option('wp_gsf_google_token_string', ''));//Updated - php8.1 deprecation
  if ( !empty($google_token_string) ) {
    echo wp_kses( $google_token_string, array(
      'meta' => array(
        'name'    => array(),
        'content' => array(),
      ),
    ) );
  }
}

function addAdminMenuGSF() {
    $filename_icon = sanitize_file_name('WC-GSF-icon.svg'); 
    $page_title = WP_GSF_PLUGIN_NAME;
    $menu_title = WP_GSF_PLUGIN_MENU_NAME;
    $capability = 'manage_options';
    $menu_slug = 'shopping-feed-for-google';
    $function = 'menuCallbackGSF';
    $position  = 55.8;
    $icon_url  = plugin_dir_path( __DIR__ ) . 'assets/img/'.$filename_icon;
    $gsf_wc_icon_data = 'data:image/svg+xml;base64,'. base64_encode( file_get_contents( $icon_url ) );
    add_menu_page(  $page_title,  $menu_title,  $capability,  $menu_slug,  $function  ,$gsf_wc_icon_data ,$position );

    // Add Submenu
    add_submenu_page(
        $menu_slug,
        'Dashboard',
        'Dashboard',
        $capability,
        $menu_slug,
        $function
    );
    add_submenu_page(
        $menu_slug,
        'Manage Products',
        'Manage Products',
        $capability,
        $menu_slug.'#/manage-products',
        $function
    );
    add_submenu_page(
        $menu_slug,
        'Settings',
        'Settings',
        $capability,
        $menu_slug.'#/settings/sync-settings-from-woocommerce',
        $function
    );
    add_submenu_page(
        $menu_slug,
        'Integrations',
        'Integrations',
        $capability,
        $menu_slug.'#/integrations',
        $function
    );
    add_submenu_page(
        $menu_slug,
        'Tracking Tags',
        'Tracking Tags',
        $capability,
        $menu_slug.'#/google-tracking-tags',
        $function
    );
    add_submenu_page(
        $menu_slug,
        'Campaigns',
        'Campaigns',
        $capability,
        $menu_slug.'#/google-performance-max-campaigns',
        $function
    );
    add_submenu_page(
        $menu_slug,
        'Promotions Feed',
        'Promotions Feed',
        $capability,
        $menu_slug.'#/promotions',
        $function
    );
    add_submenu_page(
        $menu_slug,
        'CML',
        'CML',
        $capability,
        $menu_slug.'#/customer-match-list',
        $function
    );
}

function menuCallbackGSF() {
    echo '<div id="gsf-wp-root"></div>';
}

function activatePluginGSF() {
    WP_GSF_Activator::activate();
}

function deactivatePluginGSF() {
    WP_GSF_Activator::deactivate();
}

function pluginActivationRedirectGSF( $plugin ) {
      wp_safe_redirect( admin_url( 'admin.php?page=shopping-feed-for-google' ) );
      exit;
}

function pluginDeactivateGSF(){
  global $wpdb;
    // Stop the abandoned-customer recurring action so it does not keep
    // re-queueing itself in Action Scheduler after the plugin is disabled.
    if ( class_exists( 'WP_GSF_Abandoned_Customers' ) ) {
        WP_GSF_Abandoned_Customers::gsf_unschedule_abandoned_cron();
        WP_GSF_Abandoned_Customers::gsf_delete_abandoned_sessions();
    }
    delete_transient( 'gsf_has_active_webhook' );

    // Drop the cached category-webhook flag so a re-activation re-queries
    // instead of trusting a stale 12h transient.
    if ( class_exists( 'WP_GSF_Category_Webhooks' ) ) {
        WP_GSF_Category_Webhooks::gsf_clear_category_webhook_cache();
    } else {
        delete_transient( 'gsf_has_active_category_webhook' );
    }

    $feedback_data = get_transient('gsf_deactivation_feedback') ?? '';
    $shopData = array(
     'is_activated' => 0,
     'feedback_data' => $feedback_data
    );
    $client = new WP_GSF_HttpClient();
    $client->callAPI("update-plugin-status",$shopData); 
}

function isCheckWoocommerceAvailableGSF(){
    $active_plugins = apply_filters( 'active_plugins', get_option( 'active_plugins' ) );
    if (is_array($active_plugins) && in_array( 'woocommerce/woocommerce.php', $active_plugins ) ) {
      return true;
    } else {
      return false;
    }
}

function getWcProductCountsGSF(){
    $count_products = wp_count_posts( 'product' );
    return isset($count_products->publish)?$count_products->publish : 0;
}

function upgradePluginVersionGSF( $upgrader_object, $options ) {
  if ( $options['action'] == 'update' && $options['type'] === 'plugin' && isset($options['plugins']) && is_array($options['plugins']))  {
    if(in_array("shopping-feed-for-google/shopping-feed-for-google.php",$options['plugins'])){
        $client = new WP_GSF_HttpClient();
        $client->callAPI("upgrade-plugin-version");
    }
  }
}

function isCheckDefaultPermalinkGSF(){
  $structure = get_option( 'permalink_structure' );
  if(!isset($structure) || trim($structure) === ''){
        return true;
    } else {
        return false;
    }
}


/*  Added google conversion script */

function getWpGoogleConversionTrackingScriptGSF(){
    return get_option('wp_gsf_google_conversion_tracking_script', null);
}

function isWpGoogleConversionTrackingEnableGSF(){
    $get_wp_gsf_gct_script = getWpGoogleConversionTrackingScriptGSF();
    
    if($get_wp_gsf_gct_script === 'NULL' || $get_wp_gsf_gct_script === 'null' || $get_wp_gsf_gct_script == '' || empty($get_wp_gsf_gct_script)){
        return false;
    } 
    return (filter_var($get_wp_gsf_gct_script, FILTER_VALIDATE_URL))? true: false;
}

if ( ! function_exists( 'callJSFuncGSF' ) ) {
    function callJSFuncGSF($gsfProductData, $funName){
        
      // Encode data as a JSON string, then encode that string again so it is a safe JS string literal.
      $gsfProductData = wp_json_encode( wp_json_encode( $gsfProductData ), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT );
      // Function name must be a valid JS identifier.
      $funName = preg_replace( '/[^A-Za-z0-9_]/', '', $funName );
        
        // Global variable name the tracking script reads for this event
        if ($funName == 'addToCartGSF') {
            $varName = 'product_add_cart_data';
        } else if ($funName == 'proceedToSearchGSF') {
            $varName = 'product_search_data';
        } else {
            $varName = 'product_data';
        }

        // Script without a file, printed in the footer, that carries the event data and calls the tracking function
        if ( ! wp_script_is( 'gsfwc-events', 'registered' ) ) {
            wp_register_script( 'gsfwc-events', false, array(), WP_GSF_PLUGIN_VERSION, true );
        }
        wp_enqueue_script( 'gsfwc-events' );
        wp_add_inline_script( 'gsfwc-events', 'var ' . $varName . ' = ' . $gsfProductData . '; document.addEventListener(\'DOMContentLoaded\', function() { ' . $funName . '(' . $varName . ') }, false);' );
    }
}

function arrayToStrCommaGSF($arr){
    return implode(', ', $arr);
}


/* Added code for Google Conversion Tracking */

if ( ! function_exists( 'proceedToPurchaseGSF' ) ) {
  function proceedToPurchaseGSF($order){
    if ( empty( $order ) ) {
        return;
    }
    // Convert order ID to WC_Order object if needed
    if ( is_numeric( $order ) ) {
      $order = wc_get_order( $order );
    }

    // Validate order object
    if ( ! $order instanceof WC_Order ) {
      return;
    }
    $order_id = $order->get_id();
          
    // Allow code execution only once     
    if ( ! $order->get_meta( 'thankyou_action_done', true ) ) {
        $order->update_meta_data( 'thankyou_action_done', 1 );
        $order->save();
        
        $total_discount_price = 0;

        $gsfProductOrderData = array();  
        // Loop through order items
        $count = 0;
        foreach ( $order->get_items() as $item_id => $item ) {
          // Added discount amount in purchase event
          $discount =   $item->get_meta('_simprosys_automated_discount', true);
          $discount = floatval(str_replace(get_woocommerce_currency_symbol(), '', $discount));
          $total_discount_price += $discount;

          // Get the product object
          $product  = $item->get_product();
          $quantity = $item->get_quantity(); 
          // global $product; 
          //$variation_id = isset($product->get_children()[0]) ? $product->get_children()[0] : 0;
          //$gsfProductOrderData[$count]['variant_id']= $variation_id;
          //$gsfProductOrderData[$count]['product_id']= $product->get_id();
          
          if($product->get_parent_id()==0){
            $gsfProductOrderData[$count]['product_id']	= $item->get_product_id();
            $gsfProductOrderData[$count]['variant_id']	= 0;
          }else{
            $gsfProductOrderData[$count]['product_id']	= $item->get_product_id();
            $gsfProductOrderData[$count]['variant_id']	= $product->get_id();
          }
          
          $gsfProductOrderData[$count]['name']        = filterStringsWithHtmlentitiesGSF($product->get_title());
          $gsfProductOrderData[$count]['price']       = $product->get_price();//$product->get_regular_price();
          $gsfProductOrderData[$count]['quantity']    = $quantity ?? 1;
          $gsfProductOrderData[$count]['currency']    = get_woocommerce_currency();
          $gsfProductOrderData[$count]['sku']         = $product->get_sku();
          $gsfProductOrderData[$count]['brand']       = gsf_get_product_brand($item->get_product_id());
          $gsfProductOrderData[$count]['variant']     = arrayToStrCommaGSF($product->get_children());
          $gsfProductOrderData[$count]['variant_title']= !empty($product->get_attributes()) ? gsf_get_variant_title($product->get_attributes()) : '';
          $gsfProductOrderData[$count]['category']    = gsf_get_first_category(wp_strip_all_tags( wc_get_product_category_list( $gsfProductOrderData[$count]['product_id'] ) ));
          // $gsfProductOrderData[$count]['total_price']	= $product->get_price(); // Remove total price from here because we do not need total price for each product 
          $gsfProductOrderData[$count]['index']	= $count;
          $count++;
        }
        $total_price    = $order->get_total()? $order->get_total() : 0;
        $subtotal_price = $order->get_subtotal()? $order->get_subtotal() : 0;
        $total_tax      = $order->get_total_tax()? $order->get_total_tax() : 0;
        $total_shipping = $order->get_shipping_total()?$order->get_shipping_total(): 0;
        
        $gsfProductOrderData['order_id']           = $order->get_id(); // Get ID from $order object
        $gsfProductOrderData['subtotal_price']     = $subtotal_price;
        $gsfProductOrderData['total_price']        = $total_price;
        $gsfProductOrderData['total_tax']          = $total_tax;
        $gsfProductOrderData['total_shipping']     = $total_shipping;
        $gsfProductOrderData['discount']           = $total_discount_price + $order->get_discount_total();
        $gsfProductOrderData['currency']           = get_woocommerce_currency();
        $gsfProductOrderData['order_created_date'] = ($order->get_date_created() != '') ?  $order->get_date_created() : ''; 

        // enhanced conversion tracking 
        // Get the Customer billing email
        $gsfProductOrderData['billing_email']  = ($order->get_billing_email() != '')?$order->get_billing_email():'';

        // Get the Customer billing phone
        $gsfProductOrderData['billing_phone']  = ($order->get_billing_phone() != '')?$order->get_billing_phone():'';

        // Customer billing information details
        $gsfProductOrderData['billing_first_name'] = ($order->get_billing_first_name() != '')?$order->get_billing_first_name():'';
        $gsfProductOrderData['billing_last_name']  = ($order->get_billing_last_name() != '')?$order->get_billing_last_name():'';
        $gsfProductOrderData['billing_company']    = ($order->get_billing_company() != '')?$order->get_billing_company():'';
        $gsfProductOrderData['billing_address_1']  = ($order->get_billing_address_1() != '')?$order->get_billing_address_1():'';
        $gsfProductOrderData['billing_address_2']  = ($order->get_billing_address_2() != '')?$order->get_billing_address_2():'';
        $gsfProductOrderData['billing_city']       = ($order->get_billing_city() != '')?$order->get_billing_city():'';
        $gsfProductOrderData['billing_state']      = ($order->get_billing_state() != '')?$order->get_billing_state():'';
        $gsfProductOrderData['billing_postcode']   = ($order->get_billing_postcode() != '')?$order->get_billing_postcode():'';
        $gsfProductOrderData['billing_country']    = ($order->get_billing_country() != '')?$order->get_billing_country():'';
        $gsfProductOrderData['order_key']          = ($order->get_order_key() != '')?$order->get_order_key():'';
        //enhanced conversion tracking

        // New/returning customer flag (saved at checkout, fallback calculate here) - added by DK@20-11-2026
        $gsf_new_customer = $order->get_meta( '_wp_gsf_new_customer', true );
        if ( $gsf_new_customer === '' ) {
          $gsf_new_customer = gsf_is_new_customer( $order );
          if ( $gsf_new_customer !== '' ) {
            $order->update_meta_data( '_wp_gsf_new_customer', $gsf_new_customer );
            $order->save();
          }
        }
        $gsfProductOrderData['new_customer'] = ( $gsf_new_customer === '' ) ? '' : (int) $gsf_new_customer;

        callJSFuncGSF($gsfProductOrderData, "proceedToPurchaseGSF");
    }
  }
}

if ( ! function_exists( 'proceedToCheckoutGSF' ) ) {
  function proceedToCheckoutGSF(){

    if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
      return; // WC not available or cart not initialized
    }

    $gsfwc_cart     = WC()->cart;
    $subtotal_price = $gsfwc_cart->subtotal ? $gsfwc_cart->subtotal : 0;
    $total_price    = $gsfwc_cart->total ? $gsfwc_cart->total : 0;
    $items          = $gsfwc_cart->get_cart();
    $count          = 0;
    $gsfProductCheckoutData    = array();

    foreach($items as $values) { 
      $_product =  wc_get_product( $values['data']->get_id()); 
      $price    = get_post_meta($values['data']->get_id() , '_price', true);
      $sku      = get_post_meta($values['data']->get_id() , '_sku', true);

      $gsfProductCheckoutData[$count]['variant_id']= $values['variation_id'];
      $gsfProductCheckoutData[$count]['product_id']= $values['product_id'];
      $gsfProductCheckoutData[$count]['name']= filterStringsWithHtmlentitiesGSF($_product->get_title());
      $gsfProductCheckoutData[$count]['price']= $price;
      $gsfProductCheckoutData[$count]['quantity']= $values['quantity'];
      $gsfProductCheckoutData[$count]['currency']= get_woocommerce_currency();
      $gsfProductCheckoutData[$count]['sku']= $sku;
      $gsfProductCheckoutData[$count]['brand']= gsf_get_product_brand($values['data']->get_id());
      $gsfProductCheckoutData[$count]['variant']= arrayToStrCommaGSF($_product->get_children());
      $gsfProductCheckoutData[$count]['variant_title']= !empty($values['variation']) ? gsf_get_variant_title($values['variation']) : '';
      $gsfProductCheckoutData[$count]['category']= gsf_get_first_category(wp_strip_all_tags(wc_get_product_category_list($values['product_id']) ));
      
      $gsfProductCheckoutData[$count]['index']= $count;
      $count++;
    } 
    $gsfProductCheckoutData['subtotal_price']  = $subtotal_price; 
    $gsfProductCheckoutData['total_price'] = $total_price;
    $gsfProductCheckoutData['currency']        = get_woocommerce_currency();
    callJSFuncGSF($gsfProductCheckoutData, "proceedToCheckoutGSF");
  }
}

if ( ! function_exists( 'productViewItemCategoryPageGSF' ) ) {
  function productViewItemCategoryPageGSF(){
      
      global $product, $wp_query;

        // Use global query for Shop & Category page
      if(isset( $wp_query->query_vars['wc_query'] ) && $wp_query->query_vars['wc_query'] === 'product_query' ){
        $products = $wp_query;
      }else{
        $cate = get_queried_object();
        $cateID = isset($cate->term_id)? $cate->term_id : "";

        if($cateID != ""){
          $args = array(
            'post_type'             => 'product',
            'post_status'           => 'publish',
            'ignore_sticky_posts'   => 1,
            'posts_per_page'        => '4',
            'orderby' => array( 'title' => 'ASC'), 
            'tax_query'             => array(
              array(
                  'taxonomy'      => 'product_cat',
                  'field' => 'term_id',
                  'terms'         => $cateID,
                  'operator'      => 'IN'
              ),
              array(
                  'taxonomy'      => 'product_visibility',
                  'field'         => 'slug',
                  'terms'         => 'exclude-from-catalog',
                  'operator'      => 'NOT IN'
              )
            )
          );
        } else  {
          $args = array(
              'post_type'             => 'product',
              'post_status'           => 'publish',
              'ignore_sticky_posts'   => 1,
              'posts_per_page'        => '4',
              'orderby' => array( 'title' => 'ASC')
          );
        }

        $products = new WP_Query($args);
      }
      $gsfProductCategoryData = array();
      $count = 0;
      $total_price = 0;

      while ( $products->have_posts() ) : $products->the_post();
        if ( $count >= 5 ) {
            continue; // Let the loop finish to not break $wp_query
        }
        global $product; 
        if ( ! $product instanceof WC_Product ) {
          continue;
        }
        $variant_title = '';
        $children = $product->get_children();
        $variation_id = isset($children[0]) ? $children[0] : 0;
        $gsfProductCategoryData[$count]['variant_id']= $variation_id;
        $gsfProductCategoryData[$count]['product_id']= $product->get_id();
        $gsfProductCategoryData[$count]['name']= filterStringsWithHtmlentitiesGSF($product->get_name());
        $gsfProductCategoryData[$count]['currency']= get_woocommerce_currency();

        if($variation_id != 0){
          $price = get_post_meta($variation_id  , '_price', true);
          $sku = get_post_meta($variation_id  , '_sku', true);
          $gsfProductCategoryData[$count]['price']= $price;
          $gsfProductCategoryData[$count]['sku']= $sku;
          $gsfProductCategoryData[$count]['total_price']= $price;
        }else{
          $gsfProductCategoryData[$count]['price']= $product->get_price();
          $gsfProductCategoryData[$count]['sku']= $product->get_sku();
          $gsfProductCategoryData[$count]['total_price']= $product->get_price();
        }
              
        $gsfProductCategoryData[$count]['brand']= gsf_get_product_brand($product->get_id());
        $gsfProductCategoryData[$count]['variant']= arrayToStrCommaGSF($product->get_children());
        $gsfProductCategoryData[$count]['category']= gsf_get_first_category(wp_strip_all_tags( wc_get_product_category_list( $product->get_id() ) ));
        
        $gsfProductCategoryData[$count]['type']=$product->get_type();
        if($product->is_type('variable')){
          foreach($product->get_available_variations() as $product_variation){
            $variation_temp=[];
            $variation_temp['variant_id']=$product_variation['variation_id'];
            $variation_temp['variant_sku']=$product_variation['sku'];
            $variation_temp['variant_price']=$product_variation['display_price'];
            $variation_temp['variant_is_visible']=$product_variation['variation_is_visible'];
            $variation_temp['variant_is_active']=$product_variation['variation_is_active'];
            $gsfProductCategoryData[$count]['children'][]=$variation_temp;
          }   
          if ( ! empty( $available_variations ) ) {
            $first_variation = $available_variations[0];
            $variant_title = !empty($first_variation['attributes']) ? gsf_get_variant_title($first_variation['attributes']) : '';
          }
        }
        $gsfProductCategoryData[$count]['variant_title']= $variant_title;
        
        $gsfProductCategoryData[$count]['index']=$count;
        $gsfProductCategoryData[$count]['quantity']=1;
        $count++;
      endwhile;

      wp_reset_postdata();

      $total_price = array_sum(array_map('floatval', array_column($gsfProductCategoryData,'total_price')));
      $gsfProductCategoryData['total_price'] = $total_price;
      
      $list_id = $list_name = '';
      if ( is_product_category() ) {
        $page_object = get_queried_object();
        $list_id = $page_object->term_id;
        $list_name = $page_object->name;
      }else if ( is_shop() ) {
        $shop_page_id = wc_get_page_id( 'shop' );
        $list_id = $shop_page_id;
        $list_name = get_the_title($shop_page_id);
      }

      $gsfProductCategoryData['list_id'] = $list_id;
      $gsfProductCategoryData['list_name'] = $list_name;

      callJSFuncGSF($gsfProductCategoryData, "productViewItemCategoryPageGSF");
  }
}

if ( ! function_exists( 'productViewItemCartPageGSF' ) ) {

  function productViewItemCartPageGSF(){
      
      if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
          return; // WC not available or cart not initialized
      }
      $gsfProductCartData    = array();
      $gsfwc_cart     = WC()->cart;
      $subtotal_price = $gsfwc_cart->subtotal ? $gsfwc_cart->subtotal : 0;
      $total_price    = $gsfwc_cart->total ? $gsfwc_cart->total : 0;
      $items          = $gsfwc_cart->get_cart();
      $count          = 0;

      foreach($items as $values) { 
          $_product =  wc_get_product( $values['data']->get_id()); 
          $price = get_post_meta($values['data']->get_id() , '_price', true);
          $sku = get_post_meta($values['data']->get_id() , '_sku', true);

          $gsfProductCartData[$count]['variant_id']= $values['variation_id'];
          $gsfProductCartData[$count]['product_id']= $values['product_id'];
          $gsfProductCartData[$count]['name']= filterStringsWithHtmlentitiesGSF($_product->get_title());
          $gsfProductCartData[$count]['price']= $price;
          $gsfProductCartData[$count]['quantity']   = $values['quantity'];
          $gsfProductCartData[$count]['currency']= get_woocommerce_currency();
          $gsfProductCartData[$count]['sku']= $sku;
          $gsfProductCartData[$count]['brand']= gsf_get_product_brand($values['data']->get_id());
          $gsfProductCartData[$count]['variant']= arrayToStrCommaGSF($_product->get_children());
          $gsfProductCartData[$count]['variant_title']= !empty($values['variation']) ? gsf_get_variant_title($values['variation']) : '';
          $gsfProductCartData[$count]['category']= gsf_get_first_category(wp_strip_all_tags( wc_get_product_category_list( $values['product_id'] ) ));
          
          $gsfProductCartData[$count]['index']= $count;
          $count++;
      } 
      $gsfProductCartData['subtotal_price'] = $subtotal_price;
      $gsfProductCartData['total_price'] = $total_price;
      $gsfProductCartData['currency']       = get_woocommerce_currency();
      
      callJSFuncGSF($gsfProductCartData, "productViewItemCartPageGSF");
  }
}

if ( ! function_exists( 'productViewItemGSF' ) ) {
    function productViewItemGSF() {
      global $product;
      if ( ! $product instanceof WC_Product ) {
        return;
      }
      
      $product_price = $product->get_price();
        
      $gsfProductDetailData = array();

      $gsfProductDetailData['variant_id']    = 0;
      $gsfProductDetailData['product_id']    = $product->get_id();
      $gsfProductDetailData['name']          = filterStringsWithHtmlentitiesGSF($product->get_title());
      $gsfProductDetailData['price']         = $product_price;
      $gsfProductDetailData['currency']      = get_woocommerce_currency();
      $gsfProductDetailData['sku']           = $product->get_sku();
      $gsfProductDetailData['brand']         = gsf_get_product_brand($product->get_id());
      $gsfProductDetailData['variant']       = arrayToStrCommaGSF($product->get_children());
      $gsfProductDetailData['variant_title'] = '';
      $gsfProductDetailData['category']      = gsf_get_first_category(wp_strip_all_tags( wc_get_product_category_list( $product->get_id() ) ));
      $gsfProductDetailData['total_price']   = $product_price;
      $gsfProductDetailData['index']   = 0;
      $gsfProductDetailData['quantity']   = 1;
      
      callJSFuncGSF($gsfProductDetailData, "productViewItemGSF");
    }
}

if ( ! function_exists( 'productViewItemHomePageGSF' ) ) {
  function productViewItemHomePageGSF(){
      
    if ( is_front_page()) {

      $args = array(
          'post_type'             => 'product',
          'post_status'           => 'publish',
          'ignore_sticky_posts'   => 1,
          'posts_per_page'        => '2',
          'orderby' => array( 'title' => 'ASC')
      );
      $products = new WP_Query($args);

      $count = 0;
      $total_price = 0;
      $gsfProductHomeData = array();
  
      while ( $products->have_posts() ) : $products->the_post();
        global $product; 
        if ( ! $product instanceof WC_Product ) {
          continue;
        }
        $variant_title = '';
        $children = $product->get_children();
        $variation_id = isset($children[0]) ? $children[0] : 0;
        $gsfProductHomeData[$count]['variant_id']= $variation_id;
        $gsfProductHomeData[$count]['product_id']= $product->get_id();
        $gsfProductHomeData[$count]['name']= filterStringsWithHtmlentitiesGSF($product->get_name());
        $gsfProductHomeData[$count]['currency']= get_woocommerce_currency();

        if($variation_id != 0){
          $price = get_post_meta($variation_id  , '_price', true);
          $sku = get_post_meta($variation_id  , '_sku', true);
          $gsfProductHomeData[$count]['price']= $price;
          $gsfProductHomeData[$count]['sku']= $sku;
          $gsfProductHomeData[$count]['total_price']= $price;
        }
        else{
          $gsfProductHomeData[$count]['price']= $product->get_price();
          $gsfProductHomeData[$count]['sku']= $product->get_sku();
          $gsfProductHomeData[$count]['total_price']= $product->get_price();
        }
        
        $gsfProductHomeData[$count]['brand']= gsf_get_product_brand($product->get_id());
        $gsfProductHomeData[$count]['variant']= arrayToStrCommaGSF($product->get_children());
        $gsfProductHomeData[$count]['category']= gsf_get_first_category(wp_strip_all_tags( wc_get_product_category_list( $product->get_id() ) ));
         
        $gsfProductHomeData[$count]['type']=$product->get_type();
        if($product->is_type('variable')){
          $available_variations = $product->get_available_variations();
          foreach($available_variations as $product_variation){
            $variation_temp=[];
            $variation_temp['variant_id']=$product_variation['variation_id'];
            $variation_temp['variant_sku']=$product_variation['sku'];
            $variation_temp['variant_price']=$product_variation['display_price'];
            $variation_temp['variant_is_visible']=$product_variation['variation_is_visible'];
            $variation_temp['variant_is_active']=$product_variation['variation_is_active'];
            $gsfProductHomeData[$count]['children'][]=$variation_temp;
          }   
          if ( ! empty( $available_variations ) ) {
            $first_variation = $available_variations[0];
            $variant_title = !empty($first_variation['attributes']) ? gsf_get_variant_title($first_variation['attributes']) : '';
          }
        }
        $gsfProductHomeData[$count]['variant_title']= $variant_title;
        
        $gsfProductHomeData[$count]['index'] = $count;
        $gsfProductHomeData[$count]['quantity'] = 1;
        $count++;
      endwhile;
      wp_reset_postdata();
  
      $total_price = array_sum(array_map('floatval', array_column($gsfProductHomeData,'total_price')));
      $gsfProductHomeData['total_price'] = $total_price;
      callJSFuncGSF($gsfProductHomeData, "productViewItemHomePageGSF");
  
    }
  }
}

if ( ! function_exists( 'addToCartGSF' ) ) {
    function addToCartGSF( $cart_item_data,$productId,$quantity,$variation_id, $variation ) {
    
      $product = wc_get_product( $productId );
      $product_price = $product->get_price();
        
      $gsfProductAddCartData = array();

      
      if($variation_id != 0){
        $price = get_post_meta($variation_id  , '_price', true);
        $sku = get_post_meta($variation_id  , '_sku', true);
      }else{
        $price = $product->get_price();
        $sku = $product->get_sku();
      }

      $gsfProductAddCartData['variant_id']= $variation_id;
      $gsfProductAddCartData['product_id']= $product->get_id();
      $gsfProductAddCartData['name']= filterStringsWithHtmlentitiesGSF($product->get_name());
      $gsfProductAddCartData['price']= $price;
      $gsfProductAddCartData['currency']= get_woocommerce_currency();
      $gsfProductAddCartData['sku']= $sku;
      $gsfProductAddCartData['brand']= gsf_get_product_brand($product->get_id());
      $gsfProductAddCartData['variant']= arrayToStrCommaGSF($product->get_children());
      $gsfProductAddCartData['variant_title']= !empty($variation) ? gsf_get_variant_title($variation) : '';
      $gsfProductAddCartData['category']= gsf_get_first_category(wp_strip_all_tags( wc_get_product_category_list( $product->get_id() ) ));
      $gsfProductAddCartData['total_price']= $price;
      $gsfProductAddCartData['index']= 0;
      $gsfProductAddCartData['quantity']= $quantity;
      callJSFuncGSF($gsfProductAddCartData, "addToCartGSF");
      
    }
}

/* Display Admin Panel Notice */

function getWpGeneralAdminNoticeGSF(){
      return get_option('wp_gsf_admin_notice_content_html', null);
}

function generalAdminNoticeGSF(){
    echo wp_kses_post( (string) getWpGeneralAdminNoticeGSF() );
}

//get product detail
function ajaxRequestGSF() {
    check_ajax_referer( 'gsfwc_ajax_nonce', 'gsfwc_nonce' );
    $product_id = isset( $_REQUEST['gsfwc_product_id'] ) ? absint( wp_unslash( $_REQUEST['gsfwc_product_id'] ) ) : 0;
    $gsfProductAjaxData = array();
    // Get $product object from product ID
    if(!empty($product_id) && $product_id != 0){
        // Get $product object from product ID
        $product = wc_get_product( $product_id );
        if(isset($product)){
          // Check is variant or simple product
          if($product->get_parent_id()==0){
            $gsfProductAjaxData['variant_id']= 0;
            $gsfProductAjaxData['product_id']= $product_id;
            $main_product_id = $product_id;
          }else{
            $gsfProductAjaxData['variant_id']= $product_id;
            $gsfProductAjaxData['product_id']= $product->get_parent_id();
            $main_product_id = $product->get_parent_id();
          }
            $price = $product->get_price();
            $sku = $product->get_sku();
            $gsfProductAjaxData['variant_id']= 0;
            $gsfProductAjaxData['product_id']= $product_id;
            $gsfProductAjaxData['name']= filterStringsWithHtmlentitiesGSF($product->get_name());
            $gsfProductAjaxData['price']= $price;
            $gsfProductAjaxData['currency']= get_woocommerce_currency();
            $gsfProductAjaxData['sku']= $sku;
            $gsfProductAjaxData['brand']= gsf_get_product_brand($main_product_id);
            $gsfProductAjaxData['variant']= arrayToStrCommaGSF($product->get_children());
            $gsfProductAjaxData['category']= gsf_get_first_category(wp_strip_all_tags( wc_get_product_category_list( $main_product_id ) ));
            $gsfProductAjaxData['total_price']= $price;
            $gsfProductAjaxData['test_ip'] = isset($_SERVER['SERVER_ADDR']) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_ADDR'] ) ) : '';
            $gsfProductAjaxData['index'] = 0;
            $gsfProductAjaxData['quantity'] = 1;
        }
    }
    
    echo json_encode($gsfProductAjaxData);
    die();
    
}

// Return a fresh nonce when a cached page carries an expired one
function refreshNonceGSF() {
    wp_send_json_success( array( 'nonce' => wp_create_nonce( 'gsfwc_ajax_nonce' ) ) );
}

// filter product strings with htmlentities
if ( ! function_exists( 'filterStringsWithHtmlentitiesGSF' ) ) {
  function filterStringsWithHtmlentitiesGSF($item_name){
    return htmlentities($item_name, ENT_QUOTES, "UTF-8");
  }
}

//Settings Button on plugin
if ( ! function_exists( 'pluginSettingsLinkGSF' ) ) {
    function pluginSettingsLinkGSF($links) { 
      $settings_link = '<a href="admin.php?page=shopping-feed-for-google">Settings</a>'; 
      array_unshift($links, $settings_link); 
      return $links; 
    }
}

// WP serch event
if(!function_exists('proceedToSearchGSF')){
    function proceedToSearchGSF($query){
        $search_string  = get_query_var('s');

        if(isset($search_string) && !empty($search_string)){ // Do not trigger search event for empty search  
          $product_ids    = [];
          $variation_ids  = [];
          $sku            = [];
          $gsfProductSearchData    = array();
          
          // Remove get product query code (wc_get_products()) from here because in search event we don't need product and variants ID

          $gsfProductSearchData['product_id']      = $product_ids;
          $gsfProductSearchData['search_string']   = $search_string;
          $gsfProductSearchData['variation_id']    = $variation_ids;
          $gsfProductSearchData['sku']             = $sku;
  
          callJSFuncGSF($gsfProductSearchData, "proceedToSearchGSF");
        }
        return $query;
  }
}

////////////////////////////////// SPD discount [start] ////////////////////////////

// Read a query string value from the Google landing page URL (e.g. ?pv2=...&stkn=...)
if ( ! function_exists( 'gsfGetQueryParamGSF' ) ) {
  function gsfGetQueryParamGSF( $key, $url_decode = false ){
    $value = filter_input( INPUT_GET, $key, FILTER_UNSAFE_RAW );
    if ( ! is_string( $value ) ) {
      return '';
    }
    // Non-Latin attribute slugs arrive double-encoded (e.g. %25d7%259c). sanitize_text_field()
    // strips the remaining %xx octets, so decode them first (same as WooCommerce core).
    if ( $url_decode ) {
      $value = rawurldecode( $value );
    }
    return sanitize_text_field( $value );
  }
}

if ( ! function_exists( 'gsfAutomatedDiscountPrice' ) ) {
  function gsfAutomatedDiscountPrice(){
    global $product;
    if(gsfwcValidateRequest() && !empty( gsfGetQueryParamGSF( 'pv2' ) ) ){
      tokenVerifyGSF($product);
    }
  }
}
if ( ! function_exists( 'gsfwcValidateRequest' ) ) {
    function gsfwcValidateRequest(){
        $stkn = gsfGetQueryParamGSF( 'stkn' );
        if(!empty( $stkn )){
            $shop_secret = getWpShopSecretKeyGSF();
            if(!empty($shop_secret) && hash_equals( (string) substr($shop_secret, -12), $stkn )){
                return true;
            } else {
                return false;
            }
        } else {
            return false;
        }
    }
}
 
function alterPriceDisplayGSF( $price, $product ) {
    // ONLY ON FRONTEND
    if ( is_admin() ) return $price;
    
    // ONLY IF PRICE NOT NULL
    if ( '' === $product->get_price() ) return $price;
    
    $session = WC()->session;
    if ( ! $session ) {
        return $price; // WC()->session not available, stop execution
    }

    if($product->get_parent_id() > 0){
      $gsf_product_id = $product->get_parent_id();
      $gsf_variant_id = $product->get_id();
    }else{
      $gsf_product_id = $gsf_variant_id = $product->get_id();
    }

    $gsf_session_prod = $gsf_product_id . ((!empty($gsf_variant_id) && !gsf_variation_prices_same($product)) ? "_$gsf_variant_id" : '');

	  // session_start();
    
    $gsfwc_cur_pid  = ($product->get_parent_id() != 0)?$product->get_parent_id():$product->get_id();
    $gsfwc_cur_time = gmdate('U');
    $gsfwc_exp_time = $session->get( 'gsfwc_spd_'.$gsf_session_prod.'_timeout', 0 );
    
    // IF Session set, apply DISCOUNT   
    if ( !empty($session->get('gsfwc_spd_'.$gsf_session_prod, '')) && ($gsfwc_exp_time > $gsfwc_cur_time )) {

        if ( $product->is_type( 'simple' ) || $product->is_type( 'variation' ) ) {  

            $gsfwc_product_price = ($product->is_on_sale()) ? $product->get_sale_price() : $product->get_regular_price() ;
            $price               = wc_format_sale_price($gsfwc_product_price, $session->get('gsfwc_spd_'.$gsf_session_prod) ) . $product->get_price_suffix();
            
        } elseif ( $product->is_type( 'variable' ) ) {
             $prices = $product->get_variation_prices( true );
            
             if ( empty( $prices['price'] ) ) {
                $price = apply_filters( 'woocommerce_variable_empty_price_html', '', $product );
             } else {
                $min_price      = current( $prices['price'] );
                $max_price      = end( $prices['price'] );
                $min_reg_price  = current( $prices['regular_price'] );
                $min_sale_price = current( $prices['sale_price'] );
                $gsfwc_product_price = ($product->is_on_sale()) ? $min_sale_price : $min_price ;
                $price = wc_format_sale_price( wc_price( $gsfwc_product_price), wc_price( $session->get('gsfwc_spd_'.$gsf_session_prod, 0) ) );
                $price = apply_filters( 'woocommerce_variable_price_html', $price . $product->get_price_suffix(), $product );
             }
             
        }   
    }
    // session_write_close();
    return $price;
 
}

function alterCartPriceGSF( $cart ) {
    
    if ( is_admin() && ! defined( 'DOING_AJAX' ) ) return;
 
    if ( did_action( 'woocommerce_before_calculate_totals' ) >= 2 ) return;
    
    
    $gsfwc_cur_time = gmdate('U');
    
    // LOOP THROUGH CART ITEMS & APPLY DISCOUNT
    foreach ( $cart->get_cart() as $cart_item ) {
        $product_spd_discount       = isset($cart_item['gsfwc_spd'])?$cart_item['gsfwc_spd']:0;
        $product_spd_discount_exp   = isset($cart_item['gsfwc_spd_cart_exp'])?$cart_item['gsfwc_spd_cart_exp']:0;
        
        if($product_spd_discount != 0 && ($product_spd_discount_exp > $gsfwc_cur_time)){
            $cart_item['data']->set_price( $product_spd_discount );
        }
    }
 
}

function tokenVerifyGSF( $product ) {
    
    $gsf_variant_id = '';
    $gsf_product_id = $gsf_variant_id = $product->get_id();
    $gsf_product_price = $product->get_price();
    if ( $product->is_type( 'variable' ) ) {
      $attributes = $product->get_attributes();
      $selected_attributes = [];
      // Collect selected attributes from URL
      foreach ( $attributes as $attribute_name => $options ) {
        $taxonomy = 'attribute_' . sanitize_title( $attribute_name );
        $attribute_value = gsfGetQueryParamGSF( $taxonomy, true );
        if ( '' !== $attribute_value ) {
          // WC 3.0+ returns WC_Product_Attribute objects, older versions return arrays
          $is_taxonomy = is_object( $options ) ? $options->is_taxonomy() : ! empty( $options['is_taxonomy'] );
          $selected_attributes[ $taxonomy ] = $is_taxonomy ? sanitize_title( $attribute_value ) : $attribute_value;
        }
      }
      // WC 3.0+ uses the product data store, older versions only have get_matching_variation()
      if ( class_exists( 'WC_Data_Store' ) ) {
        $gsf_variant_id = WC_Data_Store::load( 'product' )->find_matching_product_variation( $product, $selected_attributes );
      } else {
        $gsf_variant_id = $product->get_matching_variation( $selected_attributes );
      }
      $variation = $gsf_variant_id ? wc_get_product( $gsf_variant_id ) : false;
      if ( $variation ) {
        $gsf_product_price = $variation->get_price();
      } else {
        // No matching variation (attributes missing/invalid in URL) - fall back to parent product
        $gsf_variant_id = '';
      }
    } elseif ( $product->is_type( 'variation' ) ) {
      $gsf_variant_id = $gsf_product_id;
    }
    
    $productData['product_id'] = $gsf_product_id;
    $productData['variant_id'] = $gsf_variant_id;
    $productData['price']      = $gsf_product_price;
    $productData['name']       = filterStringsWithHtmlentitiesGSF($product->get_name());
    $productData['currency']   = get_woocommerce_currency();
    $productData['sku']        = $product->get_sku();
    $productData['token']      = gsfGetQueryParamGSF( 'pv2' );
    $productData['simp_token'] = gsfGetQueryParamGSF( 'simp_token' );
    
    $client      = new WP_GSF_HttpClient();
    $resultsData = $client->callAPI("app_proxy_handler_gsf",$productData);
	
    // session_start(); 
    if($resultsData){
		
        if($resultsData->error == 0){
            $gsfwc_productdata  = $resultsData->data;
            $gsfwc_product_id   = $gsfwc_productdata->product_id;
            $gsfwc_variant_id   = $gsfwc_productdata->variant_id;
			
            $gsf_session_prod = $gsf_product_id . ((!empty($gsf_variant_id) && !gsf_variation_prices_same($product)) ? "_$gsf_variant_id" : '');

            $session = WC()->session;
            if ($session){
              $session->set( 'gsfwc_spd_'.$gsf_session_prod, $gsfwc_productdata->new_price );
              $session->set( 'gsfwc_spd_'.$gsf_session_prod.'_timeout', $gsfwc_productdata->exp );
            }
			
        }
    }
	// session_write_close();
    
}

function addOrderItemMetaGSF( $item_id, $values ) {
    
    $gsfwc_cur_time = gmdate('U');
    if ( isset($values['gsfwc_spd']) && (isset($values['gsfwc_spd_cart_exp']) && ($values['gsfwc_spd_cart_exp'] > $gsfwc_cur_time))) {
        $product_id = ($values['variation_id'] > 0) ? $values['variation_id'] : $values['product_id'];
        $_productwc           = wc_get_product( $product_id );
        $price_org            = $_productwc->get_price();
        $quantity = $values['quantity'];

        $gsfwc_discount       = isset($price_org)?($price_org - $values['gsfwc_spd']):$values['gsfwc_spd'];
        $gsfwc_discount       = $gsfwc_discount * $quantity;
        wc_add_order_item_meta( $item_id, '_simprosys_automated_discount', get_woocommerce_currency_symbol().$gsfwc_discount);
    }
}

//Add custom cart item data//
function addCartItemDataGSF( $cart_item_data, $product_id, $variation_id ) {
    // session_start();
    
    
    $session = WC()->session;
    if ( ! $session ) {
        return $cart_item_data; // WC()->session not available, stop execution
    }
    
    $gsf_variation_id = (!empty($variation_id)) ? $variation_id : $product_id;
    $gsf_session_prod = $product_id . ((!empty($gsf_variation_id) && !gsf_variation_prices_same($product_id)) ? "_$gsf_variation_id" : '');

    $gsfwc_cur_time = gmdate('U');
    $gsfwc_exp_time = $session->get( 'gsfwc_spd_'.$gsf_session_prod.'_timeout', 0 );
    
    if ( !empty($session->get('gsfwc_spd_'.$gsf_session_prod, '')) && $gsfwc_exp_time > $gsfwc_cur_time) {
      $cart_item_data['gsfwc_spd']            = $session->get('gsfwc_spd_'.$gsf_session_prod, 0);
      $cart_item_data['gsfwc_spd_cart_exp']   = strtotime('+48 hour');
    }
    session_write_close();
    return $cart_item_data;
}

if ( ! function_exists( 'gsf_woocommerce_init_session' ) ) {
  function gsf_woocommerce_init_session() {
    if ( WC()->session && ! WC()->session->has_session() && gsfwcValidateRequest() && !empty( gsfGetQueryParamGSF( 'pv2' ) ) ) {
        WC()->session->set_customer_session_cookie( true );
    }
  }
}


if ( ! function_exists( 'gsf_check_is_automated_discount' ) ) {
	function gsf_check_is_automated_discount( $condition, $product ) {
		$session = WC()->session;
		if ( ! $session ) {
			return $condition; 
		}

		$gsf_product_id = $product->get_id();
		$variation_ids = $product->get_children();

		if(!empty($variation_ids)){
			foreach ( $variation_ids as $gsf_variant_id ) {
				$gsf_session_prod = $gsf_product_id . ((!empty($gsf_variant_id) && !gsf_variation_prices_same($product)) ? "_$gsf_variant_id" : '');
				if(!empty($session->get('gsfwc_spd_'.$gsf_session_prod, ''))){
					return true;
				}
			}
		}

		return $condition;
	}
}

function gsf_variation_prices_same($product) {
    // Get product object if an ID is passed
    if (is_numeric($product)) {
        $product = wc_get_product($product);
    }

    if (!$product) {
        return true;
    }

    // If product is a variation, get its parent
    if ($product->is_type('variation')) {
        $product = wc_get_product($product->get_parent_id());
    }

    // Only proceed for variable products
    if (!$product->is_type('variable')) {
        return true;
    }

    // Get min and max variation prices
    $min_price = (float) $product->get_variation_price('min', true);
    $max_price = (float) $product->get_variation_price('max', true);

    return $min_price === $max_price;
}


////////////////////////////////// SPD discount code end ////////////////////////////

function getGSFAdvancedSettings(){
  return get_option('wp_gsf_advanced_settings', null);
}

function setGSFAdvancedSettings($gsf_key, $advanced_settings_status = "false",$advanced_settings_value = ""){
  $gsf_advanced_settings       = getGSFAdvancedSettings();
  $gsf_advanced_settings_array = json_decode($gsf_advanced_settings, true);

  // If the array is not valid, initialize it as an empty array
  if (!is_array($gsf_advanced_settings_array)) {
      $gsf_advanced_settings_array = [];
  }
  $gsf_key_values = array(
                        "status" => $advanced_settings_status ?? 'false',
                        "value"  => $advanced_settings_value ?? ""
                      );
  // Update the value for the specified key, add it if it doesn't exist
  $gsf_advanced_settings_array[$gsf_key] = $gsf_key_values;

  $gsf_advanced_settings_json = json_encode($gsf_advanced_settings_array);
  update_option('wp_gsf_advanced_settings', $gsf_advanced_settings_json);

}

function isEnableGSFAdvancedFeature($gsf_advanced_option = ''){
  if($gsf_advanced_option != ''){
      $gsf_advanced_settings = getGSFAdvancedSettings();
      if(isset($gsf_advanced_settings)){
          $advanced_settings = json_decode($gsf_advanced_settings,true);
          if(isset($advanced_settings[$gsf_advanced_option]) && $advanced_settings[$gsf_advanced_option]['status'] == 'true'){
              return true;
          } else {
              return false;
          }
      } else{
          return false;
      }
  } else{
      return false;
  }
}

if ( ! function_exists( 'showAdminErrorsGSF' ) ) {
  function showAdminErrorsGSF() {
    // Check if the transient is set
    $display_errors = get_transient('show_gsf_errors');
    if ($display_errors && !empty($display_errors)) { ?>
        <div class="notice notice-error is-dismissible">
            <p>
              <?php echo wp_kses_post( $display_errors ); ?>
            </p>
        </div>
        <?php
    }
  }
}

if (! function_exists('gsf_woocommerce_block_do_actions')) {
  function gsf_woocommerce_block_do_actions($block_content, $block){
      if (is_admin()) {
          return $block_content;
      }

      $blocks = array(
          'woocommerce/cart',
          'woocommerce/checkout',
      );
      if (in_array($block['blockName'], $blocks)) {
          ob_start();
          do_action('gsf_before_' . $block['blockName']);
          // do_action( 'gsf_after_' . $block['blockName'] );
          $block_content = ob_get_clean() . $block_content;
      }
      return $block_content;
  }
}

if (! function_exists('gsf_get_product_brand')) {  
  /**
   * Method gsf_get_product_brand Retrive WC Product default brand from the list of brands
   *
   * @param $product_id 
   *
   * @return string
   */
  function gsf_get_product_brand($product_id){
    $brands = wp_get_post_terms( $product_id, 'product_brand' );
    if ( !is_wp_error( $brands ) && !empty( $brands ) ) {
        return $brands[0]->name;
    }
    return '';
  }
}

if (! function_exists('gsf_get_first_category')) {  
  /**
   * Method gsf_get_first_category Retrive first category from the list of categories
   *
   * @param $categories
   *
   * @return string
   */
  function gsf_get_first_category($categories){
    $categories_data = explode(",",$categories);
    return !empty($categories_data) ? trim($categories_data[0]) : $categories;
  }
}

if (! function_exists('gsf_get_variant_title')) {  
  /**
   * Method gsf_get_variant_title
   *
   * @param $variations [Variation attributes array]
   *
   */
  function gsf_get_variant_title($variations){
    if(empty($variations) || !is_array($variations)){
      return '';
    }
    $variations = array_map(function($attribute) {
      if( !empty($attribute) && is_a( $attribute, 'WC_Product_Attribute' )  ) {
        $options = $attribute->get_options();
        return (!empty($options) && is_array($options)) ? $options[0] : '';
      }else if( is_object($attribute) ){
        return '';
      }else{
        return (string)$attribute;
      }
    }, $variations);
    return rtrim(implode(', ', array_map('ucfirst', array_values($variations))),", ");
  }
}

if (! function_exists('saveOrderMetaGSF')) {  
  /**
   * Method saveOrderMetaGSF to store data in order meta and retrive in REST API
   */
  function saveOrderMetaGSF($order){
    // Store FBP and FBC in order meta for Purchase FB event
    if(isset($_COOKIE['_fbp']) && !empty($_COOKIE['_fbp'])){
      $order->update_meta_data('_wp_gsf_fbp', sanitize_text_field( wp_unslash( $_COOKIE['_fbp'] ) ));
    }
    if(isset($_COOKIE['_fbc']) && !empty($_COOKIE['_fbc'])){
      $order->update_meta_data('_wp_gsf_fbc', sanitize_text_field( wp_unslash( $_COOKIE['_fbc'] ) ));
    }

    // Store consent method and user consent in order meta for GA4 event
    if(isset($_COOKIE['cmplz_marketing']) && !empty($_COOKIE['cmplz_marketing'])){
      $order->update_meta_data('_wp_gsf_consent_method', 'cmplz');
      $order->update_meta_data('_wp_gsf_user_consent', sanitize_text_field( wp_unslash( $_COOKIE['cmplz_marketing'] ) ));
    } else if(isset($_COOKIE['cookieyes-consent']) && !empty($_COOKIE['cookieyes-consent'])){
      $order->update_meta_data('_wp_gsf_consent_method', 'cookieyes');
      $order->update_meta_data('_wp_gsf_user_consent', sanitize_text_field( wp_unslash( $_COOKIE['cookieyes-consent'] ) ));
    }

    // Store new/returning customer flag for Google Ads & GA4 purchase event - added by DK@20-11-2026
    $gsf_new_customer = gsf_is_new_customer($order);
    if($gsf_new_customer !== ''){
      $order->update_meta_data('_wp_gsf_new_customer', $gsf_new_customer);
    }

  }
}

if ( ! function_exists( 'gsf_is_new_customer' ) ) {
  // Returns 1 = new, 0 = returning, '' = unknown (checks customer ID + billing email within lapse window) - added by DK@20-11-2026
  function gsf_is_new_customer($order){
    if ( ! $order instanceof WC_Order || ! apply_filters( 'gsf_enable_new_customer_check', true ) ) {
      return '';
    }
    $customer_id = (int) $order->get_customer_id();
    $email       = trim( (string) $order->get_billing_email() );
    if ( $customer_id <= 0 && $email === '' ) {
      return '';
    }

    $lapse_days = (int) apply_filters( 'gsf_new_customer_lapse_days', 540 );
    $base_args  = array(
      'status'       => array( 'wc-processing', 'wc-completed', 'wc-on-hold' ),
      'exclude'      => $order->get_id() ? array( $order->get_id() ) : array(),
      'date_created' => '>' . ( time() - $lapse_days * DAY_IN_SECONDS ),
      'limit'        => 1,
      'return'       => 'ids',
    );

    // A: same customer ID, B: same billing email (guest / account created at checkout), C: existing account with this email
    $customer_ids = array();
    if ( $customer_id > 0 ) {
      $customer_ids[] = $customer_id;
    }
    if ( $email !== '' ) {
      $email_user = get_user_by( 'email', $email );
      if ( $email_user && (int) $email_user->ID !== $customer_id ) {
        $customer_ids[] = (int) $email_user->ID;
      }
    }
    foreach ( $customer_ids as $cid ) {
      if ( ! empty( wc_get_orders( array_merge( $base_args, array( 'customer_id' => $cid ) ) ) ) ) {
        return 0;
      }
    }
    if ( $email !== '' && ! empty( wc_get_orders( array_merge( $base_args, array( 'billing_email' => $email ) ) ) ) ) {
      return 0;
    }
    return 1;
  }
}

if ( ! function_exists( 'gsf_upgrade_notice' ) ) {
  function gsf_upgrade_notice( $data, $response ) {
    if ( isset( $data['upgrade_notice'] ) ) {
      add_action( 'admin_print_footer_scripts', 'gsf_upgrade_notice_js' );
      $msg = str_replace( array( '<p>', '</p>' ), array( '<div>', '</div>' ), $data['upgrade_notice'] );
      echo '<style type="text/css">
          #shopping-feed-for-google-update .update-message p:last-child{ display:none;}     
          #shopping-feed-for-google-update ul{ list-style:disc; margin-left:30px;}
          .gsf-upgrade-notice{ padding-left:30px;}
          </style>
          <div class="update-message gsf-upgrade-notice"><div style="color: #f56e28;">' . esc_html__( 'Please make sure the cache is cleared after each plugin update especially if you have minified JS and/or CSS files.', 'shopping-feed-for-google' ) . '</div>' . wp_kses_post( wpautop( $msg ) ) . '</div>';
    }
  }
}

/**
 * Javascript for handling upgrade notice.
 *
 * @return void
 */
if ( ! function_exists( 'gsf_upgrade_notice_js' ) ){
  function gsf_upgrade_notice_js() {     ?>
      <script>
        ( function( $ ){
          var update_dv=$( '#shopping-feed-for-google-update ');
          update_dv.find('.gsf-upgrade-notice').next('p').remove();
          update_dv.find('a.update-link:eq(0)').click(function(){
            $('.gsf-upgrade-notice').remove();
          });
        })( jQuery );
      </script>
      <?php
  }
}

/*****************************************************************************/
