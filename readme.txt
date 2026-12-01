=== Goldnat AI Connect ===
Contributors: chagold
Tags: ai, servio, rest-api, oauth, ai-agent
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.2.18
License: GPLv3 or later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Bridge for 8 AI agents (Claude, ChatGPT, Grok, more) — powered by the Servio Protocol (aka WebMCP) with OAuth 2.0

== Description ==

**Goldnat AI Connect** (formerly GoldT WebMCP Bridge; the plugin slug `goldt-webmcp-bridge` is unchanged) enables AI agents to interact with your site through secure OAuth 2.0 authentication using the Servio Protocol.

Perfect for AI-powered customer support, automated content analysis, intelligent search, and custom AI integrations.

= ✨ Features =

* **Servio Protocol Support** - Industry-standard AI integration
* **Secure OAuth 2.0** - Same security standard as Google, Facebook, GitHub - your passwords stay safe
* **8 Pre-registered AI Clients** - Claude, ChatGPT, Gemini, Grok, Perplexity, Copilot, Meta AI, DeepSeek
* **7 Tools** - WordPress content tools plus optional translation via MyMemory API
* **Translation Provider** - Choose AI self-translate, MyMemory API, or disabled
* **Dynamic Manifest** - Instructions adapt to your settings so AI agents don't invent capabilities
* **Rate Limiting** - Prevent abuse (50 req/min default)
* **Security Controls** - Token management, block specific users
* **Zero Configuration** - Works out of the box
* **Extensible** - Add custom tools via developer hooks

= 🎯 Quick Start for AI Users =

**Using ChatGPT or Claude?**

Tell your AI agent:
> "I want to connect you to my WordPress site at https://mysite.com using the Goldnat AI Connect for WordPress plugin. The manifest is at /api/aiconnect-manifest. Use OAuth 2.0 with client_id: claude-ai"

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

1. **wordpress.searchPosts** - Search posts with filters
2. **wordpress.getPost** - Get single post by ID or slug
3. **wordpress.searchPages** - Search pages
4. **wordpress.getPage** - Get single page by ID or slug
5. **wordpress.getCurrentUser** - Get authenticated user info
6. **translation.translate** - Translate text via MyMemory API (when Translation Provider = mymemory)
7. **translation.getSupportedLanguages** - List supported language codes (when Translation Provider = mymemory)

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

Configure the plugin at **AI Connect → Settings**:

**Translation Provider:**

* **AI Self-Translate** (default) - The AI agent handles translation on its own; no translation tools appear in the manifest
* **MyMemory API** - Plugin calls MyMemory and returns translated text; `translation.translate` and `translation.getSupportedLanguages` tools are added to the manifest
* **Disabled** - Translation tools are hidden from the manifest entirely

**Rate Limiting:**

* Default: 50 requests per minute, 1,000 per hour (per user)
* Adjust both values in **AI Connect → Settings**

= 🔐 Admin Controls =

**For Site Administrators:**

Manage security from the WordPress admin panel:

* **Revoke OAuth Tokens** - Go to **AI Connect → OAuth Tokens** to view and revoke active tokens
* **Block Users** - Go to **AI Connect → Settings** → scroll to "Manage User Access" section
* **Rate Limits** - Configure request limits in **AI Connect → Settings** (default: 50/min, 1000/hour)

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
2. Search for "Goldnat AI Connect for WordPress"
3. Click **Install Now** and then **Activate**

= Manual Installation =

1. Download the plugin zip file
2. Go to **Plugins → Add New → Upload Plugin**
3. Upload the zip file and click **Install Now**
4. Activate the plugin

**Note:** All required dependencies are included. No manual setup required!

= Setup =

**No setup required!** The plugin works immediately after activation.

**Optional:** Configure rate limits in **AI Connect → Settings**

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
* Go to **AI Connect → Settings** in WordPress admin
* Check the "Environment Status" table
* Look for red ✗ marks showing the exact issue

= Database Tables Missing Error =

**Symptoms:**
* Red error notice: "OAuth database tables were not created"
* OAuth authorization fails

**Solution:**
1. Deactivate the plugin
2. Reactivate the plugin
3. Check **AI Connect → Settings** to verify "OAuth Tables: ✓ Created"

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
   * Go to **AI Connect → Settings**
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
   * Deactivate and reactivate "Goldnat AI Connect for WordPress"

3. **Check WordPress REST API:**
   * Visit: `http://yoursite.com/wp-json/`
   * If this also returns 404, your REST API is disabled or blocked
   * Check for conflicting security plugins
   * Review .htaccess rules

= Still Having Issues? =

**Before asking for help, gather this information:**

1. Go to **AI Connect → Settings**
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

Yes! Goldnat AI Connect for WordPress works with any AI platform that supports REST APIs. This includes ChatGPT (OpenAI), Claude (Anthropic), Make.com, Zapier, and custom applications.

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

Yes! Goldnat AI Connect for WordPress is extensible. Use WordPress hooks to add custom tools:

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
* Go to **AI Connect → OAuth Tokens**
* Find the token and click "Revoke"

**Block specific user:**
* Go to **AI Connect → Settings**
* Enter user ID in "Block User" section
* User cannot authenticate or use existing tokens

= How do I troubleshoot authentication errors? =

**Common issues:**

* **"invalid_client"** - Check client_id (use: claude-ai, chatgpt, or gemini)
* **"invalid_grant"** - Authorization code expired or already used (codes are one-time, 10 min expiry)
* **"access_denied"** - User is blocked (check AI Connect → Settings → Manage User Access)
* **"Token expired"** - Access token expired after 1 hour, use refresh token to get new access token
* **"Rate limit exceeded"** - Wait for retry period or increase limits in Settings

Enable WordPress debug mode and check `wp-content/debug.log` for details.

= Where can I get support? =

* **Community**: WordPress.org support forums

== Screenshots ==

1. Dashboard - System status and quick access to settings
2. Settings - Security controls, rate limits, user management
3. Connect page - One-click prompt generator for Claude, ChatGPT, Gemini, and other AI agents
4. AI agent in action - Live AI working on your WordPress site through the secure bridge

== Changelog ==

= 1.2.18 - 2026-12-01 =
* Name: the plugin is now shown as **Goldnat AI Connect** (was: GoldT WebMCP Bridge), the same name as the rest of the Goldnat AI Connect family. Only the display name changes: the plugin folder and wordpress.org address (`goldt-webmcp-bridge`), the text domain, settings, database tables, REST and OAuth addresses, tokens and tools are all unchanged. No code change.

= 1.2.17 - 2026-11-29 =
* Fix: when two add-ons register a tool with the same name, the tool list (manifest) now shows the definition that really runs - the first one registered, as the tool endpoint always did. Before, the later definition was shown while the first one ran (wordpress.listComments).
* Security (SEC-25): the read tools now hide what WordPress itself hides. getMedia, listMedia and searchMedia no longer show an image or file attached to a draft or private post the user may not read (same rule as the WordPress REST API). getMenus shows menus that are not placed in the theme only to users who may edit menus, and drops menu items that point to content the user may not read. getSiteInfo shows the PHP version only to users who may see Site Health.
* Tests: tests/sec25-view-checks.php.

= 1.2.16 - 2026-11-20 =
* OAuth: the built-in client `claude-ai` now also accepts Claude's official callback URL `https://claude.ai/api/mcp/auth_callback` (claude.ai, Claude Desktop and mobile), and `goldnat-master` accepts `https://goldnat.ai/oauth/callback`. Until now every built-in client accepted only the copy-the-code flow (`urn:ietf:wg:oauth:2.0:oob`), so a client that sends the user back to its own site was refused.
* Fix: after the user clicked Approve (or Deny), a client on another site never got its answer - WordPress' safe redirect allows only this site's own address, so the browser landed in wp-admin and the one-time code was lost. The browser now goes to the client's registered address (and only to it, after the exact check).
* Nothing is removed: the copy-the-code flow keeps working, URLs an administrator added stay, the other built-in clients are unchanged, and the address must still match exactly - any other URL is refused as before.
* Database: OAuth schema 2.0.10 (added automatically on update).

= 1.2.15 - 2026-11-20 =
* Fix: a fatal error ("Cannot use object of type stdClass as array") when an add-on registers a tool that needs the user's confirmation and declares its arguments as an object (for example `'properties' => (object) array()` for a tool without arguments, so the manifest shows `{}`). 1.2.14 assumed an array; on such a site every request that built the tool list stopped with the error. Both shapes now work, and the add-on's own tool definition is no longer changed while the `confirm` argument is removed.
* Tests: tests/unit/ConfirmationSchemaTest.php (PHPUnit, both shapes of `properties`).

= Earlier versions =
* The changelog of version 1.2.14 and earlier is in changelog.txt, included with the plugin.

== Upgrade Notice ==

= 1.2.18 =
Display name only: the plugin is now called Goldnat AI Connect. Nothing else changes - settings, tokens and connected AI agents keep working.

= 1.2.16 =
Claude (claude.ai, Desktop, mobile) and goldnat.ai can complete the OAuth sign-in with their own callback address. No other change.

= 1.2.15 =
Fixes a fatal error on sites where an add-on declares a confirmation tool without arguments. Recommended for everyone on 1.2.14.

= 1.2.14 =
Confirmation requests show the user one clear sentence about what will happen, in their language; after you confirm, a repeated call from the AI agent no longer creates a second request.

= 1.2.13 =
Security update, recommended for all sites: AI Connect tokens work only on AI Connect's own endpoints; risky actions wait for your confirmation; getUsers shows only public authors; a repeated token refresh no longer disconnects the AI client.

= 1.2.12 =
Security: only users who can edit something on the site get the write scope (subscribers and customers get read-only tokens), and tools that do not declare a scope are no longer treated as read tools.

= 1.2.11 =
Security: password-protected posts no longer expose their content, and draft / private posts are no longer listed, to users who cannot read them. Adds an in-process tool gateway for other Goldnat plugins (for example the AI Assistant) and exact comment totals for paging.

= 1.2.10 =
Security: comment tools no longer show unapproved comments to users who cannot moderate comments, and negative IDs are refused instead of being turned into positive ones.

= 1.2.9 =
All AI clients can now be granted every scope the user is entitled to (never more than the user's own WordPress permissions). Existing tokens keep their scopes: re-authorize to get new scopes.

= 1.2.8 =
Adds the `admin` OAuth scope so administrator-only tools (Pro user/settings tools, WooCommerce store settings) can be used. Only administrators receive it, and existing tokens keep their scopes: re-authorize to get `admin`. Also adds the `brief` metrics section to the manifest.

= 1.2.7 =
Security: adds RFC 7009 token revocation (`auth.revocation_url` in the manifest). Revoking either token of a pair now revokes both. Upgrade recommended.

= 1.2.4 =
Reverts the plugin display name back to the original "GoldT WebMCP Bridge" (the 1.2.0 rename triggered a wp.org trademark warning). Removes the custom plugin updater (wp.org disallows self-updaters) and cleans up minor code warnings.

= 1.2.3 =
Renames the built-in master OAuth client's identifier from `webmcp-master` to `goldnat-master`. Existing tokens are migrated automatically and keep working. Only agents that hard-coded the legacy identifier in new authorize requests need to reconnect using `goldnat-master`.

= 1.2.2 =
Renames the built-in "WebMCP Master" OAuth client to "Goldnat Master" on the consent screen. Existing tokens keep working — only the display name changes. Automatic DB migration, zero-config.

= 1.2.1 =
Auto-flushes rewrite rules on plugin upgrade so /api/aiconnect-* routes stop returning the homepage after a bridge update. Also rebrands three lingering WebMCP strings to Servio Protocol and fixes a broken Documentation link.

= 1.2.0 =
Cosmetic rebrand only: renamed to "Goldnat AI Connect for WordPress" (was: "GoldT WebMCP Bridge") and protocol renamed to "Servio" (was: "WebMCP"). No code changes, no reconfiguration required — existing tokens, custom tools and AI integrations keep working.

= 0.3.2 =
Security fix: "Revoke All Tokens" button now works correctly. WordPress.org compliance improvements. Upgrade recommended.

= 0.3.0 =
New Translation Provider setting lets you choose between AI self-translate, MyMemory API, or disabled. OAuth client_id is now optional and supports fuzzy matching.

= 0.2.1 =
Critical security update: OAuth scope validation now enforced. Users must explicitly approve each permission level. WordPress.org compliance improvements.

= 0.2.0 =
Security update: OAuth 2.0 authentication now enabled. See documentation for setup guide.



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

Goldnat AI Connect for WordPress does not collect, store, or transmit any personal data to external services. All API requests are handled locally on your WordPress installation.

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
