<?php

defined( 'ABSPATH' ) || exit;

add_filter( 'dokan_seller_listing_args', 'koopo_dokan_require_catalog_products' );
add_action( 'pre_user_query', 'koopo_dokan_filter_catalog_store_query' );

function koopo_dokan_require_catalog_products( $args ) {
    if ( [ 'product' ] !== ( $args['has_published_posts'] ?? null )
        || ! function_exists( 'wc_get_product_visibility_term_ids' )
        || ! taxonomy_exists( 'product_visibility' )
    ) {
        return $args;
    }

    unset( $args['has_published_posts'] );
    $args['koopo_dokan_catalog_products_only'] = true;

    // Product visibility can change without invalidating the WordPress user query cache.
    $args['cache_results'] = false;

    return $args;
}

function koopo_dokan_filter_catalog_store_query( $query ) {
    if ( ! $query->get( 'koopo_dokan_catalog_products_only' ) ) {
        return;
    }

    global $wpdb;

    $visibility_terms = wc_get_product_visibility_term_ids();
    $excluded_terms = [ (int) $visibility_terms['exclude-from-catalog'] ];
    if ( 'yes' === get_option( 'woocommerce_hide_out_of_stock_items' ) ) {
        $excluded_terms[] = (int) $visibility_terms['outofstock'];
    }

    // WooCommerce returns term taxonomy IDs. A missing term has ID 0 and excludes nothing.
    $excluded_terms_sql = implode( ', ', $excluded_terms );
    $query->query_where .= "
        AND EXISTS (
            SELECT 1
            FROM {$wpdb->posts} AS koopo_catalog_product
            WHERE koopo_catalog_product.post_author = {$wpdb->users}.ID
                AND koopo_catalog_product.post_type = 'product'
                AND koopo_catalog_product.post_status = 'publish'
                AND NOT EXISTS (
                    SELECT 1
                    FROM {$wpdb->term_relationships} AS koopo_catalog_visibility
                    WHERE koopo_catalog_visibility.object_id = koopo_catalog_product.ID
                        AND koopo_catalog_visibility.term_taxonomy_id IN ({$excluded_terms_sql})
                )
        )";
}
