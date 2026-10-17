/**
 * Connection snippets for the AI Agent (MCP) Connect tab: per-site server key,
 * Claude Code commands, Cursor / VS Code install links and API-token snippets.
 * Pure functions (no React, no i18n) so `npm run test:js` can run them directly.
 */

/* eslint-disable digispot-i18n/no-untranslated -- commands, config and protocol text, never translated */

export const SERVER_NAME = 'digispot-wordpress';

/**
 * Claude Desktop key for one site: `wp-<slug>`. The slug is host + port + install path,
 * lowercased, without a leading `www.`, non [a-z0-9] runs as single dashes. Slugs over 15
 * characters become a 10-character prefix plus a 4-character hash, so the key stays at most
 * 18 characters and `mcp__` + key + `__` + the longest tool name (33) fits Cursor's 60.
 */
export function siteServerKey(siteUrl: string): string {
  let site = siteUrl;
  try {
    const u = new URL(siteUrl);
    // The site's identity is host + port + install path (subfolder installs share a host).
    const path = u.pathname.replace(/\/wp-json(\/.*)?$/, '').replace(/\/index\.php$/, '');
    site = `${u.hostname}${u.port ? `-${u.port}` : ''}${path}`;
  } catch {
    // Not a full URL: slug the raw value.
  }
  const full = site
    .toLowerCase()
    .replace(/^www\./, '')
    .replace(/[^a-z0-9]+/g, '-')
    .replace(/^-+|-+$/g, '');
  if (!full) return 'wp-site';
  if (full.length <= 15) return `wp-${full}`;
  // Too long to show whole: keep a readable prefix plus a hash of the full identity,
  // so two sites that share the prefix (example.com / example.in) never collide.
  let h = 0x811c9dc5;
  for (let i = 0; i < full.length; i++) h = Math.imul(h ^ full.charCodeAt(i), 0x01000193);
  const hash = (h >>> 0).toString(36).padStart(4, '0').slice(-4);
  return `wp-${full.slice(0, 10).replace(/-+$/, '')}-${hash}`;
}

/** Base64 of the UTF-8 bytes, as `printf '%s' … | base64` produces for the Basic header. */
export function base64Utf8(value: string): string {
  let bin = '';
  new TextEncoder().encode(value).forEach((b) => (bin += String.fromCharCode(b)));
  return btoa(bin);
}

/** `Authorization` value for an application password. */
export function basicAuth(user: string, password: string): string {
  return `Basic ${base64Utf8(`${user}:${password}`)}`;
}

/**
 * The `claude mcp add` command with an application password. One line, double quotes, header
 * encoded here (not `$(printf … | base64)`): the same command runs in bash, zsh, PowerShell and
 * cmd, and the quotes keep `?rest_route=` (plain permalinks) from globbing.
 */
export function claudeCodeCommand(url: string, user: string, password: string): string {
  return `claude mcp add --transport http --scope local ${SERVER_NAME} "${url}" --header "Authorization: ${basicAuth(user, password)}"`;
}

/** The `claude mcp add` command for one-URL sign-in: no secret; `/mcp` then opens the browser. */
export function claudeCodeSignInCommand(url: string): string {
  return `claude mcp add --transport http ${siteServerKey(url)} "${url}"`;
}

/**
 * "Add to Cursor" link: Cursor's MCP install deeplink with a URL-only config (base64 JSON).
 * Safe to show because one-URL sign-in carries no secret; Cursor then asks the user to sign in.
 */
export function cursorInstallLink(url: string): string {
  const config = base64Utf8(JSON.stringify({ url }));
  return `cursor://anysphere.cursor-deeplink/mcp/install?name=${encodeURIComponent(siteServerKey(url))}&config=${encodeURIComponent(config)}`;
}

/** "Add to VS Code" link: VS Code's MCP install URI for a remote (HTTP) server. */
export function vscodeInstallLink(url: string): string {
  return `vscode:mcp/install?${encodeURIComponent(JSON.stringify({ name: siteServerKey(url), type: 'http', url }))}`;
}

/** Snippets for an API token: the header, a curl check, and the OpenAI Responses API tool. */
export function apiTokenSnippets(url: string, token: string): { header: string; curl: string; openai: string } {
  const header = `Authorization: Bearer ${token}`;
  const init = JSON.stringify({ jsonrpc: '2.0', id: 1, method: 'initialize', params: { protocolVersion: '2025-06-18', capabilities: {}, clientInfo: { name: 'check', version: '1' } } });
  const curl = `curl -s -X POST "${url}" -H "${header}" -H "Content-Type: application/json" -H "Accept: application/json, text/event-stream" -d '${init}'`;
  const openai = JSON.stringify(
    {
      type: 'mcp',
      server_label: siteServerKey(url).replace(/-/g, '_'),
      server_url: url,
      headers: { Authorization: `Bearer ${token}` },
      require_approval: 'always',
    },
    null,
    2,
  );
  return { header, curl, openai };
}
