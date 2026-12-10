#!/usr/bin/env python3
# OnWebs webmail end-to-end test (run as root on the mail server).
# Creates and deletes the throwaway domain $E2E_DOMAIN (default wmtest.example.test). Sends NO mail outside the server.
# Env: WEBMAIL_HOST (default from /etc/onwebs-mail/install.env), E2E_DOMAIN, SUPERADMIN_FILE (file with a line "password: ...").
import http.client, ssl, socket, re, urllib.parse, http.cookiejar, json, time, sys, os, secrets, imaplib, smtplib, subprocess, uuid
def _env(k, d=""):
    try:
        for l in open("/etc/onwebs-mail/install.env"):
            if l.startswith(k + "="): return l.split("=", 1)[1].split("#")[0].strip()
    except OSError: pass
    return d
HOST = os.environ.get("WEBMAIL_HOST") or _env("WEBMAIL_HOST", "localhost"); DOM = os.environ.get("E2E_DOMAIN", "wmtest.example.test")
CTX = ssl.create_default_context(); CTX.check_hostname = False; CTX.verify_mode = ssl.CERT_NONE
OK = []; BAD = []
def check(name, cond, extra=""):
    (OK if cond else BAD).append(name); print(("PASS " if cond else "FAIL ") + name + ((" — " + extra) if extra and not cond else ""))
class Client:
    def __init__(self): self.cookies = {}
    def req(self, method, path, data=None, files=None, follow=True, headers=None):
        for _ in range(6):
            c = http.client.HTTPSConnection("127.0.0.1", 443, context=CTX, timeout=120)
            c.sock = CTX.wrap_socket(socket.create_connection(("127.0.0.1", 443)), server_hostname=HOST)
            h = {"Host": HOST, "User-Agent": "onwebs-e2e"}
            if self.cookies: h["Cookie"] = "; ".join(f"{k}={v}" for k, v in self.cookies.items())
            body = None
            if files is not None:
                b = "----e2e" + uuid.uuid4().hex; parts = []
                for k, v in (data or []):
                    parts.append(f"--{b}\r\nContent-Disposition: form-data; name=\"{k}\"\r\n\r\n{v}\r\n".encode())
                for k, fn, content in files:
                    parts.append(f"--{b}\r\nContent-Disposition: form-data; name=\"{k}\"; filename=\"{fn}\"\r\nContent-Type: application/octet-stream\r\n\r\n".encode() + content + b"\r\n")
                body = b"".join(parts) + f"--{b}--\r\n".encode(); h["Content-Type"] = "multipart/form-data; boundary=" + b
            elif data is not None:
                body = urllib.parse.urlencode(data).encode(); h["Content-Type"] = "application/x-www-form-urlencoded"
            if headers: h.update(headers)
            c.request(method, path, body=body, headers=h); r = c.getresponse(); txt = r.read()
            for k, v in r.getheaders():
                if k.lower() == "set-cookie":
                    nv = v.split(";")[0]; n, _, val = nv.partition("=")
                    if val == "" or "expires=Thu, 01 Jan 1970" in v or "Max-Age=0" in v: self.cookies.pop(n, None)
                    else: self.cookies[n] = val
            self.status = r.status; self.loc = r.getheader("Location"); self.headers = dict((k.lower(), v) for k, v in r.getheaders())
            if follow and r.status in (301, 302, 303) and self.loc:
                method, path, data, files = "GET", urllib.parse.urlparse(self.loc).path + ("?" + urllib.parse.urlparse(self.loc).query if urllib.parse.urlparse(self.loc).query else ""), None, None; continue
            self.path = path
            return txt.decode("utf-8", "replace") if "text" in (r.getheader("Content-Type") or "") else txt
    def csrf(self, html): return re.search(r'name="_csrf" value="([^"]+)"', html).group(1)
    def post(self, path, fields, page="/", files=None):
        html = self.req("GET", page); tok = self.csrf(html)
        return self.req("POST", path, [("_csrf", tok)] + list(fields), files=files)

def secret(path, key):
    for l in open(path):
        if l.startswith(key + ":"): return l.split(":", 1)[1].strip()
SUPER_PW = secret(os.environ.get("SUPERADMIN_FILE", "/root/.secrets/webmail/superadmin.txt"), "password")
TPW = "Tst-" + secrets.token_urlsafe(10) + "9a"

def flash(html): return " | ".join(re.findall(r'class="flash flash-\w+"[^>]*><span>([^<]*)', html))

# ---------- super admin ----------
S = Client()
h = S.req("GET", "/admin/login"); tok = S.csrf(h)
h = S.req("POST", "/admin/login", [("_csrf", tok), ("username", "onwebs"), ("password", "wrong-password-x")])
check("super: wrong password refused", "درست نیست" in flash(h), flash(h))
h = S.req("POST", "/admin/login", [("_csrf", S.csrf(h)), ("username", "onwebs"), ("password", SUPER_PW)])
check("super: login", "دامنه‌های ایمیل" in h, S.path)
h = S.req("POST", "/admin/domains", [("_csrf", "bogus"), ("name", "csrf.example")])
check("csrf: bogus token rejected", S.status == 400)
h = S.post("/admin/domains", [("name", DOM), ("max_mailboxes", "2"), ("max_quota_gb", "0.01"), ("default_quota_mb", "5"), ("max_aliases", "1"), ("note", "e2e test")], "/admin")
check("super: create domain", DOM in h and "onwebs1._domainkey" in h, flash(h))
dom_id = re.search(r'/admin/domain\?id=(\d+)&amp;tab=dns|name="id" value="(\d+)"', h); dom_id = int(re.search(r'name="id" value="(\d+)"', h).group(1))
check("super: DKIM key shown", "v=DKIM1" in h)
h = S.post("/admin/admins", [("op", "create"), ("role", "domain"), ("domain_id", str(dom_id)), ("username", "admin@" + DOM), ("name", "Test Co"), ("password", TPW), ("back", f"/admin/domain?id={dom_id}&tab=admins")], f"/admin/domain?id={dom_id}&tab=admins")
check("super: create domain admin", "admin@" + DOM in h, flash(h))
other_id = int(re.search(r'/admin/domain\?id=(\d+)"[^>]*>onwebs\.ir<', S.req("GET", "/admin")).group(1))

# ---------- domain admin ----------
D = Client()
h = D.req("GET", "/admin/login")
h = D.req("POST", "/admin/login", [("_csrf", D.csrf(h)), ("username", "admin@" + DOM), ("password", TPW)])
check("domain admin: login lands on own domain", f"id={dom_id}" in D.path or DOM in h, D.path)
D.req("GET", f"/admin/domain?id={other_id}"); check("isolation: other domain page 403", D.status == 403)
D.req("GET", "/admin/admins"); check("isolation: admins page 403", D.status == 403)
D.req("GET", "/admin/log"); check("isolation: global log 403", D.status == 403)
info_id = S.req("GET", f"/admin/domain?id={other_id}"); info_id = int(re.search(r'/admin/mailbox\?id=(\d+)', info_id).group(1))
D.req("GET", f"/admin/mailbox?id={info_id}"); check("isolation: other domain mailbox 403", D.status == 403)
h = D.post("/admin/mailboxes", [("domain_id", str(other_id)), ("local", "hacker"), ("quota_mb", "5")], f"/admin/domain?id={dom_id}")
check("isolation: create mailbox in other domain 403", D.status == 403)
h = D.post("/admin/aliases", [("op", "update"), ("id", "1"), ("dest", "x@evil.test")], f"/admin/domain?id={dom_id}&tab=aliases")
check("isolation: edit foreign alias blocked", D.status in (403, 404))
page = f"/admin/domain?id={dom_id}"
for u in ("alice", "bob"):
    h = D.post("/admin/mailboxes", [("domain_id", str(dom_id)), ("local", u), ("name", u.title()), ("quota_mb", "5"), ("password", TPW)], page)
    check(f"domain admin: create {u}", f"{u}@{DOM}" in h and "ساخته شد" in flash(h), flash(h))
h = D.post("/admin/mailboxes", [("domain_id", str(dom_id)), ("local", "carol"), ("quota_mb", "1"), ("password", TPW)], page)
check("limit: max mailboxes enforced", "سقف تعداد" in flash(h), flash(h))
ids = dict((m[1], int(m[0])) for m in re.findall(r'/admin/mailbox\?id=(\d+)">([a-z]+)@', h))
h = D.post("/admin/mailbox", [("op", "update"), ("id", str(ids["alice"])), ("name", "Alice"), ("quota_mb", "6"), ("active", "1")], f"/admin/mailbox?id={ids['alice']}")
check("limit: total domain quota enforced", "سقف کل" in flash(h), flash(h))
h = D.post("/admin/mailbox", [("op", "update"), ("id", str(ids["bob"])), ("name", "Bob"), ("quota_mb", "0"), ("active", "1")], f"/admin/mailbox?id={ids['bob']}")
check("limit: unlimited refused when domain has total", "نامحدود" in flash(h), flash(h))
h = D.post("/admin/aliases", [("op", "create"), ("domain_id", str(dom_id)), ("local", "sales"), ("dest", f"alice@{DOM}, bob@{DOM}")], f"{page}&tab=aliases")
check("domain admin: create alias", f"sales@{DOM}" in h, flash(h))
h = D.post("/admin/aliases", [("op", "create"), ("domain_id", str(dom_id)), ("local", "sales2"), ("dest", f"alice@{DOM}")], f"{page}&tab=aliases")
check("limit: max aliases enforced", "سقف" in flash(h), flash(h))
h = D.post("/admin/mailbox", [("op", "vacation"), ("id", str(ids["bob"])), ("active", "1"), ("subject", "در مرخصی هستم"), ("body", "سلام، تا هفته‌ی بعد در دسترس نیستم.\nBob"), ("start", ""), ("end", "")], f"/admin/mailbox?id={ids['bob']}")
check("domain admin: vacation saved", "ذخیره شد" in flash(h), flash(h))
check("helper: sieve script compiled", os.path.exists(f"/var/lib/onwebs-mail/sieve/{DOM}/bob/scripts/vacation.svbin"))

# ---------- webmail (alice) ----------
A = Client()
h = A.req("GET", "/login")
h = A.req("POST", "/login", [("_csrf", A.csrf(h)), ("email", f"alice@{DOM}"), ("password", "nope-nope-1")])
check("webmail: wrong password refused", "درست نیست" in flash(h), flash(h))
h = A.req("POST", "/login", [("_csrf", A.csrf(h)), ("email", f"alice@{DOM}"), ("password", TPW)])
check("webmail: login + inbox", "صندوق ورودی" in h and A.path.startswith("/mail"), A.path)
for f in ("Sent", "Drafts", "Trash", "Junk"): check(f"webmail: folder {f} listed", f"f={f}" in h)
check("webmail: OWKEY cookie set (password key client-side)", "OWKEY" in A.cookies)
att = os.urandom(150000)
h = A.post("/compose", [("action", "send"), ("to", f"Bob <bob@{DOM}>"), ("cc", f"sales@{DOM}"), ("bcc", ""), ("subject", "سلام از تست وب‌میل"), ("body", "این یک نامه‌ی آزمایشی است.\nخط دوم.")], "/compose", files=[("files[]", "گزارش.bin", att)])
check("webmail: send with attachment", "ارسال شد" in flash(h), flash(h))
time.sleep(4)
h = A.req("GET", "/mail?f=Sent"); check("webmail: copy in Sent", "سلام از تست وب‌میل" in h)
# bob
B = Client(); h = B.req("GET", "/login")
h = B.req("POST", "/login", [("_csrf", B.csrf(h)), ("email", f"bob@{DOM}"), ("password", TPW)])
n = h.count("سلام از تست وب‌میل")
check("delivery: bob got it (direct + via alias sales@ deduped or twice)", n >= 1, str(n))
uid = int(re.search(r'/mail/read\?f=INBOX&amp;uid=(\d+)', h).group(1))
r = B.req("GET", f"/mail/read?f=INBOX&uid={uid}")
check("read: subject + body shown", "سلام از تست وب‌میل" in r and ("این یک نامه‌ی آزمایشی" in r or "mailframe" in r))
check("read: attachment listed with Persian name", "گزارش.bin" in r)
part = re.search(r'/mail/att\?f=INBOX&amp;uid=\d+&amp;part=([\d.]+)', r).group(1)
data = B.req("GET", f"/mail/att?f=INBOX&uid={uid}&part={part}")
check("read: attachment bytes identical", data == att, f"{len(data)} vs {len(att)}")
check("read: attachment forced download", "attachment" in B.headers.get("content-disposition", ""))
fr = B.req("GET", f"/mail/frame?f=INBOX&uid={uid}")
check("frame: strict CSP on HTML body", "script-src 'none'" in B.headers.get("content-security-policy", ""))
# alice gets bob's vacation auto-reply
time.sleep(3)
h = A.req("GET", "/mail?f=INBOX"); check("vacation: alice received bob's auto-reply", "در مرخصی هستم" in h)
# HTML/XSS message to alice, injected via SMTP port 25 (local recipient only)
evil = ("From: Mallory <bob@" + DOM + ">\r\nTo: alice@" + DOM + "\r\nSubject: xss test\r\nMIME-Version: 1.0\r\nContent-Type: text/html; charset=utf-8\r\n\r\n"
        "<p>hi<script>alert(1)</script><img src=x onerror=alert(2)><a href=\"javascript:alert(3)\">j</a><img src=\"https://tracker.example/p.gif\"><iframe src=//evil></iframe><form action=//evil><input name=a></form></p>")
s = smtplib.SMTP("127.0.0.1", 25); s.sendmail("bob@" + DOM, ["alice@" + DOM], evil.encode()); s.quit(); time.sleep(3)
h = A.req("GET", "/mail?f=INBOX"); xuid = int(re.findall(r'/mail/read\?f=INBOX&amp;uid=(\d+)', h)[0])
r = A.req("GET", f"/mail/read?f=INBOX&uid={xuid}"); check("privacy: remote images blocked notice", "تصاویر خارجی" in r)
fr = A.req("GET", f"/mail/frame?f=INBOX&uid={xuid}")
check("xss: no script/onerror/javascript:/iframe/form in body", not re.search(r"<script|onerror|javascript:|<iframe|<form|tracker\.example", fr, re.I), fr[-300:])
# reply + forward + draft
h = A.req("GET", f"/compose?mode=reply&f=INBOX&uid={xuid}"); check("reply: prefilled Re:", "Re: xss test" in h and f"bob@{DOM}" in h)
h = A.post("/compose", [("action", "draft"), ("to", f"bob@{DOM}"), ("subject", "پیش‌نویس آزمایشی"), ("body", "متن پیش‌نویس")], "/compose")
check("draft: saved and reopened", "پیش‌نویس ذخیره شد" in flash(h) and "متن پیش‌نویس" in h, flash(h))
duid = re.search(r'name="draft_uid" value="(\d+)"', h).group(1)
h = A.req("POST", "/compose", [("_csrf", A.csrf(h)), ("action", "send"), ("to", f"bob@{DOM}"), ("subject", "پیش‌نویس آزمایشی"), ("body", "متن نهایی"), ("draft_uid", duid)])
h = A.req("GET", "/mail?f=Drafts"); check("draft: removed after send", "پیش‌نویس آزمایشی" not in h)
r = B.req("GET", f"/compose?mode=forward&f=INBOX&uid={uid}"); check("forward: original attachment offered", "گزارش.bin" in r and 'name="keep[]"' in r)
# search
h = A.req("GET", "/mail?f=INBOX&q=" + urllib.parse.quote("مرخصی")); check("search: Persian text", "در مرخصی هستم" in h and "xss test" not in h)
# move / delete / trash / empty
h = A.req("GET", "/mail?f=INBOX"); first = re.findall(r'name="uids\[\]" value="(\d+)"', h)
h = A.post("/mail/act", [("f", "INBOX"), ("act", "spam"), ("uids[]", first[0])], "/mail")
check("action: mark spam -> Junk", "هرزنامه منتقل" in flash(h), flash(h))
h = A.post("/mail/act", [("f", "INBOX"), ("act", "delete"), ("uids[]", first[1])], "/mail")
check("action: delete -> Trash", "سطل زباله" in flash(h), flash(h))
h = A.post("/mail/empty", [("f", "Trash")], "/mail?f=Trash"); check("action: empty trash", "خالی شد" in flash(h), flash(h))
h = A.post("/folders", [("op", "create"), ("name", "پروژه‌ها")], "/folders"); check("folders: create Persian folder", "پروژه‌ها" in h)
# user settings: vacation + password change
h = A.post("/settings", [("section", "vacation"), ("active", "1"), ("subject", "auto"), ("body", "away"), ("start", "۱۴۰۵/۰۹/۱۹"), ("end", "۱۴۰۵/۰۹/۳۰")], "/settings?tab=vacation")
check("user: own vacation with Jalali dates", "ذخیره شد" in flash(h) and "۱۴۰۵/۰۹/۳۰" in h, flash(h))
NEWPW = TPW + "Z1"
h = A.post("/settings", [("section", "password"), ("current", TPW), ("new", NEWPW), ("new2", NEWPW)], "/settings?tab=password")
check("user: change own password", "رمز عوض شد" in flash(h), flash(h)); TPW_A = NEWPW
h = A.req("GET", "/mail"); check("user: session still valid after own password change", "صندوق ورودی" in h)
check("dovecot: new password works over IMAP", subprocess.run(["doveadm", "auth", "test", f"alice@{DOM}", NEWPW], capture_output=True).returncode == 0)
check("dovecot: old password refused", subprocess.run(["doveadm", "auth", "test", f"alice@{DOM}", TPW], capture_output=True).returncode != 0)
# ---------- quota enforced by Dovecot ----------
big = os.urandom(1400000).hex()  # ~2.8MB text
rej = None
for i in range(4):
    msg = f"From: alice@{DOM}\r\nTo: bob@{DOM}\r\nSubject: big {i}\r\n\r\n" + "\r\n".join(big[j:j+76] for j in range(0, len(big), 76))
    try:
        s = smtplib.SMTP("127.0.0.1", 25); s.sendmail(f"alice@{DOM}", [f"bob@{DOM}"], msg.encode()); s.quit()
    except smtplib.SMTPException as e: rej = str(e); break
    time.sleep(2)
q = subprocess.run(["doveadm", "-f", "tab", "quota", "get", "-u", f"bob@{DOM}"], capture_output=True, text=True).stdout
used = int([l.split("\t") for l in q.splitlines() if "\tSTORAGE\t" in l][0][2])
check("quota: over-quota mail refused at SMTP port 25 (quota-status)", rej is not None and "552" in rej, (rej or "") + q)
check("quota: mailbox never exceeds its limit", used <= 5120 * 1.05, str(used))
h = A.post("/compose", [("action", "send"), ("to", f"bob@{DOM}"), ("subject", "full?"), ("body", "x")], "/compose", files=[("files[]", "big.bin", os.urandom(2600000))])
check("quota: webmail sender told recipient mailbox is full", "پر است" in flash(h), flash(h))
imap = imaplib.IMAP4_SSL("127.0.0.1", 993, ssl_context=CTX); imap.login(f"bob@{DOM}", TPW)
try:
    t, d = imap.append("INBOX", None, None, ("Subject: x\r\n\r\n" + big + big).encode()); appended = t == "OK"
except imaplib.IMAP4.error as e: appended = False
check("quota: IMAP APPEND over quota refused", not appended); imap.logout()
# disable mailbox -> login refused
h = D.post("/admin/mailbox", [("op", "update"), ("id", str(ids["bob"])), ("name", "Bob"), ("quota_mb", "5"), ("active", "")], f"/admin/mailbox?id={ids['bob']}")
check("admin: disabled mailbox cannot authenticate", subprocess.run(["doveadm", "auth", "test", f"bob@{DOM}", TPW], capture_output=True).returncode != 0)
B.req("GET", "/mail"); check("admin: disabled mailbox kicked out of webmail", B.path == "/login", B.path)
# admin password reset shows generated password once
h = D.post("/admin/mailbox", [("op", "password"), ("id", str(ids["alice"])), ("password", "")], f"/admin/mailbox?id={ids['alice']}")
check("admin: generated password shown once", "فقط همین یک بار" in h)
h = D.req("GET", f"/admin/mailbox?id={ids['alice']}"); check("admin: generated password not shown again", "فقط همین یک بار" not in h)
A.req("GET", "/mail"); check("user: logged out after admin reset", A.path == "/login", A.path)
# fail2ban filter matches our log
out = subprocess.run(["fail2ban-regex", "/var/log/onwebs-webmail/auth.log", "/etc/fail2ban/filter.d/onwebs-webmail.conf"], capture_output=True, text=True).stdout
m = re.search(r"Failregex: (\d+) total", out); check("fail2ban: filter matches failures", m and int(m.group(1)) >= 3, out[-300:])
# rate limit: lock after repeated failures for one account
L = Client()
for i in range(7):
    h = L.req("GET", "/login"); h = L.req("POST", "/login", [("_csrf", L.csrf(h)), ("email", f"bob@{DOM}"), ("password", "bad" + str(i) + "xxxxx")])
check("rate limit: account locked after failures", "۱۵ دقیقه" in flash(h) or L.status == 429, flash(h) + str(L.status))
# ---------- cleanup by super admin (exercises domain delete) ----------
h = S.post("/admin/domain", [("op", "delete"), ("id", str(dom_id)), ("confirm", DOM)], f"/admin/domain?id={dom_id}&tab=settings")
check("super: delete test domain", "حذف شد" in flash(h), flash(h))
print(f"\n{len(OK)} passed, {len(BAD)} failed"); print("FAILED:", BAD) if BAD else None
