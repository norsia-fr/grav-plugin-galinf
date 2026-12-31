/* Galinf — gallery component (shared by the gallery page + article page).
 * Step 1: feed + justified layout + infinite scroll + lazy loading.
 * Step 2: DOM virtualization / recycling (tile pool, ~bounding).
 * Step 3: PhotoSwipe v5 lightbox (dataSource) + "View the article" button.
 * Step 4: bar above the global gallery (position, starting image,
 *         thumbnail size, order); the criterion (date or manual folder
 *         order) is set on the admin side (data-field).
 * Block 4: article page mode (data-route) — source = a single article,
 *          upload order, and "View the article" button hidden (we are there).
 * Vanilla JS, no dependency except PhotoSwipe (dynamic ESM). */
(function () {
  'use strict';

  /* Canonical order: asc | desc | random | commented
     ('recent'/'oldest' = legacy aliases). */
  var ORDERS = ['desc', 'asc', 'random', 'commented', 'commented_asc', 'most_commented', 'least_commented'];
  function normSort(s) {
    if (s === 'oldest') return 'asc';
    return ORDERS.indexOf(s) >= 0 ? s : 'desc';
  }

  /* ---- visitor texts (i18n) ----
     The server injects data-i18n = { lang, dicts } (classes/I18n.php).
     lang set = language declared in Grav, imposed. Otherwise the choice is
     made here from the browser: the page is cached, the server cannot do
     it. English as a last resort. Formats recognized in the texts: {name}
     and the ICU plural {n, plural, =0{…} one{…} other{…}} (# = the number).
     Shared with galinf-lightbox.js: window.galinfI18n. */
  function makeI18n(root) {
    var conf = {};
    try { conf = JSON.parse(root.dataset.i18n || '{}') || {}; } catch (e) {}
    var dicts = conf.dicts || {};
    var lang = conf.lang || '', locale = lang;
    if (!lang) {
      var prefs = (navigator.languages && navigator.languages.length)
        ? navigator.languages : [navigator.language || ''];
      for (var i = 0; i < prefs.length && !lang; i++) {
        var code = String(prefs[i] || '').toLowerCase().split('-')[0];
        if (dicts[code]) { lang = code; locale = prefs[i]; }
      }
    }
    if (!dicts[lang]) lang = dicts.en ? 'en' : (Object.keys(dicts)[0] || 'en');
    if (!locale) locale = lang;
    var dict = dicts[lang] || {};
    var rules = null, numFmt = null;
    try { rules = new Intl.PluralRules(locale); numFmt = new Intl.NumberFormat(locale); } catch (e) {}

    function num(n) { return numFmt ? numFmt.format(n) : String(n); }

    /* Index of the closing brace matching the one at position i. */
    function closing(s, i) {
      for (var d = 0, j = i; j < s.length; j++) {
        if (s.charAt(j) === '{') d++;
        else if (s.charAt(j) === '}' && --d === 0) return j;
      }
      return -1;
    }

    function plural(opts, n, params) {
      var cat = rules ? rules.select(n) : (n === 1 ? 'one' : 'other');
      var exact = null, byCat = null, other = null, re = /\s*(=\d+|[a-z]+)\s*\{/g, m;
      while ((m = re.exec(opts))) {
        var start = re.lastIndex - 1, end = closing(opts, start);
        if (end < 0) break;
        var txt = opts.slice(start + 1, end);
        if (m[1] === '=' + n) exact = txt;
        else if (m[1] === cat) byCat = txt;
        else if (m[1] === 'other') other = txt;
        re.lastIndex = end + 1;
      }
      var pick = exact !== null ? exact : byCat !== null ? byCat : (other || '');
      return format(pick.replace(/#/g, num(n)), params);
    }

    function format(s, params) {
      var out = '', i = 0;
      while (i < s.length) {
        var c = s.charAt(i);
        if (c !== '{') { out += c; i++; continue; }
        var end = closing(s, i);
        if (end < 0) { out += s.slice(i); break; }
        var body = s.slice(i + 1, end), parts = body.split(',');
        var name = parts[0].trim(), v = params ? params[name] : undefined;
        if (parts.length > 2 && parts[1].trim() === 'plural') {
          out += plural(body.slice(body.indexOf(',', body.indexOf(',') + 1) + 1), Number(v) || 0, params);
        } else if (v === undefined) {
          out += '{' + body + '}';
        } else {
          out += typeof v === 'number' ? num(v) : String(v);
        }
        i = end + 1;
      }
      return out;
    }

    return {
      lang: lang,
      locale: locale,
      num: num,
      t: function (key, params) {
        var s = dict[key];
        return typeof s === 'string' ? format(s, params) : key;
      }
    };
  }

  /* ---- addresses: this site only ----
     Everything the component loads or links to comes from attributes of the
     container and from JSON responses. The plugin writes them, but any
     `.galinf-gallery` element found in the page is initialized, including
     one typed by an author in a page's content — where Grav lets a <div>
     through but no script. So no address is trusted: each must resolve to
     THIS origin over http(s), and the code modules to the plugin's own
     files. Returns the absolute address, or '' when it is refused. */
  function sameOrigin(url) {
    if (typeof url !== 'string' || url === '') return '';
    try {
      var u = new URL(url, window.location.href);
      if ((u.protocol !== 'http:' && u.protocol !== 'https:') || u.origin !== window.location.origin) return '';
      return u.href;
    } catch (e) {
      return '';
    }
  }
  /* Same, and the path must end with `pattern` (a file the plugin ships). */
  function ownFile(url, pattern) {
    var href = sameOrigin(url);
    if (!href) return '';
    return pattern.test(new URL(href).pathname) ? href : '';
  }
  window.galinfUrl = { sameOrigin: sameOrigin, ownFile: ownFile };

  var PSWP_LIGHTBOX = /\/plugins\/galinf\/assets\/photoswipe\/photoswipe-lightbox\.esm\.min\.js$/;
  var PSWP_CORE     = /\/plugins\/galinf\/assets\/photoswipe\/photoswipe\.esm\.min\.js$/;

  window.galinfI18n = function (root) {
    return root._galinfI18n || (root._galinfI18n = makeI18n(root));
  };

  function init(root) {
    var i18n = window.galinfI18n(root), t = i18n.t;
    var feed      = sameOrigin(root.dataset.feed);
    var base      = root.dataset.base || '';
    var article   = root.dataset.route || null;   // article page mode if set
    // Order: asc | desc | random (old recent/oldest aliases tolerated).
    var sort      = normSort(root.dataset.sort);
    // Server criterion: date | folder (admin manual order).
    var field     = root.dataset.field === 'folder' ? 'folder' : 'date';
    var batch     = parseInt(root.dataset.batch, 10) || 80;
    var rowHeight = parseInt(root.dataset.rowHeight, 10) || 220;
    // 0 is a valid spacing (images touching): only a missing value falls
    // back on the default.
    var gap       = parseInt(root.dataset.gap, 10);
    if (isNaN(gap) || gap < 0) gap = 6;
    var MARGIN      = parseInt(root.dataset.margin, 10) || 500;
    var loop        = root.dataset.loop === '1';
    // Metadata buffer: number of items kept ahead beyond the last rendered
    // tile (0 = unlimited → the whole index in the background).
    var lookahead   = parseInt(root.dataset.lookahead, 10);
    if (isNaN(lookahead) || lookahead < 0) lookahead = 800;

    var runway     = root.querySelector('.galinf-runway');
    var status     = root.querySelector('.galinf-status');
    // Not a container written by the plugin (no runway, or a feed that is
    // not on this site): left alone.
    if (!runway || !feed) return;
    // Page without an origin of its own: Admin2's page preview (2.2.40+, an
    // iframe sandboxed without allow-same-origin). The browser refuses it
    // the feed and the lightbox's modules: say so instead of asking forever.
    if (window.origin === 'null') {
      if (status) status.textContent = t('NO_PREVIEW');
      return;
    }
    /* ---- bar above the global gallery (if enabled), always fixed:
         [≡] Start at [1]      Image 55 ───|──────── of 179      [▫▪■] [Default ▾] [↓]
       - [≡] hides the bar down to a small tab: [≡] 55 / 179;
       - "Start at": the gallery's first image, typed in; never moves
         on its own;
       - the position (image at the top of the screen) and its mark only
         INFORM: nothing there can be grabbed, so nothing suggests that
         moving them would scroll the gallery;
       - thumbnail size (3 presets, display only) and the order: a criterion
         (menu) plus a direction (button, greyed for random).
       Built here, in the chosen language: the server only lists the
       orders offered (data-sort-options), so none of its words are in the
       page HTML — summaries, meta description and Grav's Markdown export
       stay clean. The visitor's choices (bar hidden or not, size) are
       remembered in the browser. Article galleries: no bar. ---- */
    // order → [criterion, direction]; and back.
    var ORDER_OF = {
      desc: ['date', 'desc'], asc: ['date', 'asc'], random: ['random', ''],
      commented: ['cdate', 'desc'], commented_asc: ['cdate', 'asc'],
      most_commented: ['ccount', 'desc'], least_commented: ['ccount', 'asc']
    };
    var CRITERIA = ['date', 'random', 'cdate', 'ccount'];
    // "Default" = the criterion set in the admin (date or the site's order).
    var CRIT_KEYS = {
      date: 'SORT_DEFAULT', random: 'SORT_RANDOM',
      cdate: 'SORT_COMMENT_DATE', ccount: 'SORT_COMMENT_COUNT'
    };
    var DIR_KEYS = {
      desc: field === 'folder' ? 'DIR_SITE_REVERSE' : 'DIR_NEWEST',
      asc: field === 'folder' ? 'DIR_SITE' : 'DIR_OLDEST',
      commented: 'DIR_COMMENTED', commented_asc: 'DIR_COMMENTED_ASC',
      most_commented: 'DIR_MOST', least_commented: 'DIR_LEAST'
    };
    function orderFor(crit, dir) {
      for (var o in ORDER_OF) {
        if (ORDER_OF[o][0] === crit && (crit === 'random' || ORDER_OF[o][1] === dir)) return o;
      }
      return 'desc';
    }
    var offered = (root.dataset.sortOptions || '').split(',').filter(function (v) {
      return ORDER_OF.hasOwnProperty(v);
    });
    var criteria = CRITERIA.filter(function (c) {
      return offered.some(function (o) { return ORDER_OF[o][0] === c; });
    });

    // Thumbnail sizes: factors of the admin's row height, like the
    // browser's zoom (more or fewer images per row, same files).
    var SIZES = [{ k: 's', f: 0.7, key: 'SIZE_SMALL' }, { k: 'm', f: 1, key: 'SIZE_NORMAL' },
                 { k: 'l', f: 1.4, key: 'SIZE_LARGE' }];
    var sizeIdx = 1;
    function store(k, v) { try { localStorage.setItem(k, v); } catch (e) {} }
    function stored(k) { try { return localStorage.getItem(k); } catch (e) { return null; } }

    var startPos = 1;          // position of the first image (start= of the feed)
    var toolbar = null, toggleBtn = null, startInput = null, mini = null;
    var posNow = null, posText = null, totalNow = null, track = null, trackSkip = null, trackSeen = null, trackMark = null;
    var sizeBtn = null, sortSelect = null, dirBtn = null;
    var barTop = 0, collapsed = false;
    // Direction kept when going through "random" and back (manual page
    // order: the site's own order first).
    var lastDir = field === 'folder' ? 'asc' : 'desc';

    var SVG = 'http://www.w3.org/2000/svg';
    function icon(rects) {
      var svg = document.createElementNS(SVG, 'svg');
      svg.setAttribute('viewBox', '0 0 20 16');
      svg.setAttribute('width', '20');
      svg.setAttribute('height', '16');
      svg.setAttribute('aria-hidden', 'true');
      svg.setAttribute('focusable', 'false');
      rects.forEach(function (r) {
        var el = document.createElementNS(SVG, 'rect');
        el.setAttribute('x', r[0]); el.setAttribute('y', r[1]);
        el.setAttribute('width', r[2]); el.setAttribute('height', r[3]);
        el.setAttribute('rx', '1');
        svg.appendChild(el);
      });
      return svg;
    }
    function span(cls) { var s = document.createElement('span'); s.className = cls; return s; }
    function button(cls) {
      var b = document.createElement('button');
      b.type = 'button';
      b.className = cls;
      return b;
    }

    if (!article && criteria.length) {
      toolbar = document.createElement('div');
      toolbar.className = 'galinf-toolbar';
      barTop = Math.max(0, parseInt(root.dataset.barTop, 10) || 0);
      toolbar.style.top = barTop + 'px';

      // Left: [≡] (and, bar hidden, "55 / 179").
      var left = span('galinf-tb-left');
      toggleBtn = button('galinf-toggle');
      toggleBtn.appendChild(icon([[2, 2, 16, 2], [2, 7, 16, 2], [2, 12, 16, 2]]));
      left.appendChild(toggleBtn);
      startInput = document.createElement('input');
      startInput.type = 'text';
      startInput.className = 'galinf-start-input';
      startInput.inputMode = 'numeric';
      startInput.autocomplete = 'off';
      startInput.value = i18n.num(1);
      startInput.style.width = '4ch';   // until the total is known (setTotal)
      startInput.title = t('START_FIELD');
      startInput.setAttribute('aria-label', t('START_FIELD'));
      mini = span('galinf-mini');
      left.appendChild(mini);
      toolbar.appendChild(left);

      // Centre: "[1] ━━━|55──── 179": the starting image (the only field),
      // the progress with the position on it, the total. Shown once the
      // total is known (setTotal).
      var centre = span('galinf-tb-centre');
      centre.style.visibility = 'hidden';
      track = span('galinf-track');
      track.setAttribute('role', 'img');       // its label: "55 / 179"
      trackSkip = span('galinf-track-skip');   // images before the start
      trackSeen = span('galinf-track-seen');   // from the start to the position
      trackMark = span('galinf-track-mark');
      posNow = span('galinf-pos');
      posText = span('galinf-pos-text');
      posNow.appendChild(posText);
      trackMark.appendChild(posNow);
      track.appendChild(trackSkip);
      track.appendChild(trackSeen);
      track.appendChild(trackMark);
      totalNow = span('galinf-total');
      centre.appendChild(startInput);
      centre.appendChild(track);
      centre.appendChild(totalNow);
      toolbar.appendChild(centre);

      // Right: size, then order (criterion + direction).
      var right = span('galinf-tb-right');
      sizeBtn = button('galinf-size');
      // Three squares of growing size; the current one is filled (CSS).
      sizeBtn.appendChild(icon([[1, 10, 4, 4], [7, 7, 6, 6], [14, 4, 5, 9]]));
      right.appendChild(sizeBtn);
      sortSelect = document.createElement('select');
      sortSelect.className = 'galinf-sort';
      sortSelect.setAttribute('aria-label', t('SORT_LABEL'));
      criteria.forEach(function (c) {
        var o = document.createElement('option');
        o.value = c;
        o.textContent = t(CRIT_KEYS[c]);
        sortSelect.appendChild(o);
      });
      right.appendChild(sortSelect);
      dirBtn = button('galinf-dir');
      right.appendChild(dirBtn);
      toolbar.appendChild(right);

      // Visitor's choices, then the admin's default.
      var sz = stored('galinf-thumb-size');
      SIZES.forEach(function (s, i) { if (s.k === sz) sizeIdx = i; });
      var bar = stored('galinf-bar');
      collapsed = bar ? bar === 'closed' : root.dataset.barClosed === '1';

      root.insertBefore(toolbar, runway);
    }
    /* Page background, for the bar (opaque, so the images scrolling under
       it do not show through) and the galinf-dark class (dark rendering of
       the open sort <select>, color-scheme). Texts simply inherit the
       theme's color — and that color is the reliable clue: a theme always
       makes its text readable on its background, so light text means a
       dark background and the other way round.
       The background is looked for up the ancestors (first opaque color),
       but kept only if it agrees with the text: a light page can be
       painted by an image or a gradient (background-image, no color), or
       by an element that is not an ancestor, while a dark color sits
       further up (html…). Otherwise: white under dark text, near black
       under light text.
       Colors converted to RGB through a 1 px canvas: getComputedStyle can
       return any format (rgb, oklch from daisyUI/Tailwind, color()…), the
       canvas resolves them all. */
    var paintBar = (function () {
      var cv = document.createElement('canvas');
      cv.width = cv.height = 1;
      var ctx = cv.getContext('2d', { willReadFrequently: true });
      if (!ctx) return function () {};
      function rgba(c) {
        ctx.clearRect(0, 0, 1, 1);
        ctx.fillStyle = '#fff';   // resets the parser (safe color)
        ctx.fillStyle = c;
        ctx.fillRect(0, 0, 1, 1);
        return ctx.getImageData(0, 0, 1, 1).data;
      }
      function dark(d) { return (0.2126 * d[0] + 0.7152 * d[1] + 0.0722 * d[2]) / 255 < 0.5; }
      return function () {
        var darkPage = !dark(rgba(getComputedStyle(root).color));
        var bg = null, el = root, cs, d;
        while (el && el.nodeType === 1) {
          cs = getComputedStyle(el);
          d = rgba(cs.backgroundColor);
          if (d[3] > 127) { bg = d; break; }           // first really opaque color
          if (cs.backgroundImage && cs.backgroundImage !== 'none') break;   // image, gradient: unknown
          el = el.parentElement;
        }
        root.classList.toggle('galinf-dark', darkPage);
        if (!toolbar) return;
        // A custom property: the CSS gives it to the whole bar, or only
        // to the tab when the bar is hidden.
        toolbar.style.setProperty('--galinf-bar-bg', (bg && dark(bg) === darkPage)
          ? 'rgb(' + bg[0] + ',' + bg[1] + ',' + bg[2] + ')'
          : (darkPage ? '#111' : '#fff'));
      };
    })();
    paintBar();
    /* Light/dark switch of the theme (a button setting a class or a
       data-* attribute on <html> or <body>, whatever its name) or of the
       system: painted again at once, then once the theme's own color
       transitions are over. */
    var paintT = null;
    function repaint() {
      paintBar();
      clearTimeout(paintT);
      paintT = setTimeout(paintBar, 400);
    }
    if (window.MutationObserver) {
      var mo = new MutationObserver(repaint);
      mo.observe(document.documentElement, { attributes: true });
      if (document.body) mo.observe(document.body, { attributes: true });
    }
    if (window.matchMedia) {
      var mq = window.matchMedia('(prefers-color-scheme: dark)');
      if (mq.addEventListener) mq.addEventListener('change', repaint);
    }

    var items = [];
    var rendered = new Map();
    var pool = [];
    var cursor = null, seed = null;
    var total = 0;             // server-side image total (progress)
    var lastBg = 0, bgTimer = null;   // spacing of background fills
    var lastFetch = 0;                 // global anti-burst floor (mod_evasive)
    var hasMore = true, loading = false;
    // Feed generation, incremented on every order change: a response sent
    // before the change is ignored WITHOUT touching `loading`, which then
    // describes the new order's request (otherwise a second request without
    // a cursor went out in parallel → duplicate batch).
    var gen = 0;
    var lastWidth = 0;
    var lightbox = null;

    /* ---- network ---- */
    function buildUrl(lim) {
      var u = new URL(feed, window.location.origin);
      u.searchParams.set('limit', lim || batch);
      if (article) {
        u.searchParams.set('route', article);     // images of this article
      } else {
        u.searchParams.set('sort', sort);
        u.searchParams.set('field', field);
        if (sort === 'random' && seed) u.searchParams.set('seed', seed);
      }
      if (cursor) u.searchParams.set('cursor', cursor);
      else if (startPos > 1) u.searchParams.set('start', startPos);
      return u.toString();
    }

    var retryDelay = 1200;
    /* 503 from the feed: the site cannot read its index (PHP without
       SQLite3, say). One message, then one try every 5 minutes, only while
       the tab is visible — not the quick retries meant for a passing
       network or anti-DoS hiccup. */
    var UNAVAILABLE_RETRY = 300000, pausedUntil = 0, unavailable = false, retryT = null;
    function retryLater() {
      clearTimeout(retryT);
      retryT = setTimeout(function again() {
        if (document.hidden) {
          document.addEventListener('visibilitychange', function shown() {
            if (document.hidden) return;
            document.removeEventListener('visibilitychange', shown);
            again();
          });
          return;
        }
        pausedUntil = 0;
        update();
      }, UNAVAILABLE_RETRY);
    }
    function loadNext(urgent) {
      if (loading || !hasMore || Date.now() < pausedUntil) return;
      loading = true;
      lastFetch = Date.now();
      var reqGen = gen;
      // priority:'high': this small JSON drives the scroll — it goes ahead of
      // the images in the browser's queue (hint ignored if unsupported).
      // Background fill: bigger batches (200) → fewer requests to the same
      // URI (some anti-DoS such as mod_evasive block bursts).
      fetch(buildUrl(urgent ? batch : 200), { priority: 'high' })
        .then(function (r) {
          if (!r.ok) { var err = new Error('HTTP ' + r.status); err.status = r.status; throw err; }
          return r.json();
        })
        .then(function (d) {
          if (reqGen !== gen) return;   // order changed in the meantime
          if (unavailable) {
            unavailable = false;
            statusKey = '';
            if (status) status.textContent = '';
          }
          // First batch after a change of order or starting image: the old
          // images stayed on screen until now (no blank flash).
          if (swapPending) {
            swapPending = false;
            rendered.forEach(function (tile) { tile._want = null; tile.style.display = 'none'; pool.push(tile); });
            rendered.clear();
            items = [];
            runway.style.height = '0px';
            if (status) status.textContent = '';
            posKey = '';
            scrollToGallery();
          }
          (d.items || []).forEach(function (it) {
            // Images are stored on this site: any other address is dropped.
            var full = sameOrigin(it.full_url);
            if (!full || !(it.width > 0) || !(it.height > 0)) return;
            items.push({ thumb: sameOrigin(it.thumb_url) || full, full: full, route: String(it.article_route || ''),
                         title: it.article_title || '', rw: it.width, rh: it.height,
                         animated: !!it.animated, comments: it.comments | 0,
                         x: 0, y: 0, w: 0, h: 0 });
          });
          cursor  = d.next_cursor;
          if (d.seed) seed = d.seed;
          if (typeof d.total === 'number') total = d.total;
          // Actual starting position (bounded by the server to the total).
          if (typeof d.start === 'number' && d.start >= 1) { startPos = d.start; syncStart(); }
          if (typeof d.total === 'number') setTotal(d.total);
          hasMore = !!d.next_cursor;
          loading = false;
          retryDelay = 1200;   // success → backoff reset
          layout();
          update();
        })
        .catch(function (e) {
          if (reqGen !== gen) return;
          loading = false;
          if (e && e.status === 503) {
            if (!unavailable && window.console) console.warn('[galinf] gallery unavailable, next try in 5 minutes');
            unavailable = true;
            pausedUntil = Date.now() + UNAVAILABLE_RETRY;
            statusKey = 'unavailable';
            if (status) status.textContent = t('UNAVAILABLE');
            retryLater();
            return;
          }
          if (window.console) console.error('[galinf]', e);
          // Retry automatically (without this, standing still at the wall,
          // nothing restarted the load), with a PROGRESSIVE delay: if the
          // server is temporarily blocking (anti-DoS), insisting every 1.2 s
          // keeps the block going — spacing out up to 15 s lets it expire.
          setTimeout(update, retryDelay);
          retryDelay = Math.min(retryDelay * 2, 15000);
        });
    }

    /* ---- justified layout ---- */
    /* Usable width, rounded DOWN: clientWidth rounds to the nearest pixel,
       so a fractional width (browser zoom, a percentage-wide theme) could
       put the last tile of a row half a pixel past the bar above. */
    function runwayWidth() {
      return Math.floor(runway.getBoundingClientRect().width);
    }

    function layout() {
      var W = runwayWidth();
      if (!W) return;
      lastWidth = W;
      // Row height: the admin's, times the size chosen in the bar.
      var rowH = Math.round(rowHeight * (toolbar ? SIZES[sizeIdx].f : 1));
      var y = 0, i = 0, n = items.length;
      while (i < n) {
        var row = [], ratioSum = 0, j = i;
        while (j < n) {
          ratioSum += items[j].rw / items[j].rh;
          row.push(j); j++;
          if (ratioSum * rowH + gap * (row.length - 1) >= W) break;
        }
        var incomplete = (j >= n) && (ratioSum * rowH + gap * (row.length - 1)) < W;
        var h = incomplete ? rowH : (W - gap * (row.length - 1)) / ratioSum;
        var x = 0;
        for (var k = 0; k < row.length; k++) {
          var it = items[row[k]];
          var w = (it.rw / it.rh) * h;
          // Both edges rounded (not the width): the gaps stay even, and the
          // last tile of a full row ends exactly at the right edge, never a
          // pixel past it.
          var left = Math.round(x);
          var right = (!incomplete && k === row.length - 1) ? W : Math.round(x + w);
          it.x = left; it.y = Math.round(y);
          it.w = right - left; it.h = Math.round(h);
          x += w + gap;
        }
        y += h + gap;
        i = j;
      }
      runway.style.height = Math.ceil(y) + 'px';
    }

    /* ---- virtualization ---- */
    function visibleRange() {
      var rect = runway.getBoundingClientRect();
      // Margin in proportion to the thumbnail size: as many rows ready
      // off screen whatever the size.
      var margin = toolbar ? Math.round(MARGIN * SIZES[sizeIdx].f) : MARGIN;
      var top = -rect.top - margin;
      var bottom = -rect.top + window.innerHeight + margin;
      var n = items.length;
      if (n === 0) return [0, -1];
      var lo = 0, hi = n - 1, a = n;
      while (lo <= hi) {
        var mid = (lo + hi) >> 1;
        if (items[mid].y + items[mid].h >= top) { a = mid; hi = mid - 1; } else { lo = mid + 1; }
      }
      var b = a - 1;
      for (var k = a; k < n; k++) { if (items[k].y > bottom) break; b = k; }
      return [a, b];
    }

    function acquireTile() {
      var tile = pool.pop();
      if (!tile) {
        tile = document.createElement('a');
        tile.className = 'galinf-tile';
        var img = document.createElement('img');
        img.decoding = 'async';
        img.loading = 'lazy';
        tile.appendChild(img);
        // Comment count badge (hidden if 0).
        var badge = document.createElement('span');
        badge.className = 'galinf-count';
        badge.style.display = 'none';
        tile.appendChild(badge);
        runway.appendChild(tile);
      }
      tile.style.display = '';
      return tile;
    }

    function configure(tile, it, idx, onScreen) {
      tile.href = it.full;
      tile.dataset.index = idx;
      tile.setAttribute('data-route', it.route);
      tile.style.transform = 'translate(' + it.x + 'px,' + it.y + 'px)';
      tile.style.width = it.w + 'px';
      tile.style.height = it.h + 'px';
      var img = tile.firstChild;
      // Comments badge (corner bubble, only if > 0).
      var badge = tile.lastChild;
      if (it.comments > 0) {
        badge.textContent = it.comments;
        badge.style.display = '';
      } else {
        badge.style.display = 'none';
      }
      // Network priority: high on screen, low in the pre-render margin.
      img.fetchPriority = onScreen ? 'high' : 'low';
      if (tile._want !== it.thumb) {
        tile._want = it.thumb;
        img.alt = it.title;
        // Immediate visual state: never show an image already seen.
        img.onload = img.onerror = null;
        if (it.animated) {
          tile.classList.remove('galinf-loading');   // gif: no spinner
          img.removeAttribute('src');
        } else {
          tile.classList.add('galinf-loading');       // spinner
        }
        // Immediate load: an image in the browser cache (scrolling back up)
        // shows with no latency.
        startLoad(tile, img, it);
      }
    }

    function startLoad(tile, img, it) {
      if (it.animated) {
        // Gif: progressive fill, no spinner.
        img.onload = img.onerror = null;
        img.src = it.thumb;
        return;
      }
      img.onload = function () {
        if (tile._want === it.thumb) tile.classList.remove('galinf-loading');
      };
      img.onerror = function () {
        if (tile._want !== it.thumb) return;
        // Transient failure (unstable network): ONE retry after a pause.
        if (!it._retried) {
          it._retried = true;
          setTimeout(function () {
            if (tile._want === it.thumb) { img.removeAttribute('src'); img.src = it.thumb; }
          }, 1000);
        } else if (it.thumb !== it.full) {
          // Second failure: the thumbnail file is gone from disk
          // (galinf-thumbs/ folder emptied by hand, partial restore…) while
          // the index still references it. Fall back on the original,
          // remembered on the item: the strip and the lightbox follow it, and
          // the tile will not retry the thumbnail when back on screen.
          it.thumb = it.full;
          tile._want = it.full;
          img.src = it.full;
        } else {
          tile.classList.remove('galinf-loading');
        }
      };
      img.src = it.thumb;
    }

    function update() {
      var range = visibleRange();
      var a = range[0], b = range[1];
      rendered.forEach(function (tile, idx) {
        if (idx < a || idx > b) {
          tile._want = null;
          tile.style.display = 'none';
          pool.push(tile);
          rendered.delete(idx);
        }
      });
      // Bounds of the REAL viewport (without the pre-render margin): tiles
      // really on screen load with high priority, those in the margin with
      // low priority → visible slots fill first.
      var vRect = runway.getBoundingClientRect();
      var vTop = -vRect.top;
      var vBottom = -vRect.top + window.innerHeight;
      var lastSeen = -1;   // rank of the last image really on screen
      for (var k = a; k <= b; k++) {
        var tile = rendered.get(k);
        if (!tile) { tile = acquireTile(); rendered.set(k, tile); }
        var it = items[k];
        var onScreen = (it.y + it.h >= vTop) && (it.y <= vBottom);
        if (onScreen) lastSeen = k;
        configure(tile, it, k, onScreen);
      }
      renderStatus(lastSeen);
      renderPosition();

      if (hasMore && !loading) {
        // Metadata buffer, DECOUPLED from the scroll: `lookahead` items are
        // kept ahead beyond the last rendered tile. lookahead=0 → unlimited:
        // the whole index (light JSON) loads in the background.
        var ahead = items.length - 1 - b;
        if (lookahead === 0 || ahead < lookahead) {
          var wallRect = runway.getBoundingClientRect();
          var now0 = Date.now();
          if (wallRect.bottom < window.innerHeight + 600) {
            // Urgent (the user is waiting) but with a ~350 ms floor:
            // mod_evasive counts per URI without the query string (every
            // batch = the same "page") and blocks beyond a few hits/second.
            if (now0 - lastFetch >= 350) {
              loadNext(true);
            } else if (!bgTimer) {
              bgTimer = setTimeout(function () { bgTimer = null; update(); }, 400);
            }
          } else {
            // Background fill: spaced out (≥ 700 ms between requests) so as
            // not to hammer the same URI (triggers server anti-DoS).
            var now = Date.now();
            if (now - lastBg >= 700) {
              lastBg = now;
              loadNext(false);
            } else if (!bgTimer) {
              bgTimer = setTimeout(function () { bgTimer = null; update(); }, 750);
            }
          }
        }
      }
    }

    /* ---- bottom-of-page indicator (main gallery only): rendered on EVERY
       scroll frame, so visible as soon as the bottom of what is displayed is
       reached. It tells visitors WHERE THEY ARE — rank of the last image on
       screen out of the total returned by the feed — not how much metadata
       is loaded (the buffer is always hundreds of images ahead). At the end:
       full counter, full bar. Under an article gallery, nothing: its end is
       visible on its own. ---- */
    var statusKey = '';
    function renderStatus(lastSeen) {
      if (!status || article || unavailable) return;
      var rect = runway.getBoundingClientRect();
      var atWall = rect.bottom < window.innerHeight + 300;
      // Waiting for a batch: the last known image is already on screen.
      var waiting = hasMore && lastSeen >= items.length - 1;
      var seen = hasMore ? lastSeen + 1 : items.length;
      var key = (!atWall || !items.length) ? '' : seen + ':' + total + ':' + (waiting ? 'w' : hasMore ? 'm' : 'e');
      // With the bar, the position is up there: down here, only the wait
      // for the next batch.
      if (toolbar && key !== '' && !waiting) key = '';
      if (key === statusKey) return;   // avoids rebuilding the DOM on every frame
      statusKey = key;
      if (key === '') { status.textContent = ''; return; }
      if (toolbar) { setStatus(t('LOADING'), null); return; }
      var all = total > 0 ? total : (hasMore ? 0 : items.length);
      if (!all) {
        // Total not known yet: indeterminate bar.
        setStatus(t('LOADING'), null);
        return;
      }
      seen = Math.min(seen, all);
      setStatus(t(waiting ? 'COUNT_WAITING' : 'COUNT', { seen: seen, total: all }),
        Math.min(100, Math.round(seen / all * 100)));
    }

    /* ---- position in the bar: the image at the top of the screen, just
       under the bar, counted from the start of the order — a gallery
       started at image 2,500 shows 2,500 first. Information only: the flag
       follows the scroll, nothing there can be grabbed. ---- */
    var posKey = '', swapPending = false;
    /* Rank of the first image whose bottom is below `line` (px from the
       top of the runway). */
    function itemAt(line) {
      var lo = 0, hi = items.length - 1, a = items.length - 1;
      while (lo <= hi) {
        var mid = (lo + hi) >> 1;
        if (items[mid].y + items[mid].h > line) { a = mid; hi = mid - 1; } else { lo = mid + 1; }
      }
      return a;
    }
    /* Line under the bar, in runway coordinates (negative while the
       gallery's top is still lower on the screen). */
    function barLine() {
      return toolbar.getBoundingClientRect().bottom - runway.getBoundingClientRect().top;
    }
    function pct(p) { return total > 1 ? (Math.min(p, total) - 1) / (total - 1) * 100 : 0; }
    /* Rank of the image at the bar, for the position only: counted across
       each row as it goes by (not row by row), and over the last screenful
       the line slides from the bar down to the bottom of the screen — the
       last image is reached exactly at the end of the gallery, without a
       jump. */
    function currentRank() {
      var r = runway.getBoundingClientRect(), top = toolbar.getBoundingClientRect().bottom;
      var line = top - r.top, view = window.innerHeight - top;
      if (!hasMore && view > 0) {
        var left = r.bottom - window.innerHeight;       // still to scroll
        var span = Math.min(view, r.height - view);     // short gallery: all of it
        line += view * (span > 0 ? 1 - Math.max(0, Math.min(1, left / span)) : 1);
      }
      var a = itemAt(line), b = a, y = items[a].y;
      while (a > 0 && items[a - 1].y === y) a--;
      while (b < items.length - 1 && items[b + 1].y === y) b++;
      var part = Math.max(0, Math.min(1, (line - y) / (items[a].h + gap)));
      return Math.min(b, a + Math.floor(part * (b - a + 1)));
    }
    var flagLen = 0, flagW = 0;
    function renderPosition() {
      if (!posNow || swapPending || !items.length || !(total > 0)) return;
      var pos = Math.min(startPos + currentRank(), total);
      var trackW = track.clientWidth;
      var key = pos + ':' + total + ':' + startPos + ':' + trackW;
      if (key === posKey) return;
      posKey = key;
      posText.textContent = i18n.num(pos);
      var from = pct(startPos), to = pct(pos);
      trackSkip.style.width = from + '%';
      trackSeen.style.left = from + '%';
      trackSeen.style.width = Math.max(0, to - from) + '%';
      trackMark.style.left = to + '%';
      // The flag flies to the right of its pole, or to the left where it
      // would go past the end of the line. Measured only when the number of
      // characters changes (digits all have the same width).
      if (posText.textContent.length !== flagLen || !flagW) {
        flagLen = posText.textContent.length;
        flagW = posNow.offsetWidth;
      }
      trackMark.classList.toggle('galinf-flip', to / 100 * trackW + flagW > trackW);
      var label = t('POSITION_SHORT', { pos: pos, total: total });
      mini.textContent = label;
      track.setAttribute('aria-label', label);
    }

    /* Total known (first batch), and again on each new order (the total of
       a commented order is smaller). */
    function setTotal(n) {
      total = n;
      if (!toolbar) return;
      totalNow.textContent = i18n.num(n);
      // Width of the largest number: the bar does not move with the start.
      startInput.style.width = (i18n.num(n).length + 1) + 'ch';
      toolbar.querySelector('.galinf-tb-centre').style.visibility = '';
      posKey = '';
    }

    /* Starting image: typed number applied after a short pause (so that
       typing "2500" does not start the gallery at 2, 25 and 250 first),
       or at once with Enter. The same number again with Enter: back to the
       top of the gallery. */
    var startT = null;
    function startAt(n, delay) {
      clearTimeout(startT);
      startT = setTimeout(function () {
        startT = null;
        if (!(n >= 1)) return;
        if (total > 0) n = Math.min(n, total);
        startInput.value = i18n.num(n);   // 9999 typed → the last image's number
        if (n !== startPos || swapPending) reset(sort, n);
        else if (!delay) scrollToGallery();
      }, delay);
    }
    function typedStart() { return parseInt(startInput.value.replace(/\D/g, ''), 10); }
    function syncStart() {
      if (startInput && document.activeElement !== startInput) startInput.value = i18n.num(startPos);
    }

    /* Thumbnail size: the image under the bar stays in place (like the
       browser's zoom), the rest is laid out again around it. */
    function setSize(idx) {
      var line = barLine(), anchor = -1, frac = 0;
      if (line > 0 && items.length) {
        anchor = itemAt(line);
        var it = items[anchor];
        frac = Math.max(0, Math.min(1, (line - it.y) / (it.h || 1)));
      }
      sizeIdx = idx;
      store('galinf-thumb-size', SIZES[idx].k);
      syncSize();
      layout();
      if (anchor >= 0) {
        var it2 = items[anchor];
        window.scrollTo(0, window.pageYOffset + (it2.y + frac * it2.h - line));
      }
      posKey = '';
      update();
    }
    function syncSize() {
      sizeBtn.className = 'galinf-size galinf-size-' + SIZES[sizeIdx].k;
      var label = t('SIZE', { size: t(SIZES[sizeIdx].key) });
      sizeBtn.title = label;
      sizeBtn.setAttribute('aria-label', label);
    }

    /* Bar shown / hidden (small tab). The bar keeps its height (its
       hidden parts keep their room): the gallery under it never moves. */
    function setCollapsed(c, remember) {
      collapsed = c;
      if (remember) store('galinf-bar', c ? 'closed' : 'open');
      syncBar();
      posKey = '';
      renderPosition();
    }
    function syncBar() {
      toolbar.classList.toggle('galinf-collapsed', collapsed);
      toggleBtn.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
      var label = t(collapsed ? 'BAR_SHOW' : 'BAR_HIDE');
      toggleBtn.title = label;
      toggleBtn.setAttribute('aria-label', label);
    }

    /* Back to the top of the gallery (the bar at its place, under the
       theme's own header if any), only if the visitor is further down. */
    function scrollToGallery() {
      var top = root.getBoundingClientRect().top - barTop;
      if (top < 0) window.scrollTo(0, window.pageYOffset + top);
    }

    /* Text (never interpreted as HTML) + progress bar;
       pct null = indeterminate bar. */
    function setStatus(text, pct) {
      status.textContent = text;
      var bar = document.createElement('span');
      bar.className = 'galinf-bar';
      var fill = document.createElement('span');
      fill.className = 'galinf-bar-fill' + (pct === null ? ' galinf-bar-indet' : '');
      if (pct !== null) fill.style.width = pct + '%';
      bar.appendChild(fill);
      status.appendChild(bar);
    }

    /* ---- order or starting image change (gallery page only). Same
       order: the random seed is kept, so a starting number always leads
       to the same image for this visitor. New order: from the beginning.
       The images on screen stay until the first new batch arrives. */
    function reset(newSort, newStart) {
      newSort = normSort(newSort);
      var sameOrder = newSort === sort;
      sort = newSort;
      startPos = Math.max(1, newStart || 1);
      gen++;
      swapPending = true;
      cursor = null; hasMore = true; loading = false;
      pausedUntil = 0;   // the visitor's own action: one try at once
      if (!sameOrder) seed = null;
      statusKey = '';
      syncOrder();
      syncStart();
      loadNext(true);
    }

    /* Menu and direction button reflect the current order. */
    function syncOrder() {
      if (!sortSelect) return;
      var cd = ORDER_OF[sort] || ORDER_OF.desc;
      sortSelect.value = cd[0];
      // Initial order not offered in the menu (written by hand): shown as
      // nothing selected rather than as another order.
      if (sortSelect.value !== cd[0]) sortSelect.selectedIndex = -1;
      if (cd[1]) lastDir = cd[1];
      dirBtn.disabled = !cd[1];
      dirBtn.textContent = cd[1] === 'asc' ? '↑' : '↓';
      var label = cd[1] ? t(DIR_KEYS[sort]) : t('DIR_NONE');
      dirBtn.title = label;
      dirBtn.setAttribute('aria-label', label);
    }

    /* ---- PhotoSwipe ---- */
    function openLightbox(index) {
      if (!lightbox) return false;
      var dataSource = items.map(function (it) {
        return { src: it.full, msrc: it.thumb, width: it.rw, height: it.rh,
                 alt: it.title, _route: it.route };
      });
      lightbox.loadAndOpen(index, dataSource);
      return true;
    }

    function setupLightbox() {
      // Code modules: only the PhotoSwipe files shipped with the plugin.
      var lbUrl = ownFile(root.dataset.pswpLightbox, PSWP_LIGHTBOX);
      var coreUrl = ownFile(root.dataset.pswpCore, PSWP_CORE);
      if (!lbUrl || !coreUrl) return;
      import(lbUrl).then(function (mod) {
        var PhotoSwipeLightbox = mod.default;
        lightbox = new PhotoSwipeLightbox({
          pswpModule: function () { return import(coreUrl); },
          loop: loop,
          bgOpacity: 0.9,
          // No zoom button: clicking the image already zooms.
          zoom: false,
          closeTitle: t('CLOSE'),
          arrowPrevTitle: t('PREVIOUS'),
          arrowNextTitle: t('NEXT'),
          errorMsg: t('IMAGE_ERROR')
        });
        // Counter of the global gallery: position in the order and total
        // (« 2 500 / 5 432 »), not rank among the images loaded so far.
        if (!article) {
          lightbox.on('uiElementCreate', function (e) {
            if (!e.data || e.data.name !== 'counter') return;
            e.data.onInit = function (el, pswp) {
              pswp.on('change', function () {
                el.innerText = i18n.num(startPos + pswp.currIndex) + pswp.options.indexIndicatorSep
                  + i18n.num(total > 0 ? total : pswp.getNumItems());
              });
            };
          });
        }
        lightbox.addFilter('thumbBounds', function (thumbBounds, itemData, index) {
          var tile = rendered.get(index);
          if (tile) { var r = tile.getBoundingClientRect(); return { x: r.left, y: r.top, w: r.width }; }
          return thumbBounds;
        });
        // All the additional UI (top bar, buttons, captions/sidebar…) lives
        // in the separate galinf-lightbox.js module, hooked in here.
        if (window.galinfLightboxUI) {
          window.galinfLightboxUI(lightbox, root);
        }
        lightbox.init();
      }).catch(function (e) { if (window.console) console.error('[galinf] PhotoSwipe:', e); });
    }

    runway.addEventListener('click', function (e) {
      var tile = e.target.closest ? e.target.closest('.galinf-tile') : null;
      if (!tile) return;
      var idx = parseInt(tile.dataset.index, 10);
      if (isNaN(idx)) return;
      if (openLightbox(idx)) e.preventDefault();
    });

    /* ---- events ---- */
    if (sortSelect) {
      syncOrder();
      sortSelect.addEventListener('change', function () {
        reset(orderFor(sortSelect.value, lastDir), 1);
      });
      dirBtn.addEventListener('click', function () {
        var cd = ORDER_OF[sort];
        if (cd && cd[1]) reset(orderFor(cd[0], cd[1] === 'asc' ? 'desc' : 'asc'), 1);
      });

      startInput.addEventListener('focus', function () { startInput.select(); });
      // Left without a valid number: the current start comes back.
      startInput.addEventListener('blur', function () {
        if (!startT) startInput.value = i18n.num(startPos);
      });
      startInput.addEventListener('input', function () {
        var n = typedStart();
        if (n >= 1) startAt(n, 800);
        else { clearTimeout(startT); startT = null; }
      });
      startInput.addEventListener('keydown', function (e) {
        if (e.key === 'Enter') {
          e.preventDefault();
          var n = typedStart();
          if (n >= 1) startAt(n, 0);
        } else if (e.key === 'Escape') {
          clearTimeout(startT);
          startT = null;
          startInput.value = i18n.num(startPos);
          startInput.blur();
        }
      });

      toggleBtn.addEventListener('click', function () { setCollapsed(!collapsed, true); });
      // Small → normal → large → small…
      sizeBtn.addEventListener('click', function () { setSize((sizeIdx + 1) % SIZES.length); });
      syncBar();
      syncSize();
    }

    var ticking = false;
    window.addEventListener('scroll', function () {
      if (!ticking) { ticking = true; requestAnimationFrame(function () { ticking = false; update(); }); }
    }, { passive: true });

    // The gallery's own width can change without the window being resized
    // (page scrollbar appearing once the gallery is taller than the
    // screen, theme layout): the layout follows it.
    // Laid out at the next frame, not inside the observer: the new height
    // can show or hide the page scrollbar, which changes the width again —
    // done inside the callback, the browser reports a "ResizeObserver loop".
    if (window.ResizeObserver) {
      var roFrame = 0;
      new ResizeObserver(function () {
        if (roFrame) return;
        roFrame = requestAnimationFrame(function () {
          roFrame = 0;
          if (runwayWidth() && runwayWidth() !== lastWidth) { layout(); update(); }
        });
      }).observe(runway);
    }

    var rT;
    window.addEventListener('resize', function () {
      clearTimeout(rT);
      rT = setTimeout(function () {
        if (runwayWidth() !== lastWidth) { layout(); }
        update();
      }, 150);
    });

    setupLightbox();
    loadNext();
  }

  var roots = document.querySelectorAll('.galinf-gallery');
  for (var i = 0; i < roots.length; i++) init(roots[i]);
})();
