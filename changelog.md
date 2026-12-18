# BCCOHP Site Search — Changelog

**Current Version:** 1.4.2

---

### [v1.4.2] - Pinning help
* The pin and hide pickers say "Paste the page address or ID", with a note that searching by title may not be reliable.

### [v1.4.1] - Easier pinning
* The pinned-results picker finds a page by its address (paste the URL) as well as by title or ID.
* Its title search lists pages, news and notices before PDFs, so a page isn't crowded out by PDFs with similar names, and is no longer affected by other search plugins.

### [v1.4.0] - Client feedback round (Dec 18)
* **Word forms match (stemming):** contact/contacts, standard/standards, dentist/dentists now find each other. **Needs a rebuild.**
* **Newest/Oldest first with a search term:** items with the words in their title come first, then in their summary, each in date order, then everything else. Recent pages that only mention the words no longer crowd out the ones about them.
* **Type filter A–Z.**
* **Public Registry:** "Looking for an oral health professional? Search public registry" under the search box (replaces the 1.3.4 link beside it) and as a bar at the bottom of the search panel. Change with the `bccohp_search_registry` filter, or `registry_url` / `registry_text` / `registry_label` on `[bccohp_search]`.
* **Restyle in BCCOHP colours:** filter options in a charcoal panel with a slate header and Clear all, larger results count, bolder result titles with an arrow and the page address under them, rounded sort menu.
* **Fix:** stray "a. b. c." markers before topic labels (theme list styling).

### [v1.3.4] - Public Registry link
* "Search Public Registry →" link beside the search box on the search page, to https://apps.oralhealthbc.ca/apps/public-register/. Below the box on phones. Change or hide it with the `[bccohp_search]` attributes `registry_url` and `registry_label` (`registry_url=""` hides it).

### [v1.3.3] - Web pages always before PDFs
* Every web page result (pages, news, public notifications) now comes before any PDF, however well the PDF matches. PDFs are often embedded in pages and aren't meant to be read on their own. Inside each group, title matches still come first. Filter `bccohp_search_pdfs_last` (return false) restores mixed ranking.

### [v1.3.2] - Title matches first
* Results whose title is exactly the search come first, then titles containing all the search words, then everything else. Within each group, relevance tiers and web pages > news and notices > PDFs still apply. Fixes "duty to report" showing the "Duty to report" page second.
* Search priority is folded into the `type_rank` sort field (Typesense allows only 3 sort fields). No rebuild needed for the title fix; priority changes apply from the next rebuild.

### [v1.3.1] - Only tagged PDFs
* PDFs are indexed only when they have at least one Search Category. Untagged PDFs are left out, and removed from search when their last category is removed. Turn off with the `bccohp_search_require_pdf_category` filter.
* **Needs a rebuild** to remove untagged PDFs that are already in the index.

### [v1.3.0] - Type labels, topic order, web pages first
* **Type labels:** Page → Web page, News → News Article, PDF → PDF Document (filter: `bccohp_search_type_labels`).
* **Topic filter** is alphabetical.
* **Web pages first, PDFs last:** keyword results are grouped into relevance tiers (3 by default), and within each tier web pages come first, then news and public notifications, then PDFs. Pinned results and per-post priority still come first. Filters: `bccohp_search_type_ranks`, and `bccohp_search_relevance_buckets` (1 = type always wins).
* **Needs a rebuild** (Tools → Site Search or `wp bccohp-search rebuild`). Until then the old labels and order stay.

### [v1.2.0] - Updates from GitHub Releases
* Sites now see new versions under **Plugins** and can update in one click, like da-clinic-suite. Releases are built by a GitHub Action when a `v*` tag is pushed.
* The repo is public, so no token is needed. `BCCOHP_DISABLE_UPDATES` opts a site out.
* Plugin author is now Leap Creative Group.

### [v1.1.2] - Preview keeps the old header search for visitors
* The search panel also opens from the header's `#toggle-my-content` link, for staff only. Visitors in Preview still get the old search drawer.
* `[bccohp_search_box]` submits to the current WordPress/SearchWP search (`?s=`) for visitors in Preview.
* Tools → Site Search draws straight away and checks Typesense in the background.
* Result titles are 16px; excerpts use the site's body copy style.

### [v1.1.0] - Search panel and page layout
* Plugin-owned search panel (full screen on phones), opened by `[bccohp_search_button]`, `#search` links, `/` and Ctrl/Cmd+K.
* Suggestions: 5 popular searches when empty; the typed keyword and completions first, then results with type icons, bold title and a one-line excerpt.
* The search page's heading, fonts, alignment and spacing match the site's Elementor pages.

### [v1.0.0] - First release
* Typesense index of Pages, News, Public Notifications and PDFs; search page with Topic and Type filters; autocomplete; synonyms and pinned results; Preview mode; WP-CLI.
