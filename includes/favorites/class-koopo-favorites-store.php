<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/** SQL storage. Content IDs are meaningful only within their module. */
class Koopo_Favorites_Store {
    const MODULES = array( 'blog' => 'post', 'commerce' => 'product', 'activity' => 'activity' );
    const VERSION = '1';

    private $db;
    private $prefix;
    private $active_user = 0;

    public function __construct( $db ) {
        $this->db = $db;
        $this->prefix = $db->prefix . 'koopo_fav_';
    }

    private function table( $module, $kind ) {
        if ( ! isset( self::MODULES[ $module ] ) ) {
            throw new InvalidArgumentException( 'Unknown Favorites module.' );
        }

        return $this->prefix . $module . '_' . $kind;
    }

    public function install() {
        if ( self::VERSION === get_option( 'koopo_favorites_schema' ) ) {
            return;
        }

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $collation = $this->db->get_charset_collate();
        $state = $this->prefix . 'migration';
        $schema = array(
            "CREATE TABLE $state (
                user_id bigint unsigned NOT NULL,
                migrated tinyint unsigned NOT NULL DEFAULT 0,
                PRIMARY KEY  (user_id)
            ) ENGINE=InnoDB $collation;",
        );

        foreach ( self::MODULES as $module => $type ) {
            $lists = $this->table( $module, 'lists' );
            $items = $this->table( $module, 'items' );
            $schema[] = "CREATE TABLE $lists (
                user_id bigint unsigned NOT NULL,
                list_id varchar(64) NOT NULL,
                name varchar(255) NOT NULL,
                slug varchar(64) NOT NULL,
                is_public tinyint unsigned NOT NULL DEFAULT 0,
                created_at varchar(32) NOT NULL,
                updated_at varchar(32) NOT NULL,
                PRIMARY KEY  (user_id,list_id),
                KEY public_slug (slug,is_public)
            ) ENGINE=InnoDB $collation;";
            $schema[] = "CREATE TABLE $items (
                user_id bigint unsigned NOT NULL,
                list_id varchar(64) NOT NULL,
                item_id bigint unsigned NOT NULL,
                position int unsigned NOT NULL,
                PRIMARY KEY  (user_id,list_id,item_id),
                KEY list_position (user_id,list_id,position)
            ) ENGINE=InnoDB $collation;";
        }

        foreach ( $schema as $statement ) {
            dbDelta( $statement );
            if ( $this->db->last_error ) {
                throw new RuntimeException( 'Favorites schema installation failed.' );
            }
        }
        update_option( 'koopo_favorites_schema', self::VERSION, false );
    }

    public function for_read( $user_id, callable $migrate, callable $operation ) {
        if ( $this->active_user === $user_id ) {
            return $operation();
        }

        $this->install();
        $table = $this->prefix . 'migration';
        $migrated = $this->db->get_var( $this->db->prepare( "SELECT migrated FROM $table WHERE user_id = %d", $user_id ) );
        $this->check_read();

        return $migrated ? $operation() : $this->with_user( $user_id, $migrate, $operation );
    }

    public function with_user( $user_id, callable $migrate, callable $operation ) {
        if ( $this->active_user === $user_id && $user_id > 0 ) {
            return $operation();
        }

        $this->install();
        $table = $this->prefix . 'migration';

        // The migration row also serializes Favorites writes for this owner.
        $this->check( $this->db->query( 'START TRANSACTION' ) );
        $this->active_user = $user_id;
        try {
            $this->check( $this->db->query( $this->db->prepare(
                "INSERT INTO $table (user_id) VALUES (%d) ON DUPLICATE KEY UPDATE user_id = user_id",
                $user_id
            ) ) );
            $migrated = $this->db->get_var( $this->db->prepare( "SELECT migrated FROM $table WHERE user_id = %d FOR UPDATE", $user_id ) );
            $this->check_read();
            if ( ! $migrated ) {
                $this->save( $user_id, $migrate() );
                $this->check( $this->db->update( $table, array( 'migrated' => 1 ), array( 'user_id' => $user_id ) ) );
            }

            $result = $operation();
            $this->check( $this->db->query( is_wp_error( $result ) ? 'ROLLBACK' : 'COMMIT' ) );
            return $result;
        } catch ( Throwable $error ) {
            $this->db->query( 'ROLLBACK' );
            throw $error;
        } finally {
            $this->active_user = 0;
        }
    }

    public function read( $user_id, $module = '' ) {
        $modules = $module ? array( $module ) : array_keys( self::MODULES );
        $lists = array();
        foreach ( $modules as $key ) {
            $list_table = $this->table( $key, 'lists' );
            $item_table = $this->table( $key, 'items' );
            $rows = $this->db->get_results( $this->db->prepare(
                "SELECT l.list_id AS id, l.name, l.slug, l.is_public, l.created_at, l.updated_at, i.item_id
                 FROM $list_table l LEFT JOIN $item_table i ON i.user_id = l.user_id AND i.list_id = l.list_id
                 WHERE l.user_id = %d ORDER BY l.created_at DESC, l.list_id, i.position",
                $user_id
            ), ARRAY_A );
            $this->check_read();

            foreach ( $rows as $row ) {
                $id = $row['id'];
                $item = $row['item_id'];
                unset( $row['item_id'] );
                if ( ! isset( $lists[ $id ] ) ) {
                    $lists[ $id ] = $row + array( 'module' => $key, 'items' => array() );
                }
                if ( null !== $item ) {
                    $lists[ $id ]['items'][] = (int) $item;
                }
            }
        }
        return array_values( $lists );
    }

    public function public_owner( $slug ) {
        $this->install();
        foreach ( self::MODULES as $module => $type ) {
            $table = $this->table( $module, 'lists' );
            $id = $this->db->get_var( $this->db->prepare(
                "SELECT user_id FROM $table WHERE slug = %s AND is_public = 1 LIMIT 1",
                $slug
            ) );
            $this->check_read();
            if ( $id ) {
                return (int) $id;
            }
        }
        return 0;
    }

    public function save( $user_id, array $lists ) {
        $old = array_column( $this->read( $user_id ), null, 'id' );
        foreach ( $lists as $list ) {
            $id = $list['id'];
            $before = $old[ $id ] ?? null;
            unset( $old[ $id ] );
            $table = $this->table( $list['module'], 'lists' );
            $items = $this->table( $list['module'], 'items' );
            $owner = array( 'user_id' => $user_id, 'list_id' => $id );
            $row = array_intersect_key( $list, array_flip( array( 'name', 'slug', 'is_public', 'created_at', 'updated_at' ) ) );
            $row['is_public'] = (int) $row['is_public'];

            if ( ! $before ) {
                $this->check( $this->db->insert( $table, $owner + $row ) );
            } elseif ( array_diff_assoc( $row, $before ) ) {
                $this->check( $this->db->update( $table, $row, $owner ) );
            }

            $before_items = $before['items'] ?? array();
            foreach ( array_diff( $before_items, $list['items'] ) as $item_id ) {
                $this->check( $this->db->delete( $items, $owner + array( 'item_id' => $item_id ) ) );
            }
            foreach ( $list['items'] as $position => $item_id ) {
                if ( ( $before_items[ $position ] ?? null ) !== $item_id ) {
                    $this->check( $this->db->replace( $items, $owner + array( 'item_id' => $item_id, 'position' => $position ) ) );
                }
            }
        }

        foreach ( $old as $list ) {
            $owner = array( 'user_id' => $user_id, 'list_id' => $list['id'] );
            $this->check( $this->db->delete( $this->table( $list['module'], 'items' ), $owner ) );
            $this->check( $this->db->delete( $this->table( $list['module'], 'lists' ), $owner ) );
        }
    }

    private function check_read() {
        $this->check( '' === $this->db->last_error );
    }

    private function check( $result ) {
        if ( false === $result ) {
            throw new RuntimeException( 'Favorites database operation failed.' );
        }
    }
}
