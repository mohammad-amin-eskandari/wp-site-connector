# Site Connector — اتصال آنالیتیکس و MCP

افزونه‌ای عمومی برای اتصال وردپرس به Google Analytics 4، Google Search Console، گزارش رویدادهای سایت و ابزارهای هوش مصنوعی از طریق endpoint احراز هویت‌شده MCP. ووکامرس اختیاری است؛ هسته افزونه بدون آن هم کار می‌کند و ابزارهای فروش فقط هنگام فعال‌بودن WooCommerce در دسترس قرار می‌گیرند.

**مستندات:** [راهنمای اتصال MCP](docs/MCP_SETUP_FA.md) · [مستندات انگلیسی](README_EN.md) · [معماری](docs/ARCHITECTURE.md) · [تاریخچه تغییرات](CHANGELOG_FA.md)

> این پروژه به‌صورت یک افزونه مستقل و متن‌باز برای وردپرس ارائه می‌شود و هنوز به‌عنوان افزونه رسمی در مخزن WordPress.org بررسی یا تأیید نشده است. پیش از استفاده در سایت عملیاتی، نکات امنیتی و محدودیت‌ها را مطالعه کنید.

**English:** [Read the English documentation](README_EN.md)

## امکانات

- اتصال OAuth 2.0 فقط‌خواندنی به Google Analytics Data API و Google Search Console API.
- گزارش‌گیری GA4 و Search Console.
- endpoint احراز هویت‌شده JSON-RPC 2.0 از طریق HTTP POST برای کلاینت‌های MCP.
- ساخت توکن Bearer مستقل؛ فقط هش SHA-256 آن در تنظیمات وردپرس ذخیره می‌شود.
- محدودیت نرخ درخواست و امکان تعریف Origin مجاز برای کلاینت‌های مرورگری.
- جست‌وجو، فهرست‌کردن و خواندن محتوای وردپرس.
- ابزارهای ساخت و ویرایش پیش‌نویس، با فعال‌سازی اختیاری و پیش‌فرض خاموش.
- ثبت رویدادهای تماس، استعلام، واتساپ، JoinChat و تلاش برای ارسال فرم.
- خروجی ZIP شامل CSV و JSON و اطلاعات کیفیت داده.
- گزارش محصولات و سفارش‌های WooCommerce، فقط در صورت نصب و فعال‌بودن ووکامرس.

## پیش‌نیازها

- WordPress نسخه 6.2 یا جدیدتر
- PHP نسخه 7.4 یا جدیدتر
- HTTPS برای اتصال امن
- PHP OpenSSL برای رمزنگاری اطلاعات OAuth
- ZipArchive یا PclZip/zlib برای ساخت ZIP
- WooCommerce فقط برای امکانات فروش لازم است.

## نصب

1. از فایل‌ها و دیتابیس سایت نسخه پشتیبان بگیرید.
2. فایل ZIP نسخه انتشار را از بخش Releases دریافت کنید.
3. در پیشخوان وردپرس به «افزونه‌ها ← افزودن افزونه ← بارگذاری افزونه» بروید.
4. فایل ZIP را بارگذاری و افزونه را فعال کنید.
5. به «تنظیمات ← Site Connector» بروید.

برای ارتقای نصب قدیمی، دو نسخه افزونه را هم‌زمان فعال نکنید. شناسه‌ها و جدول‌های داخلی قدیمی `epc_*` در نسخه فعلی برای سازگاری با داده‌ها و اتصال‌های قبلی حفظ شده‌اند.

## اتصال Google

1. در Google Cloud یک پروژه بسازید یا انتخاب کنید.
2. Google Analytics Data API و Google Search Console API را فعال کنید.
3. یک OAuth Client از نوع Web application بسازید.
4. Authorized redirect URI نمایش‌داده‌شده در صفحه تنظیمات افزونه را در Google Cloud ثبت کنید.
5. Client ID و Client Secret را وارد کنید.
6. شناسه عددی GA4 Property و URL دقیق Property سرچ کنسول را وارد کنید.
7. تنظیمات را ذخیره کنید، مجوز گوگل را تأیید و اتصال را آزمایش کنید.

## اتصال MCP

1. در تنظیمات افزونه درگاه MCP را فعال کنید.
2. توکن MCP بسازید و همان لحظه آن را کپی کنید؛ توکن فقط یک‌بار نمایش داده می‌شود.
3. آدرس endpoint و هدر زیر را در کلاینت MCP قرار دهید:

```http
Authorization: Bearer YOUR_MCP_TOKEN
```

آدرس پیش‌فرض:

```text
https://YOUR-SITE.example/wp-json/site-connector/v1/mcp
```

توکن را داخل URL، query string، prompt عمومی، اسکرین‌شات یا فایل مخزن قرار ندهید. اگر احتمال افشا وجود داشت، فوراً آن را تعویض کنید. راهنمای کامل و نمونه درخواست‌ها در [docs/MCP_SETUP_FA.md](docs/MCP_SETUP_FA.md) آمده است.

## امنیت و حریم خصوصی

- درگاه MCP تا زمان فعال‌سازی توسط مدیر سایت غیرفعال است.
- درخواست‌های JSON-RPC از طریق Bearer Token احراز هویت می‌شوند.
- اطلاعات OAuth با AES-256-GCM و Saltهای وردپرس رمزنگاری می‌شوند.
- دسترسی خواندن محتوای خصوصی و ابزارهای نوشتن به‌صورت جداگانه و با پیش‌فرض خاموش هستند.
- ابزارهای MCP اطلاعات تماس و نشانی مشتری، IP، هش رمز کاربران، گزینه‌های خام وردپرس یا اجرای SQL/PHP دلخواه را ارائه نمی‌کنند.
- جدول رویدادهای محلی شامل نوع و زمان رویداد، مسیر صفحه، شناسه محصول، شناسه نشست، مقادیر UTM و میزبان ارجاع‌دهنده است. متن خام فرم و IP بازدیدکننده در این جدول ذخیره نمی‌شود.
- مدیر سایت باید جمع‌آوری رویدادها و تحلیل داده را در سیاست حریم خصوصی خود اعلام کند و در صورت لزوم کنترل رضایت کاربر را اعمال کند.

این پروژه هنوز ممیزی امنیتی مستقل نشده است. امنیت سایت، هاست، افزونه‌های دیگر و کلاینت MCP باید جداگانه بررسی شوند. برای گزارش آسیب‌پذیری، از روش خصوصی توضیح‌داده‌شده در [SECURITY.md](SECURITY.md) استفاده کنید.

## سازگاری

- افزونه بدون WooCommerce نیز اجرا می‌شود.
- مسیر MCP جدید: `site-connector/v1/mcp`
- مسیر قدیمی `epc/v1/mcp` برای اتصال‌های قبلی نگه داشته شده است.
- پیشوندهای داخلی `EPC_*` و `epc_*` برای جلوگیری از شکستن نصب‌های قبلی حفظ شده‌اند و نام برند عمومی افزونه نیستند.
- namespace قدیمی رهگیری رویدادها نیز حفظ شده است.

## بررسی کیفیت

در GitHub Actions بررسی نحوی PHP اجرا می‌شود؛ این بررسی جایگزین تست یکپارچه روی وردپرس واقعی نیست. پیش از استفاده عملیاتی، افزونه را در محیط staging با نسخه PHP، وب‌سرور، افزونه‌های امنیتی و کلاینت MCP واقعی آزمایش کنید.

## مجوز

GPL-2.0-or-later. متن مجوز در فایل [LICENSE](LICENSE) قرار دارد.


---

# English Documentation

# Site Connector — Analytics & MCP

A WordPress plugin that connects a site to Google Analytics 4 (GA4), Google Search Console, first-party site-event reporting, and AI clients through an authenticated Model Context Protocol (MCP) endpoint. WooCommerce reporting is optional: the core plugin works without WooCommerce, while product and order tools are enabled only when WooCommerce is active.

**Documentation:** [فارسی](README.md) · [MCP setup (English)](docs/MCP_SETUP_EN.md) · [MCP setup (فارسی)](docs/MCP_SETUP_FA.md) · [Architecture](docs/ARCHITECTURE.md) · [Changelog](CHANGELOG.md)

> This project is distributed as an independent GitHub plugin. It has not yet been submitted to or approved by the official WordPress Plugin Directory. Review the security and operational notes before enabling it on a production site.

## Features

### Google integrations

- OAuth 2.0 connection to Google Analytics Data API and Google Search Console API.
- Read-only reporting for GA4 and Search Console.
- Per-site configuration: the Search Console property defaults to the current WordPress site URL; the GA4 property ID is intentionally left blank until configured by the site owner.
- OAuth client secrets and access/refresh tokens are encrypted before storage using AES-256-GCM and WordPress salts.

### MCP server for AI tools and agents

- Authenticated JSON-RPC 2.0 endpoint over HTTP POST:
  `https://YOUR-SITE.example/wp-json/site-connector/v1/mcp`
- Dedicated high-entropy Bearer token. Only its SHA-256 hash is stored in WordPress options.
- Optional Origin allowlist for browser-based MCP clients.
- Rate limiting at 120 requests per minute per token/IP key.
- Read-only tools are enabled by default. Draft/private content access and write tools are separate settings and are disabled by default.
- Legacy endpoint `wp-json/epc/v1/mcp` remains registered for existing installations.

The endpoint is intentionally limited: it does not expose arbitrary SQL, shell execution, PHP execution, raw WordPress options, user password hashes, or plugin/theme file editing. It is a JSON-RPC HTTP POST endpoint; standalone GET/SSE streaming is not implemented.

### WordPress content and events

- Search, list, and read supported WordPress content types.
- Optional tools to create drafts and update drafts.
- First-party event tracking for configured inquiry, call, WhatsApp, JoinChat, and form-submit-attempt interactions.
- The form event records an attempt, not proof of a successful form submission.

### Optional WooCommerce tools

When WooCommerce is active, the plugin adds product search/details and aggregated order reporting. MCP order tools omit customer names, email addresses, phone numbers, postal addresses, and IP addresses. An optional product-content tool can update product text fields; it does not update price or stock.

### Exportable reports

- Builds ZIP reports containing CSV and JSON data for connected GA4, Search Console, local site events, and (when available) WooCommerce sales.
- Includes manifest and data-quality information to help downstream analysis understand missing sources and limitations.
- CSV formula-leading values are escaped by the exporter.

## Requirements

- WordPress 6.2 or newer.
- PHP 7.4 or newer.
- HTTPS strongly recommended and required for safe OAuth/Bearer-token use.
- PHP OpenSSL for encrypted Google credentials.
- PHP ZipArchive or the WordPress PclZip fallback for ZIP exports.
- WooCommerce is optional and required only for product/order reports.

## Installation

### Install from a release ZIP

1. Download the latest release ZIP from the repository's **Releases** page.
2. In WordPress, open **Plugins → Add New Plugin → Upload Plugin**.
3. Upload the ZIP and activate **Site Connector – Analytics & MCP**.
4. Open **Settings → Site Connector** to configure Google services and MCP.

### Install from source

Clone this repository into `wp-content/plugins/site-connector-analytics-mcp`:

```bash
git clone https://github.com/mohammad-amin-eskandari/wp-site-connector.git site-connector-analytics-mcp
```

Then activate it in **Plugins** in the WordPress admin area.

Before upgrading an existing installation, create a full database and files backup. Do not run two copies of this plugin at the same time. The 1.3.0 migration keeps the legacy `epc_*` option/table identifiers so existing installations can retain their settings and event data.

## Configure Google Analytics 4 and Search Console

1. Create or select a project in Google Cloud.
2. Enable **Google Analytics Data API** and **Google Search Console API**.
3. Create an OAuth 2.0 client with application type **Web application**.
4. Copy the exact **Authorized redirect URI** displayed on the plugin settings page into the OAuth client configuration. It generally resembles:

   ```text
   https://YOUR-SITE.example/wp-admin/admin-post.php?action=epc_google_callback
   ```

5. Enter the OAuth Client ID and Client Secret in **Settings → Site Connector**.
6. Enter the numeric GA4 Property ID and the exact Search Console property URL.
7. Save, authorize Google, and run the connection test.

The requested Google permissions are read-only. Google OAuth projects left in Testing mode may issue refresh tokens with limited lifetime; review Google's current OAuth publishing requirements before relying on unattended reporting.

## Connect an MCP client

1. Open **Settings → Site Connector** in WordPress.
2. Enable the MCP gateway and save settings.
3. Select **Generate/rotate MCP token**. Copy the token immediately; it is shown only once.
4. Configure the MCP client with the endpoint URL and this HTTP header:

   ```http
   Authorization: Bearer YOUR_MCP_TOKEN
   ```

5. Test `initialize`, `tools/list`, and then a read-only tool such as `site_overview`.

Never place the token in a URL, query parameter, public prompt, screenshot, issue, or source file. Rotate it immediately if it may have been exposed. For browser-based clients, add the exact client Origin to the allowlist. Server-to-server clients generally do not send an Origin header.

See [the full MCP setup guide](docs/MCP_SETUP_EN.md) for sample JSON-RPC requests and troubleshooting.

## Available MCP tools

| Tool | Purpose | Availability |
|---|---|---|
| `site_overview` | Basic site metadata and integration status | Core |
| `site_public_settings` | Small allowlist of non-secret site settings | Core |
| `site_navigation_menus` | Public navigation menus | Core |
| `site_taxonomy_terms` | Public taxonomy terms | Core |
| `content_search` | Search published content | Core |
| `content_list` | List content with pagination | Core |
| `content_get` | Read content by ID | Core |
| `analytics_ga4_report` | Bounded GA4 reports | Google configured |
| `search_console_report` | Search Console performance data | Google configured |
| `site_events_report` | Aggregate locally tracked events | Core |
| `woocommerce_products_search` | Search WooCommerce products | WooCommerce active |
| `woocommerce_product_get` | Get WooCommerce product details | WooCommerce active |
| `woocommerce_orders_summary` | Aggregate order summary without customer PII | WooCommerce active |
| `woocommerce_orders_list` | Limited order list without customer PII | WooCommerce active |
| `content_create_draft` | Create a post/page draft | Write tools enabled |
| `content_update_draft` | Update an existing draft | Write tools enabled |
| `woocommerce_update_product_content` | Update selected product text fields | Write tools + WooCommerce |

The endpoint limits GA4, Search Console, and event-report output to at most 250 rows and restricts report ranges to 365 days. Order summaries are also bounded; check the tool response for truncation indicators.

## Security and privacy

- MCP is disabled until explicitly enabled by a site administrator.
- A dedicated token is required for JSON-RPC POST requests; only the token hash is stored.
- OAuth secrets and tokens are encrypted with AES-256-GCM using WordPress salts.
- Browser Origins can be restricted with an exact allowlist.
- Requests are rate-limited.
- MCP tools do not expose customer contact/address/IP fields, user password hashes, raw WordPress options, or arbitrary code/database execution.
- Private content reading and write-capable tools are separate opt-in settings and disabled by default.
- Local event tracking stores event type/time, page path, product ID, session identifier, UTM values, and referrer host. The plugin does not store raw form contents or the visitor's IP in its event table. Site owners should disclose analytics/event collection in their privacy notice and configure consent controls as required by applicable law.

This project has not undergone an independent security audit. Do not treat the safeguards described here as a substitute for a review of your own hosting, plugins, MCP client, and data-protection obligations. Report suspected vulnerabilities privately; see [SECURITY.md](SECURITY.md).

## Compatibility notes

- WooCommerce is optional.
- The new MCP endpoint is `site-connector/v1/mcp`.
- The legacy MCP endpoint `epc/v1/mcp` is kept for backward compatibility.
- Legacy `EPC_*` PHP identifiers and `epc_*` database keys are intentionally retained in this release to avoid breaking existing installations; they are internal compatibility names, not the public product brand.
- The old `epc` tracking REST namespace is also retained for existing tracking integrations.

## Development and quality checks

The repository includes a GitHub Actions workflow that runs PHP syntax checks. It is not a full WordPress integration test suite. For deployment, test on a staging WordPress site with the exact PHP version, caching/security plugins, web server, and MCP client used in production.

```bash
find . -type f -name '*.php' -print0 | xargs -0 -n1 php -l
```

## License

GPL-2.0-or-later. See [LICENSE](LICENSE).
