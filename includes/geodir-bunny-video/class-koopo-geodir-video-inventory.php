<?php
/** Offline backfill classifier. Does not load WordPress, query providers, or write application data. */
final class Koopo_Geodir_Video_Inventory {
    private static function id( $value ) {
        return is_int( $value ) && $value > 0 || is_string( $value ) && ctype_digit( $value ) ? max( 0, (int) $value ) : 0;
    }

    public static function decode_items( $hex ) {
        if ( ! is_string( $hex ) || strlen( $hex ) > 8 * 1024 * 1024 || strlen( $hex ) % 2 || ! ctype_xdigit( $hex ) ) {
            return array( 'items' => array(), 'error' => 'invalid_or_oversize_metadata' );
        }
        $raw = hex2bin( $hex );
        set_error_handler( static function () { return true; } );
        try {
            $value = preg_match( '/^\s*\[/', $raw ) ? json_decode( $raw, true ) : unserialize( $raw, array( 'allowed_classes' => false ) );
        } catch ( Throwable $error ) { $value = null; }
        finally { restore_error_handler(); }
        if ( ! is_array( $value ) || count( $value ) > 1000 ) { return array( 'items' => array(), 'error' => 'malformed_metadata' ); }
        return array( 'items' => $value, 'error' => null );
    }

    public static function analyze( $rows ) {
        $listings = array(); $canonical = array(); $attachments = array(); $activities = array(); $users = array(); $external = array();
        $options = array(); $fields = array(); $discovery = array();
        foreach ( $rows as $row ) {
            switch ( $row['kind'] ?? '' ) {
                case 'listing': $listings[] = $row; break;
                case 'canonical': $canonical[ (int) $row['id'] ] = $row + array( 'meta' => $canonical[ (int) $row['id'] ]['meta'] ?? array() ); break;
                case 'canonical_meta': $canonical[ (int) $row['post_id'] ]['meta'][ $row['key'] ][] = $row['value']; break;
                case 'attachment_meta': $attachments[ (int) $row['post_id'] ][ $row['key'] ][] = $row['value']; break;
                case 'activity': $activities[ (int) $row['video_id'] ][] = (int) $row['id']; break;
                case 'user': $users[ (int) $row['id'] ] = true; break;
                case 'external': $external[] = $row; break;
                case 'option': $options[ $row['name'] ] = $row['value']; break;
                case 'field': $fields[] = $row; break;
                case 'discovery': $discovery[] = $row; break;
            }
        }
        $by_guid = array();
        foreach ( $canonical as $id => $video ) {
            $meta = $video['meta'];
            if ( ! in_array( 'bunny', $meta['_koopo_video_provider'] ?? array(), true ) ) { continue; }
            foreach ( $meta['_koopo_video_provider_id'] ?? array() as $guid ) {
                if ( is_string( $guid ) && $guid ) { $by_guid[ strtolower( $guid ) ][] = $id; }
            }
        }
        $native_by_guid = array();
        foreach ( $attachments as $id => $meta ) {
            foreach ( $meta['koopo_bbmu_bunny_stream_video_id'] ?? array() as $guid ) { if ( is_string( $guid ) && $guid ) { $native_by_guid[ strtolower( $guid ) ][] = $id; } }
        }
        $entries = array(); $row_reports = array(); $references = array();
        foreach ( $listings as $row ) {
            $decoded = self::decode_items( $row['raw_hex'] );
            $row_reports[] = array( 'meta_id' => $row['meta_id'], 'post_id' => $row['post_id'], 'post_type' => $row['post_type'],
                'post_status' => $row['post_status'], 'item_count' => count( $decoded['items'] ), 'error' => $decoded['error'] );
            foreach ( $decoded['items'] as $offset => $item ) {
                $guid = is_array( $item ) && is_string( $item['provider_video_id'] ?? null ) ? trim( $item['provider_video_id'] ) : '';
                $valid_guid = (bool) preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/i', $guid );
                $entry = array( 'listing_id' => (int) $row['post_id'], 'listing_type' => $row['post_type'], 'listing_status' => $row['post_status'],
                    'listing_title' => $row['post_title'], 'listing_owner_id' => (int) $row['post_author'], 'metadata_row_id' => (int) $row['meta_id'],
                    'item_offset' => $offset, 'provider_video_id' => $valid_guid ? $guid : null, 'stored_status' => is_array( $item ) && in_array( $item['status'] ?? null, array( 'uploading', 'processing', 'ready', 'failed' ), true ) ? $item['status'] : null,
                    'stored_video_id' => is_array( $item ) ? self::id( $item['video_id'] ?? 0 ) : 0,
                    'stored_uploader_id' => is_array( $item ) ? self::id( $item['created_by'] ?? 0 ) : 0,
                    'stored_created_at' => is_array( $item ) && is_string( $item['created_at'] ?? null ) && preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|[+-]\d{2}:\d{2})$/', $item['created_at'] ) ? $item['created_at'] : null,
                    'library_id_recorded' => is_array( $item ) && is_scalar( $item['library_id'] ?? null ) && ctype_digit( (string) $item['library_id'] ) ? (string) $item['library_id'] : null,
                    'canonical_matches' => array_values( array_unique( $by_guid[ strtolower( $guid ) ] ?? array() ) ),
                    'native_attachment_matches' => array_values( array_unique( $native_by_guid[ strtolower( $guid ) ] ?? array() ) ),
                    'warnings' => array(), 'action' => 'candidate_requires_verification' );
                if ( ! is_array( $item ) || ! preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/i', $guid ) ) {
                    $entry['action'] = 'blocked_invalid_asset_id';
                } elseif ( isset( $item['provider'] ) && 'bunny' !== $item['provider'] ) { $entry['action'] = 'excluded_non_bunny_provider'; }
                elseif ( ! in_array( $row['post_type'], array( 'gd_place', 'gd_event' ), true ) ) { $entry['action'] = 'blocked_missing_or_unsupported_listing'; }
                elseif ( 'publish' !== $row['post_status'] || $row['password_protected'] ) { $entry['action'] = 'deferred_nonpublic_listing'; }
                elseif ( $entry['stored_video_id'] && ! isset( $canonical[ $entry['stored_video_id'] ] ) ) { $entry['action'] = 'review_missing_canonical_record'; }
                elseif ( $entry['stored_video_id'] && ! in_array( $entry['stored_video_id'], $entry['canonical_matches'], true ) ) { $entry['action'] = 'review_conflicting_video_id'; }
                elseif ( count( $entry['canonical_matches'] ) > 1 ) { $entry['action'] = 'review_duplicate_canonical_records'; }
                elseif ( $entry['canonical_matches'] ) {
                    $id = $entry['canonical_matches'][0]; $meta = $canonical[ $id ]['meta'];
                    $mapped = $entry['stored_video_id'] === $id && in_array( 'geodir_direct', $meta['_koopo_video_upload_origin'] ?? array(), true )
                        && in_array( (string) $entry['listing_id'], array_map( 'strval', $meta['_koopo_video_source_post_id'] ?? array() ), true )
                        && in_array( $row['post_type'], $meta['_koopo_video_source_post_type'] ?? array(), true );
                    $entry['action'] = $mapped ? 'already_associated' : 'review_existing_canonical_record';
                } elseif ( $entry['native_attachment_matches'] ) { $entry['action'] = 'review_existing_native_media'; }
                elseif ( ! isset( $users[ $entry['listing_owner_id'] ] ) || ! isset( $users[ $entry['stored_uploader_id'] ] ) ) { $entry['action'] = 'review_missing_owner_or_uploader'; }
                elseif ( 'failed' === $entry['stored_status'] ) { $entry['action'] = 'review_stored_failed_asset'; }
                elseif ( 'ready' !== $entry['stored_status'] ) { $entry['action'] = 'review_stored_processing_state'; }
                if ( ! $entry['library_id_recorded'] ) { $entry['warnings'][] = 'library_identity_not_persisted'; }
                if ( $entry['stored_uploader_id'] !== $entry['listing_owner_id'] ) { $entry['warnings'][] = 'uploader_differs_from_listing_owner'; }
                if ( $entry['stored_video_id'] && ! isset( $canonical[ $entry['stored_video_id'] ] ) ) { $entry['warnings'][] = 'stored_canonical_record_missing'; }
                $entry['existing_activity_ids'] = array();
                foreach ( $entry['canonical_matches'] as $id ) { $entry['existing_activity_ids'] = array_merge( $entry['existing_activity_ids'], $activities[ $id ] ?? array() ); }
                $entry['required_before_apply'] = array( 'verify_provider_library_and_asset', 'verify_readiness_and_media_policy', 'verify_ownership_and_rights', 'recheck_listing_eligibility', 'suppress_historical_activity_emission' );
                $entries[] = $entry;
                if ( $valid_guid ) { $references[ strtolower( $guid ) ][] = count( $entries ) - 1; }
            }
        }
        $collisions = array();
        foreach ( $references as $guid => $indexes ) {
            if ( count( $indexes ) < 2 ) { continue; }
            $collisions[] = array( 'provider_video_id' => $guid, 'references' => count( $indexes ), 'listing_ids' => array_values( array_unique( array_map( static function ( $i ) use ( $entries ) { return $entries[ $i ]['listing_id']; }, $indexes ) ) ) );
            foreach ( $indexes as $i ) {
                $entries[ $i ]['warnings'][] = 'duplicate_or_shared_guid_reference';
                if ( 'already_associated' !== $entries[ $i ]['action'] ) { $entries[ $i ]['action'] = 'review_shared_asset_reference'; }
            }
        }
        $actions = array();
        foreach ( $entries as $entry ) { $actions[ $entry['action'] ] = ( $actions[ $entry['action'] ] ?? 0 ) + 1; }
        $external_summary = array( 'gd_place' => 0, 'gd_event' => 0 );
        $external_nonlisting = 0;
        $entry_types = array( 'gd_place' => 0, 'gd_event' => 0 );
        foreach ( $entries as $entry ) {
            if ( isset( $entry_types[ $entry['listing_type'] ] ) ) { $entry_types[ $entry['listing_type'] ]++; }
        }
        foreach ( $external as $row ) {
            $type = $row['post_type'];
            if ( isset( $external_summary[ $type ] ) ) { $external_summary[ $type ]++; } else { $external_nonlisting++; }
        }
        return array( 'schema_version' => 1, 'mode' => 'dry_run_only', 'provider_calls' => 0, 'application_writes' => 0,
            'publication_enabled' => in_array( $options['koopo_video_geodir_publication_enabled'] ?? '', array( true, 1, '1', 'yes' ), true ),
            'configured_library_id' => $options['koopo_video_bunny_library_id'] ?? null,
            'summary' => array( 'upload_metadata_rows' => count( $listings ), 'empty_rows' => count( array_filter( $row_reports, static function ( $r ) { return ! $r['error'] && 0 === $r['item_count']; } ) ),
                'malformed_rows' => count( array_filter( $row_reports, static function ( $r ) { return (bool) $r['error']; } ) ),
                'uploaded_video_entries' => count( $entries ), 'upload_entries_by_type' => $entry_types, 'action_counts' => $actions, 'shared_guid_groups' => count( $collisions ),
                'canonical_video_records_examined' => count( $canonical ), 'native_stream_attachments_examined' => count( $attachments ),
                'existing_discovery_rows' => count( $discovery ), 'external_video_fields_excluded' => $external_summary, 'external_revision_or_orphan_rows_excluded' => $external_nonlisting ),
            'field_configuration' => $fields, 'metadata_rows' => $row_reports, 'entries' => $entries, 'collisions' => $collisions,
            'external_fields' => $external,
            'policy' => array( 'historical_feed_emission' => 'disabled', 'asset_reupload' => 'never', 'remote_deletion' => 'disabled',
                'apply_supported' => false, 'provider_state' => 'not_verified', 'rights' => 'not_verified',
                'library_collisions' => 'GUID matches require library verification; unknown library context is not proof of shared ownership' ) );
    }
}
