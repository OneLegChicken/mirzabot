"""Exercise the actual panel login, role check and logout with an isolated SQLite fixture."""
import http.client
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
    initial = cookie
    token = re.search(r'name="_csrf" value="([a-f0-9]+)"', body)[1]
    form = {"username": "fixture", "password": password, "_csrf": token}
    assert visit("login.php", form)[0] == 302 and cookie != initial
    authenticated = cookie
    status, _, next_token = visit("protected.php")
    assert status == 200 and re.fullmatch("[a-f0-9]{64}", next_token) and next_token != token
    assert visit("logout.php")[0] == 302 and cookie != authenticated
    assert visit("protected.php")[0] == 302
    print("Admin session lifecycle passed")


with tempfile.TemporaryDirectory() as directory:
    work = Path(directory)
    for name in ["panel/login.php", "panel/logout.php", "panel/inc/auth.php", "panel/inc/config.php",
                 "panel/inc/icons.php", "panel/inc/helpers.php", "panel/inc/db.php", "panel/inc/lang_menu.php",
                 "lang/fa.php", "legal.php", "function.php", "payment_delivery.php", "telegram_webhook.php"]:
        (work / name).parent.mkdir(exist_ok=True, parents=True)
        shutil.copyfile(root / name, work / name)
    (work / "vendor").mkdir()
    (work / "vendor/autoload.php").touch()
    (work / "config.php").write_text("""<?php
$pdo = new PDO('sqlite::memory:');
$pdo->exec('CREATE TABLE admin (id_admin INT, username TEXT, password TEXT, rule TEXT);
 CREATE TABLE user (id INT, lang TEXT); CREATE TABLE config (scope TEXT, name TEXT, value TEXT)');
$pdo->prepare("INSERT INTO admin VALUES (1,'fixture',?,'administrator')")
    ->execute([password_hash(getenv('FIXTURE_PASSWORD'), PASSWORD_BCRYPT)]);
""")
    (work / "panel/protected.php").write_text(
        "<?php require 'inc/config.php'; require_auth(); echo csrf_token();")
    with socket.socket() as sock:
        sock.bind(("127.0.0.1", 0))
        port = sock.getsockname()[1]
    env = dict(os.environ, FIXTURE_PASSWORD=secrets.token_hex(18))
    server = subprocess.Popen(["php", "-d", "session.save_path=.", "-d",
                               "sys_temp_dir=.", "-S", f"127.0.0.1:{port}"],
                              cwd=work, env=env)
    try:
        for attempt in range(50):
            try:
                with socket.create_connection(("127.0.0.1", port), timeout=1):
                    break
            except OSError:
                time.sleep(0.1)
        exercise(port, env["FIXTURE_PASSWORD"])
    finally:
        server.terminate()
        server.wait(timeout=10)
