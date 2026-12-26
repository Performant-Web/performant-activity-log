# src/Listeners/: WordPress hooks in, events out

Each listener turns WordPress hooks into events. `Plugin::boot()` creates it and calls its `hook()`
on every request (`Network` only on multisite, `WooProducts`, `WooOrders`, `WooStock` and `WooSettings` only
with WooCommerce). Hooking runs no query. When a hook fires, the listener compares what changed, builds
one event (`type`, `action`, object, summary, `data`) and passes it to `Recorder::record()`, which
buffers it until `shutdown`. A listener never writes to the database itself. Some keep a little
state between an early hook and a late one (the post before a save, the plugin version before an
update) and record when the later hook fires.

Which hook gives which event, and what `data` holds, is in [SPEC §7](../../SPEC.md#7-design).

| Class | What it does | Hooks it listens on | Tests |
| --- | --- | --- | --- |
| `Auth` | `auth` events: logins, logouts, failed logins, password resets. | `wp_login`, `wp_logout`, `wp_login_failed`, `retrieve_password`, `after_password_reset`. | `tests/phpunit/AuthListenerTest.php`, `tests/e2e/login-events.spec.ts` |
| `Users` | `user` events: created, role changed, deleted, profile and password changes. | `wp_pre_insert_user_data`, `user_register`, `set_user_role`, `delete_user`, `profile_update`. | `tests/phpunit/UsersListenerTest.php` |
| `Content` | `content` events for posts of every type with an admin UI, except media and WooCommerce's. | `transition_post_status`, `post_updated`, `wp_insert_post`, `before_delete_post`. | `tests/phpunit/ContentListenerTest.php`, `tests/e2e/content-events.spec.ts` |
| `Media` | `media` events: uploads, title/caption/description/alt edits, deletions. | `add_attachment`, `attachment_updated`, `delete_attachment`, the post meta hooks. | `tests/phpunit/MediaListenerTest.php`, `tests/e2e/media-comment-events.spec.ts` |
| `Comments` | `comment` events: moderation, edits, deletions. | `transition_comment_status`, `edit_comment`, `delete_comment`. | `tests/phpunit/CommentsListenerTest.php`, `tests/e2e/media-comment-events.spec.ts` |
| `Taxonomies` | `taxonomy` events: terms (categories, tags, others with an admin screen) created, edited (with a diff of name, slug, description, parent) and deleted. | `created_term`, `edit_terms`, `edited_term`, `delete_term`. | `tests/phpunit/TaxonomiesListenerTest.php`, `tests/e2e/taxonomy-events.spec.ts` |
| `Menus` | `menu` events: menus created, renamed, deleted, their items changed (one event per menu per save, at `shutdown`) and their theme locations. | `created_term`, `edit_terms`, `edited_term`, `delete_term`, `wp_insert_post_data`, `before_delete_post`, `added_option`, `updated_option`, `shutdown` (priority 0). | `tests/phpunit/MenusListenerTest.php` |
| `Widgets` | `widget` events: added, removed, moved between sidebars, settings updated (one per widget per save, at `shutdown`). | `added_option`, `updated_option` for `sidebars_widgets` and `widget_*`, `shutdown` (priority 0). | `tests/phpunit/WidgetsListenerTest.php` |
| `Extensions` | `plugin`, `theme` and `core` events: activation, installs, updates, deletions. | `activated_plugin`, `deactivated_plugin`, `switch_theme`, the upgrader hooks, `delete_plugin`/`delete_theme` and their `deleted_` pairs, `_core_updated_successfully`. | `tests/phpunit/ExtensionsListenerTest.php`, `tests/e2e/plugin-events.spec.ts` |
| `Translations` | `translation` events: language packs that updated for a plugin, theme or core, one per pack and locale that succeeded. | `upgrader_install_package_result` (per pack), `upgrader_process_complete` (once per run). | `tests/phpunit/TranslationsListenerTest.php` |
| `SiteEditor` | `site_editor` events: templates, template parts, global styles, patterns and fonts created, edited (with a diff), deleted or reset. | `post_updated`, `wp_insert_post`, `before_delete_post`. | `tests/phpunit/SiteEditorListenerTest.php` |
| `Settings` | `setting` events: options added, updated, deleted (and WooCommerce settings saves, with `WooSettings`). | `added_option`, `updated_option`, `deleted_option`, the `*_site_option` hooks, `activate_plugin`, `activated_plugin`. | `tests/phpunit/SettingsListenerTest.php`, `tests/e2e/settings-events.spec.ts` |
| `Network` | `network` events on multisite: sites and network users. | `wp_initialize_site`, `wp_delete_site`, the site status hooks, `add_user_to_blog`, `remove_user_from_blog`, the user deletion hooks, `granted_super_admin`, `revoked_super_admin`. | `tests/phpunit/NetworkListenerTest.php` |
| `WooSettings` | Tracks a WooCommerce → Settings save, so `Settings` records it as a `woocommerce` event. | `check_admin_referer`, `woocommerce_settings_save_<tab>`, `woocommerce_update_options`; gives `tab()`. | `tests/phpunit/WooSettingsListenerTest.php`, `tests/e2e/woocommerce-settings-events.spec.ts` |
| `WooProducts` | `woocommerce` events for product saves, one per save. | The post hooks `Content` uses, `woocommerce_before/after_product_object_save`, the stock hooks. | `tests/phpunit/WooProductsListenerTest.php`, `tests/e2e/woocommerce-product-events.spec.ts` |
| `WooStock` | `woocommerce` / `stock_changed` events: a product's or variation's stock quantity before and after, with its source (an order, a product edit, Quick Edit, Bulk Edit, an import, REST, WP-CLI, other). | `woocommerce_product/variation_before_set_stock`, `woocommerce_before_product_object_save`, `woocommerce_product/variation_set_stock`; asks `WooOrders` which order is changing stock. | `tests/phpunit/WooStockListenerTest.php` |
| `WooOrders` | `woocommerce` events for orders: status changes, orders made by staff, edits (with `WooOrderEdits`), refunds, trash, restore, deletion. No customer details. | `woocommerce_new_order`, `woocommerce_order_status_changed`, `woocommerce_order_refunded`, the order trash/untrash/delete hooks (and the post ones on the posts storage), the REST callback filters. | `tests/phpunit/WooOrdersListenerTest.php`, `tests/e2e/woocommerce-order-events.spec.ts` |
| `WooOrderEdits` | Created and hooked by `WooOrders`: the fields each order save changes (names only), one `edited` event per order per request, at `shutdown` before the recorder writes. | `woocommerce_before/after_order_object_save`, `woocommerce_before_order_item_object_save`, `woocommerce_before_delete_order_item`, `shutdown` (priority 1). | `tests/phpunit/WooOrdersListenerTest.php` |
| `WooOrderEvent` | Stateless: builds an order event (summary, `data`) for `WooOrders` and `WooOrderEdits` and passes it to the recorder. | None. | `tests/phpunit/WooOrdersListenerTest.php` |
