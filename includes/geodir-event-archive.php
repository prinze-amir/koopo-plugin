<?php
/**
 * Show one matching occurrence per event on the GeoDirectory event archive.
 */

defined( 'ABSPATH' ) || exit;

function koopo_is_geodir_event_archive_query( $query ) {
    return defined( 'GEODIR_EVENT_SCHEDULES_TABLE' )
        && class_exists( 'GeoDir_Event_Schedules' )
        && $query->is_main_query()
        && $query->is_post_type_archive( 'gd_event' )
        && GeoDir_Query::is_gd_main_query( $query );
}

function koopo_geodir_event_archive_clauses( $clauses, $query ) {
    if ( ! koopo_is_geodir_event_archive_query( $query ) ) {
        return $clauses;
    }

    $table = GEODIR_EVENT_SCHEDULES_TABLE;
    $join  = " LEFT JOIN " . $table . ".";
    $native_join = " LEFT JOIN " . $table . " ON";
    if ( false === strpos( $clauses['join'], $native_join ) ) {
        return $clauses;
    }

    $event_type = ! empty( $_REQUEST['etype'] )
        ? sanitize_text_field( wp_unslash( $_REQUEST['etype'] ) )
        : get_query_var( 'gd_event_type' );
    $condition = GeoDir_Event_Schedules::event_type_condition(
        $event_type ?: geodir_get_option( 'event_default_filter' )
    );
    $direction = false !== stripos( $clauses['orderby'], "{$table}.start_date DESC" ) ? 'DESC' : 'ASC';

    // Preserve the GeoDirectory schedule columns on the result used to render each card.
    $ranked = "SELECT {$table}.*, ROW_NUMBER() OVER (
        PARTITION BY {$table}.event_id
        ORDER BY {$table}.start_date {$direction}, {$table}.start_time {$direction}, {$table}.schedule_id {$direction}
    ) AS koopo_occurrence_rank FROM {$table} WHERE " . ( $condition ?: '1=1' );

    $clauses['join'] = str_replace(
        $native_join,
        " INNER JOIN ({$ranked}) AS {$table} ON {$table}.koopo_occurrence_rank = 1 AND",
        $clauses['join']
    );

    return $clauses;
}

add_filter( 'posts_clauses', 'koopo_geodir_event_archive_clauses', 20, 2 );

function koopo_geodir_event_archive_recurring_link( $html, $location, $field, $output, $gd_post ) {
    global $wp_query;

    $listing = $gd_post ?: ( $GLOBALS['gd_post'] ?? null );

    if ( ! $html || ! is_string( $html ) || ! ( $wp_query instanceof WP_Query )
        || ! koopo_is_geodir_event_archive_query( $wp_query )
        || ! in_the_loop() || false === strpos( $html, 'geodir-field-event_start_date_time' )
        || empty( $listing->recurring ) || (int) $listing->ID !== (int) get_the_ID()
    ) {
        return $html;
    }

    return $html . sprintf(
        '<div class="koopo-event-archive-schedule"><a href="%s">%s</a></div>',
        esc_url( get_permalink( $listing->ID ) ),
        esc_html__( 'Recurring · View all dates', 'koopo' )
    );
}

add_filter( 'geodir_custom_field_output_custom_var_event_start_date_time', 'koopo_geodir_event_archive_recurring_link', 20, 5 );
