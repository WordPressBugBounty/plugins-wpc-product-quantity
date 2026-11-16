<?php
/**
 * WPC Product Quantity - Backend Class
 *
 * Handles all admin/backend functionality including settings pages,
 * product meta panels, AJAX handlers, and admin enqueue scripts.
 *
 * @package WPC Product Quantity
 * @since 5.1.7
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WPCleverWoopq_Backend' ) ) {
    class WPCleverWoopq_Backend {
        protected static $instance = null;

        /**
         * Meta keys used for product quantity settings.
         *
         * @var array
         */
        private static $meta_keys = [
                '_woopq_quantity',
                '_woopq_rules',
                '_woopq_type',
                '_woopq_min',
                '_woopq_step',
                '_woopq_max',
                '_woopq_value',
                '_woopq_values',
        ];

        public static function instance() {
            if ( is_null( self::$instance ) ) {
                self::$instance = new self();
            }

            return self::$instance;
        }

        public function __construct() {
            // enqueue backend scripts
            add_action( 'admin_enqueue_scripts', [ $this, 'admin_enqueue_scripts' ], 99 );

            // settings page
            add_action( 'admin_init', [ $this, 'register_settings' ] );
            add_filter( 'pre_update_option', [ $this, 'last_saved' ], 10, 2 );
            add_action( 'admin_menu', [ $this, 'admin_menu' ] );

            // settings link
            add_filter( 'plugin_action_links', [ $this, 'action_links' ], 10, 2 );
            add_filter( 'plugin_row_meta', [ $this, 'row_meta' ], 10, 2 );

            // product settings
            add_filter( 'woocommerce_product_data_tabs', [ $this, 'product_data_tabs' ] );
            add_action( 'woocommerce_product_data_panels', [ $this, 'product_data_panels' ] );
            add_action( 'woocommerce_process_product_meta', [ $this, 'process_product_meta' ] );

            // variation settings
            add_action( 'woocommerce_product_after_variable_attributes', [ $this, 'variation_settings' ], 99, 3 );
            add_action( 'woocommerce_save_product_variation', [ $this, 'save_variation_settings' ], 99, 2 );

            // AJAX
            add_action( 'wp_ajax_woopq_search_term', [ $this, 'ajax_search_term' ] );
            add_action( 'wp_ajax_woopq_add_rule', [ __CLASS__, 'ajax_add_rule' ] );
            add_action( 'wp_ajax_woopq_simulate', [ __CLASS__, 'ajax_simulate' ] );

            // WPC Variation Duplicator
            add_action( 'wpcvd_duplicated', [ $this, 'duplicate_variation' ], 99, 2 );

            // WPC Variation Bulk Editor
            add_action( 'wpcvb_bulk_update_variation', [ $this, 'bulk_update_variation' ], 99, 2 );
        }

        /**
         * Enqueue backend scripts and styles.
         *
         * @param string $hook Current admin page hook.
         */
        public function admin_enqueue_scripts( $hook ) {
            if ( apply_filters( 'woopq_ignore_backend_scripts', false, $hook ) ) {
                return;
            }

            // only load on the settings page and the product edit screens
            if ( ! $this->is_backend_page( $hook ) ) {
                return;
            }

            wp_enqueue_style( 'woopq-backend', WOOPQ_URI . 'assets/css/backend.css', [ 'woocommerce_admin_styles' ], WOOPQ_VERSION );
            wp_enqueue_script( 'woopq-backend', WOOPQ_URI . 'assets/js/backend.js', [
                    'jquery',
                    'jquery-ui-sortable',
                    'wc-enhanced-select',
                    'selectWoo',
            ], WOOPQ_VERSION, true );
            wp_localize_script( 'woopq-backend', 'woopq_admin_vars', [
                    'nonce'        => wp_create_nonce( 'woopq_backend' ),
                    'search_nonce' => wp_create_nonce( 'search-products' ),
            ] );
        }

        /**
         * Check whether the current admin page needs the backend assets.
         *
         * @param string $hook Current admin page hook.
         *
         * @return bool
         */
        public function is_backend_page( $hook ) {
            // plugin settings page
            $page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';

            if ( $page === 'wpclever-woopq' || strpos( (string) $hook, '_page_wpclever-woopq' ) !== false ) {
                return true;
            }

            // product add/edit screen (includes variation settings)
            if ( in_array( $hook, [ 'post.php', 'post-new.php' ], true ) ) {
                $screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

                if ( $screen && $screen->post_type === 'product' ) {
                    return true;
                }
            }

            return (bool) apply_filters( 'woopq_is_backend_page', false, $hook );
        }

        /**
         * Register plugin settings.
         */
        public function register_settings() {
            register_setting( 'woopq_settings', 'woopq_settings', [
                    'type'              => 'array',
                    'sanitize_callback' => [ WPCleverWoopq::instance(), 'sanitize_array' ],
            ] );
        }

        /**
         * Track last saved timestamp.
         *
         * @param mixed $value Option value.
         * @param string $option Option name.
         *
         * @return mixed
         */
        public function last_saved( $value, $option ) {
            if ( $option === 'woopq_settings' ) {
                $value['_last_saved']    = current_time( 'timestamp' );
                $value['_last_saved_by'] = get_current_user_id();
            }

            return $value;
        }

        /**
         * Add admin menu page.
         */
        public function admin_menu() {
            add_submenu_page( 'wpclever', esc_html__( 'WPC Product Quantity', 'wpc-product-quantity' ), esc_html__( 'Product Quantity', 'wpc-product-quantity' ), 'manage_options', 'wpclever-woopq', [
                    $this,
                    'admin_menu_content',
            ] );
        }

        /**
         * Render the settings page content.
         */
        public function admin_menu_content() {
            include WOOPQ_DIR . 'includes/templates/settings.php';
        }

        /**
         * AJAX handler: search taxonomy terms.
         */
        public function ajax_search_term() {
            if ( ! check_ajax_referer( 'woopq_backend', 'nonce', false ) || ! current_user_can( 'manage_woocommerce' ) ) {
                wp_send_json_error( 'Unauthorized', 403 );
            }

            $return = [];

            $args = [
                    'taxonomy'   => sanitize_text_field( wp_unslash( $_REQUEST['taxonomy'] ?? '' ) ),
                    'orderby'    => 'id',
                    'order'      => 'ASC',
                    'hide_empty' => false,
                    'fields'     => 'all',
                    'name__like' => sanitize_text_field( wp_unslash( $_REQUEST['q'] ?? '' ) ),
            ];

            $terms = get_terms( $args );

            if ( count( $terms ) ) {
                foreach ( $terms as $term ) {
                    $return[] = [ $term->slug, $term->name ];
                }
            }

            wp_send_json( $return );
        }

        /**
         * AJAX handler: add a new rule row.
         */
        public static function ajax_add_rule() {
            if ( ! check_ajax_referer( 'woopq_backend', 'nonce', false ) || ! current_user_can( 'manage_woocommerce' ) ) {
                wp_die( - 1, 403 );
            }

            $rule         = [];
            // Do not use sanitize_text_field here as it strips newlines and breaks urlencoded arrays
            $rule_data    = isset( $_POST['rule_data'] ) ? wp_unslash( $_POST['rule_data'] ?? '' ) : '';
            $product_id   = absint( wp_unslash( $_POST['product_id'] ?? 0 ) );
            $is_variation = wc_string_to_bool( sanitize_text_field( wp_unslash( $_POST['is_variation'] ?? '' ) ) );

            if ( ! empty( $rule_data ) ) {
                $form_rule = [];
                parse_str( $rule_data, $form_rule );

                if ( isset( $form_rule['woopq_settings']['rules'] ) && is_array( $form_rule['woopq_settings']['rules'] ) ) {
                    $rule = reset( $form_rule['woopq_settings']['rules'] );
                } elseif ( isset( $form_rule['_woopq_rules'] ) && is_array( $form_rule['_woopq_rules'] ) ) {
                    $rule = reset( $form_rule['_woopq_rules'] );
                } elseif ( isset( $form_rule['_woopq_rules_v'][ $product_id ] ) && is_array( $form_rule['_woopq_rules_v'][ $product_id ] ) ) {
                    $rule = reset( $form_rule['_woopq_rules_v'][ $product_id ] );
                } elseif ( isset( $form_rule['_woopq_type'] ) ) {
                    // Duplicating from product default settings
                    $rule = [
                        'type'   => $form_rule['_woopq_type'] ?? 'default',
                        'values' => $form_rule['_woopq_values'] ?? '',
                        'min'    => $form_rule['_woopq_min'] ?? '',
                        'step'   => $form_rule['_woopq_step'] ?? '',
                        'max'    => $form_rule['_woopq_max'] ?? '',
                        'value'  => $form_rule['_woopq_value'] ?? '',
                    ];
                } elseif ( isset( $form_rule['woopq_settings']['type'] ) ) {
                    // Duplicating from global default settings
                    $rule = [
                        'type'   => $form_rule['woopq_settings']['type'] ?? 'default',
                        'values' => $form_rule['woopq_settings']['values'] ?? '',
                        'min'    => $form_rule['woopq_settings']['min'] ?? '',
                        'step'   => $form_rule['woopq_settings']['step'] ?? '',
                        'max'    => $form_rule['woopq_settings']['max'] ?? '',
                        'value'  => $form_rule['woopq_settings']['value'] ?? '',
                    ];
                }
            }

            self::rule( '', $rule, $product_id, $is_variation );
            wp_die();
        }

        public static function ajax_simulate() {
            check_ajax_referer( 'woopq_backend', 'nonce' );

            if ( ! current_user_can( 'manage_options' ) ) {
                wp_send_json_error( [ 'message' => esc_html__( 'Unauthorized permission.', 'wpc-product-quantity' ) ] );
            }

            $product_id = isset( $_POST['product_id'] ) ? absint( $_POST['product_id'] ) : 0;
            $role       = isset( $_POST['role'] ) ? sanitize_text_field( wp_unslash( $_POST['role'] ) ) : 'woopq_guest';

            if ( ! $product_id ) {
                wp_send_json_error( [ 'message' => esc_html__( 'Please select a valid product.', 'wpc-product-quantity' ) ] );
            }

            $product = wc_get_product( $product_id );
            if ( ! $product ) {
                wp_send_json_error( [ 'message' => esc_html__( 'Product not found.', 'wpc-product-quantity' ) ] );
            }

            $matched_rule = null;
            $matched_source = 'global';

            $enable = get_post_meta( $product_id, '_woopq_quantity', true );
            if ( $product->is_type( 'variation' ) ) {
                $enable = $enable ?: WPCleverWoopq::get_setting( 'variation_default', 'parent' );
                if ( $enable === 'parent' ) {
                    $enable = get_post_meta( $product->get_parent_id(), '_woopq_quantity', true ) ?: 'default';
                }
            } else {
                $enable = $enable ?: 'default';
            }

            if ( $enable === 'disable' ) {
                wp_send_json_error( [ 'message' => esc_html__( 'Quantity settings are disabled for this product.', 'wpc-product-quantity' ) ] );
            }

            $default_rule = WPCleverWoopq::get_default_rule();
            $rules = [];

            if ( $enable === 'overwrite' ) {
                $rules = (array) ( get_post_meta( $product_id, '_woopq_rules', true ) ?: [] );
                unset( $rules['placeholder'] );
                $matched_source = 'product';
            }

            if ( empty( $rules ) && $enable !== 'overwrite' ) {
                $rules = WPCleverWoopq::get_setting( 'rules', [] );
                unset( $rules['placeholder'] );
                $matched_source = 'global';
            }

            foreach ( $rules as $key => $rule ) {
                $rule = array_merge( $default_rule, $rule );
                if ( $matched_source === 'global' ) {
                    if ( ! WPCleverWoopq::check_apply( $product, $rule ) ) {
                        continue;
                    }
                }

                $rule_roles = $rule['roles'] ?? [];
                $roles_inc  = $rule['roles_inc'] ?? 'either';
                if ( is_string( $rule_roles ) ) {
                    $rule_roles = explode( ',', $rule_roles );
                }

                $role_matched = false;
                if ( empty( $rule_roles ) || in_array( 'woopq_all', (array) $rule_roles ) ) {
                    $role_matched = true;
                } elseif ( $role === 'woopq_guest' ) {
                    if ( in_array( 'woopq_guest', (array) $rule_roles ) ) {
                        $role_matched = true;
                    }
                } else {
                    if ( in_array( 'woopq_user', (array) $rule_roles ) ) {
                        $role_matched = true;
                    } else {
                        if ( $roles_inc === 'all' ) {
                            $role_matched = ( count( $rule_roles ) === 1 && in_array( $role, (array) $rule_roles ) );
                        } else {
                            $role_matched = in_array( $role, (array) $rule_roles );
                        }
                    }
                }

                if ( $role_matched ) {
                    $matched_rule = $rule;
                    $matched_rule['rule_key'] = $key;
                    break;
                }
            }

            if ( ! $matched_rule ) {
                $matched_source = ( $enable === 'overwrite' ) ? 'product' : 'default';
                $matched_rule = $default_rule;
                $matched_rule['rule_key'] = 'default';

                $attributes = [
                    'type'   => 'default',
                    'values' => '',
                    'min'    => '',
                    'step'   => '',
                    'max'    => '',
                    'value'  => '',
                ];

                foreach ( $attributes as $attr => $def ) {
                    $prod_val = 'default';
                    if ( $enable === 'overwrite' ) {
                        $meta_val = get_post_meta( $product_id, '_woopq_' . $attr, true );
                        $prod_val = $meta_val !== '' ? $meta_val : 'default';
                    }

                    if ( $prod_val !== 'default' ) {
                        $matched_rule[ $attr ] = $prod_val;
                    } else {
                        $matched_rule[ $attr ] = WPCleverWoopq::get_setting( $attr, $def );
                    }
                }
            }

            ob_start();
            ?>
            <div style="font-size: 14px;">
                <p><strong><?php esc_html_e( 'Matched Source:', 'wpc-product-quantity' ); ?></strong> <?php echo esc_html( ucfirst( $matched_source ) . ' Rules' ); ?></p>
                <p><strong><?php esc_html_e( 'Rule Key:', 'wpc-product-quantity' ); ?></strong> #<?php echo esc_html( $matched_rule['rule_key'] ); ?></p>
                <hr style="margin: 15px 0; border: 0; border-top: 1px solid #e2e8f0;">
                <p><strong><?php esc_html_e( 'Type:', 'wpc-product-quantity' ); ?></strong> <?php echo esc_html( $matched_rule['type'] ); ?></p>
                <?php if ( $matched_rule['type'] === 'default' ) { ?>
                    <p><strong><?php esc_html_e( 'Min:', 'wpc-product-quantity' ); ?></strong> <?php echo esc_html( $matched_rule['min'] !== '' ? $matched_rule['min'] : '0' ); ?></p>
                    <p><strong><?php esc_html_e( 'Step:', 'wpc-product-quantity' ); ?></strong> <?php echo esc_html( $matched_rule['step'] !== '' ? $matched_rule['step'] : '1' ); ?></p>
                    <p><strong><?php esc_html_e( 'Max:', 'wpc-product-quantity' ); ?></strong> <?php echo esc_html( $matched_rule['max'] !== '' ? $matched_rule['max'] : '&infin;' ); ?></p>
                    <p><strong><?php esc_html_e( 'Default Value:', 'wpc-product-quantity' ); ?></strong> <?php echo esc_html( $matched_rule['value'] !== '' ? $matched_rule['value'] : '0' ); ?></p>
                <?php } else { ?>
                    <p><strong><?php esc_html_e( 'Values:', 'wpc-product-quantity' ); ?></strong></p>
                    <pre style="background: #e2e8f0; padding: 10px; border-radius: 4px;"><?php echo esc_html( $matched_rule['values'] ); ?></pre>
                <?php } ?>
            </div>
            <?php
            $html = ob_get_clean();

            wp_send_json_success( [ 'html' => $html ] );
        }

        /**
         * Render a single rule row.
         *
         * @param string $key Rule key.
         * @param array $rule Rule data.
         * @param int $product_id Product ID (0 for global).
         * @param bool $is_variation Whether this is for a variation.
         */
        public static function rule( $key = '', $rule = [], $product_id = 0, $is_variation = false ) {
            if ( empty( $key ) ) {
                $key = WPCleverWoopq::generate_key();
            }

            $step = WPCleverWoopq::get_setting( 'decimal', 'no' ) === 'yes' ? '0.000001' : '1';
            $name = 'woopq_settings[rules]';

            if ( $product_id ) {
                $name = '_woopq_rules';

                if ( $is_variation ) {
                    $name = '_woopq_rules_v[' . absint( $product_id ) . ']';
                }
            }

            $rule = array_merge( [
                    'apply'     => 'woopq_all',
                    'apply_val' => [],
                    'apply_inc' => 'either',
                    'roles'     => [ 'woopq_all' ],
                    'roles_inc' => 'either',
                    'type'      => 'default',
                    'min'       => '',
                    'step'      => '',
                    'max'       => '',
                    'value'     => '',
                    'values'    => '',
            ], $rule );

            include WOOPQ_DIR . 'includes/templates/rule.php';
        }

        /**
         * Add plugin action links.
         *
         * @param array $links Plugin links.
         * @param string $file Plugin file.
         *
         * @return array
         */
        public function action_links( $links, $file ) {
            static $plugin;

            if ( ! isset( $plugin ) ) {
                $plugin = plugin_basename( WOOPQ_FILE );
            }

            if ( $plugin === $file ) {
                $settings             = '<a href="' . esc_url( admin_url( 'admin.php?page=wpclever-woopq&tab=settings' ) ) . '">' . esc_html__( 'Settings', 'wpc-product-quantity' ) . '</a>';
                $links['wpc-premium'] = '<a href="' . esc_url( admin_url( 'admin.php?page=wpclever-woopq&tab=premium' ) ) . '">' . esc_html__( 'Premium Version', 'wpc-product-quantity' ) . '</a>';
                array_unshift( $links, $settings );
            }

            return (array) $links;
        }

        /**
         * Add plugin row meta links.
         *
         * @param array $links Plugin links.
         * @param string $file Plugin file.
         *
         * @return array
         */
        public function row_meta( $links, $file ) {
            static $plugin;

            if ( ! isset( $plugin ) ) {
                $plugin = plugin_basename( WOOPQ_FILE );
            }

            if ( $plugin === $file ) {
                $row_meta = [
                        'support' => '<a href="' . esc_url( WOOPQ_DISCUSSION ) . '" target="_blank">' . esc_html__( 'Community support', 'wpc-product-quantity' ) . '</a>',
                ];

                return array_merge( $links, $row_meta );
            }

            return (array) $links;
        }

        /**
         * Add product data tab.
         *
         * @param array $tabs Existing tabs.
         *
         * @return array
         */
        public function product_data_tabs( $tabs ) {
            $tabs['woopq'] = [
                    'label'  => esc_html__( 'Quantity', 'wpc-product-quantity' ),
                    'target' => 'woopq_settings',
            ];

            return $tabs;
        }

        /**
         * Render product data panel.
         */
        public function product_data_panels() {
            global $post, $thepostid, $product_object;

            if ( $product_object instanceof WC_Product ) {
                $product_id = $product_object->get_id();
            } elseif ( is_numeric( $thepostid ) ) {
                $product_id = $thepostid;
            } elseif ( $post instanceof WP_Post ) {
                $product_id = $post->ID;
            } else {
                $product_id = 0;
            }

            if ( ! $product_id ) {
                ?>
                <div id='woopq_settings'
                     class='woopq_table panel woocommerce_options_panel woopq_settings_form'>
                    <p style="padding: 0 12px; color: #c9356e"><?php esc_html_e( 'Product wasn\'t returned.', 'wpc-product-quantity' ); ?></p>
                </div>
                <?php
                return;
            }

            self::product_settings( $product_id );
        }

        /**
         * Render product/variation quantity settings panel.
         *
         * @param int $product_id Product or variation ID.
         * @param bool $is_variation Whether this is a variation.
         */
        public static function product_settings( $product_id, $is_variation = false ) {
            $step     = WPCleverWoopq::get_setting( 'decimal', 'no' ) === 'yes' ? '0.000001' : '1';
            if ( $is_variation ) {
                $variation_default = WPCleverWoopq::get_setting( 'variation_default', 'parent' );
                $quantity          = get_post_meta( $product_id, '_woopq_quantity', true ) ?: $variation_default;
            } else {
                $quantity = WPCleverWoopq::get_quantity( $product_id );
            }
            $type     = WPCleverWoopq::get_type( $product_id );
            $rules    = (array) ( get_post_meta( $product_id, '_woopq_rules', true ) ?: [] );
            unset( $rules['placeholder'] );

            $name  = '';
            $id    = 'woopq_settings';
            $class = 'woopq_table panel woocommerce_options_panel woopq_product_settings woopq_settings_form';

            if ( $is_variation ) {
                $name  = '_v[' . absint( $product_id ) . ']';
                $id    = 'woopq_settings_' . absint( $product_id );
                $class = 'woopq_table woopq_product_settings woopq_settings_form';
            }
            ?>
            <div id="<?php echo esc_attr( $id ); ?>" class="<?php echo esc_attr( $class ); ?>">
                <div class="woopq-settings">
                    <div class="woopq_tr">
                        <div class="woopq_td"><?php esc_html_e( 'Quantity', 'wpc-product-quantity' ); ?></div>
                        <div class="woopq_td">
                            <?php if ( $is_variation ) { ?>
                                <label>
                                    <select name="<?php echo esc_attr( '_woopq_quantity' . $name ); ?>"
                                            class="woopq_active_select">
                                        <option value="default" <?php selected( $quantity, 'default' ); ?>><?php esc_html_e( 'Global', 'wpc-product-quantity' ); ?></option>
                                        <option value="parent" <?php selected( $quantity, 'parent' ); ?>><?php esc_html_e( 'Parent', 'wpc-product-quantity' ); ?></option>
                                        <option value="disable" <?php selected( $quantity, 'disable' ); ?>><?php esc_html_e( 'Disable', 'wpc-product-quantity' ); ?></option>
                                        <option value="overwrite" <?php selected( $quantity, 'overwrite' ); ?>
                                                disabled><?php esc_html_e( 'Override', 'wpc-product-quantity' ); ?></option>
                                    </select> </label>
                            <?php } else { ?>
                                <div class="woopq_active_wrapper">
                                    <div class="woopq_active">
                                        <label>
                                            <input name="<?php echo esc_attr( '_woopq_quantity' . $name ); ?>"
                                                   type="radio" class="woopq_active_input"
                                                   value="default" <?php checked( $quantity, 'default' ); ?>/>
                                            <?php esc_html_e( 'Global', 'wpc-product-quantity' ); ?>
                                        </label> (<a
                                                href="<?php echo esc_url( admin_url( 'admin.php?page=wpclever-woopq&tab=settings' ) ); ?>"
                                                target="_blank"><?php esc_html_e( 'settings', 'wpc-product-quantity' ); ?></a>)
                                    </div>
                                    <div class="woopq_active">
                                        <label>
                                            <input name="<?php echo esc_attr( '_woopq_quantity' . $name ); ?>"
                                                   type="radio" class="woopq_active_input"
                                                   value="disable" <?php checked( $quantity, 'disable' ); ?>/>
                                            <?php esc_html_e( 'Disable', 'wpc-product-quantity' ); ?>
                                        </label>
                                    </div>
                                    <div class="woopq_active">
                                        <label>
                                            <input name="<?php echo esc_attr( '_woopq_quantity' . $name ); ?>"
                                                   type="radio" class="woopq_active_input" disabled
                                                   value="overwrite" <?php checked( $quantity, 'overwrite' ); ?>/>
                                            <?php esc_html_e( 'Override', 'wpc-product-quantity' ); ?>
                                        </label>
                                    </div>
                                </div>
                            <?php } ?>
                        </div>
                    </div>
                    <div style="color: #c9356e; padding-left: 0; padding-right: 0; margin-top: 10px; font-size: 13px; font-style: italic">
                        You only can use the
                        <a href="<?php echo esc_url( admin_url( 'admin.php?page=wpclever-woopq&tab=settings' ) ); ?>"
                           target="_blank">default settings</a> for all products and variations.<br/>Quantity
                        settings at a product or variation basis only available on the Premium Version.
                        <a href="https://wpclever.net/downloads/product-quantity/?utm_source=pro&utm_medium=woopq&utm_campaign=wporg"
                           target="_blank">Click here</a> to buy, just $29!
                    </div>
                </div>
            </div>
            <?php
        }

        /**
         * Save product meta on product save.
         *
         * Nonce verification is handled upstream by WooCommerce's
         * 'woocommerce_process_product_meta' hook infrastructure,
         * which already verifies the 'woocommerce-meta-nonce' before
         * this callback is ever invoked.
         *
         * @param int $post_id Product ID.
         */
        public function process_product_meta( $post_id ) {
            $text_fields = [
                    '_woopq_quantity',
                    '_woopq_type',
                    '_woopq_min',
                    '_woopq_step',
                    '_woopq_max',
                    '_woopq_value'
            ];

            foreach ( $text_fields as $field ) {
                if ( isset( $_POST[ $field ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
                    update_post_meta( $post_id, $field, sanitize_text_field( wp_unslash( $_POST[ $field ] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
                } else {
                    delete_post_meta( $post_id, $field );
                }
            }
        }

        /**
         * Render variation-level quantity settings.
         *
         * @param int $loop Variation loop index.
         * @param array $variation_data Variation data.
         * @param object $variation Variation post object.
         */
        public function variation_settings( $loop, $variation_data, $variation ) {
            $variation_id = absint( $variation->ID );
            ?>
            <div class="form-row form-row-full woopq-variation-settings">
                <label><?php esc_html_e( 'WPC Product Quantity', 'wpc-product-quantity' ); ?></label>
                <div class="woopq-variation-wrap woopq-variation-wrap-<?php echo esc_attr( $variation_id ); ?>">
                    <?php self::product_settings( $variation_id, true ); ?>
                </div>
            </div>
            <?php
        }

        /**
         * Save variation-level quantity settings.
         *
         * Nonce verification is handled upstream by WooCommerce's
         * 'woocommerce_save_product_variation' hook infrastructure,
         * which already verifies the edit-form nonce before
         * this callback is ever invoked.
         *
         * @param int $post_id Variation ID.
         */
        public function save_variation_settings( $post_id ) {
            $text_fields = [
                    '_woopq_quantity_v' => '_woopq_quantity',
                    '_woopq_type_v'     => '_woopq_type',
                    '_woopq_min_v'      => '_woopq_min',
                    '_woopq_step_v'     => '_woopq_step',
                    '_woopq_max_v'      => '_woopq_max',
                    '_woopq_value_v'    => '_woopq_value',
            ];

            foreach ( $text_fields as $post_key => $meta_key ) {
                if ( isset( $_POST[ $post_key ][ $post_id ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
                    update_post_meta( $post_id, $meta_key, sanitize_text_field( wp_unslash( $_POST[ $post_key ][ $post_id ] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
                } else {
                    delete_post_meta( $post_id, $meta_key );
                }
            }

            // array field -- nonce already verified by WooCommerce before this hook fires
            if ( isset( $_POST['_woopq_rules_v'][ $post_id ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
                update_post_meta( $post_id, '_woopq_rules', WPCleverWoopq::sanitize_array( wp_unslash( ( $_POST['_woopq_rules_v'] ?? [] )[ $post_id ] ?? '' ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
            } else {
                delete_post_meta( $post_id, '_woopq_rules' );
            }

            // textarea field
            if ( isset( $_POST['_woopq_values_v'][ $post_id ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
                update_post_meta( $post_id, '_woopq_values', sanitize_textarea_field( wp_unslash( ( $_POST['_woopq_values_v'] ?? [] )[ $post_id ] ?? '' ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
            } else {
                delete_post_meta( $post_id, '_woopq_values' );
            }
        }

        /**
         * Duplicate variation meta when using WPC Variation Duplicator.
         *
         * @param int $old_variation_id Original variation ID.
         * @param int $new_variation_id New variation ID.
         */
        public function duplicate_variation( $old_variation_id, $new_variation_id ) {
            foreach ( self::$meta_keys as $meta_key ) {
                $value = get_post_meta( $old_variation_id, $meta_key, true );

                if ( $value ) {
                    update_post_meta( $new_variation_id, $meta_key, $value );
                }
            }
        }

        /**
         * Bulk update variation meta when using WPC Variation Bulk Editor.
         *
         * @param int $variation_id Variation ID.
         * @param array $fields Bulk editor fields.
         */
        public function bulk_update_variation( $variation_id, $fields ) {
            if ( ! empty( $fields['_woopq_quantity_v'] ) && ( $fields['_woopq_quantity_v'] !== 'wpcvb_no_change' ) ) {
                update_post_meta( $variation_id, '_woopq_quantity', sanitize_text_field( $fields['_woopq_quantity_v'] ) );
            }

            if ( ! empty( $fields['_woopq_quantity_v'] ) && ( $fields['_woopq_quantity_v'] === 'overwrite' ) && ! empty( $fields['_woopq_rules_v'] ) ) {
                update_post_meta( $variation_id, '_woopq_rules', WPCleverWoopq::sanitize_array( $fields['_woopq_rules_v'] ) );
            }

            if ( ! empty( $fields['_woopq_type_v'] ) && ( $fields['_woopq_type_v'] !== 'wpcvb_no_change' ) ) {
                update_post_meta( $variation_id, '_woopq_type', sanitize_text_field( $fields['_woopq_type_v'] ) );
            }

            $simple_fields = [
                    '_woopq_min_v'   => '_woopq_min',
                    '_woopq_step_v'  => '_woopq_step',
                    '_woopq_max_v'   => '_woopq_max',
                    '_woopq_value_v' => '_woopq_value',
            ];

            foreach ( $simple_fields as $field_key => $meta_key ) {
                if ( ! empty( $fields[ $field_key ] ) ) {
                    update_post_meta( $variation_id, $meta_key, sanitize_text_field( $fields[ $field_key ] ) );
                }
            }

            if ( ! empty( $fields['_woopq_values_v'] ) ) {
                update_post_meta( $variation_id, '_woopq_values', sanitize_textarea_field( $fields['_woopq_values_v'] ) );
            }
        }
    }
}
