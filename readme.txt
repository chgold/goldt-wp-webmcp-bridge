=== Goldnat AI Connect ===
Contributors: chagold
Tags: ai, servio, rest-api, oauth, ai-agent
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.8.0
License: GPLv3 or later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Connect Claude, ChatGPT, Gemini and other AI agents to your site with secure OAuth 2.0 sign-in. 23 read tools, no passwords shared.

== Description ==

**Goldnat AI Connect** lets AI agents such as Claude, ChatGPT and Gemini work with your site. They sign in with OAuth 2.0, act only with the permissions of the user who approved them, and talk to your site through the Servio Protocol.

Perfect for AI-powered customer support, automated content analysis, intelligent search, and custom AI integrations.

= ✨ Features =

* **Servio Protocol Support** - Industry-standard AI integration
* **Secure OAuth 2.0** - Same security standard as Google, Facebook, GitHub - your passwords stay safe
* **8 Pre-registered AI Clients** - Claude, ChatGPT, Gemini, Grok, Perplexity, Copilot, Meta AI, DeepSeek
* **23 Read Tools** - Posts, pages, media, comments, categories, tags, menus, users and site information, plus optional translation via MyMemory API
* **Translation Provider** - Choose AI self-translate, MyMemory API, or disabled
* **Dynamic Manifest** - Instructions adapt to your settings so AI agents don't invent capabilities
* **Rate Limiting** - Prevent abuse (50 req/min default)
* **Security Controls** - Token management, block specific users
* **Zero Configuration** - Works out of the box
* **Extensible** - Add custom tools via developer hooks

= 🎯 Quick Start for AI Users =

**Using ChatGPT or Claude?**

Tell your AI agent:
> "I want to connect you to my WordPress site at https://mysite.com using the Goldnat AI Connect plugin. The manifest is at /api/aiconnect-manifest. Use OAuth 2.0 with client_id: claude-ai"

The AI will guide you through OAuth authorization - you'll approve access in your browser.

= 🤖 Supported AI Agents =

**Pre-registered and ready to connect:**

* **Claude AI** - Use `client_id: claude-ai` (Anthropic)
* **ChatGPT** - Use `client_id: chatgpt` (OpenAI)
* **Gemini** - Use `client_id: gemini` (Google)
* **Grok** - Use `client_id: grok` (xAI)
* **Perplexity AI** - Use `client_id: perplexity`
* **Microsoft Copilot** - Use `client_id: copilot`
* **Meta AI** - Use `client_id: meta-ai` (Facebook)
* **DeepSeek** - Use `client_id: deepseek`

All clients use OAuth 2.0 with PKCE and `redirect_uri: urn:ietf:wg:oauth:2.0:oob` (out-of-band).

= 🛠️ Available Tools =

All tools only read, and every result is limited to what the signed-in user may see on the site.

* **Posts:** wordpress.searchPosts, wordpress.getPost, wordpress.listPosts, wordpress.getPostTypes
* **Pages:** wordpress.searchPages, wordpress.getPage, wordpress.listPages
* **Media:** wordpress.getMedia, wordpress.listMedia, wordpress.searchMedia
* **Comments:** wordpress.getComments, wordpress.listComments
* **Categories and tags:** wordpress.listCategories, wordpress.getCategories, wordpress.listTags, wordpress.getTags, wordpress.getTaxonomies
* **Site:** wordpress.getSiteInfo, wordpress.getSiteSettings, wordpress.getMenus, wordpress.getContentStats
* **Users:** wordpress.getCurrentUser, wordpress.getUsers
* **Translation (optional):** translation.translate, translation.getSupportedLanguages - only when the Translation Provider is MyMemory API

= 🔒 How Authentication Works =

**Secure OAuth 2.0 Authentication:**

Uses the same security standard trusted by Google, Facebook, and GitHub:

1. AI agent initiates OAuth flow with code challenge (PKCE)
2. User approves in browser (consent screen)
3. Agent receives one-time authorization code
4. Agent exchanges code for access token using code verifier
5. Agent uses token for API calls

**The AI agent operates as the user who authorized:**
* The agent receives an OAuth token linked to that user's ID
* All API requests run with that user's permissions
* The agent respects WordPress user capabilities

**Examples:**

**If Administrator authorizes:**
* ✅ Sees all posts (including drafts, private)
* ✅ Full access based on admin capabilities

**If Subscriber authorizes:**
* ✅ Sees only published content
* ❌ Cannot see drafts or private content

**Security:** Authorization codes are one-time use (10 min expiry). Access tokens expire after 1 hour. Refresh tokens valid for 30 days. PKCE ensures tokens can't be stolen.

= ⚙️ Admin Settings =

Configure the plugin at **Goldnat AI Connect → Settings**:

**Translation Provider:**

* **AI Self-Translate** (default) - The AI agent handles translation on its own; no translation tools appear in the manifest
* **MyMemory API** - Plugin calls MyMemory and returns translated text; `translation.translate` and `translation.getSupportedLanguages` tools are added to the manifest
* **Disabled** - Translation tools are hidden from the manifest entirely

**Rate Limiting:**

* Default: 50 requests per minute, 1,000 per hour (per user)
* Adjust both values in **Goldnat AI Connect → Settings**

= 🔐 Admin Controls =

**For Site Administrators:**

Manage security from the WordPress admin panel:

* **Revoke OAuth Tokens** - Go to **Goldnat AI Connect → OAuth Tokens** to view and revoke active tokens
* **Block Users** - Go to **Goldnat AI Connect → Settings** → scroll to "Manage User Access" section
* **Rate Limits** - Configure request limits in **Goldnat AI Connect → Settings** (default: 50/min, 1000/hour)

= 💬 We Need Your Feedback! =

Help us build what YOU need:

* 💡 **What tools would be most useful?** Tell us which WordPress features you'd like AI agents to access
* 🐛 **Found a bug?** Report it so we can fix it quickly  
* ⭐ **Feature requests** - We prioritize based on community feedback

**How to provide feedback:**
* GitHub: https://github.com/chgold/goldt-wp-webmcp-bridge/issues
* WordPress.org: Support forum

Your feedback directly shapes the future of this plugin!

== Installation ==

= Automatic Installation =

1. Go to **Plugins → Add New** in WordPress admin
2. Search for "Goldnat AI Connect"
3. Click **Install Now** and then **Activate**

= Manual Installation =

1. Download the plugin zip file
2. Go to **Plugins → Add New → Upload Plugin**
3. Upload the zip file and click **Install Now**
4. Activate the plugin

**Note:** All required dependencies are included. No manual setup required!

= Setup =

**No setup required!** The plugin works immediately after activation.

**Optional:** Configure rate limits in **Goldnat AI Connect → Settings**

**For detailed setup and testing examples**, see the [plugin documentation on GitHub](https://github.com/chgold/goldt-wp-webmcp-bridge).

== Troubleshooting ==

= Missing Dependencies Error =

**Symptoms:**
* Red error notice in WordPress admin
* Plugin appears active but doesn't work
* REST API endpoints return 404

**Solutions:**

1. **Download complete plugin** (Recommended)
   * Get the full ZIP with dependencies from [GitHub Releases](https://github.com/chgold/goldt-wp-webmcp-bridge/releases)
   * Delete the incomplete plugin folder
   * Upload and activate the complete version

2. **Manual composer install** (Advanced)
   * SSH into your server
   * Run: `cd /path/to/wp-content/plugins/goldt-webmcp-bridge && composer install --no-dev`

**Common causes:**
* `exec()` function disabled on server
* Composer not available on shared hosting
* Plugin directory not writable

**How to diagnose:**
* Go to **Goldnat AI Connect → Settings** in WordPress admin
* Check the "Environment Status" table
* Look for red ✗ marks showing the exact issue

= Database Tables Missing Error =

**Symptoms:**
* Red error notice: "OAuth database tables were not created"
* OAuth authorization fails

**Solution:**
1. Deactivate the plugin
2. Reactivate the plugin
3. Check **Goldnat AI Connect → Settings** to verify "OAuth Tables: ✓ Created"

**If problem persists:**
* Your database user may not have CREATE TABLE permissions
* Contact your hosting provider or check wp-config.php

= OAuth Authorization Fails =

**Symptoms:**
* Clicking "Authorize" button does nothing
* Redirect loop during OAuth flow
* "invalid_client" or "invalid_request" errors

**Solutions:**

1. **Clear WordPress rewrite rules:**
   * Go to **Settings → Permalinks**
   * Click "Save Changes" (flushes rewrite rules)

2. **Verify OAuth tables exist:**
   * Go to **Goldnat AI Connect → Settings**
   * Check "OAuth Tables: ✓ Created"

3. **Verify client exists:**
   * Default clients (claude-ai, chatgpt, etc.) are auto-created
   * If missing, deactivate and reactivate plugin

= REST API Returns 404 =

**Symptoms:**
* `/api/aiconnect-manifest` returns 404
* Tools API calls fail with 404

**Solutions:**

1. **Flush permalinks:**
   * Go to **Settings → Permalinks**
   * Click "Save Changes"

2. **Reactivate plugin:**
   * Go to **Plugins** page
   * Deactivate and reactivate "Goldnat AI Connect"

3. **Check WordPress REST API:**
   * Visit: `http://yoursite.com/wp-json/`
   * If this also returns 404, your REST API is disabled or blocked
   * Check for conflicting security plugins
   * Review .htaccess rules

= Still Having Issues? =

**Before asking for help, gather this information:**

1. Go to **Goldnat AI Connect → Settings**
2. Take screenshot of "Environment Status" table
3. Check browser console for errors (F12 → Console)
4. Check WordPress debug log (if enabled)

**Get support:**
* GitHub: https://github.com/chgold/goldt-wp-webmcp-bridge/issues
* WordPress.org: Support forum

== Frequently Asked Questions ==

= What is the Servio Protocol? =

The Servio Protocol is a standardized protocol for connecting AI agents to web services. It defines how AI assistants discover, authenticate with, and execute tools on web platforms. Goldnat AI Connect implements Servio across every supported platform (WordPress, XenForo, Drupal, Shopify, and more) so the same AI agent can talk to any of them with identical semantics.

= Does this work with ChatGPT and Claude? =

Yes! Goldnat AI Connect works with any AI platform that supports REST APIs. This includes ChatGPT (OpenAI), Claude (Anthropic), Make.com, Zapier, and custom applications.

= Why does reading public content require authentication? =

All API calls require authentication for security:
* **Rate Limiting** - Prevents spam and abuse
* **Monitoring** - Track who uses your API
* **Security** - Protects against data scraping and DDoS attacks

This is the industry standard (Twitter, GitHub, Google APIs all require auth).

**Exception:** The manifest endpoint is public (no auth needed).

= How does the AI agent authentication work? =

**OAuth 2.0 Authorization:** The AI agent operates as the WordPress user who authorized it.

When a user approves access through the OAuth consent screen:
* The agent receives an access token linked to that user's ID
* All API requests run with that user's permissions
* The agent inherits the user's capabilities

**Security:** 
* No passwords are transmitted - only authorization codes
* PKCE prevents authorization code interception
* Tokens are time-limited (1 hour) and can be revoked
* The agent respects WordPress user capabilities

= Is Redis required? =

No, Redis is optional. The plugin works perfectly with WordPress transients. However, Redis is recommended for high-traffic sites (>1,000 requests/day) as it provides better rate limiting performance.

= Can I add custom tools? =

Yes! Goldnat AI Connect is extensible. Use WordPress hooks to add custom tools:

```php
add_action('goldtwmcp_register_modules', function($goldtwmcp_plugin) {
    $manifest = $goldtwmcp_plugin->get_manifest_instance();
    $manifest->register_tool('mysite.getStats', [...]);
});
```

**Important:** Place your custom tools in your theme's `functions.php` or a separate plugin - they will be preserved during plugin updates.

See the [plugin documentation](https://github.com/chgold/goldt-wp-webmcp-bridge) for more details.

= How long do tokens last? =

* **Access Token**: 1 hour (3600 seconds)
* **Refresh Token**: 30 days (2,592,000 seconds)

Use the refresh token to get a new access token without re-authentication.

= Can I revoke access? =

Yes! Multiple options:

**Revoke specific OAuth token:**
* Go to **Goldnat AI Connect → OAuth Tokens**
* Find the token and click "Revoke"

**Block specific user:**
* Go to **Goldnat AI Connect → Settings**
* Enter user ID in "Block User" section
* User cannot authenticate or use existing tokens

= How do I troubleshoot authentication errors? =

**Common issues:**

* **"invalid_client"** - Check client_id (use: claude-ai, chatgpt, or gemini)
* **"invalid_grant"** - Authorization code expired or already used (codes are one-time, 10 min expiry)
* **"access_denied"** - User is blocked (check Goldnat AI Connect → Settings → Manage User Access)
* **"Token expired"** - Access token expired after 1 hour, use refresh token to get new access token
* **"Rate limit exceeded"** - Wait for retry period or increase limits in Settings

Enable WordPress debug mode and check `wp-content/debug.log` for details.

= Can I connect n8n or another automation tool? =
Yes, through Goldnat AI Connect > Approved apps (1.5.0 and later). Tools like n8n sign in with OAuth but cannot introduce themselves to your site, so the administrator adds them by hand:

1. In n8n, create a credential of type "MCP OAuth2 API" and copy its "OAuth Redirect URL" (for example https://n8n.example.com/rest/oauth2-credential/callback; a self-hosted n8n on the same computer: http://localhost:5678/rest/oauth2-credential/callback).
2. In WordPress, Goldnat AI Connect > Approved apps > Add an app: a name, that exact URL as the callback URL, the permission levels (for example read and write), keep "Issue a client secret" on. Copy the client ID and the client secret (the secret is shown only once).
3. In the n8n credential: "Use Dynamic Client Registration" off; Grant Type: PKCE; Authorization URL and Access Token URL: as shown on the Approved apps page; Client ID and Client Secret: from step 2; Scope: for example "read write"; Authentication: Header. Click "Connect my account", sign in to your site and approve.
4. In an n8n "MCP Client" node: Server Transport "HTTP Streamable", MCP Endpoint URL {your site}/api/aiconnect-mcp, Authentication "MCP OAuth2", and the credential from step 3.

n8n renews the sign-in by itself (refresh token), so the workflow keeps working after the 1-hour access token ends. The app acts only as the person who connected it, with that person's permissions; actions that delete things or move money still wait for that person's approval on your site (the tool answers with the approval link and does nothing until then), and every call is in the AI activity log. Deleting the app on the Approved apps page disconnects it at once. Callback URLs must be exact https addresses (http only for localhost / 127.0.0.1); wildcards are not accepted, and the site never accepts a callback URL that an app sends without the administrator having added it.

= Where can I get support? =

* **Community**: WordPress.org support forums

== Screenshots ==

1. Goldnat AI Connect dashboard - system status and quick access to settings
2. Settings - security controls, rate limits and user management
3. Connect page - one prompt connects Claude, ChatGPT, Gemini and other AI agents
4. An AI agent working on your site through Goldnat AI Connect

== Changelog ==

= 1.8.0 - 2026-12-29 =
* Changed (security, also on updated sites): tools offered to other plugins as WordPress Abilities are now read-only by default. When the WordPress MCP Adapter, an AI feature of WordPress or another plugin on the site runs our tools as Abilities, it gets only the tools that read; tools that change things are not offered and a call to one is refused and written to the AI activity log. New setting under Goldnat AI Connect > Connect AI apps (MCP) > "Tools through other plugins (WordPress Abilities)": only tools that read (default) / all tools / off (filter `goldtwmcp_abilities_mode`). A site that updates from an earlier version moves to read-only on this path too; administrators see a one-time notice with a link to the setting. Our own connection - the prompt, the tool address and the MCP address, with the user's approval - is not changed.
* New: "Drafts only" for AI (Goldnat AI Connect > Settings > AI changes; off by default). When it is on, everything an AI agent writes - posts, pages, products and other public content - is saved as a draft whatever status it asks for, and the answer tells the agent so and gives the edit link. An agent cannot publish or schedule; a person does. Taking an item off the site (back to draft, pending or private) and editing drafts work as usual. A change to an item that is already published, or scheduled for publication, is not made on the first call: the agent is told the item is live (or will go public by itself at its date) and nothing is changed; the change is made only when it sends the same call again with `"acknowledge_live": true`, and the AI activity log records it. Or choose "Refuse" and such items cannot be changed by an agent at all. An agent can never publish a scheduled item or move its date. Checked on every way in (tool address, MCP address, WordPress Abilities, an approval given later, a standing approval). The acknowledgement never replaces the user's own approval. Hosts can fix the switch with `define( 'GOLDTWMCP_DRAFTS_ONLY', true );` (filters `goldtwmcp_drafts_only`, `goldtwmcp_drafts_only_published`, `goldtwmcp_drafts_only_post_type`). Limit: changes that do not go through WordPress's post save (a product's price, SEO fields, terms, comments) are not held as drafts.
* New: a small, dismissible request to rate the plugin. It is shown only to administrators, only on the Goldnat AI Connect screens, and only after real use (at least 25 successful AI actions, 14 days since installation, activity in the last 30 days). Three answers: rate / maybe later / do not ask again. Nothing is sent to us.
* Fix: a site without a Redis server is quieter and faster - the plugin no longer tries to connect to Redis on every request and no longer fills the error log. A site with Redis works as before.
* Fix (reliability): any failure of the Redis client now falls back to the built-in rate-limit counters instead of stopping the request. Before, on a site with a Redis server and a package that missed one library folder, the tool addresses answered with an error.
* Fix (packaging): the `psr/http-message` library files are now part of the plugin's own source, so every package built from it contains them. The package on wordpress.org always had them; packages downloaded from our own store (1.2.17 to 1.7.0) did not.
* Fix: a tool that an add-on registers late in the page load (for example the tools of the Elementor add-on) is now offered as a WordPress Ability too.
* Translations: Hebrew for all new texts. Other languages show the new texts in English for now.
* Tests: tests/abilities-guard-regression.php, tests/abilities-late-tools-regression.php, tests/abilities-mcp-adapter-proof.php, tests/drafts-only-regression.php, tests/rating-notice-regression.php, tests/redis-fallback-regression.php, tests/vendor-files-regression.php.

= 1.7.0 - 2026-12-22 =
* New: one-click connect. A "Connect to Claude" button on Goldnat AI Connect > Connect AI apps (MCP), and in a new "Connect an AI app" section on every signed-in user's own profile page. It opens Claude's "Add custom connector" window with this site's name and MCP address already filled in (Claude's documented install link); you click Add, then Connect, sign in on this site and approve. Nothing to copy. Administrators also get the same link for a Claude Team or Enterprise organization.
* New: a "Copy address" button for ChatGPT and other MCP apps (they have no documented link that fills in the address).
* Security: sign-in is unchanged - PKCE S256 only, the app's callback address must match exactly, and no automatic app registration. The link carries no secret, token or user id, only the public MCP address, and is built from this site's own settings. The buttons show only when the MCP address is on (filter `goldtwmcp_connect_links_enabled` hides them), and show when "Read-only for AI" is on.
* Translations: Hebrew for the new texts.

= 1.6.1 - 2026-12-20 =
* New: on a site that was updated from an earlier version, "Read-only for AI" stays off (as in 1.6.0). Administrators now see a short notice that AI agents can currently change content, with a "Turn on read-only for AI" button (it turns on the same switch as Settings > AI changes) and a "Keep changes allowed" link. The notice is shown only to administrators, only on the Dashboard, the Plugins screen and the Goldnat AI Connect screens, never on the site itself. Once dismissed (the link or the X) it does not come back for that administrator. It is not shown when the switch is on, when an administrator already changed the switch, or when the switch is fixed by `GOLDTWMCP_AI_READ_ONLY` or the `goldtwmcp_ai_read_only` filter.
* Translations: Hebrew for the notice and for the 1.6.0 "Read-only for AI" setting.
* Tests: tests/read-only-notice-regression.php.

= 1.6.0 - 2026-12-20 =
* New: "Read-only for AI" (Goldnat AI Connect > Settings > AI changes). One switch for the whole site: when it is on, AI agents can still read, but every action that changes something - create, edit, delete, settings - is refused before it runs, for every user and in every Goldnat add-on, with a clear message ("an administrator has turned off changes by AI agents"). Nothing is changed and nothing waits for approval. It is checked on the site itself, on every way in: the tool address, the direct MCP address, WordPress Abilities and an approval given later on the confirmation page. Every refused call is in the AI activity log. The manifest says so up front (`site_policy.read_only`), and so do the MCP instructions.
* Default: ON for a new installation (nothing can change until an administrator decides to allow it); OFF when you update from an earlier version, so sites keep working as before. Hosts can fix it with `define( 'GOLDTWMCP_AI_READ_ONLY', true );` in wp-config.php (filter `goldtwmcp_ai_read_only`).
* Tests: tests/read-only-mode-regression.php.

= 1.5.0 - 2026-12-15 =
* New: Approved apps (Goldnat AI Connect > Approved apps). The administrator adds an OAuth app by hand - name, its exact callback URL(s) (https; http only for localhost / 127.0.0.1), the most it may ask for (permission levels) and an optional client secret (shown once, kept only as a SHA-256 fingerprint). Tools such as n8n, which cannot introduce themselves to your site, can then connect to the MCP address with a normal sign-in and renew it by themselves (refresh token) instead of a copied token that stops after an hour. The app acts only as the person who signed in: the same permissions, approval for actions that delete things or move money, rate limits and activity log. Deleting an app disconnects every connection it holds at once. Step-by-step for n8n: see the FAQ and the Approved apps page.
* New: the token address accepts client authentication with HTTP Basic (client_secret_basic) or in the request body (client_secret_post); an app with a client secret must send it, on sign-in and on every renewal (401 invalid_client otherwise). Apps without a secret (Claude, ChatGPT, goldnat and the other built-in apps) are not affected. The sign-in metadata lists the two methods.
* Unchanged on purpose: no dynamic client registration - a sign-in request can never add a callback URL; every callback URL is checked exactly as before (PKCE S256 required).
* Database: OAuth schema 2.0.12 (two columns on the clients table, added automatically). Tests: tests/approved-apps-regression.php.

= 1.4.0 - 2026-12-11 =
* New: AI activity log. Every action an AI agent takes - done, refused, failed, waiting for the user's approval or approved - is recorded once: time, user, AI app, tool, a shortened summary of the input (passwords, tokens and e-mail addresses masked), result, the item it acted on, the approval or permission used, IP address. Admins see everything under Goldnat AI Connect > AI activity log (filters, details, CSV export); every user sees their own under Users > My AI activity. Kept 90 days by default (setting), deleted with the user's account, included in WordPress's personal-data export and erase tools.
* New: Undo (paid edition - needs Goldnat AI Connect Pro or another Goldnat add-on with write tools; the free plugin on its own only reads). Changes made through the WordPress content tools can be undone for 30 days (setting): new posts, pages, comments and tags go to the trash / are deleted, edits get their previous values back, trashed items come back with their previous status, comment moderation goes back to the previous status. Undo uses the same WordPress functions and permission checks as the admin screens, stops with a warning when someone changed the item afterwards, and asks the user to confirm when it removes something. E-mails, notifications, payments and permanent deletions cannot be undone and are shown as such.
* New tools: listActionLog (your own activity) and undoAction. Every tool answer carries the header X-Servio-Audit-Id. Add-ons can register undo handlers (filter `goldtwmcp_undo_handlers`). Manifest: top-level `audit` object (`servio-audit-v1`).
* Database: new table goldtwmcp_audit_log (added automatically). Tests: tests/audit-log-regression.php.
* New: direct MCP address. Paste {your site}/api/aiconnect-mcp into Claude, ChatGPT or any MCP app (Goldnat AI Connect > Connect AI apps (MCP) shows the address and has an on/off switch). The app opens your site, the user signs in and approves, and from then on it works with that user's own permissions - the same tools as the manifest, the same approval for actions that delete things or move money, and the same activity log (channel "mcp"). Standard MCP sign-in discovery (RFC 9728 / RFC 8414, PKCE S256). Tests: tests/mcp-endpoint-regression.php.
* Fix: works on sites with Rank Math (or WP Rocket) MCP sign-in. The AI sign-in now has its own address ({your site}/api/aiconnect-oauth), so another plugin's sign-in server can no longer take over the AI connection.
* Fix: the sign-in token address answers the standard OAuth error codes (invalid_request / unsupported_grant_type) when grant_type is missing or unknown.
* New: WordPress Abilities (WordPress 6.9 and later). Every tool of this plugin and of the installed Goldnat add-ons is also offered as a WordPress Ability in the group "Goldnat AI Connect", so the WordPress MCP Adapter and other AI features of WordPress can use them. Each Ability runs as the signed-in user with the same checks as the AI Connect tools: the user's own permissions, blocked users, rate limits, the activity log (channel "abilities"), and actions that delete things or move money still wait for the user's own approval on this site - an Ability call answers with the approval link and never runs them by itself. Tools hidden because an optional plugin is missing are not offered. Switch: Goldnat AI Connect > Connect AI apps (on by default). Older WordPress versions are not affected. Tests: tests/abilities-regression.php, tests/abilities-mcp-adapter-proof.php, tests/unit/abilities-no-api.php.

= 1.3.0 - 2026-12-09 =
* New: "Approve and remember". When an AI agent asks to run an action that deletes something or moves money, the user can approve it for this time only, for 1 hour, until the end of today, or until they remove it - for this action only, or for all hard-to-undo actions. Money actions can only be remembered one action at a time. A permission never lets an agent do more than the user's own account may do.
* New page "My AI apps' permissions" (Users / Profile > AI actions): every permission with its app, scope, end time and last use, and a Remove button. Every new permission shows a notice in the dashboard and the admin bar (optional e-mail). "Also apply to the other waiting requests" approves the waiting requests the new rule covers.
* New settings page Goldnat AI Connect > AI permissions: emergency stop, new permissions on/off, "all hard-to-undo actions" on/off, "until removed" on/off, actions that always ask, roles that may give permissions (capability `goldtwmcp_standing_grant`, default: administrators), trusted AI apps.
* New: approval inside a trusted AI app (goldnat). The app is recognised only by an Ed25519 signature on each request (`servio-runtime-v1`: pinned public key, refreshed from https://goldnat.ai/api/servio/runtime-keys.json, 300 s clock window, replay protection) - never by a client id. A signed request gets a one-time confirm secret in a response header; approve / decline and "remember" travel in headers the AI model never sees; a grant token works only on signed requests. Other apps keep the link to the confirm page, unchanged.
* Manifest: `confirmation.version` 2 with `inline`, `runtime_signature` and `grants`. New REST routes `/grants` and `/grants/revoke` (signed requests only).
* Changed: permissions given in 1.2.13-1.2.18 keep working for users whose role may give permissions (default: administrators); for other roles every action asks again until the site owner adds the role.
* Database: confirmation schema 1.2.0 (added automatically). Tests: tests/confirmation-v2-regression.php.
* Fix: the AI tokens of a deleted user stop working at once. Deleting a user revokes that user's tokens, and a token of a user that no longer exists is refused (401, invalid_token; a refresh answers invalid_grant). Before, such a token kept working and ran as a guest.
* Fix: listPosts / listPages with a status they do not support (for example trash) answer 400 with the allowed values (publish, future, draft, pending, private, any), like the WordPress REST API. Before, they silently listed published posts. Tests: tests/deleted-user-and-status-regression.php.

= Earlier versions =
* The changelog of version 1.2.18 and earlier is in changelog.txt, included with the plugin.

== Upgrade Notice ==

= 1.8.0 =
Tools used through other plugins (WordPress Abilities) become read-only by default, also on your site - one setting changes it. New optional "Drafts only" mode for AI. Your own AI connections are not changed.

= 1.7.0 =
One-click connect: a "Connect to Claude" button for administrators and for every member on their own profile. Sign-in and permissions are unchanged.

= 1.6.1 =
Updated sites: administrators see a dismissible notice offering to turn on "Read-only for AI". Nothing changes until you choose.

= 1.6.0 =
New: one "Read-only for AI" switch for the whole site (Settings). Off after this update, so nothing changes for you; on for new installations.

= 1.5.0 =
New: Approved apps - connect n8n and other OAuth automation tools to your site's MCP address with a normal sign-in that renews itself. Only administrators add apps; callback URLs must be https (http only for localhost). Nothing changes for existing connections.

= 1.4.0 =
New: an activity log of everything AI agents do on your site, Undo for content changes (30 days, paid edition), a direct MCP address to paste into Claude / ChatGPT, and WordPress Abilities. Fixes the AI sign-in on sites with Rank Math. Nothing to configure.

= 1.3.0 =
New: "approve and remember" for actions that need your approval, a page to see and remove those permissions, and approval inside the goldnat app. By default only administrators may give permissions (Goldnat AI Connect > AI permissions).

= 1.2.18 =
New name: the plugin and its screens are now called Goldnat AI Connect. Nothing else changes - settings, tokens and connected AI agents keep working.

= 1.2.16 =
Claude (claude.ai, Desktop, mobile) and goldnat.ai can complete the OAuth sign-in with their own callback address. No other change.

= 1.2.15 =
Fixes a fatal error on sites where an add-on declares a confirmation tool without arguments. Recommended for everyone on 1.2.14.

= 1.2.14 =
Confirmation requests show the user one clear sentence about what will happen, in their language; after you confirm, a repeated call from the AI agent no longer creates a second request.

== External Services ==

This plugin optionally uses the **MyMemory Translation API** when the "Translation Provider" setting is set to "MyMemory API" in the plugin settings.

= MyMemory API =

* **What it is:** A free machine translation service
* **When it is used:** Only when an AI agent calls the `translation.translate` tool AND the plugin settings have "MyMemory API" selected as the translation provider
* **What data is sent:** The text to be translated and the target/source language codes
* **Default:** Disabled by default. The default provider is "AI Self-Translate" (no external requests)
* **Terms of Service:** https://mymemory.translated.net/terms-and-conditions
* **Privacy Policy:** https://mymemory.translated.net/terms-and-conditions

If "MyMemory API" is not selected, no data is sent to any external service.

== Privacy Policy ==

Goldnat AI Connect does not collect, store, or transmit any personal data to external services. All API requests are handled locally on your WordPress installation.

**Data stored locally:**
* OAuth clients (pre-registered: claude-ai, chatgpt, gemini)
* OAuth authorization codes (temporary, 10 min expiry, one-time use)
* OAuth access tokens (temporary, 1 hour expiry)
* Rate limiting counters
* User blacklist (WordPress user IDs only)

No data leaves your WordPress installation. This applies when using the default settings. If you enable the MyMemory API translation provider, text content will be sent to mymemory.translated.net. See "External Services" section for details.

== Requirements ==

| Component | Required | Notes |
|-----------|----------|-------|
| WordPress | ✅ 6.0+ | Core requirement |
| PHP | ✅ 7.4+ | With json, openssl |
| Composer | ✅ Yes | For dependencies |
| HTTPS | ⚠️ Production | Required for security |
| Redis | ⭕ Optional | For high traffic |

== Credits ==

* Optional [predis/predis](https://github.com/predis/predis) support for rate limiting
* Compliant with the Servio Protocol specification

**Made with ❤️ for the WordPress & AI community**
