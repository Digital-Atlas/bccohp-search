# BCCOHP Site Search — Changelog

**Current Version:** 1.2.0

---

### [v1.2.0] - Updates from GitHub Releases
* Sites now see new versions under **Plugins** and can update in one click, like da-clinic-suite. Releases are built by a GitHub Action when a `v*` tag is pushed.
* While the repo is private, add `BCCOHP_GITHUB_TOKEN` (read-only) to wp-config.php. `BCCOHP_DISABLE_UPDATES` opts a site out.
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
