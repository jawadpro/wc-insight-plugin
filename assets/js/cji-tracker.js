(function($) {
    'use strict';

    function logEvent(eventType, data) {
        $.post(WCCJI_Settings.ajax_url, {
            action: 'wccji_log_event',
            nonce: WCCJI_Settings.nonce,
            session_id: WCCJI_Settings.session_id,
            event_type: eventType,
            event_data: data ? JSON.stringify(data) : ''
        });
    }

    // When checkout page is ready
    $(document).ready(function() {
        // 1) Checkout viewed
        logEvent('checkout_view');

        // 2) Place order button clicked
        $(document.body).on('click', '#place_order', function() {
            logEvent('place_order_click');
        });
    });

})(jQuery);
