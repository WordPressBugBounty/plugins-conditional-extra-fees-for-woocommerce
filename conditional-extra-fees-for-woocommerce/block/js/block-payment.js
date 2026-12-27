/**
 * when the block loads set-active-payment-method is not called by WooCommerce core so we have added this to call that hook so that we can set the payment method in the backend on loading
 */
/*
document.addEventListener('DOMContentLoaded', function () {
    const store = wp.data.select( wc.wcBlocksData.PAYMENT_STORE_KEY );
    var payment_method = store.getActivePaymentMethod();
    var data = { 'value': payment_method };
    wp.hooks.doAction('pisol_initial_checkout_load', data);
});
*/
/*
// this method causes issue in firefox with caching turned on so we got the below method 
wp.hooks.addAction('experimental__woocommerce_blocks-checkout-render-checkout-form', 'woocommerce-block-checkout', () => {
	const payment_method = wp.data.select(wc.wcBlocksData.PAYMENT_STORE_KEY).getActivePaymentMethod();
    console.log('payment_method', payment_method);
	var data = { 'value': payment_method };
    wp.hooks.doAction('pisol_initial_checkout_load', data);
});
*/
(function () {
    let sent = false;

    function sendInitial() {
        if (sent) return;

        const store = wp.data.select(wc.wcBlocksData.PAYMENT_STORE_KEY);
        const method = store && store.getActivePaymentMethod();
        if (!method) return;

        sent = true;
        pisol_set_payment_method(method);
    }

    wp.data.subscribe(sendInitial);
    sendInitial(); // handles an already selected gateway
})();



/**
 * this reads the hook of set-active-payment-method and then update the payment method in the backend
 */
wp.hooks.addAction('experimental__woocommerce_blocks-checkout-set-active-payment-method', 'woocommerce-block-checkout', (data) => {
    if(!pisol_cefw_payment_block.payment_change_trigger) return;

    let payment_method = '';
    if(data.value){
       payment_method = data.value;
    }else{
       payment_method = data.paymentMethodSlug;
    }
    pisol_set_payment_method(payment_method);
}); 

wp.hooks.addAction('pisol_initial_checkout_load', 'woocommerce-block-checkout', (data) => {
    pisol_set_payment_method(data.value);
});

function pisol_set_payment_method(payment_method){
    if (typeof payment_method == 'undefined') return;
    if (payment_method == '') return;
    var data = { payment_method: payment_method };
    document.body.classList.add('pi-cefw-processing');
    wc.blocksCheckout.extensionCartUpdate({
        namespace: 'pisol_set_payment_method',
        data: data
    }).then(() => {
        document.body.classList.remove('pi-cefw-processing');
    });
}

