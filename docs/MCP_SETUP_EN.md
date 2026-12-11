# MCP Client Setup

WP Site Connector exposes a JSON-RPC 2.0 endpoint over authenticated HTTP POST.

## 1. Enable the endpoint and create a token

1. In WordPress, open **Settings → Site Connector**.
2. Enable the MCP gateway and save.
3. Select **Generate/rotate MCP token**.
4. Copy the generated token immediately. It is displayed once; WordPress stores only its SHA-256 hash.

## 2. Configure your MCP client

Use the endpoint displayed in the plugin settings. The default path is:

```text
https://YOUR-SITE.example/wp-json/site-connector/v1/mcp
```

Configure the HTTP header:

```http
Authorization: Bearer YOUR_MCP_TOKEN
```

The client must support remote MCP over HTTP POST and custom Authorization headers. Do not put the token in the URL or query string.

For browser-based clients, add the exact Origin (scheme, host, and optional port) to the plugin's Origin allowlist. Server-to-server clients usually omit Origin and do not need an allowlist entry.

## 3. Test the connection

Example `initialize` request:

```http
POST /wp-json/site-connector/v1/mcp HTTP/1.1
Host: YOUR-SITE.example
Authorization: Bearer YOUR_MCP_TOKEN
Content-Type: application/json
Accept: application/json

{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-11-25","capabilities":{},"clientInfo":{"name":"my-agent","version":"1.0.0"}}}
```

List tools:

```json
{"jsonrpc":"2.0","id":2,"method":"tools/list","params":{}}
```

Call a read-only tool:

```json
{"jsonrpc":"2.0","id":3,"method":"tools/call","params":{"name":"site_overview","arguments":{}}}
```

## 4. Available protocol behavior

- JSON-RPC 2.0 request/response over HTTP POST.
- Protocol versions negotiated by the implementation: `2025-03-26`, `2025-06-18`, and `2025-11-25`.
- No session state is maintained.
- A standalone GET/SSE stream is not implemented; GET returns HTTP 405.
- Notifications are accepted without a JSON-RPC response body.

## Troubleshooting

| Status / symptom | What to check |
|---|---|
| `401 Unauthorized` | Confirm the `Authorization: Bearer ...` header and rotate/copy the current token if needed. |
| `403 Forbidden` | Confirm MCP is enabled, a token exists, and the request Origin is allowlisted when an Origin header is present. |
| Client cannot list tools | Confirm the client supports HTTP POST, JSON-RPC, and custom Authorization headers. |
| Google reports fail | Check OAuth access, numeric GA4 Property ID, exact Search Console property URL, and API enablement in Google Cloud. |
| WooCommerce tools are absent | Confirm WooCommerce is installed and active. |

If a token may have leaked, rotate it in WordPress immediately. The old token becomes invalid.
