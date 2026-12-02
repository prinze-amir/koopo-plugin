<?php
defined( 'ABSPATH' ) || exit;
$title = 'Ordering, reservations and menus';
$saved = ! $error && isset( $_GET['saved'] );
$sections = ['ordering' => 'Ordering', 'reservations' => 'Reservations', 'menu' => 'Menu'];
?>
<?php if ( ! $fragment ) : ?>
<!doctype html>
<html <?php language_attributes(); ?>>
<head>
    <meta charset="<?php bloginfo( 'charset' ); ?>">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?php echo esc_html( $title ); ?></title>
    <link rel="stylesheet" href="<?php echo esc_url( self::asset_url( 'assets/css/koopo-place-editor.css' ) ); ?>">
    <script src="<?php echo esc_url( self::asset_url( 'assets/js/koopo-place-editor.js' ) ); ?>" defer></script>
</head>
<body class="koopo-editor-page">
<?php endif; ?>

<div class="koopo-editor" data-koopo-editor <?php echo $saved ? 'data-saved' : ''; ?>>
    <header class="koopo-editor-header">
        <div>
            <p class="koopo-editor-place"><?php echo esc_html( get_the_title( $id ) ); ?></p>
            <h2 id="koopo-place-editor-title"><?php echo esc_html( $title ); ?></h2>
        </div>
        <?php if ( $fragment ) : ?>
            <button type="button" class="koopo-editor-close" data-koopo-close aria-label="Close editor">×</button>
        <?php endif; ?>
    </header>
    <form method="post" enctype="multipart/form-data" action="<?php echo esc_url( $action_url ); ?>">
        <?php wp_nonce_field( self::ACTION . $id ); ?>
        <input type="hidden" name="revision" value="<?php echo esc_attr( hash( 'sha256', serialize( $data ) ) ); ?>">
        <nav class="koopo-editor-tabs" aria-label="Editor sections" hidden>
            <?php foreach ( $sections as $key => $text ) : ?>
                <button type="button" data-koopo-section="<?php echo esc_attr( $key ); ?>" aria-controls="koopo-editor-<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $text ); ?></button>
            <?php endforeach; ?>
        </nav>
        <div class="koopo-editor-body">
            <?php if ( $error ) : ?>
                <p class="koopo-editor-message koopo-editor-error" role="alert" tabindex="-1"><?php echo esc_html( $error ); ?></p>
            <?php endif; ?>
            <p class="koopo-editor-message" role="status"><?php echo $saved ? 'Changes saved.' : ''; ?></p>
            <section id="koopo-editor-ordering" data-koopo-panel="ordering">
                <h3>Where can customers order?</h3>
                <p>Choose a service and paste the link to your location’s ordering page.</p>
                <?php self::editor_links( $data, 'order_links', $admin, $input ); ?>
            </section>
            <section id="koopo-editor-reservations" data-koopo-panel="reservations">
                <h3>Where can customers book a table?</h3>
                <p>Choose a service and paste the link customers use to reserve a table.</p>
                <?php self::editor_links( $data, 'reserve_links', $admin, $input ); ?>
            </section>
            <section id="koopo-editor-menu" data-koopo-panel="menu">
                <h3>What’s on the menu?</h3>
                <p>Upload your menu or link to one that’s already online.</p>
                <?php Koopo_Place_Menu_Media::editor( $data, $input ); ?>
            </section>
            <details class="koopo-editor-advanced">
                <summary>Booking or ordering widget</summary>
                <p>If your service gave you a widget to embed, add it here. Koopo reviews widgets before they appear on your listing.</p>
                <label>Widget service <?php self::select( 'widget_platform', ['' => 'None'] + array_combine( array_keys( self::WIDGETS ), array_map( static function ( $widget ) {
                    return self::PLATFORMS[$widget[0]][$widget[1]][0];
                }, self::WIDGETS ) ), $input['widget_platform'] ?? $data['widget_platform'] ?? '' ); ?></label>
                <label>Widget code <textarea name="widget_code" rows="4"><?php echo esc_textarea( $input['widget_code'] ?? $data['widget_code'] ?? '' ); ?></textarea></label>
                <?php if ( ! empty( $data['widget_verified_date'] ) ) : ?>
                    <p>Widget verified on <?php echo esc_html( $data['widget_verified_date'] ); ?></p>
                <?php elseif ( ! empty( $data['widget_code'] ) ) : ?>
                    <p>Widget awaiting admin review.</p>
                <?php endif; ?>
                <?php if ( $admin ) : ?>
                    <?php if ( ! empty( $data['widget_code'] ) ) : ?>
                        <p><a target="_blank" rel="noopener" href="<?php echo esc_url( add_query_arg( 'preview_widget', '1', self::editor_url( $id ) ) ); ?>">Preview saved widget</a></p>
                    <?php endif; ?>
                    <label class="koopo-editor-check"><input type="checkbox" name="verify_widget" value="1" <?php checked( ! empty( $data['widget_verified_date'] ) ); ?>> Verified for this location. OpenTable code was issued after September 2025.</label>
                <?php endif; ?>
            </details>
        </div>
        <footer class="koopo-editor-footer">
            <?php if ( $fragment ) : ?>
                <button type="button" class="koopo-editor-secondary" data-koopo-close><?php echo $saved ? 'Done' : 'Close'; ?></button>
            <?php else : ?>
                <a href="<?php echo esc_url( get_permalink( $id ) ); ?>">Back to listing</a>
            <?php endif; ?>
            <button type="submit" class="koopo-editor-primary">Save changes</button>
        </footer>
    </form>
</div>

<?php if ( ! $fragment ) : ?>
</body>
</html>
<?php endif; ?>
