# Favorites storage by module

The Koopo Favorites admin controls Blog, Products, and BuddyBoss Activity. Activity can be enabled independently. GeoDirectory continues to own its Places and Events favorites. Jobs and Video own their respective saved content.

| Module | Lists table suffix | Items table suffix | Item identity |
| --- | --- | --- | --- |
| Blog | koopo_fav_blog_lists | koopo_fav_blog_items | Published blog post ID |
| Commerce | koopo_fav_commerce_lists | koopo_fav_commerce_items | Published product ID |
| Activity | koopo_fav_activity_lists | koopo_fav_activity_items | BuddyBoss activity ID |

Use the target site's table prefix. The items table uses `(user_id, list_id, item_id)` as its primary key. Join a list to its items on both `user_id` and `list_id` and order by `position`. Keep list IDs and item IDs in their module. Validate the user's ownership and the item's availability through the owning service. This includes checking activity privacy at read time and filtering public shares to public activity.

For an atomic write, use InnoDB and acquire the owner's row lock in `koopo_fav_migration` before reading or changing membership. Use prepared values and fixed table names from the owning module. Keep the member changes and the list metadata update in the same transaction. A missing default list represents an empty list until its first bookmark or share. The default IDs for Blog, Commerce and Activity are `koopo-default-favorites`, `koopo-default-favorites-commerce`, and `koopo-default-favorites-activity`.

## Legacy migration and cutover

The plugin creates the tables on first use and migrates each owner once on first use. Existing mixed lists split into Blog and Commerce lists with the original name. When a list contains both, the existing ID and share link stay with Blog, and Commerce gets its own link. An existing single-module list keeps its link. Legacy metadata is retained for recovery and contains any old unsupported items. The migration does not change GeoDirectory data.

A direct SQL consumer needs the owner's migration complete before using the new tables. The plugin marks completion in `koopo_fav_migration.migrated`. Coordinate the changeover with any service still reading or writing `koopo_favorites_lists` or calling the old `/koopo/v1/favorites` routes. Writes to legacy metadata after migration do not propagate to module tables.

The WordPress browser uses its authenticated, nonce-protected AJAX adapter. The service reads and writes the SQL tables. Other services should use their module's SQL contract.
