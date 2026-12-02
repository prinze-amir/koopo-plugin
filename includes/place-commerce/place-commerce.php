<?php
defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/menu-media.php';

final class Koopo_Place_Commerce {
    private const META = '_koopo_place_commerce';
    private const ACTION = 'koopo_place_commerce';
    private const EDIT_LABEL = 'Edit Ordering and Reservations';
    private const CHECK = 'koopo_place_commerce_weekly';
    private const CHECK_BATCH = 'koopo_place_commerce_check_batch';

    private const PLATFORMS = [
        'order_links' => [
            'doordash' => ['DoorDash', ['doordash.com'], '~^/store/(?:[^/]+-)?(\d+)/?$~D'],
            'ubereats' => ['Uber Eats', ['ubereats.com'], '~^/store/[^/]+/([A-Za-z0-9_-]{16,})/?$~D'],
            'grubhub' => ['Grubhub', ['grubhub.com']],
            'chownow' => ['ChowNow', ['direct.chownow.com'], '~^/order/(\d+)/locations(?:/\d+)?/?$~D'],
            'toast' => ['Toast', ['toasttab.com'], null, true],
            'other' => ['Other', []],
        ],
        'reserve_links' => [
            'resy' => ['Resy', ['resy.com'], '~^/cities/[^/]+/venues/[^/]+/?$~D'],
            'opentable' => ['OpenTable', ['opentable.com'], '~^/(?:r/[^/]+|restaurant/profile/(\d+))/?$~D'],
            'tock' => ['Tock', ['exploretock.com'], '~^/[^/]+/?$~D'],
            'sevenrooms' => ['SevenRooms', ['sevenrooms.com'], '~^/explore/[^/]+/reservations/create/search/?$~D'],
            'toast_tables' => ['Toast Tables', ['toasttab.com'], null, true],
            'other' => ['Other', []],
        ],
    ];

    private const WIDGETS = [
        'opentable' => ['reserve_links', 'opentable', 'opentable.com'],
        'resy' => ['reserve_links', 'resy', 'resy.com'],
        'tock' => ['reserve_links', 'tock', 'exploretock.com'],
        'sevenrooms' => ['reserve_links', 'sevenrooms', 'sevenrooms.com'],
        'toast_tables' => ['reserve_links', 'toast_tables', 'toasttab.com'],
        'doordash_storefront' => ['order_links', 'doordash', 'doordash.com'],
    ];

    public static function register() {
        add_action( 'admin_post_' . self::ACTION, [self::class, 'editor'] );
        add_action( 'admin_menu', [self::class, 'redirect_menu'] );
        add_action( 'add_meta_boxes_gd_place', [self::class, 'metabox'] );
        add_action( 'geodir_before_main_form_fields', [self::class, 'owner_editor_link'] );
        add_filter( 'geodir_author_actions', [self::class, 'owner_actions'], 10, 2 );
        add_filter( 'geodir_single_post_tabs_array', [self::class, 'tabs'], 20, 2 );
        add_filter( 'geodir_details_schema', [self::class, 'schema'], 20, 2 );
        add_action( 'init', [self::class, 'schedule'] );
        add_action( 'wp_enqueue_scripts', [self::class, 'enqueue_button_styles'] );
        add_action( 'wp_enqueue_scripts', [self::class, 'enqueue_editor_assets'] );
        add_action( 'admin_enqueue_scripts', [self::class, 'enqueue_admin_editor_assets'] );
        add_action( 'koopo_media_gateway_register_adapters', ['Koopo_Place_Menu_Media', 'register_gateway'], 10, 5 );
        add_action( 'init', ['Koopo_Place_Menu_Media', 'boot_gateway'], 2 );
        add_action( 'delete_attachment', ['Koopo_Place_Menu_Media', 'delete_private_original'] );
        add_filter( 'wp_get_attachment_url', ['Koopo_Place_Menu_Media', 'hide_private_url'], 10, 2 );
        add_action( self::CHECK, [self::class, 'check_batch'] );
        add_action( self::CHECK_BATCH, [self::class, 'check_batch'] );
    }

    private static function can_edit( $id ) {
        return 'gd_place' === get_post_type( $id ) && is_user_logged_in()
            && ( current_user_can( 'manage_options' ) || get_current_user_id() === (int) get_post_field( 'post_author', $id ) );
    }

    private static function editor_url( $id ) {
        return add_query_arg( ['action' => self::ACTION, 'listing' => $id], admin_url( 'admin-post.php' ) );
    }

    public static function metabox() {
        add_meta_box( self::ACTION, 'Ordering, reservations and menus', static function ( $post ) {
            self::editor_link( $post->ID );
        }, 'gd_place', 'side' );
    }

    public static function owner_editor_link() {
        $id = absint( $_REQUEST['pid'] ?? 0 );
        self::editor_link( wp_is_post_revision( $id ) ?: $id );
    }

    public static function owner_actions( $actions, $id ) {
        if ( ! empty( $actions['edit'] ) && self::can_edit( $id ) ) {
            $actions['koopo_place_commerce'] = [
                'icon' => 'fas fa-utensils',
                'title' => self::EDIT_LABEL,
                'url' => self::editor_url( $id ),
            ];
        }
        return $actions;
    }

    private static function editor_link( $id ) {
        if ( self::can_edit( $id ) ) {
            printf( '<p class="koopo-editor-launch-wrap"><a class="koopo-editor-launch" href="%s">%s</a></p>',
                esc_url( self::editor_url( $id ) ), esc_html( self::EDIT_LABEL ) );
        }
    }

    private static function data( $id ) {
        return (array) ( get_post_meta( $id, self::META, true ) ?: [] );
    }

    public static function https_url( $url ) {
        if ( ! is_string( $url ) || ! filter_var( $url, FILTER_VALIDATE_URL ) ) {
            return false;
        }
        $parts = wp_parse_url( $url );
        return ! empty( $parts )
            && ! preg_match( '/[\\\\\x00-\x20\x7f]/', $url )
            && 'https' === strtolower( $parts['scheme'] ?? '' )
            && ! empty( $parts['host'] )
            && ! isset( $parts['user'] ) && ! isset( $parts['pass'] )
            && ( ! isset( $parts['port'] ) || 443 === $parts['port'] );
    }

    public static function validate_link( $group, $platform, $url, $kind ) {
        $rule = self::PLATFORMS[$group][$platform] ?? null;
        if ( ! $rule || ! self::https_url( $url ) || ! in_array( $kind, ['marketplace', 'direct'], true ) ) {
            return false;
        }

        $host = strtolower( wp_parse_url( $url, PHP_URL_HOST ) );
        $path = wp_parse_url( $url, PHP_URL_PATH ) ?: '/';
        $hosts = $rule[1];
        $allow_subdomain = ! empty( $rule[3] );
        $pattern = $rule[2] ?? null;
        if ( 'doordash' === $platform && 'direct' === $kind ) {
            $hosts[] = 'order.online';
            $pattern = 'order.online' === preg_replace( '/^www\./', '', $host )
                ? '~^/store/[^/]+-(\d+)/?$~D' : '~^/(?:store|business)/[^/]+-(\d+)/?$~D';
        }
        if ( 'other' !== $platform ) {
            $matched = false;
            foreach ( $hosts as $domain ) {
                if ( $host === $domain || $host === 'www.' . $domain || ( $allow_subdomain && substr( $host, -strlen( '.' . $domain ) ) === '.' . $domain ) ) {
                    $matched = true;
                    break;
                }
            }
            if ( ! $matched || '/' === $path ) {
                return false;
            }
        }
        if ( $pattern && ! preg_match( $pattern, $path, $match ) ) {
            return false;
        }
        return $match[1] ?? '';
    }

    private static function default_label( $group, $platform, $kind ) {
        if ( 'order_links' === $group && 'other' !== $platform ) {
            return self::PLATFORMS[$group][$platform][0];
        }
        if ( 'direct' === $kind ) {
            return 'order_links' === $group ? 'Order direct' : 'Reserve direct';
        }
        if ( 'other' === $platform ) {
            return 'order_links' === $group ? 'Order now' : 'Reserve';
        }
        return ( 'order_links' === $group ? 'Order on ' : 'Reserve on ' ) . self::PLATFORMS[$group][$platform][0];
    }

    private static function live_links( $data, $group ) {
        $rows = array_filter( $data[$group] ?? [], static function ( $row ) use ( $group ) {
            return ! empty( $row['owner_verified'] ) && 'dead' !== ( $row['link_status'] ?? '' )
                && false !== self::validate_link( $group, $row['platform'], $row['platform_url'], $row['link_kind'] );
        } );
        uasort( $rows, static function ( $a, $b ) {
            return $a['sort_order'] <=> $b['sort_order'];
        } );
        return $rows;
    }

    private static function live_widget( $data, $group ) {
        $widget = self::WIDGETS[$data['widget_platform'] ?? ''] ?? null;
        if ( ! $widget || $group !== $widget[0] || empty( $data['widget_code'] ) || empty( $data['widget_verified_date'] ) ) {
            return null;
        }
        return $widget;
    }

    private static function render_links( $data, $group ) {
        $rows = self::live_links( $data, $group );
        $widget = self::live_widget( $data, $group );
        $html = '';
        $sponsored = false;
        $printed_button = false;
        if ( $widget ) {
            unset( $rows[$widget[1]] );
            $html = self::widget_frame( $widget, $data['widget_code'] );
        }
        foreach ( $rows as $row ) {
            $url = add_query_arg( ['utm_source' => 'koopoonline', 'utm_medium' => 'listing'], $row['platform_url'] );
            // Network-specific adapters can register after partner approval.
            $affiliate = ! empty( $row['affiliate_ref'] ) && ! in_array( $row['affiliate_network'], ['', 'none', null], true );
            if ( $affiliate ) {
                $url = apply_filters( 'koopo_place_affiliate_url', $url, $row['affiliate_network'], $row['affiliate_ref'], $row['platform'] );
                if ( false === self::validate_link( $group, $row['platform'], $url, $row['link_kind'] ) ) {
                    $url = add_query_arg( ['utm_source' => 'koopoonline', 'utm_medium' => 'listing'], $row['platform_url'] );
                }
                $sponsored = true;
            }
            $label = $row['button_label'];
            if ( $label === ( $row['default_label'] ?? null ) ) {
                $label = self::default_label( $group, $row['platform'], $row['link_kind'] );
            }
            $html .= self::button( $url, $label, $affiliate, ! $printed_button, $row['platform'] );
            $printed_button = true;
        }
        if ( $sponsored ) {
            $html .= '<p>Koopo may earn a commission through links on this listing.</p>';
        }
        return $html;
    }

    private static function widget_frame( $widget, $code ) {
        $domain = $widget[2];
        $origins = "https://$domain https://*.$domain";
        $csp = "default-src 'none'; script-src 'unsafe-inline' $origins; style-src 'unsafe-inline' $origins; img-src data: $origins; connect-src $origins; frame-src $origins; font-src $origins; form-action $origins; base-uri 'none'";
        $document = '<!doctype html><meta charset="utf-8"><meta http-equiv="Content-Security-Policy" content="' . esc_attr( $csp ) . '">' . $code;
        return sprintf(
            '<iframe title="%s" sandbox="allow-scripts allow-forms allow-popups" referrerpolicy="no-referrer" loading="lazy" style="width:100%%;min-height:400px;border:0" srcdoc="%s"></iframe>',
            esc_attr( self::PLATFORMS[$widget[0]][$widget[1]][0] ),
            esc_attr( $document )
        );
    }

    private static function asset_url( $path ) {
        $plugin = dirname( __DIR__, 2 ) . '/koopo.php';
        return add_query_arg( 'ver', filemtime( dirname( $plugin ) . '/' . $path ), plugins_url( $path, $plugin ) );
    }

    public static function enqueue_editor_assets() {
        if ( is_user_logged_in() ) {
            wp_enqueue_style( 'koopo-place-editor', self::asset_url( 'assets/css/koopo-place-editor.css' ), [], null );
            wp_enqueue_script( 'koopo-place-editor', self::asset_url( 'assets/js/koopo-place-editor.js' ), [], null, true );
        }
    }

    public static function enqueue_admin_editor_assets( $hook ) {
        if ( 'post.php' === $hook && 'gd_place' === get_current_screen()->post_type ) {
            self::enqueue_editor_assets();
        }
    }

    public static function enqueue_button_styles() {
        if ( is_singular( 'gd_place' ) ) {
            $path = 'assets/css/koopo-place-commerce.css';
            $plugin = dirname( __DIR__, 2 ) . '/koopo.php';
            wp_enqueue_style( 'koopo-place-commerce', plugins_url( $path, $plugin ), [], filemtime( dirname( $plugin ) . '/' . $path ) );
        }
    }

    public static function button( $url, $label, $sponsored = false, $primary = false, $platform = '' ) {
        return sprintf(
            '<a class="koopo-place-action%s" href="%s" target="_blank" rel="%s">%s<span>%s</span></a>',
            $primary ? ' koopo-place-action--primary' : '',
            esc_url( $url ),
            $sponsored ? 'noopener sponsored' : 'noopener',
            $platform && 'other' !== $platform ? self::platform_icon( $platform ) : '',
            esc_html( $label )
        );
    }

    public static function tabs( $tabs, $post ) {
        $id = (int) ( $post->ID ?? 0 );
        if ( 'gd_place' !== get_post_type( $id ) ) {
            return $tabs;
        }
        $data = self::data( $id );
        $contents = [
            'order' => ['Order Now', self::render_links( $data, 'order_links' )],
            'reserve' => ['Reservation', self::render_links( $data, 'reserve_links' )],
            'menu' => ['Menu', Koopo_Place_Menu_Media::render( $data )],
        ];
        $commerce_tabs = [];
        foreach ( $contents as $key => [$label, $content] ) {
            if ( '' !== $content ) {
                $commerce_tabs[] = [
                    'id' => 'koopo_place_' . $key,
                    'tab_type' => 'standard',
                    'tab_key' => 'koopo_place_' . $key,
                    'tab_name' => $label,
                    'tab_icon' => '',
                    'tab_content_rendered' => $content,
                ];
            }
        }
        array_splice( $tabs, 1, 0, $commerce_tabs );
        return $tabs;
    }

    public static function schema( $schema, $post ) {
        if ( 'gd_place' !== $post->post_type || ! in_array( 'Restaurant', (array) ( $schema['@type'] ?? [] ), true ) ) {
            return $schema;
        }
        $data = self::data( $post->ID );
        foreach ( ['order_links' => 'OrderAction', 'reserve_links' => 'ReserveAction'] as $group => $type ) {
            foreach ( self::live_links( $data, $group ) as $row ) {
                $schema['potentialAction'][] = [
                    '@type' => $type,
                    'target' => ['@type' => 'EntryPoint', 'urlTemplate' => $row['platform_url']],
                ];
            }
        }
        return $schema;
    }

    public static function redirect_menu() {
        add_submenu_page( 'edit.php?post_type=gd_place', 'Place link redirects', 'Link redirects', 'manage_options', 'koopo-place-link-redirects', [self::class, 'redirect_queue'] );
    }

    public static function redirect_queue() {
        $page = max( 1, absint( $_GET['paged'] ?? 1 ) );
        $query = new WP_Query( [
            'post_type' => 'gd_place',
            'post_status' => 'publish',
            'posts_per_page' => 30,
            'paged' => $page,
            'meta_query' => [[
                'key' => self::META,
                'value' => 's:11:"link_status";s:8:"redirect";',
                'compare' => 'LIKE',
            ]],
        ] );
        echo '<div class="wrap"><h1>Place link redirects</h1>';
        if ( ! $query->posts ) {
            echo '<p>No redirects awaiting review.</p>';
        }
        echo '<ul>';
        foreach ( $query->posts as $post ) {
            $data = self::data( $post->ID );
            $redirects = [];
            foreach ( self::PLATFORMS as $group => $platforms ) {
                foreach ( $data[$group] ?? [] as $row ) {
                    if ( isset( $platforms[$row['platform']] ) && 'redirect' === ( $row['link_status'] ?? '' ) ) {
                        $redirects[] = $platforms[$row['platform']][0];
                    }
                }
            }
            if ( $redirects ) {
                printf( '<li><a href="%s">%s</a> (%s)</li>', esc_url( self::editor_url( $post->ID ) ), esc_html( $post->post_title ), esc_html( implode( ', ', $redirects ) ) );
            }
        }
        echo '</ul>';
        if ( $page > 1 ) {
            printf( '<p><a href="%s">Previous page</a></p>', esc_url( add_query_arg( 'paged', $page - 1 ) ) );
        }
        if ( $page < $query->max_num_pages ) {
            printf( '<p><a href="%s">Next page</a></p>', esc_url( add_query_arg( 'paged', $page + 1 ) ) );
        }
        echo '</div>';
    }

    public static function editor() {
        $id = absint( $_GET['listing'] ?? 0 );
        if ( ! self::can_edit( $id ) ) {
            wp_die( 'You cannot edit this place.', '', ['response' => 403] );
        }

        $data = self::data( $id );
        $error = '';
        $admin = current_user_can( 'manage_options' );
        $fragment = '1' === ( $_GET['fragment'] ?? '' );
        $action_url = $fragment ? add_query_arg( 'fragment', '1', self::editor_url( $id ) ) : self::editor_url( $id );
        $input = [];
        if ( $admin && isset( $_GET['preview_widget'] ) && 'GET' === $_SERVER['REQUEST_METHOD'] ) {
            nocache_headers();
            header( "X-Frame-Options: DENY" );
            $widget = self::WIDGETS[$data['widget_platform'] ?? ''] ?? null;
            if ( $widget && ! empty( $data['widget_code'] ) ) {
                echo '<!doctype html><meta charset="utf-8"><title>Saved place widget preview</title>';
                echo self::widget_frame( $widget, $data['widget_code'] );
            }
            exit;
        }

        if ( 'POST' === $_SERVER['REQUEST_METHOD'] ) {
            check_admin_referer( self::ACTION . $id );
            $input = wp_unslash( $_POST );
            $created = [];
            try {
                if ( ( $input['revision'] ?? '' ) !== hash( 'sha256', serialize( $data ) ) ) {
                    throw new RuntimeException( 'The listing changed while you were editing. Review the latest values below before saving again.' );
                }
                $updated = self::save_fields( $input, $data, $admin, $id, $created );
                if ( $updated !== $data && ! update_post_meta( $id, self::META, wp_slash( $updated ), $data ?: '' ) ) {
                    throw new RuntimeException( 'The listing changed while you were editing. Reload the editor and try again.' );
                }
                if ( $updated !== $data ) {
                    do_action( 'litespeed_purge_post', $id );
                }
                wp_safe_redirect( add_query_arg( 'saved', '1', $action_url ) );
                exit;
            } catch ( RuntimeException $exception ) {
                Koopo_Place_Menu_Media::cleanup( $created );
                $error = $exception->getMessage();
            }
        }

        nocache_headers();
        header( "Content-Security-Policy: default-src 'none'; style-src 'self'; script-src 'self'; img-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'" );
        require __DIR__ . '/editor.php';
        exit;
    }

    public static function select( $name, $options, $value ) {
        printf( '<select name="%s">', esc_attr( $name ) );
        foreach ( $options as $key => $label ) {
            printf( '<option value="%s"%s>%s</option>', esc_attr( $key ), selected( $value, $key, false ), esc_html( $label ) );
        }
        echo '</select>';
    }

    private static function platform_icon( $platform ) {
        if ( 'other' === $platform ) {
            return '<span class="koopo-platform-icon koopo-platform-icon--other" aria-hidden="true">+</span>';
        }
        $plugin = dirname( __DIR__, 2 ) . '/koopo.php';
        $url = plugins_url( 'assets/images/place-platforms/' . $platform . '.jpg', $plugin );
        return sprintf( '<img class="koopo-platform-icon" src="%s" width="36" height="36" alt="">', esc_url( $url ) );
    }

    private static function editor_links( $data, $group, $admin, $input ) {
        foreach ( self::PLATFORMS[$group] as $platform => $rule ) {
            $old = $data[$group][$platform] ?? [];
            $submitted = $input[$group][$platform] ?? null;
            $row = is_array( $submitted ) ? $submitted + $old : $old;
            $url = is_string( $row['platform_url'] ?? null ) ? $row['platform_url'] : '';
            $name = $group . '[' . $platform . ']';
            $verified = ! empty( $old['owner_verified'] ) && $url === ( $old['platform_url'] ?? '' );
            ?>
            <details class="koopo-platform" <?php echo is_array( $submitted ) && $url ? 'open' : ''; ?>>
                <summary>
                    <?php echo self::platform_icon( $platform ); ?>
                    <span><?php echo esc_html( 'other' === $platform ? 'Another website' : $rule[0] ); ?></span>
                    <small><?php echo $url ? ( $verified ? 'Added' : 'Review link' ) : 'Add link'; ?></small>
                </summary>
                <div class="koopo-platform-fields">
                    <label><?php echo 'order_links' === $group ? 'Link where customers can order' : 'Link where customers can book'; ?>
                        <input type="url" name="<?php echo esc_attr( $name ); ?>[platform_url]" value="<?php echo esc_attr( $url ); ?>" placeholder="https://" inputmode="url">
                    </label>
                    <?php if ( $url ) : ?><p class="koopo-editor-hint">Clear this link and save to remove it.</p><?php endif; ?>
                    <label class="koopo-editor-check">
                        <input type="checkbox" name="<?php echo esc_attr( $name ); ?>[verify]" value="1" <?php checked( ! empty( $row['verify'] ) ); ?>>
                        <?php
                        if ( $verified ) {
                            echo 'I checked this link again.';
                        } else {
                            echo $admin ? 'I opened this link and matched the street address.' : 'I checked that this link is for my location.';
                        }
                        ?>
                    </label>
                    <?php if ( 'redirect' === ( $old['link_status'] ?? '' ) || 'dead' === ( $old['link_status'] ?? '' ) ) : ?>
                        <p class="koopo-editor-hint">This link has changed or may be unavailable. Check it and paste the current link.</p>
                    <?php endif; ?>
                    <details class="koopo-editor-advanced">
                        <summary>Link settings</summary>
                        <label>How do customers place an order or book?
                            <?php self::select( $name . '[link_kind]', ['marketplace' => 'On the service’s website', 'direct' => 'Through my own online ordering or booking page'], $row['link_kind'] ?? 'marketplace' ); ?>
                        </label>
                        <label>Custom button text
                            <input type="text" maxlength="80" name="<?php echo esc_attr( $name ); ?>[button_label]" value="<?php echo esc_attr( ( $row['button_label'] ?? '' ) !== ( $row['default_label'] ?? '' ) ? ( $row['button_label'] ?? '' ) : '' ); ?>">
                        </label>
                        <label>Display position <input type="number" name="<?php echo esc_attr( $name ); ?>[sort_order]" value="<?php echo esc_attr( $row['sort_order'] ?? 0 ); ?>"></label>
                        <?php if ( $verified ) : ?>
                            <label class="koopo-editor-check"><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[unverify]" value="1" <?php checked( ! empty( $row['unverify'] ) ); ?>> Hide until verified again</label>
                        <?php endif; ?>
                        <?php if ( $admin ) : ?>
                            <label>Admin notes <textarea name="<?php echo esc_attr( $name ); ?>[notes]" rows="2"><?php echo esc_textarea( $row['notes'] ?? '' ); ?></textarea></label>
                        <?php endif; ?>
                    </details>
                </div>
            </details>
            <?php
        }
    }

    private static function save_fields( $input, $data, $admin, $id, &$created ) {
        foreach ( self::PLATFORMS as $group => $platforms ) {
            $rows = [];
            foreach ( $platforms as $platform => $rule ) {
                $old = $data[$group][$platform] ?? [];
                $raw = $input[$group][$platform] ?? [];
                $url = is_string( $raw['platform_url'] ?? null ) ? trim( $raw['platform_url'] ) : '';
                if ( '' === $url ) {
                    continue;
                }
                $kind = $raw['link_kind'] ?? $old['link_kind'] ?? 'marketplace';
                $platform_id = self::validate_link( $group, $platform, $url, $kind );
                if ( false === $platform_id ) {
                    throw new RuntimeException( 'Paste a valid HTTPS URL for ' . $rule[0] . '.' );
                }
                $url = remove_query_arg( ['utm_source', 'utm_medium'], $url );
                $same_url = $url === ( $old['platform_url'] ?? '' );
                $preserve_verification = $same_url && ! empty( $old['owner_verified'] ) && empty( $raw['verify'] );
                $verified = empty( $raw['unverify'] ) && ( $preserve_verification || ! empty( $raw['verify'] ) );
                $default = self::default_label( $group, $platform, $kind );
                $rows[$platform] = [
                    'platform' => $platform,
                    'platform_url' => $url,
                    'platform_id' => $platform_id,
                    'link_kind' => $kind,
                    'button_label' => sanitize_text_field( $raw['button_label'] ?? '' ) ?: $default,
                    'default_label' => $default,
                    'sort_order' => (int) ( $raw['sort_order'] ?? 0 ),
                    'affiliate_network' => $old['affiliate_network'] ?? null,
                    'affiliate_ref' => $old['affiliate_ref'] ?? null,
                    'owner_verified' => $verified,
                    'verified_date' => $verified ? ( $preserve_verification ? $old['verified_date'] : gmdate( 'c' ) ) : null,
                    'verified_by' => $verified ? ( $preserve_verification ? $old['verified_by'] : ( $admin ? 'admin_click_test' : 'owner' ) ) : null,
                    'last_checked' => $same_url ? ( $old['last_checked'] ?? null ) : null,
                    'link_status' => $same_url ? ( $old['link_status'] ?? null ) : null,
                    'notes' => $admin ? sanitize_textarea_field( $raw['notes'] ?? '' ) : ( $old['notes'] ?? '' ),
                ];
            }
            $data[$group] = $rows;
        }

        $platform = sanitize_key( $input['widget_platform'] ?? '' );
        $code = trim( (string) ( $input['widget_code'] ?? '' ) );
        if ( '' !== $platform && ( ! isset( self::WIDGETS[$platform] ) || '' === $code || strlen( $code ) > 50000 ) ) {
            throw new RuntimeException( 'Choose a supported platform and paste its widget code (up to 50 KB).' );
        }
        $code = '' === $platform ? '' : $code;
        $same_widget = $platform === ( $data['widget_platform'] ?? '' ) && $code === ( $data['widget_code'] ?? '' );
        $data['widget_platform'] = $platform;
        $data['widget_code'] = $code;
        $data['widget_verified_date'] = $same_widget && $code
            ? ( $admin ? ( ! empty( $input['verify_widget'] ) ? ( $data['widget_verified_date'] ?? gmdate( 'c' ) ) : null ) : ( $data['widget_verified_date'] ?? null ) )
            : null;

        return Koopo_Place_Menu_Media::save( $id, $data, $input, $created );
    }

    public static function schedule() {
        if ( ! wp_next_scheduled( self::CHECK ) ) {
            wp_schedule_event( time() + WEEK_IN_SECONDS, 'weekly', self::CHECK );
        }
    }

    public static function check_batch( $after = 0 ) {
        global $wpdb;
        $ids = $wpdb->get_col( $wpdb->prepare(
            "SELECT p.ID FROM {$wpdb->posts} p WHERE p.ID > %d AND p.post_type = 'gd_place'
                AND p.post_status = 'publish' AND EXISTS (
                    SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id = p.ID AND m.meta_key = %s
                ) ORDER BY p.ID LIMIT 1",
            $after,
            self::META
        ) );
        if ( ! $ids ) {
            return;
        }
        foreach ( $ids as $id ) {
            $previous = self::data( $id );
            $data = $previous;
            foreach ( self::PLATFORMS as $group => $platforms ) {
                foreach ( $data[$group] ?? [] as $platform => $row ) {
                    if ( empty( $row['owner_verified'] ) || false === self::validate_link( $group, $platform, $row['platform_url'], $row['link_kind'] ) ) {
                        continue;
                    }
                    $response = wp_safe_remote_head( $row['platform_url'], ['timeout' => 2, 'redirection' => 0] );
                    $status = (int) wp_remote_retrieve_response_code( $response );
                    $data[$group][$platform]['last_checked'] = gmdate( 'c' );
                    if ( 200 <= $status && 300 > $status ) {
                        $data[$group][$platform]['link_status'] = 'ok';
                    } elseif ( 300 <= $status && 400 > $status && wp_remote_retrieve_header( $response, 'location' ) ) {
                        $data[$group][$platform]['link_status'] = 'redirect';
                    } elseif ( in_array( $status, [404, 410], true ) ) {
                        $data[$group][$platform]['link_status'] = 'dead';
                    }
                }
            }
            if ( $data !== $previous ) {
                update_post_meta( $id, self::META, wp_slash( $data ), $previous );
            }
        }
        wp_schedule_single_event( time() + 60, self::CHECK_BATCH, [(int) end( $ids )] );
    }
}

Koopo_Place_Commerce::register();
