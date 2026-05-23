<?php
/*
Plugin Name: Netfie Order Notifier
Description: Sends latest WooCommerce order data to the Admin Flutter app via REST API and sends new order email notifications with full order and customer details when an order goes to Processing.
Version: 2.1
Author: Netfie
*/

if (!defined('ABSPATH')) {
    exit;
}

// ==========================================
// 1. REST API
// ==========================================

add_action('rest_api_init', function () {
    register_rest_route('ichamoti/v1', '/latest-order', array(
        'methods' => 'GET',
        'callback' => 'ichamoti_get_latest_order',
        'permission_callback' => '__return_true',
    ));
});

function ichamoti_get_latest_order(WP_REST_Request $request)
{
    if (!class_exists('WooCommerce')) {
        return new WP_REST_Response(array('error' => 'WooCommerce not active'), 500);
    }

    $query = new WC_Order_Query(array(
        'limit'   => 1,
        'orderby' => 'date',
        'order'   => 'DESC',
        'status'  => array('pending', 'processing', 'on-hold'),
    ));

    $orders = $query->get_orders();

    if (empty($orders)) {
        return new WP_REST_Response(array('order_id' => 0), 200);
    }

    $order = $orders[0];

    $items = array();
    foreach ($order->get_items() as $item) {
        $qty     = $item->get_quantity();
        $name    = $item->get_name();
        $items[] = $name . ' x ' . $qty;
    }

    $fname = $order->get_billing_first_name();
    $lname = $order->get_billing_last_name();
    $phone = $order->get_billing_phone();
    $total = $order->get_total();
    $status = $order->get_status();
    
    $date_created = $order->get_date_created();
    $date = $date_created ? $date_created->date('Y-m-d H:i:s') : '';
    
    $oid = $order->get_id();
    $cname = trim($fname . ' ' . $lname);

    $data = array(
        'order_id'      => $oid,
        'customer_name' => $cname,
        'phone'         => $phone,
        'total'         => $total,
        'items'         => $items,
        'status'        => $status,
        'date'          => $date,
    );

    return new WP_REST_Response($data, 200);
}

// ==========================================
// 2. Plugin Settings Page
// ==========================================

add_action('admin_menu', 'netfie_notifier_menu');
function netfie_notifier_menu()
{
    add_options_page(
        'Netfie Notifier Settings',
        'Netfie Notifier',
        'manage_options',
        'netfie-notifier-settings',
        'netfie_notifier_settings_page'
    );
}

add_action('admin_init', 'netfie_notifier_register_settings');
function netfie_notifier_register_settings()
{
    register_setting('netfie_notifier_options_group', 'netfie_admin_notification_email', 'sanitize_text_field');
}

function netfie_notifier_settings_page()
{
    ?>
    <div class="wrap">
        <h2>Netfie Order Notifier Settings</h2>
        <form method="post" action="options.php">
            <?php settings_fields('netfie_notifier_options_group'); ?>
            <table class="form-table">
                <tr valign="top">
                    <th scope="row">Admin Email Address<br><small>(To receive "Processing" order notifications.<br>Separate multiple emails with a comma.)</small></th>
                    <td>
                        <input type="text" name="netfie_admin_notification_email"
                            value="<?php echo esc_attr(get_option('netfie_admin_notification_email')); ?>"
                            class="regular-text" style="width: 400px;" placeholder="admin@example.com, manager@example.com" />
                    </td>
                </tr>
            </table>
            <?php submit_button('Save Email'); ?>
        </form>
    </div>
    <?php
}

// ==========================================
// 3. Email Hooks & Logic (Triggered on "Processing")
// ==========================================

add_action('woocommerce_order_status_processing', 'netfie_send_admin_order_email', 10, 1);

function netfie_send_admin_order_email($order_id)
{
    $order = wc_get_order($order_id);
    if (!$order) return;

    // Guard: ensure items exist
    $items = $order->get_items();
    if (empty($items)) return;

    // Guard: prevent duplicate emails
    if ($order->get_meta('_netfie_admin_email_sent') === 'yes') return;
    
    // Mark as sent
    $order->update_meta_data('_netfie_admin_email_sent', 'yes');
    $order->save_meta_data();

    // Get email setting
    $admin_email = get_option('netfie_admin_notification_email');
    if (empty($admin_email)) return;

    $to = array_filter(array_map('trim', explode(',', $admin_email)));
    if (empty($to)) return;

    // Sender details
    $sitename   = wp_specialchars_decode(get_option('blogname'), ENT_QUOTES);
    $parsed_url = parse_url(home_url());
    $domain     = isset($parsed_url['host']) ? $parsed_url['host'] : 'example.com';
    $domain     = preg_replace('/^www\./', '', $domain);
    $from_email = 'noreply@' . $domain;

    $status  = $order->get_status();
    $subject = 'New Order Processing - #' . $order_id;

    // Client Details
    $fname = $order->get_billing_first_name();
    $lname = $order->get_billing_last_name();
    $phone = $order->get_billing_phone();
    $cname = trim($fname . ' ' . $lname);
    if(empty($cname)) $cname = 'Guest';

    // Get Address (Prefers Shipping, falls back to Billing)
    $shipping_address = $order->get_formatted_shipping_address();
    $billing_address  = $order->get_formatted_billing_address();
    $client_address   = $shipping_address ? $shipping_address : $billing_address;
    if (empty($client_address)) {
        $client_address = 'No address provided';
    }

    // Money Details
    $subtotal     = $order->get_subtotal();
    $shipping_fee = $order->get_shipping_total();
    $total        = $order->get_total();

    $now_wp = current_time('timestamp');
    $footer_date = date_i18n('M j, Y \a\t g:i A', $now_wp);

    // Build Items HTML (Image, Name, Variation, Amount)
    $items_html = '';
    foreach ($items as $item_id => $item) {
        $product = $item->get_product();
        $name    = $item->get_name();
        $qty     = $item->get_quantity();
        $price   = $order->get_item_total($item, true);

        // Product image
        $image_url = '';
        if ($product) {
            $image_id = $product->get_image_id();
            if (!$image_id && $product->get_parent_id()) {
                $parent   = wc_get_product($product->get_parent_id());
                $image_id = $parent ? $parent->get_image_id() : 0;
            }
            if ($image_id) {
                $image_url = wp_get_attachment_image_url($image_id, 'thumbnail');
            }
        }
        if (!$image_url) {
            $image_url = wc_placeholder_img_src('thumbnail');
        }

        // Variation meta
        $variation_info = '';
        $formatted_meta = $item->get_formatted_meta_data();
        if (!empty($formatted_meta)) {
            $variation_info .= '<div style="font-size:11px;color:#888;margin-top:3px;line-height:1.2;">';
            foreach ($formatted_meta as $meta) {
                $variation_info .= '<span>' . wp_strip_all_tags($meta->display_key) . ': ' . wp_strip_all_tags($meta->display_value) . '</span><br>';
            }
            $variation_info .= '</div>';
        }

        $item_subtotal = wc_price($order->get_item_subtotal($item, false, true));
        $item_price    = wc_price($price);

        $items_html .= "
        <tr style='border-bottom:1px solid #f0f0f0;'>
            <td style='padding:12px 0;width:50px;vertical-align:top;'>
                <img src='{$image_url}' width='45' height='45' style='border-radius:6px;display:block;object-fit:cover;border:1px solid #eee;' />
            </td>
            <td style='padding:12px 10px;vertical-align:top;'>
                <div style='font-weight:bold;color:#2c3e50;font-size:14px;'>{$name}</div>
                {$variation_info}
                <div style='font-size:12px;color:#7f8c8d;margin-top:4px;'>Qty: {$qty} &times; {$item_price}</div>
            </td>
            <td style='padding:12px 0;vertical-align:top;text-align:right;font-weight:bold;color:#2c3e50;'>
                {$item_subtotal}
            </td>
        </tr>";
    }

    $subtotal_formatted     = wc_price($subtotal);
    $shipping_fee_formatted = wc_price($shipping_fee);
    $total_formatted        = wc_price($total);

    $message = "
    <!DOCTYPE html>
    <html>
    <body style='font-family:\"Segoe UI\",Roboto,Helvetica,Arial,sans-serif;background-color:#f0f2f5;padding:20px 0;margin:0;'>
        <div style='max-width:600px;margin:0 auto;background-color:#ffffff;border-radius:16px;overflow:hidden;box-shadow:0 15px 50px rgba(0,0,0,0.1);border:1px solid #e1e4e8;'>

            <!-- Header -->
            <div style='background:linear-gradient(135deg,#2c3e50 0%,#000000 100%);padding:45px 20px;text-align:center;color:#ffffff;'>
                <h1 style='margin:0;font-size:28px;font-weight:800;letter-spacing:-0.5px;'>New Order Processing!</h1>
                <div style='margin-top:8px;font-size:15px;opacity:0.8;font-weight:400;'>Ref: #{$order_id}</div>
                <div style='display:inline-block;background-color:#27ae60;color:white;padding:6px 16px;border-radius:30px;font-size:11px;font-weight:700;text-transform:uppercase;margin-top:18px;letter-spacing:0.5px;'>
                    " . ucfirst($status) . "
                </div>
            </div>

            <div style='padding:35px;'>

                <!-- Customer Details -->
                <div style='margin-bottom:35px;'>
                    <h3 style='border-bottom:1px solid #edf2f7;padding-bottom:12px;margin-top:0;color:#2c3e50;font-size:16px;text-transform:uppercase;letter-spacing:1px;'>Client Details</h3>
                    <table style='width:100%;border-collapse:collapse;font-size:14px;'>
                        <tr>
                            <td style='padding:10px 0;color:#7f8c8d;width:30%;'>Name</td>
                            <td style='padding:10px 0;text-align:right;font-weight:600;color:#2c3e50;'>{$cname}</td>
                        </tr>
                        <tr>
                            <td style='padding:10px 0;color:#7f8c8d;'>Contact Number</td>
                            <td style='padding:10px 0;text-align:right;'>
                                <a href='tel:{$phone}' style='color:#3498db;text-decoration:none;font-weight:700;'>{$phone}</a>
                            </td>
                        </tr>
                        <tr>
                            <td style='padding:10px 0;color:#7f8c8d;vertical-align:top;'>Delivery Address</td>
                            <td style='padding:10px 0;text-align:right;font-weight:600;color:#2c3e50;line-height:1.5;'>{$client_address}</td>
                        </tr>
                    </table>
                </div>

                <!-- Order Details -->
                <div style='margin-bottom:35px;'>
                    <h3 style='border-bottom:1px solid #edf2f7;padding-bottom:12px;margin-top:0;color:#2c3e50;font-size:16px;text-transform:uppercase;letter-spacing:1px;'>Order Details</h3>
                    <table style='width:100%;border-collapse:collapse;'>
                        {$items_html}
                    </table>
                </div>

                <!-- Summary Section -->
                <div style='background-color:#f8fafc;padding:25px;border-radius:12px;border:1px solid #e2e8f0;'>
                    <table style='width:100%;border-collapse:collapse;font-size:14px;'>
                        <tr>
                            <td style='padding:6px 0;color:#7f8c8d;'>Subtotal</td>
                            <td style='padding:6px 0;text-align:right;color:#2c3e50;'>{$subtotal_formatted}</td>
                        </tr>
                        <tr>
                            <td style='padding:6px 0;color:#7f8c8d;'>Shipping Fee</td>
                            <td style='padding:6px 0;text-align:right;color:#2c3e50;'>{$shipping_fee_formatted}</td>
                        </tr>
                        <tr>
                            <td style='padding:18px 0 0 0;font-size:20px;font-weight:800;color:#2c3e50;border-top:1px solid #e2e8f0;margin-top:10px;display:block;'>Grand Total</td>
                            <td style='padding:18px 0 0 0;text-align:right;font-size:20px;font-weight:900;color:#e74c3c;border-top:1px solid #e2e8f0;'>{$total_formatted}</td>
                        </tr>
                    </table>
                </div>

                <!-- Footer -->
                <div style='text-align:center;margin-top:45px;border-top:1px solid #edf2f7;padding-top:25px;'>
                    <p style='font-size:12px;color:#bdc3c7;margin:0;line-height:1.5;'>
                        Generated on {$footer_date}<br>
                        Electronic notification from {$sitename}
                    </p>
                </div>

            </div>
        </div>
    </body>
    </html>";

    $headers = array(
        'Content-Type: text/html; charset=UTF-8',
        'From: ' . $sitename . ' <' . $from_email . '>',
    );

    wp_mail($to, $subject, $message, $headers);
}