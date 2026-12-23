"""Exercise the actual panel login, role check and logout with an isolated SQLite fixture."""
import base64
from contextlib import closing
import hmac
import http.client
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
                           urlencode(form) if form else None,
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
    print("Headers, revocation, expiry, 2FA and recovery passed")
    print("Admin session lifecycle passed")


with tempfile.TemporaryDirectory() as directory:
    work = Path(directory)
    shutil.copytree(root / "panel", work / "panel")
    for name in ["lang/fa.php", "legal.php", "function.php", "payment_delivery.php", "telegram_webhook.php"]:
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
 CREATE TABLE user (id INT, lang TEXT); CREATE TABLE config (scope TEXT, name TEXT, value TEXT)');
$pdo->prepare("INSERT INTO admin VALUES (1,'fixture',?,'administrator')")
    ->execute([password_hash(getenv('FIXTURE_PASSWORD'), PASSWORD_BCRYPT, ["cost"=>4])]);
}
""")
    (work / "panel/protected.php").write_text(
        "<?php require 'inc/config.php'; require_auth(); echo csrf_token();")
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
