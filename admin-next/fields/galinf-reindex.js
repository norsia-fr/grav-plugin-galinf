/**
 * Galinf — custom field of the "Maintenance" block.
 *
 * Shows the index stats and a list of actions (reindexes, purge). Reindexes
 * go through POST /galinf/reindex-batch: short chained batches, with
 * progress and the option to stop. Action field without a value: it takes
 * no part in saving the form.
 *
 * Placed three times in the Maintenance tab, one per section (see
 * PART_OF_NAME). Deleting the data before uninstalling is a separate field
 * (galinf-uninstall.js), in its own section.
 *
 * Under the figures, a box lists the images left without a thumbnail, each
 * with why (beyond system.images.max_pixels, too heavy for PHP's memory,
 * abnormal JPEG, unknown). Those the server can shrink are offered for it
 * (POST /galinf/shrink, one image per request): the original is replaced.
 */
const TAG = window.__GRAV_FIELD_TAG;

// Texts: Admin Next dictionary (PLUGIN_GALINF.MAINT.* keys, ICU format), in
// the user's language. Admin Next's formatter rejects HTML tags in a
// message: the markup is added here and passed as a parameter ({count},
// {warning}, {setting}).
const I18N = () => window.__GRAV_I18N;
const T = (key, params) => (I18N() ? I18N().t('PLUGIN_GALINF.MAINT.' + key, params) : key);
const has = (key) => !!I18N()?.has('PLUGIN_GALINF.MAINT.' + key);
const locale = () => I18N()?.locale || undefined;
const num = (n, digits = 0) => new Intl.NumberFormat(locale(), { maximumFractionDigits: digits }).format(n);
const dateTime = (ts) => new Date(ts * 1000).toLocaleString(locale(), { dateStyle: 'short', timeStyle: 'short' });

// Line icons (inline SVG: the admin's icon fonts do not cross the shadow
// DOM). Color = currentColor.
const ICONS = {
    all: '<path d="M13 2 3 14h9l-1 8 10-12h-9l1-8z"/>',
    index: '<path d="M21 12a9 9 0 1 1-3-6.7"/><path d="M21 3v6h-6"/>',
    missing: '<rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="9" cy="9" r="2"/><path d="m21 15-5-5L5 21"/>',
    force: '<path d="m17 2 4 4-4 4"/><path d="M3 11V9a4 4 0 0 1 4-4h14"/><path d="m7 22-4-4 4-4"/><path d="M21 13v2a4 4 0 0 1-4 4H3"/>',
    scratch: '<ellipse cx="12" cy="5" rx="9" ry="3"/><path d="M3 5v14c0 1.7 4 3 9 3s9-1.3 9-3V5"/><path d="M3 12c0 1.7 4 3 9 3s9-1.3 9-3"/>',
    purge: '<path d="M3 6h18"/><path d="M8 6V4h8v2"/><path d="m19 6-1 14H6L5 6"/><path d="M10 11v5M14 11v5"/>',
    shuffle: '<path d="M16 3h5v5"/><path d="M4 20 21 3"/><path d="M21 16v5h-5"/><path d="m15 15 6 6"/><path d="M4 4l5 5"/>',
    orphans: '<path d="M21 15a2 2 0 0 1-2 2H8l-5 4V6a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/><path d="m10 9 4 4M14 9l-4 4"/>',
};
const icon = (id) => `<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor"
    stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">${ICONS[id] || ''}</svg>`;

// Grouping for display: everyday upkeep on one side, rebuilds (long or
// destructive) on the other.
const GROUPS = [
    { part: 'routine', title: 'GROUP_ROUTINE', ids: ['all', 'index', 'missing', 'purge', 'orphans', 'shuffle'] },
    { part: 'rebuild', title: 'GROUP_REBUILD', ids: ['force', 'scratch'] },
];

// Visual signal of an action (`kind`):
//   heavy  = heavy operation, keeping the server busy for long → red;
//   delete = permanent deletion → orange (confirmation asked).
const KINDS = {
    heavy: 'KIND_HEAVY',
    delete: 'KIND_DELETE',
};

// `mode` = value sent to /galinf/reindex-batch; `purge` = purge of orphan
// thumbnails (alone, or at the end of "Run all"). Texts: keys ACT_<ID>,
// ACT_<ID>_DESC and, if `confirm`, ACT_<ID>_CONFIRM.
const ACTIONS = [
    { id: 'all', mode: 'missing', purge: true, primary: true, est: 'missing' },
    { id: 'index', mode: 'index', est: 'index' },
    { id: 'missing', mode: 'missing', est: 'missing' },
    { id: 'force', mode: 'force', kind: 'heavy', est: 'force', confirm: true },
    { id: 'scratch', mode: 'scratch', kind: 'delete', est: 'missing', confirm: true },
    { id: 'purge', purge: true, kind: 'delete', confirm: true },
    // Orphan comments (page gone, or image gone from its page — nothing
    // deletes them on its own): one request, POST /galinf/purge-orphan-comments.
    { id: 'orphans', orphans: true, kind: 'delete', confirm: true },
    // New precomputed shuffle for the "random" order (shared mode only):
    // one request, POST /galinf/shuffle.
    { id: 'shuffle', shuffle: true },
];
const actText = (a, suffix = '') => T('ACT_' + a.id.toUpperCase() + suffix);

// The Maintenance tab places this field three times, one per section; its
// name says which part it shows: maintenance_stats (figures and notices),
// maintenance_routine and maintenance_rebuild (their actions). Another name
// shows everything. The three share one state (module level): an operation
// started in one section disables the buttons of the others, and the figures
// follow what was done.
const PART_OF_NAME = { maintenance_stats: 'stats', maintenance_routine: 'routine', maintenance_rebuild: 'rebuild' };
const partOf = (action) => GROUPS.find((g) => g.ids.includes(action.id))?.part;

const S = {
    stats: null,
    loading: false,    // stats request on its way (tiles show "—", not "unavailable")
    noSqlite: false,   // PHP without SQLite3 (stats)
    busy: false,
    sel: new Set(),      // ticked image_path values
    errors: new Map(),   // image_path → failure message
    shrink: null,        // { done, total, current } during a shrink
    result: null,        // { kind: 'ok'|'stopped'|'error', title, text, part } — stays displayed until "Close"
    job: null,           // { title, done, total, images, thumbs, route, stop, phase, part }
};
const VIEWS = new Set();
const renderAll = () => VIEWS.forEach((v) => v._render());

// The neighboring "Uninstall" field just deleted the data: the display is
// reset WITHOUT querying the server (the stats request would immediately
// recreate an empty database).
window.addEventListener('galinf-data-removed', () => {
    S.stats = { total: 0, last_indexed_at: null, missing_thumbs: null, last_runs: {},
                orphan_comments: S.stats?.orphan_comments };
    S.result = null;
    renderAll();
});

// ─── API ──────────────────────────────────────────
const apiUrl = (path) => (window.__GRAV_API_SERVER_URL || '') + (window.__GRAV_API_PREFIX || '/api/v1') + path;
async function api(method, path, body) {
    const headers = {};
    const token = window.__GRAV_API_TOKEN;
    if (token) headers['X-API-Token'] = token;   // not Authorization: Bearer (FastCGI)
    if (body) headers['Content-Type'] = 'application/json';
    const opts = { method, headers };
    if (body) opts.body = JSON.stringify(body);
    const resp = await fetch(apiUrl(path), opts);
    if (!resp.ok) throw new Error('HTTP ' + resp.status);
    const json = await resp.json();
    return json.data || json;
}

async function loadStats() {
    S.loading = true;
    renderAll();
    try {
        S.stats = await api('GET', '/galinf/stats');
        // PHP without SQLite3: nothing can be read or run (notice).
        S.noSqlite = !!S.stats?.sqlite_missing;
        if (S.noSqlite) {
            S.stats = null;
            S.loading = false;
            renderAll();
            return;
        }
        // The stats only carry the first 20: multiple selection needs the
        // full list.
        const m = S.stats?.missing_thumbs;
        if (m && (m.listed ?? 0) > (m.items || []).length) {
            S.stats.missing_thumbs = await api('GET', '/galinf/missing-thumbs');
        }
    } catch (e) {
        S.stats = null;
    }
    S.loading = false;
    renderAll();
}

class GalinfReindexField extends HTMLElement {
    constructor() {
        super();
        this._field = null;
        this._value = null;
        this.attachShadow({ mode: 'open' });
    }

    set field(v) { this._field = v; }
    get field() { return this._field; }
    set value(v) { this._value = v; }   // action field: value ignored
    get value() { return this._value; }

    get _part() {
        return PART_OF_NAME[String(this._field?.name ?? '').split('.').pop()] || 'all';
    }
    _shows(part) { return this._part === 'all' || this._part === part; }

    connectedCallback() {
        VIEWS.add(this);
        this._render();
        // First of the three on the tab's opening: fresh figures (not during
        // an operation, which reloads them when it ends).
        if (VIEWS.size === 1 && !S.busy && !S.shrink) loadStats();
        // Admin language changed without a reload: render again.
        this._unsubLocale = I18N()?.subscribe?.(() => this._render());
    }

    disconnectedCallback() {
        VIEWS.delete(this);
        this._unsubLocale?.();
    }

    // Shrinks the given images in place, one per request.
    async _shrinkPaths(paths) {
        if (S.busy || S.shrink || !paths.length) return;
        const m = S.stats.missing_thumbs;
        const ok = await (window.__GRAV_DIALOGS?.confirm({
            title: T('SHRINK_CONFIRM_TITLE', { n: paths.length }),
            message: T('SHRINK_CONFIRM_TEXT'),
            confirmLabel: T('SHRINK_CONFIRM_BUTTON'),
            variant: 'destructive',
        }) ?? Promise.resolve(false));
        if (!ok) return;

        S.result = null;
        S.shrink = { done: 0, total: paths.length, current: null };
        renderAll();
        let success = 0;
        for (const path of paths) {
            const started = Date.now();
            S.shrink.current = path;
            renderAll();
            try {
                const res = await api('POST', '/galinf/shrink', { image_path: path });
                if (res.ok && res.thumb) {
                    success++;
                    S.errors.delete(path);
                    S.sel.delete(path);
                    const done = m.items.find((i) => i.image_path === path);
                    m.items = m.items.filter((i) => i.image_path !== path);
                    m.count = Math.max(0, m.count - 1);
                    m.listed = Math.max(0, m.listed - 1);
                    if (done && m.by_issue?.[done.issue]) m.by_issue[done.issue]--;
                    if (done?.issue === 'pixels') m.over_limit = Math.max(0, m.over_limit - 1);
                } else {
                    S.errors.set(path, res.ok ? T('SHRINK_NO_THUMB') : this._shrinkError(res));
                }
            } catch (e) {
                S.errors.set(path, e.message);
            }
            S.shrink.done++;
            renderAll();
            // Never more than ~3 requests/s to the same URI (server anti-DoS),
            // including when failures come back instantly.
            const wait = 350 - (Date.now() - started);
            if (wait > 0) await new Promise((r) => setTimeout(r, wait));
        }
        S.shrink = null;

        const failed = paths.length - success;
        S.result = {
            kind: failed ? 'error' : 'ok',
            title: T(failed ? 'SHRINK_DONE_FAILED' : 'SHRINK_DONE'),
            text: T(failed ? 'SHRINK_DONE_TEXT_FAILED' : 'SHRINK_DONE_TEXT',
                    { ok: success, total: paths.length, failed }),
            part: 'stats',
        };
        renderAll();
    }

    // Server refusal: its code (e.g. 'not_writable') gives the
    // SHRINK_ERR_NOT_WRITABLE key; missing or unknown code → raw message.
    _shrinkError(res) {
        const key = res.code ? 'SHRINK_ERR_' + String(res.code).toUpperCase() : '';
        if (key && has(key)) return T(key);
        return res.error || T('SHRINK_ERR_FAILED');
    }

    _humanSize(bytes) {
        const units = T('SIZE_UNITS').split(',');
        let n = bytes, i = 0;
        while (n >= 1024 && i < units.length - 1) { n /= 1024; i++; }
        return num(n, 1) + ' ' + units[i];
    }

    // Runs a block action: batched reindex, then purge if any. One operation
    // at a time.
    async _run(action) {
        if (S.busy || S.shrink) return;
        if (action.confirm) {
            const ok = await (window.__GRAV_DIALOGS?.confirm({
                title: T('CONFIRM_TITLE', { action: actText(action) }),
                message: action.orphans
                    ? T('ACT_ORPHANS_CONFIRM', this._orphans())
                    : actText(action, '_CONFIRM'),
                confirmLabel: actText(action),
                variant: 'destructive',
            }) ?? Promise.resolve(false));
            if (!ok) return;
        }

        S.busy = true;
        S.result = null;
        S.job = { title: actText(action), done: 0, total: 0, images: 0, thumbs: 0, route: '',
                      stop: false, phase: action.mode ? 'index' : (action.orphans || action.shuffle ? 'single' : 'purge'),
                      started: Date.now(), part: partOf(action) };
        renderAll();

        const parts = [];
        try {
            if (action.mode) {
                let offset = 0;
                let res;
                do {
                    const started = Date.now();
                    res = await api('POST', '/galinf/reindex-batch',
                        { mode: action.mode, offset, action: action.id });
                    offset = res.offset;
                    Object.assign(S.job, { done: res.offset, total: res.total, route: res.route });
                    S.job.images += res.images;
                    S.job.thumbs += res.thumbs_created;
                    renderAll();
                    // Never more than ~3 requests/s to the same URI (server anti-DoS).
                    const wait = 350 - (Date.now() - started);
                    if (!res.done && wait > 0) await new Promise((r) => setTimeout(r, wait));
                } while (!res.done && !S.job.stop);

                parts.push(T('PART_ARTICLES', { articles: S.job.done, images: S.job.images }));
                if (S.job.thumbs) parts.push(T('PART_THUMBS', { n: S.job.thumbs }));
                if (res.pruned) parts.push(T('PART_PRUNED', { n: res.pruned }));
            }
            if (action.purge && !S.job.stop) {
                // Batched purge as well (server side: one thumbnail folder
                // after another, ~2 s per call), resumed from `cursor`.
                Object.assign(S.job, { phase: 'purge', done: 0, total: 0, deleted: 0, freed: 0,
                                           purgeStarted: Date.now() });
                renderAll();
                let cursor = '';
                let p;
                do {
                    const started = Date.now();
                    p = await api('POST', '/galinf/purge-thumbs', { cursor });
                    cursor = p.cursor;
                    Object.assign(S.job, { done: p.processed, total: p.total, deleted: p.deleted, freed: p.freed });
                    renderAll();
                    // Never more than ~3 requests/s to the same URI (server anti-DoS).
                    const wait = 350 - (Date.now() - started);
                    if (!p.done && wait > 0) await new Promise((r) => setTimeout(r, wait));
                } while (!p.done && !S.job.stop);
                parts.push(T('PART_PURGED', { n: p.deleted, size: this._humanSize(p.freed) }));
            }
            if (action.shuffle) {
                const r = await api('POST', '/galinf/shuffle', {});
                parts.push(T('PART_SHUFFLED', { n: r.images }));
            }
            if (action.orphans) {
                const o = await api('POST', '/galinf/purge-orphan-comments', {});
                parts.push(T('PART_ORPHANS', { pages: o.pages, images: o.images }));
            }
            const stopped = S.job.stop;
            parts.push(T('PART_DURATION', { duration: this._duration((Date.now() - S.job.started) / 1000) }));
            S.result = {
                kind: stopped ? 'stopped' : 'ok',
                title: T(stopped ? 'RESULT_STOPPED' : 'RESULT_DONE', { action: actText(action) }),
                text: parts.join(T('SEP')) + '.' + (stopped ? ' ' + T('RESULT_STOPPED_HINT') : ''),
                part: partOf(action),
            };
        } catch (e) {
            S.result = { kind: 'error', title: T('RESULT_FAILED', { action: actText(action) }), text: e.message + '.',
                         part: partOf(action) };
        } finally {
            S.busy = false;
            S.job = null;
            S.sel.clear();
            S.errors.clear();
            await loadStats();
        }
    }

    // Orphan comments reported by the stats: of vanished pages, of vanished
    // images, and their total.
    _orphans() {
        const o = S.stats?.orphan_comments || {};
        const pages = Number(o.pages) || 0, images = Number(o.images) || 0;
        return { pages, images, total: pages + images };
    }

    _duration(seconds) {
        if (seconds < 1) return T('DURATION_UNDER_1S');
        if (seconds < 90) return num(Math.round(seconds)) + ' s';
        if (seconds < 5400) return num(Math.round(seconds / 60)) + ' min';
        return num(seconds / 3600, 1) + ' h';
    }

    // Line shown under each action: its last FULL run on this site (date,
    // duration, volumes), logged by the server. Never run → estimate on a
    // Raspberry Pi 5, announced as such.
    _lastRunLine(action) {
        if (!S.stats) return '';
        const run = (S.stats.last_runs || {})[action.id];
        if (action.orphans) {
            // What there is to delete now, then the last run if any.
            const o = this._orphans();
            const now = o.total ? T('ORPHANS_COUNT', o) : T('ORPHANS_NONE');
            return run
                ? now + ' ' + T('LAST_RUN', { when: dateTime(run.at), duration: this._duration(run.seconds),
                                              what: T('LAST_RUN_ORPHANS', { n: run.deleted }) })
                : now;
        }
        if (action.shuffle && S.stats.random_mode === 'live') {
            return T('SHUFFLE_LIVE_NOTE');
        }
        if (action.shuffle) {
            return run
                ? T('LAST_RUN', { when: dateTime(run.at), duration: this._duration(run.seconds),
                                  what: T('PART_SHUFFLED', { n: run.images }) })
                : T('NEVER_RUN');
        }
        if (run) {
            const what = action.id === 'purge'
                ? T('LAST_RUN_PURGE', { n: run.deleted, size: this._humanSize(run.freed) })
                : T('LAST_RUN_INDEX', { images: run.images, thumbs: run.thumbs });
            return T('LAST_RUN', { when: dateTime(run.at), duration: this._duration(run.seconds), what });
        }
        // Figures given per 1,000 images, easy to scale to one's own volume
        // (measured on 08/17/2026: ~3 ms per image reread, ~195 ms per
        // thumbnail made).
        return action.est ? T('EST_' + action.est.toUpperCase()) : T('NEVER_RUN');
    }

    // Report of the last operation: stays displayed until "Close" or until
    // another action is started.
    _resultHtml() {
        const r = S.result;
        if (!r || S.job || S.shrink || !this._shows(r.part)) return '';
        return `
            <div class="notice result ${({ ok: 'ok', stopped: 'warn', error: 'bad' })[r.kind] || 'info'}" role="status">
                <strong class="title">${this._esc(r.title)}</strong>
                <span>${this._esc(r.text)}</span>
                <button id="close" class="btn">${T('CLOSE')}</button>
            </div>`;
    }

    _jobHtml() {
        const j = S.job;
        if (!j || !this._shows(j.part)) return '';
        const pct = j.total ? Math.round(j.done / j.total * 100) : 0;
        if (j.phase === 'single') {
            // A single short request: no progress to show, nothing to stop.
            return `
            <div class="prog job" role="status">
                <strong>${this._esc(j.title)} — ${T('JOB_STARTING')}</strong>
            </div>`;
        }
        const purge = j.phase === 'purge';
        const head = purge
            ? (j.total ? T('JOB_FOLDER', { n: Math.min(j.done + 1, j.total), total: j.total }) : T('JOB_PURGING'))
            : (j.total ? T('JOB_ARTICLE', { n: Math.min(j.done + 1, j.total), total: j.total }) : T('JOB_STARTING'));
        const since = purge ? j.purgeStarted : j.started;
        return `
            <div class="prog job" role="status">
                <strong>${this._esc(j.title)} — ${head}</strong>
                <span>${purge
                    ? T('PART_PURGED', { n: j.deleted, size: this._humanSize(j.freed) })
                    : T('JOB_PROGRESS', { images: j.images, thumbs: j.thumbs }) + (j.route ? ' — ' + this._esc(j.route) : '')}.
                ${j.done > 0 && j.done < j.total
                    ? T('JOB_REMAINING', { duration: this._duration((Date.now() - since) / 1000 * (j.total - j.done) / j.done) }) : ''}
                ${T('JOB_KEEP_OPEN')}</span>
                <div class="bar"><div style="width:${pct}%"></div></div>
                <button id="stop" class="btn" ${j.stop ? 'disabled' : ''}>
                    ${T(j.stop ? (purge ? 'JOB_STOPPING_FOLDER' : 'JOB_STOPPING') : 'JOB_STOP')}</button>
            </div>`;
    }

    _actionsHtml() {
        const off = S.busy || S.shrink || S.noSqlite ? 'disabled' : '';
        const row = (a) => `
            <div class="action ${a.primary ? 'primary' : ''} ${a.kind || ''}">
                <span class="chip">${icon(a.id)}</span>
                <div class="what"><strong>${actText(a)}${a.kind
                    ? ` <b class="badge ${a.kind}">${T(KINDS[a.kind])}</b>` : ''}</strong><span>${actText(a, '_DESC')}</span>
                    <em>${this._lastRunLine(a)}</em></div>
                <button class="act ${a.primary ? 'primary' : ''} ${a.kind || ''}"
                    data-id="${a.id}" ${off || (a.orphans && !this._orphans().total) || (a.shuffle && S.stats?.random_mode === 'live') ? 'disabled' : ''}>${actText(a)}</button>
            </div>`;
        // On its own (one section per group), the section's title names it.
        return GROUPS.filter((g) => this._shows(g.part)).map((g) => `
            <div class="group">
                ${this._part === 'all' ? `<h4>${T(g.title)}</h4>` : ''}
                ${g.ids.map((id) => row(ACTIONS.find((a) => a.id === id))).join('')}
            </div>`).join('');
    }

    // PHP without SQLite3 (an extension a system update can remove): the
    // gallery answers "temporarily unavailable", say what to do.
    _sqliteHtml() {
        if (!S.noSqlite) return '';
        return `<div class="notice bad" role="alert">
            <strong class="title">${T('SQLITE_MISSING_TITLE')}</strong> ${T('SQLITE_MISSING_TEXT')}</div>`;
    }

    // No page chosen yet (default after installing): say where to choose.
    _scopeHtml() {
        if (!S.stats?.scope_empty) return '';
        return `<div class="notice info" role="status">
            <strong class="title">${T('SCOPE_EMPTY_TITLE')}</strong> ${T('SCOPE_EMPTY_TEXT')}</div>`;
    }

    // Comment captcha that cannot work (Form plugin missing, Turnstile keys
    // not set): visitors cannot post, say why.
    _captchaHtml() {
        const issue = S.stats?.captcha_issue;
        if (!issue) return '';
        return `<div class="notice bad" role="status">
            <strong class="title">${T('CAPTCHA_ISSUE_TITLE')}</strong> ${T('CAPTCHA_ISSUE_' + String(issue).toUpperCase())}</div>`;
    }

    // Route options refused (written by hand or through the API): the
    // default is used instead, say which ones.
    _routeHtml() {
        const keys = S.stats?.route_issues || [];
        if (!keys.length) return '';
        return `<div class="notice warn" role="status">
            <strong class="title">${T('ROUTE_ISSUE_TITLE')}</strong> ${T('ROUTE_ISSUE_TEXT', { keys: keys.map((k) => this._esc(k)).join(', ') })}
            ${this._details(T('ROUTE_ISSUE_MORE'))}</div>`;
    }

    // [galinf-article] lists naming images their article does not have
    // (typo, image renamed or deleted): those names are ignored, say which.
    // Title on its own line, the explanation in full (it is what to look
    // for), then one numbered line per name with a link to its article's
    // editor.
    _selectionHtml() {
        const sel = S.stats?.selection_missing;
        const items = sel?.items || [];
        if (!items.length) return '';
        const more = (sel.count || 0) - items.length;
        const lines = items.flatMap((i) => (i.names || []).map((n) => `<li><span class="name"><strong>${this._esc(n)}</strong> — ${
            this._editLink(i.route, sel.lang)}</span></li>`));
        return `<div class="notice warn missing selection" role="status">
            <strong class="title">${T('SELECTION_MISSING_TITLE')}</strong>
            <p>${T('SELECTION_MISSING_TEXT')}</p>
            <p class="more">${T('SELECTION_MISSING_MORE')}</p>
            <ol>${lines.join('')}</ol>
            ${more > 0 ? `<p class="note">${T('MISSING_MORE', { n: more })}</p>` : ''}
        </div>`;
    }

    // Link to a page's editor in Admin Next (the address its own page list
    // uses: <admin>/pages/edit<route>, ?lang= on a multilingual site). A
    // plain click moves Admin Next's router instead of reloading the admin;
    // a click with a modifier key still opens a new tab.
    _editLink(route, lang) {
        const base = String(window.__GRAV_ADMIN_BASE ?? '').replace(/\/+$/, '');
        const path = String(route).startsWith('/') ? String(route) : '/' + route;
        const href = `${base}/pages/edit${path.split('/').map(encodeURIComponent).join('/')}`
            + (lang ? `?lang=${encodeURIComponent(lang)}` : '');
        return `<a class="edit" href="${this._esc(href)}" title="${this._esc(T('SELECTION_EDIT'))}">${this._esc(path)}</a>`;
    }

    // The explanation a reader needs once: folded under "Details", the
    // sentence to act on stays visible.
    _details(text) {
        return text ? `<details><summary>${T('DETAILS')}</summary><p>${text}</p></details>` : '';
    }

    // Figures header of the block: three markers readable at a glance.
    _tilesHtml() {
        if (!S.stats && S.loading) {
            return `<div class="tiles">${['TILE_INDEXED', 'TILE_LAST', 'TILE_MISSING'].map((k) =>
                `<div class="tile"><b>—</b><span>${T(k, { n: 2 })}</span></div>`).join('')}</div>`;
        }
        if (!S.stats) return `<div class="tiles"><div class="tile wide"><b>—</b><span>${T('STATS_UNAVAILABLE')}</span></div></div>`;
        const ts = S.stats.last_indexed_at;
        const when = ts ? dateTime(ts) : T('NEVER');
        const total = S.stats.total ?? 0;
        const missing = S.stats.missing_thumbs?.count ?? 0;
        return `
            <div class="tiles">
                <div class="tile"><b>${num(total)}</b><span>${T('TILE_INDEXED', { n: total })}</span></div>
                <div class="tile"><b>${when}</b><span>${T('TILE_LAST')}</span></div>
                <div class="tile ${missing ? 'warn' : ''}"><b>${num(missing)}</b><span>${T('TILE_MISSING', { n: missing })}</span></div>
            </div>`;
    }

    _esc(s) {
        return String(s).replace(/[&<>"']/g, (c) => (
            { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]
        ));
    }

    _mp(n) {
        return num(n / 1e6, 1);
    }

    // Why an image has no thumbnail, and what can be done (texts WHY_*).
    _issueText(i, m) {
        const mb = (bytes) => num(Math.round((bytes || 0) / 1048576));
        switch (i.issue) {
            case 'pixels':
                return T('WHY_PIXELS', { mp: this._mp(m.max_pixels), setting: '<code>system.images.max_pixels</code>' });
            // Shrinking decodes the whole original: what refused the
            // thumbnail would refuse the shrink too (advice, no button).
            case 'memory_cap':
            case 'memory_refused':
                return (i.issue === 'memory_cap'
                    ? T('WHY_MEMORY_CAP', { need: mb(i.need), cap: mb(m.memory_cap) })
                    : T('WHY_MEMORY_REFUSED', { need: mb(i.need), left: mb(Math.max(0, i.left)) })) + ' '
                    + (i.target_width
                        ? T('WHY_SHRINK_ELSEWHERE', { width: i.target_width, height: i.target_height })
                        : T('WHY_SHRINK_ELSEWHERE_NOSIZE'));
            case 'scans':
                return T('WHY_SCANS');
            default:
                return T('WHY_UNKNOWN');
        }
    }

    // Images left without a thumbnail: the gallery serves the original
    // instead.
    _missingHtml() {
        const m = S.stats?.missing_thumbs;
        if (!m || !m.count) return '';
        const items = m.items || [];
        const locked = S.busy || !!S.shrink;
        const off = locked ? 'disabled' : '';
        // Decided by the server: a size to shrink to, the memory to do it,
        // under 100 MP (beyond, listed, not offered).
        const canShrink = (i) => !!i.can_shrink;
        const reducible = items.filter(canShrink);
        const selected = reducible.filter((i) => S.sel.has(i.image_path));

        const rows = items.map((i) => {
            const path = this._esc(i.image_path);
            const err = S.errors.get(i.image_path);
            return `
            <li>
                ${canShrink(i)
                    ? `<input type="checkbox" class="pick" data-path="${path}" ${off}
                        ${S.sel.has(i.image_path) ? 'checked' : ''}>`
                    : '<span class="nopick"></span>'}
                <span class="name"><span class="path">${path}</span> — ${i.width} × ${i.height}
                (${this._mp(i.width * i.height)} MP)
                <span class="why">${this._issueText(i, m)}</span>
                ${canShrink(i) && i.target_width
                    ? `<span class="target">${T('MISSING_TARGET', { width: i.target_width, height: i.target_height })}</span>` : ''}
                ${i.too_large ? `<span class="err">${T('MISSING_TOO_LARGE')}</span>` : ''}
                ${S.shrink?.current === i.image_path ? `<span class="doing">${T('SHRINK_DOING')}</span>` : ''}
                ${err ? `<span class="err">${this._esc(T('SHRINK_FAILED', { reason: err }))}</span>` : ''}</span>
                ${canShrink(i)
                    ? `<button class="btn risky one" data-path="${path}" ${off}>${T('SHRINK')}</button>` : ''}
            </li>`;
        }).join('');
        const listed = m.listed ?? 0;
        const more = listed > items.length
            ? `<li><span class="nopick"></span><span class="name">${T('MISSING_MORE', { n: listed - items.length })}</span></li>` : '';

        // "3 too large (pixels), 8 too heavy for memory, 1 abnormal JPEG".
        const by = m.by_issue || {};
        const parts = [
            ['pixels', 'MISSING_N_PIXELS'],
            ['memory', 'MISSING_N_MEMORY'],
            ['scans', 'MISSING_N_SCANS'],
            ['unknown', 'MISSING_N_UNKNOWN'],
        ].map(([k, key]) => [k === 'memory' ? (by.memory_cap || 0) + (by.memory_refused || 0) : (by[k] || 0), key])
            .filter(([n]) => n > 0)
            .map(([n, key]) => T(key, { n }));

        const tools = reducible.length ? `
            <p class="note">${T('MISSING_NOTE', { warning: `<strong>${T('MISSING_NOTE_WARNING')}</strong>` })}</p>
            <div class="tools">
                <label><input type="checkbox" id="all" ${off}
                    ${selected.length === reducible.length ? 'checked' : ''}> ${T('SELECT_ALL')}</label>
                <button id="sel" class="btn risky" ${off || (selected.length ? '' : 'disabled')}>
                    ${T('SHRINK_SELECTION', { n: selected.length })}</button>
            </div>
            ${S.shrink ? `
            <div class="prog" role="status">
                <strong>${T('SHRINK_PROGRESS_TITLE', { n: Math.min(S.shrink.done + 1, S.shrink.total), total: S.shrink.total })}</strong>
                <span>${T('SHRINK_PROGRESS_TEXT', { n: S.shrink.done })}</span>
                <div class="bar"><div style="width:${Math.round(S.shrink.done / S.shrink.total * 100)}%"></div></div>
            </div>` : ''}` : '';

        return `
            <div class="notice warn missing thumbs">
                ${listed ? `<p class="head">${T('MISSING_HEAD', { count: `<strong>${T('MISSING_COUNT', { n: listed })}</strong>` })}
                    ${parts.length ? `<span class="by">${parts.join(', ')}.</span>` : ''}</p>` : ''}
                ${m.pending ? `<p class="pending">${T('MISSING_PENDING', { n: m.pending, action: `<strong>${T('ACT_MISSING')}</strong>` })}</p>` : ''}
                ${tools}
                ${listed ? `<ul>${rows}${more}</ul>` : ''}
            </div>`;
    }

    _render() {
        this.shadowRoot.innerHTML = `
            <style>
                /* Admin Next theme tokens (inherited through the shadow DOM),
                   with fallbacks: the block follows the admin's light/dark
                   theme and accent color. No color is written in hex below:
                   a hex value does not change with the theme. */
                /* Width capped: on a wide screen, descriptions keep a
                   readable line length and buttons stay next to them. */
                :host {
                    display: block;
                    max-width: 56rem;
                    --g-fg: var(--foreground, currentColor);
                    --g-primary: var(--primary, #2563eb);
                    --g-on-primary: var(--primary-foreground, #fff);
                    --g-border: var(--border, rgba(128, 128, 128, .35));
                    --g-input: var(--input, var(--g-border));
                    --g-card: var(--card, transparent);
                    --g-muted: var(--muted, rgba(128, 128, 128, .12));
                    --g-soft: var(--muted-foreground, #6b7280);
                    --g-danger: var(--destructive, #dc2626);
                    --g-success: var(--success, #15803d);
                    --g-warning: var(--warning, #d97706);
                    /* Text shades: the four colors are fills; mixed toward
                       the theme's own text color they stay readable on a
                       light or a dark background alike. */
                    --g-info-fg: color-mix(in oklab, var(--g-primary) 82%, var(--g-fg));
                    --g-ok-fg: color-mix(in oklab, var(--g-success) 74%, var(--g-fg));
                    --g-warn-fg: color-mix(in oklab, var(--g-warning) 62%, var(--g-fg));
                    --g-bad-fg: color-mix(in oklab, var(--g-danger) 62%, var(--g-fg));
                    --g-radius: var(--radius, .5rem);
                    --g-radius-ctl: var(--radius-md, 6px);
                    /* Admin Next's type scale. */
                    --g-text-xs: var(--text-xs, .75rem);
                    --g-text-sm: var(--text-sm, .875rem);
                    --g-text-base: var(--text-base, 1rem);
                    --g-text-lg: var(--text-lg, 1.125rem);
                }
                .box {
                    border: 1px solid var(--g-border);
                    border-radius: var(--g-radius);
                    background: var(--g-card);
                    overflow: hidden;
                }
                .tiles {
                    display: grid; grid-template-columns: repeat(3, 1fr); gap: 1px;
                    background: var(--g-border);
                }
                .notices:not(:empty) { margin-top: .75rem; }
                .notices > :last-child { margin-bottom: 0; }
                .tile { padding: .8rem 1rem; background: var(--g-card); }
                .tile b { display: block; font-size: var(--g-text-lg); font-weight: 600; line-height: 1.3; }
                .tile span { font-size: var(--g-text-xs); color: var(--g-soft); }
                .tile.warn b { color: var(--g-warn-fg); }
                .tile.wide { grid-column: 1 / -1; }
                .group h4 {
                    margin: 1.25rem 0 .15rem;
                    font-size: var(--g-text-xs); font-weight: 600; letter-spacing: .06em;
                    text-transform: uppercase; color: var(--g-soft);
                }
                .action {
                    display: flex; align-items: center; gap: .9rem;
                    padding: .7rem 0;
                    border-top: 1px solid var(--g-border);
                }
                .group h4 + .action { border-top: 0; }
                .body > .group:first-of-type h4 { margin-top: 0; }
                .body > .group:first-of-type > .action:first-child { border-top: 0; padding-top: 0; }
                .body > .group:last-child > .action:last-child { padding-bottom: 0; }
                .chip {
                    flex: none; display: grid; place-items: center;
                    width: 2.25rem; height: 2.25rem; border-radius: 999px;
                    background: var(--g-muted); color: var(--g-soft);
                }
                .action.primary .chip { background: var(--g-primary); color: var(--g-on-primary); }
                .action.heavy .chip { color: var(--g-bad-fg); }
                .action.delete .chip { color: var(--g-warn-fg); }
                .badge {
                    display: inline-block; margin-inline-start: .4rem; padding: .05rem .45rem;
                    border-radius: var(--g-radius-ctl); vertical-align: .1em;
                    font-size: .6875rem; font-weight: 500;
                }
                .badge.heavy { color: var(--g-bad-fg); background: color-mix(in srgb, var(--g-danger) 12%, transparent); }
                .badge.delete { color: var(--g-warn-fg); background: color-mix(in srgb, var(--g-warning) 14%, transparent); }
                .what { flex: 1; font-size: var(--g-text-sm); line-height: 1.45; }
                .what strong { display: block; }
                .what span { color: var(--g-soft); }
                .what em { display: block; margin-top: .15rem; font-style: normal; font-size: var(--g-text-xs); color: var(--g-soft); opacity: .85; }
                .act {
                    flex: none; min-width: 15.5rem;
                    padding: .5rem .9rem;
                    border: 1px solid var(--g-input); border-radius: var(--g-radius-ctl);
                    background: transparent; color: inherit;
                    font: inherit; font-size: var(--g-text-sm); font-weight: 500; cursor: pointer;
                    transition: background .15s, filter .15s;
                }
                .act:hover:not([disabled]) { background: var(--g-muted); }
                .act.primary { border-color: var(--g-primary); background: var(--g-primary); color: var(--g-on-primary); }
                .act.primary:hover:not([disabled]) { background: var(--g-primary); filter: brightness(1.1); }
                .act.heavy { border-color: color-mix(in srgb, var(--g-danger) 60%, var(--g-border)); color: var(--g-bad-fg); }
                .act.heavy:hover:not([disabled]) { background: color-mix(in srgb, var(--g-danger) 12%, transparent); }
                .act.delete { border-color: color-mix(in srgb, var(--g-warning) 60%, var(--g-border)); color: var(--g-warn-fg); }
                .act.delete:hover:not([disabled]) { background: color-mix(in srgb, var(--g-warning) 12%, transparent); }
                button[disabled] { opacity: .55; cursor: default; }
                @media (max-width: 640px) {
                    .tiles { grid-template-columns: 1fr; }
                    .action { flex-wrap: wrap; }
                    .act { min-width: 0; width: 100%; }
                }

                /* Notices: ONE look for every message of the plugin — a
                   light wash of the tone, a thin tinted border, the title in
                   the tone's text shade (as Admin Next's badges). Tones:
                   info (nothing wrong, something to know or to do), warn
                   (something does not work as expected), bad (something
                   is blocked), ok (an operation succeeded). */
                .notice {
                    margin: 0 0 .75rem; padding: .7rem .9rem;
                    border: 1px solid color-mix(in srgb, var(--n) 35%, transparent);
                    border-radius: var(--g-radius);
                    background: color-mix(in srgb, var(--n) 10%, transparent);
                    font-size: var(--g-text-sm); line-height: 1.5;
                }
                .notice.info { --n: var(--g-primary); --n-fg: var(--g-info-fg); }
                .notice.warn { --n: var(--g-warning); --n-fg: var(--g-warn-fg); }
                .notice.bad { --n: var(--g-danger); --n-fg: var(--g-bad-fg); }
                .notice.ok { --n: var(--g-success); --n-fg: var(--g-ok-fg); }
                .notice .title { color: var(--n-fg); font-weight: 600; }
                .body > .notice.result { margin: 0 0 1rem; }
                .notice.result .title { display: block; font-size: var(--g-text-base); }
                .notice details { margin-top: .25rem; }
                .notice summary { cursor: pointer; color: var(--g-soft); font-size: var(--g-text-xs); }
                .notice details p { margin: .25rem 0 0; color: var(--g-soft); }

                /* Small neutral button (Admin Next's "sm" outline). One that
                   changes files for good (.risky) stays neutral until aimed
                   at: no saturated color at rest. */
                .btn {
                    padding: .3rem .7rem;
                    border: 1px solid var(--g-input); border-radius: var(--g-radius-ctl);
                    background: transparent; color: inherit;
                    font: inherit; font-size: var(--g-text-xs); font-weight: 500;
                    cursor: pointer; white-space: nowrap;
                }
                .btn:hover:not([disabled]) { background: var(--g-muted); }
                .btn.risky:hover:not([disabled]), .btn.risky:focus-visible {
                    color: var(--g-warn-fg);
                    border-color: color-mix(in srgb, var(--g-warning) 55%, var(--g-border));
                    background: color-mix(in srgb, var(--g-warning) 10%, transparent);
                }
                .notice .btn { display: inline-block; margin-top: .5rem; }

                /* Work in progress: the one filled banner, in the accent
                   color of the admin's primary buttons. */
                .prog {
                    margin: 1rem 0 0; padding: .7rem .9rem;
                    border-radius: var(--g-radius);
                    background: var(--g-primary); color: var(--g-on-primary);
                    font-size: var(--g-text-sm); line-height: 1.5;
                }
                .prog strong { display: block; font-size: var(--g-text-base); }
                .body > .prog { margin: 0 0 1rem; }
                .prog .bar {
                    height: 8px; margin-top: .45rem;
                    border-radius: 4px; overflow: hidden;
                    background: color-mix(in srgb, var(--g-on-primary) 30%, transparent);
                }
                .prog .bar div { height: 100%; background: var(--g-on-primary); transition: width .3s; }
                .prog .btn { margin-top: .55rem; border-color: currentColor; }
                .prog .btn:hover:not([disabled]) { background: color-mix(in srgb, var(--g-on-primary) 15%, transparent); }

                /* Names not found in a selection: title on its own line,
                   explanation in full, numbered names with their article. */
                .notice.selection .title { display: block; }
                .notice.selection p { margin: .2rem 0 0; }
                .notice.selection .more { color: var(--g-soft); }
                .missing ol { margin: .4rem 0 0; padding-inline-start: 1.6rem; }
                .missing ol li { display: list-item; padding: .15rem 0; }
                .missing a.edit { color: var(--g-info-fg); text-decoration: underline; text-underline-offset: 2px; }

                /* Images without a thumbnail: a "warn" notice with a list. */
                .missing ul { list-style: none; margin: .4rem 0 0; padding: 0; }
                .missing li { display: flex; align-items: center; gap: .6rem; padding: .25rem 0; }
                .missing .name { flex: 1; min-width: 0; overflow-wrap: anywhere; }
                .missing .path { word-break: break-all; }
                .missing .pick, .missing .nopick { flex: 0 0 1rem; width: 1rem; margin: 0; }
                .missing .note { margin: .5rem 0; }
                .missing .tools {
                    display: flex; align-items: center; gap: .9rem; flex-wrap: wrap;
                    padding-bottom: .5rem;
                    border-bottom: 1px solid color-mix(in srgb, var(--g-warning) 30%, transparent);
                }
                .missing .tools .btn { margin: 0; }
                .missing label { display: inline-flex; align-items: center; gap: .4rem; cursor: pointer; }
                .missing .err { display: block; color: var(--g-bad-fg); }
                .missing .target { display: block; color: var(--g-soft); }
                .missing .why { display: block; }
                .missing .head, .missing .pending { margin: 0 0 .3rem; }
                .missing .head strong { color: var(--g-warn-fg); }
                .missing .by { display: block; }
                .missing .doing { display: block; color: var(--g-warn-fg); font-weight: 600; }
            </style>
            ${this._shows('stats') ? `
            <div class="box">${this._tilesHtml()}</div>
            <div class="notices">${this._sqliteHtml()}${this._captchaHtml()}${this._routeHtml()}${
                this._selectionHtml()}${this._missingHtml()}${this._scopeHtml()}${
                this._part === 'stats' ? this._resultHtml() : ''}</div>` : ''}
            ${this._part !== 'stats' ? `
            <div class="body">
                ${this._jobHtml()}
                ${this._resultHtml()}
                ${this._actionsHtml()}
            </div>` : ''}
        `;
        this.shadowRoot.querySelectorAll('.act').forEach((btn) => btn.addEventListener('click',
            () => this._run(ACTIONS.find((a) => a.id === btn.dataset.id))));

        this.shadowRoot.getElementById('close')?.addEventListener('click', () => {
            S.result = null;
            renderAll();
        });
        this.shadowRoot.getElementById('stop')?.addEventListener('click', () => {
            if (S.job) S.job.stop = true;
            renderAll();
        });

        const root = this.shadowRoot;
        root.querySelectorAll('a.edit').forEach((a) => a.addEventListener('click', (e) => {
            if (e.button !== 0 || e.ctrlKey || e.metaKey || e.shiftKey || e.altKey) return;
            if (typeof window.__GRAV_NAVIGATE !== 'function') return;
            e.preventDefault();
            window.__GRAV_NAVIGATE(a.getAttribute('href'));
        }));
        const reducible = () => (S.stats?.missing_thumbs?.items || [])
            .filter((i) => i.can_shrink).map((i) => i.image_path);
        root.querySelectorAll('.pick').forEach((box) => box.addEventListener('change', () => {
            if (box.checked) S.sel.add(box.dataset.path);
            else S.sel.delete(box.dataset.path);
            renderAll();
        }));
        root.getElementById('all')?.addEventListener('change', (e) => {
            S.sel = new Set(e.target.checked ? reducible() : []);
            renderAll();
        });
        root.querySelectorAll('.one').forEach((btn) => btn.addEventListener('click',
            () => this._shrinkPaths([btn.dataset.path])));
        root.getElementById('sel')?.addEventListener('click',
            () => this._shrinkPaths(reducible().filter((p) => S.sel.has(p))));
    }
}

customElements.define(TAG, GalinfReindexField);
