<?php
/** Authenticated native listing-session attachment. Never accepts media URLs or GUIDs. */
if ( ! defined( 'ABSPATH' ) ) { exit; }
final class Koopo_Geodir_Video_REST {
    private static $locks = array();
    public static function release() {
        global $wpdb;
        foreach ( array_keys( self::$locks ) as $lock ) { $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) ); }
        self::$locks = array();
    }
    private static function prepare( $entries, $type, $post_id ) {
        global $wpdb;
        $bridge = Koopo_Geodir_Bunny_Video::instance();
        $valid = $bridge->validate_native_sessions( $entries, $type, $post_id );
        if ( is_wp_error( $valid ) ) { return $valid; }
        $ids = array_unique( array_map( 'absint', array_column( $entries, 'video_id' ) ) );
        sort( $ids, SORT_NUMERIC );
        foreach ( $ids as $id ) {
            $lock = 'koopo_native_video_' . $id;
            if ( isset( self::$locks[ $lock ] ) ) { continue; }
            if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s,0)', $lock ) ) ) {
                self::release();
                return new WP_Error( 'video_binding_busy', 'This video is being saved. Try again shortly.', array( 'status' => 409 ) );
            }
            self::$locks[ $lock ] = true;
        }
        // Another request may have bound the session between the first read and lock acquisition.
        $valid = $bridge->validate_native_sessions( $entries, $type, $post_id );
        if ( is_wp_error( $valid ) ) { self::release(); }
        return $valid;
    }
    public static function register() {
        add_action( 'shutdown', array( __CLASS__, 'release' ) );
        foreach ( array( 'gd_place', 'gd_event' ) as $type ) {
            register_rest_field( $type, 'uploaded_videos', array(
                'update_callback' => static function ( $value, $post ) {
                    try { return Koopo_Geodir_Bunny_Video::instance()->bind_native_sessions( $value, $post->ID ); }
                    finally { self::release(); }
                },
                'schema' => array( 'type' => 'array', 'maxItems' => 10, 'context' => array( 'edit' ),
                    'items' => array( 'type' => 'object', 'required' => array( 'video_id', 'session_token' ),
                        'additionalProperties' => false, 'properties' => array(
                            'video_id' => array( 'type' => 'integer', 'minimum' => 1 ),
                            'session_token' => array( 'type' => 'string', 'minLength' => 32, 'maxLength' => 128 ),
                        ) ) ),
            ) );
            $validate = static function ( $prepared, $request ) use ( $type ) {
                if ( is_wp_error( $prepared ) || ! $request->has_param( 'uploaded_videos' ) ) { return $prepared; }
                $result = self::prepare(
                    $request->get_param( 'uploaded_videos' ), $type, (int) ( $prepared->ID ?? $request['id'] ?? 0 )
                );
                return is_wp_error( $result ) ? $result : $prepared;
            };
            add_filter( 'rest_pre_insert_' . $type, $validate, 20, 2 );
            add_filter( 'geodir_rest_pre_insert_' . $type, $validate, 20, 2 );
        }
        register_rest_route( 'koopo/v1', '/geodir/bunny-videos/listing', array(
            'methods' => 'GET',
            'permission_callback' => array( Koopo_Geodir_Bunny_Video::instance(), 'can_upload_from_request' ),
            'callback' => static function ( $request ) {
                $id = absint( $request['post_id'] );
                if ( ! $id ) { return new WP_Error( 'listing_required', 'Choose a listing.', array( 'status' => 400 ) ); }
                $items = array();
                foreach ( (array) get_post_meta( $id, Koopo_Geodir_Bunny_Video::META_KEY, true ) as $item ) {
                    if ( ! is_array( $item ) || empty( $item['provider_video_id'] ) ) { continue; }
                    $video_id = absint( $item['video_id'] ?? 0 );
                    $status = (string) ( $item['status'] ?? 'processing' );
                    if ( $video_id && (int) get_post_meta( $video_id, '_koopo_video_source_post_id', true ) === $id ) {
                        $status = (string) get_post_meta( $video_id, Koopo_Video::META_STATUS, true );
                    }
                    $items[] = array( 'video_id' => $video_id, 'provider_video_id' => (string) $item['provider_video_id'],
                        'title' => sanitize_text_field( $item['title'] ?? '' ), 'status' => $status );
                }
                $response = new WP_REST_Response( $items );
                $response->header( 'Cache-Control', 'private, no-store' );
                return $response;
            },
        ) );
    }
}
