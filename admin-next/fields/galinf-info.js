/**
 * Galinf — custom field of the "Info" tab.
 *
 * Read-only figures, loaded from GET /galinf/info when the tab opens:
 * gallery, comments, thumbnails and index file. The integrity
 * check of the index (GET /galinf/integrity) reads the whole database, so it
 * only runs on request. Field without a value: it takes no part in saving
 * the form.
 */
const TAG = window.__GRAV_FIELD_TAG;

// Texts: Admin Next dictionary (PLUGIN_GALINF.INFO.* keys, ICU format), in
// the user's language; a few shared ones from PLUGIN_GALINF.MAINT.*.
const I18N = () => window.__GRAV_I18N;
const T = (key, params) => (I18N() ? I18N().t('PLUGIN_GALINF.INFO.' + key, params) : key);
const TM = (key, params) => (I18N() ? I18N().t('PLUGIN_GALINF.MAINT.' + key, params) : key);
const locale = () => I18N()?.locale || undefined;
const num = (n, digits = 0) => new Intl.NumberFormat(locale(), { maximumFractionDigits: digits }).format(n);
const dateTime = (ts) => new Date(ts * 1000).toLocaleString(locale(), { dateStyle: 'short', timeStyle: 'short' });

class GalinfInfoField extends HTMLElement {
    constructor() {
        super();
        this._field = null;
        this._value = null;
        this._info = null;          // GET /galinf/info
        this._error = null;         // loading failure message
        this._loading = false;
        this._check = null;         // { busy } | { ok, errors } | { failed }
        this.attachShadow({ mode: 'open' });
    }

    set field(v) { this._field = v; }
    get field() { return this._field; }
    set value(v) { this._value = v; }   // display field: value ignored
    get value() { return this._value; }

    connectedCallback() {
        this._render();
        this._load();
        // Admin language changed without a reload: render again.
        this._unsubLocale = I18N()?.subscribe?.(() => this._render());
    }

    disconnectedCallback() {
        this._unsubLocale?.();
    }

    async _api(path) {
        const headers = {};
        const token = window.__GRAV_API_TOKEN;
        if (token) headers['X-API-Token'] = token;   // not Authorization: Bearer (FastCGI)
        const resp = await fetch(
            (window.__GRAV_API_SERVER_URL || '') + (window.__GRAV_API_PREFIX || '/api/v1') + path,
            { headers }
        );
        if (!resp.ok) throw new Error('HTTP ' + resp.status);
        const json = await resp.json();
        return json.data || json;
    }

    async _load() {
        if (this._loading) return;
        this._loading = true;
        this._error = null;
        this._render();
        try {
            this._info = await this._api('/galinf/info');
        } catch (e) {
            this._error = e.message;
        } finally {
            this._loading = false;
            this._render();
        }
    }

    async _runCheck() {
        if (this._check?.busy) return;
        this._check = { busy: true };
        this._render();
        try {
            const r = await this._api('/galinf/integrity');
            this._check = r.sqlite_missing ? { failed: TM('SQLITE_MISSING_TITLE') } : r;
        } catch (e) {
            this._check = { failed: e.message };
        }
        this._render();
    }

    _esc(s) {
        return String(s).replace(/[&<>"']/g, (c) => (
            { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]
        ));
    }

    _size(bytes) {
        const units = TM('SIZE_UNITS').split(',');
        let n = bytes, i = 0;
        while (n >= 1024 && i < units.length - 1) { n /= 1024; i++; }
        return num(n, i === 0 ? 0 : 1) + ' ' + units[i];
    }

    /**
     * One line of a card. `tone`: '' | 'warn' (something to look at);
     * a zero count is shown muted (nothing to see there).
     */
    _row(label, value, { tone = '', zero = false, hint = '' } = {}) {
        const cls = zero ? 'zero' : tone;
        return `<div class="row ${cls}"><dt>${this._esc(label)}</dt>
            <dd>${value}${hint ? `<small>${this._esc(hint)}</small>` : ''}</dd></div>`;
    }

    _count(label, n, opts = {}) {
        return this._row(label, num(n), { ...opts, zero: !n, tone: n ? (opts.tone || '') : '' });
    }

    _gallery(g) {
        return `
            <section class="card"><h4>${T('GALLERY')}</h4><dl>
                ${this._count(T('INDEXED'), g.indexed)}
                ${this._count(T('VISIBLE'), g.visible)}
                ${this._count(T('ARTICLES'), g.articles)}
                ${this._count(T('HIDDEN_GLOBAL'), g.hidden_global)}
                ${this._count(T('HIDDEN_ARTICLE'), g.hidden_article)}
                ${this._count(T('SCHEDULED'), g.scheduled)}
                ${this._count(T('EXPIRED'), g.expired)}
                ${this._count(T('ANIMATED'), g.animated)}
                ${this._row(T('LAST_INDEXED'), g.last_indexed_at ? this._esc(dateTime(g.last_indexed_at)) : T('NEVER'),
                            { zero: !g.last_indexed_at })}
            </dl></section>`;
    }

    _comments(c) {
        return `
            <section class="card"><h4>${T('COMMENTS')}</h4><dl>
                ${this._row(T('COMMENTS_STATE'), T(c.enabled ? 'COMMENTS_ON' : 'COMMENTS_OFF'), { zero: !c.enabled })}
                ${this._count(T('COMMENTS_TOTAL'), c.total)}
                ${this._count(T('COMMENTS_APPROVED'), c.approved)}
                ${this._count(T('COMMENTS_PENDING'), c.pending, { tone: 'info' })}
                ${this._count(T('ORPHANS_PAGES'), c.orphans?.pages ?? 0, { tone: 'warn' })}
                ${this._count(T('ORPHANS_IMAGES'), c.orphans?.images ?? 0, { tone: 'warn' })}
            </dl></section>`;
    }

    _thumbs(s, g) {
        return `
            <section class="card"><h4>${T('THUMBS')}</h4><dl>
                ${this._row(T('THUMB_WIDTH'), this._esc(T('PX', { n: num(s.thumb_width) })))}
                ${this._row(T('ROW_HEIGHT'), this._esc(T('PX', { n: num(s.target_row_height) })))}
                ${this._count(T('THUMBS_MADE'), g.thumbs)}
                ${this._count(T('THUMBS_MISSING'), g.no_thumb,
                              { tone: 'warn', hint: g.no_thumb ? T('THUMBS_MISSING_HINT') : '' })}
            </dl>
            ${g.animated ? `<p class="note">${T('THUMBS_NOTE')}</p>` : ''}
            </section>`;
    }

    _index(ix) {
        const c = this._check;
        let result = '';
        if (c?.failed) {
            result = `<div class="notice bad" role="status"><strong class="title">${T('CHECK_FAILED')}</strong>${this._esc(c.failed)}.</div>`;
        } else if (c && !c.busy && c.ok) {
            result = `<div class="notice ok" role="status"><strong>${T('CHECK_OK')}</strong></div>`;
        } else if (c && !c.busy) {
            result = `<div class="notice bad" role="status"><strong class="title">${T('CHECK_BAD_TITLE')}</strong>
                ${T('CHECK_BAD_TEXT')}
                <ul>${(c.errors || []).map((e) => `<li>${this._esc(e)}</li>`).join('')}</ul></div>`;
        }
        return `
            <section class="card"><h4>${T('INDEX')}</h4><dl>
                ${this._row(T('FILE'), `<code>${this._esc(ix.file)}</code>`)}
                ${this._row(T('SIZE'), this._esc(this._size(ix.size)))}
                ${this._row(T('WAL'), this._esc(this._size(ix.wal)), { zero: !ix.wal })}
                ${this._row(T('SCHEMA'), num(ix.schema))}
            </dl>
            <div class="check">
                <button id="check" class="btn" ${c?.busy ? 'disabled' : ''}>${T(c?.busy ? 'CHECKING' : 'CHECK')}</button>
                <span>${T('CHECK_DESC')}</span>
            </div>
            ${result}
            </section>`;
    }

    _body() {
        const i = this._info;
        if (this._error && !i) {
            return `<div class="notice bad" role="status"><strong class="title">${T('LOAD_FAILED')}</strong>${this._esc(this._error)}.</div>`;
        }
        if (!i) return '';
        const missing = i.sqlite_missing
            ? `<div class="notice bad" role="status"><strong class="title">${TM('SQLITE_MISSING_TITLE')}</strong>${TM('SQLITE_MISSING_TEXT')}</div>`
            : '';
        return `${missing}
            <div class="grid">
                ${i.gallery ? this._gallery(i.gallery) : ''}
                ${this._comments(i.comments || {})}
                ${i.gallery ? this._thumbs(i.settings || {}, i.gallery) : ''}
                ${i.index ? this._index(i.index) : ''}
            </div>`;
    }

    _render() {
        this.shadowRoot.innerHTML = `
            <style>
                /* Admin Next theme tokens, as in the Maintenance tab: the
                   block follows the admin's light/dark theme. */
                :host {
                    display: block;
                    --g-fg: var(--foreground, currentColor);
                    --g-primary: var(--primary, #2563eb);
                    --g-border: var(--border, rgba(128, 128, 128, .35));
                    --g-input: var(--input, var(--g-border));
                    --g-card: var(--card, transparent);
                    --g-muted: var(--muted, rgba(128, 128, 128, .12));
                    --g-soft: var(--muted-foreground, #6b7280);
                    --g-danger: var(--destructive, #dc2626);
                    --g-success: var(--success, #15803d);
                    --g-warning: var(--warning, #d97706);
                    --g-info-fg: color-mix(in oklab, var(--g-primary) 82%, var(--g-fg));
                    --g-ok-fg: color-mix(in oklab, var(--g-success) 74%, var(--g-fg));
                    --g-warn-fg: color-mix(in oklab, var(--g-warning) 62%, var(--g-fg));
                    --g-bad-fg: color-mix(in oklab, var(--g-danger) 62%, var(--g-fg));
                    --g-radius: var(--radius, .5rem);
                    --g-radius-ctl: var(--radius-md, 6px);
                    --g-text-xs: var(--text-xs, .75rem);
                    --g-text-sm: var(--text-sm, .875rem);
                    --g-text-base: var(--text-base, 1rem);
                }
                .top { display: flex; justify-content: flex-start; margin: 0 0 .7rem; }
                .grid {
                    display: grid; gap: .9rem;
                    grid-template-columns: repeat(auto-fit, minmax(20rem, 1fr));
                    align-items: start;
                }
                .card {
                    padding: .2rem 1rem .8rem;
                    border: 1px solid var(--g-border);
                    border-radius: var(--g-radius);
                    background: var(--g-card);
                }
                h4 {
                    margin: .8rem 0 .3rem;
                    font-size: var(--g-text-xs); font-weight: 600; letter-spacing: .06em;
                    text-transform: uppercase; color: var(--g-soft);
                }
                dl { margin: 0; font-size: var(--g-text-sm); }
                .row {
                    display: flex; align-items: baseline; justify-content: space-between; gap: 1rem;
                    padding: .38rem 0;
                    border-top: 1px solid var(--g-border);
                }
                .row:first-child { border-top: 0; }
                dt { color: inherit; }
                dd { margin: 0; text-align: end; font-weight: 600; font-variant-numeric: tabular-nums; }
                dd small { display: block; font-weight: 400; font-size: var(--g-text-xs); color: var(--g-soft); }
                dd code { font-weight: 400; font-size: var(--g-text-xs); overflow-wrap: anywhere; }
                .row.zero dd { color: var(--g-soft); font-weight: 400; }
                .row.warn dd { color: var(--g-warn-fg); }
                .row.info dd { color: var(--g-info-fg); }
                .note { margin: .5rem 0 0; font-size: var(--g-text-xs); color: var(--g-soft); }
                .check {
                    display: flex; align-items: center; gap: .8rem; flex-wrap: wrap;
                    margin-top: .7rem; padding-top: .7rem;
                    border-top: 1px solid var(--g-border);
                    font-size: var(--g-text-xs); color: var(--g-soft);
                }
                .check span { flex: 1; min-width: 12rem; }
                .btn {
                    padding: .3rem .7rem;
                    border: 1px solid var(--g-input); border-radius: var(--g-radius-ctl);
                    background: transparent; color: var(--g-fg);
                    font: inherit; font-size: var(--g-text-xs); font-weight: 500;
                    cursor: pointer; white-space: nowrap;
                }
                .btn:hover:not([disabled]) { background: var(--g-muted); }
                button[disabled] { opacity: .55; cursor: default; }
                /* Notices: the look of the Maintenance tab's. */
                .notice {
                    margin: .7rem 0 0; padding: .6rem .8rem;
                    border: 1px solid color-mix(in srgb, var(--n) 35%, transparent);
                    border-radius: var(--g-radius);
                    background: color-mix(in srgb, var(--n) 10%, transparent);
                    font-size: var(--g-text-sm); line-height: 1.5;
                }
                .grid + .notice, .notice + .grid { margin-top: .9rem; }
                .notice.ok { --n: var(--g-success); --n-fg: var(--g-ok-fg); }
                .notice.bad { --n: var(--g-danger); --n-fg: var(--g-bad-fg); }
                .notice strong { color: var(--n-fg); }
                .notice .title { display: block; }
                .notice ul { margin: .4rem 0 0; padding-inline-start: 1.2rem; font-size: var(--g-text-xs); }
                .notice li { overflow-wrap: anywhere; }
            </style>
            <div class="top">
                <button id="refresh" class="btn" ${this._loading ? 'disabled' : ''}>${T('REFRESH')}</button>
            </div>
            ${this._body()}
        `;
        this.shadowRoot.getElementById('refresh')?.addEventListener('click', () => this._load());
        this.shadowRoot.getElementById('check')?.addEventListener('click', () => this._runCheck());
    }
}

customElements.define(TAG, GalinfInfoField);
