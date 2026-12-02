<?php
/** Run against local WordPress: wp eval-file wp-content/plugins/koopo/tests/favorites-module-storage.php */
global $wpdb;
require_once WP_PLUGIN_DIR . '/koopo/includes/favorites/class-koopo-favorites-service.php';
require_once ABSPATH . 'wp-admin/includes/user.php';

$assert = function ( $ok, $message ) {
    if ( ! $ok ) {
        throw new RuntimeException( $message );
    }
    echo "PASS $message\n";
};
$service = new Koopo_Favorites_Service();
$users = $posts = $activities = $attachments = array();
$enabled = Koopo_Favorites_Service::OPTION_ENABLED_POST_TYPES;
add_filter( 'pre_option_' . $enabled, static function () { return array( 'post', 'product', 'activity', 'gd_place', 'gd_event' ); } );
try {
    $assert( get_class( $service ) === 'Koopo_Favorites_Service', 'plugin loads' );
    $assert( $service->get_enabled_post_types() === array( 'post', 'product', 'activity' ), 'admin allowlist excludes GeoDirectory' );
    $user = $users[] = wp_insert_user( array( 'user_login' => 'fav_fixture_' . wp_generate_password( 10, false ), 'user_pass' => wp_generate_password() ) );
    $other = $users[] = wp_insert_user( array( 'user_login' => 'fav_fixture_' . wp_generate_password( 10, false ), 'user_pass' => wp_generate_password() ) );
    wp_set_current_user( $user );
    $post = $posts[] = wp_insert_post( array( 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Favorites test blog', 'post_author' => $user ) );
    $product = $posts[] = wp_insert_post( array( 'post_type' => 'product', 'post_status' => 'publish', 'post_title' => 'Favorites test product', 'post_author' => $user ) );
    $geo = $posts[] = wp_insert_post( array( 'post_type' => 'gd_place', 'post_status' => 'publish', 'post_title' => 'Favorites test place', 'post_author' => $user ) );
    $id = wp_generate_uuid4();
    $slug = strtolower( wp_generate_password( 10, false ) );
    $legacy = array( array( 'id' => $id, 'name' => 'Mixed list test', 'is_public' => true, 'slug' => $slug, 'items' => array( $product, $post, $geo ) ) );
    update_user_meta( $user, Koopo_Favorites_Service::USER_META_LISTS, $legacy );
    add_filter( 'pre_option_koopo_favorites_public_index', static function () use ( $slug, $user, $id ) {
        return array( $slug => array( 'user_id' => $user, 'list_id' => $id ) );
    } );
    $public = $service->get_public_list_by_slug( $slug );
    $assert( $public && $public['module'] === 'blog' && array_column( $public['items'], 'post_id' ) === array( $post ), 'old public URL lazily migrates its owner and still opens the blog partition' );
    $lists = $service->get_user_lists_for_response( $user );
    $blog = $service->get_list_by_id( $user, $id );
    $commerce = array_values( array_filter( $lists, static function ( $list ) { return $list['module'] === 'commerce' && ! $list['is_default']; } ) )[0];
    $assert( array_column( $commerce['items'], 'post_id' ) === array( $product ) && $blog['items'] === array( $post ), 'mixed legacy list splits into module-specific lists' );
    $assert( get_user_meta( $user, Koopo_Favorites_Service::USER_META_LISTS, true ) === $legacy, 'legacy metadata remains intact' );
    $assert( is_wp_error( $service->add_item_to_list( $user, $id, $product ) ), 'product cannot be added to a blog list' );
    $assert( is_wp_error( $service->bulk_update_items( $user, $id, array( $post ), 'move', $commerce['id'] ) ), 'cross-module moves fail' );
    $assert( is_wp_error( $service->add_item_to_list( $other, $id, $post ) ), 'another user cannot modify the list' );
    $assert( count( $service->get_user_lists_for_response( $user, false, 'commerce' ) ) === 2, 'reads scope results to the requested module' );
    $import = $service->import_public_list_as_new_list( $other, $commerce['slug'] );
    $assert( ! is_wp_error( $import ) && $import['list']['module'] === 'commerce' && $import['imported_ids'] === array( $product ), 'imports preserve list module' );
    $moved = $service->bulk_update_items( $user, $commerce['id'], array( $product ), 'move', '', 'New product list' );
    $assert( ! is_wp_error( $moved ) && $moved['target_list']['module'] === 'commerce' && 0 === $moved['source_list']['items_count'], 'moves within one module are atomic and preserve scope' );
    $activity = $activities[] = bp_activity_add( array( 'user_id' => $user, 'component' => 'activity', 'type' => 'activity_update', 'content' => 'Favorites activity fixture', 'privacy' => 'onlyme' ) );
    $assert( $activity && $service->is_post_favoritable( $activity, 'activity' ), 'BuddyBoss activity is a favoritable module' );
    $activity_list = $service->create_list( $user, 'Activity list test', 'activity' );
    $saved = $service->add_item_to_list( $user, $activity_list['id'], $activity );
    $assert( ! is_wp_error( $saved ) && $saved['items'][0]['post_id'] === $activity, 'activity bookmarks write to the activity list' );
    $shortcode = do_shortcode( '[koopo_favorite_button module="activity" post_id="' . $activity . '"]' );
    $assert( false !== strpos( $shortcode, 'data-module="activity"' ), 'activity bookmark shortcode carries module identity' );
    $shared = $service->update_list( $user, $activity_list['id'], array( 'is_public' => true ) );
    wp_set_current_user( $other );
    $public_activity = $service->get_public_list_by_slug( $shared['slug'] );
    $assert( $public_activity && $public_activity['items'] === array() && $public_activity['items_count'] === 0, 'shared activity lists exclude private activity and its count' );
    wp_set_current_user( $user );
    $original = $activities[] = bp_activity_add( array( 'user_id' => $user, 'component' => 'activity', 'type' => 'activity_update', 'content' => '<p>Original activity text</p>', 'privacy' => 'public' ) );
    $repost = $activities[] = bp_activity_add( array( 'user_id' => $user, 'component' => 'activity', 'type' => 'activity_share', 'content' => 'Repost caption', 'privacy' => 'public' ) );
    $cover = includes_url( 'images/w-logo-blue.png' );
    bp_activity_update_meta( $original, '_link_preview_data', array( 'image_url' => $cover, 'url' => 'https://example.com/', 'title' => 'Original link title' ) );
    bp_activity_update_meta( $repost, 'shared_activity_id', $original );
    $saved = $service->add_item_to_list( $user, $activity_list['id'], $repost );
    $preview = $saved['items'][1]['preview'];
    $assert( 'Repost caption' === $preview['caption'] && 'Original activity text' === $preview['excerpt'] && $cover === $preview['media'][0]['url'], 'saved repost shows the original content and thumbnail' );

    if ( bp_is_active( 'media' ) ) {
        $upload = wp_upload_bits( 'favorites-photo-' . wp_generate_uuid4() . '.png', null, file_get_contents( ABSPATH . WPINC . '/images/w-logo-blue.png' ) );
        $assert( empty( $upload['error'] ), 'native photo fixture uploaded' );
        $attachment = $attachments[] = wp_insert_attachment( array( 'post_mime_type' => 'image/png', 'post_title' => 'Favorites photo fixture', 'post_author' => $user ), $upload['file'] );
        $photo = new BP_Media();
        $photo->attachment_id = $attachment;
        $photo->user_id = $user;
        $photo->blog_id = get_current_blog_id();
        $photo->activity_id = $original;
        $photo->privacy = 'public';
        $photo->status = bb_media_get_published_status();
        $photo->title = 'Favorites photo fixture';
        $assert( $photo->save() && $photo->id, 'native photo attached to the original' );
        bp_activity_update_meta( $original, 'bp_media_ids', (string) $photo->id );
        $native = $service->get_public_list_by_slug( $shared['slug'] );
        $native_media = $native['items'][0]['preview']['media'][0];
        $assert( 'image' === $native_media['kind'] && ! empty( $native_media['url'] ) && $cover !== $native_media['url'], 'native photo preview takes priority over the link card' );
    }

    bp_activity_update_meta( $repost, 'shared_activity_id', $activity );
    $filtered = $service->get_public_list_by_slug( $shared['slug'] );
    $assert( 1 === count( $filtered['items'] ) && '' === $filtered['items'][0]['preview']['excerpt'] && array() === $filtered['items'][0]['preview']['media'], 'public share hides a private original even when viewed by its owner' );
    bp_activity_update_meta( $repost, 'shared_activity_id', $repost );
    $cyclic = $service->get_public_list_by_slug( $shared['slug'] );
    $assert( '' === $cyclic['items'][0]['preview']['excerpt'] && array() === $cyclic['items'][0]['preview']['media'], 'cyclic repost references fail closed' );
    $assert( ! isset( rest_get_server()->get_routes()['/koopo/v1/favorites/lists'] ), 'legacy Favorites REST route is unregistered' );
} finally {
    foreach ( $activities as $activity ) { if ( $activity ) { bp_activity_delete( array( 'id' => $activity ) ); } }
    foreach ( $attachments as $attachment ) { if ( $attachment ) { wp_delete_attachment( $attachment, true ); } }
    foreach ( $posts as $post ) { if ( $post ) { wp_delete_post( $post, true ); } }
    foreach ( $users as $user ) {
        if ( ! is_int( $user ) || ! $user ) { continue; }
        foreach ( array( 'blog_lists', 'blog_items', 'commerce_lists', 'commerce_items', 'activity_lists', 'activity_items', 'migration' ) as $table ) {
            $wpdb->delete( $wpdb->prefix . 'koopo_fav_' . $table, array( 'user_id' => $user ) );
        }
        wp_delete_user( $user );
    }
}
