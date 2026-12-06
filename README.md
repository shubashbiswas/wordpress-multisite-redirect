# Geo Regional Router for WordPress Multisite (v2.1.2)

[![PHP Version](https://img.shields.io/badge/PHP-8.3%2B-blue.svg)](https://php.net)
[![WordPress Version](https://img.shields.io/badge/WordPress-7.0%2B-blue.svg)](https://wordpress.org)
[![Multisite Supported](https://img.shields.io/badge/WordPress%20Multisite-Subdirectory-brightgreen.svg)](https://wordpress.org/support/article/create-a-network/)
[![WooCommerce HPOS](https://img.shields.io/badge/WooCommerce%20HPOS-Compatible-purple.svg)](https://woocommerce.com)
[![License](https://img.shields.io/badge/License-GPLv2%2B-orange.svg)](https://www.gnu.org/licenses/gpl-2.0.html)

**Geo Regional Router** is a production-hardened WordPress Multisite plugin for global WooCommerce e-commerce networks. It routes first-time visitors arriving at the global root homepage (`/`) to their regional storefront (`/bd/`, `/uk/`, `/us/`, `/eu/`, or custom markets) while honoring explicit visitor preferences (`preferred_market`), preserving independent regional WooCommerce checkouts, protecting SEO indexing, and preventing cache contamination.

---

## Architecture & Detection Priority

1. **Scope Enforcement**: Automatic redirects apply **only** to the global root homepage (`/`). Regional homepages (`/bd/`, `/uk/`, `/us/`, `/eu/`), products, categories, cart, checkout, My Account, REST API, AJAX, WP-Cron, admin URLs, and WooCommerce webhooks/API callbacks are **never** automatically redirected.
2. **Routing Priority**:
   1. **Saved Visitor Preference (`preferred_market` cookie)** — overrides GeoIP.
   2. **Primary GeoIP Provider** — default: **Hostinger GeoIP** (`$_SERVER['GEOIP_COUNTRY_CODE']`).
   3. **Fallback GeoIP Providers** — configurable chain (`cloudflare`, `maxmind`, `custom`).
   4. **Global Homepage (`/`)** — unsupported/unknown countries remain on the global storefront.
3. **HTTP Redirect Semantics**: Uses temporary **`302`** redirects (configurable `302`/`307`/`303`) with `Cache-Control: no-store, no-cache, must-revalidate, max-age=0` on dynamic redirect responses. Never auto-saves a permanent preference cookie from GeoIP alone.

---

## 1. Installation Instructions

1. Upload or clone the plugin into `/wp-content/plugins/wordpress-multisite-redirect/`.
2. In WordPress **Network Admin > Plugins**, click **Network Activate** on **Geo Regional Router**.
3. Open **Network Admin > Settings > Geo Regional Router**.
4. Configure the **Global Root Site**, verify each regional subsite **Blog ID** under the **Regional Markets** tab, verify your **Country Detection** provider, and check **Enable automatic country-based routing from the global homepage (/)**.

---

## 2. WordPress Multisite Setup Requirements

- WordPress **7.0+** configured as a **Subdirectory Multisite Network** (`SUBDOMAIN_INSTALL = false`), PHP **8.3+**.
- Recommended site structure (replace `www.example.com` with your configured domain):
  - Global Store: `https://www.example.com/` (main site, e.g., Blog ID `1`)
  - Bangladesh Store: `https://www.example.com/bd/`
  - United Kingdom Store: `https://www.example.com/uk/`
  - United States Store: `https://www.example.com/us/`
  - European Union Store: `https://www.example.com/eu/`
- All blog IDs and URLs are resolved dynamically via WordPress Multisite APIs (`get_site()`, `get_home_url()`). Deleted, archived, or spammed subsites are rejected automatically.
- Ensure canonical host (`www` vs non-`www`) and `https://` are consistent across **Network Admin > Sites** and WordPress site URLs.

---

## 3. Hostinger GeoIP Configuration (External vs Plugin)

> **Plugin vs External Responsibility**:
> - **Implemented by this plugin**: Reading `$_SERVER['GEOIP_COUNTRY_CODE']` (and `REDIRECT_GEOIP_COUNTRY_CODE` / `getenv('GEOIP_COUNTRY_CODE')`), validating ISO-3166-1 alpha-2 codes, ignoring invalid/empty values safely, and reporting live availability in **Diagnostics & Test Mode**.
> - **Performed externally in Hostinger**: Enabling Apache/LiteSpeed GeoIP in `.htaccess` (or verifying Hostinger server GeoIP support on your Business Web Hosting plan). **This plugin never modifies `.htaccess` automatically.**

### Enabling Hostinger GeoIP in `.htaccess`

Verify with Hostinger hPanel / support that `mod_geoip` / LiteSpeed GeoIP is active, then add **`GeoIPEnable On`** *above* the WordPress Multisite rewrite block in your root `.htaccess` if not already enabled:

```apache
# Enable GeoIP lookup (external Hostinger/Apache/LiteSpeed directive)
<IfModule mod_geoip.c>
    GeoIPEnable On
</IfModule>
```

### Production Verification Procedure on Hostinger

1. Deploy the plugin and ensure **Primary Provider** is set to **Hostinger GeoIP (`GEOIP_COUNTRY_CODE`)** under **Network Admin > Settings > Geo Regional Router > Country Detection**.
2. Open **Network Admin > Settings > Geo Regional Router > Diagnostics & Test Mode**.
3. Under **Provider Availability**, confirm **Hostinger GeoIP** displays `AVAILABLE` and **Detected Country Code** matches your test location.
4. If it displays `UNAVAILABLE`, Hostinger's server-level `GEOIP_COUNTRY_CODE` variable is not populated for that request—configure **MaxMind** or **Cloudflare** in the fallback chain.

---

## 4. Cloudflare Configuration

> **Security Warning**: HTTP headers like `CF-IPCountry` can be spoofed if an origin server accepts direct requests bypassing Cloudflare. By default, this plugin **fails closed** and ignores `HTTP_CF_IPCOUNTRY` unless `REMOTE_ADDR` is verified.

To enable Cloudflare country detection safely:
1. Enable **Cloudflare GeoIP** under **Country Detection**.
2. Either check **Verify REMOTE_ADDR against published Cloudflare edge IPv4/IPv6 CIDR ranges**, or enter your proxy/origin edge CIDR blocks in **Trusted Proxy IPs / CIDRs**.
3. Set `cloudflare` as your Primary Provider or in **Fallback Provider Order**.

---

## 5. Market Configuration

Manage all markets centrally under **Network Admin > Settings > Geo Regional Router > Regional Markets**:

| Market | Code | Country Codes | Path | Default Hreflang |
|---|---|---|---|---|
| Bangladesh | `bd` | `BD` | `/bd/` | `bn-BD` |
| United Kingdom | `uk` | `GB` | `/uk/` | `en-GB` |
| United States | `us` | `US` | `/us/` | `en-US` |
| European Union | `eu` | Configurable EU-27 ISO codes | `/eu/` | `en-150` |

- **Configurable EU List**: Defaults to the 27 EU member states (`AT, BE, BG, HR, CY, CZ, DK, EE, FI, FR, DE, GR, HU, IE, IT, LV, LT, LU, MT, NL, PL, PT, RO, SK, SI, ES, SE`). Non-EU European countries (`GB`, `CH`, `NO`, `IS`, `LI`, `UA`, etc.) are intentionally excluded unless explicitly added by an administrator.
- **Validation**: Every configured Blog ID is verified against active Multisite sites, and duplicate country assignments across active markets are blocked unless **Allow duplicate country code assignments** is explicitly enabled.

---

## 6. Cookie & Preference Behavior (`preferred_market`)

- **Cookie Name**: `preferred_market`
- **Values**: `global` or any active market code (`bd`, `uk`, `us`, `eu`, etc.).
- **Security Attributes**: `Path=/`, `HttpOnly=true`, `SameSite=Lax`, `Secure=true` on HTTPS, no `Domain` attribute (works cleanly across all subdirectories on the network).
- **Lifetime**: Configurable in days (default: `365` days / 1 year; `0` = session cookie).
- **Rules**:
  - Set **only** when a visitor explicitly clicks a region in the Market Switcher (using WordPress nonce validation and open-redirect checks).
  - Never set automatically during GeoIP redirection.
  - Invalid, disabled, or unassigned market cookies are ignored safely without error.
  - Visitors can reset/clear `preferred_market` via the switcher modal ("Reset saved preference and detect my region automatically") to return to GeoIP detection.

### Switcher Shortcode & Integrations

- Shortcode: `[geo_regional_switcher style="footer"]` (supports `footer`, `cart`, `header`, `buttons`, `inline`, `dropdown`)
- Gutenberg Block: `Regional Store Switcher` (`grr/region-switcher`)
- Classic Widget: `Regional Store Switcher`
- Navigation Menu: Custom Link with URL `#region-modal`
- PHP Template Tag: `<?php grr_region_switcher( 'cart' ); ?>`

---

## 7. `.htaccess` Integration (Optional Server-Level Routing)

The plugin performs safe WordPress-level routing out of the box and **never modifies `.htaccess`**.

If you want server-level redirects on Hostinger LiteSpeed/Apache **before PHP boots** (so `/` redirects happen at the web server layer while respecting `preferred_market` and preserving WordPress Multisite rewrite rules), place the following **above** `# BEGIN WordPress` and adjust the domain/paths as needed:

```apache
# BEGIN Geo Regional Router Server-Level Root Routing (Optional External Config)
<IfModule mod_rewrite.c>
    RewriteEngine On

    # 1. Only evaluate the exact global root homepage (/) on GET/HEAD
    RewriteCond %{REQUEST_METHOD} ^(GET|HEAD)$
    RewriteCond %{REQUEST_URI} ^/$
    RewriteCond %{QUERY_STRING} !(^|&)skipredirect(=|&|$)
    RewriteCond %{QUERY_STRING} !(^|&)grr_action=
    RewriteCond %{QUERY_STRING} !(^|&)wc-ajax=
    RewriteCond %{QUERY_STRING} !(^|&)wc-api=

    # 2. Respect explicit saved preference cookie (preferred_market) first
    RewriteCond %{HTTP_COOKIE} preferred_market=bd(;|$) [NC]
    RewriteRule ^$ /bd/ [R=302,L,NE,E=GRR_NOCACHE:1]

    RewriteCond %{REQUEST_METHOD} ^(GET|HEAD)$
    RewriteCond %{REQUEST_URI} ^/$
    RewriteCond %{QUERY_STRING} !(^|&)skipredirect(=|&|$)
    RewriteCond %{QUERY_STRING} !(^|&)grr_action=
    RewriteCond %{HTTP_COOKIE} preferred_market=uk(;|$) [NC]
    RewriteRule ^$ /uk/ [R=302,L,NE,E=GRR_NOCACHE:1]

    RewriteCond %{REQUEST_METHOD} ^(GET|HEAD)$
    RewriteCond %{REQUEST_URI} ^/$
    RewriteCond %{QUERY_STRING} !(^|&)skipredirect(=|&|$)
    RewriteCond %{QUERY_STRING} !(^|&)grr_action=
    RewriteCond %{HTTP_COOKIE} preferred_market=us(;|$) [NC]
    RewriteRule ^$ /us/ [R=302,L,NE,E=GRR_NOCACHE:1]

    RewriteCond %{REQUEST_METHOD} ^(GET|HEAD)$
    RewriteCond %{REQUEST_URI} ^/$
    RewriteCond %{QUERY_STRING} !(^|&)skipredirect(=|&|$)
    RewriteCond %{QUERY_STRING} !(^|&)grr_action=
    RewriteCond %{HTTP_COOKIE} preferred_market=eu(;|$) [NC]
    RewriteRule ^$ /eu/ [R=302,L,NE,E=GRR_NOCACHE:1]

    # 3. If preferred_market is NOT set, route using Hostinger GEOIP_COUNTRY_CODE
    RewriteCond %{REQUEST_METHOD} ^(GET|HEAD)$
    RewriteCond %{REQUEST_URI} ^/$
    RewriteCond %{QUERY_STRING} !(^|&)skipredirect(=|&|$)
    RewriteCond %{QUERY_STRING} !(^|&)grr_action=
    RewriteCond %{HTTP_COOKIE} !preferred_market= [NC]
    RewriteCond %{ENV:GEOIP_COUNTRY_CODE} ^BD$
    RewriteRule ^$ /bd/ [R=302,L,NE,E=GRR_NOCACHE:1]

    RewriteCond %{REQUEST_METHOD} ^(GET|HEAD)$
    RewriteCond %{REQUEST_URI} ^/$
    RewriteCond %{QUERY_STRING} !(^|&)skipredirect(=|&|$)
    RewriteCond %{QUERY_STRING} !(^|&)grr_action=
    RewriteCond %{HTTP_COOKIE} !preferred_market= [NC]
    RewriteCond %{ENV:GEOIP_COUNTRY_CODE} ^GB$
    RewriteRule ^$ /uk/ [R=302,L,NE,E=GRR_NOCACHE:1]

    RewriteCond %{REQUEST_METHOD} ^(GET|HEAD)$
    RewriteCond %{REQUEST_URI} ^/$
    RewriteCond %{QUERY_STRING} !(^|&)skipredirect(=|&|$)
    RewriteCond %{QUERY_STRING} !(^|&)grr_action=
    RewriteCond %{HTTP_COOKIE} !preferred_market= [NC]
    RewriteCond %{ENV:GEOIP_COUNTRY_CODE} ^US$
    RewriteRule ^$ /us/ [R=302,L,NE,E=GRR_NOCACHE:1]

    RewriteCond %{REQUEST_METHOD} ^(GET|HEAD)$
    RewriteCond %{REQUEST_URI} ^/$
    RewriteCond %{QUERY_STRING} !(^|&)skipredirect(=|&|$)
    RewriteCond %{QUERY_STRING} !(^|&)grr_action=
    RewriteCond %{HTTP_COOKIE} !preferred_market= [NC]
    RewriteCond %{ENV:GEOIP_COUNTRY_CODE} ^(AT|BE|BG|HR|CY|CZ|DK|EE|FI|FR|DE|GR|HU|IE|IT|LV|LT|LU|MT|NL|PL|PT|RO|SK|SI|ES|SE)$
    RewriteRule ^$ /eu/ [R=302,L,NE,E=GRR_NOCACHE:1]
</IfModule>

# Prevent caching of dynamic redirect responses triggered above
<IfModule mod_headers.c>
    Header always set Cache-Control "no-store, no-cache, must-revalidate, max-age=0" env=GRR_NOCACHE
    Header always set Pragma "no-cache" env=GRR_NOCACHE
    Header always set X-LiteSpeed-Cache-Control "no-cache" env=GRR_NOCACHE
</IfModule>
# END Geo Regional Router Server-Level Root Routing
```

> **Note**: Keep LiteSpeed/Apache `.htaccess` rules synchronized with your **Regional Markets** configuration, and always test `preferred_market=global` (or non-EU countries) to confirm `/` stays accessible. Do **not** overwrite the `# BEGIN WordPress` Multisite rules below it.

---

## 8. WooCommerce Compatibility Notes

- **Independent Regional Stores**: Each subsite maintains its own WooCommerce products, currency, pricing, tax rules, shipping zones, payment gateways, carts, sessions, and orders.
- **Protected Workflows**: Automatic routing never executes on Cart, Checkout, Order Pay, Order Received, My Account, `wc-ajax`, `/wc-api/` payment webhooks, or `/wp-json/wc/` REST API endpoints.
- **HPOS Compatible**: Declares `custom_order_tables` compatibility via `FeaturesUtil::declare_compatibility()`.

---

## 9. Caching Configuration Instructions

### What the Plugin Handles Automatically
- Sends `Cache-Control: no-store, no-cache, must-revalidate, max-age=0`, `Pragma: no-cache`, `Expires: 0`, and `X-LiteSpeed-Cache-Control: no-cache` on dynamic redirect responses, REST `/grr/v1/detect`, and the global root homepage (`/`) when Immediate mode is active.
- Does **not** emit `Vary: Cookie` or `Vary: CF-IPCountry` across regional storefronts (`/bd/`, `/uk/`, `/us/`, `/eu/`), keeping regional product and category pages fully cacheable.

### External Cache Rules Required (Hostinger / LiteSpeed Cache / Cloudflare)
1. **LiteSpeed Cache Plugin**:
   - Exclude the exact root homepage `^/$` under **LiteSpeed Cache > Cache > Excludes > Do Not Cache URIs** when relying on PHP-level Immediate `302` redirects (or configure server-level `.htaccess` rules above so LiteSpeed serves `/` rules at the web server layer without PHP cache contamination).
   - Keep **Guest Mode** OFF if using Geo-Prompt mode, and exclude `grr-prompt` from JS Delay/Defer if prompt mode is enabled.
2. **Cloudflare / CDN Page Caching**:
   - Configure a Cache Rule bypassing cache on exact URI path `/` (or only when `Cache Everything` is enabled), and never cache `/cart/`, `/checkout/`, `/my-account/`, `/wc-api/*`, or `/wp-json/*`.

---

## 10. SEO Configuration Instructions

- **Hreflang**: Emits `<link rel="alternate" hreflang="..." href="..." />` for `x-default` and all active, valid markets. Inactive markets and query parameters (`?utm_*`) are omitted, and duplicate `hreflang` codes are prevented.
- **Compatibility with SEO Plugins**: Filterable via `grr_enable_hreflang`, `grr_hreflang_links`, and `grr_suppress_hreflang`.
- **Crawler Safety**: Regional URLs (`/bd/`, `/uk/`, `/us/`, `/eu/`) are never redirected away from crawlers. On `/`, known search engine crawlers are excluded from automatic redirects and optionally verified using Forward-Confirmed Reverse DNS (`verify_crawler_dns`) so spoofed User-Agent headers are not blindly trusted.

---

## 11. Troubleshooting Guide

- **Root `/` does not redirect**:
  1. Verify **Enable automatic routing** is checked and **Global Root Site** points to Blog ID `1` (`/`).
  2. Check **Diagnostics & Test Mode**: ensure the target market is **Active**, has a valid **Blog ID**, and a GeoIP provider is **Available**.
  3. Remember: logged-in Administrators are skipped by default (`Skip automatic redirects for logged-in Administrators`); test in an incognito window or use the **Non-Destructive Simulator**.
- **Cloudflare `CF-IPCountry` ignored**:
  - Enable **Verify REMOTE_ADDR against published Cloudflare edge IPv4/IPv6 CIDR ranges** or add your proxy CIDRs to **Trusted Proxy IPs**.
- **Stale redirect on `/`**:
  - Purge LiteSpeed Cache / CDN cache for `/`, and verify `^/$` is excluded from full-page cache (or handled via `.htaccess`).

---

## 12. Security Considerations

- **No Header Spoofing**: Forwarded client IP headers and `CF-IPCountry` / custom proxy headers are ignored unless `REMOTE_ADDR` matches verified trusted proxy/Cloudflare CIDRs.
- **Secure Cookie Handling**: `preferred_market` is `HttpOnly`, `SameSite=Lax`, `Secure` on HTTPS, and validated strictly against active markets.
- **CSRF & RBAC**: All network settings and diagnostics require `manage_network_options` and WordPress nonces; all frontend market switching uses WordPress nonces (`grr_switch_market`).
- **Open Redirect & XSS Protection**: Switcher destinations are constrained to the target market's host and subdirectory path; JS prompt rendering escapes all output and validates same-host URLs.
- **Privacy**: Debug logs redact IPv4 and IPv6 addresses (`[REDACTED_IP]`), sit in a `.htaccess`-protected `grr-logs/` directory, and automatically prune entries beyond retention days.

---

## 13. Migration Instructions from v1.x

1. Back up your Multisite database before upgrading.
2. Replace the plugin files with v2.1.2.
3. Upon activation or first load, `Market_Registry` automatically migrates v1.x `grr_options`:
   - `site_global` is preserved.
   - `site_bd` maps to the `bd` market.
   - If `site_in` was configured (`> 0`), an `in` (India) market entry is preserved automatically.
   - Default markets for `uk` (`GB`, `/uk/`), `us` (`US`, `/us/`), and `eu` (EU-27, `/eu/`) are added.
4. Visit **Network Admin > Settings > Geo Regional Router > Regional Markets**, assign the Blog IDs for UK, US, and EU, and click **Save Network Settings**.
5. Clear LiteSpeed / CDN page cache for `/` after verifying in **Diagnostics & Test Mode**.

---

## Running the Automated Test Suite

```bash
composer install
vendor/bin/phpunit
```
