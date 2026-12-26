"""Exercise the actual panel login, role check and logout with an isolated SQLite fixture."""
import base64
from contextlib import closing
import hmac
import http.client
import json
import sqlite3
import os
import re
import secrets
import shutil
import socket
import subprocess
import tempfile
import time
from pathlib import Path
from urllib.parse import urlencode

if not __debug__:
    raise RuntimeError("Run with Python assertions enabled")
root = Path(__file__).resolve().parents[2]


def otp(key, offset=0):
    step = (int(time.time()) // 30 + offset).to_bytes(8, "big")
    mac = hmac.digest(base64.b32decode(key), step, "sha1")
    index = mac[-1] & 15
    value = int.from_bytes(mac[index:index + 4], "big") & 0x7fffffff
    return f"{value % 1000000:06d}"


def exercise(port, password):
    cookie = ""

    def visit(path, form=None):
        nonlocal cookie
        connection = http.client.HTTPConnection("127.0.0.1", port, timeout=5)
        connection.request("POST" if form else "GET", "/panel/" + path,
                           urlencode(form, doseq=True) if form else None,
                           {"Cookie": cookie, "Content-Type": "application/x-www-form-urlencoded"})
        response = connection.getresponse()
        for header in response.headers.get_all("Set-Cookie", []):
            if header.startswith("PHPSESSID="):
                cookie = header.split(";")[0]
        body = response.read().decode()
        connection.close()
        return response.status, response.headers, body

    status, headers, body = visit("login.php")
    assert status == 200 and cookie and "httponly" in headers["Set-Cookie"].lower()
    assert "samesite=lax" in headers["Set-Cookie"].lower()
    assert "no-store" in headers["Cache-Control"]
    assert headers["X-Frame-Options"] == "DENY"
    policy = headers["Content-Security-Policy"]
    assert "frame-ancestors 'none'" in policy and "script-src-attr 'none'" in policy
    assert "nonce-" + re.search('nonce="([^"]+)"', body)[1] in policy
    initial = cookie
    token = re.search(r'name="_csrf" value="([a-f0-9]+)"', body)[1]
    form = {"username": "fixture", "password": password, "_csrf": token}
    assert visit("login.php", form)[0] == 302 and cookie != initial
    authenticated = cookie
    status, _, next_token = visit("protected.php")
    assert status == 200 and re.fullmatch("[a-f0-9]{64}", next_token) and next_token != token
    status, _, overview = visit("index.php")
    assert status == 200 and 'class="metric-switch"' in overview and 'user.php?id=99' in overview
    series = json.loads(visit("index.php?ajax=1&range=week")[2])
    assert len(series) == 4 and len(series[0]["points"]) == 7 and series[0]["total"] == "25,000"
    dashboard = "settings.php?tab=dashboard&lang=en"
    status, _, page = visit(dashboard)
    assert status == 200 and 'value="classic" checked' in page
    switch = dict(action="dashboard_mode", current_password=password, mode="choice")
    assert visit(dashboard, dict(switch, _csrf="bad"))[0] == 403
    assert visit(dashboard, dict(switch, _csrf=next_token))[0] == 302
    assert 'value="choice" checked' in visit(dashboard)[2]
    backups = "settings.php?tab=backups&lang=en"
    status, _, page = visit(backups)
    assert status == 200 and 'id="verify-key"' in page and 'age --decrypt' in page
    assert 'No run recorded' in page
    controls = visit("settings.php?tab=receipts&lang=en")[2]
    for field in ['receipt_policy','day_amount','exposure','trusted_cap','wallet','ocr','similarity','burst']:
        assert f'"{field}"' in controls, field
    assert 'id="verify-key"' not in page.split('id="backup-form"', 1)[1].split('</form>', 1)[0]
    for state, expected in [("failed", "Database backup failed"), ("partial", "Some agent backups failed"),
                            ("delivered", "Delivered to Telegram"), ("invalid", "No run recorded")]:
        with closing(sqlite3.connect(work / "fixture.db")) as db, db:
            db.execute("DELETE FROM config WHERE scope='backup' AND name='delivery'")
            db.execute("INSERT INTO config VALUES ('backup','delivery',?)",
                       (json.dumps({"state": state, "time": 1700000000}),))
        page = visit(backups)[2]
        assert expected in page and (("2023-11-14 22:13:20 UTC" in page) == (state != "invalid"))
    assert visit(backups, {"action": "save_backup_recipient", "recipient": "invalid"})[0] == 403
    directory = "users.php?q=sky&sort=rich&status=active"
    listing = visit(directory)[2]
    assert 'class="customer-control"' in listing and 'user.php?id=99&amp;q=sky' in listing
    profile = visit("user.php?id=99&q=sky&sort=rich")[2]
    assert 'id="paneActivity"' in profile and 'class="activity-row"' in profile
    assert 'class="customer-control"' in profile and 'id="addModal"' in profile
    assert 'href="users.php?q=sky&amp;sort=rich"' in profile
    assert visit("user_action.php")[0] == 405
    moderation = {"id": 99, "action": "block", "q": "sky", "sort": "rich"}
    assert visit("user_action.php", moderation)[0] == 403
    moderation["_csrf"] = next_token
    status, response, _ = visit("user_action.php", moderation)
    assert status == 302 and response["Location"] == "users.php?q=sky&sort=rich"
    assert 'class="customer-control"' not in visit(directory)[2]
    assert visit("user_action.php", dict(moderation, action="unblock"))[0] == 302
    assert visit("logout.php")[0] == 405
    assert visit("logout.php", {"_csrf": "bad"})[0] == 403
    assert visit("logout.php", {"_csrf": next_token})[0] == 302 and cookie != authenticated
    assert visit("protected.php")[0] == 302

    def login(code="", expected=302):
        nonlocal cookie
        cookie = ""
        page = visit("login.php")[2]
        form["_csrf"] = re.search(r'name="_csrf" value="([a-f0-9]+)"', page)[1]
        assert visit("login.php", dict(form, code=code))[0] == expected
        return cookie

    settings = "settings.php?tab=security"

    def action(name, **args):
        token = visit("protected.php")[2]
        return visit(settings, dict(_csrf=token, action=name, current_password=password, **args))[0]

    first = login()
    with closing(sqlite3.connect(work / "fixture.db")) as db, db:
        db.execute("""INSERT INTO payment_report (id,receipt_origin,Payment_Method,receipt_review,receipt_auto_at,
            id_user,payment_Status,price,at_updated,fulfillment_status,receipt_credit)
            VALUES (5,'auto','cart to cart','pending',1700000900,99,'paid',1000,'2023/11/14 22:13:20','fulfilled',0)""")
        db.execute("""INSERT INTO payment_report (id,receipt_origin,Payment_Method,receipt_risk,id_user,payment_Status,price,at_updated,receipt_credit)
            VALUES (6,'hold','cart to cart','reference',99,'waiting',1000,'2026/01/01 12:00:00',0)""")
    flags = visit("settings.php?tab=receipts&state=flagged&lang=en")[2]
    assert 'receipt.php?id=6' in flags and 'Repeated reference' in flags and 'name="decision"' not in flags
    assert 'receipt.php?id=5' in visit("settings.php?tab=receipts")[2]
    assert action("receipt_action", receipt="5", decision="verify", confirm="1") == 302
    assert 'receipt.php?id=5' in visit("settings.php?tab=receipts&state=verified")[2]
    second = login()
    status, _, page = visit(settings)
    assert status == 200 and 'value="others"' in page
    sid = re.search(r'name="sid" value="([a-f0-9]+)"', page)[1]
    assert action("revoke", sid=sid) == 302
    cookie = first
    assert visit("protected.php")[0] == 302
    cookie = second
    assert action("start") == 302
    page = visit(settings)[2]
    key = re.search(r'id="setup-key"[^>]*>([A-Z2-7]+)', page)[1]
    recovery = re.search(r'id="recovery-key"[^>]*>([0-9a-f]{32})', page)[1]
    assert action("enable", saved="1", code=otp(key, -1)) == 302
    assert visit("protected.php")[0] == 302
    login(expected=200)
    login("invalid", expected=200)
    code = otp(key)
    active = login(code)
    login(code, expected=200)
    cookie = active
    assert action("permissions", admin_id="2", **{"grants[]": "records"}) == 302
    with closing(sqlite3.connect(work / "fixture.db")) as db:
        assert not db.execute("SELECT 1 FROM panel_permissions").fetchone()
    login(recovery)
    assert 'value="start"' in visit(settings)[2]
    cookie = active
    assert visit("protected.php")[0] == 302
    for field in ("seen", "issued"):
        login()
        with closing(sqlite3.connect(work / "fixture.db")) as db, db:
            db.execute(f"UPDATE panel_sessions SET {field}=0")
        assert visit("protected.php")[0] == 302
    login()
    assert action("start") == 302
    page = visit(settings)[2]
    key = re.search(r'id="setup-key"[^>]*>([A-Z2-7]+)', page)[1]
    assert action("enable", saved="1", code=otp(key, -1)) == 302
    login(recovery, expected=200)
    login(otp(key))
    assert action("disable", code=otp(key, 1)) == 302
    login()
    assert 'value="start"' in visit(settings)[2]
    previous = cookie
    current = login()
    assert action("others") == 302
    cookie = previous
    assert visit("protected.php")[0] == 302
    cookie = current
    assert visit("protected.php")[0] == 200
    updated = secrets.token_hex(18)
    assert action("change_password", new_password=updated, confirm_password=updated) == 302
    assert visit("protected.php")[0] == 302
    login(expected=200)
    form["password"] = updated
    login()
    owner_cookie = cookie
    access = "settings.php?tab=permissions"
    audit = "settings.php?tab=audit"
    assert 'value="credit"' in visit(access)[2]
    assert visit(audit)[0] == 200
    form.update(username="staff", password=password)
    staff_cookie = login()
    assert visit(settings)[0] == 200
    for route in [access, audit, "settings.php?tab=dashboard", "settings.php?tab=receipts", "receipt.php?id=1", "settings.php?tab=backups", "settings.php?tab=system",
                  "users.php", "product.php", "bottext.php", "user_action.php", "index.php"]:
        assert visit(route)[0] == 403, route
    assert action("save_backup_recipient", recipient="invalid") == 403
    assert action("receipt_action", receipt_id="1") == 403
    assert action("permissions", admin_id="2") == 403

    def grant(grants, target="2", secret=updated):
        nonlocal cookie
        cookie = owner_cookie
        data = {"action": "permissions", "current_password": secret, "admin_id": target,
                "_csrf": visit("protected.php")[2], "grants[]": grants}
        response = visit(access, data)
        return response[0]

    assert grant(["owner"]) == 400
    assert grant(["records"], target="1") == 403
    assert grant(["records"], secret="wrong") == 302
    cookie = staff_cookie
    assert visit("index.php")[0] == 403
    assert grant(["records"]) == 302
    cookie = staff_cookie
    assert visit(settings)[0] == 302
    login()
    def credit():
        return visit("user.php?id=99", {"action": "add_balance", "amount": "1500",
                                         "_csrf": visit("protected.php")[2]})[0]
    assert credit() == 403
    read_only_profile = visit("user.php?id=99")[2]
    assert 'id="paneActivity"' in read_only_profile and 'id="addModal"' not in read_only_profile
    assert 'class="customer-control"' not in read_only_profile
    assert 'class="customer-control"' not in visit("users.php")[2]
    assert visit("user_action.php", moderation)[0] == 403
    assert grant(["records", "credit"]) == 302
    login()
    assert credit() == 302
    assert visit(audit)[0] == 403
    assert grant([]) == 302
    assert "customer.credit" in visit(audit + "&actor=2&result=success")[2]
    assert "customer.credit" not in visit(audit + "&actor=1")[2]
    with closing(sqlite3.connect(work / "fixture.db")) as db:
        assert db.execute("SELECT Balance FROM user WHERE id=99").fetchone()[0] == 1500
        events = db.execute("SELECT * FROM panel_audit").fetchall()
        assert not db.execute("SELECT 1 FROM panel_permissions").fetchone()
        assert not db.execute("SELECT 1 FROM panel_sessions WHERE owner_id='2'").fetchone()
        assert all(value not in repr(events) for value in [password, updated, key, recovery, owner_cookie])
        assert {"login", "logout", "permissions.change", "access.credit", "2fa.enable",
                "2fa.recovery", "session.revoke", "password.change"} <= {row[3] for row in events}
    print("Delegated access, owner isolation, revocation and audit filtering passed")
    print("Headers, revocation, expiry, 2FA and recovery passed")
    print("Admin session lifecycle passed")


with tempfile.TemporaryDirectory() as directory:
    work = Path(directory)
    shutil.copytree(root / "backend", work / "backend")
    shutil.copytree(root / "panel", work / "panel")
    for name in ["lang/fa.php", "lang/en.php", "lang/ru.php", "lang/zh.php", "legal.php", "backup_support.php", "function.php", "payment_delivery.php", "telegram_webhook.php"]:
        (work / name).parent.mkdir(exist_ok=True, parents=True)
        shutil.copyfile(root / name, work / name)
    (work / "vendor").mkdir()
    (work / "vendor/autoload.php").touch()
    (work / "config.php").write_text("""<?php
$APIKEY = getenv('FIXTURE_KEY');
$adminnumber = '1';
$first = !file_exists(__DIR__ . '/fixture.db');
$pdo = new PDO('sqlite:' . __DIR__ . '/fixture.db');
if ($first) {
$pdo->exec('CREATE TABLE admin (id_admin INT, username TEXT, password TEXT, rule TEXT);
 CREATE TABLE user (id INT, lang TEXT, Balance INT, register INT, username TEXT, namecustom TEXT,
     number TEXT, agent TEXT, User_Status TEXT, affiliates INT, score INT);
 CREATE TABLE invoice (id_user INT, Status TEXT, name_product TEXT, price_product INT, time_sell INT);
 CREATE TABLE payment_report (id INT, receipt_scan TEXT, receipt_risk TEXT, receipt_ref TEXT, receipt_hash TEXT, receipt_origin TEXT, Payment_Method TEXT, receipt_review TEXT, receipt_auto_at INT,
    fulfillment_status TEXT, fee_amount INT, gross_amount INT, receipt_credit INT, at_updated TEXT, delivery_order_amount INT,
    delivery_updated_at INT, order_type TEXT, receipt_blocked INT, receipt_suspended INT, receipt_reversed INT, id_user INT, payment_Status TEXT, price INT, time TEXT);
 CREATE TABLE digipay_verified_transaction (payment_id INT);
 INSERT INTO user (id, Balance) VALUES (99, 0); CREATE TABLE config (scope TEXT, name TEXT, value TEXT)');
$pdo->exec("UPDATE user SET username='sky', User_Status='active', agent='f' WHERE id=99");
$pdo->exec("INSERT INTO invoice VALUES (99,'active','Monthly',25000," . time() . ")");
$pdo->prepare("INSERT INTO admin VALUES (2,'staff',?,'administrator')")
    ->execute([password_hash(getenv('FIXTURE_PASSWORD'), PASSWORD_BCRYPT, ["cost"=>4])]);
$pdo->prepare("INSERT INTO admin VALUES (1,'fixture',?,'administrator')")
    ->execute([password_hash(getenv('FIXTURE_PASSWORD'), PASSWORD_BCRYPT, ["cost"=>4])]);
}
""")
    (work / "panel/protected.php").write_text(
        "<?php require 'inc/config.php'; require_auth('self'); echo csrf_token();")
    with socket.socket() as sock:
        sock.bind(("127.0.0.1", 0))
        port = sock.getsockname()[1]
    env = dict(os.environ, MIRZA_PANEL_2FA_KEY=secrets.token_hex(32), FIXTURE_PASSWORD=secrets.token_hex(18), FIXTURE_KEY=secrets.token_hex(32))
    server_log = tempfile.TemporaryFile()
    server = subprocess.Popen(["php", "-d", "session.save_path=.", "-d",
                               "sys_temp_dir=.", "-S", f"127.0.0.1:{port}"],
                              cwd=work, env=env, stderr=server_log)
    try:
        for attempt in range(50):
            try:
                with socket.create_connection(("127.0.0.1", port), timeout=1):
                    break
            except OSError:
                time.sleep(0.1)
        exercise(port, env["FIXTURE_PASSWORD"])
    except Exception:
        server_log.seek(0)
        print(server_log.read().decode(errors="replace")[-1800:])
        raise
    finally:
        server.terminate()
        server.wait(timeout=10)
        server_log.close()
