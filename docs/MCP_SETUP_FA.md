# راهنمای سریع اتصال MCP

## آدرس

`https://your-site.example/wp-json/site-connector/v1/mcp`

برای سایت دیگر از URL نمایش‌داده‌شده در پیشخوان استفاده کنید.

## راه‌اندازی

1. در وردپرس به «تنظیمات ← Site Connector» بروید.
2. «فعال‌بودن درگاه MCP» را روشن کنید و ذخیره بزنید.
3. «ساخت توکن MCP» را بزنید و توکن نمایش‌داده‌شده را در محل امن کپی کنید.
4. در کلاینتی که Remote MCP روی HTTP POST را پشتیبانی می‌کند، endpoint را وارد کنید.
5. اگر کلاینت بخش Headers دارد، هدر زیر را تنظیم کنید:

   `Authorization: Bearer YOUR_MCP_TOKEN`

6. ابتدا ابزار `site_overview` و سپس `site_navigation_menus`، `content_search`، `analytics_ga4_report` و `search_console_report` را آزمایش کنید.

## اتصال در OpenBot

1. OpenBot را باز کنید و به بخش مدیریت افزونه‌ها یا MCP Servers بروید.
2. گزینهٔ افزودن سرور MCP از نوع Remote/HTTP را انتخاب کنید. یک نام دلخواه مانند `WordPress Site` انتخاب کنید.
3. در فیلد URL، endpoint نمایش‌داده‌شده در پیشخوان وردپرس را وارد کنید؛ در هر سایت معمولاً `https://your-site.example/wp-json/site-connector/v1/mcp` است.
4. در بخش Headers یا Authentication، یک هدر اضافه کنید:

   - Name: `Authorization`
   - Value: `Bearer YOUR_MCP_TOKEN`  (عبارت `YOUR_MCP_TOKEN` را با توکن ساخته‌شده در وردپرس جایگزین کنید.)

5. اتصال را ذخیره و تست کنید. اگر OpenBot فهرست ابزارها را نشان داد، یک ابزار فقط‌خواندنی مثل `site_overview` یا `content_search` را اجرا کنید.
6. اگر اتصال 401 داد، توکن/هدر یا عبور هدر Authorization از هاست را بررسی کنید. اگر 403 داد، فعال بودن MCP و فهرست Originهای مجاز را بررسی کنید. برای اتصال server-to-server، معمولاً Origin ارسال نمی‌شود و افزودن Origin لازم نیست.

نام منوها ممکن است با نسخهٔ OpenBot فرق کند. کلاینت باید Remote MCP روی Streamable HTTP و هدر Bearer را پشتیبانی کند؛ گذاشتن توکن داخل لینک، query string یا prompt ناامن است.

## نمونهٔ درخواست initialize

```http
POST /wp-json/site-connector/v1/mcp HTTP/1.1
Host: your-site.example
Authorization: Bearer YOUR_MCP_TOKEN
Content-Type: application/json
Accept: application/json, text/event-stream

{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-11-25","capabilities":{},"clientInfo":{"name":"my-agent","version":"1.0.0"}}}
```

## نمونهٔ tools/list

```json
{"jsonrpc":"2.0","id":2,"method":"tools/list","params":{}}
```

## نمونهٔ فراخوانی ابزار

```json
{"jsonrpc":"2.0","id":3,"method":"tools/call","params":{"name":"site_overview","arguments":{}}}
```

## خطاهای رایج

- 401: توکن وارد نشده، اشتباه است یا قبلاً تعویض شده.
- 403: درگاه خاموش است یا Origin مجاز نیست.
- ابزار GA4/Search Console خطا می‌دهد: اتصال گوگل یا دسترسی به Propertyها را بررسی کنید.
- کلاینت فقط URL قبول می‌کند: برای این endpoint کافی نیست؛ باید Authorization/Bearer را هم پشتیبانی کند.

توکن را در URL، prompt، فایل عمومی یا اسکرین‌شات منتشر نکنید. اگر افشا شد، توکن را تعویض کنید.

نکته: برای نصب‌های جدید از مسیر `site-connector/v1/mcp` استفاده کنید. مسیر قدیمی `epc/v1/mcp` نیز برای سازگاری با اتصال‌های قبلی فعال می‌ماند.
