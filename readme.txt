=== WP Site Connector – Analytics & MCP ===
Tags: woocommerce, analytics, search-console, mcp, reporting
Requires at least: 6.2
Requires PHP: 7.4
Stable tag: 1.3.0
License: GPLv2 or later

اتصال خواندنی Google Analytics 4 و Search Console، گزارش فروش اختیاری ووکامرس و endpoint امن MCP برای ابزارهای هوش مصنوعی و ایجنت‌ها.

== امکانات ==
* OAuth 2.0 فقط‌خواندنی برای GA4 و Google Search Console.
* گزارش ZIP/CSV/JSON برای ترافیک، سئو، فروش و رویدادهای سایت.
* MCP Streamable HTTP / JSON-RPC با احراز هویت Bearer Token.
* ابزارهای خواندنی برای سایت، محتوا، محصولات و سفارش‌های ووکامرس (در صورت فعال بودن؛ بدون PII)، GA4 و Search Console.
* ابزارهای نوشتن محتوا اختیاری و خاموش به صورت پیش‌فرض.

== نصب ==
1. افزونه را نصب و فعال کنید.
2. از Settings -> Site Connector تنظیمات Google را تکمیل کنید.
3. برای اتصال ایجنت، MCP را فعال و یک توکن بسازید.
4. آدرس endpoint و Bearer Token را در کلاینت MCP وارد کنید.

برای قابلیت‌های فروش، WooCommerce باید فعال باشد؛ افزونه بدون WooCommerce نیز نصب و اجرا می‌شود.

== Security ==
MCP customer PII، رمزها، options خام یا اجرای کد دلخواه را منتشر نمی‌کند. ابزارهای نوشتن اختیاری هستند. برای کلاینت‌های مرورگری، Origin دقیق را در allowlist قرار دهید.
