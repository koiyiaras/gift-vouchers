<?php
if ( ! defined( 'ABSPATH' ) ) exit;

add_action( 'admin_menu', 'gv_register_admin_menu' );

function gv_register_admin_menu() {
    add_menu_page(
        'Gift Vouchers', 'Gift Vouchers', 'manage_options',
        'gv-dashboard', 'gv_admin_dashboard',
        'dashicons-tickets-alt', 26
    );
    add_submenu_page('gv-dashboard','Settings',       'Settings',       'manage_options','gv-settings',       'gv_admin_settings_page');
    add_submenu_page('gv-dashboard','Templates',      'Templates',      'manage_options','gv-templates',      'gv_admin_templates_page');
    add_submenu_page('gv-dashboard','Create Voucher', 'Create Voucher', 'manage_options','gv-create-voucher', 'gv_admin_create_voucher_page');
    add_submenu_page('gv-dashboard','Purchases',      'Purchases',      'manage_options','gv-purchases',      'gv_admin_purchases_page');
}

// ── Enqueue admin assets ───────────────────────────────────────────
add_action('admin_enqueue_scripts','gv_admin_enqueue');
function gv_admin_enqueue($hook) {
    if ( strpos($hook,'gv-') === false && strpos($hook,'gift-voucher') === false ) return;
    wp_enqueue_style( 'gv-admin-css', plugin_dir_url(__FILE__).'css/admin.css',  [], '1.2' );
    wp_enqueue_script('gv-admin-js',  plugin_dir_url(__FILE__).'js/admin.js', ['jquery'], '1.2', true );
    wp_localize_script('gv-admin-js','gvAdminParams',[
        'ajaxUrl'             => admin_url('admin-ajax.php'),
        'nonce'               => wp_create_nonce('gv_admin_nonce'),
        'customVoucherNonce'  => wp_create_nonce('gv_custom_voucher_nonce'),
        'voucherNonce'        => wp_create_nonce('gv_voucher_nonce'),
        'pluginUrl'           => plugin_dir_url(__FILE__),
    ]);
    // Also enqueue voucher renderer on Create Voucher page
    if ( strpos($hook,'gv-create-voucher') !== false ) {
        wp_enqueue_script('gv-voucher-admin',
            plugin_dir_url(__FILE__).'voucher.js', ['jquery'], '1.2', true);
        wp_localize_script('gv-voucher-admin','gvVoucherParams',[
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce'   => wp_create_nonce('gv_voucher_nonce'),
        ]);
    }
}

// ════════════════════════════════════════════════════════
// DASHBOARD
// ════════════════════════════════════════════════════════
function gv_admin_dashboard() {
    global $wpdb;
    $total   = $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}gv_purchases") ?: 0;
    $revenue = $wpdb->get_var("SELECT SUM(amount) FROM {$wpdb->prefix}gv_purchases") ?: 0;
    $currency= $wpdb->get_var("SELECT setting_value FROM {$wpdb->prefix}gv_settings WHERE setting_name='currency'") ?: 'EUR';
    ?>
    <div class="wrap gv-admin-wrap">
        <h1>🎟 Gift Vouchers</h1>
        <div class="gv-stats-row">
            <div class="gv-stat-card"><span class="gv-stat-number"><?= intval($total) ?></span><span class="gv-stat-label">Total Purchases</span></div>
            <div class="gv-stat-card"><span class="gv-stat-number"><?= $currency ?> <?= number_format((float)$revenue,2) ?></span><span class="gv-stat-label">Total Revenue</span></div>
        </div>
        <p>
            <a href="?page=gv-purchases" class="button button-primary">View Purchases</a>
            <a href="?page=gv-templates" class="button" style="margin-left:8px;">Manage Templates</a>
        </p>
    </div>
    <?php
}
// ════════════════════════════════════════════════════════
// SETTINGS
// ════════════════════════════════════════════════════════
function gv_admin_settings_page() {
    global $wpdb;
    $table = $wpdb->prefix . 'gv_settings';

    if ( isset($_POST['gv_save_settings']) ) {
        check_admin_referer('gv_save_settings_action');
        $body_fields = ['admin_email_body'];
        foreach ( $_POST['setting'] as $name => $value ) {
            $clean = in_array($name, $body_fields)
                ? sanitize_textarea_field($value)
                : sanitize_text_field($value);
            $wpdb->update($table,
                ['setting_value' => $clean],
                ['setting_name'  => sanitize_key($name)],
                ['%s'],['%s']
            );
        }
        echo '<div class="notice notice-success is-dismissible"><p>✓ Settings saved.</p></div>';
    }

    $settings  = $wpdb->get_results("SELECT * FROM $table ORDER BY id ASC");
    $templates = $wpdb->get_results("SELECT * FROM {$wpdb->prefix}gv_templates ORDER BY id");

    $email_keys      = ['notification_email','admin_email_subject','admin_email_body'];
    $general         = array_filter($settings, fn($s) => !in_array($s->setting_name, $email_keys));
    $email_settings  = array_filter($settings, fn($s) =>  in_array($s->setting_name, $email_keys));
    $email_labels    = [
        'notification_email'  => 'Send Notifications To',
        'admin_email_subject' => 'Email Subject',
        'admin_email_body'    => 'Email Body',
    ];
    ?>
    <div class="wrap gv-admin-wrap">
        <h1>⚙️ Settings</h1>
        <form method="post">
            <?php wp_nonce_field('gv_save_settings_action'); ?>

            <h2 style="border-bottom:1px solid #ddd;padding-bottom:6px;">General</h2>
            <table class="form-table">
            <?php foreach ($general as $s): ?>
                <tr>
                    <th><?= esc_html($s->setting_name) ?></th>
                    <td>
                    <?php if ($s->setting_name === 'currency'): ?>
                        <select name="setting[currency]" class="regular-text">
                            <?php foreach (['EUR'=>'EUR — Euro','USD'=>'USD — Dollar','GBP'=>'GBP — Pound'] as $v=>$l): ?>
                                <option value="<?= $v ?>" <?= selected($s->setting_value,$v,false) ?>><?= $l ?></option>
                            <?php endforeach; ?>
                        </select>
                    <?php elseif ($s->setting_name === 'default_template'): ?>
                        <select name="setting[default_template]" class="regular-text">
                            <?php foreach ($templates as $t): ?>
                                <option value="<?= esc_attr($t->filename) ?>" <?= selected($s->setting_value,$t->filename,false) ?>><?= esc_html($t->label ?: $t->filename) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <br><br>
                        <img src="<?= esc_url(plugin_dir_url(__FILE__).'images/'.$s->setting_value) ?>" style="max-width:300px;border-radius:6px;box-shadow:0 2px 10px rgba(0,0,0,.15);" />
                    <?php elseif ($s->setting_name === 'default_condition'): ?>
                        <textarea name="setting[default_condition]" rows="3" class="large-text" placeholder="e.g. This voucher has no expiration date"><?= esc_textarea($s->setting_value) ?></textarea>
                        <p class="description">This text will be pre-filled as the default condition for all new vouchers.</p>
                    <?php else: ?>
                        <input type="text" name="setting[<?= esc_attr($s->setting_name) ?>]" value="<?= esc_attr($s->setting_value) ?>" class="regular-text" />
                    <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </table>

            <?php if ( $email_settings ): ?>
            <h2 style="border-bottom:1px solid #ddd;padding-bottom:6px;margin-top:28px;">📧 Email Notifications</h2>
            <p class="description">Sent to admin on every paid purchase. Available placeholders: <code>{voucher_code}</code> <code>{amount}</code> <code>{site_name}</code></p>
            <table class="form-table">
            <?php foreach ($email_settings as $s):
                $label   = $email_labels[$s->setting_name] ?? $s->setting_name;
                $is_body = ($s->setting_name === 'admin_email_body');
            ?>
                <tr>
                    <th><label><?= esc_html($label) ?></label></th>
                    <td>
                    <?php if ($is_body): ?>
                        <textarea name="setting[<?= esc_attr($s->setting_name) ?>]" rows="6" class="large-text"><?= esc_textarea($s->setting_value) ?></textarea>
                    <?php else: ?>
                        <input type="text" name="setting[<?= esc_attr($s->setting_name) ?>]" value="<?= esc_attr($s->setting_value) ?>" class="regular-text" />
                    <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </table>
            <?php endif; ?>

            <p><input type="submit" name="gv_save_settings" class="button-primary" value="Save Settings"></p>
        </form>
    </div>
    <?php
}

// ════════════════════════════════════════════════════════
// TEMPLATES PAGE — Upload + Drag Layout Editor
// ════════════════════════════════════════════════════════
function gv_admin_templates_page() {
    global $wpdb;
    $table      = $wpdb->prefix . 'gv_templates';
    $images_dir = plugin_dir_path(__FILE__) . 'images/';
    $images_url = plugin_dir_url(__FILE__)  . 'images/';
    $notices    = [];

    // Handle upload
    if ( isset($_POST['gv_upload_template']) ) {
        check_admin_referer('gv_upload_template_action');
        $count = (int) $wpdb->get_var("SELECT COUNT(*) FROM $table");

        if ( $count >= 5 ) {
            $notices[] = ['error','Maximum of 5 templates allowed. Delete one first.'];
        } elseif ( empty($_FILES['template_file']['name']) ) {
            $notices[] = ['error','Please select a PNG file.'];
        } else {
            $file  = $_FILES['template_file'];
            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            $mime  = finfo_file($finfo, $file['tmp_name']);
            finfo_close($finfo);
            if ( $mime !== 'image/png' ) {
                $notices[] = ['error','Only PNG files accepted.'];
            } else {
                $label    = sanitize_text_field($_POST['template_label'] ?? '');
                $filename = 'voucher-' . ($count + 1) . '.png';
                $i = 1;
                while ( file_exists($images_dir . $filename) ) {
                    $filename = 'voucher-' . ($count + 1) . '-' . ($i++) . '.png';
                }
                if ( move_uploaded_file($file['tmp_name'], $images_dir . $filename) ) {
                    $wpdb->insert($table,['filename'=>$filename,'label'=>$label?:$filename,'is_active'=>0],['%s','%s','%d']);
                    $notices[] = ['success','Template uploaded: ' . esc_html($label ?: $filename)];
                } else {
                    $notices[] = ['error','Could not save file. Check /images/ folder permissions.'];
                }
            }
        }
    }

    // Handle delete
    if ( isset($_GET['delete_template']) && isset($_GET['_wpnonce']) ) {
        if ( wp_verify_nonce($_GET['_wpnonce'],'gv_delete_template') ) {
            $id  = intval($_GET['delete_template']);
            $tpl = $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE id=%d",$id));
            if ($tpl) {
                @unlink($images_dir . $tpl->filename);
                $wpdb->delete($table,['id'=>$id],['%d']);
                $notices[] = ['success','Template deleted.'];
            }
        }
    }

    // Handle set active
    if ( isset($_GET['set_active']) && isset($_GET['_wpnonce']) ) {
        if ( wp_verify_nonce($_GET['_wpnonce'],'gv_set_active_template') ) {
            $fn = sanitize_file_name($_GET['set_active']);
            $wpdb->update($wpdb->prefix.'gv_settings',['setting_value'=>$fn],['setting_name'=>'default_template'],['%s'],['%s']);
            $notices[] = ['success','Default template updated.'];
        }
    }

    $templates    = $wpdb->get_results("SELECT * FROM $table ORDER BY id ASC");
    $active_fname = $wpdb->get_var("SELECT setting_value FROM {$wpdb->prefix}gv_settings WHERE setting_name='default_template'");

    // Layout editor: which template to edit?
    $edit_file     = isset($_GET['edit']) ? sanitize_file_name($_GET['edit']) : ($active_fname ?: '');
    $edit_template = $edit_file ? $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE filename=%s",$edit_file)) : null;
    $edit_positions= ($edit_template && $edit_template->field_positions)
                     ? json_decode($edit_template->field_positions, true) : [];
    ?>
    <div class="wrap gv-admin-wrap">
    <h1>🖼 Voucher Templates</h1>

    <?php foreach ($notices as [$type,$msg]): ?>
        <div class="notice notice-<?= $type ?> is-dismissible"><p><?= $msg ?></p></div>
    <?php endforeach; ?>

    <?php if (count($templates) < 5): ?>
    <div class="gv-card">
        <h2>Upload New Template</h2>
        <p class="description">PNG only &middot; A5 landscape (ratio 1:√2 ≈ 1:1.414) &middot; Up to 5 templates</p>
        <form method="post" enctype="multipart/form-data">
            <?php wp_nonce_field('gv_upload_template_action'); ?>
            <table class="form-table">
                <tr><th><label for="template_label">Label</label></th>
                    <td><input type="text" id="template_label" name="template_label" class="regular-text" placeholder="e.g. Christmas 2025" /></td></tr>
                <tr><th><label for="template_file">PNG File</label></th>
                    <td><input type="file" id="template_file" name="template_file" accept="image/png" required /></td></tr>
            </table>
            <input type="submit" name="gv_upload_template" class="button button-primary" value="⬆ Upload Template" />
        </form>
    </div>
    <?php else: ?>
        <div class="notice notice-warning"><p>⚠ Maximum 5 templates reached. Delete one to upload a new design.</p></div>
    <?php endif; ?>

    <?php if ($templates): ?>
    <h2 style="margin-top:28px;">Your Templates</h2>
    <div class="gv-templates-grid">
        <?php foreach ($templates as $t):
            $is_active  = ($t->filename === $active_fname);
            $del_url    = wp_nonce_url(admin_url('admin.php?page=gv-templates&delete_template='.$t->id),'gv_delete_template');
            $active_url = wp_nonce_url(admin_url('admin.php?page=gv-templates&set_active='.urlencode($t->filename)),'gv_set_active_template');
            $edit_url   = admin_url('admin.php?page=gv-templates&edit='.urlencode($t->filename));
        ?>
        <div class="gv-template-card <?= $is_active?'gv-template-active':'' ?>">
            <?php if ($is_active): ?><span class="gv-active-badge">✓ Active</span><?php endif; ?>
            <img src="<?= esc_url($images_url.$t->filename) ?>" alt="<?= esc_attr($t->label) ?>" />
            <div class="gv-template-info"><strong><?= esc_html($t->label ?: $t->filename) ?></strong></div>
            <div class="gv-template-actions">
                <a href="<?= esc_url($edit_url) ?>" class="button button-primary button-small">✏ Edit Layout</a>
                <?php if (!$is_active): ?>
                    <a href="<?= esc_url($active_url) ?>" class="button button-small">⭐ Set Active</a>
                    <a href="<?= esc_url($del_url) ?>" class="button button-small gv-btn-danger"
                       onclick="return confirm('Delete this template?')">🗑 Delete</a>
                <?php endif; ?>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <!-- ═══════════════════════════════════════════════════
         DRAG-AND-DROP LAYOUT EDITOR
    ════════════════════════════════════════════════════════ -->
    <?php if ($edit_template): ?>
    <div class="gv-card gv-editor-card" id="gv-layout-editor">
        <h2>✏ Layout Editor — <em><?= esc_html($edit_template->label ?: $edit_template->filename) ?></em></h2>
        <p class="description">
            Drag the coloured labels on the voucher preview to position them exactly where you want the text to appear.
            Use the panel on the right to adjust font size, colour and alignment per field.
            Click <strong>Save Layout</strong> when done — the buyer's voucher will use these exact positions.
        </p>

        <div class="gv-editor-wrap">
            <!-- Live preview canvas + draggable overlays -->
            <div class="gv-canvas-outer" id="gv-canvas-outer">
                <canvas id="gv-editor-canvas"></canvas>
                <div id="gv-field-overlays"></div>
            </div>

            <!-- Right panel -->
            <div class="gv-editor-controls">
                <p><strong>Click a field to select, then drag it on the preview:</strong></p>
                <div id="gv-field-list">
                    <?php
                    $fields = [
                        'voucher_code' => ['label'=>'# Voucher Code','icon'=>'🔢','defSize'=>2.2,'defColor'=>'#ffffff'],
                        'amount'       => ['label'=>'€ Amount',       'icon'=>'💶','defSize'=>11.5,'defColor'=>'#ffffff'],
                        'greeting'     => ['label'=>'💬 Greeting',    'icon'=>'💬','defSize'=>3.0,'defColor'=>'rgba(255,255,255,0.92)'],
                        'recipient'    => ['label'=>'👤 Recipient',    'icon'=>'👤','defSize'=>2.8,'defColor'=>'#ffffff'],
                        'sender'       => ['label'=>'✍ Sender',       'icon'=>'✍','defSize'=>2.8,'defColor'=>'#ffffff'],
                        'conditions'   => ['label'=>'📋 Conditions',  'icon'=>'📋','defSize'=>1.8,'defColor'=>'#000000'],
                    ];
                    foreach ($fields as $key => $f):
                        $sz    = isset($edit_positions[$key]['size']) ? round($edit_positions[$key]['size']*100,1) : $f['defSize'];
                        $col   = $edit_positions[$key]['color'] ?? $f['defColor'];
                        $align = $edit_positions[$key]['align'] ?? 'center';
                    ?>
                    <div class="gv-field-row-ctrl" id="gv-ctrl-<?= $key ?>" data-field="<?= $key ?>">
                        <button class="gv-field-pill" type="button" data-field="<?= $key ?>">
                            <?= $f['icon'] ?> <?= $f['label'] ?>
                        </button>
                        <div class="gv-field-settings">
                            <label>Size (% of width)
                                <input type="range" class="gv-size-range" min="0.5" max="15" step="0.1"
                                       value="<?= $sz ?>" data-field="<?= $key ?>" />
                                <span class="gv-size-val"><?= $sz ?>%</span>
                            </label>
                            <label>Colour
                                <input type="color" class="gv-color-pick"
                                       value="<?= (strpos($col,'rgba')===0) ? '#ffffff' : $col ?>"
                                       data-field="<?= $key ?>" />
                            </label>
                            <label>Alignment
                                <select class="gv-align-sel" data-field="<?= $key ?>">
                                    <?php foreach (['left','center','right'] as $a): ?>
                                        <option value="<?= $a ?>" <?= selected($align,$a,false) ?>><?= ucfirst($a) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </label>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>

                <hr />
                <button class="button button-primary gv-save-layout-btn" id="gv-save-layout">💾 Save Layout</button>
                <div id="gv-save-status"></div>
                <hr />
                <p class="description"><strong>Tip:</strong> Positions are stored as percentages so they work at any resolution.</p>
            </div><!-- .gv-editor-controls -->
        </div><!-- .gv-editor-wrap -->
    </div>

    <script>
    window.gvEditorConfig = {
        templateFile : <?= json_encode($edit_template->filename) ?>,
        imageUrl     : <?= json_encode(plugin_dir_url(__FILE__).'images/'.$edit_template->filename) ?>,
        positions    : <?= json_encode((object)($edit_positions ?: [])) ?>,
        fields       : {
            voucher_code : { label:'#GV-XXXXXXX',  icon:'🔢', defSize:2.2,  defColor:'#ffffff',              defAlign:'right'  },
            amount       : { label:'€150',         icon:'💶', defSize:11.5, defColor:'#ffffff',              defAlign:'center' },
            greeting     : { label:'"Greeting!"',  icon:'💬', defSize:3.0,  defColor:'rgba(255,255,255,0.9)',defAlign:'center' },
            recipient    : { label:'To: Recipient',icon:'👤', defSize:2.8,  defColor:'#ffffff',              defAlign:'center' },
            sender       : { label:'From: Sender', icon:'✍', defSize:2.8,  defColor:'#ffffff',              defAlign:'center' },
            conditions   : { label:'Conditions',   icon:'📋', defSize:1.8,  defColor:'#000000',              defAlign:'center' },
        }
    };
    </script>
    <?php endif; ?>

    </div><!-- .wrap -->
    <?php
}

// ════════════════════════════════════════════════════════
// AJAX — Save layout positions
// ════════════════════════════════════════════════════════
add_action('wp_ajax_gv_save_layout','gv_ajax_save_layout');
function gv_ajax_save_layout() {
    if ( ! current_user_can('manage_options') ) wp_send_json_error(['message'=>'Unauthorised']);
    check_ajax_referer('gv_admin_nonce','nonce');

    $filename  = isset($_POST['filename'])  ? sanitize_file_name($_POST['filename'])   : '';
    $positions = isset($_POST['positions']) ? stripslashes($_POST['positions'])          : '';

    if ( !$filename || !$positions ) wp_send_json_error(['message'=>'Missing data.']);

    $decoded = json_decode($positions, true);
    if ( json_last_error() !== JSON_ERROR_NONE ) wp_send_json_error(['message'=>'Invalid JSON.']);

    $allowed_fields = ['voucher_code','amount','greeting','recipient','sender','conditions'];
    $allowed_props  = ['x','y','size','align','color','maxW'];
    $clean = [];
    foreach ($decoded as $field => $props) {
        if ( !in_array($field,$allowed_fields,true) ) continue;
        foreach ((array)$props as $prop => $val) {
            if ( !in_array($prop,$allowed_props,true) ) continue;
            $clean[$field][$prop] = in_array($prop,['x','y','size','maxW']) ? (float)$val : sanitize_text_field($val);
        }
    }

    global $wpdb;
    $result = $wpdb->update(
        $wpdb->prefix.'gv_templates',
        ['field_positions' => json_encode($clean)],
        ['filename' => $filename],
        ['%s'],['%s']
    );
    $result !== false
        ? wp_send_json_success(['message'=>'Layout saved successfully.'])
        : wp_send_json_error(['message'=>'DB error: '.$wpdb->last_error]);
}

// ════════════════════════════════════════════════════════
// PURCHASES PAGE
// ════════════════════════════════════════════════════════
function gv_admin_purchases_page() {
    global $wpdb;
    $table  = $wpdb->prefix . 'gv_purchases';

    // Mark voucher as used
    if ( isset($_GET['mark_used']) ) {
        $id = intval($_GET['mark_used']);
        $wpdb->update(
            $table,
            ['used' => 1],
            ['id' => $id],
            ['%d'],
            ['%d']
        );
        echo '<div class="notice notice-success"><p>Voucher marked as USED.</p></div>';
    }

    $search = sanitize_text_field($_GET['s'] ?? '');
    $paged  = max(1,intval($_GET['paged'] ?? 1));
    $limit  = 20;
    $offset = ($paged-1)*$limit;

    $where='1=1'; $params=[];
    if ($search) {
        $like   = '%'.$wpdb->esc_like($search).'%';
        $where .= ' AND (email LIKE %s OR voucher_code LIKE %s OR recipient LIKE %s OR sender LIKE %s)';
        $params = [$like,$like,$like,$like];
    }

    $total = (int)$wpdb->get_var(
        $params ? $wpdb->prepare("SELECT COUNT(*) FROM $table WHERE $where",...$params)
                : "SELECT COUNT(*) FROM $table WHERE $where"
    );
    $rows = $wpdb->get_results(
        $params
            ? $wpdb->prepare("SELECT * FROM $table WHERE $where ORDER BY used ASC, created_at DESC LIMIT %d OFFSET %d",...[...$params,$limit,$offset])
            : $wpdb->prepare("SELECT * FROM $table ORDER BY used ASC, created_at DESC LIMIT %d OFFSET %d",$limit,$offset)
    );

    $regen_msg = '';
    if ( isset($_GET['regen']) ) {
        $id = intval($_GET['regen']);
        $p  = $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE id=%d",$id));
        if ($p) {
            $dl_url    = site_url('/voucher-download/?ref='.$p->payment_intent_id);
            $regen_msg = '<div class="notice notice-success"><p>✓ Voucher for <strong>'.esc_html($p->email).'</strong> (code: <code>'.esc_html($p->voucher_code).'</code>). <a href="'.esc_url($dl_url).'" target="_blank">Open download page →</a></p></div>';
        }
    }
    ?>
    <div class="wrap gv-admin-wrap">
        <h1>📋 Purchases <span class="gv-badge-count"><?= $total ?></span></h1>
        <?= $regen_msg ?>
        <form method="get" style="margin-bottom:16px;display:flex;gap:8px;align-items:center;">
            <input type="hidden" name="page" value="gv-purchases" />
            <input type="search" name="s" value="<?= esc_attr($search) ?>" placeholder="Search email, code, name…" class="regular-text" />
            <input type="submit" class="button" value="Search" />
            <?php if ($search): ?><a href="?page=gv-purchases" class="button">Clear</a><?php endif; ?>
        </form>
        <table class="widefat striped">
            <thead>
                <tr><th>Date</th><th>Type</th><th>Code</th><th>Value / Description</th><th>Email</th><th>Recipient</th><th>Note / Details</th><th>Actions</th></tr>
            </thead>
            <tbody>
            <?php if (empty($rows)): ?>
                <tr><td colspan="8" style="text-align:center;padding:24px;color:#888;">No records found.</td></tr>
            <?php else: foreach ($rows as $r):
                $vtype      = $r->voucher_type ?? 'paid';
                $is_custom  = ($vtype === 'custom');
                $is_promo   = ($vtype === 'promo');
                $is_request = ($vtype === 'request');
                $is_paid    = ($vtype === 'paid' || $vtype === 'custom_paid');
                $value_disp = ($is_custom || $is_promo || $is_request)
                    ? esc_html($r->value_label ?: '—')
                    : esc_html($r->currency) . ' ' . number_format((float)$r->amount, 2);
                $gift_page  = get_permalink(get_page_by_path('gift-voucher')) ?: site_url('/gift-voucher/');
                $pay_link   = $is_custom ? add_query_arg('voucher_id', $r->payment_intent_id, $gift_page) : '';
            ?>
                <tr <?= $r->used ? 'style="opacity:.55;"' : '' ?>>
                    <td><?= esc_html(date('d M Y', strtotime($r->created_at))) ?></td>
                    <td>
                        <?php
                        $badges = [
                            'paid'        => ['💳 Paid',    '#e8f0fd','#3d52aa'],
                            'custom_paid' => ['💳 Paid',    '#e8f0fd','#3d52aa'],
                            'promo'       => ['🎁 Promo',   '#e8f5ed','#3d7a52'],
                            'custom'      => ['⏳ Pending', '#fff8e1','#b07800'],
                            'request'     => ['📝 Request', '#fdf0f8','#8b3d7a'],
                        ];
                        $badge = $badges[$vtype] ?? ['❓ Unknown','#eee','#333'];
                        echo '<span style="background:'.esc_attr($badge[1]).';color:'.esc_attr($badge[2]).';border-radius:4px;padding:2px 8px;font-size:.8rem;font-weight:700;">'.$badge[0].'</span>';
                        ?>
                    </td>
                    <td><?= $r->voucher_code ? '<code>'.esc_html($r->voucher_code).'</code>' : '—' ?></td>
                    <td><strong><?= $value_disp ?></strong></td>
                    <td>
                        <?php if ($r->email): ?>
                            <a href="mailto:<?= esc_attr($r->email) ?>"><?= esc_html($r->email) ?></a>
                        <?php else: echo '—'; endif; ?>
                    </td>
                    <td><?= esc_html($r->recipient ?: '—') ?></td>
                    <td>
                        <?php if (!empty($r->conditions)): ?>
                            <div style="white-space:pre-wrap;max-width:200px;font-size:.82rem;"><?= esc_html($r->conditions) ?></div>
                        <?php else: echo '—'; endif; ?>
                    </td>
                    <td style="white-space:nowrap;">
                        <?php if ($is_paid || $is_promo): ?>
                            <a href="<?= esc_url(site_url('/voucher-download/?ref='.$r->payment_intent_id)) ?>"
                               target="_blank" class="button button-small">👁 Preview</a>
                        <?php endif; ?>

                        <?php if ($is_paid): ?>
                            <a href="?page=gv-purchases&regen=<?= $r->id ?>" class="button button-small">🔄 Regen</a>
                        <?php endif; ?>

                        <?php if ($is_custom && $pay_link): ?>
                            <button class="button button-small gv-copy-paylink"
                                    data-link="<?= esc_attr($pay_link) ?>">📋 Copy Link</button>
                        <?php endif; ?>

                        <?php if ($is_request): ?>
                            <a href="<?= esc_url(admin_url('admin.php?page=gv-create-voucher')) ?>"
                               class="button button-small button-primary">🎁 Create</a>
                        <?php endif; ?>

                        <?php if (!$r->used && !$is_request): ?>
                            <a href="?page=gv-purchases&mark_used=<?= $r->id ?>"
                               class="button button-small" style="color:#c0392b;">✓ Used</a>
                        <?php elseif ($r->used): ?>
                            <span style="color:#27ae60;font-size:.8rem;">✅ Used</span>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; endif; ?>
            </tbody>
        </table>
        <?php $pages=ceil($total/$limit); if ($pages>1): ?>
        <div style="margin-top:12px;display:flex;gap:4px;">
            <?php for($i=1;$i<=$pages;$i++): ?>
                <a href="?page=gv-purchases&paged=<?=$i?>&s=<?=urlencode($search)?>"
                   class="button <?=$i===$paged?'button-primary':''?>"><?=$i?></a>
            <?php endfor; ?>
        </div>
        <?php endif; ?>
    </div>
    <script>
    jQuery('.gv-copy-paylink').on('click', function() {
        const link = jQuery(this).data('link');
        navigator.clipboard.writeText(link).then(() => {
            const btn = jQuery(this);
            btn.text('✓ Copied!');
            setTimeout(() => btn.text('📋 Copy Link'), 2000);
        });
    });
    </script>
    <?php
}

// ════════════════════════════════════════════════════════
// CREATE VOUCHER PAGE
// ════════════════════════════════════════════════════════
function gv_admin_create_voucher_page() {
    $gift_page_url = get_permalink(get_page_by_path('gift-voucher')) ?: site_url('/gift-voucher/');
    ?>
    <div class="wrap gv-admin-wrap">
        <h1>🎁 Create Voucher</h1>
        <p class="description">
           <strong>Payment (Price &gt; 0):</strong> Voucher pending payment — generates a payment link to send to the customer.<br>
            <strong>Promo (Price = 0):</strong> Free voucher — download immediately. </p>
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:24px;margin-top:20px;align-items:start;">

            <!-- ── Form ───────────────────────────────── -->
            <div class="gv-card">
                <h2 style="margin-top:0;">Voucher Details</h2>
                <table class="form-table" style="margin-top:0;">
                    <tr>
                        <th><label for="cv-price">Price (€) <span class="description" style="font-weight:400;">— 0 = pending payment</span></label></th>
                        <td>
                            <input type="number" id="cv-price" class="regular-text" min="0" step="1" placeholder="0" value="0" style="width:120px;" />
                            <span id="cv-type-indicator" style="margin-left:10px;font-weight:700;color:#3d7a52;">⚙ Custom (pending payment)</span>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="cv-value-label">Voucher Description <span style="color:#c0392b;">*</span></label></th>
                        <td>
                            <input type="text" id="cv-value-label" class="large-text"
                                   placeholder="e.g. 1 Night Stay in Studio Cabin" maxlength="60" />
                            <p class="description">Shown on the voucher in place of (or above) the price.</p>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="cv-conditions">Conditions</label></th>
                        <td>
                            <textarea id="cv-conditions" rows="3" class="large-text"
                                      placeholder="e.g. Valid 12 months. Excluding July &amp; August. Subject to availability."></textarea>
                            <p class="description">Printed in small text at the bottom of the voucher.</p>
                        </td>
                    </tr>
                    <tr>
                        <th><label>Theme</label></th>
                        <td>
                            <div style="display:flex;gap:10px;flex-wrap:wrap;">
                                <?php foreach (['none'=>'🏕 None','christmas'=>'🎄 Christmas','valentines'=>'❤️ Valentine\'s','birthday'=>'🎂 Birthday'] as $val=>$label): ?>
                                <label style="cursor:pointer;padding:6px 12px;border:2px solid #ddd;border-radius:20px;display:flex;align-items:center;gap:4px;">
                                    <input type="radio" name="cv-theme" value="<?= esc_attr($val) ?>" <?= $val==='none'?'checked':'' ?> style="margin:0;" />
                                    <?= $label ?>
                                </label>
                                <?php endforeach; ?>
                            </div>
                        </td>
                    </tr>

                    <!-- Promo-only fields (From/To/Greeting shown only when price = 0) -->
                    <tr id="cv-promo-fields" style="display:none;">
                        <th colspan="2"><hr style="border-color:#eee;"><em style="color:#888;font-size:.85rem;">Promo vouchers are fully filled out — no payment link needed.</em></th>
                    </tr>
                    <tr id="cv-greeting-row" style="display:none;">
                        <th><label for="cv-greeting">Greeting Message</label></th>
                        <td><textarea id="cv-greeting" rows="3" class="large-text" placeholder="Wishing you an unforgettable escape…" maxlength="160"></textarea></td>
                    </tr>
                    <tr id="cv-recipient-row" style="display:none;">
                        <th><label for="cv-recipient">Recipient's Name</label></th>
                        <td><input type="text" id="cv-recipient" class="regular-text" placeholder="To…" maxlength="60" /></td>
                    </tr>
                    <tr id="cv-sender-row" style="display:none;">
                        <th><label for="cv-sender">From</label></th>
                        <td><input type="text" id="cv-sender" class="regular-text" placeholder="From…" maxlength="60" /></td>
                    </tr>
                </table>

                <div id="cv-error" style="display:none;color:#c0392b;font-weight:600;margin-bottom:12px;padding:8px;background:#fdf0f0;border-radius:4px;"></div>

                <button class="button button-primary" id="cv-generate-btn" style="padding:8px 20px;font-size:1rem;">
                    🎨 Generate Voucher
                </button>
            </div>

            <!-- ── Preview / Result ───────────────────── -->
            <div class="gv-card" id="cv-preview-card" style="display:none;">
                <h2 style="margin-top:0;" id="cv-result-title">Preview &amp; Download</h2>
                <div id="cv-loading" style="text-align:center;padding:24px;color:#888;">Generating…</div>

                <!-- Payment link (custom vouchers) -->
                <div id="cv-payment-link-wrap" style="display:none;background:#f0f6ff;border:1px solid #b0c8f0;border-radius:8px;padding:16px;margin-bottom:16px;">
                    <p style="margin:0 0 8px;font-weight:700;">📨 Send this payment link to the customer:</p>
                    <div style="display:flex;gap:8px;align-items:center;">
                        <input type="text" id="cv-payment-link" readonly
                               style="flex:1;font-family:monospace;font-size:.85rem;padding:6px;" />
                        <button class="button" id="cv-copy-link">📋 Copy</button>
                    </div>
                    <p style="margin:8px 0 0;font-size:.82rem;color:#666;">The customer will complete From/To/Greeting when they pay.</p>
                </div>

                <canvas id="gv-voucher-canvas" style="display:none;"></canvas>
                <img id="gv-voucher-preview" src="" alt="Voucher Preview"
                     style="width:100%;border-radius:8px;box-shadow:0 2px 12px rgba(0,0,0,.2);display:none;" />

                <div id="cv-download-wrap" style="margin-top:16px;display:none;">
                    <button class="button button-primary" id="gv-download-btn" style="width:100%;padding:10px;font-size:1rem;">
                        ⬇ Download Voucher PNG
                    </button>
                    <p style="margin-top:8px;font-size:.82rem;color:#888;text-align:center;">
                        Voucher code: <code id="cv-code-display"></code>
                    </p>
                </div>
            </div>

        </div><!-- grid -->
    </div>

    <script>
    (function($){

        // Show/hide fields and type indicator
        function updateTypeUI() {
            const price  = parseFloat($('#cv-price').val()) || 0;
            const isPayment = price > 0;

            $('#cv-type-indicator')
                .text(isPayment ? '💳 Payment required' : '🎁 Promo (ready to download)')
                .css('color', isPayment ? '#3d7a52' : '#3d52aa');

            // Promo-only fields (From/To/Greeting) shown when price = 0
            $('#cv-promo-fields, #cv-greeting-row, #cv-recipient-row, #cv-sender-row')
                .toggle(!isPayment);
        }
        $('#cv-price').on('input change', updateTypeUI);
        updateTypeUI();

        // Theme radio highlight
        $('input[name="cv-theme"]').on('change', function() {
            $('input[name="cv-theme"]').closest('label').css('border-color','#ddd').css('background','');
            $(this).closest('label').css('border-color','#3d7a52').css('background','#f0f8f0');
        });
        $('input[name="cv-theme"]:checked').closest('label').css('border-color','#3d7a52').css('background','#f0f8f0');

        // Generate button
        $('#cv-generate-btn').on('click', function() {
            const valueLabel = $('#cv-value-label').val().trim();
            if (!valueLabel) {
                $('#cv-error').text('Please enter a voucher description.').show();
                return;
            }
            $('#cv-error').hide();
            $('#cv-preview-card').show();
            $('#cv-loading').show();
            $('#gv-voucher-preview, #cv-download-wrap, #cv-payment-link-wrap').hide();
            $(this).prop('disabled', true).text('Generating…');

            const btn = this;
            $.post(gvAdminParams.ajaxUrl, {
                action:      'gv_create_custom_voucher',
                nonce:       gvAdminParams.customVoucherNonce,
                value_label: valueLabel,
                price:       $('#cv-price').val().trim(),
                theme:       $('input[name="cv-theme"]:checked').val() || 'none',
                greeting:    $('#cv-greeting').val().trim(),
                recipient:   $('#cv-recipient').val().trim(),
                sender:      $('#cv-sender').val().trim(),
                conditions:  $('#cv-conditions').val().trim(),
            }, function(res) {
                $(btn).prop('disabled', false).text('🎨 Generate Voucher');
                $('#cv-loading').hide();
                if (!res.success) {
                    $('#cv-error').text(res.data.message || 'Error generating voucher.').show();
                    $('#cv-preview-card').hide();
                    return;
                }
                const data = res.data;
                $('#cv-code-display').text(data.voucher_code);

                if ( data.voucher_type === 'payment' && data.paymentLink ){
                    // Custom: show payment link, no download
                    $('#cv-result-title').text('Payment Link');
                    $('#cv-payment-link').val(data.paymentLink);
                    $('#cv-payment-link-wrap').show();
                    $('#cv-copy-link').off('click').on('click', function() {
                        navigator.clipboard.writeText(data.paymentLink).then(() => {
                            $(this).text('✓ Copied!');
                            setTimeout(() => $(this).text('📋 Copy'), 2000);
                        });
                    });
                    return;
                }

                // Promo: render canvas + download
                $('#cv-result-title').text('Preview & Download');
                if (!data.imageBase64) { 
                    $('#cv-loading').text('Image not available.'); 
                    return; 
                }
                
                const img = new Image();
                img.onload = function() {
                    window.drawVoucherOnCanvas(img, data);
                    const dataUrl = document.getElementById('gv-voucher-canvas').toDataURL('image/png');
                    $('#gv-voucher-preview').attr('src', dataUrl).show();
                    $('#cv-download-wrap').show();
                    $('#gv-download-btn').off('click').on('click', function() {
                        const a   = document.createElement('a');
                        a.href    = dataUrl;
                        a.download = 'Cyprus-Glamping-Gift-Voucher-' + data.voucher_code + '.png';
                        a.click();
                    });
                };
                img.src = data.imageBase64;

            }).fail(function() {
                $(btn).prop('disabled', false).text('🎨 Generate Voucher');
                $('#cv-error').text('Network error. Please try again.').show();
            });
        });

    })(jQuery);
    </script>
    <?php
}