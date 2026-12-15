=== WPMelon Advanced Bulk Edit for WooCommerce ===
Contributors: wpmelon
Tags: bulk edit, product editor, product bulk edit, woocommerce products, inventory
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 1.8.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Bulk edit WooCommerce prices, stock, SKUs and variations in a fast Excel-like grid. Catalog Health finds missing prices, images and SKUs.

== Description ==

WooCommerce’s built-in product editor was not designed for bulk editing hundreds or thousands of WooCommerce products. Every price change, every stock update, every tiny fix means opening a product, scrolling, clicking, saving, and waiting for the page to reload.

**WPMelon Advanced Bulk Edit** replaces that workflow with a single spreadsheet-style grid. You filter to the products you care about, edit cells inline like in Excel or Google Sheets, and save everything at once.

https://www.youtube.com/watch?v=2htw38btGnw

It is built for people who manage their own catalog — shop owners, agencies, and freelancers who are tired of clicking through hundreds of product pages to update a price or fix a typo.

= Why another WooCommerce bulk product editor? =

This plugin takes a different approach — a fast, modern grid that lives inside your WordPress admin and talks directly to your WooCommerce data.

No rebuilding of your catalog on a third-party server. No syncing. Less waiting.

= What you get in the free version =

* **Spreadsheet grid** with inline editing — click a cell, type, move on
* **Variations inline** — expand any variable product and edit its variations as child rows, with the parent–child grouping preserved when you sort
* **Fill handle** — drag a cell down (or up) to copy its value to neighboring cells, Excel-style
* **Bulk operations** — apply percentage price adjustments, find-and-replace, text append and prepend, and bulk category and tag assignment to the selected rows or to every product matching your filters, with a preview of what will change before anything is saved
* **Wide field coverage** — prices, stock, SKUs, GTIN / UPC / EAN / ISBN, slugs, statuses, descriptions (with a visual editor), purchase notes, categories, tags, shipping class, tax status and tax class, menu order, upsells and cross-sells, product URL and button text for external products, and more
* **Saved views** — save filter sets and column layouts as named views for one-click recall, and share them between sites with view import/export
* **Filters** — filter by category (include or exclude), tags, product type, stock status, tax status, tax class, name, SKU and GTIN (with exact/contains match modes and CSV SKU lists), description, dates created, modified, on sale, or image uploaded, and more
* **Column management** — show, hide, reorder, resize, and pin columns; each user's layout is saved separately
* **Whole-catalog sorting** — sort any column and the entire catalog is ordered across pages, not just the products on the current page; numbers sort as numbers, empty values stay at the end, and variable products rank by their variations
* **Keyboard shortcuts** — navigate and edit without touching the mouse; arrow keys move between cells even while you are typing
* **Product operations** — duplicate and change status right from the grid
* **Image and gallery management** — set featured images and manage product galleries directly from the grid
* **CSV export** — export the current filtered view to CSV in one click, in the grid's sort order, with your choice of comma, semicolon, or tab delimiter, including large catalogs
* **Dark mode** — switch between light and dark themes
* **Fast loading** — virtualized rendering handles thousands of products without the browser choking, with a configurable page size
* **Custom stock statuses** — stock statuses added by other plugins show under their own names and can be set, filtered and bulk edited
* **Plays well with others** — products from third-party type plugins (such as YITH bundles or subscriptions) appear in the grid with their common fields editable, and an optional setting re-fires WordPress save hooks so sync and cache plugins stay in step

= Catalog Health =

Catalog Health (WooCommerce → Catalog Health, or the button in the toolbar) checks your catalog for the problems that quietly cost sales:

* **Prices** — missing regular price, a price of zero, a sale price not below the regular price, a sale that ended but the price was not reverted
* **Stock** — negative stock, stock managed but the quantity left empty
* **Product data** — missing SKU, duplicate SKU, no weight, no product image, only in the default category, empty description or short description
* **Variable products** — variable products without published variations

Each check shows how many products have the problem, and together they give your catalog a score from 0 to 100. Checks that do not fit your store can be muted.

* **Show products** opens the grid filtered to exactly the affected products. A chip above the grid names the check; close it and your previous filters come back.
* **Fix in bulk** opens Bulk Edit with a suggested fix (for example "Clear the sale price" or "Set a weight") for only the products that have the problem. You see a preview of every change before anything is saved, and the check is counted again afterwards.
* A **Dashboard widget** shows your score, the three problems that matter most and when the catalog was last checked.

Catalog Health only reads your catalog. It never changes a product on its own.

With Pro, Catalog Health adds **Feed readiness** checks for shopping feeds (missing GTIN, missing brand, long titles, small main images, variations with an "Any" attribute) with their own Feed readiness score, a check for images without alt text, a **weekly summary email** with your score and what changed, and **watched views** that count the products in your saved views.

= Connect an AI assistant (beta) =

Ask your own AI assistant, like Claude, about your products in plain words: "How many products in Garden have no image?" or "What do my summer products cost?". It looks them up in Bulk Edit and answers in seconds.

* **What it can do in the free version:** find and count products with the same filters as the grid, tell you which fields it can read, and report your Catalog Health score and top problems. It only reads.
* **How it connects:** turn it on under **Settings → AI agents**, install the free [MCP Adapter](https://wordpress.org/plugins/mcp-adapter/) plugin, then click **Connect Claude…**. It creates a separate password (an application password) for the WordPress user you pick and shows the two values to paste into Claude. Your site needs WordPress 6.9 or newer and HTTPS.
* **Safe by default:** it's off until you turn it on, your assistant can only do what its user can do, and Settings shows what it did lately. While the plugin is active, the password Connect Claude creates works only for Bulk Edit's AI agent tools, never for the rest of your site, and it stops working while the setting is off. Deleting it (or the plugin) removes the sign-in altogether.

With [Pro](https://wpmelon.com/bulk-edit/), your assistant can also change products: it shows you a preview of every change first, saves only what you approve, and every change can be undone in Operation History.

Step-by-step guide: [Connect Claude to your store](https://wpmelon.com/docs/bulk-edit/how-to/connect-claude-to-woocommerce/).

= Built on proper WooCommerce APIs =

All edits go through WooCommerce's own CRUD layer — the same code paths the core admin uses. That means hooks fire correctly, caches are invalidated, and no database is touched directly except where documented and safe. Your other plugins (tax, shipping, reviews, SEO) continue to work normally.

= Variable products are first-class =

Variable products and their variations are treated as related rows in the grid, not as a popup or a separate screen. Expand a parent, see its variations, edit them inline, save. Sorting the grid preserves the parent–child hierarchy instead of scattering variations away from their parents.

= Pro version =

If you need more — paste from Excel/Google Sheets, Edit all selected (one cell edit applied to every selected product), saved Bulk Edit presets, Operation History to undo saved edits (bulk edits on all matching products included, with before / after previews), regex find-and-replace, price rounding, custom and ACF meta field editing (ACF WYSIWYG fields included, with the visual editor), custom product attributes (add, rename, delete and edit them in the grid), custom taxonomies, bulk variation creation, variation attribute editing, WPML support, Catalog Health feed readiness checks, a weekly Catalog Health email and watched views, fine-grained selection tools for the current grid page, and more — there is a paid Pro version available at [wpmelon.com](https://wpmelon.com/bulk-edit/).

The free version is genuinely useful on its own. Pro is for stores that need more advanced bulk-editing workflows or fields the free version doesn’t touch.

= Requirements =

* WordPress 6.0+
* WooCommerce 10.0+
* PHP 8.0+
* AI assistant connection (beta): WordPress 6.9+, HTTPS and the free MCP Adapter plugin

== External services ==

This plugin connects to one external service, and only when you ask it to.

**WPMelon Support Desk (helpdesk.wpmelon.com).** The Bulk Edit screen has a "Send feedback" button (the megaphone). When you write a message and click Send, your site sends it to `https://helpdesk.wpmelon.com/api/plugin-feedback` so the developer can read it. It sends: your message, the email address in the form (optional, for a reply; you can clear it), the plugin's name, version and edition (free or Pro), and, only if you tick "Include technical details", the site address, the WordPress, WooCommerce and PHP versions, the site language, the active theme's name and version, whether it is a multisite, the names and versions of active plugins, the grid's visible column names and the names of the filters in use (never their values). You can see exactly what will be sent before you send it. Nothing is sent when you open the window, and no product, order or customer data is ever sent. The service is provided by WPMelon: [terms](https://wpmelon.com/terms/), [privacy policy](https://wpmelon.com/privacy-policy/).

== Installation ==

1. In your WordPress admin, go to **Plugins → Add New**.
2. Search for "WPMelon Advanced Bulk Edit for WooCommerce".
3. Click **Install Now**, then **Activate**.
4. Go to **WooCommerce → Bulk Edit** to open the grid.

Or install manually:

1. Download the plugin ZIP from WordPress.org.
2. Go to **Plugins → Add New → Upload Plugin** and upload the ZIP.
3. Activate the plugin.
4. Go to **WooCommerce → Bulk Edit**.

== Frequently Asked Questions ==

= Does this plugin modify my database directly? =

No. All edits go through WooCommerce's standard CRUD API, so your data is handled the same way the core WooCommerce admin handles it. Hooks fire, caches are invalidated, and anything your other plugins do on product save continues to work.

= Will it work with my theme? =

Yes. The plugin runs inside the WordPress admin, so your front-end theme is not involved. It only loads its interface inside the WordPress admin and does not enqueue front-end assets.

= Does it work with variable products and variations? =

Yes. Variations appear as child rows under their parent product. You can edit variation prices, stock, SKUs, and other fields inline, the same way you edit simple products. Sorting preserves the parent–child grouping.

= How many products can it handle? =

The grid is virtualized, so it renders only the rows currently visible. In practice, stores with tens of thousands of products work fine on normal hosting. If you hit a performance wall, filter down to the subset you actually need — the grid works on whatever the filters return.

= Can I undo changes? =

Edits are staged as pending changes in the grid before you save, so you can undo them or discard them entirely while they're unsaved. Once saved, the free version can't undo them — keep a backup, as you would with any bulk operation. The Pro version adds Operation History, which records each save so you can review and restore previous field values (see below).

= Does Catalog Health change my products? =

No. Catalog Health only reads and counts. Every fix is a bulk edit: you see a preview of the changes and confirm them before anything is saved, and only the products that have the problem are changed.

= Is my data sent anywhere when I connect an AI assistant? =

The plugin itself sends nothing to us or anyone else for this. When you connect an assistant such as Claude, the assistant signs in to your site and reads the product details it needs to answer you, and what it reads goes to the AI company you use (Anthropic for Claude), under that company's terms. Nothing is shared until you turn the connection on and connect an assistant, and you can switch it off at any time.

= Can the AI assistant change my products without asking? =

Not in the free version: there it only reads. With Pro, it can change products, but it always shows you a preview first and changes nothing until you say yes. Every change is recorded in Operation History as "AI agent" and can be undone.

= Do I need Pro to connect an AI assistant? =

No. The connection and the read-only tools (finding and counting products, the fields it can read, Catalog Health) are free. Changing products through your assistant needs Pro.

= I moved from the free version to Pro. Do I connect my AI assistant again? =

Only if you delete the free plugin. Deleting it also removes the password Connect Claude made and switches AI agents off. If you delete the free plugin after installing Pro, turn the setting back on and connect again.

= Is there a Pro version? =

Yes. Pro adds paste from Excel/Google Sheets, Operation History to undo saved edits, regex find-and-replace, price rounding, custom and ACF meta field editing (ACF WYSIWYG included), custom product attributes, custom taxonomies, bulk variation creation, variation attribute editing, WPML support, Catalog Health feed readiness checks, a weekly Catalog Health email and watched views, fine-grained selection tools for the current grid page, and more. It's available at [wpmelon.com](https://wpmelon.com/bulk-edit/). The free version is a complete, standalone tool — Pro extends it, it doesn't gate it.

= What does Operation History store? (Pro) =

Operation History is a Pro feature, off by default. When you turn it on, each bulk save is recorded locally so you can review it later and restore previous field values. Each record stores the before and after values of the fields that save changed, the product and variation IDs involved, the user who made the change, and timestamps. The data lives in custom database tables on your own site and is never sent off-site. Records are kept for 30 days by default (configurable) and pruned automatically. You can turn recording on or off, clear the history at any time, and optionally have all history data removed when you uninstall Pro. The free version records nothing and creates no history tables.

= Does it support custom post types? =

The plugin targets WooCommerce products (including variations) specifically. Other post types are not supported.

= Does it support ACF? =

ACF field editing is a Pro feature. The free version edits WooCommerce core fields.

= Does it talk to external servers? =

Only when you send feedback. The plugin runs inside your WordPress site and sends nothing on its own. The one exception is the "Send feedback" window: when you click Send, your message (and the technical details, if you tick them) goes to WPMelon's support desk. See "External services" above. If you connect an AI assistant (beta, off by default), the assistant connects to your site and reads what it needs; the plugin itself calls no outside server for that.

= What happens if I deactivate the plugin? =

Nothing. No data is lost, no cleanup is needed. The plugin only reads and writes WooCommerce product data through standard APIs; deactivating removes the bulk-edit UI and nothing else.

== Screenshots ==

1. The main grid with inline editing — click any cell to edit, drag the fill handle to apply values to neighbors.
2. A variable product expanded to show its variations as child rows.
3. Filter panel with category, product type, stock status, and text filters.
4. Column management — show, hide, reorder, and pin columns per user.
5. Dark mode enabled.
6. Bulk edit — decrease prices by a percentage across a multi-product selection, previewed in the grid before saving.
7. Catalog Health — a catalog score, each check with its count, Show products and Fix in bulk.

== Changelog ==

= 1.8.0 =
* New (Beta): connect your own AI assistant, like Claude, to Bulk Edit and ask in plain words to find products, count them or check your catalog's health. Changing products this way needs Pro. Turn it on under Settings → AI agents, install the free MCP Adapter plugin, and click "Connect Claude…": it creates a separate password for the user you pick (a search box helps when you have more than 50) and shows the two values to paste into Claude. Settings also lists what your assistant did lately. It needs WordPress 6.9 or newer and HTTPS. It's off until you turn it on, your assistant can only do what its user can do, and nothing is sent to us. While Bulk Edit is active, the password works only for its AI agent tools, never for the rest of your site, and it stops working when you turn AI agents off. Deleting the plugin removes it.
* After your third saved bulk edit, the plugin asks once whether you'd leave a review on WordPress.org. You can leave one, be reminded in two weeks, or turn the question off for good, and a link takes you to us if something isn't working.
* New "Send feedback" button (the megaphone, next to Help): write a message, optionally add your email for a reply and the technical details of your setup, see exactly what will be sent, and send it straight to the developer. The review notice's "Tell us" link opens the same window.
* When a new regular price is not above a product's sale price, WooCommerce removes the sale price on save. Bulk Edit now tells you: the "All matching products" preview says how many products will lose their sale price before you save (in Pro, Paste from Excel and the AI assistant's preview too), and a notice after a save in the grid gives the count. In Pro, Operation History also records the removed sale price, so Undo brings back the regular and the sale price together.
* An application password (the kind other apps use to sign in to your site) can no longer change products the way the Bulk Edit screen does: saving edits, running bulk edits, or creating, duplicating, trashing and deleting products. In Pro that includes creating variations and restoring from Operation History. Working on the Bulk Edit screen itself is unchanged.

= 1.7.0 =
* Added Tax Status and Tax Class columns. Change them in the grid, in Bulk Edit (including All matching products), sort the whole catalogue by them, and export them to CSV. Variations can be set to their own tax class, Standard, or Same as parent, as in WooCommerce's product editor.
* Added Tax Status and Tax Class filters to the Filters panel. Narrow the grid to, say, everything on Reduced rate or everything not taxable, then edit, export or bulk-edit just those products. With variations included, a variation set to Same as parent matches its parent's class, and Same as parent is a choice of its own. Saved views keep both filters.
* Added a Grid Height option to the settings menu. Choose Tall or Full to keep a taller product grid when the Filters or Bulk Edit panel is open; the page scrolls when it doesn't fit.
* Press Enter on a Description, Short Description or Purchase Note cell to open its editor from the keyboard.
* Stock statuses added by other plugins or custom code can now be set, filtered and bulk edited, and the grid shows each status under WooCommerce's own name.
* The Filters panel stays the way you left it. Leave it open and it is open again the next time you load the Bulk Edit page, and switching to another view no longer closes it.
* Permanently deleting up to 5 variations or simple products no longer asks you to type DELETE. Larger deletes, and any delete that includes a variable product, still do.
* The close button (×) in dialogs is easier to see, especially in dark mode.
* Product titles in the grid now use the full width of the Title column. The edit, view and select-variations icons appear over the end of the title when you hover a row, instead of always taking space.
* A product you create or duplicate in the grid no longer disappears when your filters or sort would hide it. It stays at the top, selected, until you change the filters, sort or page.
* Fixed the grid failing with only "Failed to load products" on pages with many variations. Pages are now built in smaller steps, so much larger pages load on the same server, and a page that is still too large for the server's memory says so and suggests a number of products per page that fits.
* Fixed sorting by Stock Qty, Backorders, Weight, Length, Width, Height, Sale price, the sale dates, Manage stock, Cost of goods, Shipping Class, Tax Class or Image uploaded taking many minutes, and slowing down the whole site, on stores whose database server is MariaDB.
* Fixed a slow sort or filter keeping the database busy for many minutes after the grid had already given up, which could slow down the whole site. The grid now stops waiting after 20 seconds, and the grid, the CSV export and Bulk Edit's "All matching products" tell you it took too long instead of showing no products.
* Fixed the warning after saving a description or purchase note with removed HTML on WordPress 7.2: it now names every removed element (a script, iframe or style block) instead of stopping at a vague "HTML changed by the WordPress content filter".
* Fixed product images in the grid's image column sitting at the top of the row instead of being centred.
* Fixed saved column layouts resetting on stores with more than 100 columns. The limit is now 300.

= 1.6.0 =
* Added Catalog Health (WooCommerce → Catalog Health, or the toolbar): it checks your catalog for common problems (missing prices, negative stock, missing images, SKUs or weights, duplicate SKUs, sales that ended without the price going back, and more), gives it a score from 0 to 100, and shows the affected products in the grid with one click. Checks that do not fit your store can be muted.
* "Fix in bulk" on a Catalog Health check opens Bulk Edit with a suggested fix for the products that have the problem. Only those rows change, the preview shows what will change before you apply it, and the check is counted again afterwards.
* A Catalog Health widget on the WordPress Dashboard shows your score, the three problems that matter most and when the catalog was last checked.
* The Title filter has a match dropdown like the SKU filter: Contains, Is exactly, Does not contain, Starts with and Ends with.
* The Export dialog reopens as you last used it, with a Reset link back to the grid's columns.
* Keyboard shortcuts for the main tools: Alt+F shows or hides Filters and Alt+B shows or hides Bulk Edit (⌥F and ⌥B on Mac).
* Permanently deleting products shows live progress and can be cancelled partway, the confirm word DELETE works in any case, and deleting more than 500 products at once no longer fails.
* Added a "Check our other plugins" page, linked from the Settings menu in the toolbar.
* Fixed the grid shrinking to a sliver on short screens with the Filters and Bulk Edit panels open: the page now scrolls instead.
* Fixed cell popups and menus staying detached from their cell when the page scrolls, and keyboard shortcuts acting behind an open menu, cell popup or dialog.
* Fixed a price filter with 0 as its minimum or maximum showing every variation of a matching variable product.

= 1.5.0 =
* Bulk Edit can now edit every product that matches your filters, across all pages: Preview changes shows what will change and what is skipped and why before anything is saved. The save runs in the background, skips products that changed after the preview, and can be resumed for 7 days if it stops.
* Added a GTIN, UPC, EAN, or ISBN filter with the same match modes as the SKU filter, covering products and their variations.
* Added a Purchase Note column: edit it in the HTML / Visual editor, bulk edit it with Set, Prepend, Append, Find & Replace or Clear, and export it to CSV with its links intact.
* The visual description editor has an Add image button that inserts an image from the media library at the cursor.
* Bulk Edit has a "Change settings only" operation for attributes, to set "Visible on product page" and "Used for variations" without changing their terms.
* New settings: keep products selected after saving (on by default), and choose whether duplicated products get a SKU based on the original or none.
* Added a Help menu to the toolbar with step-by-step tutorials, docs & support and the keyboard shortcuts list.
* The Save button now stays in one place in the toolbar, the toolbar wraps on narrow windows and swipes sideways on phones, and every control around the grid has the same compact height.
* Stock Status can no longer be edited where WooCommerce sets it automatically (Manage stock on, variable products, variations using their parent's stock, external products). The cell explains why, instead of saving a change WooCommerce quietly undoes.
* Fixed the product grid not loading on sites that use Plain permalinks.
* Fixed scheduled sales ending a day early: Sale Date To now keeps the sale running until the end of that day, as in WooCommerce's product editor.
* Prices are now read and saved in the store's base currency when a currency switcher (such as FOX) or a pricing plugin changes the prices visitors see.
* Bulk Edit "Set to" on Slug now works on one product at a time instead of numbering every product after the first.
* The SKU, GTIN and description filters with "Include Variations" load faster on large catalogs.
* Fixed the gallery editor opening empty for products whose stored gallery has gaps or repeated images, attribute pickers saying "Search tags...", and Bulk Edit error messages widening the panel.
* Term pickers now put the cursor in their search field when they open, the Edit mode button is now called Edit all selected, and a short line under the grid invites you to rate the plugin on WordPress.org.
* The Upgrade to Pro dialog shows the Black Friday 2026 offer, with a notice on the Bulk Edit screen you can dismiss while the deal runs (November 10–30).

= 1.4.0 =
* Added a visual editor for Description and Short Description, with Visual and HTML tabs. Format text, lists, headings, links and alignment without touching HTML; tables, embedded videos and other advanced HTML are kept exactly as they are.
* Added a GTIN column for WooCommerce's GTIN, UPC, EAN, or ISBN field on products and variations: edit it inline or in Bulk Edit, sort by it, and export it. Values WooCommerce would reject, such as a GTIN another product already uses, are flagged on the cell.
* The Category filter can now exclude categories with "Is none of". CSV export and saved views keep the choice.
* Sorting now takes variations into account: a variable product ranks by the lowest or highest value across its variations, and the variations under each product follow the same order, including in CSV exports.
* Duplicated products now behave like WooCommerce's own Duplicate: copies get a unique SKU based on the original (ABC-1, ABC-2), start with no reviews, skip fields other plugins mark as "don't copy", and no longer copy the GTIN. Duplicating a variable product many times is much faster.
* Pages with "Include variations" on load faster, especially with the Stock filter, and the "Across all pages" count loads separately.
* Fixed the grid showing values from before a save on sites where LiteSpeed Cache or another page cache stored the plugin's responses.
* Fixed ascending sorts failing with "The response is not a valid JSON response" on sites where another plugin redirects requests containing an `order` parameter, and price sorts taking minutes right after a large import.
* Fixed embedded videos, iframes and other HTML being removed from descriptions when an administrator saved them, and description cells showing codes such as `&nbsp;`.
* Fixed category pickers checking every subcategory when you check a parent. Alt+click (Option+click on a Mac) now checks a category together with its subcategories.
* Fixed attributes with non-Latin names (for example "Цвет") showing no value in the grid, in variation names and in CSV exports.
* Fixed the Stock and Stock quantity filters with "Include variations" hiding matching variations or showing products that don't match.
* Fixed filtered CSV exports ignoring the ID and Description filters, and exported attribute headers not matching the grid.
* Fixed the grid's filters leaking into product queries run by other plugins while the grid loads.
* Pressing Esc to close a popover or dialog no longer deselects your rows, and reopening a category, tag or attribute cell without changes no longer discards its unsaved edit.
* Bulk Edit no longer marks products as edited when an operation leaves their value unchanged, and Cost of Goods edits now warn instead of silently doing nothing when WooCommerce's Cost of Goods feature is off.
* Fixed variations without their own SKU showing the parent's SKU, new categories being merged into a same-named category under a different parent, and saved views losing backslashes in filter values.
* Users without permission to manage products no longer see the plugin's sortable column names in REST API error messages.

= 1.3.0 =
* Sorting any column now orders your entire catalog across every page, instead of only re-ordering the products on the current page. Price, stock and dimension columns sort numerically (1001 no longer appears before 11), Regular price ranks products by the price customers actually pay, and products with no value in the sorted column stay at the end whichever direction you sort.
* Added the product Slug (permalink) field. Show the Slug column from the column picker, edit slugs inline or with the bulk-edit panel, and include them in CSV exports. Slugs that would be too long or left empty are rejected with a clear error instead of being silently changed by WordPress.
* CSV export now lets you choose the field delimiter — comma, semicolon, or tab — and remembers your choice. Exported files follow the grid's sort order.
* While editing a cell, the ↓ and ↑ arrow keys now save the value and move to the cell below or above, spreadsheet-style.
* Flat-price YITH Product Bundles can now be edited like other products: prices, sale dates, stock, shipping class and other standard fields, inline and in Bulk Edit.
* Category, tag and attribute pickers now have "Checked / Show all" and All / None shortcuts, and the Bulk Edit field picker can be driven entirely from the keyboard.
* Variation rows now show each attribute value after the parent name — e.g. "Fitness Tank (Blue)(L)" — in the grid and in CSV exports.
* Saving large batches is faster, applying bulk edits shows a busy indicator, and filtering with "Include variations" on catalogs with many variations loads noticeably lighter.
* Stock quantities with decimals are now flagged in the grid and in Bulk Edit when WooCommerce will store them as whole numbers.
* Deleting a saved view now asks for confirmation in a dialog, and error notices show the message returned by the server instead of a generic error.
* Fixed the attribute, backorders and manage-stock filters showing every variation of a matching product instead of only the variations that match when "Include variations" is on.
* Fixed attribute filters with non-Latin names (for example "Цвет") being silently ignored.
* Fixed variation names showing a raw "&#8211;" code when the product title contains a dash.
* Fixed the Product URL filter leaking into product queries run by other plugins during the same request.
* Fixed the Title and SKU filter boxes cutting off longer search terms; they now grow to fit.
* Fixed horizontal scrollbars in the Views menu and the Export popover, and dialogs opening partly off-screen under conflicting admin styles.
* A save that fails part-way now verifies which changes actually reached the server before offering a retry, so nothing is saved twice.

= 1.2.0 =
* Added Cost of Goods (COGS) as an editable product column when WooCommerce's Cost of Goods Sold feature is enabled. Edit it inline or with the bulk-edit panel, filter products by a Cost of Goods range, and include it in CSV exports.
* Added a Published on column — show it in the grid, edit its full date and time inline, and bulk-edit it — plus a read-only Modified on column. Both are available in CSV export.
* Products with a future Published on date now appear in the grid as "Scheduled" (and can be filtered by that status) instead of being hidden from the default view.
* The Title filter now matches all words by default, with a choice of how multi-word searches behave. When you type two or more words, a mode dropdown appears: "All words" (the default) finds titles containing every word in any order, "Any word" matches titles containing at least one word, and "Exact phrase" matches the words exactly as typed.
* You can now include product attribute columns (such as Color or Size) in the CSV export. Open the Export dialog and tick the attribute columns you want — each cell lists the product's terms separated by " | ".
* Your column layout and filters are now remembered automatically across page reloads and navigation — no need to save a view first. If you have a default view, it's still applied on load; otherwise your last working layout is restored.
* Added a Default view at the top of the Views menu that resets your columns and filters to their defaults in one click. The old per-view "Set as default" star is retired — your working layout now persists on its own, and any existing default view is still applied on load.
* Switching views (or to Default) with unsaved column or filter changes now asks whether to Save, Disregard, or Cancel, so a modified layout isn't lost by accident. On the Default view the prompt lets you name and save the changes as a new view before switching.
* The Views button now shows "· Modified" when your columns or filters differ from the selected view (or the Default). Use Update to save the changes back to the view, or Revert to discard them; on the Default view, "Save as new view" lets you keep them as a brand-new view.
* Added Menu order as a product column. View it in the grid, edit it inline or with the bulk-edit panel, filter products by a menu order range, sort the whole catalog by menu order, and include it in CSV exports.
* Added Upsells and Cross-sells as editable product columns. Pick linked products from a searchable modal (by title, SKU, GTIN, or product ID), reorder them — WooCommerce shows them in the order you set — and bulk-edit them across a selection with Replace all, Add, or Remove. Both columns are available in CSV export. Links pointing at deleted products are shown as a warning rather than silently discarded, so you decide when to remove them, and a link to a draft or disabled product is flagged so you know it won't appear on your storefront. Cross-sells are editable on simple and variable products only, matching WooCommerce, which hides the field on grouped and external products because cross-sells are promoted in the cart.
* More products-per-page choices (250, 500 and 1000), plus a "Custom…" option for any page size up to 10,000. Your page size is now saved as part of your views, so it comes back with a saved view and survives a reload.
* Added Sale From and Sale To date-range filters. Variable products are included when one of their variations matches the sale schedule you filtered for, and only the matching variations are shown.
* Added a Tags filter. Pick one or more product tags to narrow the grid to products carrying any of them; it combines with all other filters and applies to CSV exports too.
* Added the Button text field for External/Affiliate products. View and edit the add-to-cart button label inline, change it with the bulk-edit panel (set, prepend, append, find & replace, clear), and include it in CSV exports.
* Added an "Image uploaded" filter and grid/CSV column showing when each product's featured image was uploaded. Filter by a date range to find products whose images changed since a given date — useful when syncing images between sites. Variations are matched on their own images, and the column is available in the column picker and CSV exports.
* Export any saved grid view as a JSON file or copyable text, and import a view exported from another account or site.
* Added support for third-party product types. WooCommerce Product Bundles products now appear in the grid with full inline and bulk editing (prices, stock, categories, images, and more), and other plugin-registered types (subscriptions, composites, etc.) show up with a safe set of editable fields. The Type filter and the grid's type badges show every registered product type under its own plugin-provided name. Variable-style third-party products (such as variable subscriptions) expand to show their variations, just like native variable products.
* Added a "Refresh list after saving" setting. Turn it off to keep edited products visible in the grid after saving — even when they no longer match the active filters — until you reload the list.
* Added a Product URL column for External/Affiliate products — show it in the grid, edit it inline and in bulk (including find & replace for affiliate domain migrations), and export it to CSV. A new Product URL filter finds products by their link, with contains, does not contain, starts with, ends with, is empty and is not empty modes.
* The SKU filter now has a match-mode dropdown: Contains, Is exactly, Does not contain, Starts with, and Ends with. Comma-separate several SKUs to match any of them under the chosen mode (or none of them, for "Does not contain"), up to 200 values. The dropdown starts on Auto, which keeps the original behavior — a single SKU is a partial match, comma-separated SKUs are exact matches — so existing saved views and searches are unchanged. Also fixed: searching for the SKU "0" now filters products correctly instead of being ignored.
* Added a compatibility setting that triggers the standard WordPress save hooks after each save, so sync and integration plugins detect changes made in the editor. Find it under "Notify other plugins of changes" in Settings — it is off by default, and the info button beside it lists exactly which hooks are fired.
* Added Shipping class as a product column. View it in the grid, edit it inline or with the bulk-edit panel — including a "Same as parent" option on variations — filter products by shipping class, and include it in CSV exports.
* Renamed the Created product filter to Published on to align with WordPress/WooCommerce publishing terminology, and renamed Modified to Modified on for consistency.
* The Published on, Modified on, Sale from, and Sale to filters now appear in the filter panel only when their columns are shown in the grid, like the other filters. A date filter that has a value set stays visible even when its column is hidden.
* Updated the Pro upgrade dialog with the latest Pro features (undo & rollback, paste from Excel, WPML support) and current early-bird pricing for annual and lifetime licenses.
* Fixed searching by a variation's SKU returning no results. When variations are shown in the grid, a SKU search now matches variation SKUs and displays the matching variation under its parent. Searching a product's own SKU keeps all of its variations visible.
* Fixed bulk-edit searches and saves failing after the page was left open for a long time. The page now refreshes its security token automatically, and shows a clear "session expired or permissions changed — reload" message in the rare case it can't recover.
* Fixed several Default-view and layout issues: selecting Default now restores columns you had hidden back to their factory visibility; deleting the view you're currently on returns you to Default and flags the layout as modified when it differs, instead of leaving a stale layout mislabeled as clean; and switching views no longer shows columns from your previous layout when "auto-load products" is turned off.
* Fixed the Views "· Modified" indicator disappearing when you chose "Update with current state" on a view other than the one currently selected.
* Fixed the Views "· Modified" indicator misbehaving: reverting a column change now clears it (previously it could stay stuck on), and re-selecting the same categories or filters in a different order no longer flags the layout as modified.
* Fixed the selected view being lost after a page reload — the active view is now correctly remembered instead of quietly reverting to Default on the next load.
* Fixed saving a new view before the product grid has loaded (with auto-load off) storing an empty column layout — a new view now captures your current columns in that case.
* Fixed column layout changes being silently discarded when updating a view while product auto-loading is turned off — the view now saves your columns, and the layout no longer keeps showing as modified afterward.
* Cancelling a bulk save (or restore) while a batch was mid-request no longer reports that in-progress batch as a failed save. For saves, the items in it are now shown as not attempted.
* Deleting the plugin now removes its settings and per-user interface preferences from the database, instead of leaving them behind.
* Clicking Stop during a save now cancels the in-progress request immediately, instead of only skipping the batches that hadn't started yet. Rows that still finished saving on the server are reconciled afterward, so they no longer linger as unsaved.
* Pressing Stop during a save no longer hides a real login or permission failure. If your session expired or your permissions changed mid-save, you now get the reload prompt instead of a misleading "save stopped" message, so you know the remaining products weren't saved and why.
* Save-stopped notifications are now translatable. The messages shown when you stop a save part-way through — including the counts of what was saved, what's still pending, and any per-product errors — now appear in your site's language.
* When a save (or a Pro Operation History restore) is rejected because you are no longer authenticated and the site replies with an HTTP 401 error (e.g. Application Passwords or an authentication plugin), the session-expired warning now appears — including when Stop was pressed mid-operation — instead of the failure looking like a cancelled run. Rejected save/restore requests also now show the actual server error message instead of the generic "Unknown server error" text, which is now translatable.
* Turning off "Manage stock" now discards any staged Stock quantity / Backorders edits for that product no matter how the change is made — inline edit, fill handle, bulk edit, or paste — so stale stock values can no longer be saved once stock management is switched off.
* Fixed an error thrown when clicking "Clear all filters" on the "No products match your filters" screen.
* Switching to another app or browser tab while editing a cell no longer closes the editor. When you come back, the cell is still in edit mode with the cursor where you left it — you can keep typing, or paste a copied value straight into the cell.
* Enter-to-edit-the-next-row and the variation Select/Deselect buttons no longer stop working after a load error, an empty filter result, or when auto-loading is disabled.
* Fixed a Cost of Goods filter issue where a product that had been converted from variable to simple could wrongly appear in the filtered results when a leftover hidden variation matched the filter.
* Fixed the Menu order filter, SKU search, and Description search wrongly including a product that had been converted from variable to simple when a leftover hidden variation matched the filter.
* Fixed date picker calendar popups following the operating system's light/dark theme instead of the plugin's selected theme.
* Fixed toggling "Include Variations" reverting the grid's column layout (hidden columns, widths, pinning) to an older state and incorrectly marking the loaded view as "Modified". Also fixed Settings → "Reset layout" not restoring the default column visibility (previously hidden columns could stay hidden after a reset).
* Fixed CSV exports failing on large product sets with many columns selected. The file is now built page by page and caches are released as it goes, so the export uses far less server memory. When an export does fail, the error now names the cause and status (for example "Export failed (500): …") instead of a generic "Export failed".

= Older versions =
See the [changelog on wpmelon.com](https://wpmelon.com/bulk-edit/changelog/) (it also lists the Pro changes).

== Upgrade Notice ==

= 1.8.0 =
Connect an AI assistant like Claude and ask about your products in plain words (beta, off by default), a warning when WooCommerce will remove sale prices, a Send feedback button, and tighter limits on what application passwords can change.

= 1.7.0 =
Tax status and tax class columns and filters, custom stock statuses, a Grid Height option, faster sorting on MariaDB, and large pages that load instead of failing.

= 1.6.0 =
Catalog Health: a catalog score, 14 checks with Show products and Fix in bulk (previewed before saving), and a Dashboard widget. Title filter match modes, Alt+F / Alt+B shortcuts, and fixes.

= 1.5.0 =
Bulk Edit on every product matching your filters with a preview, GTIN filter, Purchase Note column, Help menu, Stock Status lock where WooCommerce sets it, Plain permalinks fix, and many fixes.

= 1.4.0 =
Visual description editor, GTIN column, Category "Is none of" filter, variation-aware sorting, WooCommerce-style duplicates, page-cache fixes, and many fixes.

= 1.3.0 =
Whole-catalog sorting on every column, product Slug editing, CSV delimiter choice and grid-order export, arrow-key navigation while editing, YITH bundle support, and many fixes.

= 1.2.0 =
Major feature release: upsells/cross-sells, shipping class, product URL and button text editing, tags and sale-date filters, view import/export, SKU match modes, third-party product types, and many fixes.

= 1.0.0 =
Initial release.