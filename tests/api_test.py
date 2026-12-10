#!/usr/bin/env python3
"""OnWebs Mail API tests (run as root on the server): tenant isolation, limits, lifecycle, SSO.
Creates and deletes apitest-a/b.example.test. Needs a token: onwebs-mail-api-token e2e-test root super"""
import json, urllib.request, urllib.error, subprocess, imaplib, ssl, sys, re, http.cookiejar
TOK = open("/etc/onwebs-mail/api/e2e-test.token").read().strip()
import os
def _env(k, d=""):
    try:
        for l in open("/etc/onwebs-mail/install.env"):
            if l.startswith(k + "="): return l.split("=", 1)[1].split("#")[0].strip()
    except OSError: pass
    return d
WEB = os.environ.get("WEBMAIL_HOST") or _env("WEBMAIL_HOST", "localhost")
A, B = "apitest-a.example.test", "apitest-b.example.test"
res = []
def check(name, cond, info=""):
    res.append((name, bool(cond))); print(("ok   " if cond else "FAIL ") + name + ("" if cond else f" — {str(info)[:300]}"))
def call(method, path, body=None, scope="super", token=TOK, base="http://127.0.0.1:8787/api/v1"):
    h = {"Content-Type": "application/json", "X-OnWebs-Actor": "e2e"}
    if token: h["Authorization"] = "Bearer " + token
    if scope: h["X-OnWebs-Scope"] = scope
    rq = urllib.request.Request(base + path, data=json.dumps(body).encode() if body is not None else None, method=method, headers=h)
    try:
        with urllib.request.urlopen(rq, timeout=30) as r: return r.status, json.loads(r.read())
    except urllib.error.HTTPError as e: return e.code, json.loads(e.read() or b"{}")
sa, sb = f"domain:{A}", f"domain:{B}"
for d in (A, B): call("DELETE", f"/domains/{d}", {"confirm": d})
# auth
check("no token -> 401", call("GET", "/domains", token=None)[0] == 401)
check("bad token -> 401", call("GET", "/domains", token="x" * 43)[0] == 401)
check("no scope header -> 400", call("GET", "/domains", scope=None)[0] == 400)
check("public vhost does not expose API", subprocess.run(["curl", "-sk", "-o", "/dev/null", "-w", "%{http_code}", "--resolve", f"{WEB}:443:127.0.0.1", f"https://{WEB}/api/v1/domains"], capture_output=True, text=True).stdout == "404")
# domains (super)
c, r = call("POST", "/domains", {"name": A, "max_mailboxes": 2, "max_quota_mb": 300, "max_aliases": 1, "default_quota_mb": 100})
check("super: create domain A", c == 201 and r.get("dkim_ok"), r)
c, r = call("POST", "/domains", {"name": B, "max_mailboxes": 5})
check("super: create domain B", c == 201, r)
check("duplicate domain -> 409", call("POST", "/domains", {"name": A})[0] == 409)
c, r = call("GET", "/domains", scope=sa)
check("scoped list shows only own domain", c == 200 and [d["name"] for d in r["domains"]] == [A], r)
check("scoped: create domain forbidden", call("POST", "/domains", {"name": "x-apitest.example.test"}, scope=sa)[0] == 403)
check("scoped: change limits forbidden", call("PATCH", f"/domains/{A}", {"max_mailboxes": 99}, scope=sa)[0] == 403)
check("scoped: other domain -> 403", call("GET", f"/domains/{B}/mailboxes", scope=sa)[0] == 403)
check("scoped: unknown domain -> 404", call("GET", "/domains/nope-apitest.example.test", scope=sa)[0] == 404)
c, r = call("GET", f"/domains/{A}/dns", scope=sa)
check("scoped: DNS records incl. DKIM", c == 200 and any(x["host"] == "onwebs1._domainkey" for x in r["records"]), r)
# mailboxes
c, r = call("POST", f"/domains/{A}/mailboxes", {"local": "info", "name": "Info", "quota_mb": 200}, scope=sa)
check("scoped: create mailbox, generated password returned once", c == 201 and r["email"] == f"info@{A}" and len(r.get("password") or "") >= 12, r)
pw = r.get("password")
c, r = call("POST", f"/domains/{A}/mailboxes", {"local": "sales", "quota_mb": 200}, scope=sa)
check("quota allocation over domain total -> 409", c == 409 and r["error"] == "quota", r)
c, r = call("POST", f"/domains/{A}/mailboxes", {"local": "sales", "quota_mb": 0}, scope=sa)
check("unlimited mailbox in capped domain -> 409", c == 409, r)
c, r = call("POST", f"/domains/{A}/mailboxes", {"local": "sales", "quota_mb": 100, "password": "weak"}, scope=sa)
check("weak password refused", c == 400 and r["error"] == "weak_password", r)
c, r = call("POST", f"/domains/{A}/mailboxes", {"local_part": "sales", "quota_mb": 100}, scope=sa)
check("second mailbox ok (local_part)", c == 201, r)
c, r = call("POST", f"/domains/{A}/mailboxes", {"local": "third", "quota_mb": 1}, scope=sa)
check("max mailboxes -> 409 limit", c == 409 and r["error"] == "limit", r)
c, r = call("POST", f"/domains/{A}/mailboxes", {"local": "../etc", "quota_mb": 1}, scope=sb)
check("scope B cannot create in A", c == 403, r)
check("scope B cannot read A mailbox", call("GET", f"/mailboxes/info@{A}", scope=sb)[0] == 403)
check("scope B cannot reset A password", call("POST", f"/mailboxes/info@{A}/password", {}, scope=sb)[0] == 403)
check("scope B cannot delete A mailbox", call("DELETE", f"/mailboxes/info@{A}", scope=sb)[0] == 403)
check("multi-domain scope sees both", sorted(d["name"] for d in call("GET", "/domains", scope=f"domain:{A},{B}")[1]["domains"]) == [A, B])
# IMAP login with generated password (Dovecot reads the same DB)
ctx = ssl.create_default_context(); ctx.check_hostname = False; ctx.verify_mode = ssl.CERT_NONE
try: m = imaplib.IMAP4_SSL("127.0.0.1", 993, ssl_context=ctx); m.login(f"info@{A}", pw); m.logout(); ok = True
except Exception as e: ok = e
check("new mailbox logs in over IMAP", ok is True, ok)
q = subprocess.run(["doveadm", "-f", "tab", "quota", "get", "-u", f"info@{A}"], capture_output=True, text=True).stdout
check("Dovecot quota = 200MB from API", "\t204800\t" in q, q)
c, r = call("PATCH", f"/mailboxes/info@{A}", {"quota_mb": 150, "name": "Info Desk"}, scope=sa)
check("update quota/name", c == 200 and r["mailbox"]["quota_mb"] == 150 and r["mailbox"]["name"] == "Info Desk", r)
c, r = call("POST", f"/mailboxes/info@{A}/password", {}, scope=sa)
check("reset password returns new one", c == 200 and len(r.get("password") or "") >= 12, r)
try: m = imaplib.IMAP4_SSL("127.0.0.1", 993, ssl_context=ctx); m.login(f"info@{A}", pw); old_ok = True
except imaplib.IMAP4.error: old_ok = False
check("old password refused after reset", old_ok is False)
c, r = call("PUT", f"/mailboxes/info@{A}/forward", {"to": [f"sales@{A}"], "keep_copy": True}, scope=sa)
check("forward set", c == 200 and r["mailbox"]["forward"]["to"] == [f"sales@{A}"] and r["mailbox"]["forward"]["keep_copy"], r)
c, r = call("PUT", f"/mailboxes/info@{A}/vacation", {"active": True, "subject": "Away", "body": "Back soon", "start": "2026-12-01", "end": "2026-12-31"}, scope=sa)
check("vacation set (sieve compiled)", c == 200 and r["mailbox"]["vacation"]["active"], r)
import os
check("sieve script exists", os.path.exists(f"/var/lib/onwebs-mail/sieve/{A}/info/active.sieve"))
c, r = call("PUT", f"/mailboxes/info@{A}/vacation", {"active": True, "body": "x", "start": "1405/09/01"}, scope=sa)
check("bad vacation date -> 400", c == 400, r)
# panel field-name variants
c, r = call("PUT", f"/mailboxes/info@{A}/forward", {"destinations": [f"sales@{A}"], "keep_copy": False}, scope=sa)
check("forward via 'destinations'", c == 200 and r["mailbox"]["forward"]["to"] == [f"sales@{A}"] and not r["mailbox"]["forward"]["keep_copy"], r)
call("PUT", f"/mailboxes/info@{A}/forward", {"to": []}, scope=sa)
c, r = call("GET", f"/domains/{A}", scope=sa)
check("domain has flat limits", c == 200 and r["domain"]["max_mailboxes"] == 2 and r["domain"]["max_quota_mb"] == 300, r)
c, r = call("GET", f"/domains/{A}/dns", scope=sa)
check("dns records carry 'name'", all("name" in x for x in r["records"]), r)
# aliases
c, r = call("POST", f"/domains/{A}/aliases", {"source": f"team@{A}", "destination": f"info@{A}, someone@example.com"}, scope=sa)
check("alias create", c == 201 and r["source"] == f"team@{A}", r)
c, r = call("POST", f"/domains/{A}/aliases", {"local": "team2", "to": [f"info@{A}"]}, scope=sa)
check("max aliases -> 409", c == 409, r)
c, r = call("POST", f"/domains/{A}/aliases", {"local": "x", "to": ["not-an-email"]}, scope=sa)
check("bad destination -> 400", c == 400 and r["error"] == "bad_email", r)
c, r = call("GET", f"/domains/{A}/aliases", scope=sa)
check("alias list shows team + mailbox forward", {a["source"] for a in r["aliases"]} >= {f"team@{A}"}, r)
pm = subprocess.run(["postmap", "-q", f"team@{A}", "proxy:mysql:/etc/postfix/sql/aliases.cf"], capture_output=True, text=True).stdout
check("Postfix sees alias", f"info@{A}" in pm, pm)
check("scope B cannot edit A alias", call("PATCH", f"/aliases/team@{A}", {"to": ["evil@example.com"]}, scope=sb)[0] == 403)
c, r = call("PATCH", f"/aliases/team@{A}", {"to": [f"sales@{A}"], "active": True}, scope=sa)
check("alias update", c == 200, r)
check("alias delete", call("DELETE", f"/aliases/team@{A}", scope=sa)[0] == 200)
# domain admins + SSO
check("scope B cannot create admin in A", call("POST", f"/domains/{A}/admins", {"username": f"evil@{A}"}, scope=sb)[0] == 403)
c, r = call("POST", f"/domains/{A}/admins", {"username": f"admin@{A}", "name": "Client A"}, scope=sa)
check("scoped: create own domain admin", c == 201 and r.get("password"), r)
check("scoped: cannot reset admin password (super only)", call("POST", f"/admins/admin@{A}/password", {}, scope=sa)[0] == 403)
c, r = call("POST", f"/domains/{B}/admins", {"username": f"admin@{B}"})
check("super: create admin B", c == 201, r)
c, r = call("GET", f"/domains/{A}/admins", scope=sa)
check("scoped: list own admins", c == 200 and [x["username"] for x in r["admins"]] == [f"admin@{A}"], r)
check("scope A cannot SSO as admin B", call("POST", "/sso", {"username": f"admin@{B}"}, scope=sa)[0] == 403)
c, r = call("POST", "/sso", {"username": f"admin@{A}"}, scope=sa)
check("scoped SSO ticket issued", c == 200 and "/admin/sso?t=" in r.get("url", ""), r)
url = r.get("url", "")
def web(u):
    o = subprocess.run(["curl", "-sk", "-L", "-c", "/tmp/.apitest-cj", "-b", "/tmp/.apitest-cj", "-A", "onwebs-e2e", "-w", "\n%{url_effective}", "--resolve", f"{WEB}:443:127.0.0.1", u], capture_output=True, text=True).stdout
    body, _, eff = o.rpartition("\n"); return eff, body
subprocess.run(["rm", "-f", "/tmp/.apitest-cj"])
fin, html = web(url)
check("SSO link logs into the domain admin panel", A in html and "/admin/login" not in fin, fin)
subprocess.run(["rm", "-f", "/tmp/.apitest-cj"]); fin2, html2 = web(url)
check("SSO link is single-use", "/admin/login" in fin2, fin2)
# super-only bits
c, r = call("PATCH", f"/domains/{A}", {"max_quota_mb": 100})
check("cannot shrink limit below allocation", c == 409, r)
c, r = call("PATCH", f"/domains/{A}", {"active": False})
check("super: disable domain", c == 200 and r["domain"]["active"] is False, r)
try: m = imaplib.IMAP4_SSL("127.0.0.1", 993, ssl_context=ctx); m.login(f"sales@{A}", "x"); dis = "logged in"
except imaplib.IMAP4.error: dis = "refused"
check("disabled domain refuses logins", dis == "refused")
c, r = call("GET", f"/domains/{A}/log", scope=sa)
check("scoped audit log has api actor", c == 200 and any(x["actor"].startswith("api:e2e-test/e2e") for x in r["log"]), r)
check("wrong confirm refuses delete", call("DELETE", f"/domains/{A}", {"confirm": "nope"})[0] == 400)
check("405 on wrong method", call("PUT", "/domains")[0] == 405)
# cleanup
for d in (A, B):
    c, r = call("DELETE", f"/domains/{d}", {"confirm": d})
    check(f"delete {d}", c == 200, r)
kt = open("/etc/opendkim/KeyTable").read() + open("/etc/opendkim/SigningTable").read()
check("domain delete removed its generated DKIM entries", "apitest-" not in kt and not any(x.startswith("apitest-") for x in os.listdir("/etc/opendkim/keys")), kt)
subprocess.run("rm -rf /var/vmail/.deleted-domain-apitest-* /etc/opendkim/keys/.deleted-apitest-*", shell=True)
subprocess.run(["rm", "-f", "/tmp/.apitest-cj"])
p = sum(1 for _, ok in res if ok); print(f"{p} passed, {len(res)-p} failed")
