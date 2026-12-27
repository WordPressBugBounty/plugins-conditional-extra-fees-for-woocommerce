<?php 

defined('ABSPATH') || exit;

class Apply_Payment_Processing_Fee{

    private static $instance = null;

    public static function get_instance() {
        if (is_null(self::$instance)) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    function __construct() {
        add_action('woocommerce_cart_calculate_fees', array($this, 'apply_gateway_fee'), PHP_INT_MAX);

        // In __construct()
        add_action('woocommerce_store_api_checkout_update_customer_from_request', array($this, 'compare_checkout_gateway'), 10, 2);

    }

    // New method
    public function compare_checkout_gateway($customer, $request) {
        $submitted = wc_clean(wp_unslash($request->get_param('payment_method') ?? ''));

        if ($submitted === '' || !WC()->session) {
            return;
        }

        $saved = WC()->session->get('chosen_payment_method');

        if ($submitted === $saved) {
            return;
        }

        // Save the submitted gateway so the next attempt gets the right fee
        WC()->session->set('chosen_payment_method', $submitted);

        throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException(
            'pisol_cefw_gateway_mismatch',
            __('Payment method changed. Please review the total and place your order again.', 'conditional-extra-fees-woocommerce'),
            409
        );
    }


    public function apply_gateway_fee($cart) {
        if (is_admin() && !defined('DOING_AJAX')) {
            return;
        }

        /**
         * This cart level fee is meant for the cart / checkout flow only.
         * On the "Pay for order" page the order already holds the gateway fee that
         * was added during the original checkout, and Pi_cefw_Apply_order_fees
         * re-applies it on the order object. Running this hook there adds the same
         * fee to the cart again, so the customer sees the gateway fee twice.
         */
        if ( function_exists('is_wc_endpoint_url') && ( is_wc_endpoint_url( 'order-pay' ) || isset( $_GET['pay_for_order'] ) ) ) {
            return;
        }

        // Get selected payment method from session
        $chosen_gateway = null;
        if (isset(WC()->session) && method_exists( WC()->session, 'has_session' ) && WC()->session->has_session()) {
            $chosen_payment_methods = WC()->session->get('chosen_payment_method');
            if (is_array($chosen_payment_methods)) {
                $chosen_gateway = reset($chosen_payment_methods);
            } else {
                $chosen_gateway = $chosen_payment_methods;
            }
        }

        if (!$chosen_gateway) {
            return;
        }

        // Get gateway fee settings
        $settings = get_option('pisol_cefw_payment_gateway_charges', array());
        if (!isset($settings[$chosen_gateway])) {
            return;
        }

        $fee_data = $settings[$chosen_gateway];
        if (!is_array($fee_data) || empty($fee_data)) {
            return;
        }

        if(empty($fee_data['apply_fee'])) {
            return;
        }

        $amount = isset($fee_data['amount']) ? floatval($fee_data['amount']) : 0;
        $fee_type = isset($fee_data['fee_type']) ? $fee_data['fee_type'] : 'fixed';
        if ($amount <= 0) {
            return;
        }

        /** This make sure if order is 100% free we dont end up applying the fee based on previously selected payent gateway */
        $payable = $cart->get_cart_contents_total() + $cart->get_shipping_total() + $cart->get_taxes_total();
        foreach ($cart->get_fees() as $cart_fee) {
            $payable += $cart_fee->amount;
        }

        if (round($payable, wc_get_price_decimals()) <= 0) {
            return;
        }
        /* End */

        // Calculate fee
        $fee = 0;
        if ($fee_type === 'percentage') {
            // Calculate base: product total + shipping - discount + other fees
            $product_total = $cart->get_subtotal();
            $shipping_total = $cart->get_shipping_total();
            $discount_total = $cart->get_discount_total();
            $tax_total = $cart->get_taxes_total();
            $other_fees_total = 0;
            foreach ($cart->get_fees() as $cart_fee) {
                $other_fees_total += $cart_fee->amount;
            }
            $base_amount = $product_total + $shipping_total - $discount_total + $other_fees_total + $tax_total;
            $fee = ($base_amount * $amount) / 100;
        } else {
            $fee = pisol_cefw_multiCurrencyFilters($amount);
        }

        $tax_class = isset($fee_data['tax_class']) ? $fee_data['tax_class'] : '';

        $label = isset($fee_data['name']) ? $fee_data['name'] : __('Payment processing fee', 'conditional-extra-fees-woocommerce');

        if ($fee > 0) {
            $fee_arg = array(
                'id' => 'pisol-cefw-gateway-fees-' . $chosen_gateway,
                'name' => $label,
                'amount' => $fee,
                'pi_fees_payment_id' => 'pisol-cefw-gateway-fees-' . $chosen_gateway,
            );
            if(!empty($tax_class)){
                /**
                 * WooCommerce uses '' for standard tax class in fees, while in settings we use 'standard' for better readability, so we need to convert it before applying fee
                 */
                $fee_arg['tax_class'] = $tax_class === 'standard' ? '' : $tax_class;
                $fee_arg['taxable'] = true;
            }else{
                $fee_arg['tax_class'] = '';
                $fee_arg['taxable'] = false;
            }
            $cart->fees_api()->add_fee( $fee_arg );
        }
    }
}

Apply_Payment_Processing_Fee::get_instance();
