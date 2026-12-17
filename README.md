# BCCOHP Site Search (Typesense)

Indexes published Pages, News posts, Public Notifications and Media Library PDFs into a self-hosted
Typesense server, and provides the site search page. Replaces SearchWP and FacetWP.

## Local setup (Mac + Local)

1. Start Typesense (Docker Desktop):

   ```
   docker run -d --name typesense --restart unless-stopped -p 8108:8108 \
     -v "$HOME/typesense-data:/data" typesense/typesense:28.0 \
     --data-dir /data --api-key=bccohp-local-admin --enable-cors
   ```

   Check it: `curl http://localhost:8108/health` should print `{"ok":true}`.

2. Add to `wp-config.php` (above "That's all, stop editing!"):

   ```php
   define( 'BCCOHP_TS_HOST', 'localhost' );
   define( 'BCCOHP_TS_PORT', 8108 );
   define( 'BCCOHP_TS_PROTOCOL', 'http' );
   define( 'BCCOHP_TS_ADMIN_KEY', 'bccohp-local-admin' );
   ```

3. Activate **BCCOHP Site Search (Typesense)** in Plugins. This creates a **Search** page at `/search/`.

4. Go to **Tools → Site Search** and click **Rebuild index**.

5. Open `/search/`, or use any existing search box: `/?s=...` searches are sent to the new page.

## PDF text

Existing PDFs reuse the text SearchWP already extracted. New or replaced PDFs are read by `pdftotext` if the
server has it and allows `exec`; otherwise by the bundled PHP reader (smalot/pdfparser 2.13.1, LGPL-3.0, in
`vendor/pdfparser`), which needs only PHP's mbstring, zlib and iconv. Reading happens in a background WP-Cron job
a few seconds after upload; the PDF is searchable by title until then. Files over 20 MB
(`bccohp_search_pdf_max_bytes`) and scanned PDFs without a text layer stay title/caption-only.
`wp bccohp-search rebuild` reads PDFs inline.

## Preview mode (testing next to SearchWP)

New installs start in **Preview**: visitors see no change (SearchWP keeps handling the header box and `/?s=`),
while logged-in staff (`edit_posts`) can use `/search/`, see autocomplete, and use "Compare with current search"
to open the same search in SearchWP. The search page is `noindex` while in preview. Indexing and live sync run
either way. **Tools → Site Search → Go live** switches everyone over (or `define( 'BCCOHP_TS_LIVE', true );`).

## Production

Typesense runs on **Typesense Cloud** (Rocket.net can't host a Typesense server). Add to the live site's
`wp-config.php`, with the cluster hostname and Admin API key from the Typesense Cloud dashboard:

```php
define( 'BCCOHP_TS_HOST', 'xxxxxxxx-1.a1.typesense.net' );
define( 'BCCOHP_TS_PORT', 443 );
define( 'BCCOHP_TS_PROTOCOL', 'https' );
define( 'BCCOHP_TS_ADMIN_KEY', '…' );   // keep secret; never sent to browsers, never committed
```

A search-only key for browsers is created automatically on the first rebuild, and is tied to the server it was
created on (switching between local Docker and the cloud creates a fresh one).

Go-live checklist: install and activate → Tools → Site Search → Rebuild index → Synonyms & pinned results →
Import from SearchWP, check popular searches → test with staff in Preview → replace the header SearchWP form with
`[bccohp_search_box]` → Go live → deactivate SearchWP and FacetWP.

## What gets indexed

| Content | Rule |
|---|---|
| Pages, Posts, Public Notifications | Published, not password-protected, not set to noindex in Yoast |
| PDFs | PDFs in the Media Library with at least one **Search Category**. Untagged PDFs are left out (turn off with `add_filter( 'bccohp_search_require_pdf_category', '__return_false' );`) |
| Anything | Skipped if "Hide from site search" is ticked in its **Search** box |

Fields: title, summary, body/PDF text (first 60,000 characters), Search Categories, post categories (News),
Public Notification profession/college/action/location, date, and a boost (Normal/Higher/Highest/Lower).

## Keeping it in sync

Saving, trashing, deleting, re-tagging or replacing a file updates Typesense at the end of the request.
If Typesense is unreachable, the item is retried every 15 minutes (WP-Cron). A full rebuild builds a new
collection and switches the `bccohp_content` alias, so search keeps working while it runs.

## Search panel, autocomplete and the header search

**Search panel.** The plugin draws its own search panel (a dialog, full screen on phones), so it doesn't depend
on the theme's or Elementor's search toggle. When it opens with an empty box it shows the first 5 popular
searches. As you type it shows the typed keyword first (Enter goes to the full results page), then any popular
searches that complete it, then the best-matching results with an icon for the type (page, news, PDF, public
notification), the title in bold and a one-line excerpt. "See all N results" goes to the full search page.

It opens from any of these:

- `[bccohp_search_button label="Search"]` (add `icon_only="1"` for just the magnifier). It inherits the header's
  colour and font.
- Any link whose URL is `#search` or `#toggle-my-content` (the header's existing search-drawer link). Staff get
  the panel; visitors in Preview don't load the plugin's script, so the same link still opens the old drawer.
  Change the list with the `bccohp_search_open_links` filter.
- Any element with the class `bccohp-search-open` or the attribute `data-bccohp-search`.
- The `/` key, or Ctrl/Cmd+K. Turn these off with `add_filter( 'bccohp_search_shortcut', '__return_false' );`
- From JavaScript: `window.bccohpSearch.open()`.

In Preview mode, visitors get a plain link to the search page and the shortcuts do nothing.

**Dropdown on existing search boxes.** Every other search box on the site (`input[name="s"]`, and
`[bccohp_search_box placeholder="Search"]`) gets the same suggestions in a dropdown under the box. In Preview,
`[bccohp_search_box]` submits to the current WordPress/SearchWP search for visitors.

Both follow the WAI-ARIA combobox pattern: arrow keys move through suggestions, Enter opens one, Esc closes.
Without JavaScript the forms still submit to the search page.

Turn all of it off with `add_filter( 'bccohp_search_autocomplete', '__return_false' );`

## Search page start screen

Before anyone types, the search page shows a short prompt ("Type a keyword in the search box above…") and
**Popular searches** (buttons, chosen by staff). Change the prompt with `[bccohp_search intro="…"]` (empty hides it). With a filter but no search term, results are listed newest first and Sort offers Newest/Oldest
("Best match" appears once there's a search term). The empty header search box shows the same
popular searches.

## Synonyms and pinned results

**Tools → Site Search → Synonyms & pinned results.**

- **Popular searches**: one per line, up to 10. Choose them by hand; SearchWP's raw search log is mostly spam.

- **Synonyms**: "Same meaning" groups, or "One-way" (searching the first word also finds the others).
- **Pinned results**: for chosen searches, show items first (in order) and/or hide items. Optional start and
  end dates. Typesense applies a pin only to the exact searches listed, so list spelling variants as extra terms.
- **Import from SearchWP** copies SearchWP's custom result orders.

Changes apply immediately and are re-applied after every rebuild. Works with Typesense 28–29 (per-collection
synonyms/overrides) and 30+ (synonym and curation sets named `bccohp_content_synonyms` / `bccohp_content_curation`;
on 30+ a pin also fires for synonyms of its search terms).

## WP-CLI

```
wp bccohp-search status
wp bccohp-search rebuild
wp bccohp-search show <id>       # print the document for one item
wp bccohp-search sync <id>...
wp bccohp-search new-search-key
```

## Filters

`bccohp_search_post_types`, `bccohp_search_is_indexable`, `bccohp_search_document`,
`bccohp_search_excluded_ids`, `bccohp_search_synonyms`, `bccohp_search_type_labels`,
`bccohp_search_page_id`, `bccohp_search_redirect_core_search`, `bccohp_search_autocomplete`,
`bccohp_search_show_profession_filter`, `bccohp_search_type_ranks`, `bccohp_search_relevance_buckets`,
`bccohp_search_open_links`, `bccohp_search_shortcut`.

## Result order

For a keyword search, results are ordered by:
1. **Web pages before PDFs:** every page, news article and public notification comes before any PDF document
   (filter `bccohp_search_pdfs_last`). Inside each group, titles that are exactly the search come first, then
   titles containing all the search words.
2. **Relevance,** grouped into tiers (3 by default; filter `bccohp_search_relevance_buckets`).
3. **Rank:** the post's search priority, then web pages > news articles and public notifications > PDF documents (filter `bccohp_search_type_ranks`).

Pinned results always come first. With no search words, results are listed newest first.

## Updates and releases

Sites update from **GitHub Releases** on [Digital-Atlas/bccohp-search](https://github.com/Digital-Atlas/bccohp-search), the same way as da-clinic-suite. Install the release zip on a site once by hand. After that, updates appear under **Plugins** like any other plugin, with auto-updates if you turn them on.

The repo is public, so sites need no token. If it's ever made private again, each site needs a read-only GitHub token in wp-config.php (`define( 'BCCOHP_GITHUB_TOKEN', 'github_pat_…' );`, fine-grained, only this repository, **Contents: Read-only**). To stop a site checking for updates: `define( 'BCCOHP_DISABLE_UPDATES', true );`

**To release a new version:**
1. Make the change and test it on the Local site.
2. Bump the version in **both** places in `bccohp-search.php`: the `Version:` header and `BCCOHP_SEARCH_VERSION`.
3. Add an entry to `changelog.md`.
4. Commit, then tag and push:
   ```
   git commit -am "v1.2.1: short description"
   git tag v1.2.1
   git push && git push --tags
   ```
5. The **Release** GitHub Action checks that the tag matches the version, lints the PHP, builds `bccohp-search.zip` and publishes the release. Sites see the update within about 12 hours, or right away with **Check for updates** on the Plugins screen.

To build the zip by hand: `bin/build.sh` (writes `dist/bccohp-search.zip`).
