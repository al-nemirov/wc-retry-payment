<?php
/**
 * Plugin Name: WC Retry Payment
 * Description: Генерация одноразовых ссылок для повторной оплаты заказа с возможностью смены ПВЗ
 * Version: 1.0.0
 * Author: Nemirov
 * Requires Plugins: woocommerce
 * Text Domain: wc-retry-payment
 */

defined( 'ABSPATH' ) || exit;

class WC_Retry_Payment {

    const META_TOKEN   = '_retry_token';
    const META_EXPIRY  = '_retry_token_expiry';
    const META_USED    = '_retry_token_used';
    const TOKEN_TTL    = 72 * 3600; // 72 часа

    public function __construct() {
        add_action( 'init', [ $this, 'add_rewrite_rules' ] );
        add_filter( 'query_vars', [ $this, 'add_query_vars' ] );
        add_action( 'template_redirect', [ $this, 'handle_request' ] );

        // Admin metabox
        add_action( 'add_meta_boxes', [ $this, 'register_metabox' ] );
        add_action( 'wp_ajax_wc_retry_generate_token', [ $this, 'ajax_generate_token' ] );

        // Mark token used when payment actually succeeds (not on initiation)
        add_action( 'woocommerce_order_status_changed', [ $this, 'on_order_status_changed' ], 10, 3 );
    }

    // ─── Rewrite ────────────────────────────────────────────

    public function add_rewrite_rules() {
        add_rewrite_rule(
            '^retry-payment/([a-f0-9]{32})/?$',
            'index.php?retry_token=$matches[1]',
            'top'
        );
    }

    public function add_query_vars( $vars ) {
        $vars[] = 'retry_token';
        return $vars;
    }

    // ─── Frontend handler ───────────────────────────────────

    public function handle_request() {
        $token = get_query_var( 'retry_token' );
        if ( ! $token ) {
            return;
        }

        // noindex
        header( 'X-Robots-Tag: noindex, nofollow', true );

        $order = $this->validate_token( $token );

        if ( $_SERVER['REQUEST_METHOD'] === 'POST' && $order ) {
            $this->process_payment_post( $order, $token );
            exit;
        }

        $this->render_page( $order, $token );
        exit;
    }

    // ─── Token validation ───────────────────────────────────

    private function validate_token( $token ) {
        if ( ! preg_match( '/^[a-f0-9]{32}$/', $token ) ) {
            return false;
        }

        $orders = wc_get_orders( [
            'meta_key'   => self::META_TOKEN,
            'meta_value' => $token,
            'limit'      => 1,
        ] );

        if ( empty( $orders ) ) {
            return false;
        }

        $order  = $orders[0];
        $used   = $order->get_meta( self::META_USED );
        $expiry = (int) $order->get_meta( self::META_EXPIRY );

        if ( $used === '1' || $expiry < time() ) {
            return false;
        }

        // Don't allow payment for cancelled/refunded/trashed orders
        $blocked_statuses = [ 'cancelled', 'refunded', 'trash', 'failed' ];
        if ( in_array( $order->get_status(), $blocked_statuses, true ) ) {
            return false;
        }

        return $order;
    }

    // ─── Mark token on successful payment ──────────────────

    public function on_order_status_changed( $order_id, $old_status, $new_status ) {
        $paid_statuses = [ 'processing', 'completed', 'on-hold' ];
        if ( ! in_array( $new_status, $paid_statuses, true ) ) {
            return;
        }
        $order = wc_get_order( $order_id );
        if ( ! $order ) {
            return;
        }
        $token = $order->get_meta( self::META_TOKEN );
        if ( $token && $order->get_meta( self::META_USED ) !== '1' ) {
            $order->update_meta_data( self::META_USED, '1' );
            $order->save();
        }
    }

    // ─── Render frontend page ───────────────────────────────

    private function render_page( $order, $token, $error = '' ) {
        $site_name  = get_bloginfo( 'name' );
        $store_phone = ''; // Телефон магазина для страницы «ссылка истекла»
        // Попытаемся взять из WooCommerce настроек
        if ( function_exists( 'wc_get_page_id' ) ) {
            $store_phone = get_option( 'woocommerce_store_phone', '' );
        }

        // PVZ data
        $pvz_code    = '';
        $pvz_address = '';
        $is_pvz      = false;
        $widget_html = '';

        if ( $order ) {
            $pvz_code    = $order->get_meta( 'yd_code' );
            $pvz_address = $order->get_meta( 'yd_address' );
            $is_pvz      = $this->order_has_pvz( $order );
            if ( $is_pvz ) {
                $widget_html = $this->build_pvz_widget_button( $order );
            }
        }

        ?><!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Оплата заказа — <?php echo esc_html( $site_name ); ?></title>
    <style>
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; background: #f5f5f5; color: #333; line-height: 1.5; }
        .wrap { max-width: 640px; margin: 30px auto; padding: 0 16px; }
        .card { background: #fff; border-radius: 10px; box-shadow: 0 1px 4px rgba(0,0,0,.08); padding: 24px; margin-bottom: 20px; }
        .card h2 { font-size: 18px; margin-bottom: 16px; }
        .header { text-align: center; padding: 20px 0 10px; }
        .header h1 { font-size: 22px; font-weight: 600; }
        .header .order-num { color: #666; font-size: 14px; margin-top: 4px; }

        /* Table */
        .items-table { width: 100%; border-collapse: collapse; font-size: 14px; }
        .items-table th { text-align: left; border-bottom: 2px solid #eee; padding: 8px 4px; font-weight: 600; color: #666; font-size: 12px; text-transform: uppercase; }
        .items-table td { padding: 10px 4px; border-bottom: 1px solid #f0f0f0; }
        .items-table .col-qty { text-align: center; width: 50px; }
        .items-table .col-price { text-align: right; white-space: nowrap; }
        .total-row { display: flex; justify-content: space-between; padding: 14px 0 0; font-size: 18px; font-weight: 700; border-top: 2px solid #333; margin-top: 10px; }

        /* Shipping */
        .shipping-info { font-size: 14px; color: #555; }
        .shipping-info .label { font-weight: 600; color: #333; }
        .pvz-current { margin: 10px 0; padding: 12px; background: #f0fdf4; border: 1px solid #86efac; border-radius: 8px; font-size: 14px; color: #166534; }
        .pvz-current strong { display: block; font-size: 12px; text-transform: uppercase; color: #15803d; margin-bottom: 2px; }

        /* PVZ button */
        .pvz-change-btn { display: inline-block; margin-top: 10px; padding: 10px 20px; background: #2563eb; color: #fff; border-radius: 8px; text-decoration: none; font-size: 14px; font-weight: 500; cursor: pointer; border: none; }
        .pvz-change-btn:hover { background: #1d4ed8; }
        .pvz-new { display: none; margin: 10px 0; padding: 12px; background: #eff6ff; border: 1px solid #93c5fd; border-radius: 8px; font-size: 14px; color: #1e40af; }
        .pvz-new strong { display: block; font-size: 12px; text-transform: uppercase; color: #1d4ed8; margin-bottom: 2px; }

        /* Payment */
        .gateway-list { list-style: none; }
        .gateway-list li { padding: 12px; border: 1px solid #e5e7eb; border-radius: 8px; margin-bottom: 8px; cursor: pointer; transition: border-color .15s; }
        .gateway-list li:hover, .gateway-list li.selected { border-color: #2563eb; background: #eff6ff; }
        .gateway-list label { display: flex; align-items: center; gap: 10px; cursor: pointer; font-size: 15px; }
        .gateway-list input[type=radio] { accent-color: #2563eb; width: 18px; height: 18px; }

        /* Submit */
        .submit-btn { display: block; width: 100%; padding: 16px; background: #16a34a; color: #fff; border: none; border-radius: 10px; font-size: 17px; font-weight: 600; cursor: pointer; margin-top: 6px; }
        .submit-btn:hover { background: #15803d; }
        .submit-btn:disabled { background: #9ca3af; cursor: not-allowed; }

        /* Error / invalid */
        .error-msg { background: #fef2f2; border: 1px solid #fca5a5; color: #991b1b; padding: 12px; border-radius: 8px; margin-bottom: 16px; font-size: 14px; }
        .invalid-page { text-align: center; padding: 60px 20px; }
        .invalid-page h1 { font-size: 24px; margin-bottom: 10px; }
        .invalid-page p { color: #666; }
    </style>
</head>
<body>
<div class="wrap">
<?php if ( ! $order ) : ?>
    <div class="card invalid-page">
        <h1>Ссылка недействительна</h1>
        <p>Срок действия ссылки истёк, или заказ уже оплачен.</p>
        <p style="margin-top: 16px; font-size: 14px;">Если у вас остались вопросы — свяжитесь с нами<?php
            if ( $store_phone ) { echo ': <strong>' . esc_html( $store_phone ) . '</strong>'; }
        ?>.</p>
    </div>
<?php else : ?>
    <div class="header">
        <h1><?php echo esc_html( $site_name ); ?></h1>
        <div class="order-num">Заказ #<?php echo esc_html( $order->get_order_number() ); ?></div>
    </div>

    <!-- Customer info — чтобы клиент убедился что это его заказ -->
    <div class="card" style="padding: 16px 20px;">
        <div style="font-size:14px; color:#555;">
            <?php
            $name = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
            if ( $name ) echo '<div><strong>' . esc_html( $name ) . '</strong></div>';
            $phone = $order->get_billing_phone();
            if ( $phone ) echo '<div>' . esc_html( $phone ) . '</div>';
            $email = $order->get_billing_email();
            if ( $email ) echo '<div style="color:#888;">' . esc_html( $email ) . '</div>';
            ?>
        </div>
    </div>

    <?php if ( $error ) : ?>
        <div class="error-msg"><?php echo esc_html( $error ); ?></div>
    <?php endif; ?>

    <form method="post" id="retry-form">
        <?php wp_nonce_field( 'wc_retry_pay_' . $token, '_retrynonce' ); ?>
        <input type="hidden" name="retry_token" value="<?php echo esc_attr( $token ); ?>">
        <input type="hidden" name="order_id" value="<?php echo esc_attr( $order->get_id() ); ?>">

        <!-- Hidden fields for YD widget -->
        <input type="hidden" name="new_pvz_code" id="new_pvz_code" value="">
        <input type="hidden" name="new_pvz_address" id="new_pvz_address" value="">
        <input type="hidden" id="billing_city" value="<?php echo esc_attr( $order->get_billing_city() ); ?>">

        <!-- Order items -->
        <div class="card">
            <h2>Состав заказа</h2>
            <table class="items-table">
                <thead>
                    <tr>
                        <th>Товар</th>
                        <th class="col-qty">Кол-во</th>
                        <th class="col-price">Сумма</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ( $order->get_items() as $item ) : ?>
                    <tr>
                        <td><?php echo esc_html( $item->get_name() ); ?></td>
                        <td class="col-qty"><?php echo esc_html( $item->get_quantity() ); ?></td>
                        <td class="col-price"><?php echo wc_price( $item->get_total() ); ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>

            <?php
            // Shipping line
            foreach ( $order->get_items( 'shipping' ) as $ship_item ) :
                $ship_total = (float) $ship_item->get_total();
            ?>
            <div class="shipping-info" style="margin-top: 12px;">
                <span class="label">Доставка:</span> <?php echo esc_html( $ship_item->get_name() ); ?>
                <?php if ( $ship_total > 0 ) : ?>
                    — <?php echo wc_price( $ship_total ); ?>
                <?php else : ?>
                    — бесплатно
                <?php endif; ?>
            </div>
            <?php endforeach; ?>

            <div class="total-row">
                <span>Итого</span>
                <span><?php echo $order->get_formatted_order_total(); ?></span>
            </div>
        </div>

        <!-- PVZ section -->
        <?php if ( $is_pvz ) : ?>
        <div class="card">
            <h2>Пункт выдачи</h2>
            <?php if ( $pvz_address ) : ?>
                <div class="pvz-current" id="pvz-current">
                    <strong>Текущий ПВЗ</strong>
                    <?php echo esc_html( $pvz_address ); ?>
                </div>
            <?php endif; ?>

            <div class="pvz-new" id="pvz-new">
                <strong>Новый ПВЗ</strong>
                <span id="pvz-new-text"></span>
            </div>

            <?php echo $widget_html; ?>
        </div>
        <?php endif; ?>

        <!-- Payment method -->
        <div class="card">
            <h2>Способ оплаты</h2>
            <ul class="gateway-list">
            <?php
            $gateways       = WC()->payment_gateways()->payment_gateways();
            $current_method = $order->get_payment_method();
            $first          = true;
            // Only online payment — no COD, bank transfer, cheque
            $offline_gateways = [ 'cod', 'bacs', 'cheque' ];
            foreach ( $gateways as $gw_id => $gw ) :
                if ( $gw->enabled !== 'yes' ) continue;
                if ( in_array( $gw_id, $offline_gateways, true ) ) continue;
                $checked = ( $gw_id === $current_method || ( ! $current_method && $first ) ) ? 'checked' : '';
                $first   = false;
            ?>
                <li class="<?php echo $checked ? 'selected' : ''; ?>">
                    <label>
                        <input type="radio" name="payment_method" value="<?php echo esc_attr( $gw_id ); ?>" <?php echo $checked; ?>>
                        <?php echo esc_html( $gw->get_title() ); ?>
                    </label>
                </li>
            <?php endforeach; ?>
            </ul>
        </div>

        <!-- Submit -->
        <button type="submit" class="submit-btn" id="pay-btn">Оплатить <?php echo $order->get_formatted_order_total(); ?></button>
    </form>

    <?php if ( $is_pvz ) : ?>
    <?php
        // Enqueue YD scripts
        $yd_plugin_file = WP_PLUGIN_DIR . '/yandex-dostavka/yandex-dostavka.php';
        $yd_js_base     = plugins_url( 'js/', $yd_plugin_file );
        $yd_ver         = filemtime( WP_PLUGIN_DIR . '/yandex-dostavka/js/yandex-dostavka.js' ) ?: '1.0';
    ?>
    <script src="<?php echo includes_url( 'js/jquery/jquery.min.js' ); ?>"></script>
    <script>
        window.wp_data = {
            ajax_url: '<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>',
            yd_nonce: '<?php echo esc_attr( wp_create_nonce( 'yd_update' ) ); ?>'
        };
        // Callback when PVZ is selected by the widget
        window.updateYdAddress = function(address) {
            document.getElementById('new_pvz_address').value = address;
            var codeEl = typeof ydWidgetPointCode !== 'undefined' ? ydWidgetPointCode : '';
            document.getElementById('new_pvz_code').value = codeEl;
            document.getElementById('pvz-new-text').textContent = address;
            document.getElementById('pvz-new').style.display = 'block';
        };
    </script>
    <script src="<?php echo esc_url( $yd_js_base . 'yd-pvz-widget.js?v=' . $yd_ver ); ?>"></script>
    <script src="<?php echo esc_url( $yd_js_base . 'yandex-dostavka.js?v=' . $yd_ver ); ?>"></script>
    <?php endif; ?>

    <script>
    (function() {
        // Radio button selection UI
        document.querySelectorAll('.gateway-list li').forEach(function(li) {
            li.addEventListener('click', function() {
                document.querySelectorAll('.gateway-list li').forEach(function(el) { el.classList.remove('selected'); });
                li.classList.add('selected');
                li.querySelector('input[type=radio]').checked = true;
            });
        });

        // Prevent double submit
        document.getElementById('retry-form').addEventListener('submit', function() {
            var btn = document.getElementById('pay-btn');
            btn.disabled = true;
            btn.textContent = 'Обработка...';
        });
    })();
    </script>

<?php endif; ?>
</div>
</body>
</html>
        <?php
    }

    // ─── Process POST ───────────────────────────────────────

    private function process_payment_post( $order, $token ) {
        // Verify nonce
        if ( ! wp_verify_nonce( $_POST['_retrynonce'] ?? '', 'wc_retry_pay_' . $token ) ) {
            $this->render_page( $order, $token, 'Ошибка безопасности. Обновите страницу и попробуйте снова.' );
            return;
        }

        // Validate token again
        $check = $this->validate_token( $token );
        if ( ! $check || $check->get_id() !== $order->get_id() ) {
            $this->render_page( false, $token );
            return;
        }

        // Update PVZ if changed
        $new_pvz_code    = sanitize_text_field( $_POST['new_pvz_code'] ?? '' );
        $new_pvz_address = sanitize_text_field( $_POST['new_pvz_address'] ?? '' );
        if ( $new_pvz_code ) {
            $order->update_meta_data( 'yd_code', $new_pvz_code );
            $order->update_meta_data( 'yd_address', $new_pvz_address );
            // Set cookies for YD compatibility
            setcookie( 'yd_pvz_code', $new_pvz_code, time() + 86400, '/' );
            setcookie( 'yd_pvz_address', $new_pvz_address, time() + 86400, '/' );
        }

        // Set payment method
        $gateway_id = sanitize_text_field( $_POST['payment_method'] ?? '' );
        $gateways   = WC()->payment_gateways()->payment_gateways();

        $offline_gateways = [ 'cod', 'bacs', 'cheque' ];
        if ( ! isset( $gateways[ $gateway_id ] ) || $gateways[ $gateway_id ]->enabled !== 'yes' || in_array( $gateway_id, $offline_gateways, true ) ) {
            $this->render_page( $order, $token, 'Выбранный способ оплаты недоступен.' );
            return;
        }

        $gateway = $gateways[ $gateway_id ];
        $order->set_payment_method( $gateway_id );
        $order->set_payment_method_title( $gateway->get_title() );

        // Audit trail
        $note_parts = [ 'Клиент инициировал оплату через ссылку повторной оплаты.' ];
        $note_parts[] = 'Способ оплаты: ' . $gateway->get_title();
        if ( $new_pvz_code ) {
            $note_parts[] = 'ПВЗ изменён на: ' . $new_pvz_address;
        }
        $order->add_order_note( implode( ' ', $note_parts ) );

        $order->save();

        // Token will be marked as used automatically when order status changes
        // to processing/completed/on-hold (see on_order_status_changed hook).
        // This way if payment fails at ЮKassa, the customer can retry.

        // Process payment via WC gateway
        try {
            $result = $gateway->process_payment( $order->get_id() );

            if ( isset( $result['result'] ) && $result['result'] === 'success' && ! empty( $result['redirect'] ) ) {
                wp_redirect( $result['redirect'] );
                exit;
            }

            $this->render_page( $order, $token, 'Не удалось инициировать оплату. Попробуйте ещё раз или выберите другой способ оплаты.' );

        } catch ( \Exception $e ) {
            error_log( 'WC Retry Payment error for order #' . $order->get_id() . ': ' . $e->getMessage() );
            $this->render_page( $order, $token, 'Произошла ошибка при создании платежа. Попробуйте ещё раз или выберите другой способ оплаты.' );
        }
    }

    // ─── PVZ helpers ────────────────────────────────────────

    private function order_has_pvz( $order ) {
        foreach ( $order->get_items( 'shipping' ) as $item ) {
            $method_id = $item->get_method_id();
            if ( strpos( $method_id, 'yd_self' ) !== false ) {
                return true;
            }
        }
        return false;
    }

    private function build_pvz_widget_button( $order ) {
        if ( ! function_exists( 'bxbGetShippingData' ) || ! function_exists( 'getReceptionPointCodeByName' ) ) {
            return '<p style="color:#999; font-size:13px;">Плагин Яндекс Доставки не активен.</p>';
        }

        $ship_data = bxbGetShippingData( $order );
        if ( empty( $ship_data ) || ! isset( $ship_data['object'] ) ) {
            return '';
        }

        $method    = $ship_data['object'];
        $method_id = $ship_data['method_id'];
        $api_url   = $method->get_option( 'api_url' );
        $reception = $method->get_option( 'reception_point' );
        $target    = getReceptionPointCodeByName( $reception );

        // Calculate package dims from order items
        $products = [];
        foreach ( $order->get_items() as $item ) {
            $product = $item->get_product();
            if ( ! $product || $product->is_virtual() || $product->is_downloadable() ) {
                continue;
            }
            $products[] = [
                'product'      => $product,
                'quantity'     => (int) $item->get_quantity(),
                'variation_id' => $item->get_variation_id(),
            ];
        }

        $dims = function_exists( 'yd_calculate_package_dims' )
            ? yd_calculate_package_dims( $products, [
                'default_weight'           => (float) $method->get_option( 'default_weight' ),
                'default_height'           => (int) $method->get_option( 'default_height' ),
                'default_depth'            => (int) $method->get_option( 'default_depth' ),
                'default_width'            => (int) $method->get_option( 'default_width' ),
                'apply_default_dimensions' => (int) $method->get_option( 'apply_default_dimensions' ),
            ] )
            : [ 'weight' => 1000, 'height' => 10, 'depth' => 10, 'width' => 10 ];

        if ( ! $dims ) {
            $dims = [ 'weight' => 1000, 'height' => 10, 'depth' => 10, 'width' => 10 ];
        }

        $order_total = $order->get_total();
        // Always 0 — retry page is online payment only, never COD
        $payment_sum = 0;
        $surch       = $method->get_option( 'surch' ) !== '' ? (int) $method->get_option( 'surch' ) : 1;

        $city  = $order->get_billing_city() ?: $order->get_shipping_city();
        $state = $order->get_billing_state() ?: $order->get_shipping_state();
        $city  = str_replace( [ 'Ё', 'Г ', 'АЛМАТЫ' ], [ 'Е', '', 'АЛМА-АТА' ], mb_strtoupper( $city ) );

        return '<a class="pvz-change-btn bxbbutton" href="#"
            data-yandex-dostavka-open="true"
            data-method="' . esc_attr( $method_id ) . '"
            data-yandex-dostavka-target-start="' . esc_attr( $target ) . '"
            data-yandex-dostavka-token=""
            data-yandex-dostavka-city="' . esc_attr( trim( $state . ' ' . $city ) ) . '"
            data-yandex-dostavka-weight="' . esc_attr( $dims['weight'] ) . '"
            data-surch="' . esc_attr( $surch ) . '"
            data-paymentsum="' . esc_attr( $payment_sum ) . '"
            data-ordersum="' . esc_attr( $order_total ) . '"
            data-height="' . esc_attr( $dims['height'] ) . '"
            data-width="' . esc_attr( $dims['width'] ) . '"
            data-depth="' . esc_attr( $dims['depth'] ) . '"
            data-api-url="' . esc_attr( $api_url ) . '"
        >Сменить пункт выдачи</a>';
    }

    // ─── Admin metabox ──────────────────────────────────────

    public function register_metabox() {
        $screens = [ 'shop_order', 'woocommerce_page_wc-orders' ];
        foreach ( $screens as $screen ) {
            add_meta_box(
                'wc_retry_payment',
                'Ссылка повторной оплаты',
                [ $this, 'render_metabox' ],
                $screen,
                'side',
                'default'
            );
        }
    }

    public function render_metabox( $post_or_order ) {
        // HPOS compatibility: get order object
        if ( $post_or_order instanceof WC_Order ) {
            $order = $post_or_order;
        } elseif ( $post_or_order instanceof WP_Post ) {
            $order = wc_get_order( $post_or_order->ID );
        } else {
            $order = wc_get_order( $post_or_order );
        }

        if ( ! $order ) {
            echo '<p>Заказ не найден.</p>';
            return;
        }

        $token  = $order->get_meta( self::META_TOKEN );
        $expiry = (int) $order->get_meta( self::META_EXPIRY );
        $used   = $order->get_meta( self::META_USED );

        $is_valid = $token && $expiry > time() && $used !== '1';
        $url      = $is_valid ? site_url( '/retry-payment/' . $token . '/' ) : '';

        // Check if order is already paid
        $paid_statuses = [ 'processing', 'completed' ];
        $is_paid       = in_array( $order->get_status(), $paid_statuses, true );

        wp_nonce_field( 'wc_retry_metabox', '_retry_metabox_nonce' );
        ?>
        <div id="retry-link-box">
            <?php if ( $is_paid ) : ?>
                <p style="font-size:12px; color:#2e7d32; margin-bottom:6px;">
                    <span class="dashicons dashicons-yes-alt" style="color:#2e7d32;"></span>
                    Заказ уже оплачен. Ссылка не нужна.
                </p>
                <button type="button" class="button" onclick="if(confirm('Заказ уже оплачен. Точно создать ссылку?')) wcRetryGenerate(<?php echo $order->get_id(); ?>)">Всё равно создать</button>
            <?php elseif ( $is_valid ) : ?>
                <p style="font-size:12px; color:#666; margin-bottom:6px;">Отправьте эту ссылку клиенту:</p>
                <div style="margin-bottom: 10px;">
                    <input type="text" id="retry-url" value="<?php echo esc_url( $url ); ?>" readonly
                        style="width:100%; font-size:12px; padding:6px; background:#f9f9f9; border:1px solid #ddd; border-radius:4px;" onclick="this.select();">
                </div>
                <p style="font-size:11px; color:#999; margin-bottom:10px;">
                    Действует до <?php echo date_i18n( 'd.m.Y H:i', $expiry ); ?>
                </p>
                <button type="button" class="button button-primary" onclick="wcRetryCopy()" style="margin-right:6px;">
                    <span class="dashicons dashicons-clipboard" style="vertical-align:middle; margin-top:-2px;"></span> Копировать
                </button>
                <button type="button" class="button" onclick="if(confirm('Старая ссылка перестанет работать. Создать новую?')) wcRetryGenerate(<?php echo $order->get_id(); ?>)">Новая ссылка</button>
            <?php else : ?>
                <?php if ( $token && $used === '1' ) : ?>
                    <p style="font-size:12px; color:#2e7d32; margin-bottom:10px;">
                        <span class="dashicons dashicons-yes-alt" style="color:#2e7d32;"></span>
                        Клиент оплатил по ссылке.
                    </p>
                <?php elseif ( $token && $expiry <= time() ) : ?>
                    <p style="font-size:12px; color:#d63638; margin-bottom:10px;">Ссылка истекла.</p>
                <?php endif; ?>
                <button type="button" class="button button-primary" onclick="wcRetryGenerate(<?php echo $order->get_id(); ?>)">
                    <span class="dashicons dashicons-admin-links" style="vertical-align:middle; margin-top:-2px;"></span> Создать ссылку для оплаты
                </button>
            <?php endif; ?>
        </div>

        <script>
        function wcRetryCopy() {
            var input = document.getElementById('retry-url');
            if (!input) return;
            navigator.clipboard.writeText(input.value).then(function() {
                var btn = document.querySelector('[onclick*="wcRetryCopy"]');
                if (!btn) return;
                var orig = btn.innerHTML;
                btn.innerHTML = '\u2714 \u0421\u043a\u043e\u043f\u0438\u0440\u043e\u0432\u0430\u043d\u043e!';
                setTimeout(function() { btn.innerHTML = orig; }, 2000);
            });
        }
        function wcRetryGenerate(orderId) {
            var box = document.getElementById('retry-link-box');
            box.innerHTML = '<p>Генерация...</p>';
            var data = new FormData();
            data.append('action', 'wc_retry_generate_token');
            data.append('order_id', orderId);
            data.append('_retry_metabox_nonce', document.getElementById('_retry_metabox_nonce').value);
            fetch(ajaxurl, { method: 'POST', body: data })
                .then(function(r) { return r.json(); })
                .then(function(resp) {
                    if (resp.success) {
                        box.innerHTML =
                            '<p style="font-size:12px;color:#666;margin-bottom:6px;">Отправьте эту ссылку клиенту:</p>' +
                            '<div style="margin-bottom:10px;"><input type="text" id="retry-url" value="' + resp.data.url + '" readonly style="width:100%;font-size:12px;padding:6px;background:#f9f9f9;border:1px solid #ddd;border-radius:4px;" onclick="this.select();"></div>' +
                            '<p style="font-size:11px;color:#999;margin-bottom:10px;">Действует до ' + resp.data.expiry + '</p>' +
                            '<button type="button" class="button button-primary" onclick="wcRetryCopy()" style="margin-right:6px;"><span class="dashicons dashicons-clipboard" style="vertical-align:middle;margin-top:-2px;"></span> Копировать</button>' +
                            '<button type="button" class="button" onclick="if(confirm(\'Старая ссылка перестанет работать. Создать новую?\')) wcRetryGenerate(' + orderId + ')">Новая ссылка</button>';
                    } else {
                        box.innerHTML = '<p style="color:#d63638;">' + (resp.data || 'Ошибка') + '</p>';
                    }
                });
        }
        </script>
        <?php
    }

    public function ajax_generate_token() {
        check_ajax_referer( 'wc_retry_metabox', '_retry_metabox_nonce' );

        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( 'Недостаточно прав.' );
        }

        $order_id = (int) ( $_POST['order_id'] ?? 0 );
        $order    = wc_get_order( $order_id );
        if ( ! $order ) {
            wp_send_json_error( 'Заказ не найден.' );
        }

        $token  = bin2hex( random_bytes( 16 ) );
        $expiry = time() + self::TOKEN_TTL;

        $order->update_meta_data( self::META_TOKEN, $token );
        $order->update_meta_data( self::META_EXPIRY, $expiry );
        $order->update_meta_data( self::META_USED, '' );
        $order->save();

        $user = wp_get_current_user();
        $order->add_order_note(
            sprintf( 'Создана ссылка повторной оплаты (действует до %s). Создал: %s',
                date_i18n( 'd.m.Y H:i', $expiry ),
                $user->display_name ?: $user->user_login
            )
        );

        wp_send_json_success( [
            'url'    => site_url( '/retry-payment/' . $token . '/' ),
            'expiry' => date_i18n( 'd.m.Y H:i', $expiry ),
        ] );
    }
}

// ─── Init ───────────────────────────────────────────────────

add_action( 'plugins_loaded', function() {
    if ( ! class_exists( 'WooCommerce' ) ) {
        return;
    }
    new WC_Retry_Payment();
} );

// Flush rewrite rules on activation/deactivation
register_activation_hook( __FILE__, function() {
    ( new WC_Retry_Payment() )->add_rewrite_rules();
    flush_rewrite_rules();
} );

register_deactivation_hook( __FILE__, function() {
    flush_rewrite_rules();
} );
