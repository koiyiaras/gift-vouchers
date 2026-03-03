<?php
/**
 * Plugin Name: Gift Vouchers
 * Description: Stripe-powered gift voucher purchase with custom downloadable voucher image.
 * Version: 1.0
 * Author: G Michail
 */

if ( ! defined( 'ABSPATH' ) ) exit;

/** connect backend settings */
require_once plugin_dir_path(__FILE__) . 'gv-settings.php';
// ------------------------------------------------------------------
// 1. LOAD STRIPE LIBRARY
// ------------------------------------------------------------------
require_once plugin_dir_path( __FILE__ ) . 'stripe-php/init.php';

// ------------------------------------------------------------------
// 2. CONSTANTS
// ------------------------------------------------------------------
    define( 'STRIPE_SECRET_KEY',      'sk_live_xxx' );
    define( 'STRIPE_PUBLISHABLE_KEY', 'pk_live_xxx' );

// ------------------------------------------------------------------
// 3. ENQUEUE SCRIPTS
// ------------------------------------------------------------------
function gv_enqueue_scripts() {
    global $post;
    if ( ! is_a( $post, 'WP_Post' ) ) return;

    if ( has_shortcode( $post->post_content, 'gv_gift_form' ) ) {
        wp_enqueue_script( 'stripe-js', 'https://js.stripe.com/v3/', [], null, true );
        wp_enqueue_script( 'gv-checkout', plugin_dir_url(__FILE__).'checkout.js',
            ['stripe-js','jquery'], '1.5', true );
        wp_localize_script( 'gv-checkout', 'gvParams', [
            'publishableKey' => defined('STRIPE_PUBLISHABLE_KEY') ? STRIPE_PUBLISHABLE_KEY : '',
            'ajaxUrl'        => admin_url('admin-ajax.php'),
            'nonce'          => wp_create_nonce('gv_stripe_nonce'),
            'currency'       => 'EUR',
            'minAmount'      => 10,
            'downloadUrl'    => get_permalink( get_page_by_path('voucher-download') ),
            'preloadVoucherId' => isset($_GET['voucher_id']) ? sanitize_text_field($_GET['voucher_id']) : '',
        ]);
        wp_enqueue_style( 'gv-style', plugin_dir_url(__FILE__).'css/style.css', [], '1.5' );
    }

    if ( has_shortcode( $post->post_content, 'gv_voucher_download' ) ) {
        wp_enqueue_script( 'gv-voucher', plugin_dir_url(__FILE__).'voucher.js',
            ['jquery'], '1.5', true );
        global $wpdb;
        $settings_table  = $wpdb->prefix . 'gv_settings';
        $templates_table = $wpdb->prefix . 'gv_templates';
        $active_template = $wpdb->get_var(
            "SELECT setting_value FROM $settings_table WHERE setting_name = 'default_template'"
        ) ?: 'voucher-1.png';
        $field_positions_raw = $wpdb->get_var( $wpdb->prepare(
            "SELECT field_positions FROM $templates_table WHERE filename = %s", $active_template
        ) );
        $field_positions = $field_positions_raw ? json_decode($field_positions_raw, true) : [];
        wp_localize_script( 'gv-voucher', 'gvVoucherParams', [
            'ajaxUrl'        => admin_url('admin-ajax.php'),
            'nonce'          => wp_create_nonce('gv_voucher_nonce'),
            'fieldPositions' => $field_positions,
        ]);
        wp_enqueue_style( 'gv-style', plugin_dir_url(__FILE__).'css/style.css', [], '1.5' );
    }
}
add_action( 'wp_enqueue_scripts', 'gv_enqueue_scripts' );


// ------------------------------------------------------------------
// 4. AJAX: CREATE PAYMENT INTENT (standard paid voucher)
// ------------------------------------------------------------------
add_action( 'wp_ajax_gv_create_payment_intent',        'gv_create_payment_intent' );
add_action( 'wp_ajax_nopriv_gv_create_payment_intent', 'gv_create_payment_intent' );

function gv_create_payment_intent() {

    check_ajax_referer('gv_stripe_nonce', 'nonce');

    global $wpdb;
    $purchases_table = $wpdb->prefix . 'gv_purchases';

    $amount     = isset($_POST['amount'])     ? floatval($_POST['amount'])                   : 0;
    $email      = isset($_POST['email'])      ? sanitize_email($_POST['email'])              : '';
    $recipient  = isset($_POST['recipient'])  ? sanitize_text_field($_POST['recipient'])     : '';
    $sender     = isset($_POST['sender'])     ? sanitize_text_field($_POST['sender'])        : '';
    $greeting   = isset($_POST['greeting'])   ? sanitize_textarea_field($_POST['greeting'])  : '';
    $phone      = isset($_POST['phone'])      ? sanitize_text_field($_POST['phone'])         : '';
    $note_to_admin = isset($_POST['note_to_admin']) ? sanitize_text_field($_POST['note_to_admin']) : '';
    $theme      = isset($_POST['theme'])      ? sanitize_key($_POST['theme'])                : 'none';
    $pending_ref = isset($_POST['pending_ref']) ? sanitize_text_field($_POST['pending_ref']) : '';

    if ($amount < 10) {
        wp_send_json_error(['message' => 'Minimum amount is €10.']);
    }

    if (!is_email($email)) {
        wp_send_json_error(['message' => 'Please enter a valid email address.']);
    }

    try {

        \Stripe\Stripe::setApiKey(STRIPE_SECRET_KEY);

        $amount_cents = intval(round($amount * 100));
        $voucher_code = 'GV-' . strtoupper(wp_generate_password(8, false, false));
        $value_label  = '';
        $final_conditions = ''; // Empty by default - will use default from settings later

        /*
        |--------------------------------------------------------------------------
        | IF paying for admin-created "payment" voucher
        |--------------------------------------------------------------------------
        */
        if ($pending_ref) {

            $pending = $wpdb->get_row($wpdb->prepare(
                "SELECT * FROM $purchases_table 
                 WHERE payment_intent_id = %s 
                 AND voucher_type = 'payment'",
                $pending_ref
            ));

            if (!$pending) {
                wp_send_json_error(['message' => 'Voucher not found or already processed.']);
            }

            // Lock amount
            if (floatval($pending->amount) != $amount) {
                wp_send_json_error(['message' => 'Voucher amount mismatch.']);
            }

            $voucher_code      = $pending->voucher_code;
            $value_label       = $pending->value_label;
            $final_conditions  = $pending->conditions; // Keep existing conditions from admin-created voucher
        }

        /*
        |--------------------------------------------------------------------------
        | CREATE STRIPE INTENT
        |--------------------------------------------------------------------------
        */

        $intent = \Stripe\PaymentIntent::create([
            'amount'        => $amount_cents,
            'currency'      => 'eur',
            'receipt_email' => $email,
            'metadata'      => [
                'voucher_code' => $voucher_code,
                'recipient'    => $recipient,
                'sender'       => $sender,
                'greeting'     => $greeting,
                'phone'        => $phone,
                'email'        => $email,
                'conditions'   => $final_conditions, // This is for admin-created vouchers only
                'note_to_admin' => $note_to_admin,   // Add note to metadata for email
                'theme'        => $theme,
                'value_label'  => $value_label,
                'pending_ref'  => $pending_ref,
            ],
        ]);

        /*
        |--------------------------------------------------------------------------
        | STORE TEMP DATA
        |--------------------------------------------------------------------------
        */

        set_transient('gv_voucher_' . $intent->id, [
            'amount'       => $amount,
            'recipient'    => $recipient,
            'sender'       => $sender,
            'greeting'     => $greeting,
            'email'        => $email,
            'phone'        => $phone,
            'voucher_code' => $voucher_code,
            'conditions'   => $final_conditions, // Keep for admin-created vouchers
            'note_to_admin' => $note_to_admin,   // Add to transient
            'theme'        => $theme,
            'value_label'  => $value_label,
            'pending_ref'  => $pending_ref,
        ], 12 * HOUR_IN_SECONDS);

        wp_send_json_success([
            'clientSecret' => $intent->client_secret,
            'intentId'     => $intent->id,
            'voucherCode'  => $voucher_code,
        ]);

    } catch (\Stripe\Exception\ApiErrorException $e) {

        wp_send_json_error([
            'message' => $e->getMessage()
        ]);
    }
}

// ------------------------------------------------------------------
// 4b. AJAX: SUBMIT VOUCHER REQUEST (no payment, just a request)
// ------------------------------------------------------------------
add_action('wp_ajax_gv_submit_voucher_request',        'gv_submit_voucher_request');
add_action('wp_ajax_nopriv_gv_submit_voucher_request', 'gv_submit_voucher_request');

function gv_submit_voucher_request() {
    check_ajax_referer('gv_stripe_nonce', 'nonce');

    global $wpdb;
    $purchases_table = $wpdb->prefix . 'gv_purchases';
    $settings_table  = $wpdb->prefix . 'gv_settings';

    $request_desc = isset($_POST['request_desc']) ? sanitize_textarea_field($_POST['request_desc']) : '';
    $email        = isset($_POST['email'])         ? sanitize_email($_POST['email'])                 : '';
    $phone        = isset($_POST['phone'])         ? sanitize_text_field($_POST['phone'])            : '';
    $details      = isset($_POST['details'])       ? sanitize_textarea_field($_POST['details'])      : '';

    if ( ! $request_desc ) wp_send_json_error(['message' => 'Please describe what you are looking for.']);
    if ( ! is_email($email) ) wp_send_json_error(['message' => 'Please enter a valid email address.']);

    $ref = 'request_' . uniqid();

    $wpdb->insert($purchases_table, [
        'payment_intent_id' => $ref,
        'voucher_code'      => '',
        'amount'            => 0,
        'currency'          => 'N/A',
        'email'             => $email,
        'phone'             => $phone,
        'greeting'          => '',
        'conditions'        => $details,
        'value_label'       => $request_desc,
        'voucher_type'      => 'request',
        'emails_sent'       => 0,
    ], ['%s','%s','%f','%s','%s','%s','%s','%s','%s','%s','%d']);

    // Notify admin by email
    $rows = $wpdb->get_results(
        "SELECT setting_name, setting_value FROM $settings_table
         WHERE setting_name IN ('notification_email')", ARRAY_A);
    $s = [];
    foreach ($rows as $r) $s[$r['setting_name']] = $r['setting_value'];
    $to      = $s['notification_email'] ?? get_option('admin_email');
    $subject = 'New Custom Voucher Request — ' . get_option('blogname');
    $body    = "A customer has submitted a custom voucher request.\n\n"
             . "Request: $request_desc\n"
             . "Email: $email\n"
             . "Phone: $phone\n"
             . "Details: $details\n\n"
             . "Log in to create the voucher: " . admin_url('admin.php?page=gv-create-voucher');
    wp_mail($to, $subject, $body, [
        'Content-Type: text/plain; charset=UTF-8',
        'From: ' . get_option('blogname') . ' <' . get_option('admin_email') . '>',
    ]);

    $wpdb->update($purchases_table, ['emails_sent'=>1], ['payment_intent_id'=>$ref], ['%d'], ['%s']);

    wp_send_json_success(['message' => 'Request submitted! We will be in touch shortly.']);
}

// ------------------------------------------------------------------
// 4c. AJAX: Get pending custom voucher data (for pre-filling the form)
// ------------------------------------------------------------------
add_action('wp_ajax_gv_get_pending_voucher',        'gv_get_pending_voucher');
add_action('wp_ajax_nopriv_gv_get_pending_voucher', 'gv_get_pending_voucher');

function gv_get_pending_voucher() {
    check_ajax_referer('gv_stripe_nonce', 'nonce');
    global $wpdb;
    $purchases_table = $wpdb->prefix . 'gv_purchases';
    $ref = sanitize_text_field($_POST['ref'] ?? '');
    if (!$ref) wp_send_json_error(['message'=>'No ref.']);
    $row = $wpdb->get_row($wpdb->prepare(
        "SELECT * FROM $purchases_table WHERE payment_intent_id=%s AND voucher_type='payment'", $ref
    ), ARRAY_A);
    if (!$row) wp_send_json_error(['message'=>'Not found.']);
    wp_send_json_success([
        'amount'      => (float)$row['amount'],
        'value_label' => $row['value_label'] ?? '',
        'conditions'  => $row['conditions']  ?? '',
    ]);
}

// ------------------------------------------------------------------
// 5. AJAX: GET VOUCHER DATA (for download page)
// ------------------------------------------------------------------
add_action( 'wp_ajax_gv_get_voucher_data',        'gv_get_voucher_data' );
add_action( 'wp_ajax_nopriv_gv_get_voucher_data', 'gv_get_voucher_data' );

function gv_get_voucher_data() {
    check_ajax_referer( 'gv_voucher_nonce', 'nonce' );

    global $wpdb;
    $settings_table  = $wpdb->prefix . 'gv_settings';
    $purchases_table = $wpdb->prefix . 'gv_purchases';
    $templates_table = $wpdb->prefix . 'gv_templates';

    $intent_id = isset($_POST['intentId']) ? sanitize_text_field($_POST['intentId']) : '';
    if ( ! $intent_id ) wp_send_json_error(['message' => 'No payment reference found.']);

    // Get default condition from settings
    $default_condition = $wpdb->get_var(
        "SELECT setting_value FROM $settings_table WHERE setting_name = 'default_condition'"
    );

    // ── Payment / promo admin vouchers — bypass Stripe ─────────────
    if ( str_starts_with($intent_id, 'payment_') || str_starts_with($intent_id, 'promo_') ) {
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM $purchases_table WHERE payment_intent_id = %s", $intent_id
        ), ARRAY_A);
        if ( ! $row ) wp_send_json_error(['message'=>'Voucher not found.']);

        $resp = gv_build_voucher_response($row, $wpdb, $settings_table, $templates_table);
        // Add default condition to response
        $resp['default_condition'] = $default_condition;
        wp_send_json_success($resp);
    }

    try {
        \Stripe\Stripe::setApiKey( STRIPE_SECRET_KEY );
        $intent = \Stripe\PaymentIntent::retrieve($intent_id);

        if ( $intent->status !== 'succeeded' ) {
            wp_send_json_error(['message' => 'Payment not confirmed yet.']);
        }

        $currency = $wpdb->get_var($wpdb->prepare(
            "SELECT setting_value FROM $settings_table WHERE setting_name = %s", 'currency'
        )) ?: 'EUR';

        $data = get_transient('gv_voucher_' . $intent_id);
        if ( $data ) {
            $data['currency'] = $currency;
        } else {
            $data = [
                'amount'       => $intent->amount / 100,
                'recipient'    => $intent->metadata->recipient   ?? '',
                'sender'       => $intent->metadata->sender      ?? '',
                'greeting'     => $intent->metadata->greeting    ?? '',
                'email'        => $intent->metadata->email       ?? '',
                'voucher_code' => $intent->metadata->voucher_code ?? '',
                'conditions'   => $intent->metadata->conditions  ?? '',
                'theme'        => $intent->metadata->theme       ?? 'none',
                'value_label'  => $intent->metadata->value_label ?? '',
                'pending_ref'  => $intent->metadata->pending_ref ?? '',
                'note_to_admin'=> $intent->metadata->note_to_admin ?? '',
                'currency'     => $currency,
            ];
        }

        $active_template = $wpdb->get_var(
            "SELECT setting_value FROM $settings_table WHERE setting_name = 'default_template'"
        ) ?: 'voucher-1.png';
        $image_path = plugin_dir_path(__FILE__) . 'images/' . $active_template;
        if ( file_exists($image_path) ) {
            $data['imageBase64'] = 'data:image/png;base64,' . base64_encode(file_get_contents($image_path));
        }
        $field_positions = $wpdb->get_var($wpdb->prepare(
            "SELECT field_positions FROM $templates_table WHERE filename = %s", $active_template
        ));
        $data['fieldPositions'] = $field_positions ? json_decode($field_positions, true) : [];

        // Determine voucher type
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT voucher_type FROM $purchases_table WHERE payment_intent_id = %s",
            $intent_id
        ), ARRAY_A);

        if ($row && !empty($row['voucher_type'])) {
            $data['voucher_type'] = $row['voucher_type'];
        }

        // Add default condition to the data
        $data['default_condition'] = $default_condition;

        /*/ If this was paying for a pending custom voucher, mark it as paid del after ---- gpt suggests to be removed
        if ( $data['pending_ref'] ) {
            $wpdb->update($purchases_table,
                ['voucher_type' => 'custom_paid', 'email' => $data['email'], 'sender' => $data['sender'],
                 'recipient' => $data['recipient'], 'greeting' => $data['greeting']],
                ['payment_intent_id' => $data['pending_ref']], ['%s','%s','%s','%s','%s'], ['%s']);
        } */

        gv_send_purchase_emails($data, $intent_id);
        wp_send_json_success($data);

    } catch ( \Stripe\Exception\ApiErrorException $e ) {
        wp_send_json_error(['message' => $e->getMessage()]);
    }
}

// Helper: build response array from a DB row
// Helper: build response array from a DB row
function gv_build_voucher_response($row, $wpdb, $settings_table, $templates_table) {
    $active_template = $wpdb->get_var(
        "SELECT setting_value FROM $settings_table WHERE setting_name='default_template'"
    ) ?: 'voucher-1.png';
    $image_path = plugin_dir_path(__FILE__) . 'images/' . $active_template;
    $field_positions = $wpdb->get_var($wpdb->prepare(
        "SELECT field_positions FROM $templates_table WHERE filename=%s", $active_template
    ));
    
    // Get default condition
    $default_condition = $wpdb->get_var(
        "SELECT setting_value FROM $settings_table WHERE setting_name = 'default_condition'"
    );
    
    $resp = [
        'voucher_code'   => $row['voucher_code'],
        'amount'         => $row['amount'] ?? 0,
        'currency'       => $row['currency'] ?? '',
        'value_label'    => $row['value_label']  ?? '',
        'greeting'       => $row['greeting']     ?? '',
        'sender'         => $row['sender']        ?? '',
        'recipient'      => $row['recipient']     ?? '',
        'conditions'     => $row['conditions']    ?? '',
        'theme'          => $row['theme']         ?? 'none',
        'voucher_type'   => $row['voucher_type']  ?? 'custom',
        'fieldPositions' => $field_positions ? json_decode($field_positions, true) : [],
        'default_condition' => $default_condition,
    ];
    if ( file_exists($image_path) ) {
        $resp['imageBase64'] = 'data:image/png;base64,' . base64_encode(file_get_contents($image_path));
    }
    return $resp;
}

// ------------------------------------------------------------------
// EMAIL: Admin notification on paid purchase (fires once)
// ------------------------------------------------------------------
// ------------------------------------------------------------------
// EMAIL: Admin notification on paid purchase (fires once)
// ------------------------------------------------------------------
function gv_send_purchase_emails( array $data, string $intent_id ) {
    global $wpdb;
    $purchases_table = $wpdb->prefix . 'gv_purchases';
    $settings_table  = $wpdb->prefix . 'gv_settings';

    $already_sent = $wpdb->get_var($wpdb->prepare(
        "SELECT emails_sent FROM $purchases_table WHERE payment_intent_id = %s", $intent_id
    ));
    if ( $already_sent ) return;

    $rows = $wpdb->get_results(
        "SELECT setting_name, setting_value FROM $settings_table
         WHERE setting_name IN ('notification_email','admin_email_subject','admin_email_body')", ARRAY_A);
    $s = [];
    foreach ($rows as $r) $s[$r['setting_name']] = $r['setting_value'];

    $sym = ['EUR'=>'€','USD'=>'$','GBP'=>'£'][$data['currency'] ?? 'EUR'] ?? '';
    
    // Get note_to_admin from data (it might be in metadata or in the data array)
    $note_to_admin = $data['note_to_admin'] ?? '';
    
    $tags = [
        '{voucher_code}' => $data['voucher_code'] ?? '',
        '{amount}'       => $sym . number_format((float)($data['amount'] ?? 0), 2),
        '{conditions}'   => $data['conditions'] ?? '-',
        '{note_to_admin}' => $note_to_admin ?: '-', // Add note to admin placeholder
        '{site_name}'    => get_option('blogname'),
    ];

    $to      = $s['notification_email'] ?? get_option('admin_email');
    $subject = strtr($s['admin_email_subject'] ?? 'New Gift Voucher Sale', $tags);
    $body    = strtr($s['admin_email_body']    ?? '', $tags);
    $headers = ['Content-Type: text/plain; charset=UTF-8',
                'From: ' . get_option('blogname') . ' <' . get_option('admin_email') . '>'];

    if ( $to && is_email($to) ) wp_mail($to, $subject, $body, $headers);

    $wpdb->update($purchases_table, ['emails_sent'=>1],
        ['payment_intent_id'=>$intent_id], ['%d'], ['%s']);
}

// ------------------------------------------------------------------
// AJAX: Create admin voucher (promo or custom/pending)
// ------------------------------------------------------------------
add_action( 'wp_ajax_gv_create_custom_voucher', 'gv_create_custom_voucher' );

function gv_create_custom_voucher() {
    if ( ! current_user_can('manage_options') ) wp_send_json_error(['message'=>'Unauthorised.']);
    check_ajax_referer( 'gv_custom_voucher_nonce', 'nonce' );

    global $wpdb;
    $purchases_table = $wpdb->prefix . 'gv_purchases';
    $settings_table  = $wpdb->prefix . 'gv_settings';
    $templates_table = $wpdb->prefix . 'gv_templates';

    $value_label = sanitize_text_field(     $_POST['value_label'] ?? '');
    $greeting    = sanitize_textarea_field( $_POST['greeting']    ?? '');
    $sender      = sanitize_text_field(     $_POST['sender']      ?? '');
    $recipient   = sanitize_text_field(     $_POST['recipient']   ?? '');
    $conditions  = sanitize_textarea_field( $_POST['conditions']  ?? '');
    $theme       = sanitize_key(            $_POST['theme']       ?? 'none');
    $price       = floatval(               $_POST['price']        ?? 0);

    if ( ! $value_label ) {
        wp_send_json_error(['message' => 'Please enter a voucher value or description.']);
    }

    // price > 0 → payment required; price == 0 → promo (instant download)
    $voucher_type = ($price > 0) ? 'payment' : 'promo';
    $voucher_code = 'GV-' . strtoupper(wp_generate_password(8, false, false));
    $fake_ref     = $voucher_type . '_' . uniqid();

    $wpdb->insert($purchases_table, [
        'payment_intent_id' => $fake_ref,
        'voucher_code'      => $voucher_code,
        'amount'            => $price,
        'currency'          => $price > 0 ? 'EUR' : 'N/A',
        'email'             => '',
        'sender'            => $sender,
        'recipient'         => $recipient,
        'greeting'          => $greeting,
        'conditions'        => $conditions,
        'value_label'       => $value_label,
        'theme'             => $theme,
        'voucher_type'      => $voucher_type,
        'emails_sent'       => 1,
    ], ['%s','%s','%f','%s','%s','%s','%s','%s','%s','%s','%s','%s','%d']);

    $data = gv_build_voucher_response([
        'voucher_code' => $voucher_code,
        'amount'       => $price,
        'currency'     => $price > 0 ? 'EUR' : '',
        'value_label'  => $value_label,
        'greeting'     => $greeting,
        'sender'       => $sender,
        'recipient'    => $recipient,
        'conditions'   => $conditions,
        'theme'        => $theme,
        'voucher_type' => $voucher_type,
    ], $wpdb, $settings_table, $templates_table);

    $data['downloadRef']   = $fake_ref;
    $data['voucher_type']  = $voucher_type;

    // For payment-required vouchers, generate the payment link
    if ( $voucher_type === 'payment' ) {
        $gift_page = get_permalink(get_page_by_path('gift-voucher'));
        $data['paymentLink'] = $gift_page ? add_query_arg('voucher_id', $fake_ref, $gift_page) : '';
        $data['showDownload'] = false; // no download until paid
    } else {
        $data['paymentLink']  = '';
        $data['showDownload'] = true;
    }

    wp_send_json_success($data);
}

// ------------------------------------------------------------------
// B. FINALIZE PURCHASE
// ------------------------------------------------------------------
add_action('wp_ajax_gv_finalize_purchase',        'gv_finalize_purchase');
add_action('wp_ajax_nopriv_gv_finalize_purchase', 'gv_finalize_purchase');

function gv_finalize_purchase() {

    check_ajax_referer('gv_stripe_nonce', 'nonce');

    global $wpdb;
    $purchases_table = $wpdb->prefix . 'gv_purchases';

    $intent_id = sanitize_text_field($_POST['intentId'] ?? '');
    if (!$intent_id) {
        wp_send_json_error(['message' => 'Missing intent ID']);
    }

    try {

        \Stripe\Stripe::setApiKey(STRIPE_SECRET_KEY);
        $intent = \Stripe\PaymentIntent::retrieve($intent_id);

        if ($intent->status !== 'succeeded') {
            wp_send_json_error(['message' => 'Payment not confirmed']);
        }

        // Prevent duplicate insert
        $already_saved = $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM $purchases_table WHERE payment_intent_id = %s",
            $intent_id
        ));

        if ($already_saved) {
            wp_send_json_success(['message' => 'Already saved']);
        }

        $pending_ref = $intent->metadata->pending_ref ?? '';

        /*
        |--------------------------------------------------------------------------
        | CASE 1: Paying for Admin-Created Voucher (payment → custom_paid)
        |--------------------------------------------------------------------------
        */
        if ($pending_ref) {

            $pending_row = $wpdb->get_row($wpdb->prepare(
                "SELECT * FROM $purchases_table 
                 WHERE payment_intent_id = %s 
                 AND voucher_type = 'payment'",
                $pending_ref
            ));

            if (!$pending_row) {
                wp_send_json_error(['message' => 'Pending voucher not found.']);
            }

            // Update existing row instead of inserting new one
            $wpdb->update(
                $purchases_table,
                [
                    'payment_intent_id' => $intent_id, // replace fake ref
                    'amount'            => $intent->amount / 100,
                    'currency'          => strtoupper($intent->currency),
                    'email'             => $intent->metadata->email,
                    'phone'             => $intent->metadata->phone,
                    'sender'            => $intent->metadata->sender,
                    'recipient'         => $intent->metadata->recipient,
                    'greeting'          => $intent->metadata->greeting,
                    'conditions'        => $intent->metadata->conditions,
                    'theme'             => $intent->metadata->theme ?? 'none',
                    'voucher_type'      => 'custom_paid',
                ],
                ['id' => $pending_row->id],
                ['%s','%f','%s','%s','%s','%s','%s','%s','%s','%s','%s'],
                ['%d']
            );

        } else {

            /*
            |--------------------------------------------------------------------------
            | CASE 2: Normal Purchase
            |--------------------------------------------------------------------------
            */

            $wpdb->insert(
                $purchases_table,
                [
                    'payment_intent_id' => $intent_id,
                    'voucher_code'      => $intent->metadata->voucher_code,
                    'amount'            => $intent->amount / 100,
                    'currency'          => strtoupper($intent->currency),
                    'email'             => $intent->metadata->email,
                    'phone'             => $intent->metadata->phone,
                    'sender'            => $intent->metadata->sender,
                    'recipient'         => $intent->metadata->recipient,
                    'greeting'          => $intent->metadata->greeting,
                    'theme'             => $intent->metadata->theme ?? 'none',
                    'value_label'       => $intent->metadata->value_label ?? '',
                    'voucher_type'      => 'paid',
                ],
                ['%s','%s','%f','%s','%s','%s','%s','%s','%s','%s','%s','%s']
            );
        }

        // Clean transient
        delete_transient('gv_voucher_' . $intent_id);

        wp_send_json_success(['message' => 'Saved']);

    } catch (\Exception $e) {

        wp_send_json_error([
            'message' => $e->getMessage()
        ]);
    }
}

// ------------------------------------------------------------------
// 6. SHORTCODE: PAYMENT FORM  [gv_gift_form]
// ------------------------------------------------------------------
function gv_gift_form_shortcode() {
    ob_start(); ?>
    <div class="gv-wrapper">
        <div class="gv-form-card">
            <div class="gv-form-header">
                <span class="gv-leaf">🌿</span>
                <h2>Gift a Nature Escape</h2>
                <p>Give someone the gift of a Luxury Glamping Experience!</p>
            </div>

            <!-- ── Mode Switcher ─────────────────────────────────── -->
            <div class="gv-mode-switcher">
                <button type="button" class="gv-mode-btn gv-mode-active" data-mode="amount" id="gv-mode-amount">
                    💳 Specific Amount
                </button>
                <button type="button" class="gv-mode-btn" data-mode="request" id="gv-mode-request">
                    📝 Custom Voucher Request
                </button>
            </div>

            <!-- ════════════════════════════════════════════════════
                 FORM A: SPECIFIC AMOUNT (standard purchase)
            ═══════════════════════════════════════════════════════ -->
            <form id="gv-payment-form" novalidate>
                <div class="gv-intro">
                    <p>You can purchase a voucher for any amount you choose.
                        Vouchers are valid for all services at Cyprus Glamping Park and never expire.
                        Once your purchase is complete, your voucher will be available as a downloadable image
                        that you can save or send to anyone.</p>
                </div>

                <!-- Pre-filled custom voucher notice (shown when ?voucher_id= is in URL) -->
                <div id="gv-prefill-notice" class="gv-prefill-notice" style="display:none;">
                    <p>🎟 You are purchasing a custom voucher. The value and conditions are pre-set below.</p>
                </div>

                <div class="gv-field-group">
                    <label class="gv-label" for="gv-amount">Gift Amount (EUR) <span class="gv-required">*</span></label>
                    <div class="gv-amount-wrap">
                        <span class="gv-currency-symbol">€</span>
                        <input type="number" id="gv-amount" name="amount" min="10" step="1"
                               placeholder="ie. 50" class="gv-input gv-amount-input" required />
                    </div>
                    <span class="gv-hint">Minimum €10</span>
                </div>

                <div class="gv-divider"><span>Voucher Details</span></div>

                <!-- Theme selector -->
                <div class="gv-field-group">
                    <label class="gv-label">Theme <span class="gv-optional">(optional)</span></label>
                    <div class="gv-theme-picker">
                        <label class="gv-theme-opt gv-theme-active">
                            <input type="radio" name="theme" value="none" checked />
                            <span>🏕 None</span>
                        </label>
                        <label class="gv-theme-opt">
                            <input type="radio" name="theme" value="christmas" />
                            <span>🎄 Christmas</span>
                        </label>
                        <label class="gv-theme-opt">
                            <input type="radio" name="theme" value="valentines" />
                            <span>❤️ Valentine's</span>
                        </label>
                        <label class="gv-theme-opt">
                            <input type="radio" name="theme" value="birthday" />
                            <span>🎂 Birthday</span>
                        </label>
                    </div>
                </div>

                <div class="gv-field-group">
                    <label class="gv-label" for="gv-greeting">Personal Greeting Message <span class="gv-required">*</span></label>
                    <textarea id="gv-greeting" name="greeting" rows="3"
                              placeholder="Wishing you an unforgettable escape in nature..."
                              class="gv-input gv-textarea" maxlength="160" required></textarea>
                    <span class="gv-hint gv-char-count">0 / 160</span>
                </div>

                <div class="gv-field-row">
                    <div class="gv-field-group">
                        <label class="gv-label" for="gv-sender">Your Name <span class="gv-optional">(optional)</span></label>
                        <input type="text" id="gv-sender" name="sender"
                               placeholder="From..." class="gv-input" maxlength="60" />
                    </div>
                    <div class="gv-field-group">
                        <label class="gv-label" for="gv-recipient">Recipient's Name <span class="gv-optional">(optional)</span></label>
                        <input type="text" id="gv-recipient" name="recipient"
                               placeholder="To..." class="gv-input" maxlength="60" />
                    </div>
                </div>

                <div class="gv-divider"><span>Your Contact Info</span></div>

                <div class="gv-field-group">
                    <label class="gv-label" for="gv-email">Email Address <span class="gv-required">*</span></label>
                    <input type="email" id="gv-email" name="email"
                           placeholder="your@email.com" class="gv-input" required />
                    <span class="gv-hint">Your receipt and voucher link will be sent here</span>
                </div>

                <div class="gv-field-group">
                    <label class="gv-label" for="gv-phone">Phone Number <span class="gv-optional">(optional)</span></label>
                    <input type="tel" id="gv-phone" name="phone"
                           placeholder="+357 99 000000" class="gv-input" />
                </div>

                <div class="gv-divider"><span>Payment</span></div>

                <div class="gv-field-group">
                    <label class="gv-label" for="gv-note-to-admin">Note to Admins <span class="gv-optional">(optional)</span></label>
                    <input type="text" id="gv-note-to-admin" name="note_to_admin" placeholder="Anything we should know/request" class="gv-input" maxlength="300">
                    <span class="gv-hint">Optional message for the Cyprus Glamping Park team</span>
                </div>

                <div class="gv-field-group">
                    <label class="gv-label">Card Details <span class="gv-required">*</span></label>
                    <div id="gv-card-element" class="gv-card-element"></div>
                </div>

                <div id="gv-error-message" class="gv-error" style="display:none;"></div>

                <button type="submit" id="gv-submit-btn" class="gv-submit-btn">
                    <span class="gv-btn-text">Complete Purchase</span>
                    <span class="gv-btn-spinner" style="display:none;">Processing...</span>
                </button>

                <p class="gv-secure-note">🔒 Payments are securely processed by Stripe</p>
            </form>

            <!-- ════════════════════════════════════════════════════
                 FORM B: CUSTOM VOUCHER REQUEST
            ═══════════════════════════════════════════════════════ -->
            <form id="gv-request-form" novalidate style="display:none;">
                <div class="gv-intro">
                    <p>Not sure of the exact amount? Request a custom voucher — for example,
                       <em>"A 2-night stay in the Studio Cabin"</em>. Tell us what you're looking for
                       and we'll prepare a personalised voucher and send you a payment link.</p>
                    <p>You will be able to add the recipient's name, greeting message and other details
                       when you complete the payment.</p>
                </div>

                <div class="gv-field-group">
                    <label class="gv-label" for="gv-req-desc">What would you like? <span class="gv-required">*</span></label>
                    <textarea id="gv-req-desc" name="request_desc" rows="3"
                              placeholder="e.g. A 2-night stay in the Studio Cabin for 2 people"
                              class="gv-input gv-textarea" maxlength="300" required></textarea>
                </div>

                <div class="gv-field-group">
                    <label class="gv-label" for="gv-req-email">Email Address <span class="gv-required">*</span></label>
                    <input type="email" id="gv-req-email" name="email"
                           placeholder="your@email.com" class="gv-input" required />
                    <span class="gv-hint">We'll send your payment link here</span>
                </div>

                <div class="gv-field-group">
                    <label class="gv-label" for="gv-req-phone">Phone Number <span class="gv-optional">(optional)</span></label>
                    <input type="tel" id="gv-req-phone" name="phone"
                           placeholder="+357 99 000000" class="gv-input" />
                </div>

                <div class="gv-field-group">
                    <label class="gv-label" for="gv-req-details">Important Details <span class="gv-optional">(optional)</span></label>
                    <textarea id="gv-req-details" name="details" rows="3"
                              placeholder="Preferred season, approximate dates, any special requirements..."
                              class="gv-input gv-textarea" maxlength="400"></textarea>
                    <span class="gv-hint">Let us know your preferred season or period. You will add the recipient's name and greeting message later.</span>
                </div>

                <div id="gv-req-error" class="gv-error" style="display:none;"></div>
                <div id="gv-req-success" class="gv-success-msg" style="display:none;"></div>

                <button type="submit" id="gv-req-submit-btn" class="gv-submit-btn">
                    <span class="gv-btn-text">Submit Request</span>
                    <span class="gv-btn-spinner" style="display:none;">Sending...</span>
                </button>
            </form>

        </div>
    </div>
    <?php
    return ob_get_clean();
}
add_shortcode( 'gv_gift_form', 'gv_gift_form_shortcode' );


// ------------------------------------------------------------------
// 7. SHORTCODE: DOWNLOAD PAGE  [gv_voucher_download]
// ------------------------------------------------------------------
function gv_voucher_download_shortcode() {
    ob_start(); ?>
    <div class="gv-wrapper">
        <div class="gv-download-card" id="gv-download-card">
            <div id="gv-loading-state" class="gv-loading">
                <div class="gv-spinner"></div>
                <p>Confirming your payment...</p>
            </div>
            <div id="gv-success-state" style="display:none;">
                <div class="gv-success-header">
                    <div class="gv-checkmark">✓</div>
                    <h2>Payment Successful!</h2>
                    <p>Your gift voucher is ready to download</p>
                </div>
                <canvas id="gv-voucher-canvas" style="display:none;"></canvas>
                <div class="gv-voucher-preview-wrap">
                    <img id="gv-voucher-preview" src="" alt="Gift Voucher Preview" class="gv-voucher-preview" />
                </div>
                <div class="gv-download-actions">
                    <button id="gv-download-btn" class="gv-submit-btn">
                        ⬇ Download Voucher Image
                    </button>
                    <p class="gv-secure-note">Right-click the image above to save, or use the button</p>
                </div>
            </div>
            <div id="gv-error-state" style="display:none;">
                <div class="gv-error-icon">✗</div>
                <h2>Something went wrong</h2>
                <p id="gv-error-detail">Unable to verify your payment.</p>
            </div>
        </div>
    </div>
    <?php
    return ob_get_clean();
}
add_shortcode( 'gv_voucher_download', 'gv_voucher_download_shortcode' );

register_activation_hook( __FILE__, 'gv_plugin_activate' );

function gv_plugin_activate() {
    global $wpdb;
    $charset         = $wpdb->get_charset_collate();
    $settings_table  = $wpdb->prefix . 'gv_settings';
    $purchases_table = $wpdb->prefix . 'gv_purchases';

    require_once( ABSPATH . 'wp-admin/includes/upgrade.php' );

    // 1) SETTINGS TABLE
    $sql1 = "CREATE TABLE $settings_table (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        setting_name VARCHAR(100) NOT NULL UNIQUE,
        setting_value TEXT NOT NULL,
        PRIMARY KEY (id)
    ) $charset;";
    dbDelta($sql1);

    // Insert default settings
    $default_settings = [
        'currency'         => 'EUR',
        'default_template' => 'voucher-1.png',
        'default_condition' => 'This voucher has no expiration date and is valid for all services at Cyprus Glamping Park.',
    ];
    
    foreach ($default_settings as $name => $value) {
        $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO $settings_table (setting_name, setting_value) VALUES (%s,%s)", 
            $name, $value
        ));
    }

    // Email notification settings
    $email_settings = [
        'notification_email'  => get_option('admin_email'),
        'admin_email_subject' => 'New Gift Voucher Sale — {amount}',
        'admin_email_body'    => "A new gift voucher has been purchased.\n\nVoucher Code: {voucher_code}\nAmount: {amount}\nNote: {note_to_admin}\n\nLog in to view all purchases.",
    ];
    
    foreach ($email_settings as $name => $value) {
        $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO $settings_table (setting_name, setting_value) VALUES (%s,%s)", 
            $name, $value
        ));
    }

    // 2) PURCHASES TABLE
    $sql2 = "CREATE TABLE $purchases_table (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        payment_intent_id VARCHAR(255) NOT NULL,
        voucher_code VARCHAR(50) NOT NULL DEFAULT '',
        amount DECIMAL(10,2) NOT NULL DEFAULT 0,
        currency VARCHAR(10) NOT NULL DEFAULT 'EUR',
        email VARCHAR(255) NOT NULL DEFAULT '',
        phone VARCHAR(50),
        sender VARCHAR(255),
        recipient VARCHAR(255),
        greeting TEXT,
        conditions TEXT,
        value_label VARCHAR(255),
        theme VARCHAR(30) NOT NULL DEFAULT 'none',
        voucher_type VARCHAR(20) NOT NULL DEFAULT 'paid',
        emails_sent TINYINT(1) NOT NULL DEFAULT 0,
        used TINYINT(1) NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        KEY payment_intent_id (payment_intent_id),
        KEY voucher_code (voucher_code)
    ) $charset;";
    dbDelta($sql2);

    // 3) TEMPLATES TABLE
    $templates_table = $wpdb->prefix . 'gv_templates';
    $sql3 = "CREATE TABLE $templates_table (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        filename VARCHAR(100) NOT NULL,
        label VARCHAR(100) NOT NULL DEFAULT '',
        field_positions LONGTEXT,
        is_active TINYINT(1) NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        UNIQUE KEY filename (filename)
    ) $charset;";
    dbDelta($sql3);

    if ( file_exists(plugin_dir_path(__FILE__).'images/voucher-1.png') ) {
        $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO $templates_table (filename,label,is_active) VALUES (%s,%s,1)",
            'voucher-1.png','Default Template'));
    }

    gv_create_plugin_pages();
}

function gv_create_plugin_pages() {
    if ( ! get_page_by_path('gift-voucher') ) {
        wp_insert_post(['post_title'=>'Gift Voucher','post_name'=>'gift-voucher',
            'post_content'=>'[gv_gift_form]','post_status'=>'publish','post_type'=>'page']);
    }
    if ( ! get_page_by_path('voucher-download') ) {
        wp_insert_post(['post_title'=>'Voucher Download','post_name'=>'voucher-download',
            'post_content'=>'[gv_voucher_download]','post_status'=>'publish','post_type'=>'page']);
    }
}
