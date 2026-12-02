<?php
/**
 * Koopo bridge for GeoDirectory listing videos uploaded to Bunny Stream.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Koopo_Geodir_Bunny_Video {
    const FIELD_KEY = 'koopo_bunny_videos';
    const META_KEY  = '_koopo_geodir_bunny_videos';
    const NONCE     = 'koopo_geodir_bunny_video';
    const SESSION_META = '_koopo_geodir_upload_session';

    private static $instance = null;
    private static $rendered = false;

    public static function instance() {
        if ( null === self::$instance ) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    private function __construct() {
        add_action( 'init', array( $this, 'register_assets' ) );
        add_action( 'wp_enqueue_scripts', array( $this, 'maybe_enqueue_detail_assets' ) );
        add_action( 'rest_api_init', array( $this, 'register_rest_routes' ) );
        require_once __DIR__ . '/class-koopo-geodir-video-rest.php';
        add_action( 'rest_api_init', array( 'Koopo_Geodir_Video_REST', 'register' ) );

        add_filter( 'geodir_filter_geodir_post_custom_fields', array( $this, 'listing_field_copy' ), 30, 3 );
        add_filter( 'geodir_custom_fields_predefined', array( $this, 'register_predefined_field' ), 20, 2 );
        add_filter( 'geodir_custom_field_input_html_' . self::FIELD_KEY, array( $this, 'render_form_field' ), 20, 2 );
        add_action( 'geodir_after_custom_form_field_video', array( $this, 'render_fallback_after_video_field' ), 20, 3 );
        add_action( 'geodir_post_saved', array( $this, 'save_listing_videos' ), 20, 4 );

        add_filter( 'geodir_single_post_tab_content', array( $this, 'append_to_video_tab' ), 20, 3 );
        add_filter( 'geodir_single_post_tabs_array', array( $this, 'ensure_video_tab' ), 20, 2 );
    }

    private static function sharing_enabled() {
        return class_exists( 'Koopo_Video_Geodir' ) && Koopo_Video_Geodir::enabled();
    }

    public static function upload_help() {
        if ( self::sharing_enabled() ) {
            return __( "Upload videos to showcase your place or event. Once your listing is published and your videos are ready, they’ll appear in the Koopo feed and video search, helping more people discover you.", 'koopo' );
        }
        return __( 'Upload videos to showcase your place or event and help more people discover you.', 'koopo' );
    }

    public static function video_link_help() {
        $help = __( "Paste the full video URL from your browser’s address bar, for example: https://www.youtube.com/watch?v=M7lc1UVf-VE\nEnter one URL per line for multiple videos. Linked videos appear only on your listing.", 'koopo' );
        if ( self::sharing_enabled() ) {
            $help .= ' ' . __( 'Upload videos directly below to share them in the Koopo feed.', 'koopo' );
        }
        return $help;
    }

    /** Apply after the GeoDirectory field cache so persisted legacy copy cannot leak into forms. */
    public function listing_field_copy( $fields, $package_id, $post_type ) {
        if ( ! in_array( $post_type, $this->supported_post_types(), true ) ) { return $fields; }
        foreach ( $fields as &$field ) {
            $name = $field['name'] ?? $field['htmlvar_name'] ?? '';
            if ( 'video' === $name ) {
                $field['frontend_title'] = __( 'Video Links', 'koopo' );
                $field['desc'] = $field['frontend_desc'] = self::video_link_help();
            } elseif ( self::FIELD_KEY === $name ) {
                $field['desc'] = $field['frontend_desc'] = self::upload_help();
            }
        }
        unset( $field );
        return $fields;
    }

    public function register_assets() {
        wp_register_style(
            'koopo-geodir-bunny-video',
            plugins_url( 'assets/css/koopo-geodir-bunny-video.css', dirname( dirname( __DIR__ ) ) . '/koopo.php' ),
            array(),
            $this->asset_version( 'assets/css/koopo-geodir-bunny-video.css' )
        );

        if ( ! wp_script_is( 'koopo-video-tus', 'registered' ) ) {
            wp_register_script(
                'koopo-video-tus',
                'https://cdn.jsdelivr.net/npm/tus-js-client@4.1.0/dist/tus.min.js',
                array(),
                '4.1.0',
                true
            );
        }

        wp_register_script(
            'koopo-geodir-bunny-video',
            plugins_url( 'assets/js/koopo-geodir-bunny-video.js', dirname( dirname( __DIR__ ) ) . '/koopo.php' ),
            array( 'koopo-video-tus' ),
            $this->asset_version( 'assets/js/koopo-geodir-bunny-video.js' ),
            true
        );
    }

    public function maybe_enqueue_detail_assets() {
        if ( ! is_singular( $this->supported_post_types() ) ) {
            return;
        }

        $post_id = get_queried_object_id();
        if ( $post_id && ! empty( $this->get_listing_videos( $post_id ) ) ) {
            wp_enqueue_style( 'koopo-geodir-bunny-video' );
        }
    }

    public function register_predefined_field( $fields, $post_type ) {
        if ( ! in_array( $post_type, $this->supported_post_types(), true ) ) {
            return $fields;
        }

        $fields[ self::FIELD_KEY ] = array(
            'field_type'  => 'html',
            'class'       => 'gd-koopo-bunny-videos',
            'icon'        => 'fas fa-video',
            'name'        => __( 'Koopo Bunny Video Upload', 'koopo' ),
            'description' => __( 'Adds a Koopo upload control that stores listing videos in Bunny Stream.', 'koopo' ),
            'single_use'  => self::FIELD_KEY,
            'defaults'    => array(
                'data_type'          => 'TEXT',
                'admin_title'        => __( 'Uploaded Videos', 'koopo' ),
                'frontend_title'     => __( 'Uploaded Videos', 'koopo' ),
                'frontend_desc'      => self::upload_help(),
                'htmlvar_name'       => self::FIELD_KEY,
                'is_active'          => true,
                'for_admin_use'      => false,
                'default_value'      => '',
                'show_in'            => '',
                'is_required'        => false,
                'option_values'      => '',
                'validation_pattern' => '',
                'validation_msg'     => '',
                'required_msg'       => '',
                'field_icon'         => 'fas fa-video',
                'css_class'          => '',
                'cat_sort'           => false,
                'cat_filter'         => false,
                'single_use'         => true,
            ),
        );

        return $fields;
    }

    public function render_fallback_after_video_field( $listing_type = '', $package_id = 0, $field = array() ) {
        if ( self::$rendered || ! in_array( $listing_type, $this->supported_post_types(), true ) ) {
            return;
        }

        echo $this->render_form_field( '', array(
            'frontend_title' => __( 'Uploaded Videos', 'koopo' ),
            'desc'           => self::upload_help(),
            'name'           => self::FIELD_KEY,
            'post_type'      => $listing_type,
        ) );
    }

    public function render_form_field( $html, $field ) {
        if ( self::$rendered ) {
            return '';
        }

        self::$rendered = true;

        $post_id = $this->current_form_post_id();
        $videos  = $post_id ? $this->get_listing_videos( $post_id ) : array();

        $this->enqueue_form_assets();

        $config = array(
            'root'          => esc_url_raw( rest_url( 'koopo/v1/geodir/bunny-videos' ) ),
            'nonce'         => wp_create_nonce( 'wp_rest' ),
            'postId'        => $post_id,
            'postType'      => $post_id ? get_post_type( $post_id ) : ( ! empty( $field['post_type'] ) ? $field['post_type'] : sanitize_key( $_REQUEST['listing_type'] ?? $_REQUEST['post_type'] ?? ( $GLOBALS['gd_post']->post_type ?? 'gd_place' ) ) ),
            'maxUploadMb'   => $this->max_upload_mb(),
            'acceptedMimes' => $this->allowed_video_mimes(),
            'text'          => array(
                'choose'     => __( 'Upload Video', 'koopo' ),
                'uploading'  => __( 'Uploading...', 'koopo' ),
                'processing' => __( 'Processing', 'koopo' ),
                'ready'      => __( 'Ready', 'koopo' ),
                'failed'     => __( 'Upload failed. Please try again.', 'koopo' ),
                'remove'     => __( 'Remove', 'koopo' ),
            ),
        );

        $title = ! empty( $field['frontend_title'] ) ? (string) $field['frontend_title'] : __( 'Uploaded Videos', 'koopo' );
        $desc = self::upload_help();

        ob_start();
        ?>
        <div class="geodir_form_row clearfix gd-fieldset-details koopo-gd-bunny-field" data-koopo-gd-bunny-video data-config="<?php echo esc_attr( wp_json_encode( $config ) ); ?>">
            <label><?php echo esc_html( $title ); ?></label>
            <div class="koopo-gd-bunny-field__control">
                <input type="file" accept="<?php echo esc_attr( implode( ',', $this->allowed_video_mimes() ) ); ?>" data-koopo-gd-bunny-file hidden />
                <button type="button" class="button koopo-gd-bunny-field__button" data-koopo-gd-bunny-pick><?php esc_html_e( 'Upload Video', 'koopo' ); ?></button>
                <span class="koopo-gd-bunny-field__status" data-koopo-gd-bunny-status></span>
            </div>
            <div class="koopo-gd-bunny-field__progress" data-koopo-gd-bunny-progress hidden>
                <span data-koopo-gd-bunny-progress-bar></span>
            </div>
            <label class="koopo-gd-bunny-field__rights"><input type="checkbox" data-koopo-gd-bunny-rights /> <?php esc_html_e( 'I confirm that I have the rights or necessary permission to submit this content.', 'koopo' ); ?></label>
            <?php wp_nonce_field( self::NONCE, self::NONCE . '_nonce', false ); ?>
            <div class="koopo-gd-bunny-field__list" data-koopo-gd-bunny-list></div>
            <input type="hidden" name="<?php echo esc_attr( self::FIELD_KEY ); ?>_payload" value="<?php echo esc_attr( wp_json_encode( $videos ) ); ?>" data-koopo-gd-bunny-payload />
            <?php if ( '' !== trim( $desc ) ) : ?>
                <span class="geodir_message_note"><?php echo esc_html( $desc ); ?></span>
            <?php endif; ?>
        </div>
        <?php
        return ob_get_clean();
    }

    public function register_rest_routes() {
        register_rest_route( 'koopo/v1', '/geodir/bunny-videos/init', array(
            'methods'             => WP_REST_Server::CREATABLE,
            'permission_callback' => array( $this, 'can_upload_from_request' ),
            'callback'            => array( $this, 'rest_init_upload' ),
        ) );

        register_rest_route( 'koopo/v1', '/geodir/bunny-videos/complete', array(
            'methods'             => WP_REST_Server::CREATABLE,
            'permission_callback' => array( $this, 'can_upload_from_request' ),
            'callback'            => array( $this, 'rest_complete_upload' ),
        ) );

        register_rest_route( 'koopo/v1', '/geodir/bunny-videos/remove', array(
            'methods'             => WP_REST_Server::CREATABLE,
            'permission_callback' => array( $this, 'can_upload_from_request' ),
            'callback'            => array( $this, 'rest_remove_video' ),
        ) );
    }

    public function can_upload_from_request( WP_REST_Request $request ) {
        if ( ! is_user_logged_in() ) {
            return new WP_Error( 'koopo_gd_video_login_required', __( 'Please log in to upload videos.', 'koopo' ), array( 'status' => 401 ) );
        }

        $post_id = absint( (int) $request->get_param( 'post_id' ) );
        if ( ! $post_id ) {
            $post_type = sanitize_key( (string) $request->get_param( 'post_type' ) );
            if ( ! in_array( $post_type, $this->supported_post_types(), true ) ) {
                return new WP_Error( 'invalid_listing_type', 'Choose a supported listing type.', array( 'status' => 400 ) );
            }
            return GeoDir_Post_Limit::user_can_add_post( array( 'post_type' => $post_type, 'post_author' => get_current_user_id() ), true );
        }

        if ( ! in_array( get_post_type( $post_id ), $this->supported_post_types(), true ) ) {
            return new WP_Error( 'koopo_gd_video_invalid_post_type', __( 'Videos can only be uploaded to supported directory listings.', 'koopo' ), array( 'status' => 400 ) );
        }

        if ( $this->can_edit_listing( $post_id ) ) {
            return true;
        }

        return new WP_Error( 'koopo_gd_video_forbidden', __( 'You cannot edit videos for this listing.', 'koopo' ), array( 'status' => 403 ) );
    }

    public function rest_init_upload( WP_REST_Request $request ) {
        $provider = $this->bunny_provider();
        if ( is_wp_error( $provider ) ) {
            return $provider;
        }

        $mime = sanitize_text_field( (string) $request->get_param( 'mime' ) );
        $size = absint( (int) $request->get_param( 'size' ) );
        $name = sanitize_file_name( (string) $request->get_param( 'name' ) );

        $validation = $this->validate_upload( $mime, $size );
        if ( is_wp_error( $validation ) ) {
            return $validation;
        }

        $rate_limit = Koopo_Video_REST::enforce_rate_limit( 'upload_init', $request );
        if ( is_wp_error( $rate_limit ) ) {
            return $rate_limit;
        }
        if ( ! rest_sanitize_boolean( $request->get_param( 'rights_confirmation' ) ) ) {
            return new WP_Error( 'rights_confirmation_required', 'Confirm that you have permission to upload this video.', array( 'status' => 400 ) );
        }
        $post_id = absint( $request->get_param( 'post_id' ) );
        $post_type = $post_id ? get_post_type( $post_id ) : sanitize_key( $request->get_param( 'post_type' ) );
        $video_id = wp_insert_post( array(
            'post_type' => Koopo_Video::CPT, 'post_status' => 'draft',
            'post_author' => get_current_user_id(), 'post_title' => $name ?: 'Uploaded video',
        ), true );
        if ( is_wp_error( $video_id ) ) {
            return $video_id;
        }
        $token = wp_generate_password( 48, false, false );
        update_post_meta( $video_id, self::SESSION_META, array(
            'token_hash' => hash( 'sha256', $token ), 'owner' => get_current_user_id(),
            'post_type' => $post_type, 'post_id' => $post_id, 'expires' => time() + DAY_IN_SECONDS,
            'completed' => false,
        ) );
        // Keep all ordinary publication entry points in draft during Phase 1.
        foreach ( array(
            Koopo_Video::META_PUBLICATION_MODE => 'draft', Koopo_Video::META_VISIBILITY => 'private',
            Koopo_Video::META_SOURCE_TYPE => 'file', Koopo_Video::META_TYPE => 'long',
            Koopo_Video::META_STATUS => 'uploading', Koopo_Video::META_PROVIDER => 'bunny',
            Koopo_Video::META_UPLOAD_SIZE => $size, Koopo_Video::META_UPLOAD_MIME => $mime,
            Koopo_Video::META_UPLOAD_STARTED_AT => time(),
            '_koopo_video_upload_origin' => 'geodir_direct',
            '_koopo_video_source_post_type' => $post_type,
        ) as $key => $value ) {
            update_post_meta( $video_id, $key, $value );
        }
        update_post_meta( $video_id, Koopo_Video::META_RIGHTS_CONFIRMATION, array(
            'user_id' => get_current_user_id(), 'confirmed_at_gmt' => current_time( 'mysql', true ),
            'policy_version' => Koopo_Video::RIGHTS_POLICY_VERSION,
        ) );
        $response = $provider->init_upload( array( 'title' => $name ?: 'Uploaded video', 'mime' => $mime, 'size' => $size ) );
        if ( is_wp_error( $response ) ) {
            update_post_meta( $video_id, Koopo_Video::META_STATUS, 'failed' );
            return $response;
        }
        update_post_meta( $video_id, Koopo_Video::META_PROVIDER_ID, $response['provider_video_id'] );
        $response['binding_contract'] = 'listing-session-v1';
        $response['video_id'] = $video_id;
        $response['session_token'] = $token;
        return new WP_REST_Response( $response, 200 );
    }

    private function session_for( $video_id, $token, $post_id ) {
        $session = get_post_meta( $video_id, self::SESSION_META, true );
        if ( ! is_array( $session ) || (int) $session['owner'] !== get_current_user_id()
            || (int) $session['expires'] < time() || ! $token
            || ! hash_equals( $session['token_hash'], hash( 'sha256', $token ) )
            || ( (int) $session['post_id'] && (int) $session['post_id'] !== (int) $post_id )
            || ( $post_id && get_post_type( $post_id ) !== $session['post_type'] ) ) {
            return new WP_Error( 'invalid_upload_session', 'This upload session is invalid or expired.', array( 'status' => 403 ) );
        }
        return $session;
    }

    public function rest_complete_upload( WP_REST_Request $request ) {
        $video_id = absint( $request->get_param( 'video_id' ) );
        $post_id = absint( $request->get_param( 'post_id' ) );
        $token = (string) $request->get_param( 'session_token' );
        $session = $this->session_for( $video_id, $token, $post_id );
        if ( is_wp_error( $session ) ) {
            return $session;
        }
        $provider = $this->bunny_provider();
        if ( is_wp_error( $provider ) ) {
            return $provider;
        }
        $provider_video_id = get_post_meta( $video_id, Koopo_Video::META_PROVIDER_ID, true );
        $result = $provider->complete_upload( array( 'video_id' => $video_id, 'provider_video_id' => $provider_video_id ) );
        if ( is_wp_error( $result ) ) {
            return $result;
        }
        update_post_meta( $video_id, Koopo_Video::META_STATUS, $result['status'] );
        $item = $this->build_video_item( $provider_video_id, get_the_title( $video_id ) );
        $item['video_id'] = $video_id;
        update_post_meta( $video_id, '_koopo_geodir_completed_item', $item );
        $session['completed'] = true;
        update_post_meta( $video_id, self::SESSION_META, $session );
        if ( $post_id ) {
            $session['post_id'] = $post_id;
            update_post_meta( $video_id, self::SESSION_META, $session );
            update_post_meta( $video_id, '_koopo_video_source_post_id', $post_id );
            update_post_meta( $post_id, self::META_KEY, $this->upsert_video_item( $this->get_listing_videos( $post_id ), $item ) );
        }
        $item['session_token'] = $token;
        return new WP_REST_Response( $item, 200 );
    }

    public function validate_native_sessions( $entries, $type, $post_id = 0 ) {
        if ( ! is_array( $entries ) || count( $entries ) > 10 ) { return new WP_Error( 'invalid_video_sessions', 'Choose at most ten uploaded videos.', array( 'status' => 400 ) ); }
        foreach ( $entries as $entry ) {
            $id = absint( $entry['video_id'] ?? 0 );
            $session = $this->session_for( $id, (string) ( $entry['session_token'] ?? '' ), $post_id );
            if ( is_wp_error( $session ) || empty( $session['completed'] ) || $session['post_type'] !== $type
                || ! get_post_meta( $id, '_koopo_geodir_completed_item', true ) ) {
                return new WP_Error( 'invalid_video_session', 'Complete this video upload again before saving.', array( 'status' => 403 ) );
            }
        }
        return true;
    }

    public function bind_native_sessions( $entries, $post_id ) {
        if ( ! $this->can_edit_listing( $post_id ) ) { return new WP_Error( 'forbidden', 'You cannot edit this listing.', array( 'status' => 403 ) ); }
        $valid = $this->validate_native_sessions( $entries, get_post_type( $post_id ), $post_id );
        if ( is_wp_error( $valid ) ) { return $valid; }
        if ( ! $entries ) { return true; } // Saving unrelated fields must not rewrite existing listing media.
        $items = $this->get_listing_videos( $post_id );
        foreach ( $entries as $entry ) {
            $id = absint( $entry['video_id'] );
            $item = get_post_meta( $id, '_koopo_geodir_completed_item', true );
            $item['status'] = get_post_meta( $id, Koopo_Video::META_STATUS, true );
            $session = get_post_meta( $id, self::SESSION_META, true );
            $session['post_id'] = (int) $post_id;
            update_post_meta( $id, self::SESSION_META, $session );
            update_post_meta( $id, '_koopo_video_source_post_id', (int) $post_id );
            $items = $this->upsert_video_item( $items, $item );
        }
        update_post_meta( $post_id, self::META_KEY, $this->sanitize_video_items( $items ) );
        return true;
    }

    public function rest_remove_video( WP_REST_Request $request ) {
        $post_id = absint( (int) $request->get_param( 'post_id' ) );
        if ( ! $post_id || ( $request['video_id'] && ! get_post_meta( absint( $request['video_id'] ), '_koopo_video_source_post_id', true ) ) ) {
            $id = absint( $request['video_id'] );
            $session = $this->session_for( $id, (string) $request['session_token'], $post_id );
            if ( is_wp_error( $session ) || ( ! empty( $session['post_id'] ) && (int) $session['post_id'] !== $post_id ) ) { return new WP_Error( 'invalid_upload_session', 'Cannot remove this session.', array( 'status' => 403 ) ); }
            $this->detach_video( $id );
            return new WP_REST_Response( array( 'removed' => true ) );
        }
        $provider_video_id = sanitize_text_field( (string) $request->get_param( 'provider_video_id' ) );

        if ( $post_id && $provider_video_id && $this->can_edit_listing( $post_id ) ) {
            $videos = array_values( array_filter( $this->get_listing_videos( $post_id ), function ( $item ) use ( $provider_video_id, $post_id ) {
                if ( ! empty( $item['provider_video_id'] ) && $item['provider_video_id'] === $provider_video_id && ! empty( $item['video_id'] )
                    && (int) get_post_meta( $item['video_id'], '_koopo_video_source_post_id', true ) === $post_id
                    && get_post_meta( $item['video_id'], Koopo_Video::META_PROVIDER_ID, true ) === $provider_video_id ) {
                    $this->detach_video( $item['video_id'] );
                }
                return empty( $item['provider_video_id'] ) || $item['provider_video_id'] !== $provider_video_id;
            } ) );
            update_post_meta( $post_id, self::META_KEY, $videos );
        }

        return new WP_REST_Response( array( 'removed' => true ), 200 );
    }

    private function detach_video( $video_id ) {
        delete_post_meta( $video_id, '_koopo_video_source_post_id' );
        $session = get_post_meta( $video_id, self::SESSION_META, true );
        if ( is_array( $session ) ) {
            $session['completed'] = false;
            $session['expires'] = 0;
            update_post_meta( $video_id, self::SESSION_META, $session );
        }
    }

    public function save_listing_videos( $data, $gd_post, $post, $update = false ) {
        if ( empty( $post->ID ) || ! in_array( $post->post_type, $this->supported_post_types(), true ) ) {
            return;
        }

        if ( ! isset( $_POST[ self::FIELD_KEY . '_payload' ] ) ) {
            return;
        }

        if ( ! $this->can_edit_listing( $post->ID ) || ! isset( $_POST[ self::NONCE . '_nonce' ] )
            || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST[ self::NONCE . '_nonce' ] ) ), self::NONCE ) ) {
            return;
        }
        $raw = wp_unslash( $_POST[ self::FIELD_KEY . '_payload' ] );
        $decoded = json_decode( (string) $raw, true );
        if ( ! is_array( $decoded ) ) {
            return;
        }

        $existing = $this->get_listing_videos( $post->ID );
        $accepted = array();
        $bindings = array();
        foreach ( $decoded as $candidate ) {
            if ( ! is_array( $candidate ) ) { continue; }
            $found = false;
            foreach ( $existing as $item ) {
                if ( ! empty( $candidate['provider_video_id'] ) && $candidate['provider_video_id'] === $item['provider_video_id'] ) {
                    $accepted = $this->upsert_video_item( $accepted, $item );
                    $found = true;
                    break;
                }
            }
            if ( $found ) { continue; }
            $video_id = absint( $candidate['video_id'] ?? 0 );
            $session = $this->session_for( $video_id, (string) ( $candidate['session_token'] ?? '' ), $post->ID );
            if ( is_wp_error( $session ) || empty( $session['completed'] ) ) { return; }
            $guid = get_post_meta( $video_id, Koopo_Video::META_PROVIDER_ID, true );
            $item = $this->build_video_item( $guid, get_the_title( $video_id ) );
            $item['video_id'] = $video_id;
            $session['post_id'] = (int) $post->ID;
            $bindings[ $video_id ] = $session;
            $accepted = $this->upsert_video_item( $accepted, $item );
        }
        foreach ( $bindings as $video_id => $session ) {
            update_post_meta( $video_id, self::SESSION_META, $session );
            update_post_meta( $video_id, '_koopo_video_source_post_id', (int) $post->ID );
        }
        $kept_ids = array_column( $accepted, 'provider_video_id' );
        foreach ( $existing as $item ) {
            if ( ! empty( $item['video_id'] ) && ! in_array( $item['provider_video_id'], $kept_ids, true ) ) {
                $this->detach_video( $item['video_id'] );
            }
        }
        update_post_meta( $post->ID, self::META_KEY, $this->sanitize_video_items( $accepted ) );
    }

    public function append_to_video_tab( $content, $tab, $child = false ) {
        if ( $child || empty( $tab->tab_key ) || 'video' !== (string) $tab->tab_key ) {
            return $content;
        }

        $post_id = get_the_ID();
        if ( ! $post_id ) {
            return $content;
        }

        $videos = $this->refresh_listing_videos( $post_id );
        if ( empty( $videos ) ) {
            return $content;
        }

        return $content . $this->render_video_grid( $videos );
    }

    public function ensure_video_tab( $tabs_array, $gd_post ) {
        $post_id = ! empty( $gd_post->ID ) ? absint( (int) $gd_post->ID ) : get_the_ID();
        if ( ! $post_id || empty( $this->get_listing_videos( $post_id ) ) ) {
            return $tabs_array;
        }

        foreach ( $tabs_array as $tab ) {
            if ( ! empty( $tab['tab_key'] ) && 'video' === (string) $tab['tab_key'] ) {
                return $tabs_array;
            }
        }

        $tabs_array[] = array(
            'id'                   => 'koopo_bunny_video',
            'tab_type'             => 'standard',
            'tab_key'              => 'video',
            'tab_name'             => __( 'Video', 'koopo' ),
            'tab_icon'             => 'fas fa-video',
            'tab_content_rendered' => $this->render_video_grid( $this->refresh_listing_videos( $post_id ) ),
        );

        return $tabs_array;
    }

    private function render_video_grid( $videos ) {
        $provider = $this->bunny_provider();
        wp_enqueue_style( 'koopo-geodir-bunny-video' );

        ob_start();
        ?>
        <div class="koopo-gd-bunny-videos">
            <?php foreach ( $videos as $video ) : ?>
                <?php
                $provider_video_id = ! empty( $video['provider_video_id'] ) ? (string) $video['provider_video_id'] : '';
                $status = ! empty( $video['status'] ) ? (string) $video['status'] : 'processing';
                $embed_url = '';
                if ( $provider_video_id && ! is_wp_error( $provider ) ) {
                    $embed_url = method_exists( $provider, 'signed_embed_url' )
                        ? (string) $provider->signed_embed_url( $provider_video_id, false, true )
                        : (string) $provider->embed_url( $provider_video_id, false, true );
                }
                ?>
                <article class="koopo-gd-bunny-video">
                    <?php if ( 'ready' === $status && $embed_url ) : ?>
                        <iframe src="<?php echo esc_url( $embed_url ); ?>" loading="lazy" allow="accelerometer; gyroscope; autoplay; encrypted-media; picture-in-picture;" allowfullscreen></iframe>
                    <?php else : ?>
                        <div class="koopo-gd-bunny-video__placeholder">
                            <span><?php echo esc_html( 'failed' === $status ? __( 'Video failed to process.', 'koopo' ) : __( 'Video is processing.', 'koopo' ) ); ?></span>
                        </div>
                    <?php endif; ?>
                </article>
            <?php endforeach; ?>
        </div>
        <?php
        return ob_get_clean();
    }

    private function build_video_item( $provider_video_id, $title = '' ) {
        $provider = $this->bunny_provider();
        $state = ! is_wp_error( $provider ) ? $provider->fetch_video_state( $provider_video_id ) : array();
        $status = 'processing';
        $urls = array();

        if ( is_array( $state ) ) {
            $status = ! empty( $state['ready'] ) ? 'ready' : ( ! empty( $state['failed'] ) ? 'failed' : 'processing' );
            $urls = ! empty( $state['urls'] ) && is_array( $state['urls'] ) ? $state['urls'] : array();
        }

        return array(
            'provider'          => 'bunny',
            'provider_video_id' => $provider_video_id,
            'status'            => $status,
            'title'             => '' !== $title ? $title : __( 'Uploaded video', 'koopo' ),
            'poster_url'        => ! empty( $urls['poster_url'] ) ? esc_url_raw( $urls['poster_url'] ) : '',
            'hls_url'           => ! empty( $urls['hls_url'] ) ? esc_url_raw( $urls['hls_url'] ) : '',
            'embed_url'         => ! is_wp_error( $provider ) ? esc_url_raw( $provider->embed_url( $provider_video_id, false, true ) ) : '',
            'created_by'        => get_current_user_id(),
            'created_at'        => gmdate( 'c' ),
        );
    }

    private function refresh_listing_videos( $post_id ) {
        $videos = $this->get_listing_videos( $post_id );
        if ( empty( $videos ) ) {
            return array();
        }

        $provider = $this->bunny_provider();
        if ( is_wp_error( $provider ) ) {
            return $videos;
        }

        $changed = false;
        foreach ( $videos as &$video ) {
            if ( empty( $video['provider_video_id'] ) || 'processing' !== (string) $video['status'] ) {
                continue;
            }

            $state = $provider->fetch_video_state( $video['provider_video_id'] );
            if ( is_wp_error( $state ) || ! is_array( $state ) ) {
                continue;
            }

            $new_status = ! empty( $state['ready'] ) ? 'ready' : ( ! empty( $state['failed'] ) ? 'failed' : 'processing' );
            if ( $new_status !== $video['status'] ) {
                $video['status'] = $new_status;
                $changed = true;
            }

            if ( ! empty( $state['urls'] ) && is_array( $state['urls'] ) ) {
                foreach ( array( 'poster_url', 'hls_url' ) as $key ) {
                    if ( ! empty( $state['urls'][ $key ] ) && empty( $video[ $key ] ) ) {
                        $video[ $key ] = esc_url_raw( $state['urls'][ $key ] );
                        $changed = true;
                    }
                }
            }
        }
        unset( $video );

        if ( $changed ) {
            update_post_meta( $post_id, self::META_KEY, $videos );
        }

        return $videos;
    }

    private function get_listing_videos( $post_id ) {
        return $this->sanitize_video_items( get_post_meta( $post_id, self::META_KEY, true ) );
    }

    private function sanitize_video_items( $items ) {
        if ( ! is_array( $items ) ) {
            return array();
        }

        $clean = array();
        foreach ( $items as $item ) {
            if ( ! is_array( $item ) || empty( $item['provider_video_id'] ) ) {
                continue;
            }

            $status = ! empty( $item['status'] ) ? sanitize_key( (string) $item['status'] ) : 'processing';
            if ( ! in_array( $status, array( 'uploading', 'processing', 'ready', 'failed' ), true ) ) {
                $status = 'processing';
            }

            $clean[] = array(
                'video_id'          => absint( $item['video_id'] ?? 0 ),
                'provider'          => 'bunny',
                'provider_video_id' => sanitize_text_field( (string) $item['provider_video_id'] ),
                'status'            => $status,
                'title'             => ! empty( $item['title'] ) ? sanitize_text_field( (string) $item['title'] ) : __( 'Uploaded video', 'koopo' ),
                'poster_url'        => ! empty( $item['poster_url'] ) ? esc_url_raw( (string) $item['poster_url'] ) : '',
                'hls_url'           => ! empty( $item['hls_url'] ) ? esc_url_raw( (string) $item['hls_url'] ) : '',
                'embed_url'         => ! empty( $item['embed_url'] ) ? esc_url_raw( (string) $item['embed_url'] ) : '',
                'created_by'        => ! empty( $item['created_by'] ) ? absint( (int) $item['created_by'] ) : get_current_user_id(),
                'created_at'        => ! empty( $item['created_at'] ) ? sanitize_text_field( (string) $item['created_at'] ) : gmdate( 'c' ),
            );
        }

        return $clean;
    }

    private function upsert_video_item( $videos, $item ) {
        foreach ( $videos as $index => $video ) {
            if ( ! empty( $video['provider_video_id'] ) && $video['provider_video_id'] === $item['provider_video_id'] ) {
                $videos[ $index ] = $item;
                return $videos;
            }
        }

        $videos[] = $item;
        return $videos;
    }

    private function enqueue_form_assets() {
        wp_enqueue_style( 'koopo-geodir-bunny-video' );
        wp_enqueue_script( 'koopo-geodir-bunny-video' );
    }

    private function current_form_post_id() {
        foreach ( array( 'pid', 'post', 'post_id' ) as $key ) {
            if ( isset( $_REQUEST[ $key ] ) ) {
                return absint( (int) $_REQUEST[ $key ] );
            }
        }

        $post_id = get_the_ID();
        return $post_id && in_array( get_post_type( $post_id ), $this->supported_post_types(), true ) ? absint( $post_id ) : 0;
    }

    private function can_edit_listing( $post_id ) {
        if ( current_user_can( 'manage_options' ) ) {
            return true;
        }

        return class_exists( 'GeoDir_Post_Data' ) && GeoDir_Post_Data::can_edit( $post_id, get_current_user_id() );
    }

    private function bunny_provider() {
        if ( ! class_exists( 'Koopo_Video_REST' ) || ! class_exists( 'Koopo_Video_Provider_Bunny' ) ) {
            return new WP_Error( 'koopo_video_missing', __( 'Koopo Video must be active to upload Bunny Stream videos.', 'koopo' ), array( 'status' => 500 ) );
        }

        return Koopo_Video_REST::provider_for( 'bunny' );
    }

    private function validate_upload( $mime, $size ) {
        if ( class_exists( 'Koopo_Video_Settings' ) ) {
            return Koopo_Video_Settings::validate_upload_constraints( $mime, $size );
        }

        if ( 0 === strpos( $mime, 'video/' ) ) {
            return true;
        }

        return new WP_Error( 'koopo_gd_video_invalid_mime', __( 'Please choose a valid video file.', 'koopo' ), array( 'status' => 400 ) );
    }

    private function allowed_video_mimes() {
        if ( class_exists( 'Koopo_Video_Settings' ) ) {
            return Koopo_Video_Settings::allowed_video_mimes();
        }

        return array( 'video/mp4', 'video/webm', 'video/quicktime' );
    }

    private function max_upload_mb() {
        if ( class_exists( 'Koopo_Video_Settings' ) ) {
            return Koopo_Video_Settings::max_upload_mb();
        }

        return 1024;
    }

    private function supported_post_types() {
        return apply_filters( 'koopo_geodir_bunny_video_post_types', array( 'gd_place', 'gd_event' ) );
    }

    private function asset_version( $relative_path ) {
        $path = trailingslashit( KOOPO_PATH ) . ltrim( $relative_path, '/' );
        return is_file( $path ) ? (string) filemtime( $path ) : '1';
    }
}
