<?php
defined( 'ABSPATH' ) || exit;

final class Koopo_Place_Menu_Media {
    private static $projector;

    public static function register_gateway( $adapters, $policy, $client, $coordinator, $projector ) {
        self::$projector = $projector;
    }

    public static function boot_gateway() {
        if ( self::$projector ) {
            self::$projector->boot();
        }
    }

    private const MIMES = [
        'pdf' => 'application/pdf',
        'jpg|jpeg' => 'image/jpeg',
        'png' => 'image/png',
        'webp' => 'image/webp',
    ];

    public static function editor( $data, $input = [] ) {
        $source = $input['menu_source'] ?? $data['menu_source'] ?? 'none';
        ?>
        <fieldset class="koopo-editor-menu-modes">
            <legend>How should guests see your menu?</legend>
            <?php foreach ( ['upload' => 'Upload files', 'platform_link' => 'Link to a menu', 'none' => 'Hide menu'] as $value => $label ) : ?>
                <label class="koopo-editor-check"><input type="radio" name="menu_source" value="<?php echo esc_attr( $value ); ?>" <?php checked( $source, $value ); ?>> <?php echo esc_html( $label ); ?></label>
            <?php endforeach; ?>
        </fieldset>
        <div data-koopo-menu-files>
            <label class="koopo-editor-upload">Choose menu files
                <input type="file" name="koopo_menu_uploads[]" accept=".pdf,.jpg,.jpeg,.png,.webp" multiple>
                <span>PDF, JPG, PNG or WebP. Up to 20 MB per file.</span>
            </label>
            <?php foreach ( $data['menu_files'] ?? [] as $item ) :
                $id = (int) $item['file'];
                $raw = $input['menu_files'][$id] ?? [];
                ?>
                <details class="koopo-editor-advanced">
                    <summary><?php echo esc_html( get_the_title( $id ) ); ?></summary>
                    <label>Menu name <input type="text" placeholder="Dinner, drinks, desserts" name="menu_files[<?php echo $id; ?>][page_label]" value="<?php echo esc_attr( $raw['page_label'] ?? $item['page_label'] ); ?>"></label>
                    <label>Display position <input type="number" name="menu_files[<?php echo $id; ?>][sort_order]" value="<?php echo (int) ( $raw['sort_order'] ?? $item['sort_order'] ); ?>"></label>
                    <label class="koopo-editor-check"><input type="checkbox" name="menu_files[<?php echo $id; ?>][remove]" value="1" <?php checked( ! empty( $raw['remove'] ) ); ?>> Remove from menu</label>
                </details>
            <?php endforeach; ?>
        </div>
        <label data-koopo-menu-link>Menu link <span>(optional if you upload files)</span>
            <input type="url" placeholder="https://" inputmode="url" name="menu_url" value="<?php echo esc_attr( $input['menu_url'] ?? $data['menu_url'] ?? '' ); ?>">
        </label>
        <?php
    }

    public static function save( $id, $data, $input, &$created ) {
        $source = $input['menu_source'] ?? '';
        $url = trim( (string) ( $input['menu_url'] ?? '' ) );
        if ( ! in_array( $source, ['none', 'upload', 'platform_link'], true )
            || ( $url && ! Koopo_Place_Commerce::https_url( $url ) )
            || ( 'platform_link' === $source && ! $url ) ) {
            throw new RuntimeException( 'Enter a valid HTTPS menu URL or choose another menu source.' );
        }

        $old_files = $data['menu_files'] ?? [];
        $files = [];
        $next_sort = 0;
        foreach ( $old_files as $item ) {
            $raw = $input['menu_files'][$item['file']] ?? [];
            if ( empty( $raw['remove'] ) ) {
                $item['page_label'] = sanitize_text_field( $raw['page_label'] ?? $item['page_label'] );
                $item['sort_order'] = (int) ( $raw['sort_order'] ?? $item['sort_order'] );
                $next_sort = max( $next_sort, $item['sort_order'] + 1 );
                $files[] = $item;
            }
        }

        $uploads = $_FILES['koopo_menu_uploads'] ?? [];
        foreach ( (array) ( $uploads['error'] ?? [] ) as $index => $error ) {
            if ( UPLOAD_ERR_NO_FILE === $error ) {
                continue;
            }
            $file = [];
            foreach ( ['name', 'tmp_name', 'size', 'error'] as $key ) {
                $file[$key] = $uploads[$key][$index] ?? null;
            }
            $files[] = self::import( $id, $file, $next_sort++, $created );
        }
        usort( $files, static function ( $a, $b ) {
            return $a['sort_order'] <=> $b['sort_order'];
        } );
        $data['menu_source'] = $source;
        $data['menu_url'] = $url;
        $data['menu_files'] = $files;
        if ( $files !== $old_files ) {
            $data['menu_updated'] = wp_date( 'Y-m-d' );
        }
        return $data;
    }

    public static function cleanup( $created ) {
        foreach ( array_reverse( $created ) as $attachment ) {
            wp_delete_attachment( $attachment, true );
        }
    }

    private static function import( $id, $file, $sort, &$created ) {
        if ( UPLOAD_ERR_OK !== $file['error'] || ! is_uploaded_file( $file['tmp_name'] ) || $file['size'] > 20 * MB_IN_BYTES ) {
            throw new RuntimeException( 'A menu upload failed or exceeded 20 MB.' );
        }
        require_once ABSPATH . 'wp-admin/includes/file.php';
        $file['name'] = sanitize_file_name( $file['name'] );
        $type = wp_check_filetype_and_ext( $file['tmp_name'], $file['name'], self::MIMES );
        if ( empty( $type['type'] ) || ! in_array( $type['type'], self::MIMES, true ) ) {
            throw new RuntimeException( 'The uploaded menu file type is unsupported or the file is invalid.' );
        }
        $mime = $type['type'];
        $attachment = self::attach( $id, $file, $mime, $created );
        $item = ['file' => $attachment, 'page_label' => '', 'sort_order' => $sort, 'pages' => []];
        if ( 'application/pdf' === $mime ) {
            $item['file_type'] = 'pdf';
            $item['pdf'] = $attachment;
        } else {
            $item['file_type'] = 'image';
        }
        return $item;
    }

    private static function attach( $id, $file, $mime, &$created ) {
        $gateway = class_exists( 'Koopo_Media_Gateway_Plugin' ) ? Koopo_Media_Gateway_Plugin::instance() : null;
        if ( ! $gateway || ! $gateway->coordinator() || ! self::$projector || ! $gateway->policy()->runtime_enabled() ) {
            throw new RuntimeException( 'Bunny menu uploads are unavailable. Try again later.' );
        }

        $settings = $gateway->settings()->get();
        $kind = 'application/pdf' === $mime ? 'document' : 'image';
        if ( 'bunny_storage' !== ( $settings['routing'][$kind] ?? '' ) ) {
            throw new RuntimeException( 'Menu uploads require Bunny Storage.' );
        }

        $user = get_current_user_id();
        $coordinator = $gateway->coordinator();
        $request = [
            'kind' => $kind,
            'context' => 'place',
            'filename' => $file['name'],
            'mimeType' => $mime,
            'sizeBytes' => $file['size'],
            'metadata' => ['targetId' => $id, 'role' => 'attachment', 'field' => 'menu_files', 'postType' => 'gd_place', 'origin' => 'place_menu'],
        ];
        if ( 'image' === $kind && ( $dimensions = getimagesize( $file['tmp_name'] ) ) ) {
            $request['metadata']['width'] = $dimensions[0];
            $request['metadata']['height'] = $dimensions[1];
        }
        $result = $coordinator->create_session( $user, $request, wp_generate_uuid4() );
        if ( is_wp_error( $result ) ) {
            throw new RuntimeException( 'Unable to start a Bunny menu upload.' );
        }

        $body = $result['body'] ?? [];
        $session = $body['session']['id'] ?? '';
        $upload = $body['upload'] ?? [];
        if ( ! $session ) {
            throw new RuntimeException( 'The media gateway returned an incomplete upload session.' );
        }
        try {
            $url = self::gateway_upload_url( $upload['url'] ?? '', $settings['connection']['gateway_url'], $session );
            if ( 'PUT' !== ( $upload['method'] ?? '' ) || ! $url ) {
                throw new RuntimeException( 'The media gateway returned an invalid upload destination.' );
            }
            $contents = file_get_contents( $file['tmp_name'] );
            if ( false === $contents || strlen( $contents ) !== (int) $file['size'] ) {
                throw new RuntimeException( 'Unable to read the temporary menu file.' );
            }
            $response = wp_remote_request( $url, [
                'method' => 'PUT',
                'headers' => $upload['headers'] ?? [],
                'body' => $contents,
                'redirection' => 0,
                'timeout' => 30,
                'limit_response_size' => 1024,
            ] );
            unset( $contents );
            $code = (int) wp_remote_retrieve_response_code( $response );
            if ( $code < 200 || $code >= 300 ) {
                throw new RuntimeException( 'The menu file could not be uploaded to Bunny Storage.' );
            }

            $completed = $coordinator->complete_session( $user, $session );
            $asset = is_wp_error( $completed ) ? [] : ( $completed['body']['asset'] ?? [] );
            if ( 'bunny_storage' !== ( $asset['provider'] ?? '' )
                || $mime !== ( $asset['mimeType'] ?? '' )
                || ! Koopo_Place_Commerce::https_url( $asset['deliveryUrl'] ?? '' ) ) {
                throw new RuntimeException( 'The media gateway could not confirm the Bunny menu file.' );
            }

            $projector = self::$projector;
            $projected = $projector->project( $asset, $user, ['post_parent' => $id, 'role' => 'menu', 'origin' => 'place_menu'] );
            if ( is_wp_error( $projected ) ) {
                throw new RuntimeException( 'Unable to link the Bunny menu file to the listing.' );
            }
            $created[] = $projected['id'];
            return $projected['id'];
        } catch ( RuntimeException $error ) {
            $coordinator->cancel_session( $user, $session );
            throw $error;
        }
    }

    private static function gateway_upload_url( $url, $gateway, $session ) {
        $parts = wp_parse_url( $url );
        $path = '/v1/storage-uploads/' . rawurlencode( $session );
        if ( ( $parts['path'] ?? '' ) !== $path || isset( $parts['query'] ) || isset( $parts['fragment'] ) ) {
            return '';
        }

        $gateway_host = wp_parse_url( $gateway, PHP_URL_HOST );
        $host = $parts['host'] ?? '';
        if ( Koopo_Place_Commerce::https_url( $url ) && ( $host === $gateway_host
            || in_array( $host, apply_filters( 'koopo_place_menu_gateway_upload_hosts', [] ), true ) ) ) {
            return $url;
        }

        // Local Docker WordPress uses the host adapter for the gateway's loopback transport.
        if ( 'local' === wp_get_environment_type()
            && in_array( $host, ['127.0.0.1', 'localhost'], true )
            && 'host.docker.internal' === $gateway_host
            && 'http' === ( $parts['scheme'] ?? '' ) && ! isset( $parts['user'] ) && ! isset( $parts['pass'] )
            && wp_parse_url( $gateway, PHP_URL_PORT ) === ( $parts['port'] ?? null ) ) {
            return untrailingslashit( $gateway ) . $path;
        }
        return '';
    }

    public static function hide_private_url( $url, $id ) {
        return get_post_meta( $id, '_koopo_private_menu_original', true ) ? false : $url;
    }

    public static function delete_private_original( $id ) {
        if ( ! defined( 'KOOPO_MENU_PRIVATE_DIR' ) || ! get_post_meta( $id, '_koopo_private_menu_original', true ) ) {
            return;
        }
        $directory = realpath( KOOPO_MENU_PRIVATE_DIR );
        $path = realpath( get_attached_file( $id, true ) ?: '' );
        if ( $directory && $path && dirname( $path ) === $directory && is_file( $path ) ) {
            wp_delete_file( $path );
        }
    }

    private static function bunny_url( $attachment ) {
        if ( 'bunny_storage' !== get_post_meta( $attachment, '_koopo_media_provider', true )
            || ! get_post_meta( $attachment, '_koopo_media_remote_only', true ) ) {
            return false;
        }
        return wp_get_attachment_url( $attachment );
    }

    public static function render( $data ) {
        $source = $data['menu_source'] ?? 'none';
        if ( 'none' === $source ) {
            return '';
        }
        $html = '';
        if ( 'upload' === $source ) {
            foreach ( $data['menu_files'] ?? [] as $item ) {
                $image_only = 'image' === $item['file_type'];
                $images = $image_only ? [$item['file']] : $item['pages'];
                $item_html = '';
                foreach ( $images as $index => $image ) {
                    $url = self::bunny_url( $image );
                    if ( $url ) {
                        $label = $item['page_label'] ?: 'Menu';
                        $tag = wp_get_attachment_image( $image, 'full', false, [
                            'alt' => $image_only ? $label : sprintf( '%s, page %d', $label, $index + 1 ),
                            'style' => 'display:block;width:100%;height:auto;margin-bottom:12px',
                            'loading' => 'lazy',
                        ] );
                        $item_html .= sprintf( '<a href="%s" target="_blank" rel="noopener">%s</a>', esc_url( $url ), $tag );
                    }
                }
                if ( ! $image_only && ( $url = self::bunny_url( $item['pdf'] ) ) ) {
                    $item_html .= Koopo_Place_Commerce::button( $url, 'Open menu PDF' );
                }
                if ( $item_html ) {
                    $html .= $item['page_label'] ? '<h3>' . esc_html( $item['page_label'] ) . '</h3>' : '';
                    $html .= $item_html;
                }
            }
            if ( $html && ! empty( $data['menu_updated'] ) ) {
                $html .= '<p>Menu updated <time datetime="' . esc_attr( $data['menu_updated'] ) . '">' . esc_html( $data['menu_updated'] ) . '</time></p>';
            }
        }
        if ( ! empty( $data['menu_url'] ) && Koopo_Place_Commerce::https_url( $data['menu_url'] ) ) {
            $html .= Koopo_Place_Commerce::button( add_query_arg(
                ['utm_source' => 'koopoonline', 'utm_medium' => 'listing'],
                $data['menu_url']
            ), 'View menu on platform' );
        }
        return $html;
    }
}
