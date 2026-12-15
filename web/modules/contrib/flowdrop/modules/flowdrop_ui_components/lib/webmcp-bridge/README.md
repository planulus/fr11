# WebMCP bridge widget (vendored)

`webmcp.js` is the page-side widget of [`@jason.today/webmcp`](https://github.com/jasonjmcghee/webmcp)
0.1.13 (MIT, see `LICENSE`), copied verbatim from the npm package's `src/webmcp.js`.

It relays tools a page registers to a localhost MCP server the user runs
(`npx -y @jason.today/webmcp@latest --mcp`, configured in Claude Code, Claude
Desktop, Cursor, …), so a desktop MCP client can drive the FlowDrop editor's
WebMCP tools in a browser without Chrome's `enable-webmcp-testing` flag.

The editor loads it only when a site administrator enables **Load the desktop
bridge widget** under Browser agents at `/admin/flowdrop/config/ui-settings`
(`webmcp_bridge`, off by default; needs `webmcp_tools` on), and only when the
browser has no native `document.modelContext`. Update by copying the file from a newer
release; do not edit it here.

The file is attached through the `flowdrop_ui_components/webmcp-bridge` library
by the editor page controller, never injected by hand, so it gets Drupal's
versioned URL and aggregation. Its top-level `class WebMCP` is a global lexical
binding (not a `window` property); editor.js, a classic script, reads it directly.
Upstream source: `https://registry.npmjs.org/@jason.today/webmcp/-/webmcp-0.1.13.tgz`,
path `src/webmcp.js` — diff against that to verify the copy.
