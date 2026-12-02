<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/** Same-origin WordPress UI adapter for the SQL-backed Favorites service. */
class Koopo_Favorites_Ajax {
    private $service;

    public function __construct( Koopo_Favorites_Service $service ) {
        $this->service = $service;
    }

    public function hooks() {
        add_action( 'wp_ajax_koopo_favorites', array( $this, 'dispatch' ) );
        add_action( 'wp_ajax_nopriv_koopo_favorites', array( $this, 'dispatch' ) );
    }

    public function dispatch() {
        $path = isset( $_POST['path'] ) && is_string( $_POST['path'] ) ? wp_unslash( $_POST['path'] ) : '';
        $method = isset( $_POST['method'] ) && is_string( $_POST['method'] ) ? wp_unslash( $_POST['method'] ) : '';
        $request = isset( $_POST['payload'] ) && is_string( $_POST['payload'] ) ? json_decode( wp_unslash( $_POST['payload'] ), true ) : array();
        if ( ! is_array( $request ) ) {
            wp_send_json_error( array( 'message' => __( 'Invalid Favorites request.', 'koopo' ) ), 400 );
        }

        foreach ( $request as $key => $value ) {
            $valid = is_scalar( $value ) || null === $value;
            if ( 'post_ids' === $key ) {
                $valid = is_array( $value ) && count( $value ) <= 1000
                    && count( array_filter( $value, 'is_scalar' ) ) === count( $value );
            }
            if ( ! $valid ) {
                wp_send_json_error( array( 'message' => __( 'Invalid Favorites request.', 'koopo' ) ), 400 );
            }
        }

        $routes = array(
            '/lists' => array( 'GET' => 'get_lists', 'POST' => 'create_list' ),
            '/lists/(?P<list_id>[a-zA-Z0-9-]+)' => array( 'GET' => 'get_list', 'POST' => 'update_list', 'DELETE' => 'delete_list' ),
            '/lists/(?P<list_id>[a-zA-Z0-9-]+)/items' => array( 'POST' => 'add_item' ),
            '/lists/(?P<list_id>[a-zA-Z0-9-]+)/items/(?P<post_id>[0-9]+)' => array( 'DELETE' => 'remove_item' ),
            '/lists/(?P<list_id>[a-zA-Z0-9-]+)/share' => array( 'POST' => 'share_list' ),
            '/lists/(?P<list_id>[a-zA-Z0-9-]+)/publish' => array( 'POST' => 'publish_list' ),
            '/items/transfer' => array( 'POST' => 'transfer_item' ),
            '/items/bulk' => array( 'POST' => 'bulk_update_items' ),
            '/post/(?P<post_id>[0-9]+)/status' => array( 'GET' => 'get_post_status' ),
            '/shared/(?P<slug>[a-zA-Z0-9-]+)' => array( 'GET' => 'get_shared_list' ),
            '/shared/(?P<slug>[a-zA-Z0-9-]+)/import' => array( 'POST' => 'import_shared_list' ),
        );

        foreach ( $routes as $pattern => $methods ) {
            if ( ! isset( $methods[ $method ] ) || ! preg_match( '~^' . $pattern . '$~D', $path, $matches ) ) {
                continue;
            }
            $handler = $methods[ $method ];
            if ( 'get_shared_list' !== $handler ) {
                if ( ! is_user_logged_in() ) {
                    wp_send_json_error( array( 'message' => __( 'Please log in to manage favorites.', 'koopo' ) ), 401 );
                }
                if ( class_exists( 'Koopo_Accounts_Plugin' )
                    && method_exists( 'Koopo_Accounts_Plugin', 'get_membership_viewer' )
                    && ! current_user_can( 'manage_options' ) ) {
                    $viewer = Koopo_Accounts_Plugin::instance()->get_membership_viewer();
                    if ( Koopo_Accounts_Age_Policy::STATUS_ADULT !== $viewer['age_status'] ) {
                        wp_send_json_error( array( 'message' => __( 'Your account cannot access Favorites until it meets Koopo’s age requirement.', 'koopo' ) ), 403 );
                    }
                }
                if ( ! check_ajax_referer( 'koopo_favorites', 'nonce', false ) ) {
                    wp_send_json_error( array( 'message' => __( 'Refresh this page and try again.', 'koopo' ) ), 403 );
                }
            }
            try {
                $result = $this->$handler( $matches + $request );
            } catch ( RuntimeException $error ) {
                wp_send_json_error( array( 'message' => __( 'Favorites are temporarily unavailable.', 'koopo' ) ), 503 );
            }
            if ( is_wp_error( $result ) ) {
                wp_send_json_error( array( 'message' => $result->get_error_message() ), $result->get_error_data()['status'] ?? 400 );
            }
            wp_send_json_success( $result );
        }

        wp_send_json_error( array( 'message' => __( 'Favorites action not found.', 'koopo' ) ), 404 );
    }

    private function get_lists( array $request ) {
        $user_id = get_current_user_id();
        return $this->service->get_user_lists_for_response( $user_id, false, sanitize_key( $request['module'] ?? '' ) );
    }

    private function create_list( array $request ) {
        $user_id = get_current_user_id();
        $name    = ( $request['name'] ?? null );

        return $this->service->create_list( $user_id, $name, sanitize_key( $request['module'] ?? '' ) );
    }

    private function get_list( array $request ) {
        $user_id = get_current_user_id();
        $list_id = sanitize_text_field( (string) $request['list_id'] );
        $list    = $this->service->get_list_by_id( $user_id, $list_id );

        if ( ! $list ) {
            return new WP_Error( 'list_not_found', __( 'List not found.', 'koopo' ), array( 'status' => 404 ) );
        }

        return $this->service->format_list_for_response( $list, $user_id, true );
    }

    private function update_list( array $request ) {
        $user_id = get_current_user_id();
        $list_id = sanitize_text_field( (string) $request['list_id'] );

        return $this->service->update_list(
            $user_id,
            $list_id,
            array(
                'name'      => ( $request['name'] ?? null ),
                'is_public' => ( $request['is_public'] ?? null ),
            )
        );
    }

    private function delete_list( array $request ) {
        $user_id = get_current_user_id();
        $list_id = sanitize_text_field( (string) $request['list_id'] );

        return $this->service->delete_list( $user_id, $list_id );
    }

    private function add_item( array $request ) {
        $user_id = get_current_user_id();
        $list_id = sanitize_text_field( (string) $request['list_id'] );
        $post_id = absint( ( $request['post_id'] ?? null ) );

        return $this->service->add_item_to_list( $user_id, $list_id, $post_id );
    }

    private function remove_item( array $request ) {
        $user_id = get_current_user_id();
        $list_id = sanitize_text_field( (string) $request['list_id'] );
        $post_id = absint( $request['post_id'] );

        return $this->service->remove_item_from_list( $user_id, $list_id, $post_id );
    }

    private function share_list( array $request ) {
        $user_id   = get_current_user_id();
        $list_id   = sanitize_text_field( (string) $request['list_id'] );
        $is_public = array_key_exists( 'is_public', $request ) ? (bool) ( $request['is_public'] ?? null ) : true;

        return $this->service->update_list(
            $user_id,
            $list_id,
            array(
                'is_public' => $is_public,
            )
        );
    }

    private function publish_list( array $request ) {
        $user_id = get_current_user_id();
        $list_id = sanitize_text_field( (string) $request['list_id'] );
        $status  = sanitize_key( (string) ( $request['status'] ?? null ) );

        if ( ! current_user_can( 'edit_posts' ) || ( 'publish' === $status && ! current_user_can( 'publish_posts' ) ) ) {
            return new WP_Error( 'favorites_forbidden', __( 'You cannot publish lists as posts.', 'koopo' ), array( 'status' => 403 ) );
        }

        return $this->service->publish_list_as_post( $user_id, $list_id, $status ? $status : 'draft' );
    }

    private function transfer_item( array $request ) {
        $user_id          = get_current_user_id();
        $source_list_id   = sanitize_text_field( (string) ( $request['source_list_id'] ?? null ) );
        $target_list_id   = sanitize_text_field( (string) ( $request['target_list_id'] ?? null ) );
        $target_list_name = sanitize_text_field( (string) ( $request['target_list_name'] ?? null ) );
        $post_id          = absint( ( $request['post_id'] ?? null ) );
        $mode             = sanitize_key( (string) ( $request['mode'] ?? null ) );

        return $this->service->transfer_item( $user_id, $source_list_id, $post_id, $mode, $target_list_id, $target_list_name );
    }

    private function bulk_update_items( array $request ) {
        $user_id          = get_current_user_id();
        $source_list_id   = sanitize_text_field( (string) ( $request['source_list_id'] ?? null ) );
        $target_list_id   = sanitize_text_field( (string) ( $request['target_list_id'] ?? null ) );
        $target_list_name = sanitize_text_field( (string) ( $request['target_list_name'] ?? null ) );
        $post_ids         = ( $request['post_ids'] ?? null );
        $operation        = sanitize_key( (string) ( $request['operation'] ?? null ) );

        return $this->service->bulk_update_items( $user_id, $source_list_id, $post_ids, $operation, $target_list_id, $target_list_name );
    }

    private function get_post_status( array $request ) {
        $user_id = get_current_user_id();
        $post_id = absint( $request['post_id'] );

        return $this->service->get_post_status_for_user( $user_id, $post_id, sanitize_key( $request['module'] ?? '' ) );
    }

    private function get_shared_list( array $request ) {
        $slug = sanitize_text_field( (string) $request['slug'] );
        $list = $this->service->get_public_list_by_slug( $slug );

        if ( ! $list ) {
            return new WP_Error( 'list_not_found', __( 'Shared list not found.', 'koopo' ), array( 'status' => 404 ) );
        }

        return $list;
    }

    private function import_shared_list( array $request ) {
        $user_id = get_current_user_id();
        $slug    = sanitize_text_field( (string) $request['slug'] );
        $name    = sanitize_text_field( (string) ( $request['name'] ?? null ) );

        return $this->service->import_public_list_as_new_list( $user_id, $slug, $name );
    }
}
