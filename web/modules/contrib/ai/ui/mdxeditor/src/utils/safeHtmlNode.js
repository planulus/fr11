import { GenericHTMLNode } from "@mdxeditor/editor";

/*
 * MDXEditor shows HTML in markdown, such as <details> or <iframe>, as a
 * GenericHTMLNode, which copies every attribute onto a real element. So
 * markdown from someone else (an imported chat, a shared prompt) could run
 * script through onerror, ontoggle, <script src>, <iframe src="javascript:">
 * or move every relative URL of the page with <base href>.
 *
 * This node only changes what the editor shows: well-known formatting tags
 * with a few harmless attributes. Other tags show as a plain span or div. The
 * markdown keeps the HTML exactly as it was written.
 */

const SAFE_TAGS = new Set([
  "a", "abbr", "address", "article", "aside", "b", "bdi", "bdo", "blockquote",
  "br", "caption", "cite", "code", "col", "colgroup", "data", "dd", "del",
  "details", "dfn", "div", "dl", "dt", "em", "figcaption", "figure", "footer",
  "h1", "h2", "h3", "h4", "h5", "h6", "header", "hgroup", "hr", "i", "ins",
  "kbd", "legend", "li", "main", "mark", "nav", "ol", "p", "pre", "q", "rp",
  "rt", "ruby", "s", "samp", "section", "small", "span", "strong", "sub",
  "summary", "sup", "table", "tbody", "td", "tfoot", "th", "thead", "time",
  "tr", "u", "ul", "var", "wbr",
]);

// No event handlers, ids, classes or data attributes: those could run code
// or trigger the behaviors of the page around the editor.
const SAFE_ATTRIBUTES = new Set([
  "abbr", "align", "cite", "colspan", "datetime", "dir", "headers", "height",
  "href", "lang", "open", "reversed", "rowspan", "scope", "span", "start",
  "title", "valign", "width",
]);

const URL_ATTRIBUTES = new Set(["href", "cite"]);

const SAFE_PROTOCOLS = new Set(["http:", "https:", "mailto:", "tel:"]);

/**
 * Whether a URL is safe to link to: http(s), mailto, tel or relative.
 */
function isSafeUrl(value) {
  try {
    return SAFE_PROTOCOLS.has(new URL(value, window.location.href).protocol);
  }
  catch {
    return false;
  }
}

export class SafeGenericHTMLNode extends GenericHTMLNode {
  static getType() {
    return "safe-generic-html";
  }

  static clone(node) {
    return new SafeGenericHTMLNode(node.__tag, node.__nodeType, node.__attributes, node.__key);
  }

  static importJSON(serializedNode) {
    const node = new SafeGenericHTMLNode(serializedNode.tag, serializedNode.mdxType, serializedNode.attributes);
    node.setFormat(serializedNode.format);
    node.setIndent(serializedNode.indent);
    node.setDirection(serializedNode.direction);
    return node;
  }

  exportJSON() {
    return { ...super.exportJSON(), type: SafeGenericHTMLNode.getType() };
  }

  createDOM() {
    const tag = String(this.__tag).toLowerCase();
    const safe = SAFE_TAGS.has(tag);
    const element = document.createElement(safe ? tag : (this.isInline() ? "span" : "div"));
    if (!safe) {
      return element;
    }
    (this.__attributes || []).forEach((attribute) => {
      const name = String(attribute?.name ?? "").toLowerCase();
      // JSX expressions, such as onClick={...}, are objects: never copied.
      if (!SAFE_ATTRIBUTES.has(name) || (typeof attribute.value !== "string" && attribute.value !== null)) {
        return;
      }
      const value = attribute.value ?? "";
      if (URL_ATTRIBUTES.has(name) && !isSafeUrl(value)) {
        return;
      }
      element.setAttribute(name, value);
    });
    return element;
  }
}

/**
 * Lexical nodes for the additionalLexicalNodes prop of MDXEditor.
 *
 * Every GenericHTMLNode the editor makes becomes a SafeGenericHTMLNode. It
 * is still a GenericHTMLNode, so the markdown export is unchanged.
 */
export const safeHtmlNodes = [
  SafeGenericHTMLNode,
  {
    replace: GenericHTMLNode,
    with: (node) => new SafeGenericHTMLNode(node.getTag(), node.getNodeType(), node.getAttributes()),
    withKlass: SafeGenericHTMLNode,
  },
];
