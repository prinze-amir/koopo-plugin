<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

add_filter( 'woocommerce_add_cart_item', function ( $item ) {
    if ( isset( $item['data'] ) && $item['data']->is_type( 'product_pack' ) ) {
        $item['koopo_pack_cart_id'] = wp_generate_uuid4();
    }

    return $item;
} );

add_action( 'template_redirect', function () {
    if ( ! function_exists( 'WC' ) ) {
        return;
    }
    if ( ! WC()->cart || WC()->cart->is_empty() ) {
        return;
    }
    if ( ! is_cart() && ! is_checkout() ) {
        return;
    }

    $cart  = WC()->cart;
    $total = (float) $cart->get_total( 'edit' );
    if ( $total > 0 ) {
        return;
    }

    foreach ( $cart->get_cart() as $item ) {
        $product = $item['data'] ?? null;
        if ( ! $product || ! is_a( $product, 'WC_Product' ) ) {
            return;
        }
        if ( ! $product->is_type( 'product_pack' ) ) {
            return;
        }
    }

    $customer_id = get_current_user_id();
    if ( ! $customer_id ) {
        return;
    }

    // Concurrent requests can load the same cart before either one clears the session.
    $intent = hash_hmac( 'sha256', $customer_id . ':' . $cart->get_cart_hash(), wp_salt( 'auth' ), true );
    // WooCommerce stores at most 22 characters, including the wc_order_ prefix.
    $order_key = 'wc_order_' . substr( strtr( base64_encode( $intent ), '+/', '-_' ), 0, 13 );
    $lock = 'koopo_free_pack_' . substr( bin2hex( $intent ), 0, 48 );
    global $wpdb;
    if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock ) ) ) {
        wp_die( esc_html__( 'Checkout is busy. Please try again.', 'koopo' ), '', [ 'response' => 503 ] );
    }

    try {
        $order_id = wc_get_order_id_by_order_key( $order_key );
        $order    = $order_id ? wc_get_order( $order_id ) : new WC_Order();
        if ( ! $order ) {
            throw new RuntimeException( 'Unable to load free pack order.' );
        }

        if ( ! $order_id ) {
            $order->set_order_key( $order_key );
            $order->set_customer_id( $customer_id );
            $order->set_created_via( 'koopo_free_pack_checkout' );
            $order->set_currency( get_woocommerce_currency() );
            $order->set_prices_include_tax( 'yes' === get_option( 'woocommerce_prices_include_tax' ) );
            $order->set_customer_ip_address( WC_Geolocation::get_ip_address() );
            $order->set_customer_user_agent( wc_get_user_agent() );

            WC()->checkout()->set_data_from_cart( $order );
            $order->save();
        }

        if ( ! $order->get_items() || (float) $order->get_total() !== 0.0 ) {
            throw new RuntimeException( 'Free pack order has missing items or a nonzero total.' );
        }
        if ( ! $order->is_paid() && ! $order->payment_complete() ) {
            throw new RuntimeException( 'Unable to complete free pack payment.' );
        }
        if ( ! $order->has_status( 'completed' ) ) {
            if ( ! $order->update_status( 'completed' ) ) {
                throw new RuntimeException( 'Unable to complete free pack order.' );
            }
        }
    } catch ( Exception $exception ) {
        wc_get_logger()->error( $exception->getMessage(), [ 'source' => 'koopo-free-pack-checkout' ] );
        $failed = true;
    } finally {
        $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
    }

    if ( ! empty( $failed ) ) {
        wp_die( esc_html__( 'Checkout could not finish. Please try again.', 'koopo' ), '', [ 'response' => 503 ] );
    }

    $cart->empty_cart();

    $redirect = home_url( '/seller-dashboard/new/#/subscription?tab=packs' );
    wp_safe_redirect( $redirect );
    exit;
} );
