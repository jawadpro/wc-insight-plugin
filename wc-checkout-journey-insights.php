<?php
/**
 * Plugin Name: Checkout Journey Insights for WooCommerce
 * Description: Track key checkout events and see a simple funnel report inside WordPress admin.
 * Version: 1.0.0
 * Author: Jawad Ilyas
 * Text Domain: wc-checkout-journey-insights
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class WC_Checkout_Journey_Insights {

    private static $instance = null;
    private $table_name;

    public static function instance() {
        if ( self::$instance === null ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        global $wpdb;
        $this->table_name = $wpdb->prefix . 'wc_cji_events';

        // Activation
        register_activation_hook( __FILE__, array( $this, 'activate' ) );

        // Hooks
        add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_scripts' ) );
        add_action( 'woocommerce_thankyou', array( $this, 'log_order_received_event' ), 10, 1 );

        // AJAX endpoints
        add_action( 'wp_ajax_wccji_log_event', array( $this, 'ajax_log_event' ) );
        add_action( 'wp_ajax_nopriv_wccji_log_event', array( $this, 'ajax_log_event' ) );

        // Admin
        add_action( 'admin_menu', array( $this, 'register_admin_page' ) );
    }

    /**
     * Plugin activation callback - create custom table.
     */
    public function activate() {
        global $wpdb;

        $charset_collate = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE {$this->table_name} (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            session_id VARCHAR(64) NOT NULL,
            user_id BIGINT(20) UNSIGNED DEFAULT 0,
            ip_address VARCHAR(45) DEFAULT '' NOT NULL,
            event_type VARCHAR(50) NOT NULL,
            event_data LONGTEXT NULL,
            created_at DATETIME NOT NULL,
            PRIMARY KEY  (id),
            KEY event_type (event_type),
            KEY created_at (created_at)
        ) $charset_collate;";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta( $sql );
    }

    /**
     * Enqueue tracking script on checkout page only.
     */
    public function enqueue_scripts() {
        if ( ! function_exists( 'is_checkout' ) || ! is_checkout() ) {
            return;
        }

        wp_register_script(
            'wccji-tracker',
            plugins_url( 'assets/js/cji-tracker.js', __FILE__ ),
            array( 'jquery' ),
            '1.0.0',
            true
        );

        $session_id = $this->get_session_id();

        wp_localize_script( 'wccji-tracker', 'WCCJI_Settings', array(
            'ajax_url'   => admin_url( 'admin-ajax.php' ),
            'nonce'      => wp_create_nonce( 'wccji_log_event' ),
            'session_id' => $session_id,
        ) );

        wp_enqueue_script( 'wccji-tracker' );
    }

    /**
     * Generate or get session ID stored in a cookie.
     */
    private function get_session_id() {
        $cookie_name = 'wccji_session';
        if ( ! empty( $_COOKIE[ $cookie_name ] ) ) {
            return sanitize_text_field( wp_unslash( $_COOKIE[ $cookie_name ] ) );
        }

        $session_id = wp_generate_uuid4();
        setcookie( $cookie_name, $session_id, time() + DAY_IN_SECONDS, COOKIEPATH, COOKIE_DOMAIN );

        return $session_id;
    }

    /**
     * AJAX: Log event.
     */
    public function ajax_log_event() {
        check_ajax_referer( 'wccji_log_event', 'nonce' );

        $event_type  = isset( $_POST['event_type'] ) ? sanitize_text_field( wp_unslash( $_POST['event_type'] ) ) : '';
        $session_id  = isset( $_POST['session_id'] ) ? sanitize_text_field( wp_unslash( $_POST['session_id'] ) ) : '';
        $event_data  = isset( $_POST['event_data'] ) ? wp_kses_post( wp_unslash( $_POST['event_data'] ) ) : '';

        if ( empty( $event_type ) || empty( $session_id ) ) {
            wp_send_json_error( array( 'message' => 'Missing event data.' ), 400 );
        }

        $this->insert_event( $session_id, $event_type, $event_data );

        wp_send_json_success();
    }

    /**
     * Log order received (thank you page) event on server side.
     */
    public function log_order_received_event( $order_id ) {
        if ( empty( $order_id ) ) {
            return;
        }

        $session_id = $this->get_session_id();
        $data = array(
            'order_id' => (int) $order_id,
        );

        $this->insert_event( $session_id, 'order_received', wp_json_encode( $data ) );
    }

    /**
     * Insert event into DB.
     */
    private function insert_event( $session_id, $event_type, $event_data = '' ) {
        global $wpdb;

        $user_id  = get_current_user_id();
        $ip       = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
        $now      = current_time( 'mysql' );

        $wpdb->insert(
            $this->table_name,
            array(
                'session_id'  => $session_id,
                'user_id'     => $user_id,
                'ip_address'  => $ip,
                'event_type'  => $event_type,
                'event_data'  => $event_data,
                'created_at'  => $now,
            ),
            array(
                '%s',
                '%d',
                '%s',
                '%s',
                '%s',
                '%s',
            )
        );
    }

    /**
     * Admin menu.
     */
    public function register_admin_page() {
        add_menu_page(
            __( 'Checkout Insights', 'wc-checkout-journey-insights' ),
            __( 'Checkout Insights', 'wc-checkout-journey-insights' ),
            'manage_woocommerce',
            'wc-checkout-journey-insights',
            array( $this, 'render_admin_page' ),
            'dashicons-chart-area',
            56
        );
    }

    /**
     * Render the main report page.
     */
    public function render_admin_page() {
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            return;
        }

        global $wpdb;

        $total_checkout_views  = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$this->table_name} WHERE event_type = %s",
            'checkout_view'
        ) );

        $total_place_clicks    = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$this->table_name} WHERE event_type = %s",
            'place_order_click'
        ) );

        $total_order_received  = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$this->table_name} WHERE event_type = %s",
            'order_received'
        ) );

        $step1_to_step2 = $total_checkout_views > 0 ? round( ( $total_place_clicks / $total_checkout_views ) * 100, 1 ) : 0;
        $step2_to_step3 = $total_place_clicks > 0 ? round( ( $total_order_received / $total_place_clicks ) * 100, 1 ) : 0;
        $step1_to_step3 = $total_checkout_views > 0 ? round( ( $total_order_received / $total_checkout_views ) * 100, 1 ) : 0;

        ?>
        <div class="wrap">
            <h1><?php esc_html_e( 'Checkout Journey Insights', 'wc-checkout-journey-insights' ); ?></h1>
            <p>Simple funnel view of your WooCommerce checkout performance.</p>

            <h2>Funnel Overview (All Time)</h2>
            <table class="widefat striped" style="max-width:600px;">
                <thead>
                    <tr>
                        <th>Step</th>
                        <th>Event</th>
                        <th>Count</th>
                        <th>Conversion</th>
                    </tr>
                </thead>
                <tbody>
                    <tr>
                        <td>1</td>
                        <td>Checkout Viewed</td>
                        <td><?php echo esc_html( $total_checkout_views ); ?></td>
                        <td>—</td>
                    </tr>
                    <tr>
                        <td>2</td>
                        <td>Place Order Clicked</td>
                        <td><?php echo esc_html( $total_place_clicks ); ?></td>
                        <td><?php echo esc_html( $step1_to_step2 ); ?>%</td>
                    </tr>
                    <tr>
                        <td>3</td>
                        <td>Order Completed</td>
                        <td><?php echo esc_html( $total_order_received ); ?></td>
                        <td><?php echo esc_html( $step2_to_step3 ); ?>%</td>
                    </tr>
                </tbody>
                <tfoot>
                    <tr>
                        <th colspan="3">Total Checkout → Order Conversion</th>
                        <th><?php echo esc_html( $step1_to_step3 ); ?>%</th>
                    </tr>
                </tfoot>
            </table>

            <p style="margin-top:20px; color:#555;">
                Tip: Use this data to experiment with different checkout layouts, fewer fields, or better trust elements.
            </p>
        </div>
        <?php
    }
}

WC_Checkout_Journey_Insights::instance();
