# OnWebs Mail — وب‌میل و پنل مدیریت ایمیل

<div dir="rtl">

وب‌میل فارسی و راست‌به‌چپ با پنل مدیریت ایمیل چنددامنه‌ای، برای سرورهای Postfix + Dovecot. همه‌چیز روی سرور خودتان اجرا می‌شود: بدون CDN، بدون فونت یا سرویس بیرونی و بدون کتابخانه‌ی جانبی (PHP خالص).

**ساخته‌ی ویرا وب آریا (OnWebs).**

## امکانات
- **وب‌میل:** صندوق و پوشه‌ها، جستجو (فارسی هم)، نوشتن و پاسخ و بازارسال با پیوست، پیش‌نویس، ارسال‌شده، هرزنامه و سطل زباله، امضا، پاسخ خودکار با تاریخ شمسی، تغییر رمز. روی موبایل هم کار می‌کند.
- **سه نقش:**
  - **مدیر کل:** افزودن دامنه، سقف تعداد صندوق، فضای کل و فوروارد برای هر دامنه، ساخت مدیر دامنه.
  - **مدیر دامنه (مشتری):** فقط دامنه‌ی خودش؛ صندوق، رمز، حجم، فوروارد، پاسخ خودکار و رکوردهای DNS.
  - **کاربر صندوق.**
- **سهمیه‌ی واقعی:** حجم صندوق را خود Dovecot اجرا می‌کند و Postfix نامه‌ی اضافه را با 552 رد می‌کند.
- **امنیت:**
  - CSRF، کوکی‌های Secure/HttpOnly/SameSite=Strict، CSP سخت؛
  - نامه‌ی HTML در قاب ایزوله نمایش داده می‌شود و تصاویر بیرونی به‌طور پیش‌فرض بسته‌اند؛
  - قفل بعد از رمز اشتباه، و fail2ban؛
  - رمز مدیران با Argon2id؛
  - برنامه با کاربر جدا اجرا می‌شود و کارهای root فقط از یک کمک‌کار کوچک انجام می‌شود؛
  - همه‌ی کارهای مدیریتی ثبت می‌شوند.
- **API داخلی JSON** برای پنل هاست، با دسترسی محدود به دامنه‌های هر مشتری و ورود یک‌باره (SSO).
- **تنظیم خودکار** برنامه‌های Thunderbird و Outlook (autoconfig و autodiscover).
- **تغییر برند:** کافی است بخش `brand` در `config.php` و فایل‌های `public/assets/brand/` را عوض کنید.

## نصب
مراحل کامل در [docs/SERVER-SETUP.md](docs/SERVER-SETUP.md) آمده است. به‌طور خلاصه:
1. دیتابیس و کاربرها را بسازید.
2. Dovecot و Postfix را از پوشه‌ی `server/` تنظیم کنید.
3. فایل `deploy/install.env.example` را به `/etc/onwebs-mail/install.env` کپی و ویرایش کنید.
4. `bash deploy/install.sh` را اجرا کنید.

آدرس‌ها پس از نصب:
- وب‌میل: `https://<WEBMAIL_HOST>`
- پنل مدیریت: `https://<WEBMAIL_HOST>/admin`

قرارداد API در [docs/API.md](docs/API.md) است.

</div>

---

## English

Persian (RTL) webmail plus a multi-tenant mail admin panel for Postfix + Dovecot servers. Everything is self-hosted: no CDN, no external fonts or services, and no third-party PHP libraries. Made by Vira Web Aria (OnWebs). License: MIT.

**Features**
- **Webmail:** folders, search, compose, reply and forward with attachments, drafts, junk and trash, signature, auto-reply (Jalali dates) and password change. Works on mobile.
- **Roles:**
  - **Super admin:** domains and per-domain limits (mailbox count, total quota, aliases), and domain admins.
  - **Domain admin:** only its own domain; manages mailboxes, quotas, forwards, aliases and auto-replies, and sees the DNS records to publish.
  - **Mailbox user.**
- **Quotas:** enforced by Dovecot (quota plugin). Postfix `quota-status` rejects over-quota mail at RCPT time.
- **Security:**
  - CSRF tokens plus an Origin check;
  - strict cookies and a strict CSP;
  - HTML mail rendered in a sandboxed iframe, with remote images blocked by default;
  - per-account and per-IP lockout, plus a fail2ban jail;
  - Argon2id hashes for admin passwords;
  - the web app runs as its own non-root user, and only a narrow, DB-driven root helper does privileged work;
  - an audit log of every admin action.
- **Internal JSON API** on `127.0.0.1:8787` with bearer tokens and an explicit per-domain scope, for a hosting panel ([docs/API.md](docs/API.md)).
- **Thunderbird autoconfig and Outlook autodiscover.**

**Requirements:** Ubuntu 24.04 (or similar), Postfix 3.8 + postfix-mysql, Dovecot 2.3 with dovecot-mysql and Pigeonhole, MariaDB, nginx, PHP 8.3-FPM (mysqli, mbstring, intl, dom, sodium), OpenDKIM, fail2ban and fonts-vazirmatn.

**Install:** follow [docs/SERVER-SETUP.md](docs/SERVER-SETUP.md). Then:
```bash
cp deploy/install.env.example /etc/onwebs-mail/install.env   # set WEBMAIL_HOST, MAIL_HOST, SERVER_IP, TLS_CERT/TLS_KEY
bash deploy/install.sh                                         # idempotent; backs up the previous copy to /root/rollback/
```

**Configuration:**
- `/srv/webmail/app/config/config.php` holds the branding, limits, session timeouts and timezone. It is created on the first install and kept on updates.
- To rebrand, edit its `brand` block and replace the images in `app/public/assets/brand/`.

**Tests (run as root on the server):**
- `python3 tests/e2e.py` runs about 66 end-to-end checks of the webmail and admin panel.
- `python3 tests/api_test.py` runs about 60 API checks: tenant isolation, limits and SSO.
- Both use throwaway `*.example.test` domains and send no mail outside the server.

**Layout:**
- `app/`: the PHP application
  - `src/MailApi.php` is the service layer.
  - `public/api.php` is the JSON API.
  - `views/` holds the templates.
- `deploy/`: installer, nginx, PHP-FPM, fail2ban and logrotate files
- `server/`: SQL schema, root helper `onwebs-mailctl`, `mail-user` CLI, Dovecot and Postfix templates, systemd units
- `tests/`: the two test scripts above
- `docs/`: server setup and API reference

## Screenshots
| | |
|---|---|
| ![Login](screenshots/01-login.png) | ![Inbox](screenshots/02-inbox.png) |
| ![Read](screenshots/03-read.png) | ![Compose](screenshots/04-compose.png) |
| ![Domain admin](screenshots/05-admin-domain.png) | ![Mailbox](screenshots/06-admin-mailbox.png) |
| ![DNS](screenshots/07-admin-dns.png) | ![Mobile](screenshots/08-mobile-inbox.png) |
