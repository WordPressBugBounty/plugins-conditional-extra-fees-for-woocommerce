<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Applies the payment gateway fee on the WooCommerce order-pay page.
 *
 * Only the gateway fee feature is handled here; conditional fee recalculation
 * remains a Pro feature.
 */
class Pi_cefw_Apply_order_fees {

    protected static $instance = null;

    public static function get_instance() {
        if ( is_null( self::$instance ) ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    function __construct() {

        if ( self::disableOrderPay() ) {
            return;
        }

        add_action( 'wp_enqueue_scripts', array( $this, 'orderPayScript' ) );

        add_action( 'wc_ajax_update_fees', array( $this, 'update_order_fees_ajax' ) );

        add_action( 'woocommerce_before_pay_action', array( $this, 'validate_pay_gateway' ) );

        add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( $this, 'sync_gateway_fee_on_store_api_order_pay' ), 10, 2 );
    }

    static function disableOrderPay() {
        return apply_filters( 'pi_cefw_disable_order_pay_fees', false );
    }

    /**
     * Whether the current request is allowed to modify the given order.
     *
     * Mirrors WooCommerce core order-pay access rules:
     *  - a valid order key (bearer token present in the pay-for-order URL), or
     *  - a logged in user WooCommerce considers able to pay for the order.
     *
     * Without this an unauthenticated visitor could change the payment method of
     * any order (CWE-862 Missing Authorization).
     *
     * @param WC_Order|false $order     Order object.
     * @param string         $order_key Order key supplied by the request.
     * @return bool
     */
    static function canModifyOrder( $order, $order_key ) {
        if ( ! $order instanceof WC_Order ) {
            return false;
        }

        if ( ! empty( $order_key ) && hash_equals( (string) $order->get_order_key(), (string) $order_key ) ) {
            return true;
        }

        return (bool) apply_filters( 'pi_cefw_can_modify_order', false, $order, $order_key );
    }

    /**
     * Update the order pay form based on new order object
     */
    function update_order_fees_ajax() {
        if ( self::disableOrderPay() ) {
            wp_die();
        }

        $order_id = isset( $_POST['order_id'] ) ? absint( wp_unslash( $_POST['order_id'] ) ) : 0;

        if ( $order_id <= 0 ) {
            wp_die();
        }

        /**
         * The nonce is scoped to the order so it cannot be reused against another order.
         */
        check_ajax_referer( 'update-payment-method-' . $order_id, 'security' );

        $order = wc_get_order( $order_id );

        if ( ! $order instanceof WC_Order ) {
            wp_die();
        }

        /**
         * The shared guest nonce alone does not establish ownership of the order,
         * so verify the requester is actually allowed to modify this order.
         */
        $order_key = isset( $_POST['order_key'] ) ? wc_clean( wp_unslash( $_POST['order_key'] ) ) : '';

        if ( ! self::canModifyOrder( $order, $order_key ) ) {
            wp_die( -1, 403 );
        }

        if ( ! $order->needs_payment() ) {
            wp_die( '-1', '', array( 'response' => 403 ) );
        }

        $payment_method = isset( $_POST['payment_method'] ) ? sanitize_text_field( wp_unslash( $_POST['payment_method'] ) ) : '';

        $gateways = WC()->payment_gateways->get_available_payment_gateways();
        if ( ! isset( $gateways[ $payment_method ] ) ) {
            wp_die( '-1', '', array( 'response' => 403 ) );
        }
        $payment_method_title = $gateways[ $payment_method ]->get_title();

        $this->remove_gateway_fees( $order );

        // Update payment method record in the database.
        $order->set_payment_method( $payment_method );
        $order->set_payment_method_title( $payment_method_title );

        $order->calculate_totals();
        $order->save();

        $this->add_gateways_fees( $order );

        // Declare $order again to fetch updates to post meta and serve to payment template engine.
        $order = wc_get_order( $order_id );

        ob_start();
        $this->woocommerce_order_pay( $order );
        $woocommerce_order_pay = ob_get_clean();

        wp_send_json(
            array(
                'fragments' => $woocommerce_order_pay,
            )
        );
    }

    /**
     * Add the gateway fee to the order for the selected payment gateway.
     */
    function add_gateways_fees( $order ) {
        $chosen_gateway = $order->get_payment_method();

        if ( empty( $chosen_gateway ) ) {
            return;
        }

        $settings = get_option( 'pisol_cefw_payment_gateway_charges', array() );
        if ( ! isset( $settings[ $chosen_gateway ] ) ) {
            return;
        }

        $fee_data = $settings[ $chosen_gateway ];
        if ( ! is_array( $fee_data ) || empty( $fee_data ) ) {
            return;
        }

        if ( empty( $fee_data['apply_fee'] ) ) {
            return;
        }

        $amount = isset( $fee_data['amount'] ) ? floatval( $fee_data['amount'] ) : 0;
        $fee_type = isset( $fee_data['fee_type'] ) ? $fee_data['fee_type'] : 'fixed';
        if ( $amount <= 0 ) {
            return;
        }

        // Calculate fee
        $fee = 0;
        if ( $fee_type === 'percentage' ) {
            // Calculate base: product total + shipping - discount + other fees
            $product_total = $order->get_subtotal();
            $shipping_total = $order->get_shipping_total();
            $discount_total = $order->get_discount_total();
            $tax_total = $order->get_total_tax();
            $other_fees_total = 0;
            foreach ( $order->get_fees() as $order_fee ) {
                $other_fees_total += $order_fee->get_total();
            }
            $base_amount = $product_total + $shipping_total - $discount_total + $other_fees_total + $tax_total;
            $fee = ( $base_amount * $amount ) / 100;
        } else {
            $fee = pisol_cefw_multiCurrencyFilters( $amount );
        }

        $tax_class = isset( $fee_data['tax_class'] ) ? $fee_data['tax_class'] : '';

        $label = isset( $fee_data['name'] ) ? $fee_data['name'] : __( 'Payment processing fee', 'conditional-extra-fees-woocommerce' );

        if ( $fee <= 0 ) {
            return;
        }

        $legacy_key = 'pisol-cefw-gateway-fees-' . $chosen_gateway;

        /**
         * Do not add the gateway fee if the order already carries it.
         * Defends against duplicate ajax calls / a fee that survived remove_gateway_fees().
         */
        foreach ( $order->get_fees() as $existing_fee ) {
            if ( $existing_fee->get_meta( '_legacy_fee_key', true ) === $legacy_key ) {
                return;
            }
        }

        $item_fee = new WC_Order_Item_Fee();

        $item_fee->set_name( $label );
        $item_fee->set_amount( $fee );
        $item_fee->set_total( $fee );
        $item_fee->legacy_fee_key = $legacy_key;

        if ( $tax_class ) {
            $item_fee->set_tax_status( 'taxable' );
            if ( in_array( $tax_class, WC_Tax::get_tax_class_slugs() ) ) {
                $item_fee->set_tax_class( $tax_class === 'standard' ? '' : $tax_class );
            } else {
                error_log( $tax_class . ' tax class iS not available in tax list' );
            }

            $item_fee->calculate_taxes( array(
                'country'  => $order->get_billing_country(),
                'state'    => $order->get_billing_state(),
                'postcode' => $order->get_billing_postcode(),
                'city'     => $order->get_billing_city(),
            ) );
        } else {
            $item_fee->set_tax_status( 'none' );
        }

        $order->add_item( $item_fee );

        $order->calculate_totals();
        $order->save();
    }

    /**
     * Get the order pay page template as per new order object
     */
    public function woocommerce_order_pay( $order ) {
        $available_gateways = WC()->payment_gateways->get_available_payment_gateways();
        $chosen             = $order->get_payment_method();

        if ( isset( $available_gateways[ $chosen ] ) ) {
            $available_gateways[ $chosen ]->set_current();
        } elseif ( count( $available_gateways ) ) {
            current( $available_gateways )->set_current();
        }

        wc_get_template(
            'checkout/form-pay.php',
            array(
                'order'              => $order,
                'available_gateways' => $available_gateways,
                'order_button_text'  => apply_filters( 'woocommerce_pay_order_button_text', __( 'Pay for order', 'woocommerce' ) ),
            )
        );
    }

    /**
     * Remove only the gateway fees added by this plugin so conditional fees
     * applied during checkout stay untouched.
     */
    public function remove_gateway_fees( &$order ) {
        foreach ( $order->get_items( 'fee' ) as $item_id => $item ) {
            $key = $item->get_meta( '_legacy_fee_key', true );
            if ( ! empty( $key ) && strpos( $key, 'pisol-cefw-gateway-fees-' ) !== false ) {
                $order->remove_item( $item_id );
            }
        }
    }

    function orderPayScript() {
        global $wp;
        if ( ! is_checkout() ) {
            return;
        }

        if ( self::disableOrderPay() ) {
            return;
        }

        if ( is_wc_endpoint_url( 'order-pay' ) && isset( $wp->query_vars['order-pay'] ) && absint( $wp->query_vars['order-pay'] ) > 0 ) {
            $order_id = absint( $wp->query_vars['order-pay'] );

            $order = wc_get_order( $order_id );

            if ( ! $order instanceof WC_Order ) {
                return; // invalid/deleted order — nothing to do
            }

            /**
             * Do not hand out the nonce / order key unless the visitor is
             * actually allowed to see this order (valid key or owner).
             */
            $order_key = isset( $_GET['key'] ) && is_string( $_GET['key'] ) ? wc_clean( wp_unslash( $_GET['key'] ) ) : '';

            if ( ! self::canModifyOrder( $order, $order_key ) ) {
                return;
            }

            $payment_method = $order->get_payment_method();

            wp_enqueue_script( 'conditional-extra-fees-woocommerce-order-pay', plugin_dir_url( __FILE__ ) . 'js/order-pay-fees.js', array( 'jquery' ), '1.0.0', false );

            wp_localize_script(
                'conditional-extra-fees-woocommerce-order-pay',
                'pisol_checkout_order_id',
                array(
                    'order_id'       => $order_id,
                    'payment_method' => $payment_method,
                    'order_key'      => $order->get_order_key(),
                    'update_payment_method_nonce' => wp_create_nonce( 'update-payment-method-' . $order_id ),
                )
            );
        }
    }

    /**
     * Re-derive the gateway fee on the Store API order-pay route
     * (POST /wc/store/v1/checkout/{id}).
     *
     * That route never triggers the classic order-pay AJAX handler or
     * woocommerce_before_pay_action, so without this a shopper could pay an
     * existing order with a fee-bearing gateway while the order still carries
     * no (or the previous gateway's) fee line. This action fires after
     * WooCommerce has set the submitted payment method on the order and
     * before payment is processed, so removing the old gateway fee and
     * adding the fee for the order's current gateway keeps the total correct.
     *
     * Scoped to the order-pay route only: the main checkout route has no
     * {id} route param, and its gateway fee is already handled by the cart.
     */
    public function sync_gateway_fee_on_store_api_order_pay( $order, $request ) {
        if ( ! $order instanceof WC_Order ) {
            return;
        }

        // Only the order-pay route (…/checkout/{id}) may trigger this. Checking
        // the matched route — not just the id param — keeps the main checkout,
        // cart and checkout-PATCH endpoints completely untouched, and cannot
        // be spoofed by adding an "id" field to a main-checkout request.
        $route = ( $request && method_exists( $request, 'get_route' ) ) ? (string) $request->get_route() : '';
        // get_route() may return the regex pattern (…/checkout/(?P<id>…)) or the concrete path (…/checkout/904).
        if (!preg_match('#/checkout/\d+/?$#i', $route)) {
            return;
        }

        $route_id = ( $request && method_exists( $request, 'get_param' ) ) ? absint( $request->get_param( 'id' ) ) : 0;

        if ( ! $route_id || $route_id !== $order->get_id() ) {
            return;
        }

        $this->remove_gateway_fees( $order );
        $order->calculate_totals();
        $this->add_gateways_fees( $order );
    }

    public function validate_pay_gateway( $order ) {
        $submitted = wc_clean( wp_unslash( $_POST['payment_method'] ?? '' ) );

        if ( $submitted === '' || $submitted === $order->get_payment_method() ) {
            return;
        }

        wc_add_notice( __( 'Payment method does not match. Please select it again and retry.', 'conditional-extra-fees-woocommerce' ), 'error' );
        wp_safe_redirect( $order->get_checkout_payment_url() );
        exit;
    }
}

Pi_cefw_Apply_order_fees::get_instance();
