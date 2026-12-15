/**
 * @file
 * FlowDrop Data Inspector Component JavaScript
 *
 * Reads the pretty-printed JSON the server rendered into each panel's <pre>
 * and builds a tree, a text view and a raw view from it. The data is untrusted:
 * every string reaches the page through textContent or the esc() helper.
 *
 * @param {object} Drupal The Drupal API namespace.
 * @param {Function} once The "once" deduplication library.
 */

((Drupal, once) => {
  const VIEW_KEY = 'flowdrop.inspector.view';
  const VIEWS = ['tree', 'text', 'raw'];
  const LONG_STRING = 120;
  const DUP_BYTES = 200;
  const TEXT_VIEW_LIMIT = 50;
  const MARK_MIN = 2;
  const HIT_TIMESTAMP = /timestamp|last_run|_at$|^created$|^changed$/;

  const instances = new Map();
  let keyListenerOn = false;
  let keyIdCounter = 0;

  const store = {
    get(key) {
      try {
        return window.localStorage.getItem(key);
      } catch (e) {
        return null;
      }
    },
    set(key, value) {
      try {
        window.localStorage.setItem(key, value);
      } catch (e) {
        // Storage can be blocked; the view is simply not remembered.
      }
    },
  };

  const { esc, safeUrl, render: renderMarkdown } = Drupal.flowdropMarkdown;

  /**
   * Builds an element. Children that are strings become text nodes.
   *
   * @param {string} tag
   *   The tag name.
   * @param {object} attrs
   *   Attributes; "class" and "text" are handled, the rest are set as-is.
   * @param {...*} kids
   *   Child nodes or strings.
   * @return {HTMLElement}
   *   The element.
   */
  const h = (tag, attrs, ...kids) => {
    const el = document.createElement(tag);
    Object.entries(attrs || {}).forEach(([k, v]) => {
      if (v === null || v === undefined || v === false) {
        return;
      }
      if (k === 'class') {
        el.className = v;
      } else if (k === 'text') {
        el.textContent = v;
      } else {
        el.setAttribute(k, v === true ? '' : v);
      }
    });
    kids.flat().forEach((kid) => {
      if (kid !== null && kid !== undefined && kid !== false) {
        el.append(kid);
      }
    });
    return el;
  };

  /**
   * Text with case-insensitive matches of q wrapped in <mark>.
   *
   * @param {string} text
   *   The text.
   * @param {string} q
   *   The query.
   * @return {DocumentFragment}
   *   The fragment.
   */
  const marked = (text, q) => {
    const frag = document.createDocumentFragment();
    const s = String(text);
    if (!q) {
      frag.append(s);
      return frag;
    }
    const lower = s.toLowerCase();
    const ql = q.toLowerCase();
    let at = 0;
    let i = lower.indexOf(ql);
    while (i !== -1) {
      frag.append(
        s.slice(at, i),
        h('mark', { text: s.slice(i, i + q.length) }),
      );
      at = i + q.length;
      i = lower.indexOf(ql, at);
    }
    frag.append(s.slice(at));
    return frag;
  };

  const fmtDur = (us) => {
    if (us < 1000) {
      return `${us} µs`;
    }
    if (us < 1e6) {
      return `${(us / 1000).toFixed(us < 1e4 ? 2 : 1).replace(/\.0+$/, '')} ms`;
    }
    return `${(us / 1e6).toFixed(2)} s`;
  };

  const fmtFull = (ts, timeZone) => {
    const opts = {
      day: 'numeric',
      month: 'short',
      year: 'numeric',
      hour: '2-digit',
      minute: '2-digit',
      second: '2-digit',
      hour12: false,
      timeZoneName: 'short',
    };
    let date;
    try {
      date = new Intl.DateTimeFormat('en-GB', { ...opts, timeZone });
    } catch (e) {
      // An unknown zone name: fall back to UTC rather than throw.
      date = new Intl.DateTimeFormat('en-GB', { ...opts, timeZone: 'UTC' });
    }
    return date.format(new Date(ts * 1000));
  };

  const isLong = (v) =>
    typeof v === 'string' && (v.includes('\n') || v.length > LONG_STRING);
  const looksMd = (s) =>
    /(^|\n)(#{1,6} |[-*] |\d+\. |> |```)|\*\*[^*\n]+\*\*|\[[^\]\n]+\]\([^)\n]+\)/.test(
      s,
    );
  const isObj = (v) => v !== null && typeof v === 'object';
  const entries = (v) =>
    Array.isArray(v) ? v.map((x, i) => [i, x]) : Object.entries(v);
  const join = (p, k, arr) => {
    if (arr) {
      return `${p}[${k}]`;
    }
    if (/^[A-Za-z_$][\w$]*$/.test(k)) {
      return p ? `${p}.${k}` : k;
    }
    return `${p}[${JSON.stringify(k)}]`;
  };

  /**
   * Escapes JSON text and wraps its tokens in highlight spans.
   *
   * @param {string} text
   *   The JSON text.
   * @return {string}
   *   Safe HTML.
   */
  function highlightJson(text) {
    return esc(text).replace(
      /("(\\u[a-fA-F0-9]{4}|\\[^u]|[^\\"])*"(\s*:)?|\b(true|false|null)\b|-?\d+(?:\.\d+)?(?:[eE][+-]?\d+)?)/g,
      (m) => {
        let c = 'n';
        if (m[0] === '"') {
          c = /:$/.test(m) ? 'k' : 's';
        } else if (m === 'true' || m === 'false') {
          c = 'b';
        } else if (m === 'null') {
          c = 'z';
        }
        return `<span class="j-${c}">${m}</span>`;
      },
    );
  }

  /**
   * Finds subtrees over DUP_BYTES that repeat an earlier one.
   *
   * @param {*} data
   *   The parsed data.
   * @return {Map<string, string>}
   *   Path of the repeat to path of the first occurrence.
   */
  function dupIndex(data) {
    const seen = new Map();
    const dups = new Map();
    (function walk(v, p) {
      if (!isObj(v)) {
        return;
      }
      const s = JSON.stringify(v);
      if (s.length > DUP_BYTES) {
        if (seen.has(s)) {
          dups.set(p, seen.get(s));
          return;
        }
        seen.set(s, p);
      }
      entries(v).forEach(([k, c]) => walk(c, join(p, k, Array.isArray(v))));
    })(data, '');
    return dups;
  }

  /**
   * Finds the nodes matching a query and the parents that must stay visible.
   *
   * @param {*} data
   *   The parsed data.
   * @param {string} q
   *   The query.
   * @return {{vis: Set<string>, hit: Set<string>, n: number}}
   *   The visible paths, the paths that match themselves, and the match count.
   */
  function matchSet(data, q) {
    const ql = q.toLowerCase();
    const vis = new Set();
    const hit = new Set();
    let n = 0;
    (function walk(v, p, k, anc) {
      let m = k !== null && String(k).toLowerCase().includes(ql);
      if (!isObj(v)) {
        m = m || String(v).toLowerCase().includes(ql);
      }
      if (m) {
        n += 1;
        vis.add(p);
        hit.add(p);
        anc.forEach((a) => vis.add(a));
      }
      if (isObj(v)) {
        entries(v).forEach(([ck, c]) =>
          walk(c, join(p, ck, Array.isArray(v)), ck, anc.concat(p)),
        );
      }
    })(data, '', null, []);
    return { vis, hit, n };
  }

  /**
   * Creates the behaviour for one inspector element.
   *
   * @param {HTMLElement} root
   *   The .fd-inspector element.
   * @return {object}
   *   Handle with focusSearch() and destroy().
   */
  function createInspector(root) {
    const timeZone = root.dataset.timezone || 'UTC';
    let hints = {};
    try {
      hints = JSON.parse(root.dataset.hints || '{}') || {};
    } catch (e) {
      hints = {};
    }
    const stored = store.get(VIEW_KEY);
    const S = {
      tab: null,
      view: VIEWS.includes(stored) ? stored : 'tree',
      q: '',
      wrap: true,
    };

    const tabs = [...root.querySelectorAll('[data-fd-panel]')].map((panel) => {
      const id = panel.dataset.fdPanel;
      const pre = panel.querySelector('[data-fd-json]');
      return {
        id,
        panel,
        text: pre ? pre.textContent : '',
        emptyText: panel.dataset.fdEmptyText || 'Nothing stored.',
        button: root.querySelector(`[data-fd-tab="${CSS.escape(id)}"]`),
        body: null,
        loaded: false,
        data: null,
        parseError: false,
        dups: null,
        open: new Set(),
        shown: new Set(),
        textMode: {},
        showAll: false,
        rawHtml: null,
        rawText: null,
      };
    });
    if (!tabs.length) {
      return { focusSearch() {}, destroy() {} };
    }
    // The server renders every panel, with no tab roles, so the page works
    // without this script. The roles come with it.
    const tablist = root.querySelector('.fd-inspector__tabs');
    tablist.setAttribute('role', 'tablist');
    tabs.forEach((t) => {
      t.panel.setAttribute('role', 'tabpanel');
      if (t.button) {
        t.button.setAttribute('role', 'tab');
        t.panel.setAttribute('aria-labelledby', t.button.id);
      }
    });
    const initial =
      tabs.find((t) => t.panel.hasAttribute('data-fd-default')) || tabs[0];
    S.tab = initial.id;
    const active = () => tabs.find((t) => t.id === S.tab);

    // ---- toolbar ----
    const input = h('input', {
      type: 'search',
      placeholder: 'Search keys and values',
      'aria-label': 'Search data',
    });
    const hits = h('span', {
      class: 'fd-inspector__hits',
      'aria-live': 'polite',
    });
    const status = h('span', {
      class: 'fd-inspector__status',
      role: 'status',
    });
    const seg = h(
      'div',
      { class: 'fd-inspector__seg', role: 'group', 'aria-label': 'View' },
      VIEWS.map((v) =>
        h('button', {
          type: 'button',
          'data-fd-view': v,
          text: v.charAt(0).toUpperCase() + v.slice(1),
        }),
      ),
    );
    const btn = (act, label) =>
      h('button', {
        type: 'button',
        class: 'fd-inspector__btn',
        'data-fd-act': act,
        text: label,
      });
    const bExpand = btn('expand', 'Expand all');
    const bCollapse = btn('collapse', 'Collapse all');
    const bWrap = btn('wrap', 'No wrap');
    const bar = h(
      'div',
      { class: 'fd-inspector__bar' },
      seg,
      h(
        'label',
        { class: 'fd-inspector__search' },
        h('span', { 'aria-hidden': 'true', text: '⌕' }),
        input,
        h('kbd', { text: '/', 'aria-hidden': 'true' }),
      ),
      hits,
      h('span', { class: 'fd-inspector__grow' }),
      status,
      bExpand,
      bCollapse,
      bWrap,
      btn('copy', 'Copy JSON'),
    );
    tablist.after(bar);
    root.classList.add('fd-inspector--enhanced');

    // ---- helpers ----
    let statusTimer = null;
    const flash = (msg) => {
      status.textContent = msg;
      window.clearTimeout(statusTimer);
      statusTimer = window.setTimeout(() => {
        status.textContent = '';
      }, 1600);
    };
    const copy = (text, msg) => {
      if (!navigator.clipboard || !navigator.clipboard.writeText) {
        flash('Copy is not available here');
        return;
      }
      navigator.clipboard.writeText(text).then(
        () => flash(msg || 'Copied'),
        () => flash('Copy was blocked'),
      );
    };

    const load = (t) => {
      if (t.loaded) {
        return;
      }
      t.loaded = true;
      try {
        t.data = t.text.trim() === '' ? {} : JSON.parse(t.text);
      } catch (e) {
        t.parseError = true;
        return;
      }
      t.dups = dupIndex(t.data);
      t.open = new Set(['']);
      (function walk(v, p, d) {
        if (isObj(v) && d < 2) {
          t.open.add(p);
          entries(v).forEach(([k, c]) =>
            walk(c, join(p, k, Array.isArray(v)), d + 1),
          );
        }
      })(t.data, '', 0);
    };

    // The same empty values as the server and the output peek: '', [], {} and
    // null. Nothing parsed is an empty string, which load() reads as {}.
    const isEmptyData = (t) =>
      !t.parseError &&
      (t.data === null || (isObj(t.data) && entries(t.data).length === 0));

    let index = new Map();

    const hint = (key, v, depth) => {
      if (depth === 0 && key !== null && hints[key]) {
        const hnt = hints[key];
        const url = hnt.url ? safeUrl(hnt.url) : null;
        if (url) {
          return h('a', {
            class: 'fd-inspector__hint fd-inspector__hint--link',
            href: url,
            rel: 'noopener noreferrer',
            text: `${hnt.label} →`,
          });
        }
        return h('span', {
          class: 'fd-inspector__hint',
          text: String(hnt.label),
        });
      }
      if (typeof v === 'number' && key !== null) {
        if (/_us$/.test(String(key))) {
          return h('span', { class: 'fd-inspector__hint', text: fmtDur(v) });
        }
        if (
          Number.isInteger(v) &&
          v >= 1e9 &&
          v < 1e10 &&
          HIT_TIMESTAMP.test(String(key))
        ) {
          return h('span', {
            class: 'fd-inspector__hint',
            text: fmtFull(v, timeZone),
          });
        }
      }
      return null;
    };

    const textBlock = (t, str, path, depth) => {
      const md = looksMd(str);
      const mode = t.textMode[path] || (md ? 'md' : 'plain');
      const lines = str.split('\n').length;
      const body = h('div', { class: 'fd-inspector__tb' });
      if (mode === 'md' && !S.q) {
        body.innerHTML = renderMarkdown(str);
      } else {
        body.classList.add('fd-inspector__tb--plain');
        body.append(marked(str, S.q));
      }
      const el = h(
        'div',
        { class: 'fd-inspector__textblock', 'data-path': path },
        h(
          'div',
          { class: 'fd-inspector__textbar' },
          h('span', {
            text: `${lines} lines · ${str.length.toLocaleString('en')} characters`,
          }),
          h('span', { class: 'fd-inspector__grow' }),
          md
            ? h(
                'div',
                {
                  class: 'fd-inspector__seg',
                  role: 'group',
                  'aria-label': 'Text format',
                },
                h('button', {
                  type: 'button',
                  'data-fd-act': 'mode',
                  'data-mode': 'md',
                  'aria-pressed': String(mode === 'md'),
                  text: 'Markdown',
                }),
                h('button', {
                  type: 'button',
                  'data-fd-act': 'mode',
                  'data-mode': 'plain',
                  'aria-pressed': String(mode !== 'md'),
                  text: 'Plain',
                }),
              )
            : null,
          h('button', {
            type: 'button',
            class: 'fd-inspector__btn',
            'data-fd-act': 'copytext',
            text: 'Copy text',
          }),
        ),
        body,
      );
      el.style.setProperty('--d', depth);
      index.set(path, str);
      return el;
    };

    const drawTree = (t) => {
      const q = S.q.trim();
      const ms = q ? matchSet(t.data, q) : null;
      hits.textContent = '';
      if (ms) {
        hits.textContent = ms.n
          ? `${ms.n} match${ms.n === 1 ? '' : 'es'}`
          : 'No matches';
      }
      const tree = h('div', { class: 'fd-inspector__tree' });

      // inMatch: an ancestor matched the search, so the whole subtree shows.
      const row = (key, v, path, depth, isIdx, inMatch) => {
        if (ms && !inMatch && !ms.vis.has(path)) {
          return;
        }
        const dupOf = t.dups.get(path);
        const container = isObj(v) && !dupOf;
        const open = container && (ms ? true : t.open.has(path));
        index.set(path, v);

        const r = h('div', {
          class: 'fd-inspector__row',
          'data-path': path,
        });
        r.style.setProperty('--d', depth);
        // The caret is named by its key; aria-expanded carries the state.
        keyIdCounter += 1;
        const keyId = `fd-insp-key-${keyIdCounter}`;
        r.append(
          h('button', {
            type: 'button',
            class: `fd-inspector__caret fd-disclosure fd-disclosure--sm${container ? '' : ' fd-inspector__caret--leaf'}`,
            'data-fd-act': 'toggle',
            'aria-expanded': container ? String(open) : null,
            'aria-labelledby': container && key !== null ? keyId : null,
            'aria-hidden': container ? null : 'true',
            tabindex: container ? null : '-1',
          }),
        );
        if (key !== null) {
          r.append(
            h(
              'span',
              {
                id: keyId,
                class: `fd-inspector__k${isIdx ? ' fd-inspector__k--idx' : ''}`,
              },
              isIdx ? String(key) : marked(String(key), q),
            ),
            h('span', { class: 'fd-inspector__sep', text: ':' }),
          );
        }
        if (dupOf) {
          r.append(
            h('span', {
              class: 'fd-inspector__hint fd-inspector__hint--dup',
              text: `same as ${dupOf}`,
            }),
          );
        } else if (isObj(v)) {
          const n = entries(v).length;
          r.append(
            h('span', {
              class: 'fd-inspector__sum',
              text: Array.isArray(v)
                ? `[${n} item${n === 1 ? '' : 's'}]`
                : `{${n} key${n === 1 ? '' : 's'}}`,
            }),
          );
        } else if (typeof v === 'string') {
          if (isLong(v)) {
            const first = v.split('\n').find((l) => l.trim()) || '';
            const shown = t.shown.has(path);
            r.append(
              h(
                'span',
                { class: 'fd-inspector__v fd-inspector__s' },
                '"',
                marked(first.slice(0, 140), q),
                '…"',
              ),
              h('button', {
                type: 'button',
                class: 'fd-inspector__open-text',
                'data-fd-act': 'text',
                'aria-expanded': String(shown),
                text: `${shown ? 'Hide' : 'Show'} · ${v.split('\n').length} lines${looksMd(v) ? ' · Markdown' : ''}`,
              }),
            );
          } else {
            r.append(
              h(
                'span',
                { class: 'fd-inspector__v fd-inspector__s' },
                '"',
                marked(v, q),
                '"',
              ),
            );
          }
        } else if (typeof v === 'number') {
          r.append(
            h(
              'span',
              { class: 'fd-inspector__v fd-inspector__n' },
              marked(String(v), q),
            ),
          );
        } else if (typeof v === 'boolean') {
          r.append(
            h('span', {
              class: 'fd-inspector__v fd-inspector__b',
              text: String(v),
            }),
          );
        } else {
          r.append(
            h('span', {
              class: 'fd-inspector__v fd-inspector__z',
              text: 'null',
            }),
          );
        }
        const hn = hint(key, v, depth);
        if (hn) {
          r.append(hn);
        }
        r.append(
          h(
            'span',
            { class: 'fd-inspector__tools' },
            path
              ? h('button', {
                  type: 'button',
                  'data-fd-act': 'copypath',
                  text: 'Copy path',
                })
              : null,
            h('button', {
              type: 'button',
              'data-fd-act': 'copyvalue',
              text: 'Copy value',
            }),
          ),
        );
        tree.append(r);
        if (typeof v === 'string' && t.shown.has(path)) {
          tree.append(textBlock(t, v, path, depth));
        }
        if (open) {
          const below = inMatch || Boolean(ms && ms.hit.has(path));
          entries(v).forEach(([k, c]) =>
            row(
              k,
              c,
              join(path, k, Array.isArray(v)),
              depth + 1,
              Array.isArray(v),
              below,
            ),
          );
        }
      };

      if (isObj(t.data)) {
        entries(t.data).forEach(([k, c]) =>
          row(
            k,
            c,
            join('', k, Array.isArray(t.data)),
            0,
            Array.isArray(t.data),
            false,
          ),
        );
      } else {
        row(null, t.data, '', 0, false, false);
      }
      return tree;
    };

    const drawText = (t) => {
      const q = S.q.trim().toLowerCase();
      const shorts = [];
      const docs = [];
      (function walk(v, p, k) {
        if (isObj(v)) {
          entries(v).forEach(([ck, c]) =>
            walk(c, join(p, ck, Array.isArray(v)), ck),
          );
          return;
        }
        const s = String(v);
        if (
          q &&
          !(p.toLowerCase().includes(q) || s.toLowerCase().includes(q))
        ) {
          return;
        }
        (isLong(v) ? docs : shorts).push([p, v, k]);
      })(t.data, '', null);
      const total = shorts.length + docs.length;
      hits.textContent = q ? `${total} value${total === 1 ? '' : 's'}` : '';

      const el = h('div', { class: 'fd-inspector__textview' });
      if (shorts.length) {
        const dl = h('dl', { class: 'fd-inspector__short' });
        shorts.forEach(([p, v, k]) => {
          const dd = h(
            'dd',
            {},
            marked(typeof v === 'string' ? v : JSON.stringify(v), S.q.trim()),
          );
          const hn = hint(k, v, p === String(k) ? 0 : 1);
          if (hn) {
            dd.append(' ', hn);
          }
          dl.append(h('dt', { text: p }), dd);
        });
        el.append(dl);
      }
      const shownDocs = t.showAll ? docs : docs.slice(0, TEXT_VIEW_LIMIT);
      shownDocs.forEach(([p, v]) => {
        el.append(
          h(
            'div',
            { class: 'fd-inspector__doc' },
            h('h5', { text: p }),
            textBlock(t, v, p, 0),
          ),
        );
      });
      if (docs.length > shownDocs.length) {
        el.append(
          h('button', {
            type: 'button',
            class: 'fd-inspector__btn fd-inspector__more',
            'data-fd-act': 'showall',
            text: `Show all ${docs.length} long strings (showing ${shownDocs.length})`,
          }),
        );
      }
      if (!total) {
        el.append(
          h('div', { class: 'fd-inspector__none', text: 'No values match.' }),
        );
      }
      return el;
    };

    const drawRaw = (t) => {
      hits.textContent = '';
      // Highlighting a large payload is the slow part: do it once per tab.
      if (t.rawHtml === null) {
        t.rawHtml = t.parseError ? esc(t.text) : highlightJson(t.text);
        t.rawText = esc(t.text).toLowerCase();
      }
      let html = t.rawHtml;
      const q = S.q.trim();
      if (q) {
        let n = 0;
        if (q.length >= MARK_MIN) {
          const qe = esc(q).replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
          html = html.replace(new RegExp(`(?![^<]*>)${qe}`, 'gi'), (m) => {
            n += 1;
            return `<mark>${m}</mark>`;
          });
        } else {
          // One character would mark most of the text: count, do not mark.
          const ql = esc(q).toLowerCase();
          for (let i = t.rawText.indexOf(ql); i !== -1; ) {
            n += 1;
            i = t.rawText.indexOf(ql, i + ql.length);
          }
        }
        hits.textContent = n
          ? `${n} match${n === 1 ? '' : 'es'}`
          : 'No matches';
      }
      const el = h('div', {
        class: `fd-inspector__raw${S.wrap ? ' fd-inspector__raw--wrap' : ''}`,
      });
      // A <mark> opened on one line never spans lines: matches sit inside a
      // single token, and tokens never contain a newline.
      el.innerHTML = html
        .split('\n')
        .map((l) => `<span class="fd-inspector__line">${l || ' '}</span>`)
        .join('');
      return el;
    };

    /**
     * Redraws the active tab, then puts focus back where the user was.
     *
     * @param {{path?: string, act: string, mode?: string}} [focus]
     *   The control to refocus: the one with the same data-fd-act (and
     *   data-mode) in the element for the same path. For "showall" the first
     *   control of the first item that was not shown before.
     */
    const draw = (focus) => {
      const t = active();
      load(t);
      const view = t.parseError ? 'raw' : S.view;
      seg.querySelectorAll('[data-fd-view]').forEach((b) => {
        b.setAttribute('aria-pressed', String(b.dataset.fdView === view));
      });
      bExpand.hidden = view !== 'tree';
      bCollapse.hidden = view !== 'tree';
      bWrap.hidden = view !== 'raw';
      bWrap.textContent = S.wrap ? 'No wrap' : 'Wrap';

      if (!t.body) {
        t.body = h('div', { class: 'fd-inspector__body' });
        t.panel.append(t.body);
      }
      const scroll = t.body.scrollTop;
      index = new Map();
      let content;
      if (isEmptyData(t) && view !== 'raw') {
        hits.textContent = '';
        content = h(
          'div',
          { class: 'fd-inspector__none' },
          h('strong', {
            text: Array.isArray(t.data) ? 'Empty list' : 'No data',
          }),
          h('span', { text: t.emptyText }),
          h('code', { text: t.text.trim() }),
        );
      } else if (view === 'tree') {
        content = drawTree(t);
      } else if (view === 'text') {
        content = drawText(t);
      } else {
        content = drawRaw(t);
      }
      t.body.replaceChildren(content);
      t.body.scrollTop = scroll;

      if (focus) {
        let target = null;
        if (focus.act === 'showall') {
          const doc =
            t.body.querySelectorAll('.fd-inspector__doc')[TEXT_VIEW_LIMIT];
          target = doc && doc.querySelector('button');
        } else {
          const sel = `[data-fd-act="${focus.act}"]${
            focus.mode ? `[data-mode="${focus.mode}"]` : ''
          }`;
          const holder = [...t.body.querySelectorAll('[data-path]')].find(
            (e) => e.dataset.path === focus.path && e.querySelector(sel),
          );
          target = holder && holder.querySelector(sel);
        }
        if (target) {
          target.focus();
        }
      }
    };

    const showTab = (id, focusButton) => {
      const t = tabs.find((x) => x.id === id);
      if (!t) {
        return;
      }
      const prev = active();
      if (prev && prev !== t && prev.body) {
        // Free the rendered rows of the tab being left.
        prev.body.replaceChildren();
      }
      S.tab = id;
      tabs.forEach((x) => {
        const on = x === t;
        x.panel.hidden = !on;
        if (x.button) {
          x.button.setAttribute('aria-selected', String(on));
          x.button.tabIndex = on ? 0 : -1;
        }
      });
      if (focusButton && t.button) {
        t.button.focus();
      }
      draw();
    };

    // ---- events ----
    const onClick = (e) => {
      const tabBtn = e.target.closest('[data-fd-tab]');
      if (tabBtn && root.contains(tabBtn)) {
        showTab(tabBtn.dataset.fdTab);
        return;
      }
      const viewBtn = e.target.closest('[data-fd-view]');
      if (viewBtn) {
        S.view = viewBtn.dataset.fdView;
        store.set(VIEW_KEY, S.view);
        draw();
        return;
      }
      const el = e.target.closest('[data-fd-act]');
      if (!el || !root.contains(el)) {
        return;
      }
      const t = active();
      const holder = el.closest('[data-path]');
      const path = holder ? holder.dataset.path : undefined;
      switch (el.dataset.fdAct) {
        case 'toggle':
          if (t.open.has(path)) {
            t.open.delete(path);
          } else {
            t.open.add(path);
          }
          draw({ path, act: 'toggle' });
          break;
        case 'text':
          if (t.shown.has(path)) {
            t.shown.delete(path);
          } else {
            t.shown.add(path);
          }
          draw({ path, act: 'text' });
          break;
        case 'mode':
          t.textMode[path] = el.dataset.mode;
          draw({ path, act: 'mode', mode: el.dataset.mode });
          break;
        case 'showall':
          t.showAll = true;
          draw({ act: 'showall' });
          break;
        case 'copypath':
          copy(path, `Copied path ${path}`);
          break;
        case 'copyvalue': {
          const v = index.get(path);
          copy(
            typeof v === 'string' ? v : JSON.stringify(v, null, 2),
            'Copied value',
          );
          break;
        }
        case 'copytext':
          copy(String(index.get(path)), 'Copied text');
          break;
        case 'expand':
          (function walk(v, p) {
            if (isObj(v) && !t.dups.has(p)) {
              t.open.add(p);
              entries(v).forEach(([k, c]) =>
                walk(c, join(p, k, Array.isArray(v))),
              );
            }
          })(t.data, '');
          draw();
          break;
        case 'collapse':
          t.open = new Set(['']);
          t.shown.clear();
          draw();
          break;
        case 'wrap':
          S.wrap = !S.wrap;
          draw();
          break;
        case 'copy':
          copy(t.text, 'Copied JSON');
          break;
        default:
      }
    };

    const onKeydown = (e) => {
      const tabBtn = e.target.closest && e.target.closest('[role="tab"]');
      if (tabBtn && root.contains(tabBtn)) {
        const keys = {
          ArrowRight: 1,
          ArrowLeft: -1,
          Home: 'first',
          End: 'last',
        };
        if (e.key in keys) {
          const at = tabs.findIndex((t) => t.button === tabBtn);
          let next = at;
          if (keys[e.key] === 'first') {
            next = 0;
          } else if (keys[e.key] === 'last') {
            next = tabs.length - 1;
          } else {
            next = (at + keys[e.key] + tabs.length) % tabs.length;
          }
          e.preventDefault();
          showTab(tabs[next].id, true);
        }
      }
      if (e.key === 'Escape' && e.target === input && input.value) {
        input.value = '';
        S.q = '';
        draw();
      }
    };

    let debounce = null;
    const onInput = () => {
      window.clearTimeout(debounce);
      debounce = window.setTimeout(() => {
        S.q = input.value;
        draw();
      }, 150);
    };

    root.addEventListener('click', onClick);
    root.addEventListener('keydown', onKeydown);
    input.addEventListener('input', onInput);

    showTab(S.tab);

    return {
      focusSearch() {
        input.focus();
        input.select();
      },
      destroy() {
        window.clearTimeout(debounce);
        window.clearTimeout(statusTimer);
        root.removeEventListener('click', onClick);
        root.removeEventListener('keydown', onKeydown);
        input.removeEventListener('input', onInput);
      },
    };
  }

  /**
   * The "/" key focuses the search box of the inspector nearest the viewport.
   *
   * @param {KeyboardEvent} e
   *   The keydown event.
   */
  function onDocumentKeydown(e) {
    if (e.key !== '/' || e.ctrlKey || e.metaKey || e.altKey) {
      return;
    }
    const t = e.target;
    if (
      t &&
      (t.isContentEditable || /^(input|textarea|select)$/i.test(t.tagName))
    ) {
      return;
    }
    let best = null;
    let bestDist = Infinity;
    instances.forEach((inst, root) => {
      const r = root.getBoundingClientRect();
      if (r.width === 0 && r.height === 0) {
        return;
      }
      let dist = 0;
      if (r.bottom < 0) {
        dist = -r.bottom;
      } else if (r.top > window.innerHeight) {
        dist = r.top - window.innerHeight;
      }
      // Among those on screen, prefer the one whose top is nearest the top.
      dist = dist * 10000 + (dist === 0 ? Math.abs(r.top) : 0);
      if (dist < bestDist) {
        bestDist = dist;
        best = inst;
      }
    });
    if (best) {
      e.preventDefault();
      best.focusSearch();
    }
  }

  /**
   * Behavior for data inspector components.
   *
   * @type {object}
   */
  Drupal.behaviors.flowdropDataInspector = {
    attach(context) {
      once('flowdrop-data-inspector', '[data-fd-inspector]', context).forEach(
        (root) => {
          instances.set(root, createInspector(root));
        },
      );
      if (instances.size && !keyListenerOn) {
        document.addEventListener('keydown', onDocumentKeydown);
        keyListenerOn = true;
      }
    },

    detach(context, settings, trigger) {
      if (trigger !== 'unload') {
        return;
      }
      [...instances.keys()].forEach((root) => {
        if (context.contains(root)) {
          instances.get(root).destroy();
          instances.delete(root);
          once.remove('flowdrop-data-inspector', root);
        }
      });
      if (!instances.size && keyListenerOn) {
        document.removeEventListener('keydown', onDocumentKeydown);
        keyListenerOn = false;
      }
    },
  };
})(Drupal, once);
