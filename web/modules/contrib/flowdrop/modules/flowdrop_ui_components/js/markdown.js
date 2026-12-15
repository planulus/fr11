/**
 * @file
 * FlowDrop escape-first Markdown, shared by the data inspector and the session
 * transcript.
 *
 * The whole string is escaped before any pattern runs, so no author HTML can
 * survive. Headings are clamped to h4-h6 so they never break the page outline.
 * Exposes Drupal.flowdropMarkdown = {esc, escAttr, safeUrl, render}.
 *
 * @param {object} Drupal The Drupal API namespace.
 */

((Drupal) => {
  const esc = (s) =>
    String(s)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;');
  const escAttr = (s) => esc(s).replace(/"/g, '&quot;').replace(/'/g, '&#39;');

  /**
   * Allows only http(s), root-relative and fragment URLs.
   *
   * @param {string} url
   *   The candidate URL.
   * @return {string|null}
   *   The trimmed URL, or null when its scheme is not allowed.
   */
  const safeUrl = (url) => {
    const u = String(url).trim();
    return /^(https?:\/\/|\/(?![/\\])|#)/i.test(u) ? u : null;
  };

  /**
   * Renders Markdown to HTML, escaping first.
   *
   * The whole string is escaped before any pattern runs, so no author HTML can
   * survive; the patterns only add tags around already-escaped text. Links keep
   * only http(s), root-relative and fragment targets.
   *
   * @param {string} source
   *   The Markdown.
   * @return {string}
   *   Safe HTML.
   */
  function renderMarkdown(source) {
    const stash = [];
    const keep = (html) => `\uE000${stash.push(html) - 1}\uE001`;
    let t = esc(source.replace(/[\uE000\uE001]/g, '').replace(/\r\n?/g, '\n'));

    t = t.replace(/^```\w*\n([\s\S]*?)^```[ \t]*$/gm, (m, code) =>
      keep(`<pre><code>${code}</code></pre>`),
    );
    t = t.replace(/`([^`\n]+)`/g, (m, code) => keep(`<code>${code}</code>`));
    t = t.replace(/\[([^\]\n]+)\]\(([^)\s]+)\)/g, (m, label, url) => {
      const href = safeUrl(url.replace(/&amp;/g, '&'));
      return href
        ? keep(
            `<a href="${escAttr(href)}" rel="noopener noreferrer">${label}</a>`,
          )
        : label;
    });

    const inline = (s) =>
      s
        .replace(
          /\*\*(.+?)\*\*|__(.+?)__/g,
          (m, a, b) => `<strong>${a || b}</strong>`,
        )
        .replace(/\*(?!\s)([^*\n]+?)\*/g, '<em>$1</em>')
        .replace(/(^|[^\w])_([^_\n]+)_(?!\w)/g, '$1<em>$2</em>');

    const out = [];
    let para = [];
    let list = null;
    const flushPara = () => {
      if (para.length) {
        out.push(`<p>${inline(para.join('\n'))}</p>`);
        para = [];
      }
    };
    const flushList = () => {
      if (list) {
        out.push(
          `<${list.tag}>${list.items.map((i) => `<li>${inline(i)}</li>`).join('')}</${list.tag}>`,
        );
        list = null;
      }
    };
    const isStash = (l) => /^\uE000\d+\uE001$/.test(l);
    t.split('\n').forEach((line) => {
      const trimmed = line.trim();
      const heading = line.match(/^(#{1,6})\s+(.*?)\s*$/);
      const item = line.match(/^\s*([*+-]|\d+[.)])\s+(.*)$/);
      if (trimmed === '') {
        flushPara();
        flushList();
      } else if (heading) {
        flushPara();
        flushList();
        // The page already owns h1-h3: # becomes h4, ## h5, deeper h6.
        const level = Math.min(heading[1].length + 3, 6);
        out.push(`<h${level}>${inline(heading[2])}</h${level}>`);
      } else if (/^(-{3,}|\*{3,}|_{3,})\s*$/.test(line)) {
        flushPara();
        flushList();
        out.push('<hr>');
      } else if (item) {
        flushPara();
        const tag = /\d/.test(item[1]) ? 'ol' : 'ul';
        if (list && list.tag !== tag) {
          flushList();
        }
        list = list || { tag, items: [] };
        list.items.push(item[2]);
      } else if (isStash(trimmed)) {
        flushPara();
        flushList();
        out.push(trimmed);
      } else {
        flushList();
        para.push(line);
      }
    });
    flushPara();
    flushList();

    let html = out.join('\n');
    // Placeholders can nest (a code span inside a link label).
    for (let i = 0; i < 3 && /\uE000/.test(html); i += 1) {
      html = html.replace(/\uE000(\d+)\uE001/g, (m, n) => stash[n]);
    }
    return html;
  }

  Drupal.flowdropMarkdown = { esc, escAttr, safeUrl, render: renderMarkdown };
})(Drupal);
