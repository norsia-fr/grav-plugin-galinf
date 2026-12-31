# v3.3.0
## 12/31/2026

1. [](#improved)
    * **A real progress bar above the gallery.** In the middle of the bar: the number of the image the gallery starts at (still the field to type in), the progress line, and the total. A small flag on the line gives the position of the image being viewed. The line is hatched for the images skipped before the starting one, solid for those already seen, light for the rest. It remains information only: nothing to grab.
    * **The position moves image by image**, no longer row by row, and reaches the last image at the bottom of the gallery (it used to stop at the first image of the top row on screen).

# v3.2.1
## 12/31/2026

1. [](#bugfix)
    * **Page preview of Admin2 2.2.40 or later**: the gallery says that it cannot be shown there and to open the page in a browser tab, instead of staying empty. That preview is now kept apart from the site, so the browser refuses it the list of images. Nothing changes on the site itself.

# v3.2.0
## 12/12/2026

1. [](#new)
    * **An Info tab** in the plugin settings, read-only: what the gallery holds (images in the index, shown in the infinite gallery, hidden by a tag, not published yet or no longer, animated GIFs, pages with images, last indexing), the comments (stored, approved, waiting, orphans), the thumbnails (width, made, missing) and the index file (size, pending writes, schema version), with a **Check integrity** button (SQLite reads the whole index and checks it). New admin endpoints `GET /galinf/info` and `GET /galinf/integrity` (permission `api.system.read`).
    * **Grav's Markdown export** (`<page>.md`, Grav 2.2.38 or later) of a page holding a gallery now gives the number of images in its frontmatter (`gallery: images: N`): the gallery itself, built by its script, is not in that export. README: new "Markdown export for AI agents" section.
2. [](#improved)
    * **General tab: nothing to type any more.** "Source pages/folders" is chosen in the site's page tree, "Indexed templates" in the list of the site's templates, and "Included image extensions" among the image formats Grav knows on the site.
    * **Settings shown only when they matter**: those that depend on another one (the bar's options, the info panel's, the thumbnail strip's, every comment setting, the daily limit) only appear while it is on, under it and linked to it by a line; their values are kept. "Unlimited per day" becomes **"Limit per day"** (same setting, nothing to change).
    * **Tidier settings**: input fields have a width suited to their content, number fields show their unit, long option labels are shorter with a note under the field, and the bar above the gallery has its own section in the Gallery tab ("Show the bar", "Hidden at first", "Distance from the top").
    * **Lightbox tab: the toolbar buttons are a row of toggle buttons**, each with the icon and name it has in the lightbox (highlighted = shown), followed by the thumbnail strip's settings.
    * **Maintenance tab**: the figures at the top, then one section each for routine upkeep, rebuilds and uninstalling, with their explanations visible and a readable line length on wide screens. An operation in progress stays visible when you switch tabs and come back. While the figures load, they show "—" instead of "Statistics unavailable".
    * **README: new "Backing up" section**: Grav's site backup already holds everything the plugin needs (comments, settings; index and thumbnails are rebuilt by **Run all**).
    * **README: settings without the admin** explained: only the changed keys go in `user/config/plugins/galinf.yaml`, nothing checks that file, and after a change of templates, source folders, formats, hiding tags or thumbnail width a reindex has to be run by hand (saving from the admin does it for all but the width).
3. [](#bugfix)
    * **Spaces around a page route or a template name** in a configuration edited by hand no longer make it match nothing.

# v3.1.1
## 12/07/2026

1. [](#improved)
    * **PHP without its sqlite3 extension** (removed by a system update, say): the gallery now says "temporarily unavailable" and asks again every 5 minutes, instead of a server error on every request of every open gallery. The feed, metadata and comment endpoints answer 503 with `Retry-After: 300`; grav.log gets one line an hour instead of one per request; the Maintenance tab says what to install, and its actions are disabled until then.
2. [](#bugfix)
    * **Nothing about comments when visitors cannot open them** (comments off, info panel off, or its button hidden with the panel closed by default): no count on the thumbnails, no comment orders in the bar, and a comment order chosen in the settings or a shortcode falls back to the default order. The metadata endpoint no longer sends comments then, and posting one is refused.
    * **Lightbox: a short thumbnail strip is centered** instead of starting on the left.
    * **The last thumbnail of a row no longer sticks out one pixel past the bar** above the gallery (rounding, worse with browser zoom).

# v3.1.0
## 12/06/2026

1. [](#new)
    * **A bar above the gallery** replaces the sort menu. It stays at the top of the screen, or is reduced to a small tab (the visitor's choice is remembered). It holds: the image the gallery starts at (type another number; Enter on the same number goes back to the top of the gallery); the position of the image being viewed ("Image 1,240 of 5,432", information only); three thumbnail sizes, smaller than the admin's, the admin's and larger (display only, remembered); and the order — default (date, or the manual page order), random, comment date or number of comments — with a button for the direction. The bar takes the page's own background and follows a theme's light/dark switch at once; hiding or showing it never moves the gallery. Gallery tab: "Bar hidden at first", and "Bar: distance from the top" for a theme with a fixed header. The lightbox counter now gives the image's position in the whole gallery.
    * **New orders**: commented long ago, most commented, least commented (among the images that have comments), as `default_sort` and as the shortcode's `sort` (`commented_asc`, `most_commented`, `least_commented`). The feed accepts `start=N` on its first batch (bounded by the total, sent back with it).
2. [](#improved)
    * **Updating from 3.0.x**: the **Shuffle** button is gone. With the precomputed random order it only moved the starting point, which the bar now does openly. The bar is always at the top of the screen: on a theme with a fixed header, set **"Bar: distance from the top"** (Gallery tab) to the header's height, otherwise the bar slides under it.
    * **Grav 2.2.35 or later** is now required (GPM checks it; a copy installed by hand on an older Grav stays inactive instead of failing). Code kept for older Grav versions removed.
    * **The bar's words are written by the script**, not in the page: they no longer appear in page summaries or in Grav's Markdown export (`<route>.md`, read by AI agents), whose description used to read "Order Descending Ascending Random Commented Shuffle".
    * **Index schema v4**: one more index (number of comments), added by itself on the first request; nothing to rebuild. A 3.0.0 installed again keeps working with it.
3. [](#bugfix)
    * **The gallery's layout follows its own width**: the last column no longer overflows by about 12 px when the page's scrollbar appears (classic scrollbars, as on Windows and Linux).

# v3.0.0
## 12/03/2026

1. [](#new)
    * **Choosing an article's images**: list file names inside the shortcode, `[galinf-article]a.jpg b.jpg[/galinf-article]` (or `[galinf src="article"]…[/galinf]`), and only those images are in the gallery — the article's own, `galinf_article()`, and the infinite gallery — in the list's order. The others are not indexed (no thumbnail). Names are separated by spaces, commas or line breaks, a name with a space goes between double quotes; images dropped from the media list into Admin Next's editor (`![…](a.jpg)`) count too. The list is read at indexing time, like the hiding tags, which still apply. Names that match no image are listed in the Maintenance tab, each with a link to its article's editor, and by `bin/plugin galinf reindex`. No list, or an empty one: every image, as before. README: new "Choosing an article's images" section.
    * **Images too heavy for PHP's memory** (Grav 2.2.35+, GD bundled with PHP, e.g. official Docker images): the core now serves the original of an image that would not fit in `memory_limit` once decoded, with no thumbnail. galinf raises `memory_limit` for the time of that one thumbnail (never above 512 MB) and puts it back right after; the original is not touched.
    * **Why each image has no thumbnail**: the Maintenance tab and `bin/plugin galinf reindex` now give the reason on each line, with a count per reason: beyond `system.images.max_pixels` ("Shrink" offered, as before), too heavy for memory (the host does not let the limit be raised, or more than 512 MB: the size to shrink it to on a computer), abnormal JPEG with more than 100 scans (to re-save on a computer; nothing done on the server), or unknown. Images never processed ("index only" mode) are only counted. `shrink-oversized` lists the same reasons.
2. [](#improved)
    * **Admin notices in one look**: every message of the plugin in the admin (notes under "Included image extensions", Maintenance notices, the result of an action, data deletion) now has the same style, drawn from Admin Next's theme colors, so it reads in the light and the dark theme alike (no more white text on orange or on light red), with one color per severity: the admin's accent color for information, orange when something does not work as expected, red when something is blocked. Long explanations fold under "Details". "Shrink" buttons stay neutral until pointed at; the only filled banner left is the progress of a running action. Text sizes follow Admin Next's scale.
    * **Shrinking checks memory before decoding**: with the GD bundled with PHP, running out of `memory_limit` is a fatal error (HTTP 500). The shrink now raises the limit to what the core counts, and refuses cleanly ("not enough memory on the server…") when the host does not allow it.
    * **Updating from 2.1.0 or older: the index is not carried over.** The automatic move of the index database from `user/data/gallery-index/` (versions up to 2.1.0) is removed. Comments and thumbnails are kept; run **Run all** in the Maintenance tab to rebuild the index, then delete the old `user/data/gallery-index/` folder. Updating from 2.1.1 or 2.1.2: nothing to do.
    * **Lighter database opening**: the schema now carries a version number (`PRAGMA user_version`) and is only checked when that number is behind, instead of reading the table structure on every request (about 0.5 ms less per gallery request on a Raspberry Pi).
3. [](#bugfix)
    * **Multilingual sites: the gallery lives in the default language.** Saving a translation with a translated slug added the article's images a second time (their full-size images answering 404) until the next full reindex; saving any translation replaced the article's title and publishing state with the translation's; deleting a translation kept the deleted one's title or, for the default translation, left in the gallery an article the site no longer serves. Every change is now read again in the default language after the save. `src="article"` placed in a translation finds the article's images. README: new "Multilingual sites" section.
    * **Orphan comments on multilingual sites**: the comments of a page with a translated slug could be listed as "Page gone", and deleted by "Delete orphan comments". The check switched languages without the reset the core requires, which could also leave a page index built from the wrong files in Grav's cache. Only the default language is checked now, with no switch.
    * **A folder without a page file is no longer indexed** (a folder of images with no `.md`, or a page that only exists in another language): Grav answers 404 for it and for its full-size images, yet its images showed in the gallery and its info panel accepted comments. Such folders leave the gallery at the next full reindex (**Run all** or `bin/plugin galinf reindex`).
    * **Lightbox: Space no longer scrolls the gallery behind it**, nor do Page Up/Down, Home and End (PhotoSwipe leaves these keys alone, so the browser scrolled the page). Unchanged: typing in the comment form, Ctrl/Alt/Cmd combinations, Space on a focused button or link (activates it), and these keys inside the info panel when it holds the focus (they scroll the panel, never past its end).

# v2.1.2
## 11/22/2026

1. [](#improved)
    * **SVG in "Included image extensions"**: a note now shows right under the list, in the General tab, as soon as SVG is added (before saving), saying that these files are left out of the gallery and that nothing else changes. It replaces the notice of the Maintenance tab, which only appeared after reloading the page.
    * **Image formats checked before indexing**: the same place also warns, as the list is typed, about a format Grav does not know (its files are never indexed), a format most browsers do not display (tiff…: empty tiles), and a format this site cannot make thumbnails of (Grav does not resize it, or the server's image engine, GD or Imagick, does not handle it: the originals are served). New admin endpoint `GET /galinf/formats` (permission `api.config.read`).

# v2.1.1
## 11/22/2026

1. [](#improved)
    * **Security: SVG refused** in "Included image extensions", even when listed: an SVG file can carry scripts, which would run on the site's address when the image is opened on its own (an admin's session included); it cannot have a thumbnail either. An SVG already listed is ignored (gallery, info panel, comments) and the Maintenance tab says so.
    * **All the plugin's data in one folder**: the index database moves from `user/data/gallery-index/` to `user/data/galinf/`, next to the comments. Done by itself the first time the gallery is opened after the update, without a reindex: index, random order, comment counters and limits are kept. Several visits arriving at once are safe (only one moves the file, the others wait); if the move fails (disk quota, folder not writable), the old file keeps working and the move is tried again at most once an hour, so a lasting failure costs neither a copy nor a log line on every visit. "Delete the data" also removes the old folder if it is still there.
    * **Security (hardening)**: the plugin places a deny-all `.htaccess` in `user/data/galinf/` (and in the old `user/data/gallery-index/` while it exists). Grav 2's server rules already refuse `user/data/`, but a site upgraded from Grav 1.7 that kept its old `.htaccess` served `gallery.sqlite` (titles of scheduled articles not yet published, among others). An `.htaccess` already there is left alone; "Delete the data" removes it along with the folders. README: new "Private data and the web server" section, with the Nginx rule.

# v2.1.0
## 11/17/2026

1. [](#new)
    * **Precomputed "random" order** (new default, Gallery tab): one shuffle shared by everyone, each visit starting at its own point; every batch is instant whatever the size of the gallery (0.6 ms instead of 98 ms for 50,000 images on a Raspberry Pi). Reshuffled automatically every day (or week, or never) and on demand in the Maintenance tab (`bin/plugin galinf shuffle`). The previous behavior, a different shuffle for each visit, remains available ("Different for each visit").
    * **The index follows the settings**: saving the plugin's settings in the admin with other templates, source pages, image formats or hiding tags updates the whole index right after the save (without creating thumbnails). Articles taken out of the gallery left it only after a manual "Run all".
    * **Automatic index update** (General tab): never (default), every hour or every day, for sites changed outside the admin (FTP, git). The first visit after the delay does it once it has been served; missing thumbnails are created along the way.
    * **Shuffle button** for visitors, next to the sort menu while the order is random: a new order for them, nothing changes for the others.
    * **Comments of logged-in members** show a ✓ "Member of the site" mark next to their name, and the comments list of the admin has an **Account** column. Comments posted before this version have no mark.
2. [](#improved)
    * **Info panel**: an image without any metadata now shows a discreet "No information for this image." instead of an empty space.
    * The gallery's image total (progress bar) is counted on the first batch only, instead of on every batch.
    * **Shrinking oversized images** (Maintenance tab): an image of more than 100 megapixels is no longer decoded on the server — it is listed with the reason, to be shrunk on a computer. A small but very compressed file could ask for gigabytes of memory and bring the server down. The memory limit is now raised to what the image needs instead of being lifted, and the temporary files of an interrupted shrink are cleaned up.
    * **Faster info panel**: the metadata and comments of an article are kept in Grav's cache instead of being reread for every visitor (about 7 times as many requests per second on a Raspberry Pi). Any change made in the admin, on the site or from the command line shows at once; a `.meta.yaml` file changed by FTP or git shows within 10 minutes.
    * **Nicknames**: 30 characters at most (longer ones are refused with a message instead of being cut off), extra spaces removed. A visitor who is not logged in can no longer sign with the username or the full name of an account of the site, an administrator's included. Invisible characters that can disguise a name or a text (right-to-left override, zero-width spaces, control characters) are removed.
    * **Anti-bot question (Galinf)**: each question now has its own token. Two visitors who opened the comment form in the same second with the same sum shared one token, and the second one was refused; a bot could also use up the tokens in advance and block anonymous comments. A made-up token is now refused before anything is written on the server. A visitor whose form was open during the update simply gets a new question.
    * README: what the gallery's addresses expose on a site closed as a whole, why a hiding tag is not a protection, which page protection is recognized, what the Galinf question stops, and the Nginx rule for the thumbnails' long cache.
3. [](#bugfix)
    * **Security**: the `db_path` option (location of the index database, not in the admin form) is removed: the database is always in `user/data/gallery-index/`. Anyone allowed to write the plugin's configuration could place it where the web server serves it, or make "Delete the plugin data" delete any file. A value still set in `user/config/plugins/galinf.yaml` is ignored.
    * **Security**: the three public routes (`feed_route`, `meta_route`, `comment_route`, not in the admin form either) are checked when read: they must start with `/`, end with `.json`, use plain characters, stay out of the admin's and the API's routes and differ from one another. A refused value is replaced by the default, and the Maintenance tab says which one. `max_batch_size` is bounded (10 to 500).
    * Numeric settings (thumbnail width, batch size, row height, spacing, preload margin, metadata buffer) are kept within the admin form's bounds even when they come from the configuration file or the API: a value out of range is brought back to the nearest bound.
    * **Comments per day** and the **per-address limit** (5 comments in 10 minutes) are now exact under simultaneous submissions. A burst of comments sent at the same moment could go a few past the daily cap (3 accepted instead of 1 when 1 place was left).

# v2.0.3
## 11/16/2026

1. [](#new)
    * **Deleting a page keeps its comments.** They used to be deleted with it, for good — including when the deletion was undone, and when only one translation of the page was deleted. They are now simply no longer shown on the site, and come back with the page if it is restored. The comments list has a **Status** column ("Page gone", "Image gone"): if the page or the image was only renamed, correct the comment's route or file there and it is back on the site. To delete the others all at once, the Maintenance tab has a **Delete orphan comments** action, which gives both counts before asking for confirmation (`bin/plugin galinf purge-orphan-comments` from the command line).
2. [](#improved)
    * Removing an image from a page in the admin deletes its thumbnail right away. The thumbnail used to stay reachable by its address until the next purge of orphan thumbnails.
    * **Moderators**: on a site migrated from Grav 1.7, the old `admin.login` permission alone no longer makes an account a moderator on the site (comments published without pre-moderation and outside the daily cap). Super administrators and accounts allowed to edit gallery comments (`admin.galinf-comments` → update) still are.
    * When the index database is busy for too long, posting a comment answers with a regular "could not be saved" message and a new anti-bot question, instead of an error page.
3. [](#bugfix)
    * **Security**: deleting the page set as the site's home page deleted every comment of the site. Covered by the change above: no comment is deleted with a page any more.
    * **Security**: an author allowed to write page content, but not scripts, could have a script run in visitors' browsers by typing a gallery container by hand in a page. The gallery and the lightbox now only load and link to addresses of the site itself, and only load the PhotoSwipe and Cap files shipped with the plugins.
    * **Security**: the article and the image file of a comment, editable in the admin, are checked before being turned into links in the comments list and in the image preview.
    * A request parameter sent as a list (`?sort[]=…`, or a list in a comment's fields) answered with a server error.
    * A spacing of 0 between images (Gallery tab) was replaced by the default spacing.

# v2.0.2
## 11/15/2026

1. [](#improved)
    * **Follows Grav 2.2.29's "Unpublish child pages too"** (`cascade_unpublish`): while a parent page with that option is unpublished, by hand or by its publishing dates, the images of the pages below it are no longer shown in the gallery, and come back with it. Saving such a parent in the admin updates the pages below it; they used to stay in the gallery until the next reindex.
    * **Cap captcha with Form 9.2.0 or later**: the widget's new solver file (`hashwx.wasm`) is loaded from the Form plugin on your own server, like the rest of the widget. It was downloaded from the jsDelivr CDN.
2. [](#bugfix)
    * An article scheduled for later (`publish_date`) is indexed in advance again, and appears on its date without reindexing. Since 1.17.1 it was left out of the index until a reindex ran after its publishing date.

# v2.0.1
## 10/28/2026

1. [](#improved)
    * When the site's daily comment cap is reached, the lightbox says so in place of the "Add a comment" button, instead of letting visitors write a comment that is refused when sent. If the cap is reached while someone is writing, sending shows the same notice.
    * README: install from the release's `.zip` file. *Install from URL* refuses GitHub addresses on a default Grav site (the **Official GPM Only** setting only allows the Grav catalog).

# v2.0.0
## 10/28/2026

1. [](#new)
    * **First public release**, on GitHub: [norsia-fr/grav-plugin-galinf](https://github.com/norsia-fr/grav-plugin-galinf). Download the Source code (zip) of the release and install it from the admin's Direct Install, Install from file (see the README).
    * **Comments per day** (Comments tab): the whole site accepts 20 comments a day by default, or as many as you set (1 to 10000), or without limit with the "Unlimited per day" option. Beyond it, new comments are refused until the next day. It stops a flood of bots coming from many addresses, which the per-address limit does not. Moderators are not counted.
2. [](#improved)
    * `compatibility: grav: ['2.0']` in the blueprint, so that the Grav package manager only offers the plugin to Grav 2 sites; author, homepage, bug tracker and documentation links; new description and keywords.
    * README: screenshots, installation from the GitHub releases (by URL or by file), update instructions.
    * The "Delete the data" action of the Maintenance tab now requires a super administrator when it also deletes the comments (irreversible).
    * The image preview of a comment's edit form follows the comments' own permission (`admin.galinf-comments`, granted per user or group), instead of any API access.
    * With Cloudflare Turnstile or Google reCAPTCHA, each attempt counts against the per-address limit before the check is sent to Cloudflare or Google: a flood of fake answers can no longer keep the server busy with remote checks.
    * The admin's destructive actions are no longer run without confirmation if the admin's dialog boxes are missing.
3. [](#bugfix)
    * **Grav 2 administrators are recognized as moderators again.** Only the permissions of Grav 1.7's admin (`admin.super`, `admin.login`) were checked, which Grav 2 accounts do not carry: with "Who can comment: Administrators", nobody could comment, and with pre-moderation, administrators' own comments waited for approval. Grav 2 administrators (`api.super`) and accounts allowed to edit gallery comments are now moderators. As before, this applies to users logged in on the site: being logged in to the admin does not count, Grav keeps the two apart (the option now says "Administrators (logged in on the site)").

# v1.19.1
## 10/28/2026

1. [](#improved)
    * PhotoSwipe's MIT license text now ships with the plugin (`assets/photoswipe/LICENSE`), as its license requires for redistributed copies; README credits and License section point to the license files.

# v1.19.0
## 10/27/2026

1. [](#new)
    * **"None" anti-bot check** (Comments tab, "Anti-bot check"): no question or widget at all, only the honeypot and the per-IP rate limit remain. Bots do not check whether their message shows up: with pre-moderation they fill the moderation list, without it they reach the site. The choice is left to the admin.
2. [](#improved)
    * Comments tab reordered: Comments, Pre-moderation, Who can comment, Nickname required, Maximum comment length, Counter always visible, Anti-bot check (same order in `galinf.yaml` and the README).
    * "Who can comment": the "Everyone" choice no longer mentions an anti-bot check, which now depends on the "Anti-bot check" option.

# v1.18.1
## 10/27/2026

1. [](#improved)
    * **Comment length is now an option** (Comments tab, "Maximum comment length"): 300 characters by default, from 50 to 1000. It used to be fixed at 2000, which is a lot for a comment on an image. The admin editor still accepts up to 2000 characters, so existing comments stay editable.
    * **Discreet counter**: "characters left" only appears once less than 20 % of the limit is left. The new "Counter always visible" option shows it as soon as the form opens.

# v1.18.0
## 10/27/2026

1. [](#new)
    * **Choice of the comments' anti-bot check** (Comments tab, "Anti-bot check"): the Galinf sum question (default, unchanged), **Cap** (proof of work computed by the browser in the background, no click, self-hosted), **Cloudflare Turnstile** or **Google reCAPTCHA** (v2 checkbox, v2 invisible or v3, as set in the Form plugin). Cap, Turnstile and reCAPTCHA come from the Form plugin and use its settings (keys and reCAPTCHA version are entered there); the Form plugin is only needed when one of them is chosen. Their scripts load only when a visitor opens the comment form. The honeypot and the per-IP rate limit still apply whatever the check.
    * If the chosen check cannot work (Form plugin missing or disabled, Turnstile or reCAPTCHA keys not set), visitors see "Comments are temporarily unavailable" instead of the form, and the Maintenance tab shows a notice saying why.
2. [](#improved)
    * README (Comments): the four checks, and Turnstile and reCAPTCHA sending visitor data to Cloudflare or Google (privacy policy, consent).

# v1.17.1
## 10/27/2026

1. [](#improved)
    * **Security hardening of the indexed scope.** Only pages stored under `user/pages/` are indexed, compared on real paths: a page registered by another plugin from its own folder, or reached through a symbolic link pointing outside `user/pages/`, never is. Pages with `routable: false` (e.g. modular sub-pages) are no longer indexed either: they cannot be reached by their address and have no place in a public gallery.
    * README ("Restricted-access pages"): Grav serves the media of a restricted page to anyone who knows their address unless the login plugin's `protect_protected_page_media` option is enabled.

# v1.17.0
## 10/27/2026

1. [](#improved)
    * **No page is indexed by default.** A fresh install no longer indexes every page using the `item` template: nothing ends up in a gallery until you choose the pages to use (General tab, "Indexed templates" and/or "Source pages/folders"). With both lists empty, nothing is indexed; `/` in "Source pages/folders" takes the whole site. A site that relied on the old `item` default without ever saving its options has nothing selected after updating: choose the pages in the General tab.
    * The Maintenance tab shows a notice as long as no page is selected.
    * README: new "After installing: three steps" section (choose the pages, build the index, display a gallery); help texts of the two options updated.

# v1.16.0
## 10/27/2026

1. [](#improved)
    * **Shorter names.** The shortcode is now `[galinf]` (was `[galinf-gallery]`), the Twig function `galinf()` (was `galinf_gallery()`), and the page parameter `src` (was `source`): `[galinf src="/blog/my-page"]`, `{{ galinf({src: '/blog/my-page'}) }}`. `[galinf-article]` and `galinf_article()` do not change. The old names are no longer recognized.
    * README: first sentence and the "Displaying a gallery" introduction reworded.

# v1.15.3
## 10/24/2026

1. [](#bugfix)
    * **"Purge orphan thumbnails" now runs in batches, with progress and a Stop button.** It used to be a single request: with tens of thousands of orphans (e.g. after a thumbnail width change), it lasted minutes with no feedback, and the site could stop responding until the end. It now moves forward one thumbnail folder after another, in ~2-second requests, showing "Folder 120 of 256", the thumbnails deleted, the space freed and the remaining time; what has been deleted stays deleted if it is stopped. The purge phase of "Run all" benefits too.
    * **The purge no longer deletes `galinf-thumbs/.htaccess`** (long browser cache for thumbnails), and puts it back if it is missing. It used to delete it, and since "Run all" purges last, thumbnails lost their browser cache until the next article save. The purge now only ever deletes files named like thumbnails.
2. [](#improved)
    * `bin/plugin galinf purge-thumbs` shows a progress bar per folder.

# v1.15.2
## 10/21/2026

1. [](#improved)
    * The plugin now ships its `LICENSE` file (MIT, as declared in the blueprint and the README).

# v1.15.1
## 10/21/2026

1. [](#improved)
    * **Everything in English**: README, CHANGELOG (all past entries translated), CLI messages and options of the `bin/plugin galinf` commands, server log messages, and code comments. No change in behavior.
    * README: new "Languages" section (admin and visitor language, changing a text or adding a language from the translation editor).

# v1.15.0
## 10/15/2026

1. [](#new)
    * **Plugin translated: English (default language) and French.** Every displayed text goes through `PLUGIN_GALINF.*` translation keys (`languages/en.yaml`, `languages/fr.yaml`): admin options, Maintenance tab, "Gallery comments" directory, gallery, lightbox and visitor comments. Any text can be changed, or translated into another language, from Admin Next's translation editor, without touching the plugin.
    * **Visitor language**: the site's language if Grav declares one; otherwise the browser's (French or English, English by default). The choice is made in the browser, so the gallery stays compatible with the page cache. A language added by the site in the translation editor is offered automatically.
    * The admin follows the language chosen in the user's preferences: numbers, sizes, durations and dates are formatted for that language.
2. [](#improved)
    * Lightbox: PhotoSwipe's own buttons (close, previous / next image, image not found) are translated; they stayed in English.
    * Comment dates in the visitor's language format ("11 juillet 2026 à 17:12", "July 11, 2026 at 5:12 PM").
    * Default nickname of a comment left without a name: "Anon" (instead of "Anonyme"), the same in every language.
    * Plugin name: "Galinf — Infinite gallery"; description in English.
    * Refusals when posting a comment or shrinking an image carry a code, translated by the interface; the server's sentences and those of the `shrink-oversized` command are in English.
    * Help texts fixed: the admin entry is called "Gallery comments", and Maintenance is a tab ("at the bottom of this page" was outdated).

# v1.14.9
## 10/15/2026

1. [](#improved)
    * "Rebuild from scratch" and `bin/plugin galinf reindex --clear` keep the "Last run" history of the Maintenance tab (the command line erased it).
    * Code cleanup, with no visible change: removal of the `POST /galinf/reindex` admin endpoint, unused since v1.12.0 (the Maintenance tab goes through batched reindexing), of a few dead lines and of outdated comments; the progress of a finished action is no longer kept in the database.

# v1.14.8
## 10/15/2026

1. [](#bugfix)
    * **Shortcode `[galinf-gallery source="article"]` / `[galinf-article]`: the gallery always shows its own article's images.** When the article was first displayed in a list (blog summaries, home page), the gallery targeted the list page, and the mistake stayed in cache: the article opened next showed an empty gallery. The Twig functions were not affected.
    * Changing the gallery order during a load could show the first batch of images twice (or mix two draws in random order).
    * Info panel: if the server briefly refused to answer (overload, anti-DoS), the panel stayed empty for every image of the article until the page was reloaded. The request is now retried on the next image.
    * Lightbox: in a browser that blocks local storage (some private modes, Safari with cookies blocked), the whole added interface (buttons, panel, thumbnails) could fail to appear.
2. [](#improved)
    * Comments: an anti-bot question left on screen for more than 15 minutes is reported as expired ("answer the new one") instead of "wrong".

# v1.14.7
## 10/15/2026

1. [](#bugfix)
    * **Articles now follow their parent page.** Deleting, moving or renaming a page that contains articles (for instance the blog page) only updated that page: its articles stayed in the index under their old address, hence broken images in the gallery until the next reindex, and articles missing from their new address. They are now removed, or reindexed at their new place, along with the parent page; their old thumbnails are deleted. Comments already followed.
    * **Access rule set on a parent page**: its articles leave the gallery as soon as it is saved, thumbnails included, instead of staying there until the next reindex.
    * Moving a page without changing its address (a simple change of position) no longer deletes and recreates its thumbnails.
2. [](#improved)
    * Removing a group of pages from the index: exact address comparison, case included (removing `/Blog` no longer takes the articles of `/blog` with it), and thumbnails deleted in every case, drag-and-drop reordering included.

# v1.14.6
## 10/15/2026

1. [](#improved)
    * **Two distinct signals in the Maintenance tab.** Red was reserved for actions that delete something, so "Purge orphan thumbnails", a quick operation, looked as alarming as "Regenerate all thumbnails". Now red and the "Heavy operation" badge flag what keeps the server busy for a long time (Regenerate all thumbnails), orange and the "Permanent deletion" badge what erases (Purge orphan thumbnails, Rebuild from scratch). Deletions still ask for confirmation.
    * The Uninstall block states explicitly that visitor comments are deleted permanently if the matching box is ticked.
    * README: explains that settings survive uninstalling, as with any Grav plugin, and how to erase them.
    * Update instructions of v1.14.3 and v1.14.5 fixed: "Update the index" is enough, "Run all" is not needed.

# v1.14.5
## 10/15/2026

1. [](#bugfix)
    * **Scheduled publishing honored to the second.** An article whose unpublish date arrived stayed in the gallery until the next reindex; an article scheduled for later did not appear on the day. Start and end dates are now stored in the index, and the gallery only serves articles published at the moment of the request, with no reindex or scheduled task. As in Grav, an explicit `published:` in the header takes precedence over the dates. **After updating, run "Update the index" once** (Maintenance tab) to store the dates of existing articles: no thumbnail needs recreating.

# v1.14.4
## 10/15/2026

1. [](#bugfix)
    * **[security] The comment captcha could be bypassed.** Its signing key was read from `security.salt`, a setting Grav 2 no longer provides (its secret now lives in `user/config/security-private.php`). The plugin then fell back on a key derived from the site's installation path, hence guessable: a valid token could be forged without solving the question. The key is now derived from Grav's secret. Questions displayed at the time of the update must be asked again (reloading the page is enough).
2. [](#improved)
    * **Per-IP comment limit: works behind a proxy or a CDN.** The plugin read the address seen by the server itself, which is the intermediary's when the site is behind Cloudflare or a reverse proxy: every visitor then shared the same limit of 5 comments per 10 minutes. It now uses the address provided by Grav, which follows the site's `system.http_x_forwarded` setting. Without a proxy, nothing changes; behind a proxy, enable in that setting the header your intermediary sets (see the README).

# v1.14.3
## 10/13/2026

Release resulting from a security review of the plugin before publication.

1. [](#new)
    * **Restricted-access pages are no longer indexed.** Since the gallery is public, a page under an access rule (`access:` in its header or in a parent page's header) is now excluded from the index; if an indexed page becomes restricted, its thumbnails are deleted. There is deliberately no option to lift this exclusion. **After updating, run "Update the index" once** (Maintenance tab) to remove restricted pages already indexed, thumbnails included.
2. [](#improved)
    * **Comment captcha: a token can only be used once.** A solved captcha stayed reusable for 15 minutes, and a wrong answer cost nothing: a script could try every possible sum with the same token. The token is now consumed as soon as it is presented, right or wrong answer; after a refusal, the form shows a new question.
    * **Posting a comment: cheap checks come first.** Looking up the page and reading its folder only happen once the captcha is validated: a burst of invalid requests no longer loads the server.
    * **Posting a comment: the request origin is checked**, on top of the header already required. A submission declared as coming from another site is refused.
    * **The info panel only returns the metadata of the gallery's images**: the other files in the article folder (documents, videos) and images hidden by tag in both galleries are excluded.
    * An article removed from the index (unpublished, now restricted, out of scope) has its thumbnails deleted at the same time.

# v1.14.2
## 10/13/2026

1. [](#improved)
    * **Bottom-of-gallery indicator redesigned.** Under the main gallery, the "End of the gallery" text is replaced by a counter and a thin progress bar: "12,480 / 25,000 images". The first number is the visitor's real position (the last image shown on screen), no longer the number of preloaded images. While waiting for a batch, the line adds "loading…"; at the end, the counter is complete and the bar full.
    * **Nothing is shown under article galleries any more**, neither while loading nor at the end.

# v1.14.1
## 10/13/2026

1. [](#improved)
    * **README rewritten for newcomers to the plugin.** The first part follows the usual Grav plugin outline: presentation, what the plugin does, requirements, installation (through the admin's Direct Install tab or by hand), displaying a gallery with a shortcode or a Twig function, configuration by tab, commands, uninstalling. The details of how it works are grouped at the end, under "Going further".
    * README fixes: references to the current tabs, name of the "Gallery comments" entry, `commented` sort documented, fallback to the original when a thumbnail is missing, api, admin2 and flex-objects requirements spelled out.

# v1.14.0
## 10/13/2026

1. [](#bugfix)
    * **A thumbnail gone from disk no longer shows a broken image.** If a thumbnail file is missing while the index still references it (`galinf-thumbs/` folder emptied by hand, partial restore), the gallery and the lightbox strip show the original instead. "Create missing thumbnails" then recreates the files.

# v1.13.0
## 10/13/2026

1. [](#new)
    * **Clean uninstall.** The Maintenance block gains a "Before uninstalling the plugin" section: a button deletes the index and all thumbnails, which uninstalling leaves on the server. A checkbox also deletes the visitor comments; without it, they are kept. Same from the command line: `bin/plugin galinf uninstall-data [--comments] [--yes]`.
    * Nothing is deleted automatically when the plugin is removed, so that a reinstall loses nothing. The README describes the steps.
2. [](#improved)
    * **Options page reorganized into tabs**: General, Gallery, Lightbox, Comments, Maintenance. No setting changes name or value.
    * **Maintenance blocks restyled**: they follow the admin theme (light or dark, accent color), with a figures header (images indexed, last indexing, images without thumbnail), actions grouped into "Routine upkeep" and "Rebuild", and an icon per action.
    * Durations estimated on a Raspberry Pi 5 are given per 1,000 images, so they are easy to scale.

# v1.12.1
## 10/12/2026

1. [](#bugfix)
    * **The image preview of a comment, in the admin, no longer shows an outdated thumbnail.** It computed the thumbnail address on its own, without the version token introduced in v1.9.6: after an image was replaced under the same name, the browser could keep the old one for up to a year. The preview now reads the address from the index, like the gallery.
2. [](#improved)
    * Moving a page by reorganizing in the admin no longer reindexes it twice (the api plugin now emits two events for this operation).
    * Code: the index database and the indexer are each built in a single place (`IndexDatabase::fromConfig()`, `Indexer::fromConfig()`), instead of four and two. No change in behavior.

# v1.12.0
## 10/12/2026

1. [](#new)
    * **The Maintenance block offers six actions instead of a single button**, each with its explanation: "Run all" (index, missing thumbnails, purge of orphans), "Update the index" (fast, no thumbnail created), "Create missing thumbnails", "Regenerate all thumbnails", "Rebuild from scratch" and "Purge orphan thumbnails". The last three ask for confirmation.
    * **Progress and stop.** Reindexes started from the admin move forward in short batches, with an "article 42 of 180" banner, a progress bar and a "Stop" button that cleanly interrupts after the current article. No more single request lasting tens of minutes with no feedback.
    * **Lasting report.** At the end of an operation (reindex, purge, image shrinking), a green, orange or red banner gives the details and the duration; it stays displayed until "Close". During the operation, the remaining time is estimated.
    * **Last run of each action** shown under its button: date, duration and volumes processed. As long as an action has never run to completion, an estimate on a Raspberry Pi 5 is shown, announced as such.
    * Purging orphan thumbnails is available without the command line.
    * `bin/plugin galinf reindex` accepts `--no-thumbs` (index only) and `--force-thumbs` (recreates every thumbnail), and reports the number of thumbnails created.
2. [](#improved)
    * **A reindex that runs to completion removes articles that no longer exist from the index** (deleted outside the admin, unpublished, moved out of the indexed folders). Previously only a rebuild from scratch did. As a safety measure, nothing is removed if no indexable article is found.
    * The announced durations distinguish updating the index from creating thumbnails, instead of a single "tens of minutes".

# v1.11.0
## 10/12/2026

1. [](#new)
    * **Reindexing reports images left without a thumbnail.** Since Grav 2.1.7, the core refuses to resize an image of more than 25 megapixels (`system.images.max_pixels`): no thumbnail was created and the gallery served the original instead, silently. The summary of `bin/plugin galinf reindex` and the Maintenance block of the options now show the number of images concerned, their list and their dimensions.
    * **In-place shrinking of oversized images.** In the box of images without a thumbnail, a "Shrink" button per image and a multiple selection ("Select all", "Shrink selection") bring the image just under the system limit, then create its thumbnail. After explicit confirmation: the original is replaced permanently and its EXIF data is lost (the orientation is applied first); the file name, the `.meta.yaml` and the comments are kept. JPEG, PNG and WebP. On failure the original stays intact and the reason is shown on its line.
    * New `bin/plugin galinf shrink-oversized [--yes]` command, which does the same in bulk.
2. [](#improved)
    * The README explains how to shrink images in the browser at upload time (Admin Next's `pagemedia` setting), to stay under the limit.

# v1.10.1
## 08/17/2026

1. [](#bugfix)
    * **Hiding tags no longer appear in the lightbox info panel.** They are internal markers (they drive the gallery): they are now stripped from the `tags` key before being sent to the visitor, in list form as well as in an "a, b" form typed by hand. An image whose `tags` only contained markers no longer shows that line at all.
2. [](#improved)
    * **Warning in the options**: changing a hiding keyword does not apply to images already indexed (hiding is computed at indexing time). The box says a reindex must be run, and that clearing the cache is useless — the new value is read immediately. The opposite case (adding/removing a tag on an image) still takes effect right away.

# v1.10.0
## 08/17/2026

1. [](#new)
    * **Hide an image from a gallery with a tag in its metadata.** The `nogal` tag removes the image from **its article's** gallery (it stays in the infinite gallery); `nogalinf` removes it from the **infinite gallery**, in every sort order including "Commented" (it stays in its article). Both together hide it everywhere. The image stays indexed: removing the tag makes it reappear. Tags are added in the **Tags** field of the admin's metadata editor (`tags` key of the `.meta.yaml`), and **their names are configurable** in the plugin options — an empty field disables that tag. Case- and space-insensitive matching.
    * **Automatic reindex when metadata is saved** (`onApiMediaMetadataUpdated` / `onApiMediaMetadataDeleted`): since hiding is resolved at indexing time, a tag added or removed from the admin takes effect immediately, with no manual reindex.
2. [](#improved)
    * The feed counters (progress bar, article total, "Commented" sort total) exclude hidden images, while the indexing statistics (CLI, admin button) still report the real number of rows in the index.

# v1.9.6
## 08/17/2026

1. [](#bugfix)
    * **An image replaced under the same name kept its old thumbnail.** The persistent thumbnail's name only depends on the path and the width: after a replacement, the thumbnail already existed and was reused as is, forever. The gallery therefore showed the old image, in a tile computed with the NEW dimensions (wrong and distorted image). The thumbnail is now regenerated as soon as the source image is newer than it — up-to-date thumbnails are still reused, no mass regeneration. Already outdated thumbnails repair themselves on the next reindex. Same family of bug as the one fixed in Grav core 2.0.8 for its own derivative cache.
    * **Version token in thumbnail URLs** (`?v=<mtime>`): `galinf-thumbs/` is served with an "immutable" one-year browser cache, so a visitor who had already seen the old thumbnail would have kept it for up to a year after the replacement, without revalidating. `purge-thumbs` strips this token before comparing with the disk (otherwise it would have taken every thumbnail for an orphan).

# v1.9.5
## 08/14/2026

1. [](#improved)
    * **.meta.yaml lists prefixed with a dash** in the sidebar ("- blue cat"), instead of a bare line. Pure CSS, no structural change.

# v1.9.4
## 08/14/2026

1. [](#new)
    * **Lists in .meta.yaml files shown in the sidebar** (e.g. `prompts: ['blue cat', 'light red sweater', …]`): until now silently filtered out (only scalar values were kept), they are now rendered one line per item. Nested lists (list of lists/maps) are ignored, not meant for display.

# v1.9.3
## 07/15/2026

1. [](#bugfix)
    * **Sort control readable on a dark theme**: the "Order" label was a hard-coded dark gray (`#444`), unreadable on a dark background. The label and the `<select>` now inherit the theme's text color (contrast guaranteed whatever the background), the select becomes transparent with a neutral border, and a luminance detector (JS, actual background behind the gallery) switches the native dropdown to dark rendering (`color-scheme: dark`) when the page is dark.

# v1.9.2
## 07/15/2026

1. [](#bugfix)
    * **The gallery is immune to the host theme's typography**: in a theme wrapping content in `.prose` (Tailwind Typography), the `img { margin: 2em 0 }` rule shifted images vertically in their tiles. Double protection: `not-prose` class on the gallery container (neutralizes ALL prose rules inside) + explicit `margin: 0` on `.galinf-tile img` (defense even outside Tailwind).

# v1.9.1
## 07/13/2026

1. [](#bugfix)
    * **Shortcode: the `field` parameter is finally passed on** — `[galinf-gallery field="folder"]` was documented in the README but silently ignored (only the Twig function took it into account).
2. [](#improved)
    * **Cleanup following the code audit (docs/AUDIT_1.9.0.md)**: dead code removed — `migrate-comments` command (no site left on schema ≤ 1.8.16), `Indexer::removePage()` method never called, `.galinf-sentinel` CSS rule (leftover from before virtualization), shadowed `MARGIN` variable in the JS. Outdated comments fixed (mentions of "comments stored in the .meta.yaml files" from before the Flex migration, keyboard shortcuts never implemented, the orphan docblock of `buildThumb`). `galinf.yaml` now documents every recent option (sidebar, buttons) with its default; the feed reuses `matchesRoute()`; `strict_types` on the shortcode. No other change in behavior.

# v1.9.0
## 07/13/2026

1. [](#new)
    * **Milestone release — end of the lightbox work (v1.8.1 → v1.8.27).** Summary of the cycle: PhotoSwipe lightbox fully re-tooled (top bar with slideshow at adjustable delay, rotation, download, fullscreen; `.meta.yaml` info sidebar + comments; virtualized thumbnail strip); **comments on Flex Objects** with full moderation in Admin Next ("Gallery comments" list, links to page and image, preview in the edit form, `migrate-comments` migration); fine-grained options (buttons à la carte, enforced or free sidebar/strip states, meta/EXIF filters for the sidebar); compact top bar on mobile (320 px); danger signage in the options. Tested on a real site with 15,000 images.

# v1.8.27
## 07/13/2026

1. [](#improved)
    * **Red "thumbnail width" box redone NATIVELY** (user request: no custom field): core `display` field, HTML content styled inline — Tailwind's red utilities being purged from the admin2 bundle, and HTML rendering of help texts not being guaranteed. The `galinf-warning` custom field introduced in v1.8.26 is removed. The "Force reindex" block (historical custom field, needed for the button and the stats) keeps its danger style.

# v1.8.26
## 07/13/2026

1. [](#improved)
    * **Danger signage in the options**: RED box under "Thumbnail width" (new reusable `galinf-warning` custom field) and "Force reindex" block switched to danger style (red border/button, "tens of minutes for ~25,000 images" warning, stronger confirmation dialog).
    * **Admin entry renamed "Gallery comments"** (Admin Next sidebar) — avoids clashing with other comment plugins.
    * **Plugin info**: author filled in (norsia); homepage/bugs links removed until the public GitHub repository exists.

# v1.8.25
## 07/13/2026

1. [](#bugfix)
    * **Compact top bar on narrow screens**: buttons overlapped at 320 px (7 buttons + counter at standard PhotoSwipe sizes). Progressive compaction in pure CSS: 42 px buttons under 480 px, 36 px under 360 px, counter in a small font without wrapping; last resort under 340 px, the slideshow delay badge disappears (the delay is set on a wider screen).

# v1.8.24
## 07/13/2026

1. [](#improved)
    * **Sidebar/strip semantics clarified (user request)**: "Sidebar shown" and "Strip shown" are STATES chosen by the admin; if the matching visitor button ("i", show/hide the strip) is disabled, the state is **enforced** — the visitor's remembered choice is ignored (and the sidebar's close cross disappears too). Button enabled: the state is only a default, the visitor's choice takes precedence. In v1.8.23 the visitor's localStorage won even without a button.

# v1.8.23
## 07/13/2026

1. [](#new)
    * **Lightbox buttons à la carte**: new "Lightbox buttons" options section — slideshow, rotation, download, fullscreen, strip, info panel, each can be enabled/disabled (all shown by default).
    * **Default states**: "Sidebar open by default" (default: closed) and "Thumbnail strip shown by default" (default: shown) options. The visitor's choice, remembered in their browser, then takes precedence.
2. [](#improved)
    * **Zoom button removed** (clicking the image already zooms) — frees up room in the top bar, especially on mobile.
    * Sidebar: no more "No information" message — the section simply stays empty when there is nothing to show.

# v1.8.22
## 07/12/2026

1. [](#new)
    * **Admin list: clickable "Image" column** linking to the image file (`image_url` virtual property, sorted through the Flex index like "Page").
    * **Image preview in a comment's edit form**: `galinf-comment-preview` custom field (persistent thumbnail if available, otherwise the original; clickable to the original) fed by the new authenticated `GET /galinf/comment-preview/{key}` endpoint.
2. [](#bugfix)
    * **Edit form title**: the template displayed raw Twig (`{{ object.name ?: 'Anonyme' }}`) — Admin Next only interpolates `{{ object.x }}` and `{{ object.x ?? 'fallback' }}`, not Twig expressions. Template fixed.

# v1.8.21
## 07/12/2026

1. [](#new)
    * **Two display options for the info panel**: "Show .meta.yaml info" (editorial keys — title, prompt…; on by default) and "Show EXIF data" (technical keys — camera, exposure, ISO, MakerNote… recognized case-insensitively, whether they come from `auto_metadata_exif` or another tool; off by default). Both off: the sidebar no longer reads the media at all (header + comments only).
2. [](#bugfix)
    * **Admin list: column labels finally show** ("Page", "Nickname", "Comment"…) — Admin Next reads the label from `field.label`, not from the blueprint's top-level `label:`. The Date column is also declared `type: date` (formatted display).

# v1.8.20
## 07/12/2026

1. [](#improved)
    * Admin comment list: column renamed **"Page"**, and its sort goes through the Flex index (`url` key = route) — no more loading of objects when clicking the header (the SPA's headers are clickable for every column, which cannot be disabled).

# v1.8.19
## 07/12/2026

1. [](#improved)
    * **Admin comment list: clickable "Article" column** — `url` virtual property (`CommentObject` class) rendered as a link by the SPA, leading to the page concerned.
    * Documentation fixed: the list's "Approved" column is a state indicator (approval happens in the comment's edit form), not a clickable switch.

# v1.8.18
## 07/12/2026

1. [](#bugfix)
    * **Editing a comment in the admin emptied the list**: under Apache mod_php, PHP's current directory changes in shutdown functions (documented PHP gotcha); yet Grav core's Flex storage scan uses a relative path → the counter resync in `onShutdown` saw "zero objects" and overwrote the Flex index file with an empty index (the comment files themselves were intact). Double fix: `chdir(GRAV_ROOT)` at the start of `onShutdown`, and a safeguard in `CommentIndex` — if the storage folder is not visible, the saved index is kept instead of being destroyed. Reproduced and verified by simulating the shutdown cwd.

# v1.8.17
## 07/12/2026

1. [](#new)
    * **Comments on Flex Objects**: each comment becomes a Flex object (`galinf-comments` directory declared by the plugin, one YAML file per comment under `user/data/galinf/comments/`, sharded, unreachable over HTTP). New **"Comments"** entry in the Admin Next sidebar: paginated list sorted by date (sort on the Flex index alone, without loading the objects), clickable **Approved** column in the list, edit/delete/search/export, dedicated permissions (`admin.galinf-comments`).
    * **`bin/plugin galinf migrate-comments [--dry-run]` command**: migrates comments from the ≤ 1.8.16 schema (`comments:` key of the `.meta.yaml` files) to Flex, cleans up the meta.yaml files (deleted if they contained nothing else), resyncs the counters. Idempotent, dates and approvals kept.
    * Comments **follow their pages**: moving/renaming an article → routes rewritten; deletion → purge.
2. [](#improved)
    * SQLite counters (badge, "Commented" sort) resynced through Flex events (`onFlexObjectAfterSave/AfterDelete`): a single path for the public POST AND admin moderation, immediate effect in the gallery.
    * `.meta.yaml` files become purely editorial again: the public POST NEVER writes into the page tree any more.
3. [](#bugfix)
    * **Moderation removed from the lightbox** (Approve/Delete buttons, "pending" mention): it happens in the admin, where one is really logged in — the Admin Next login did not authenticate on the front end.

# v1.8.16
## 07/12/2026

1. [](#bugfix)
    * **Meta endpoint robust against binary EXIF**: a `.meta.yaml` containing non-UTF-8 bytes (EXIF fields such as `MakerNote`, stored as `!!binary` or raw) made the endpoint return an **empty response** (silent `json_encode` failure) or a 500 error — the sidebar stayed without info or comment button for the whole article. Now: encoding with `JSON_INVALID_UTF8_SUBSTITUTE` (invalid bytes become �), and an unreadable meta file is skipped with a warning in `logs/grav.log` instead of killing the endpoint.

# v1.8.15
## 07/11/2026

1. [](#improved)
    * **Bootstrap rollback (v1.8.14)**: the plugin is **100% standalone** again — no Bootstrap class or detection, custom CSS only (light, works on any theme). The "Add a comment" form still **slides open with an animation**, in pure CSS (`grid-template-rows` 0fr→1fr, no library).

