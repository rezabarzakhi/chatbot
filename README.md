# هسته چت‌بات GapGPT (Qwen 3.6 – میزبانی ایران)

یک هسته سبک، بهینه و مستقل برای ساخت چت‌بات و اپلیکیشن‌های مبتنی بر هوش مصنوعی با استفاده از API گپ‌جی‌پی‌تی.

- **مدل پیش‌فرض:** `gapgpt-qwen-3.6`
- **زبان بک‌اند:** PHP (بدون فریمورک – سبک و قابل استقرار روی هر هاست)
- **فرانت تست:** HTML + JS خالص
- **قابلیت‌ها:** تزریق پرامپت سیستم، تنظیم temperature / max_tokens، تاریخچه مکالمه، استریم (SSE)، احراز هویت API داخلی، Rate Limit ساده، CORS، لاگ

---

## ساختار پوشه‌ها

```
/chatbot/
├── api/
│   ├── chat.php          ← اندپوینت اصلی (هسته)
│   └── health.php        ← بررسی سلامت
├── config/
│   ├── config.sample.php ← نمونه تنظیمات
│   └── config.php        ← تنظیمات واقعی (بسازید – در گیت نگذارید)
├── includes/
│   ├── GapGPTClient.php  ← کلاینت GapGPT
│   └── helpers.php
├── public/               ← فایل‌های وب (UI تست)
│   ├── index.html
│   ├── assets/
│   └── .htaccess
├── logs/                 ← لاگ‌ها (خودکار ساخته می‌شود)
├── .htaccess
└── README.md
```

---

## نصب روی سرور (SSH / SFTP)

### ۱. آپلود فایل‌ها

کل پوشه `chatbot` را در مسیر ریشه وب‌سایت خود قرار دهید، مثلاً:

```bash
# مثال با scp از سیستم خودتان
scp -r chatbot user@YOUR_SERVER_IP:/var/www/html/

# یا اگر DocumentRoot شما /var/www/html است:
# مسیر نهایی: /var/www/html/chatbot
```

یا از طریق پنل مدیریت فایل (cPanel / DirectAdmin / ...).

### ۲. ساخت فایل تنظیمات

```bash
cd /var/www/html/chatbot   # مسیر واقعی خودتان را بگذارید
cp config/config.sample.php config/config.php
nano config/config.php     # یا ویرایشگر دلخواه
```

مقادیر مهم را پر کنید:

| کلید | توضیح |
|------|--------|
| `gapgpt_api_key` | کلید واقعی از پنل GapGPT |
| `core_api_key` | یک کلید قوی تصادفی برای محافظت از هسته شما (اپ‌های دیگر با این کلید به هسته وصل می‌شوند) |
| `default_system_prompt` | پرامپت پیش‌فرض |
| `require_core_auth` | `true` توصیه می‌شود |

ساخت کلید قوی:

```bash
php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"
```

### ۳. دسترسی‌ها

```bash
chmod 755 chatbot
chmod 644 chatbot/config/config.php
chmod 775 chatbot/logs   # اگر وجود دارد
chown -R www-data:www-data chatbot   # کاربر وب‌سرور را تنظیم کنید (www-data / apache / nginx)
```

### ۴. تست

- سلامت: `https://YOUR_DOMAIN/chatbot/api/health.php`
- رابط تست: `https://YOUR_DOMAIN/chatbot/public/`
- API: `POST https://YOUR_DOMAIN/chatbot/api/chat.php`

در رابط تست، از بخش **تنظیمات** کلید `core_api_key` را وارد کنید.

---

## استفاده از API هسته (برای اپلیکیشن‌های دیگر)

### درخواست ساده

```bash
curl -X POST https://YOUR_DOMAIN/chatbot/api/chat.php \
  -H "Authorization: Bearer YOUR_CORE_API_KEY" \
  -H "Content-Type: application/json" \
  -d '{
    "message": "سلام، خودت را معرفی کن",
    "system_prompt": "شما یک مشاور کسب‌وکار حرفه‌ای هستید.",
    "temperature": 0.6,
    "max_tokens": 1024
  }'
```

### با تاریخچه مکالمه

```json
{
  "message": "ادامه بده",
  "history": [
    {"role": "user", "content": "سلام"},
    {"role": "assistant", "content": "سلام! چطور می‌توانم کمک کنم؟"}
  ],
  "system_prompt": "..."
}
```

### ارسال messages کامل (کنترل کامل)

```json
{
  "messages": [
    {"role": "system", "content": "شما یک مترجم هستید."},
    {"role": "user", "content": "Hello world را به فارسی ترجمه کن"}
  ]
}
```

### استریم (SSE)

`"stream": true` بفرستید. پاسخ به صورت Server-Sent Events برمی‌گردد (سازگار با فرمت OpenAI).

### هدرهای احراز هویت

- `Authorization: Bearer YOUR_CORE_API_KEY`
- یا `X-API-Key: YOUR_CORE_API_KEY`

---

## نکات امنیتی و بهینه‌سازی

1. **هرگز** `config.php` را در گیت یا عمومی قرار ندهید.
2. پوشه‌های `config`، `includes` و `logs` با `.htaccess` محافظت شده‌اند.
3. برای محیط پرتردد، Rate Limit را تنظیم کنید و در صورت نیاز از Redis استفاده کنید.
4. اگر nginx دارید، نمونه تنظیمات:

```nginx
location /chatbot/ {
    alias /var/www/html/chatbot/;
    location ~ \.php$ {
        include fastcgi_params;
        fastcgi_pass unix:/run/php/php8.2-fpm.sock;  # نسخه PHP خودتان
        fastcgi_param SCRIPT_FILENAME $request_filename;
    }
    location ~ ^/chatbot/(config|includes|logs)/ {
        deny all;
    }
}
```

5. برای جدا بودن کامل از اپلیکیشن اصلی، همین ساختار کافی است. می‌توانید حتی VirtualHost جداگانه بسازید.

---

## انتخاب PHP + JS

بله، انتخاب خوبی است:

- PHP روی تقریباً همه هاست‌های ایرانی بدون دردسر نصب می‌شود و نیازی به Node یا Docker ندارد.
- کلاینت سبک با cURL نوشته شده و وابستگی خارجی ندارد.
- فرانت با JS خالص کار می‌کند و می‌توانید بعداً React/Vue یا اپ موبایل را به همین API وصل کنید.
- هسته به عنوان لایه میانی عمل می‌کند: کلید GapGPT فقط روی سرور شماست و اپ‌های دیگر فقط با `core_api_key` به شما وصل می‌شوند.

---

## توسعه بعدی پیشنهادی

- ذخیره تاریخچه در دیتابیس (MySQL / SQLite)
- پشتیبانی از چندین پروفایل پرامپت (ذخیره و انتخاب)
- Webhook و اعلان
- داشبورد مصرف توکن
- احراز هویت پیشرفته‌تر (JWT)

---

ساخته‌شده برای استفاده سازمانی و چنداپلیکیشنی روی سرور خودتان.
