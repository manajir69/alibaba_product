<?php
/**
 * Plugin Name: Alibaba Product Importer
 * Description: Chrome Extension ও Manual Import দিয়ে Alibaba থেকে WooCommerce-এ product আনুন।
 * Version:     3.1.0
 * Author:      Custom
 * Requires Plugins: woocommerce
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class Alibaba_Product_Importer {

    public function __construct() {
        // Admin
        add_action( 'admin_menu',                       [ $this, 'add_menu' ] );
        add_action( 'admin_post_alibaba_manual_import', [ $this, 'handle_manual_import' ] );
        add_action( 'admin_post_alibaba_settings',      [ $this, 'save_settings' ] );
        add_action( 'admin_enqueue_scripts',            [ $this, 'enqueue_styles' ] );

        // REST API for Chrome Extension
        add_action( 'rest_api_init',                    [ $this, 'register_rest_routes' ] );

        // Generate API key on first run
        if ( ! get_option( 'alibaba_importer_api_key' ) ) {
            update_option( 'alibaba_importer_api_key', bin2hex( random_bytes( 20 ) ) );
        }
    }

    /* ═══════════════════════════════════════
       REST API
    ═══════════════════════════════════════ */
    public function register_rest_routes() {
        register_rest_route( 'alibaba-importer/v1', '/import', [
            'methods'             => [ 'POST', 'OPTIONS' ],
            'callback'            => [ $this, 'rest_import' ],
            'permission_callback' => [ $this, 'rest_auth' ],
        ] );

        register_rest_route( 'alibaba-importer/v1', '/ping', [
            'methods'             => 'GET',
            'callback'            => fn() => rest_ensure_response( [ 'ok' => true, 'plugin' => 'alibaba-importer' ] ),
            'permission_callback' => [ $this, 'rest_auth' ],
        ] );
    }

    public function rest_auth( $request ) {
        // Allow OPTIONS (preflight) without auth
        if ( $request->get_method() === 'OPTIONS' ) return true;

        $key = $request->get_header( 'X-Alibaba-Key' );
        return ! empty( $key ) && hash_equals( get_option( 'alibaba_importer_api_key', '' ), $key );
    }

    public function rest_import( $request ) {
        // CORS headers for extension
        header( 'Access-Control-Allow-Origin: *' );
        header( 'Access-Control-Allow-Headers: Content-Type, X-Alibaba-Key' );

        if ( $request->get_method() === 'OPTIONS' ) {
            return rest_ensure_response( [] );
        }

        if ( ! class_exists( 'WC_Product_Simple' ) ) {
            return new WP_Error( 'wc_missing', 'WooCommerce active নেই', [ 'status' => 500 ] );
        }

        $p = $request->get_json_params();

        $title        = sanitize_text_field( $p['title'] ?? '' );
        $description  = wp_kses_post( $p['description'] ?? '' );
        $price        = floatval( $p['price'] ?? 0 );
        $images       = array_filter( array_map( 'esc_url_raw', (array) ( $p['images'] ?? [] ) ) );
        $source_url   = esc_url_raw( $p['source_url'] ?? '' );
        $status       = in_array( $p['status'] ?? 'draft', [ 'draft', 'publish' ] ) ? $p['status'] : 'draft';
        $import_imgs  = ! empty( $p['import_images'] );

        if ( empty( $title ) ) {
            return new WP_Error( 'no_title', 'Title আবশ্যক', [ 'status' => 400 ] );
        }

        $markup  = (float) get_option( 'alibaba_importer_markup', 2.0 );
        $cat_id  = (int)   get_option( 'alibaba_importer_category', 0 );
        $regular = $price > 0 ? round( $price * $markup, 2 ) : 0;

        $source_line = $source_url
            ? "\n\n<p style='font-size:12px;color:#999;'>Source: <a href='" . esc_url( $source_url ) . "' target='_blank' rel='nofollow'>View on Alibaba</a></p>"
            : '';

        $product = new WC_Product_Simple();
        $product->set_name( $title );
        $product->set_description( $description . $source_line );
        $product->set_short_description( wp_trim_words( wp_strip_all_tags( $description ), 40, '...' ) );
        $product->set_status( $status );
        $product->set_catalog_visibility( 'visible' );
        if ( $regular > 0 ) $product->set_regular_price( (string) $regular );
        if ( $cat_id > 0 )  $product->set_category_ids( [ $cat_id ] );

        $product_id = $product->save();

        update_post_meta( $product_id, '_alibaba_source_url',  $source_url );
        update_post_meta( $product_id, '_alibaba_cost_price',  $price );
        update_post_meta( $product_id, '_alibaba_markup_used', $markup );

        if ( ! empty( $images ) ) {
            $uploaded = $this->import_images( $product_id, array_values( $images ), $title, $import_imgs );
            // Embed the self-hosted gallery images into the description too
            if ( $import_imgs && ! empty( $uploaded ) ) {
                $this->append_images_to_description( $product_id, $uploaded );
            }
        }

        return rest_ensure_response( [
            'success'    => true,
            'product_id' => $product_id,
            'edit_url'   => admin_url( 'post.php?post=' . $product_id . '&action=edit' ),
            'view_url'   => get_permalink( $product_id ),
            'title'      => $title,
        ] );
    }

    /* ═══════════════════════════════════════
       MENU & STYLES
    ═══════════════════════════════════════ */
    public function add_menu() {
        add_submenu_page( 'woocommerce', 'Alibaba Importer', '📦 Alibaba Importer',
            'manage_woocommerce', 'alibaba-importer', [ $this, 'render_page' ] );
    }

    public function enqueue_styles( $hook ) {
        if ( strpos( $hook, 'alibaba-importer' ) === false ) return;
        wp_add_inline_style( 'wp-admin', '
            .ai-wrap{max-width:740px}
            .ai-card{background:#fff;border:1px solid #ddd;border-radius:8px;padding:24px;margin-top:20px}
            .ai-card h2{margin-top:0;font-size:17px}
            .ai-notice{padding:12px 16px;border-radius:6px;margin-bottom:16px;font-size:13px}
            .ai-notice.success{background:#edfaef;border-left:4px solid #27ae60;color:#145a32}
            .ai-notice.error{background:#fdf2f2;border-left:4px solid #e74c3c;color:#721c24}
            .ai-notice a{color:inherit;font-weight:700}
            .ai-info{background:#e8f4fd;border-left:4px solid #3498db;padding:12px 16px;border-radius:0 6px 6px 0;font-size:13px;color:#1a5276;margin-bottom:18px;line-height:1.7}
            .ai-warning{background:#fff8e1;border-left:4px solid #f39c12;padding:12px 16px;border-radius:0 6px 6px 0;font-size:13px;color:#6d4c00;margin-bottom:18px;line-height:1.7}
            .ai-input{width:100%;padding:8px 12px;border:1px solid #ccc;border-radius:5px;font-size:13px;box-sizing:border-box}
            .ai-textarea{width:100%;padding:8px 12px;border:1px solid #ccc;border-radius:5px;font-size:13px;box-sizing:border-box;resize:vertical}
            .ai-select{padding:7px 10px;border:1px solid #ccc;border-radius:5px;font-size:13px}
            .ai-btn{display:inline-block;padding:10px 24px;background:#0073aa;color:#fff!important;border:none;border-radius:5px;font-size:14px;cursor:pointer;text-decoration:none;font-weight:600}
            .ai-btn:hover{background:#005f8d}
            .ai-btn.green{background:#27ae60}.ai-btn.green:hover{background:#1e8449}
            .ai-table{width:100%;border-collapse:collapse}
            .ai-table th{text-align:left;padding:10px 12px 10px 0;width:160px;vertical-align:top;padding-top:16px;font-size:13px;color:#333}
            .ai-table td{padding:8px 0}
            .ai-desc{color:#777;font-size:12px;margin:4px 0 0;line-height:1.5}
            .ai-tabs{display:flex;border-bottom:2px solid #0073aa;margin-top:16px;flex-wrap:wrap}
            .ai-tab{padding:10px 18px;cursor:pointer;text-decoration:none!important;color:#555!important;border-radius:6px 6px 0 0;font-size:13px;font-weight:500}
            .ai-tab.active{background:#0073aa;color:#fff!important}
            .ai-tab:hover:not(.active){background:#f0f0f0;color:#333!important}
            .ai-apikey{font-family:monospace;background:#f5f5f5;padding:10px 14px;border-radius:5px;font-size:13px;border:1px solid #ddd;word-break:break-all;display:block;margin:8px 0}
            .ai-copy-btn{padding:6px 14px;background:#555;color:#fff;border:none;border-radius:4px;cursor:pointer;font-size:12px;margin-left:8px}
            .ai-copy-btn:hover{background:#333}
            .ai-badge{display:inline-block;padding:2px 8px;border-radius:10px;font-size:11px;font-weight:700;background:#27ae60;color:#fff;margin-left:6px;vertical-align:middle}
            .ai-badge.blue{background:#2980b9}
        ' );
    }

    /* ═══════════════════════════════════════
       PAGE RENDER
    ═══════════════════════════════════════ */
    public function render_page() {
        $tab    = isset( $_GET['tab'] ) ? sanitize_key( $_GET['tab'] ) : 'extension';
        $markup = (float) get_option( 'alibaba_importer_markup', 2.0 );
        ?>
        <div class="wrap ai-wrap">
            <h1>📦 Alibaba Product Importer</h1>
            <div class="ai-tabs">
                <a href="?page=alibaba-importer&tab=extension" class="ai-tab <?= $tab==='extension'?'active':'' ?>">🔌 Chrome Extension <span class="ai-badge blue">NEW</span></a>
                <a href="?page=alibaba-importer&tab=manual"    class="ai-tab <?= $tab==='manual'   ?'active':'' ?>">✍️ Manual Import</a>
                <a href="?page=alibaba-importer&tab=settings"  class="ai-tab <?= $tab==='settings' ?'active':'' ?>">⚙️ Settings</a>
            </div>
            <?php
            if ( $tab === 'extension' ) $this->tab_extension();
            if ( $tab === 'manual' )    $this->tab_manual( $markup );
            if ( $tab === 'settings' )  $this->tab_settings( $markup );
            ?>
        </div>
        <script>
        function copyText(id) {
            const el = document.getElementById(id);
            navigator.clipboard.writeText(el.innerText || el.value).then(() => {
                event.target.textContent = '✅ Copied!';
                setTimeout(() => event.target.textContent = 'Copy', 1500);
            });
        }
        </script>
        <?php
    }

    /* ── Tab: Extension Setup ── */
    private function tab_extension() {
        $api_key  = get_option( 'alibaba_importer_api_key', '' );
        $endpoint = get_rest_url( null, 'alibaba-importer/v1/import' );
        ?>
        <div class="ai-card">
            <h2>🔌 Chrome Extension Setup</h2>
            <div class="ai-info">
                Chrome Extension install করুন, তারপর নিচের API Key ও Endpoint URL দিয়ে connect করুন।
                এরপর Alibaba-র যেকোনো product পেজে গিয়ে extension icon click করলেই product import হবে।
            </div>

            <h3>Step 1 — Extension-এ এই তথ্যগুলো দিন</h3>
            <table class="ai-table">
                <tr>
                    <th>WordPress URL</th>
                    <td>
                        <code id="site-url" class="ai-apikey"><?= esc_url( get_site_url() ) ?></code>
                        <button class="ai-copy-btn" onclick="copyText('site-url')">Copy</button>
                    </td>
                </tr>
                <tr>
                    <th>API Key</th>
                    <td>
                        <code id="api-key" class="ai-apikey"><?= esc_html( $api_key ) ?></code>
                        <button class="ai-copy-btn" onclick="copyText('api-key')">Copy</button>
                        <p class="ai-desc">⚠️ এই key কাউকে দেবেন না — এটা দিয়ে product add করা যায়।</p>
                    </td>
                </tr>
            </table>

            <hr style="border:none;border-top:1px solid #eee;margin:20px 0">
            <h3>Step 2 — API Key Regenerate (প্রয়োজনে)</h3>
            <form method="post" action="<?= esc_url( admin_url( 'admin-post.php' ) ) ?>">
                <?php wp_nonce_field( 'alibaba_settings_nonce' ); ?>
                <input type="hidden" name="action" value="alibaba_settings">
                <input type="hidden" name="regenerate_key" value="1">
                <input type="hidden" name="markup" value="<?= esc_attr( get_option( 'alibaba_importer_markup', 2.0 ) ) ?>">
                <input type="hidden" name="default_category" value="<?= esc_attr( get_option( 'alibaba_importer_category', 0 ) ) ?>">
                <button type="submit" class="ai-btn" style="background:#c0392b"
                    onclick="return confirm('API Key পরিবর্তন হবে — extension-এ নতুন key দিতে হবে।')">
                    🔄 নতুন API Key তৈরি করুন
                </button>
            </form>
        </div>
        <?php
    }

    /* ── Tab: Manual Import ── */
    private function tab_manual( $markup ) {
        ?>
        <div class="ai-card">
            <?php $this->show_notices( 'manual' ); ?>
            <h2>✍️ Manual Import</h2>
            <form method="post" action="<?= esc_url( admin_url( 'admin-post.php' ) ) ?>">
                <?php wp_nonce_field( 'alibaba_manual_import_nonce' ); ?>
                <input type="hidden" name="action" value="alibaba_manual_import">
                <table class="ai-table">
                    <tr>
                        <th><label for="m_title">Title <span style="color:red">*</span></label></th>
                        <td><input type="text" id="m_title" name="m_title" class="ai-input" required placeholder="Alibaba থেকে copy করুন"></td>
                    </tr>
                    <tr>
                        <th><label for="m_description">Description</label></th>
                        <td><textarea id="m_description" name="m_description" class="ai-textarea" rows="5" placeholder="Product description..."></textarea></td>
                    </tr>
                    <tr>
                        <th><label for="m_alibaba_price">Cost Price ($)</label></th>
                        <td>
                            <input type="number" id="m_alibaba_price" name="m_alibaba_price" class="ai-input" step="0.01" min="0" style="width:140px" placeholder="0.00">
                            <p class="ai-desc">Markup ×<?= $markup ?> apply করে selling price বের হবে</p>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="m_selling_price">Selling Price ($)</label></th>
                        <td>
                            <input type="number" id="m_selling_price" name="m_selling_price" class="ai-input" step="0.01" min="0" style="width:140px" placeholder="0.00">
                            <p class="ai-desc">নিজে দিতে চাইলে এখানে দিন — cost price override হবে</p>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="m_image_urls">Image URLs</label></th>
                        <td>
                            <textarea id="m_image_urls" name="m_image_urls" class="ai-textarea" rows="5" placeholder="প্রতিটি URL আলাদা লাইনে&#10;https://....jpg&#10;https://....jpg"></textarea>
                            <p class="ai-desc">Alibaba-তে image-এ right click → "Copy image address"</p>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="m_source_url">Alibaba URL</label></th>
                        <td><input type="url" id="m_source_url" name="m_source_url" class="ai-input" placeholder="https://www.alibaba.com/product-detail/..."></td>
                    </tr>
                    <tr>
                        <th>Status</th>
                        <td>
                            <select name="m_status" class="ai-select">
                                <option value="draft">Draft</option>
                                <option value="publish">Publish</option>
                            </select>
                        </td>
                    </tr>
                    <tr>
                        <th>Images Download</th>
                        <td>
                            <select name="m_import_images" class="ai-select">
                                <option value="yes">হ্যাঁ — Media Library-তে save করো</option>
                                <option value="no">না</option>
                            </select>
                        </td>
                    </tr>
                </table>
                <p><button type="submit" class="ai-btn green">✅ Product তৈরি করুন</button></p>
            </form>
        </div>
        <?php
    }

    /* ── Tab: Settings ── */
    private function tab_settings( $markup ) {
        ?>
        <div class="ai-card">
            <?php if ( isset( $_GET['saved'] ) ) echo '<div class="ai-notice success">✅ Settings save হয়েছে!</div>'; ?>
            <h2>⚙️ Settings</h2>
            <form method="post" action="<?= esc_url( admin_url( 'admin-post.php' ) ) ?>">
                <?php wp_nonce_field( 'alibaba_settings_nonce' ); ?>
                <input type="hidden" name="action" value="alibaba_settings">
                <table class="ai-table">
                    <tr>
                        <th><label for="markup">Price Markup</label></th>
                        <td>
                            <input type="number" id="markup" name="markup" value="<?= esc_attr( $markup ) ?>" step="0.1" min="1" max="50" style="width:100px" class="ai-input">
                            <p class="ai-desc">Cost × markup = selling price &nbsp;|&nbsp; Example: $5 × 2.5 = $12.50</p>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="default_category">Default Category</label></th>
                        <td>
                            <?php wp_dropdown_categories( [ 'show_option_none' => '— none —', 'option_none_value' => 0, 'selected' => get_option( 'alibaba_importer_category', 0 ), 'id' => 'default_category', 'name' => 'default_category', 'taxonomy' => 'product_cat', 'hide_empty' => false, 'class' => 'ai-select' ] ); ?>
                        </td>
                    </tr>
                </table>
                <p><button type="submit" class="ai-btn">💾 Save</button></p>
            </form>
        </div>
        <?php
    }

    private function show_notices( $tab = '' ) {
        if ( isset( $_GET['imported'] ) ) {
            $pid = intval( $_GET['imported'] );
            echo '<div class="ai-notice success">✅ Product তৈরি! <a href="' . esc_url( admin_url( 'post.php?post=' . $pid . '&action=edit' ) ) . '">Edit</a> | <a href="' . esc_url( get_permalink( $pid ) ) . '" target="_blank">View</a></div>';
        }
        if ( isset( $_GET['error'] ) ) {
            echo '<div class="ai-notice error">❌ ' . esc_html( urldecode( $_GET['error'] ) ) . '</div>';
        }
    }

    /* ═══════════════════════════════════════
       HANDLERS
    ═══════════════════════════════════════ */
    public function handle_manual_import() {
        if ( ! wp_verify_nonce( $_POST['_wpnonce'], 'alibaba_manual_import_nonce' ) ) wp_die( 'Security check failed' );
        if ( ! current_user_can( 'manage_woocommerce' ) ) wp_die( 'Unauthorized' );

        $title       = sanitize_text_field( $_POST['m_title'] );
        $description = wp_kses_post( $_POST['m_description'] );
        $cost        = floatval( $_POST['m_alibaba_price'] ?? 0 );
        $selling     = floatval( $_POST['m_selling_price'] ?? 0 );
        $images      = array_filter( array_map( 'trim', explode( "\n", $_POST['m_image_urls'] ) ) );
        $source_url  = esc_url_raw( $_POST['m_source_url'] );
        $status      = in_array( $_POST['m_status'], [ 'draft', 'publish' ] ) ? $_POST['m_status'] : 'draft';
        $import_imgs = $_POST['m_import_images'] === 'yes';

        if ( empty( $title ) ) {
            wp_redirect( admin_url( 'admin.php?page=alibaba-importer&tab=manual&error=' . urlencode( 'Title দেওয়া আবশ্যক।' ) ) );
            exit;
        }

        $markup  = (float) get_option( 'alibaba_importer_markup', 2.0 );
        $regular = $selling > 0 ? $selling : ( $cost > 0 ? round( $cost * $markup, 2 ) : 0 );

        $data = [ 'title' => $title, 'description' => $description, 'price' => $cost, 'images' => array_values( $images ), 'source_url' => $source_url ];
        $pid  = $this->create_product( $data, $regular > 0 ? $regular : null, $status, $import_imgs );

        if ( is_wp_error( $pid ) ) {
            wp_redirect( admin_url( 'admin.php?page=alibaba-importer&tab=manual&error=' . urlencode( $pid->get_error_message() ) ) );
            exit;
        }

        wp_redirect( admin_url( 'admin.php?page=alibaba-importer&tab=manual&imported=' . $pid ) );
        exit;
    }

    public function save_settings() {
        if ( ! wp_verify_nonce( $_POST['_wpnonce'], 'alibaba_settings_nonce' ) ) wp_die( 'Security check failed' );
        if ( ! current_user_can( 'manage_woocommerce' ) ) wp_die( 'Unauthorized' );

        if ( ! empty( $_POST['regenerate_key'] ) ) {
            update_option( 'alibaba_importer_api_key', bin2hex( random_bytes( 20 ) ) );
            wp_redirect( admin_url( 'admin.php?page=alibaba-importer&tab=extension&saved=1' ) );
            exit;
        }

        update_option( 'alibaba_importer_markup',   max( 1, floatval( $_POST['markup'] ) ) );
        update_option( 'alibaba_importer_category', intval( $_POST['default_category'] ) );

        wp_redirect( admin_url( 'admin.php?page=alibaba-importer&tab=settings&saved=1' ) );
        exit;
    }

    /* ═══════════════════════════════════════
       PRODUCT CREATION
    ═══════════════════════════════════════ */
    private function create_product( $data, $regular_price, $status, $import_imgs ) {
        if ( ! class_exists( 'WC_Product_Simple' ) ) return new WP_Error( 'wc', 'WooCommerce active নেই।' );

        $cat_id      = (int) get_option( 'alibaba_importer_category', 0 );
        $source_line = ! empty( $data['source_url'] )
            ? "\n\n<p style='font-size:12px;color:#999;'>Source: <a href='" . esc_url( $data['source_url'] ) . "' target='_blank' rel='nofollow'>View on Alibaba</a></p>"
            : '';

        $product = new WC_Product_Simple();
        $product->set_name( $data['title'] );
        $product->set_description( wp_kses_post( $data['description'] ) . $source_line );
        $product->set_short_description( wp_trim_words( wp_strip_all_tags( $data['description'] ), 40, '...' ) );
        $product->set_status( $status );
        $product->set_catalog_visibility( 'visible' );
        if ( $regular_price > 0 ) $product->set_regular_price( (string) $regular_price );
        if ( $cat_id > 0 ) $product->set_category_ids( [ $cat_id ] );

        $pid = $product->save();

        update_post_meta( $pid, '_alibaba_source_url',  esc_url_raw( $data['source_url'] ?? '' ) );
        update_post_meta( $pid, '_alibaba_cost_price',  $data['price'] ?? 0 );
        update_post_meta( $pid, '_alibaba_markup_used', get_option( 'alibaba_importer_markup', 2.0 ) );

        if ( $import_imgs && ! empty( $data['images'] ) ) {
            $uploaded = $this->import_images( $pid, $data['images'], $data['title'] );
            if ( ! empty( $uploaded ) ) $this->append_images_to_description( $pid, $uploaded );
        }

        return $pid;
    }

    private function import_images( $pid, $urls, $title, $download = true ) {
        if ( $download ) {
            require_once ABSPATH . 'wp-admin/includes/media.php';
            require_once ABSPATH . 'wp-admin/includes/file.php';
            require_once ABSPATH . 'wp-admin/includes/image.php';
        }

        $gallery      = [];
        $uploaded_ids = [];
        $first        = true;
        $count        = 0;

        foreach ( array_slice( $urls, 0, 10 ) as $raw ) {
            $url = strtok( trim( $raw ), '?' );
            if ( ! filter_var( $url, FILTER_VALIDATE_URL ) ) continue;

            if ( $download ) {
                $id = media_sideload_image( $url, $pid, sanitize_text_field( $title ), 'id' );
                if ( is_wp_error( $id ) ) continue;
            } else {
                $id = wp_insert_attachment( [ 'post_title' => $title, 'post_status' => 'inherit', 'post_parent' => $pid, 'guid' => $url ], false, $pid );
            }

            $uploaded_ids[] = $id;
            if ( $first ) { set_post_thumbnail( $pid, $id ); $first = false; }
            else $gallery[] = $id;

            if ( ++$count >= 8 ) break;
        }

        if ( ! empty( $gallery ) ) update_post_meta( $pid, '_product_image_gallery', implode( ',', $gallery ) );

        return $uploaded_ids;
    }

    // Append self-hosted (already uploaded) images into the product description
    private function append_images_to_description( $pid, $uploaded_ids ) {
        if ( empty( $uploaded_ids ) ) return;

        $product = wc_get_product( $pid );
        if ( ! $product ) return;

        $imgs_html = "\n\n<div class=\"alibaba-desc-gallery\">";
        foreach ( $uploaded_ids as $id ) {
            $src = wp_get_attachment_image_url( $id, 'large' );
            if ( $src ) {
                $imgs_html .= "\n<p><img src='" . esc_url( $src ) . "' alt='' style='max-width:100%;height:auto;' /></p>";
            }
        }
        $imgs_html .= "\n</div>";

        $product->set_description( $product->get_description() . $imgs_html );
        $product->save();
    }
}

new Alibaba_Product_Importer();
