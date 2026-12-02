<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/class-koopo-favorites-store.php';

class Koopo_Favorites_Service {
    private $store;

    public function __construct() {
        global $wpdb;
        $this->store = new Koopo_Favorites_Store( $wpdb );
    }

    private function with_user( $user_id, callable $operation ) {
        if ( $user_id < 1 ) {
            return new WP_Error( 'invalid_user', __( 'Invalid user.', 'koopo' ), array( 'status' => 400 ) );
        }
        return $this->store->with_user( $user_id, function () use ( $user_id ) {
            return $this->migrate_legacy_lists( $user_id );
        }, $operation );
    }

    public function get_modules() {
        return array(
            'blog'     => __( 'Blog', 'koopo' ),
            'commerce' => __( 'Products', 'koopo' ),
            'activity' => __( 'BuddyBoss Activity', 'koopo' ),
        );
    }

    public function module_for_post( $post_id ) {
        return array_search( get_post_type( $post_id ), Koopo_Favorites_Store::MODULES, true ) ?: '';
    }

    private function module_enabled( $module ) {
        return isset( Koopo_Favorites_Store::MODULES[ $module ] )
            && $this->is_post_type_enabled( Koopo_Favorites_Store::MODULES[ $module ] );
    }

    private function migrate_legacy_lists( $user_id ) {
        $output = array();
        foreach ( (array) get_user_meta( $user_id, self::USER_META_LISTS, true ) as $legacy ) {
            if ( ! is_array( $legacy ) ) {
                continue;
            }
            $list = $this->normalize_list_data( $legacy );
            $partitions = array();
            foreach ( $list['items'] as $id ) {
                $module = $this->module_for_post( $id );
                if ( 'blog' === $module || 'commerce' === $module ) {
                    $partitions[ $module ][] = $id;
                }
            }
            if ( ! $list['items'] ) {
                $partitions['blog'] = array();
            }
            // Blog keeps the old share URL when both modules occur in one legacy list.
            $first = true;
            foreach ( array( 'blog', 'commerce' ) as $module ) {
                if ( ! isset( $partitions[ $module ] ) ) {
                    continue;
                }
                $copy = $list;
                $copy['module'] = $module;
                $copy['items'] = $partitions[ $module ];
                if ( $this->is_default_list( $list['id'] ) ) {
                    $copy['id'] = $this->default_id( $module );
                } elseif ( ! $first ) {
                    $copy['id'] = wp_generate_uuid4();
                }
                if ( ! $first ) {
                    $copy['slug'] = $this->generate_share_slug();
                }
                $output[] = $copy;
                $first = false;
            }
        }
        return $output;
    }

    private function default_id( $module ) {
        return 'blog' === $module ? self::DEFAULT_LIST_ID : self::DEFAULT_LIST_ID . '-' . $module;
    }

    private function is_default_list( $list_id ) {
        return in_array( $list_id, array_map( array( $this, 'default_id' ), array_keys( Koopo_Favorites_Store::MODULES ) ), true );
    }

    private function get_activity( $id, $public = false ) {
        if ( ! class_exists( 'BP_Activity_Activity' ) || ! function_exists( 'bb_activity_user_can_view' ) ) {
            return null;
        }
        $activity = new BP_Activity_Activity( $id );
        if ( empty( $activity->id ) || ! empty( $activity->is_spam )
            || ( ! empty( $activity->status ) && 'published' !== $activity->status )
            || ! in_array( $activity->type, array( 'activity_update', 'activity_share' ), true )
            || ! bb_activity_user_can_view( $activity, get_current_user_id() ) ) {
            return null;
        }
        if ( $public && ( ! empty( $activity->hide_sitewide ) || 'public' !== $activity->privacy || 'groups' === $activity->component ) ) {
            return null;
        }
        return $activity;
    }

    const USER_META_LISTS           = 'koopo_favorites_lists';
    const OPTION_ENABLED_POST_TYPES = 'koopo_favorites_enabled_post_types';
    const OPTION_AUTO_DISPLAY       = 'koopo_favorites_auto_display';
    const OPTION_PUBLIC_INDEX       = 'koopo_favorites_public_index';
    const DEFAULT_LIST_ID           = 'koopo-default-favorites';

    public function get_default_enabled_post_types() {
        return array( 'post', 'product' );
    }

    public function get_enabled_post_types() {
        $saved = get_option( self::OPTION_ENABLED_POST_TYPES, $this->get_default_enabled_post_types() );

        if ( ! is_array( $saved ) ) {
            $saved = $this->get_default_enabled_post_types();
        }

        return array_values( array_intersect( Koopo_Favorites_Store::MODULES, array_map( 'sanitize_key', $saved ) ) );
    }

    public function is_post_type_enabled( $post_type ) {
        return in_array( sanitize_key( $post_type ), $this->get_enabled_post_types(), true );
    }

    public function is_auto_display_enabled() {
        $enabled = get_option( self::OPTION_AUTO_DISPLAY, 1 );
        return 1 === (int) $enabled;
    }

    public function is_post_favoritable( $post_id, $module = '' ) {
        if ( 'activity' === $module ) {
            return $this->module_enabled( $module ) && (bool) $this->get_activity( $post_id );
        }

        $post = get_post( $post_id );
        if ( ! $post instanceof WP_Post ) {
            return false;
        }

        if ( 'publish' !== $post->post_status ) {
            return false;
        }

        return $this->is_post_type_enabled( $post->post_type ) && ( ! $module || $this->module_for_post( $post_id ) === $module );
    }

    public function get_user_lists( $user_id, $module = '' ) {
        $user_id = absint( $user_id );
        if ( ! $user_id || ( $module && ! isset( Koopo_Favorites_Store::MODULES[ $module ] ) ) ) {
            return array();
        }

        return $this->store->for_read( $user_id, function () use ( $user_id ) {
            return $this->migrate_legacy_lists( $user_id );
        }, function () use ( $user_id, $module ) {
            $lists = array_map( array( $this, 'normalize_list_data' ), $this->store->read( $user_id, $module ) );
            $existing = array_column( $lists, 'id' );
            $modules = $module ? array( $module ) : array_reverse( array_keys( Koopo_Favorites_Store::MODULES ) );
            foreach ( $modules as $key ) {
                if ( ! in_array( $this->default_id( $key ), $existing, true ) && $this->module_enabled( $key ) ) {
                    array_unshift( $lists, $this->get_default_list_data( $key ) );
                }
            }
            return $lists;
        } );
    }

    public function get_user_lists_for_response( $user_id, $include_items = true, $module = '' ) {
        $lists = $this->get_user_lists( $user_id, $module );
        $output = array();

        foreach ( $lists as $list ) {
            if ( $this->module_enabled( $list['module'] ) && ( ! $module || $module === $list['module'] ) ) {
                $output[] = $this->format_list_for_response( $list, $user_id, $include_items );
            }
        }

        return $output;
    }

    public function create_list( $user_id, $name, $module = 'blog' ) {
        return $this->with_user( (int) $user_id, function () use ( $user_id, $name, $module ) {
            return $this->create_list_locked( $user_id, $name, $module );
        } );
    }

    private function create_list_locked( $user_id, $name, $module = 'blog' ) {
        $user_id = absint( $user_id );
        $name    = sanitize_text_field( (string) $name );

        if ( ! $user_id ) {
            return new WP_Error( 'invalid_user', __( 'Invalid user.', 'koopo' ), array( 'status' => 400 ) );
        }

        if ( ! $this->module_enabled( $module ) ) {
            return new WP_Error( 'module_disabled', __( 'Favorites are unavailable for this module.', 'koopo' ), array( 'status' => 400 ) );
        }

        if ( '' === $name ) {
            return new WP_Error( 'invalid_name', __( 'List name is required.', 'koopo' ), array( 'status' => 400 ) );
        }

        $lists = $this->get_user_lists( $user_id );

        if ( count( array_keys( array_column( $lists, 'module' ), $module, true ) ) >= 100 ) {
            return new WP_Error( 'too_many_lists', __( 'You have reached the maximum number of lists.', 'koopo' ), array( 'status' => 400 ) );
        }

        $list = $this->normalize_list_data(
            array(
                'id'         => wp_generate_uuid4(),
                'name'       => $name,
                'module'     => $module,
                'slug'       => $this->generate_share_slug(),
                'is_public'  => false,
                'items'      => array(),
                'created_at' => gmdate( 'c' ),
                'updated_at' => gmdate( 'c' ),
            )
        );

        array_unshift( $lists, $list );
        $this->save_user_lists( $user_id, $lists );

        return $this->format_list_for_response( $list, $user_id, true );
    }

    public function update_list( $user_id, $list_id, $data ) {
        return $this->with_user( (int) $user_id, function () use ( $user_id, $list_id, $data ) {
            return $this->update_list_locked( $user_id, $list_id, $data );
        } );
    }

    private function update_list_locked( $user_id, $list_id, $data ) {
        $user_id = absint( $user_id );
        $list_id = sanitize_text_field( (string) $list_id );

        if ( $this->is_default_list( $list_id ) && isset( $data['name'] ) ) {
            unset( $data['name'] );
        }

        $lists = $this->get_user_lists( $user_id );
        foreach ( $lists as $index => $list ) {
            if ( $list_id !== $list['id'] ) {
                continue;
            }

            if ( isset( $data['name'] ) ) {
                $name = sanitize_text_field( (string) $data['name'] );
                if ( '' !== $name ) {
                    $list['name'] = $name;
                }
            }

            if ( isset( $data['is_public'] ) ) {
                $list['is_public'] = (bool) $data['is_public'];
                if ( $list['is_public'] && empty( $list['slug'] ) ) {
                    $list['slug'] = $this->generate_share_slug();
                }
            }

            if ( $this->is_default_list( $list['id'] ) ) {
                $list['name'] = $this->get_default_list_name();
            }

            $list['updated_at'] = gmdate( 'c' );
            $lists[ $index ] = $this->normalize_list_data( $list );
            $this->save_user_lists( $user_id, $lists );

            return $this->format_list_for_response( $lists[ $index ], $user_id, true );
        }

        return new WP_Error( 'list_not_found', __( 'List not found.', 'koopo' ), array( 'status' => 404 ) );
    }

    public function delete_list( $user_id, $list_id ) {
        return $this->with_user( (int) $user_id, function () use ( $user_id, $list_id ) {
            return $this->delete_list_locked( $user_id, $list_id );
        } );
    }

    private function delete_list_locked( $user_id, $list_id ) {
        $user_id = absint( $user_id );
        $list_id = sanitize_text_field( (string) $list_id );

        if ( $this->is_default_list( $list_id ) ) {
            return new WP_Error( 'cannot_delete_default_list', __( 'The default Favorites list cannot be deleted.', 'koopo' ), array( 'status' => 400 ) );
        }

        $lists  = $this->get_user_lists( $user_id );
        $next   = array();
        $found  = false;

        foreach ( $lists as $list ) {
            if ( $list['id'] === $list_id ) {
                $found = true;
                continue;
            }
            $next[] = $list;
        }

        if ( ! $found ) {
            return new WP_Error( 'list_not_found', __( 'List not found.', 'koopo' ), array( 'status' => 404 ) );
        }

        $this->save_user_lists( $user_id, $next );

        return array( 'deleted' => true, 'list_id' => $list_id );
    }

    public function add_item_to_list( $user_id, $list_id, $post_id ) {
        return $this->with_user( (int) $user_id, function () use ( $user_id, $list_id, $post_id ) {
            return $this->add_item_to_list_locked( $user_id, $list_id, $post_id );
        } );
    }

    private function add_item_to_list_locked( $user_id, $list_id, $post_id ) {
        $user_id = absint( $user_id );
        $post_id = absint( $post_id );

        $lists = $this->get_user_lists( $user_id );
        foreach ( $lists as $index => $list ) {
            if ( $list['id'] !== $list_id ) {
                continue;
            }

            if ( ! $this->is_post_favoritable( $post_id, $list['module'] ) ) {
                return new WP_Error( 'post_not_favoritable', __( 'This item is unavailable in this list’s module.', 'koopo' ), array( 'status' => 400 ) );
            }

            if ( ! in_array( $post_id, $list['items'], true ) ) {
                $list['items'][] = $post_id;
                $list['items']   = array_values( array_unique( array_map( 'absint', $list['items'] ) ) );
                $list['updated_at'] = gmdate( 'c' );
                $lists[ $index ] = $this->normalize_list_data( $list );
                $this->save_user_lists( $user_id, $lists );
            }

            return $this->format_list_for_response( $lists[ $index ], $user_id, true );
        }

        return new WP_Error( 'list_not_found', __( 'List not found.', 'koopo' ), array( 'status' => 404 ) );
    }

    public function remove_item_from_list( $user_id, $list_id, $post_id ) {
        return $this->with_user( (int) $user_id, function () use ( $user_id, $list_id, $post_id ) {
            return $this->remove_item_from_list_locked( $user_id, $list_id, $post_id );
        } );
    }

    private function remove_item_from_list_locked( $user_id, $list_id, $post_id ) {
        $user_id = absint( $user_id );
        $post_id = absint( $post_id );

        $lists = $this->get_user_lists( $user_id );
        foreach ( $lists as $index => $list ) {
            if ( $list['id'] !== $list_id ) {
                continue;
            }

            $list['items'] = array_values(
                array_filter(
                    array_map( 'absint', (array) $list['items'] ),
                    function( $id ) use ( $post_id ) {
                        return $id !== $post_id;
                    }
                )
            );
            $list['updated_at'] = gmdate( 'c' );
            $lists[ $index ] = $this->normalize_list_data( $list );
            $this->save_user_lists( $user_id, $lists );

            return $this->format_list_for_response( $lists[ $index ], $user_id, true );
        }

        return new WP_Error( 'list_not_found', __( 'List not found.', 'koopo' ), array( 'status' => 404 ) );
    }

    public function transfer_item( $user_id, $source_list_id, $post_id, $mode = 'copy', $target_list_id = '', $target_list_name = '' ) {
        $user_id          = absint( $user_id );
        $post_id          = absint( $post_id );
        $source_list_id   = sanitize_text_field( (string) $source_list_id );
        $target_list_id   = sanitize_text_field( (string) $target_list_id );
        $target_list_name = sanitize_text_field( (string) $target_list_name );
        $mode             = 'move' === $mode ? 'move' : 'copy';

        if ( ! $user_id || ! $post_id || '' === $source_list_id ) {
            return new WP_Error( 'invalid_transfer_request', __( 'A source list and post are required.', 'koopo' ), array( 'status' => 400 ) );
        }

        $source_list = $this->get_list_by_id( $user_id, $source_list_id );
        if ( ! $source_list ) {
            return new WP_Error( 'source_list_not_found', __( 'Source list not found.', 'koopo' ), array( 'status' => 404 ) );
        }

        $result = $this->bulk_update_items( $user_id, $source_list_id, array( $post_id ), $mode, $target_list_id, $target_list_name );
        if ( ! is_wp_error( $result ) ) {
            $result['mode'] = $mode;
            $result['post_id'] = $post_id;
        }
        return $result;
    }

    public function bulk_update_items( $user_id, $source_list_id, $post_ids, $operation = 'remove', $target_list_id = '', $target_list_name = '' ) {
        return $this->with_user( (int) $user_id, function () use ( $user_id, $source_list_id, $post_ids, $operation, $target_list_id, $target_list_name ) {
            return $this->bulk_update_items_locked( $user_id, $source_list_id, $post_ids, $operation, $target_list_id, $target_list_name );
        } );
    }

    private function bulk_update_items_locked( $user_id, $source_list_id, $post_ids, $operation = 'remove', $target_list_id = '', $target_list_name = '' ) {
        $user_id        = absint( $user_id );
        $source_list_id = sanitize_text_field( (string) $source_list_id );
        $operation      = sanitize_key( (string) $operation );
        $target_list_id = sanitize_text_field( (string) $target_list_id );
        $target_list_name = sanitize_text_field( (string) $target_list_name );
        $post_ids       = $this->normalize_post_ids( $post_ids );

        if ( ! $user_id || '' === $source_list_id || empty( $post_ids ) ) {
            return new WP_Error( 'invalid_bulk_request', __( 'A source list and at least one item are required.', 'koopo' ), array( 'status' => 400 ) );
        }

        if ( ! in_array( $operation, array( 'remove', 'copy', 'move' ), true ) ) {
            return new WP_Error( 'invalid_bulk_operation', __( 'Invalid bulk operation.', 'koopo' ), array( 'status' => 400 ) );
        }

        $lists        = $this->get_user_lists( $user_id );
        $source_index = $this->find_list_index_by_id( $lists, $source_list_id );

        if ( null === $source_index ) {
            return new WP_Error( 'source_list_not_found', __( 'Source list not found.', 'koopo' ), array( 'status' => 404 ) );
        }

        $selected_ids = array_values( array_intersect( $lists[ $source_index ]['items'], $post_ids ) );

        if ( empty( $selected_ids ) ) {
            return new WP_Error( 'items_not_found', __( 'None of the selected items exist in the source list.', 'koopo' ), array( 'status' => 400 ) );
        }

        $target_index = null;
        if ( in_array( $operation, array( 'copy', 'move' ), true ) ) {
            $module = $lists[ $source_index ]['module'];
            foreach ( $selected_ids as $item_id ) {
                if ( ! $this->is_post_favoritable( $item_id, $module ) ) {
                    return new WP_Error( 'post_not_favoritable', __( 'A selected item is unavailable.', 'koopo' ), array( 'status' => 400 ) );
                }
            }
            $target_index = $this->resolve_target_list_index( $lists, $module, $target_list_id, $target_list_name );

            if ( is_wp_error( $target_index ) ) {
                return $target_index;
            }

            if ( null === $target_index ) {
                return new WP_Error( 'target_list_required', __( 'A target list is required.', 'koopo' ), array( 'status' => 400 ) );
            }

            $source_index = $this->find_list_index_by_id( $lists, $source_list_id );

            $lists[ $target_index ]['items'] = array_values(
                array_unique(
                    array_merge(
                        array_map( 'absint', (array) $lists[ $target_index ]['items'] ),
                        $selected_ids
                    )
                )
            );
            $lists[ $target_index ]['updated_at'] = gmdate( 'c' );
            $lists[ $target_index ]               = $this->normalize_list_data( $lists[ $target_index ] );
        }

        if ( in_array( $operation, array( 'remove', 'move' ), true ) && $source_index !== $target_index ) {
            $lists[ $source_index ]['items'] = array_values(
                array_filter(
                    array_map( 'absint', (array) $lists[ $source_index ]['items'] ),
                    function( $id ) use ( $selected_ids ) {
                        return ! in_array( $id, $selected_ids, true );
                    }
                )
            );
            $lists[ $source_index ]['updated_at'] = gmdate( 'c' );
            $lists[ $source_index ]               = $this->normalize_list_data( $lists[ $source_index ] );
        }

        $this->save_user_lists( $user_id, $lists );

        $response = array(
            'operation'   => $operation,
            'post_ids'    => $selected_ids,
            'source_list' => $this->format_list_for_response( $lists[ $source_index ], $user_id, true ),
        );

        if ( null !== $target_index ) {
            $response['target_list'] = $this->format_list_for_response( $lists[ $target_index ], $user_id, true );
        }

        return $response;
    }

    public function get_post_status_for_user( $user_id, $post_id, $module = '' ) {
        $user_id = absint( $user_id );
        $post_id = absint( $post_id );

        $module = $module ?: $this->module_for_post( $post_id );
        $list_ids = array();
        foreach ( $module ? $this->get_user_lists( $user_id, $module ) : array() as $list ) {
            if ( $module === $list['module'] && in_array( $post_id, $list['items'], true ) ) {
                $list_ids[] = $list['id'];
            }
        }

        return array(
            'post_id'      => $post_id,
            'is_favorited' => ! empty( $list_ids ),
            'list_ids'     => $list_ids,
        );
    }

    public function get_list_by_id( $user_id, $list_id ) {
        $user_id = absint( $user_id );
        $list_id = sanitize_text_field( (string) $list_id );

        foreach ( $this->get_user_lists( $user_id ) as $list ) {
            if ( $list_id === $list['id'] ) {
                return $list;
            }
        }

        return null;
    }

    public function build_share_url( $slug ) {
        $slug = sanitize_title( (string) $slug );
        return add_query_arg( 'koopo_favorites_share', $slug, home_url( '/' ) );
    }

    public function get_public_list_by_slug( $slug ) {
        $shared_data = $this->find_public_list_data_by_slug( $slug );

        if ( ! $shared_data ) {
            return null;
        }

        $formatted            = $this->format_list_for_response( $shared_data['list'], $shared_data['user']->ID, true, true );
        $owner_display_name   = function_exists( 'koopo_get_user_display_name' ) ? koopo_get_user_display_name( $shared_data['user']->ID, $shared_data['user']->display_name ) : $shared_data['user']->display_name;
        $formatted['owner']   = array(
            'id'           => (int) $shared_data['user']->ID,
            'display_name' => $owner_display_name,
            'avatar_url'   => esc_url_raw(
                get_avatar_url(
                    $shared_data['user']->ID,
                    array(
                        'size' => 96,
                    )
                )
            ),
        );

        return $formatted;
    }

    public function import_public_list_as_new_list( $user_id, $slug, $name = '' ) {
        $user_id     = absint( $user_id );
        $slug        = sanitize_title( (string) $slug );
        $custom_name = sanitize_text_field( (string) $name );

        if ( ! $user_id || '' === $slug ) {
            return new WP_Error( 'invalid_import_request', __( 'A valid user and shared list are required.', 'koopo' ), array( 'status' => 400 ) );
        }

        $shared_data = $this->find_public_list_data_by_slug( $slug );
        if ( ! $shared_data ) {
            return new WP_Error( 'shared_list_not_found', __( 'Shared list not found.', 'koopo' ), array( 'status' => 404 ) );
        }

        $import_name = '' !== $custom_name
            ? $custom_name
            : sprintf(
                /* translators: 1: list name, 2: owner name */
                __( '%1$s by %2$s', 'koopo' ),
                $shared_data['list']['name'],
                function_exists( 'koopo_get_user_display_name' ) ? koopo_get_user_display_name( $shared_data['user']->ID, $shared_data['user']->display_name ) : $shared_data['user']->display_name
            );

        return $this->with_user( $user_id, function () use ( $user_id, $import_name, $shared_data ) {
            return $this->import_list( $user_id, $import_name, $shared_data );
        } );
    }

    private function import_list( $user_id, $import_name, $shared_data ) {
        $created_list = $this->create_list( $user_id, $import_name, $shared_data['list']['module'] );

        if ( is_wp_error( $created_list ) ) {
            return $created_list;
        }

        $post_ids = $this->normalize_post_ids( wp_list_pluck( $this->build_items_payload( $shared_data['list']['items'], $shared_data['list']['module'], true ), 'post_id' ) );

        if ( ! empty( $post_ids ) ) {
            $lists        = $this->get_user_lists( $user_id );
            $created_index = $this->find_list_index_by_id( $lists, $created_list['id'] );

            if ( null !== $created_index ) {
                $lists[ $created_index ]['items']      = array_values( array_unique( array_merge( (array) $lists[ $created_index ]['items'], $post_ids ) ) );
                $lists[ $created_index ]['updated_at'] = gmdate( 'c' );
                $lists[ $created_index ]               = $this->normalize_list_data( $lists[ $created_index ] );
                $this->save_user_lists( $user_id, $lists );
            }
        }

        return array(
            'imported'     => true,
            'imported_ids' => $post_ids,
            'list'         => $this->format_list_for_response( $this->get_list_by_id( $user_id, $created_list['id'] ), $user_id, true ),
            'owner'        => array(
                'id'           => (int) $shared_data['user']->ID,
                'display_name' => function_exists( 'koopo_get_user_display_name' ) ? koopo_get_user_display_name( $shared_data['user']->ID, $shared_data['user']->display_name ) : $shared_data['user']->display_name,
                'avatar_url'   => esc_url_raw(
                    get_avatar_url(
                        $shared_data['user']->ID,
                        array(
                            'size' => 96,
                        )
                    )
                ),
            ),
        );
    }

    public function publish_list_as_post( $user_id, $list_id, $status = 'draft' ) {
        $user_id = absint( $user_id );
        $list    = $this->get_list_by_id( $user_id, $list_id );

        if ( ! $list ) {
            return new WP_Error( 'list_not_found', __( 'List not found.', 'koopo' ), array( 'status' => 404 ) );
        }

        if ( ! in_array( $status, array( 'draft', 'publish', 'pending' ), true ) ) {
            $status = 'draft';
        }

        $items_html = '';
        foreach ( $this->build_items_payload( $list['items'], $list['module'], true ) as $item ) {
            $items_html .= '<li><a href="' . esc_url( $item['url'] ) . '">' . esc_html( $item['title'] ) . '</a></li>';
        }

        $content = "<p>" . esc_html__( 'Favorite list shared from Koopo.', 'koopo' ) . "</p>";
        $content .= $items_html ? '<ul>' . $items_html . '</ul>' : '<p>' . esc_html__( 'No items in this list.', 'koopo' ) . '</p>';

        $post_id = wp_insert_post(
            array(
                'post_type'    => 'post',
                'post_title'   => wp_strip_all_tags( $list['name'] ),
                'post_content' => $content,
                'post_status'  => $status,
                'post_author'  => $user_id,
            ),
            true
        );

        if ( is_wp_error( $post_id ) ) {
            return $post_id;
        }

        return array(
            'post_id'  => (int) $post_id,
            'edit_url' => get_edit_post_link( $post_id, '' ),
            'url'      => get_permalink( $post_id ),
            'status'   => get_post_status( $post_id ),
        );
    }

    public function format_list_for_response( $list, $user_id, $include_items = true, $public = false ) {
        $list = $this->normalize_list_data( $list );

        $response = array(
            'id'         => $list['id'],
            'module'     => $list['module'],
            'name'       => $list['name'],
            'slug'       => $list['slug'],
            'is_public'  => (bool) $list['is_public'],
            'is_default' => $this->is_default_list( $list['id'] ),
            'items_count'=> count( $list['items'] ),
            'created_at' => $list['created_at'],
            'updated_at' => $list['updated_at'],
            'share_url'  => $list['is_public'] ? $this->build_share_url( $list['slug'] ) : '',
            'owner_id'   => (int) $user_id,
        );

        if ( $include_items ) {
            $response['items'] = $this->build_items_payload( $list['items'], $list['module'], $public );
            if ( $public ) {
                $response['items_count'] = count( $response['items'] );
            }
        }

        return $response;
    }

    private function save_user_lists( $user_id, $lists ) {
        $persisted = array_column( $this->store->read( $user_id ), 'id' );
        $lists = array_filter( $lists, function ( $list ) use ( $persisted ) {
            return ! $this->is_default_list( $list['id'] ) || $list['items'] || $list['is_public']
                || in_array( $list['id'], $persisted, true );
        } );
        $this->store->save( $user_id, $lists );
    }

    private function normalize_list_data( $list ) {
        $list = is_array( $list ) ? $list : array();

        $items = isset( $list['items'] ) && is_array( $list['items'] ) ? $list['items'] : array();
        $items = array_values( array_unique( array_filter( array_map( 'absint', $items ) ) ) );

        $id   = ! empty( $list['id'] ) ? sanitize_text_field( (string) $list['id'] ) : wp_generate_uuid4();
        $name = ! empty( $list['name'] ) ? sanitize_text_field( (string) $list['name'] ) : $this->get_default_list_name();

        if ( $this->is_default_list( $id ) ) {
            $name = $this->get_default_list_name();
        }

        return array(
            'id'         => $id,
            'module'     => $list['module'] ?? 'blog',
            'name'       => $name,
            'slug'       => ! empty( $list['slug'] ) ? sanitize_title( (string) $list['slug'] ) : $this->generate_share_slug(),
            'is_public'  => ! empty( $list['is_public'] ),
            'items'      => $items,
            'created_at' => ! empty( $list['created_at'] ) ? sanitize_text_field( (string) $list['created_at'] ) : gmdate( 'c' ),
            'updated_at' => ! empty( $list['updated_at'] ) ? sanitize_text_field( (string) $list['updated_at'] ) : gmdate( 'c' ),
        );
    }

    private function get_default_list_name() {
        return __( 'Favorites', 'koopo' );
    }

    private function get_default_list_data( $module ) {
        return $this->normalize_list_data(
            array(
                'id'         => $this->default_id( $module ),
                'module'     => $module,
                'name'       => $this->get_default_list_name(),
                'slug'       => $this->generate_share_slug(),
                'is_public'  => false,
                'items'      => array(),
                'created_at' => gmdate( 'c' ),
                'updated_at' => gmdate( 'c' ),
            )
        );
    }

    private function generate_share_slug() {
        return sanitize_title( wp_generate_password( 24, false, false ) );
    }

    private function normalize_post_ids( $post_ids ) {
        if ( ! is_array( $post_ids ) ) {
            $post_ids = array( $post_ids );
        }

        return array_values( array_unique( array_filter( array_map( 'absint', $post_ids ) ) ) );
    }

    private function find_list_index_by_id( $lists, $list_id ) {
        foreach ( (array) $lists as $index => $list ) {
            if ( isset( $list['id'] ) && $list_id === $list['id'] ) {
                return (int) $index;
            }
        }

        return null;
    }

    private function find_list_index_by_name( $lists, $name, $module ) {
        $needle = function_exists( 'mb_strtolower' ) ? mb_strtolower( sanitize_text_field( (string) $name ) ) : strtolower( sanitize_text_field( (string) $name ) );

        foreach ( (array) $lists as $index => $list ) {
            $haystack = function_exists( 'mb_strtolower' ) ? mb_strtolower( $list['name'] ) : strtolower( $list['name'] );

            if ( $module === $list['module'] && $needle === $haystack ) {
                return (int) $index;
            }
        }

        return null;
    }

    private function resolve_target_list_index( &$lists, $module, $target_list_id = '', $target_list_name = '' ) {
        $target_list_id   = sanitize_text_field( (string) $target_list_id );
        $target_list_name = sanitize_text_field( (string) $target_list_name );

        if ( '' !== $target_list_id ) {
            $index = $this->find_list_index_by_id( $lists, $target_list_id );

            if ( null === $index || $module !== $lists[ $index ]['module'] ) {
                return new WP_Error( 'target_list_not_found', __( 'Target list not found.', 'koopo' ), array( 'status' => 404 ) );
            }

            return $index;
        }

        if ( '' === $target_list_name ) {
            return null;
        }

        $existing_index = $this->find_list_index_by_name( $lists, $target_list_name, $module );

        if ( null !== $existing_index ) {
            return $existing_index;
        }

        if ( count( array_keys( array_column( $lists, 'module' ), $module, true ) ) >= 100 ) {
            return new WP_Error( 'too_many_lists', __( 'You have reached the maximum number of lists.', 'koopo' ), array( 'status' => 400 ) );
        }

        array_unshift(
            $lists,
            $this->normalize_list_data(
                array(
                    'id'         => wp_generate_uuid4(),
                    'name'       => $target_list_name,
                    'module'     => $module,
                    'slug'       => $this->generate_share_slug(),
                    'is_public'  => false,
                    'items'      => array(),
                    'created_at' => gmdate( 'c' ),
                    'updated_at' => gmdate( 'c' ),
                )
            )
        );

        return 0;
    }

    private function find_public_list_data_by_slug( $slug ) {
        $slug = sanitize_title( (string) $slug );
        if ( '' === $slug ) {
            return null;
        }

        $user_id = $this->store->public_owner( $slug );
        if ( ! $user_id ) {
            // The legacy index lets old URLs trigger the owner's migration before their first visit.
            $legacy_index = get_option( self::OPTION_PUBLIC_INDEX, array() );
            $user_id = (int) ( $legacy_index[ $slug ]['user_id'] ?? 0 );
        }

        $user = $user_id ? get_userdata( $user_id ) : null;
        if ( ! $user instanceof WP_User ) {
            return null;
        }
        foreach ( $this->get_user_lists( $user_id ) as $list ) {
            if ( $slug === $list['slug'] && $list['is_public'] && $this->module_enabled( $list['module'] ) ) {
                return array( 'user' => $user, 'list' => $list );
            }
        }
        return null;
    }

    private function get_post_type_label( $post_type ) {
        $post_type_object = get_post_type_object( $post_type );
        if ( $post_type_object && ! empty( $post_type_object->labels->singular_name ) ) {
            return $post_type_object->labels->singular_name;
        }

        return ucwords( str_replace( array( '-', '_' ), ' ', (string) $post_type ) );
    }

    private function activity_source( $activity, $public ) {
        $seen = array();
        for ( $depth = 0; $activity && $depth < 8; $depth++ ) {
            $id = (int) $activity->id;
            if ( isset( $seen[ $id ] ) ) {
                return null;
            }
            $seen[ $id ] = true;
            $source_id = absint( bp_activity_get_meta( $id, 'shared_activity_id', true ) );
            if ( ! $source_id ) {
                $legacy = bp_activity_get_meta( $id, '_koopo_share_reference', true );
                if ( is_array( $legacy ) && 'activity' === ( $legacy['type'] ?? '' ) ) {
                    $source_id = absint( $legacy['id'] ?? 0 );
                }
            }
            if ( ! $source_id ) {
                return 'activity_share' === $activity->type ? null : $activity;
            }
            $activity = $this->get_activity( $source_id, $public );
        }

        return null;
    }

    private function activity_excerpt( $content, $words ) {
        return wp_trim_words( html_entity_decode( wp_strip_all_tags( strip_shortcodes( is_string( $content ) ? $content : '' ), true ), ENT_QUOTES, 'UTF-8' ), $words );
    }

    private function build_activity_preview( $activity, $public ) {
        $source = $this->activity_source( $activity, $public );
        $is_shared = ! $source || (int) $source->id !== (int) $activity->id;
        $caption = $is_shared ? $this->activity_excerpt( $activity->content, 35 ) : '';
        $author = $source ? bp_core_get_user_displayname( $source->user_id ) : '';
        $link = $source ? bp_activity_get_meta( $source->id, '_link_preview_data', true ) : array();
        $link = is_array( $link ) ? array_filter( $link, 'is_scalar' ) : array();
        $excerpt = $source ? $this->activity_excerpt( $source->content, 55 ) : '';
        $media = $source ? $this->activity_preview_media( $source, $link, $public ) : array();
        $title = $this->activity_excerpt( $link['title'] ?? '', 18 );
        if ( ! $title ) {
            $title = $author ?: ( $is_shared ? __( 'Original post unavailable', 'koopo' ) : __( 'Activity Post', 'koopo' ) );
        }

        return array(
            'post_id'         => (int) $activity->id,
            'post_type'       => 'activity',
            'post_type_label' => __( 'Activity', 'koopo' ),
            'title'           => $title,
            'url'             => esc_url_raw( bp_activity_get_permalink( $activity->id, $activity ) ),
            'date_gmt'        => $activity->date_recorded,
            'thumbnail'       => $media[0]['url'] ?? '',
            'preview'         => array(
                'caption'     => $caption,
                'excerpt'     => $excerpt ?: $this->activity_excerpt( $link['description'] ?? '', 45 ),
                'shared_by'   => $is_shared ? bp_core_get_user_displayname( $activity->user_id ) : '',
                'author'      => $author,
                'link_domain' => wp_parse_url( (string) ( $link['url'] ?? '' ), PHP_URL_HOST ) ?: '',
                'media'       => $media,
            ),
        );
    }

    private function activity_preview_media( $activity, $link, $public ) {
        $id = (int) $activity->id;
        $previews = array();
        foreach ( array( 'image' => 'bp_media_ids', 'video' => 'bp_video_ids' ) as $kind => $key ) {
            $ids = bp_activity_get_meta( $id, $key, true );
            if ( ! $ids && 'image' === $kind ) {
                $ids = bp_activity_get_meta( $id, 'bp_media_id', true );
            }
            foreach ( array_slice( wp_parse_id_list( $ids ), 0, 6 ) as $media_id ) {
                if ( 'image' === $kind && function_exists( 'bp_media_get_preview_image_url' ) ) {
                    $item = new BP_Media( $media_id );
                } elseif ( 'video' === $kind && function_exists( 'bb_video_get_thumb_url' ) ) {
                    $item = new BP_Video( $media_id );
                } else {
                    break;
                }

                if ( empty( $item->id ) || empty( $item->attachment_id ) || ! in_array( $item->status, array( '', 'published' ), true ) ) {
                    continue;
                }
                $parent_key = 'image' === $kind ? 'bp_media_parent_activity_id' : 'bp_video_parent_activity_id';
                $parent_id = (int) get_post_meta( $item->attachment_id, $parent_key, true );
                if ( $id !== (int) $item->activity_id && $id !== $parent_id ) {
                    continue;
                }
                if ( $public && ( 'public' !== $item->privacy || ! empty( $item->group_id ) ) ) {
                    continue;
                }

                if ( 'image' === $kind ) {
                    $url = bp_media_get_preview_image_url( $media_id, $item->attachment_id );
                } else {
                    $thumbnail_id = bb_get_video_thumb_id( $item->attachment_id );
                    $url = $thumbnail_id ? bb_video_get_thumb_url( $media_id, $thumbnail_id ) : '';
                }
                $url = esc_url_raw( $url, array( 'http', 'https' ) );
                if ( $url || 'video' === $kind ) {
                    $previews[] = array( 'url' => $url, 'kind' => $kind );
                }
                if ( count( $previews ) >= 3 ) {
                    return $previews;
                }
            }
        }

        if ( $previews ) {
            return $previews;
        }

        $cover = '';
        if ( function_exists( 'bb_pro_activity_post_feature_image_instance' ) ) {
            $feature = bb_pro_activity_post_feature_image_instance();
            if ( $feature && method_exists( $feature, 'bb_get_feature_image_data' ) ) {
                $data = $feature->bb_get_feature_image_data( $id );
                $cover = $data['url'] ?? '';
            }
        }
        if ( ! $cover && ! empty( $link['attachment_id'] ) ) {
            $cover = wp_get_attachment_image_url( absint( $link['attachment_id'] ), 'medium_large' );
        }
        $cover = $cover ?: ( $link['image_url'] ?? '' );
        if ( ! $cover ) {
            $gif = bp_activity_get_meta( $id, '_gif_data', true );
            $still = is_array( $gif ) ? ( $gif['still'] ?? '' ) : '';
            $cover = is_numeric( $still ) ? wp_get_attachment_url( (int) $still ) : $still;
        }
        if ( ! $cover ) {
            $html = new WP_HTML_Tag_Processor( $activity->content );
            if ( $html->next_tag( 'IMG' ) ) {
                $cover = $html->get_attribute( 'src' );
            }
        }

        $cover = esc_url_raw( is_string( $cover ) ? $cover : '', array( 'http', 'https' ) );
        return $cover ? array( array( 'url' => $cover, 'kind' => 'image' ) ) : array();
    }

    private function build_items_payload( $post_ids, $module, $public = false ) {
        $items = array();
        foreach ( (array) $post_ids as $post_id ) {
            $post_id = absint( $post_id );
            if ( 'activity' === $module ) {
                $activity = $this->module_enabled( $module ) ? $this->get_activity( $post_id, $public ) : null;
                if ( $activity ) {
                    $items[] = $this->build_activity_preview( $activity, $public );
                }
                continue;
            }
            if ( ! $this->is_post_favoritable( $post_id, $module ) ) {
                continue;
            }

            $post = get_post( $post_id );
            if ( ! $post instanceof WP_Post ) {
                continue;
            }

            $thumb = get_the_post_thumbnail_url( $post_id, 'medium' );

            $items[] = array(
                'post_id'    => $post_id,
                'title'      => get_the_title( $post_id ),
                'post_type'  => $post->post_type,
                'post_type_label' => $this->get_post_type_label( $post->post_type ),
                'url'        => get_permalink( $post_id ),
                'date_gmt'   => get_post_field( 'post_date_gmt', $post_id ),
                'thumbnail'  => $thumb ? esc_url_raw( $thumb ) : '',
            );
        }

        return $items;
    }
}
