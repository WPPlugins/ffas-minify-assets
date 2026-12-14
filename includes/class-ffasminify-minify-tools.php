<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class FFASMINIFY_Minify_Tools {

    public static function register_settings() {
        register_setting(
            'ffasminify_minify',
            'ffasminify_minify_settings',
            array( 'sanitize_callback' => array( __CLASS__, 'sanitize_settings' ) )
        );
    }

    public static function sanitize_settings( $input ) {
        $input = is_array( $input ) ? $input : array();
        $clean = array();
        foreach ( array( 'apply_minified', 'minify_html', 'lcp_preload_enabled' ) as $key ) {
            $clean[ $key ] = in_array( $input[ $key ] ?? false, array( 1, true, '1' ), true ) ? 1 : 0;
        }
        foreach ( array( 'js_load_urls', 'exclude_urls' ) as $key ) {
            $clean[ $key ] = sanitize_textarea_field( $input[ $key ] ?? '' );
        }
        $mode = $input['js_load_mode'] ?? 'none';
        $clean['js_load_mode'] = in_array( $mode, array( 'async', 'defer' ), true ) ? $mode : 'none';
        $clean['lcp_preload_templates'] = array_values( array_intersect(
            array( 'home', 'blog', 'product', 'contact' ),
            array_filter( (array) ( $input['lcp_preload_templates'] ?? array() ), 'is_string' )
        ) );
        return $clean;
    }

    public static function handle_minify() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'You do not have permission to run minification.', 'ffas-minify-assets' ) );
        }

        check_admin_referer( 'ffasminify_minify_assets' );

        $type = isset( $_POST['asset_type'] ) ? sanitize_text_field( wp_unslash( $_POST['asset_type'] ) ) : '';
        if ( ! in_array( $type, array( 'css', 'js' ), true ) ) {
            wp_die( esc_html__( 'Invalid minify settings.', 'ffas-minify-assets' ) );
        }

        $targets = self::get_template_targets();
        if ( empty( $targets ) ) {
            $targets = array(
                'home' => array(
                    'label' => __( 'Home', 'ffas-minify-assets' ),
                    'url'   => home_url( '/' ),
                ),
            );
        }

        $timestamp = current_time( 'mysql' );
        $pages = array();
        foreach ( $targets as $key => $target ) {
            $assets = self::discover_assets_for_url( $target['url'] );
            $urls = $type === 'css' ? $assets['css'] : $assets['js'];
            $urls = self::resolve_source_urls( $urls, $type );
            $urls = self::filter_wp_content_assets( $urls );
            $page_result = empty( $assets['errors'] ) ? self::run_minify( $urls, $type, $key ) : array( 'errors' => array(), 'outputs' => array() );
            if ( ! empty( $assets['errors'] ) ) {
                $page_result['errors'] = array_merge( $page_result['errors'], $assets['errors'] );
            }
            $page_result['label'] = $target['label'];
            $page_result['page_url'] = $target['url'];
            $pages[ $key ] = $page_result;
        }

        $results = get_option( 'ffasminify_minify_last_result', array() );
        if ( is_array( $results ) && isset( $results['type'] ) ) {
            $results = array(
                $results['type'] => $results,
            );
        }
        if ( ! is_array( $results ) ) {
            $results = array();
        }
        $results[ $type ] = array(
            'type' => $type,
            'mode' => 'separate',
            'timestamp' => $timestamp,
            'pages' => $pages,
        );
        update_option( 'ffasminify_minify_last_result', $results );

        wp_safe_redirect( admin_url( 'admin.php?page=ffasminify-minify-tools&ffasminify_minify=done' ) );
        exit;
    }



    public static function handle_clear() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'You do not have permission to clear minified files.', 'ffas-minify-assets' ) );
        }

        check_admin_referer( 'ffasminify_clear_minify' );

        self::clear_minified_files();

        wp_safe_redirect( add_query_arg( '_ffasminify_notice', wp_create_nonce( 'ffasminify_notice' ), admin_url( 'admin.php?page=ffasminify-minify-tools&ffasminify_minify=files_cleared' ) ) );
        exit;
    }

    public static function handle_clear_files() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'You do not have permission to clear minified files.', 'ffas-minify-assets' ) );
        }

        check_admin_referer( 'ffasminify_clear_minify_files' );

        self::clear_minified_files();

        wp_safe_redirect( add_query_arg( '_ffasminify_notice', wp_create_nonce( 'ffasminify_notice' ), admin_url( 'admin.php?page=ffasminify-minify-tools&ffasminify_minify=files_cleared' ) ) );
        exit;
    }

    public static function filter_style_src( $src, $handle ) {
        return self::maybe_swap_asset( $src, 'css' );
    }

    public static function filter_script_src( $src, $handle ) {
        return self::maybe_swap_asset( $src, 'js' );
    }

    public static function filter_script_tag( $tag, $handle, $src ) {
        return self::maybe_add_js_attribute( $tag, $src, $handle );
    }

    public static function register_html_filter() {
        if ( ! self::is_html_minify_enabled() ) {
            return;
        }

        if ( is_admin() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
            return;
        }

        if ( is_feed() || is_preview() || ( function_exists( 'is_customize_preview' ) && is_customize_preview() ) ) {
            return;
        }

        add_filter( 'wp_template_enhancement_output_buffer', array( __CLASS__, 'minify_html_output' ) );
    }

    public static function minify_html_output( $buffer ) {
        $html = new WP_HTML_Tag_Processor( $buffer );
        if ( ! $html->next_tag() || 'HTML' !== $html->get_tag() || ! $html->next_tag() || 'HEAD' !== $html->get_tag() ) {
            return $buffer;
        }

        // Stop at the first non-metadata element. Never rewrite body text or inline code.
        while ( $html->next_token() ) {
            if ( '#text' === $html->get_token_type() && '' === trim( $html->get_modifiable_text(), " \t\r\n\f" ) ) {
                $html->set_modifiable_text( '' );
            } elseif ( $html->is_tag_closer() || ! in_array( $html->get_tag(), array( 'META', 'LINK', 'BASE' ), true ) ) {
                break;
            }
        }
        return $html->get_updated_html();
    }

    public static function render_page() {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }

        $results = get_option( 'ffasminify_minify_last_result', array() );
        if ( is_array( $results ) && isset( $results['type'] ) ) {
            $results = array(
                $results['type'] => $results,
            );
        }
        if ( ! is_array( $results ) ) {
            $results = array();
        }
        $css_result = isset( $results['css'] ) && is_array( $results['css'] ) ? $results['css'] : array();
        $js_result = isset( $results['js'] ) && is_array( $results['js'] ) ? $results['js'] : array();
        $settings = get_option( 'ffasminify_minify_settings', array() );
        $apply = ! empty( $settings['apply_minified'] );
        $html_minify = ! empty( $settings['minify_html'] );
        $js_load_mode = isset( $settings['js_load_mode'] ) ? $settings['js_load_mode'] : 'none';
        if ( ! in_array( $js_load_mode, array( 'none', 'async', 'defer' ), true ) ) {
            $js_load_mode = 'none';
        }
        $js_load_urls = isset( $settings['js_load_urls'] ) ? $settings['js_load_urls'] : '';
        $exclude_urls = isset( $settings['exclude_urls'] ) ? $settings['exclude_urls'] : '';
        $lcp_enabled = ! empty( $settings['lcp_preload_enabled'] );
        $lcp_templates = isset( $settings['lcp_preload_templates'] ) && is_array( $settings['lcp_preload_templates'] ) ? $settings['lcp_preload_templates'] : array();
        $template_targets = self::get_template_targets();
        $notice_valid = isset( $_GET['_ffasminify_notice'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_ffasminify_notice'] ) ), 'ffasminify_notice' );
        $action = $notice_valid && isset( $_GET['ffasminify_minify'] ) ? sanitize_text_field( wp_unslash( $_GET['ffasminify_minify'] ) ) : '';
        ?>
        <div class="wrap ffasminify-wrap">
            <h1><?php esc_html_e( 'Minify Tools', 'ffas-minify-assets' ); ?></h1>
            <p><?php esc_html_e( 'Generate minified CSS or JavaScript files from assets discovered on key templates (home, blog, product, contact).', 'ffas-minify-assets' ); ?></p>
            <p><strong><?php esc_html_e( 'Best practice:', 'ffas-minify-assets' ); ?></strong> <?php esc_html_e( 'Minify files separately for better caching and fewer breakages.', 'ffas-minify-assets' ); ?></p>
            <p class="description"><?php esc_html_e( 'Only assets inside wp-content (themes, plugins, uploads) are eligible for minification. Already minified or dynamic assets are skipped automatically.', 'ffas-minify-assets' ); ?></p>

            <?php if ( $action === 'cleared' ) : ?>
                <div class="notice notice-success is-dismissible">
                    <p><?php esc_html_e( 'Minified files cleared.', 'ffas-minify-assets' ); ?></p>
                </div>
            <?php elseif ( $action === 'files_cleared' ) : ?>
                <div class="notice notice-success is-dismissible">
                    <p><?php esc_html_e( 'Minified files cleared. Settings kept in place.', 'ffas-minify-assets' ); ?></p>
                </div>
            <?php endif; ?>

            <div class="ffasminify-step">
                <form method="post" action="options.php" class="ffasminify-step-form">
                <?php settings_fields( 'ffasminify_minify' ); ?>
                <div class="ffasminify-step-title"><?php esc_html_e( 'Step 1 - Choose what to apply', 'ffas-minify-assets' ); ?></div>
                <p>
                    <label>
                        <input type="checkbox" name="ffasminify_minify_settings[apply_minified]" value="1" <?php checked( $apply ); ?> />
                        <?php esc_html_e( 'Apply minified assets on the front-end.', 'ffas-minify-assets' ); ?>
                    </label>
                </p>
                <?php if ( function_exists( 'wp_start_template_enhancement_output_buffer' ) ) : ?>
                <p>
                    <label>
                        <input type="checkbox" name="ffasminify_minify_settings[minify_html]" value="1" <?php checked( $html_minify ); ?> />
                        <?php esc_html_e( 'Minify HTML before sending it to the browser.', 'ffas-minify-assets' ); ?>
                    </label>
                </p>
                <?php else : ?>
                    <p class="description"><?php esc_html_e( 'HTML optimisation requires WordPress 6.9 or later.', 'ffas-minify-assets' ); ?></p>
                <?php endif; ?>
                <p>
                    <label>
                        <input type="checkbox" name="ffasminify_minify_settings[lcp_preload_enabled]" value="1" <?php checked( $lcp_enabled ); ?> />
                        <?php esc_html_e( 'Preload the featured image on selected templates.', 'ffas-minify-assets' ); ?>
                    </label>
                </p>
                <?php if ( ! empty( $template_targets ) ) : ?>
                    <div class="ffasminify-tool-input">
                        <label><?php esc_html_e( 'Templates for LCP preload', 'ffas-minify-assets' ); ?></label>
                        <?php foreach ( $template_targets as $key => $target ) : ?>
                            <label style="display:block;">
                                <input type="checkbox" name="ffasminify_minify_settings[lcp_preload_templates][]" value="<?php echo esc_attr( $key ); ?>" <?php checked( in_array( $key, $lcp_templates, true ) ); ?> />
                                <?php echo esc_html( $target['label'] ); ?>
                            </label>
                        <?php endforeach; ?>
                        <p class="description"><?php esc_html_e( 'If no template is selected, preload runs on Home/Blog/Singular pages.', 'ffas-minify-assets' ); ?></p>
                    </div>
                <?php endif; ?>

                <div class="ffasminify-step-title"><?php esc_html_e( 'Step 2 - JavaScript loading', 'ffas-minify-assets' ); ?></div>
                <div class="ffasminify-tool-input">
                    <label><?php esc_html_e( 'Choose async or defer', 'ffas-minify-assets' ); ?></label>
                    <label><input type="radio" name="ffasminify_minify_settings[js_load_mode]" value="none" <?php checked( $js_load_mode, 'none' ); ?> /> <?php esc_html_e( 'Do not add async/defer', 'ffas-minify-assets' ); ?></label><br />
                    <label><input type="radio" name="ffasminify_minify_settings[js_load_mode]" value="async" <?php checked( $js_load_mode, 'async' ); ?> /> <?php esc_html_e( 'Add async to JS files', 'ffas-minify-assets' ); ?></label><br />
                    <label><input type="radio" name="ffasminify_minify_settings[js_load_mode]" value="defer" <?php checked( $js_load_mode, 'defer' ); ?> /> <?php esc_html_e( 'Add defer to JS files', 'ffas-minify-assets' ); ?></label>
                    <p class="description"><?php esc_html_e( 'Async/defer is applied when minified assets are active.', 'ffas-minify-assets' ); ?></p>
                </div>
                <div class="ffasminify-tool-input">
                    <label for="ffasminify-minify-js-urls"><?php esc_html_e( 'Only apply to these JS URLs (one per line)', 'ffas-minify-assets' ); ?></label>
                    <textarea id="ffasminify-minify-js-urls" class="large-text code" name="ffasminify_minify_settings[js_load_urls]" rows="4" placeholder="https://example.com/wp-content/theme/file.js"><?php echo esc_textarea( $js_load_urls ); ?></textarea>
                    <p class="description"><?php esc_html_e( 'Leave empty to apply to all minified JS files.', 'ffas-minify-assets' ); ?></p>
                </div>
                <div class="ffasminify-tool-input">
                    <label for="ffasminify-minify-exclude"><?php esc_html_e( 'Exclude these asset URLs from minification (one per line)', 'ffas-minify-assets' ); ?></label>
                    <textarea id="ffasminify-minify-exclude" class="large-text code" name="ffasminify_minify_settings[exclude_urls]" rows="4" placeholder="https://example.com/wp-content/plugins/plugin/file.js"><?php echo esc_textarea( $exclude_urls ); ?></textarea>
                    <p class="description"><?php esc_html_e( 'Use full URLs or paths. Add * at the end to match prefixes. Auto-skipped assets (already minified or dynamic) do not need to be added here.', 'ffas-minify-assets' ); ?></p>
                </div>

                <div class="ffasminify-step-title"><?php esc_html_e( 'Step 3 - Save minify settings / Clear minified files', 'ffas-minify-assets' ); ?></div>
                <div class="ffasminify-step-actions">
                    <?php submit_button( __( 'Save minify settings', 'ffas-minify-assets' ), 'secondary', 'submit', false ); ?>
                    <p class="description"><?php esc_html_e( 'Safeguard: Only assets with generated minified versions are swapped.', 'ffas-minify-assets' ); ?></p>
                </div>
            </form>
            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="ffasminify-step-inline">
                <?php wp_nonce_field( 'ffasminify_clear_minify_files' ); ?>
                <input type="hidden" name="action" value="ffasminify_clear_minify_files" />
                <?php submit_button( __( 'Clear minified files', 'ffas-minify-assets' ), 'secondary', 'submit', false ); ?>
                <p class="description"><?php esc_html_e( 'Clears generated files only. Settings stay the same.', 'ffas-minify-assets' ); ?></p>
            </form>
            </div>

            <div class="ffasminify-metrics-grid ffasminify-step-grid">
                <div class="ffasminify-card ffasminify-step">
                    <div class="ffasminify-step-title"><?php esc_html_e( 'Step 4 - Minify CSS', 'ffas-minify-assets' ); ?></div>
                    <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="ffasminify-step-form">
                        <?php wp_nonce_field( 'ffasminify_minify_assets' ); ?>
                        <input type="hidden" name="action" value="ffasminify_minify_assets" />
                        <input type="hidden" name="asset_type" value="css" />
                        <input type="hidden" name="mode" value="separate" />
                        <p><?php esc_html_e( 'Minify each CSS file separately (per template).', 'ffas-minify-assets' ); ?></p>
                        <?php submit_button( __( 'Generate minified CSS', 'ffas-minify-assets' ), 'primary', 'submit', false ); ?>
                    </form>
                    <?php if ( ! empty( $css_result ) ) : ?>
                        <div class="ffasminify-card ffasminify-step-result">
                            <p><strong><?php esc_html_e( 'Latest CSS result', 'ffas-minify-assets' ); ?></strong></p>
                            <p><strong><?php esc_html_e( 'Mode:', 'ffas-minify-assets' ); ?></strong> <?php echo esc_html( isset( $css_result['mode'] ) ? $css_result['mode'] : '' ); ?></p>
                            <p><strong><?php esc_html_e( 'Generated at:', 'ffas-minify-assets' ); ?></strong> <?php echo esc_html( isset( $css_result['timestamp'] ) ? $css_result['timestamp'] : '' ); ?></p>
                            <?php if ( ! empty( $css_result['pages'] ) ) : ?>
                                <?php foreach ( $css_result['pages'] as $page_key => $page_result ) : ?>
                                    <p><strong><?php esc_html_e( 'Page:', 'ffas-minify-assets' ); ?></strong> <?php echo esc_html( $page_result['label'] ); ?><?php echo ! empty( $page_result['page_url'] ) ? ' - ' . esc_html( $page_result['page_url'] ) : ''; ?></p>
                                    <p><strong><?php esc_html_e( 'Storage folder:', 'ffas-minify-assets' ); ?></strong> <code><?php echo esc_html( self::minify_page_dir( $page_key ) ); ?></code></p>
                                    <p><strong><?php esc_html_e( 'Public URL base:', 'ffas-minify-assets' ); ?></strong> <code><?php echo esc_html( self::minify_page_url_base( $page_key ) ); ?></code></p>
                                    <?php if ( ! empty( $page_result['outputs'] ) ) : ?>
                                        <p><?php esc_html_e( 'Output files:', 'ffas-minify-assets' ); ?></p>
                                        <ul class="ffasminify-asset-list">
                                            <?php foreach ( $page_result['outputs'] as $output ) : ?>
                                                <?php
                                                $path = isset( $output['path'] ) ? $output['path'] : '';
                                                $missing = $path ? ! file_exists( $path ) : false;
                                                ?>
                                                <li>
                                                    <code><?php echo esc_html( $output['url'] ); ?></code>
                                                    <?php echo ! empty( $output['size'] ) ? esc_html( '(' . round( $output['size'] / 1024 ) . ' KB)' ) : ''; ?>
                                                    <?php if ( $missing ) : ?>
                                                        <span class="description"><?php esc_html_e( '(missing on disk)', 'ffas-minify-assets' ); ?></span>
                                                    <?php endif; ?>
                                                </li>
                                            <?php endforeach; ?>
                                        </ul>
                                    <?php endif; ?>
                                    <?php if ( ! empty( $page_result['errors'] ) ) : ?>
                                        <p><?php esc_html_e( 'Errors:', 'ffas-minify-assets' ); ?></p>
                                        <ul class="ffasminify-asset-list">
                                            <?php foreach ( $page_result['errors'] as $error ) : ?>
                                                <li><code><?php echo esc_html( $error ); ?></code></li>
                                            <?php endforeach; ?>
                                        </ul>
                                    <?php endif; ?>
                                    <?php if ( ! empty( $page_result['excluded'] ) ) : ?>
                                        <p><?php esc_html_e( 'Excluded assets:', 'ffas-minify-assets' ); ?></p>
                                        <ul class="ffasminify-asset-list">
                                            <?php foreach ( $page_result['excluded'] as $excluded ) : ?>
                                                <li><code><?php echo esc_html( $excluded ); ?></code></li>
                                            <?php endforeach; ?>
                                        </ul>
                                    <?php endif; ?>
                                    <?php if ( ! empty( $page_result['auto_excluded'] ) ) : ?>
                                        <p><?php esc_html_e( 'Auto-skipped assets:', 'ffas-minify-assets' ); ?></p>
                                        <ul class="ffasminify-asset-list">
                                            <?php foreach ( $page_result['auto_excluded'] as $excluded ) : ?>
                                                <li><code><?php echo esc_html( $excluded ); ?></code></li>
                                            <?php endforeach; ?>
                                        </ul>
                                    <?php endif; ?>
                                <?php endforeach; ?>
                            <?php elseif ( ! empty( $css_result['outputs'] ) ) : ?>
                                <p><?php esc_html_e( 'Output files:', 'ffas-minify-assets' ); ?></p>
                                <ul class="ffasminify-asset-list">
                                    <?php foreach ( $css_result['outputs'] as $output ) : ?>
                                        <?php
                                        $path = isset( $output['path'] ) ? $output['path'] : '';
                                        $missing = $path ? ! file_exists( $path ) : false;
                                        ?>
                                        <li>
                                            <code><?php echo esc_html( $output['url'] ); ?></code>
                                            <?php echo ! empty( $output['size'] ) ? esc_html( '(' . round( $output['size'] / 1024 ) . ' KB)' ) : ''; ?>
                                            <?php if ( $missing ) : ?>
                                                <span class="description"><?php esc_html_e( '(missing on disk)', 'ffas-minify-assets' ); ?></span>
                                            <?php endif; ?>
                                        </li>
                                    <?php endforeach; ?>
                                </ul>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                </div>
                <div class="ffasminify-card ffasminify-step">
                    <div class="ffasminify-step-title"><?php esc_html_e( 'Step 5 - Minify JS', 'ffas-minify-assets' ); ?></div>
                    <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="ffasminify-step-form">
                        <?php wp_nonce_field( 'ffasminify_minify_assets' ); ?>
                        <input type="hidden" name="action" value="ffasminify_minify_assets" />
                        <input type="hidden" name="asset_type" value="js" />
                        <input type="hidden" name="mode" value="separate" />
                        <p><?php esc_html_e( 'Minify each JS file separately (per template).', 'ffas-minify-assets' ); ?></p>
                        <?php submit_button( __( 'Generate minified JS', 'ffas-minify-assets' ), 'primary', 'submit', false ); ?>
                    </form>
                    <?php if ( ! empty( $js_result ) ) : ?>
                        <div class="ffasminify-card ffasminify-step-result">
                            <p><strong><?php esc_html_e( 'Latest JS result', 'ffas-minify-assets' ); ?></strong></p>
                            <p><strong><?php esc_html_e( 'Mode:', 'ffas-minify-assets' ); ?></strong> <?php echo esc_html( isset( $js_result['mode'] ) ? $js_result['mode'] : '' ); ?></p>
                            <p><strong><?php esc_html_e( 'Generated at:', 'ffas-minify-assets' ); ?></strong> <?php echo esc_html( isset( $js_result['timestamp'] ) ? $js_result['timestamp'] : '' ); ?></p>
                            <?php if ( ! empty( $js_result['pages'] ) ) : ?>
                                <?php foreach ( $js_result['pages'] as $page_key => $page_result ) : ?>
                                    <p><strong><?php esc_html_e( 'Page:', 'ffas-minify-assets' ); ?></strong> <?php echo esc_html( $page_result['label'] ); ?><?php echo ! empty( $page_result['page_url'] ) ? ' - ' . esc_html( $page_result['page_url'] ) : ''; ?></p>
                                    <p><strong><?php esc_html_e( 'Storage folder:', 'ffas-minify-assets' ); ?></strong> <code><?php echo esc_html( self::minify_page_dir( $page_key ) ); ?></code></p>
                                    <p><strong><?php esc_html_e( 'Public URL base:', 'ffas-minify-assets' ); ?></strong> <code><?php echo esc_html( self::minify_page_url_base( $page_key ) ); ?></code></p>
                                    <?php if ( ! empty( $page_result['outputs'] ) ) : ?>
                                        <p><?php esc_html_e( 'Output files:', 'ffas-minify-assets' ); ?></p>
                                        <ul class="ffasminify-asset-list">
                                            <?php foreach ( $page_result['outputs'] as $output ) : ?>
                                                <?php
                                                $path = isset( $output['path'] ) ? $output['path'] : '';
                                                $missing = $path ? ! file_exists( $path ) : false;
                                                ?>
                                                <li>
                                                    <code><?php echo esc_html( $output['url'] ); ?></code>
                                                    <?php echo ! empty( $output['size'] ) ? esc_html( '(' . round( $output['size'] / 1024 ) . ' KB)' ) : ''; ?>
                                                    <?php if ( $missing ) : ?>
                                                        <span class="description"><?php esc_html_e( '(missing on disk)', 'ffas-minify-assets' ); ?></span>
                                                    <?php endif; ?>
                                                </li>
                                            <?php endforeach; ?>
                                        </ul>
                                    <?php endif; ?>
                                    <?php if ( ! empty( $page_result['errors'] ) ) : ?>
                                        <p><?php esc_html_e( 'Errors:', 'ffas-minify-assets' ); ?></p>
                                        <ul class="ffasminify-asset-list">
                                            <?php foreach ( $page_result['errors'] as $error ) : ?>
                                                <li><code><?php echo esc_html( $error ); ?></code></li>
                                            <?php endforeach; ?>
                                        </ul>
                                    <?php endif; ?>
                                    <?php if ( ! empty( $page_result['excluded'] ) ) : ?>
                                        <p><?php esc_html_e( 'Excluded assets:', 'ffas-minify-assets' ); ?></p>
                                        <ul class="ffasminify-asset-list">
                                            <?php foreach ( $page_result['excluded'] as $excluded ) : ?>
                                                <li><code><?php echo esc_html( $excluded ); ?></code></li>
                                            <?php endforeach; ?>
                                        </ul>
                                    <?php endif; ?>
                                    <?php if ( ! empty( $page_result['auto_excluded'] ) ) : ?>
                                        <p><?php esc_html_e( 'Auto-skipped assets:', 'ffas-minify-assets' ); ?></p>
                                        <ul class="ffasminify-asset-list">
                                            <?php foreach ( $page_result['auto_excluded'] as $excluded ) : ?>
                                                <li><code><?php echo esc_html( $excluded ); ?></code></li>
                                            <?php endforeach; ?>
                                        </ul>
                                    <?php endif; ?>
                                    <?php if ( ! empty( $page_result['skipped'] ) ) : ?>
                                        <p><?php esc_html_e( 'Skipped module files (kept separate to avoid import errors):', 'ffas-minify-assets' ); ?></p>
                                        <ul class="ffasminify-asset-list">
                                            <?php foreach ( $page_result['skipped'] as $skipped ) : ?>
                                                <li><code><?php echo esc_html( $skipped ); ?></code></li>
                                            <?php endforeach; ?>
                                        </ul>
                                    <?php endif; ?>
                                <?php endforeach; ?>
                            <?php elseif ( ! empty( $js_result['outputs'] ) ) : ?>
                                <p><?php esc_html_e( 'Output files:', 'ffas-minify-assets' ); ?></p>
                                <ul class="ffasminify-asset-list">
                                    <?php foreach ( $js_result['outputs'] as $output ) : ?>
                                        <?php
                                        $path = isset( $output['path'] ) ? $output['path'] : '';
                                        $missing = $path ? ! file_exists( $path ) : false;
                                        ?>
                                        <li>
                                            <code><?php echo esc_html( $output['url'] ); ?></code>
                                            <?php echo ! empty( $output['size'] ) ? esc_html( '(' . round( $output['size'] / 1024 ) . ' KB)' ) : ''; ?>
                                            <?php if ( $missing ) : ?>
                                                <span class="description"><?php esc_html_e( '(missing on disk)', 'ffas-minify-assets' ); ?></span>
                                            <?php endif; ?>
                                        </li>
                                    <?php endforeach; ?>
                                </ul>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
            <div class="ffasminify-card ffasminify-tools-section">
                <h3><?php esc_html_e( 'How it works', 'ffas-minify-assets' ); ?></h3>
                <p><?php esc_html_e( 'When you click Minify CSS or Minify JS, the plugin fetches key templates (home, blog, product, contact), extracts their assets, and generates minified versions for each template. Files are stored per template in the ffas-minify-assets folder under uploads and swapped only on pages where they were discovered.', 'ffas-minify-assets' ); ?></p>
                <p><?php esc_html_e( 'When a page, post, or product is updated, a background job regenerates minified files for that specific page so the map stays current.', 'ffas-minify-assets' ); ?></p>
                <p><?php esc_html_e( 'Auto-skips: already minified files, WordPress loader endpoints, and dynamic assets. Use the Exclude URLs list for anything you want to keep untouched.', 'ffas-minify-assets' ); ?></p>
            </div>
        </div>
        <?php
    }




    public static function maybe_schedule_regenerate( $post_id, $post ) {
        if ( wp_is_post_autosave( $post_id ) || wp_is_post_revision( $post_id ) ) {
            return;
        }

        if ( ! $post instanceof WP_Post ) {
            return;
        }

        if ( $post->post_status !== 'publish' ) {
            return;
        }

        if ( ! in_array( $post->post_type, array( 'page', 'post', 'product' ), true ) ) {
            return;
        }

        $settings = get_option( 'ffasminify_minify_settings', array() );
        if ( empty( $settings['apply_minified'] ) ) {
            return;
        }

        if ( wp_next_scheduled( 'ffasminify_minify_regenerate', array( $post_id ) ) ) {
            return;
        }

        wp_schedule_single_event( time() + 60, 'ffasminify_minify_regenerate', array( $post_id ) );
    }

    public static function handle_regenerate( $post_id ) {
        if ( ! self::is_apply_enabled() || 'publish' !== get_post_status( $post_id ) ) {
            return;
        }
        $post_id = intval( $post_id );
        if ( $post_id <= 0 ) {
            return;
        }

        $url = get_permalink( $post_id );
        if ( ! $url ) {
            return;
        }

        $page_key = self::get_page_key_for_post( $post_id );
        if ( $page_key === '' ) {
            return;
        }

        $assets = self::discover_assets_for_url( $url );
        $css_urls = self::resolve_source_urls( $assets['css'], 'css' );
        $js_urls = self::resolve_source_urls( $assets['js'], 'js' );

        $css_urls = self::filter_wp_content_assets( $css_urls );
        $js_urls = self::filter_wp_content_assets( $js_urls );

        if ( ! empty( $css_urls ) ) {
            self::run_minify( $css_urls, 'css', $page_key );
        }
        if ( ! empty( $js_urls ) ) {
            self::run_minify( $js_urls, 'js', $page_key );
        }
    }

    private static function get_template_targets() {
        $targets = array();
        $targets['home'] = array(
            'label' => __( 'Home', 'ffas-minify-assets' ),
            'url'   => home_url( '/' ),
        );

        $posts_page = intval( get_option( 'page_for_posts' ) );
        if ( $posts_page ) {
            $targets['blog'] = array(
                'label' => __( 'Blog', 'ffas-minify-assets' ),
                'url'   => get_permalink( $posts_page ),
            );
        }

        $contact = get_page_by_path( 'contact' );
        if ( ! $contact ) {
            $contact = get_page_by_path( 'contact-us' );
        }
        if ( $contact && 'publish' === $contact->post_status ) {
            $targets['contact'] = array(
                'label' => __( 'Contact', 'ffas-minify-assets' ),
                'url'   => get_permalink( $contact ),
            );
        }

        if ( class_exists( 'WooCommerce' ) ) {
            $products = get_posts( array(
                'post_type' => 'product',
                'post_status' => 'publish',
                'numberposts' => 1,
            ) );
            if ( ! empty( $products ) ) {
                $targets['product'] = array(
                    'label' => __( 'Product', 'ffas-minify-assets' ),
                    'url'   => get_permalink( $products[0] ),
                );
            }
        }

        return $targets;
    }

    private static function discover_assets_for_url( $url ) {
        $assets = array(
            'css' => array(),
            'js'  => array(),
            'errors' => array(),
        );

        if ( ! self::is_local_url( $url ) ) {
            $assets['errors'][] = __( 'Only public pages on this site can be scanned.', 'ffas-minify-assets' );
            return $assets;
        }
        $response = wp_remote_get( $url, array(
            'timeout' => 10,
            'redirection' => 0,
            'user-agent' => 'FFAS Minify Assets',
        ) );
        if ( is_wp_error( $response ) ) {
            $assets['errors'][] = sprintf(
                /* translators: 1: asset URL, 2: request error message. */
                __( 'Failed to fetch %1$s (%2$s).', 'ffas-minify-assets' ),
                $url,
                $response->get_error_message()
            );
            return $assets;
        }

        $code = wp_remote_retrieve_response_code( $response );
        if ( $code < 200 || $code >= 300 ) {
            $assets['errors'][] = sprintf(
                /* translators: 1: HTTP status code, 2: asset URL. */
                __( 'Received HTTP %1$d when fetching %2$s.', 'ffas-minify-assets' ),
                intval( $code ),
                $url
            );
            return $assets;
        }

        $html = wp_remote_retrieve_body( $response );
        if ( ! is_string( $html ) || $html === '' ) {
            $assets['errors'][] = sprintf(
                /* translators: %s: requested page URL. */
                __( 'Empty HTML response from %s.', 'ffas-minify-assets' ),
                $url
            );
            return $assets;
        }

        return self::extract_assets_from_html( $html, $url );
    }

    private static function extract_assets_from_html( $html, $page_url ) {
        $assets = array(
            'css' => array(),
            'js'  => array(),
            'errors' => array(),
        );

        if ( preg_match_all( '/<link\\b[^>]*rel=["\\\']stylesheet["\\\'][^>]*>/i', $html, $matches ) ) {
            foreach ( $matches[0] as $tag ) {
                if ( preg_match( '/href=["\\\']([^"\\\']+)["\\\']/i', $tag, $href_match ) ) {
                    $href = self::make_absolute_url( $href_match[1], $page_url );
                    if ( $href ) {
                        $assets['css'][] = $href;
                    }
                }
            }
        }

        if ( preg_match_all( '/<script\\b[^>]*src=["\\\']([^"\\\']+)["\\\'][^>]*>/i', $html, $matches ) ) {
            foreach ( $matches[1] as $src ) {
                $src = self::make_absolute_url( $src, $page_url );
                if ( $src ) {
                    $assets['js'][] = $src;
                }
            }
        }

        $assets['css'] = array_values( array_unique( $assets['css'] ) );
        $assets['js'] = array_values( array_unique( $assets['js'] ) );

        return $assets;
    }

    private static function make_absolute_url( $url, $page_url ) {
        return WP_Http::make_absolute_url( html_entity_decode( trim( $url ), ENT_QUOTES, 'UTF-8' ), $page_url );
    }

    private static function get_page_key_for_post( $post_id ) {
        $post = get_post( $post_id );
        if ( ! $post ) {
            return '';
        }

        $type = $post->post_type;
        if ( $type === 'page' ) {
            return 'page-' . $post_id;
        }
        if ( $type === 'product' ) {
            return 'product-' . $post_id;
        }
        return 'post-' . $post_id;
    }

    private static function get_page_keys_for_request() {
        $keys = array();

        if ( is_front_page() ) {
            $keys[] = 'home';
        }

        if ( is_home() ) {
            $keys[] = 'blog';
        }

        if ( is_singular( 'product' ) ) {
            $keys[] = 'product-' . get_queried_object_id();
            $keys[] = 'product';
        } elseif ( is_page() ) {
            $keys[] = 'page-' . get_queried_object_id();
            $slug = get_post_field( 'post_name', get_queried_object_id() );
            if ( in_array( $slug, array( 'contact', 'contact-us' ), true ) ) {
                $keys[] = 'contact';
            }
        } elseif ( is_singular( 'post' ) ) {
            $keys[] = 'post-' . get_queried_object_id();
        }

        return array_values( array_unique( array_filter( $keys ) ) );
    }

    public static function preload_featured_image() {
        if ( ! ( is_home() || is_front_page() || is_singular() ) || ! self::is_lcp_preload_allowed() ) {
            return;
        }
        $id = get_queried_object_id();
        if ( ! $id || post_password_required( $id ) ) {
            return;
        }
        $image = get_the_post_thumbnail_url( $id, 'full' );
        if ( $image ) {
            echo '<link rel="preload" as="image" href="' . esc_url( $image ) . '" />' . "\n";
        }
    }

    public static function is_lcp_preload_allowed() {
        $settings = get_option( 'ffasminify_minify_settings', array() );
        if ( empty( $settings['lcp_preload_enabled'] ) ) {
            return false;
        }

        $allowed = isset( $settings['lcp_preload_templates'] ) && is_array( $settings['lcp_preload_templates'] )
            ? $settings['lcp_preload_templates']
            : array();

        if ( empty( $allowed ) ) {
            return true;
        }

        $keys = self::get_page_keys_for_request();
        foreach ( $keys as $key ) {
            if ( in_array( $key, $allowed, true ) ) {
                return true;
            }
        }

        return false;
    }

    private static function get_map_for_request( $type ) {
        $map = get_option( 'ffasminify_minify_map', array() );
        if ( ! is_array( $map ) || empty( $map[ $type ] ) || ! is_array( $map[ $type ] ) ) {
            return array();
        }

        $first_value = reset( $map[ $type ] );
        if ( is_string( $first_value ) ) {
            return $map[ $type ];
        }

        $keys = self::get_page_keys_for_request();
        foreach ( $keys as $key ) {
            $key = self::sanitize_page_key( $key );
            if ( isset( $map[ $type ][ $key ] ) && is_array( $map[ $type ][ $key ] ) ) {
                return $map[ $type ][ $key ];
            }
        }

        return array();
    }

    private static function sanitize_page_key( $key ) {
        $key = sanitize_key( (string) $key );
        return $key;
    }

    private static function minify_base_dir() {
        $uploads = wp_get_upload_dir();
        return empty( $uploads['error'] ) && ! empty( $uploads['basedir'] ) ? trailingslashit( $uploads['basedir'] ) . 'ffas-minify-assets' : '';
    }

    private static function minify_page_dir( $page_key ) {
        $page_key = self::sanitize_page_key( $page_key );
        if ( $page_key === '' ) {
            return '';
        }
        $base = self::minify_base_dir();
        return $base ? trailingslashit( $base ) . $page_key : '';
    }

    private static function minify_page_url_base( $page_key ) {
        $page_key = self::sanitize_page_key( $page_key );
        if ( $page_key === '' ) {
            return '';
        }
        $uploads = wp_get_upload_dir();
        return trailingslashit( $uploads['baseurl'] ) . 'ffas-minify-assets/' . $page_key;
    }

    private static function remove_directory( $dir ) {
        if ( is_link( $dir ) ) {
            return;
        }
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator( $dir, RecursiveDirectoryIterator::SKIP_DOTS ),
            RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ( $iterator as $item ) {
            if ( $item->isDir() ) {
                // phpcs:ignore
                @rmdir( $item->getPathname() );
            } else {
                wp_delete_file( $item->getPathname() );
            }
        }

        // phpcs:ignore
        @rmdir( $dir );
    }

    private static function is_auto_excluded_url( $url, $type ) {
        $path = wp_parse_url( $url, PHP_URL_PATH );
        if ( ! $path ) {
            return true;
        }

        $lower = strtolower( $path );
        if ( strpos( $lower, 'load-scripts.php' ) !== false || strpos( $lower, 'load-styles.php' ) !== false ) {
            return true;
        }
        if ( strpos( $lower, '/wp-content/cache/' ) !== false ) {
            return true;
        }
        if ( preg_match( '/\\.min\\.(css|js)$/i', $lower ) ) {
            return true;
        }
        if ( preg_match( '/\\.bundle\\.(css|js)$/i', $lower ) ) {
            return true;
        }
        $ext = strtolower( pathinfo( $lower, PATHINFO_EXTENSION ) );
        if ( $ext === 'php' ) {
            return true;
        }
        if ( $ext !== $type ) {
            return true;
        }

        return false;
    }

    private static function resolve_source_urls( $urls, $type ) {
        $urls = array_values( array_unique( array_filter( $urls ) ) );
        $maps = get_option( 'ffasminify_minify_map', array() );
        $reverse = array();
        foreach ( $maps[ $type ] ?? array() as $key => $map ) {
            // Older installations stored one flat map for each asset type.
            $entries = is_string( $map ) ? array( $key => $map ) : $map;
            foreach ( $entries as $original => $minified ) {
                $reverse[ self::normalize_map_url( $minified ) ] = $original;
            }
        }

        $resolved = array();
        foreach ( $urls as $url ) {
            $normalized = self::normalize_map_url( $url );
            if ( $normalized && isset( $reverse[ $normalized ] ) ) {
                $resolved[] = $reverse[ $normalized ];
            } else {
                $resolved[] = $url;
            }
        }

        return array_values( array_unique( $resolved ) );
    }

    private static function filter_wp_content_assets( $urls ) {
        $filtered = array();
        foreach ( $urls as $url ) {
            if ( self::is_wp_content_url( $url ) ) {
                $filtered[] = $url;
            }
        }

        return array_values( array_unique( $filtered ) );
    }

    private static function clear_minified_files() {
        $dir = self::minify_base_dir();
        if ( $dir && is_dir( $dir ) ) {
            self::remove_directory( $dir );
        }

        delete_option( 'ffasminify_minify_map' );
        delete_option( 'ffasminify_minify_last_result' );
    }

    private static function run_minify( $urls, $type, $page_key ) {
        $timestamp = current_time( 'mysql' );
        $page_key = self::sanitize_page_key( $page_key );
        $dir = self::minify_page_dir( $page_key );
        $url_base = self::minify_page_url_base( $page_key );

        if ( $page_key === '' || ! $dir || ! $url_base ) {
            return array(
                'type' => $type,
                'mode' => 'separate',
                'timestamp' => $timestamp,
                'outputs' => array(),
                'errors' => array( __( 'Failed to create minify output directory.', 'ffas-minify-assets' ) ),
            );
        }

        $base_dir = self::minify_base_dir();
        if ( ! $base_dir || ! wp_mkdir_p( $base_dir ) ) {
            return array(
                'type' => $type,
                'mode' => 'separate',
                'timestamp' => $timestamp,
                'outputs' => array(),
                /* translators: %s: text. */
                'errors' => array( sprintf( __( 'Unable to create minify base folder: %s', 'ffas-minify-assets' ), $base_dir ) ),
            );
        }

        $outputs = array();
        $errors = array();
        $map = array();
        $skipped = array();
        $excluded = array();
        $auto_excluded = array();

        $local_urls = array();
        foreach ( $urls as $url ) {
            if ( self::is_local_url( $url ) ) {
                $local_urls[] = $url;
            }
        }

        $exclude_patterns = self::parse_exclude_urls();
        if ( ! empty( $exclude_patterns ) ) {
            $filtered = array();
            foreach ( $local_urls as $url ) {
                if ( self::is_excluded_url( $url, $exclude_patterns ) ) {
                    $excluded[] = $url;
                    continue;
                }
                $filtered[] = $url;
            }
            $local_urls = $filtered;
        }

        if ( ! empty( $local_urls ) ) {
            $filtered = array();
            foreach ( $local_urls as $url ) {
                if ( self::is_auto_excluded_url( $url, $type ) ) {
                    $auto_excluded[] = $url;
                    continue;
                }
                $filtered[] = $url;
            }
            $local_urls = $filtered;
        }

        if ( empty( $local_urls ) ) {
            self::store_map( $type, $page_key, array() );
            return array(
                'type' => $type,
                'mode' => 'separate',
                'timestamp' => $timestamp,
                'outputs' => array(),
                'errors' => array( __( 'No local assets found to minify for this page.', 'ffas-minify-assets' ) ),
                'excluded' => $excluded,
                'auto_excluded' => $auto_excluded,
            );
        }

        if ( is_link( $base_dir ) || is_link( $dir ) ) {
            return array( 'outputs' => array(), 'errors' => array( __( 'Linked cache directories are unsupported.', 'ffas-minify-assets' ) ) );
        }
        if ( ! wp_mkdir_p( $dir ) ) {
            return array(
                'type' => $type,
                'mode' => 'separate',
                'timestamp' => $timestamp,
                'outputs' => array(),
                /* translators: %s: text. */
                'errors' => array( sprintf( __( 'Failed to create minify output directory: %s', 'ffas-minify-assets' ), $dir ) ),
            );
        }

        foreach ( $local_urls as $url ) {
            $file_path = self::url_to_path( $url );
            if ( ! $file_path || ! file_exists( $file_path ) ) {
                $errors[] = $url;
                continue;
            }
            $content = file_get_contents( $file_path );
            if ( $content === false ) {
                $errors[] = $url;
                continue;
            }

            // Relocating relative dependencies would change their base URL.
            if ( ( 'css' === $type && preg_match( '/url\s*\(|@import|image-set\s*\(|src\s*\(|\\\\/i', $content ) )
                || ( 'js' === $type && ( self::is_module_script( $content ) || preg_match( '/currentScript|import\s*\.|new\s+(?:Shared)?Worker\s*\(/', $content ) ) ) ) {
                $auto_excluded[] = $url;
                continue;
            }
            $optimized = $type === 'css' ? self::minify_css( $content ) : self::minify_js( $content );
            if ( strlen( $optimized ) >= strlen( $content ) ) {
                $auto_excluded[] = $url;
                continue;
            }
            $content = $optimized;
            $hash = substr( hash( 'sha256', $file_path . $content ), 0, 16 );
            $filename = 'asset-' . $hash . '.min.' . $type;
            $output_path = trailingslashit( $dir ) . $filename;
            if ( ! self::write_asset( $dir, $output_path, $content ) ) {
                /* translators: %s: text. */
                $errors[] = sprintf( __( 'Failed to write minified file for %s', 'ffas-minify-assets' ), $url );
                continue;
            }
            $outputs[] = array(
                'url'  => trailingslashit( $url_base ) . $filename,
                'path' => $output_path,
                'size' => @filesize( $output_path ),
            );
            $map[ self::normalize_map_url( $url ) ] = trailingslashit( $url_base ) . $filename;
        }

        self::store_map( $type, $page_key, $map );

        return array(
            'type' => $type,
            'mode' => 'separate',
            'timestamp' => $timestamp,
            'outputs' => $outputs,
            'errors' => $errors,
            'skipped' => $skipped,
            'excluded' => $excluded,
            'auto_excluded' => $auto_excluded,
        );
    }

    private static function write_asset( $dir, $output, $content ) {
        if ( is_file( $output ) && ! is_link( $output ) ) {
            return true;
        }
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
        require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
        $filesystem = new WP_Filesystem_Direct( null );
        $temporary = wp_tempnam( 'asset', trailingslashit( $dir ) );
        if ( ! $temporary ) {
            return false;
        }
        $saved = $filesystem->put_contents( $temporary, $content, fileperms( $dir ) & 0666 )
            && $filesystem->move( $temporary, $output );
        if ( file_exists( $temporary ) ) {
            wp_delete_file( $temporary );
        }
        return $saved || ( is_file( $output ) && ! is_link( $output ) );
    }

    private static function maybe_swap_asset( $src, $type ) {
        if ( ! self::is_apply_enabled() ) {
            return $src;
        }

        $map = self::get_map_for_request( $type );
        if ( empty( $map ) ) {
            return $src;
        }

        $normalized = self::normalize_map_url( $src );
        if ( empty( $normalized ) ) {
            return $src;
        }

        if ( ! isset( $map[ $normalized ] ) ) {
            return $src;
        }

        if ( self::is_excluded_url( $normalized, self::parse_exclude_urls() ) ) {
            return $src;
        }
        $minified = $map[ $normalized ];
        if ( ! self::is_local_url( $minified ) ) {
            return $src;
        }

        $path = self::url_to_path( $minified );
        if ( ! $path || ! file_exists( $path ) ) {
            return $src;
        }

        return $minified;
    }

    private static function store_map( $type, $page_key, $map ) {
        $current = get_option( 'ffasminify_minify_map', array() );
        if ( ! is_array( $current ) ) {
            $current = array();
        }
        if ( ! isset( $current[ $type ] ) || ! is_array( $current[ $type ] ) ) {
            $current[ $type ] = array();
        }

        $page_key = self::sanitize_page_key( $page_key );
        if ( $page_key === '' ) {
            return;
        }
        $current[ $type ][ $page_key ] = $map;
        update_option( 'ffasminify_minify_map', $current );
    }

    private static function is_apply_enabled() {
        if ( is_admin() ) {
            return false;
        }
        $settings = get_option( 'ffasminify_minify_settings', array() );
        return ! empty( $settings['apply_minified'] );
    }

    private static function is_html_minify_enabled() {
        $settings = get_option( 'ffasminify_minify_settings', array() );
        return ! empty( $settings['minify_html'] );
    }

    private static function normalize_map_url( $url ) {
        $parts = wp_parse_url( $url );
        if ( empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
            return '';
        }

        $normalized = strtolower( $parts['scheme'] ) . '://' . strtolower( $parts['host'] );
        if ( ! empty( $parts['port'] ) ) {
            $normalized .= ':' . $parts['port'];
        }
        $normalized .= isset( $parts['path'] ) ? $parts['path'] : '/';
        return $normalized;
    }

    private static function is_local_url( $url ) {
        $home = wp_parse_url( home_url() );
        $parts = wp_parse_url( $url );
        return isset( $parts['scheme'], $parts['host'] ) && ! isset( $parts['user'] ) && ! isset( $parts['pass'] )
            && strtolower( $parts['scheme'] ) === strtolower( $home['scheme'] )
            && strtolower( $parts['host'] ) === strtolower( $home['host'] )
            && ( $parts['port'] ?? null ) === ( $home['port'] ?? null );
    }

    private static function is_wp_content_url( $url ) {
        return '' !== self::url_to_path( $url );
    }

    private static function url_to_path( $url ) {
        if ( ! self::is_local_url( $url ) ) {
            return '';
        }
        $uploads = wp_get_upload_dir();
        $roots = array(
            array( $uploads['baseurl'], $uploads['basedir'] ),
            array( plugins_url(), WP_PLUGIN_DIR ),
            array( get_stylesheet_directory_uri(), get_stylesheet_directory() ),
            array( get_template_directory_uri(), get_template_directory() ),
        );
        $path = rawurldecode( (string) wp_parse_url( $url, PHP_URL_PATH ) );
        if ( false !== strpos( $path, chr( 0 ) ) || ! preg_match( '/\.(css|js)$/i', $path ) ) {
            return '';
        }
        foreach ( $roots as list( $uri, $dir ) ) {
            $prefix = trailingslashit( (string) wp_parse_url( $uri, PHP_URL_PATH ) );
            if ( ! self::is_local_url( $uri ) || 0 !== strpos( $path, $prefix ) ) {
                continue;
            }
            $real = realpath( trailingslashit( $dir ) . substr( $path, strlen( $prefix ) ) );
            $root = realpath( $dir );
            if ( $root && $real && is_file( $real ) && 0 === strpos( $real, trailingslashit( $root ) )
                && strtolower( pathinfo( $real, PATHINFO_EXTENSION ) ) === strtolower( pathinfo( $path, PATHINFO_EXTENSION ) ) ) {
                return $real;
            }
        }
        return '';
    }

    private static function minify_css( $content ) {
        // Copy quoted strings and comments verbatim. Keep token-separating spaces
        // (including descendant selectors, custom properties and calc operators).
        $result = preg_replace( '~("(?:[^"\\\\]|\\\\.)*"|\'(?:[^\'\\\\]|\\\\.)*\'|/\*.*?\*/)(*SKIP)(*F)|[\t\r\n ]+~s', ' ', $content );
        return null === $result ? $content : trim( $result );
    }

    private static function minify_js( $content ) {
        // Preserve newlines for automatic semicolon insertion. Multiline literals
        // and escaped line continuations can make indentation significant.
        if ( false !== strpos( $content, chr( 96 ) ) || preg_match( '/\\\\[\r\n]/', $content ) ) {
            return $content;
        }
        return preg_replace( '/^[ \t]+/m', '', $content );
    }

    private static function is_module_script( $content ) {
        return preg_match( '/^\s*(import|export)\s/m', $content ) || preg_match( '/\bimport\s*\(/m', $content );
    }

    private static function parse_exclude_urls() {
        $settings = get_option( 'ffasminify_minify_settings', array() );
        $raw = isset( $settings['exclude_urls'] ) ? $settings['exclude_urls'] : '';
        $lines = preg_split( '/\r\n|\r|\n/', (string) $raw );
        $patterns = array();
        foreach ( $lines as $line ) {
            $line = trim( $line );
            if ( $line === '' ) {
                continue;
            }
            $patterns[] = $line;
        }
        return $patterns;
    }

    private static function is_excluded_url( $url, $patterns ) {
        $normalized = self::normalize_map_url( $url );
        if ( $normalized === '' ) {
            return false;
        }

        foreach ( $patterns as $pattern ) {
            $is_prefix = false;
            if ( substr( $pattern, -1 ) === '*' ) {
                $is_prefix = true;
                $pattern = rtrim( $pattern, '*' );
            }

            if ( ! preg_match( '#^https?://#i', $pattern ) ) {
                $pattern = self::make_absolute_url( $pattern, home_url( '/' ) );
            }

            $compare = self::normalize_map_url( $pattern );
            if ( $compare === '' ) {
                continue;
            }

            if ( $is_prefix ) {
                if ( strpos( $normalized, $compare ) === 0 ) {
                    return true;
                }
            } elseif ( $normalized === $compare ) {
                return true;
            }
        }

        return false;
    }

    private static function maybe_add_js_attribute( $tag, $src, $handle = '' ) {
        if ( ! self::is_apply_enabled() ) {
            return $tag;
        }

        $mode = self::get_js_load_mode();
        if ( $mode === '' ) {
            return $tag;
        }

        if ( ! self::should_apply_js_attribute( $src ) ) {
            return $tag;
        }

        if ( ! self::is_safe_for_async_defer( $handle, $src ) ) {
            return $tag;
        }

        if ( stripos( $tag, ' async' ) !== false || stripos( $tag, ' defer' ) !== false ) {
            return $tag;
        }

        return self::add_script_attribute( $tag, $mode );
    }

    private static function should_apply_js_attribute( $src ) {
        $list = self::get_js_load_urls();
        $normalized = self::normalize_map_url( $src );
        foreach ( self::get_map_for_request( 'js' ) as $original => $minified ) {
            if ( $normalized === self::normalize_map_url( $minified ) ) {
                return ! self::is_excluded_script( $original ) && ( ! $list || isset( $list[ $original ] ) );
            }
        }
        return false;
    }

    private static function is_excluded_script( $src ) {
        $exclude_patterns = self::parse_exclude_urls();
        if ( empty( $exclude_patterns ) ) {
            return false;
        }

        return self::is_excluded_url( $src, $exclude_patterns );
    }

    private static function get_js_load_mode() {
        $settings = get_option( 'ffasminify_minify_settings', array() );
        $mode = isset( $settings['js_load_mode'] ) ? $settings['js_load_mode'] : '';
        if ( ! in_array( $mode, array( 'async', 'defer' ), true ) ) {
            return '';
        }
        return $mode;
    }

    private static function get_js_load_urls() {
        $settings = get_option( 'ffasminify_minify_settings', array() );
        $raw = isset( $settings['js_load_urls'] ) ? $settings['js_load_urls'] : '';
        $lines = preg_split( '/\r\n|\r|\n/', (string) $raw );

        $list = array();
        foreach ( $lines as $line ) {
            $line = trim( $line );
            if ( $line === '' ) {
                continue;
            }
            if ( strpos( $line, 'http://' ) !== 0 && strpos( $line, 'https://' ) !== 0 && strpos( $line, '//' ) !== 0 ) {
                $line = self::make_absolute_url( $line, home_url( '/' ) );
            }
            $normalized = self::normalize_map_url( $line );
            if ( $normalized !== '' ) {
                $list[ $normalized ] = true;
            }
        }

        return $list;
    }

    private static function is_safe_for_async_defer( $handle, $src ) {
        $handle = (string) $handle;
        $lower_handle = strtolower( $handle );

        $skip_handles = array(
            'jquery',
            'jquery-core',
            'jquery-migrate',
            'wp-i18n',
            'wp-element',
            'wp-dom-ready',
            'wp-date',
            'moment',
            'react',
            'react-dom',
            'wp-hooks',
            'wp-polyfill',
        );

        foreach ( $skip_handles as $skip ) {
            if ( $lower_handle === $skip || strpos( $lower_handle, $skip ) === 0 ) {
                return false;
            }
        }

        if ( is_string( $src ) && strpos( $src, '/wp-includes/' ) !== false ) {
            return false;
        }

        if ( function_exists( 'wp_scripts' ) ) {
            $scripts = wp_scripts();
            if ( $scripts && isset( $scripts->registered[ $handle ] ) ) {
                foreach ( $scripts->registered as $registered ) {
                    if ( in_array( $handle, (array) $registered->deps, true ) ) {
                        return false;
                    }
                }
                if ( $scripts->get_data( $handle, 'after' ) ) {
                    return false;
                }
                $deps = $scripts->registered[ $handle ]->deps;
                if ( is_array( $deps ) && ! empty( $deps ) ) {
                    foreach ( $deps as $dep ) {
                        $dep = strtolower( (string) $dep );
                        foreach ( $skip_handles as $skip ) {
                            if ( $dep === $skip || strpos( $dep, $skip ) === 0 ) {
                                return false;
                            }
                        }
                    }
                }
            }
        }

        return true;
    }

    private static function add_script_attribute( $tag, $attribute ) {
        $attribute = $attribute === 'defer' ? 'defer' : 'async';
        return preg_replace( '/<script\b/i', '<script ' . $attribute, $tag, 1 );
    }
}
