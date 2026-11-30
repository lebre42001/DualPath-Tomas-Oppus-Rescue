"""Bounded, loopback-only Laravel HTTP benchmark with disposable synthetic data.

Requires Windows Laragon PHP (CGI + CLI) and nginx. Does not target a public site.
Results characterize this local fixture, not VPS capacity or real camera accuracy.
"""
from __future__ import annotations

import argparse
from concurrent.futures import ThreadPoolExecutor
from html.parser import HTMLParser
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
import http.cookiejar
import json
import math
import os
from pathlib import Path
import secrets
import shutil
import socket
import sqlite3
import subprocess
import threading
import time
import urllib.error
import urllib.parse
import urllib.request

REPO = Path(__file__).resolve().parents[2]
NO_WINDOW = getattr(subprocess, "CREATE_NO_WINDOW", 0)


class FormPage(HTMLParser):
    def __init__(self, body):
        super().__init__()
        self.token = None
        self.feed(body.decode("utf-8", errors="replace"))

    def handle_starttag(self, tag, attributes):
        attrs = dict(attributes)
        if tag == "input" and attrs.get("name") == "_token" and not self.token:
            self.token = attrs.get("value")


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args):
        return None


class Browser:
    def __init__(self, origin):
        self.origin = origin
        self.opener = urllib.request.build_opener(
            urllib.request.ProxyHandler({}),
            urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()), NoRedirect(),
        )

    def request(self, path, data=None, content_type=None, accept="text/html"):
        request = urllib.request.Request(self.origin + path, data=data, headers={
            "Accept": accept, "User-Agent": "AksyRes-loopback-benchmark/1",
            **({"Content-Type": content_type} if content_type else {}),
        })
        started = time.perf_counter()
        try:
            response = self.opener.open(request, timeout=45)
        except urllib.error.HTTPError as error:
            response = error
        with response:
            body = response.read()
            return response.status, body, (time.perf_counter() - started) * 1000


class Stub(BaseHTTPRequestHandler):
    calls = 0
    delay = 0.5
    lock = threading.Lock()

    def do_POST(self):
        self.rfile.read(int(self.headers.get("Content-Length", "0")))
        if self.path != "/predict/text":
            self.send_error(404)
            return
        with self.lock:
            type(self).calls += 1
        time.sleep(self.delay)
        body = json.dumps({
            "severity": "serious", "predicted_label": "serious", "confidence": 0.7,
            "probabilities": {"minor": 0.1, "serious": 0.7, "critical": 0.1, "needs_review": 0.1},
            "responder_review_required": True, "model_name": "SYNTHETIC LATENCY STUB",
            "model_version": "benchmark-only", "status": "complete",
            "summary": "Synthetic timing fixture; not a real model prediction.",
            "deployment_status": "validated",
        }).encode()
        self.send_response(200)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    def log_message(self, *args):
        pass


def free_port(port):
    with socket.socket() as probe:
        probe.bind(("127.0.0.1", port))


def stats(samples):
    times = sorted(item["ms"] for item in samples)
    percentile = lambda fraction: round(times[max(0, math.ceil(len(times) * fraction) - 1)], 2) if times else None
    return {
        "requests": len(samples), "errors": sum(not item["ok"] for item in samples),
        "p50_ms": percentile(0.5), "p95_ms": percentile(0.95), "max_ms": percentile(1),
        "status_counts": {str(code): sum(item["status"] == code for item in samples)
                          for code in sorted({item["status"] for item in samples})},
    }


def multipart(fields, image):
    boundary = "benchmark" + secrets.token_hex(12)
    parts = []
    for key, value in fields.items():
        parts.append(f'--{boundary}\r\nContent-Disposition: form-data; name="{key}"\r\n\r\n{value}\r\n'.encode())
    for key in ("evidence", "selfie"):
        parts += [f'--{boundary}\r\nContent-Disposition: form-data; name="{key}"; filename="synthetic.jpg"\r\nContent-Type: image/jpeg\r\n\r\n'.encode(), image, b"\r\n"]
    parts.append(f"--{boundary}--\r\n".encode())
    return b"".join(parts), "multipart/form-data; boundary=" + boundary


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--app", required=True, type=Path)
    parser.add_argument("--label", required=True, choices=("baseline", "updated"))
    parser.add_argument("--php", default=r"C:\laragon\bin\php\php-8.3.30-Win32-vs16-x64\php.exe", type=Path)
    parser.add_argument("--nginx", default=r"C:\laragon\bin\nginx\nginx-1.28.2\nginx.exe", type=Path)
    parser.add_argument("--seconds", type=int, default=30, choices=range(10, 61))
    args = parser.parse_args()
    app = args.app.resolve()
    if not app.is_relative_to(REPO) or not (app / "artisan").is_file():
        parser.error("Application must be a Laravel working tree inside this Laragon repository.")
    stamp = time.strftime("%Y%m%dT%H%M%S")
    runtime = REPO / "tool/runtime/performance" / (args.label + "-" + stamp + "-" + secrets.token_hex(3))
    runtime.mkdir(parents=True, exist_ok=False)
    if os.name == "nt":
        owner = os.environ.get("USERDOMAIN", ".") + "\\" + os.environ["USERNAME"]
        subprocess.run(["icacls", str(runtime), "/inheritance:r", "/grant:r", owner + ":(OI)(CI)F", "SYSTEM:(OI)(CI)F"], check=True, capture_output=True)
    storage = runtime / "storage"
    for subdir in ("app/private", "app/public", "logs", "framework/views", "framework/sessions", "framework/cache/data", "cache"):
        (storage / subdir).mkdir(parents=True, exist_ok=True)
    env = dict(os.environ, APP_ENV="performance", APP_DEBUG="false", APP_KEY="base64:" + __import__("base64").b64encode(secrets.token_bytes(32)).decode(),
               APP_URL="http://127.0.0.1:8135", DB_CONNECTION="sqlite", DB_DATABASE=str(runtime / "database.sqlite"), DB_URL="",
               SESSION_DRIVER="file", SESSION_COOKIE="aksyres_benchmark", SESSION_SECURE_COOKIE="false", CACHE_STORE="file",
               QUEUE_CONNECTION="database", BROADCAST_CONNECTION="null", MAIL_MAILER="array", ROUTING_SERVICE_ENABLED="false",
               AI_TEXT_MODE="MODEL_ADVISORY", AI_TEXT_ENABLED="true", AI_TEXT_SERVICE_URL="http://127.0.0.1:8235",
               AI_TEXT_ALLOW_EXPERIMENTAL="false", AI_LEARNING_ENABLED="false", LARAVEL_STORAGE_PATH=str(storage),
               APP_CONFIG_CACHE=os.path.relpath(storage / "cache/config.php", app).replace("\\", "/"),
               APP_ROUTES_CACHE=os.path.relpath(storage / "cache/routes.php", app).replace("\\", "/"),
               APP_EVENTS_CACHE=os.path.relpath(storage / "cache/events.php", app).replace("\\", "/"), PHP_FCGI_MAX_REQUESTS="1000")
    ports = (8135, 8235, 9231, 9232, 9233, 9234)
    for port in ports:
        free_port(port)
    logs = []
    processes = []
    stub = None
    try:
        seed = subprocess.run([str(args.php), str(Path(__file__).with_name("seed_fixture.php")), str(app), str(runtime)],
                              env=env, cwd=app, capture_output=True, text=True, timeout=180)
        if seed.returncode:
            (runtime / "fixture-error.private.log").write_text(seed.stdout + seed.stderr)
            raise RuntimeError("Fixture preparation failed; inspect private local log.")
        print(seed.stdout.strip(), flush=True)
        # Precompile both revisions before measurement. Concurrent first-time
        # Blade compilation on Windows cannot atomically replace an open file.
        views = subprocess.run([str(args.php), "artisan", "view:cache"], env=env, cwd=app,
                               capture_output=True, text=True, timeout=120)
        if views.returncode:
            (runtime / "view-error.private.log").write_text(views.stdout + views.stderr)
            raise RuntimeError("Fixture view compilation failed.")
        accounts = json.loads((runtime / "accounts.private.json").read_text())
        stub = ThreadingHTTPServer(("127.0.0.1", 8235), Stub)
        threading.Thread(target=stub.serve_forever, daemon=True).start()
        for port in ports[2:]:
            log = (runtime / f"php-{port}.private.log").open("wb")
            logs.append(log)
            # Windows cannot replace a PHP file another CGI process has open.
            # Separate template caches avoid that host-only rename race.
            views = storage / f"framework/views-{port}"
            shutil.copytree(storage / "framework/views", views)
            worker_env = dict(env, VIEW_COMPILED_PATH=str(views),
                              APP_CONFIG_CACHE=os.path.relpath(storage / f"cache/config-{port}.php", app).replace("\\", "/"))
            cached = subprocess.run([str(args.php), "artisan", "config:cache"], env=worker_env, cwd=app,
                                    capture_output=True, text=True, timeout=60)
            if cached.returncode:
                (runtime / "config-error.private.log").write_text(cached.stdout + cached.stderr)
                raise RuntimeError("Fixture configuration caching failed.")
            processes.append(subprocess.Popen([str(args.php.with_name("php-cgi.exe")), "-d", "cgi.force_redirect=0", "-d", "cgi.fix_pathinfo=0",
                                               "-d", "variables_order=EGPCS", "-d", "opcache.enable=1", "-b", f"127.0.0.1:{port}"],
                                              env=worker_env, cwd=app, stdout=log, stderr=log, creationflags=NO_WINDOW))
        public = (app / "public").as_posix()
        config = f'''daemon off;
master_process off;
pid "{(runtime / 'nginx.pid').as_posix()}";
error_log "{(runtime / 'nginx.private.log').as_posix()}" warn;
events {{ worker_connections 512; }}
http {{
    access_log off;
    client_body_temp_path "{runtime.as_posix()}/body";
    fastcgi_temp_path "{runtime.as_posix()}/fastcgi";
    upstream php_benchmark {{ least_conn; {''.join('server 127.0.0.1:' + str(p) + ';' for p in ports[2:])} }}
    server {{
        listen 127.0.0.1:8135;
        server_name localhost;
        root "{public}";
        client_max_body_size 25m;
        location / {{ try_files $uri $uri/ /index.php?$query_string; }}
        location = /index.php {{
            fastcgi_pass php_benchmark;
            fastcgi_read_timeout 60s;
            fastcgi_param SCRIPT_FILENAME "{public}/index.php";
            fastcgi_param REQUEST_METHOD $request_method;
            fastcgi_param QUERY_STRING $query_string;
            fastcgi_param CONTENT_TYPE $content_type;
            fastcgi_param CONTENT_LENGTH $content_length;
            fastcgi_param SCRIPT_NAME /index.php;
            fastcgi_param REQUEST_URI $request_uri;
            fastcgi_param DOCUMENT_URI $document_uri;
            fastcgi_param DOCUMENT_ROOT "{public}";
            fastcgi_param SERVER_PROTOCOL $server_protocol;
            fastcgi_param GATEWAY_INTERFACE CGI/1.1;
            fastcgi_param SERVER_SOFTWARE nginx;
            fastcgi_param REMOTE_ADDR $remote_addr;
            fastcgi_param REMOTE_PORT $remote_port;
            fastcgi_param SERVER_ADDR $server_addr;
            fastcgi_param SERVER_PORT $server_port;
            fastcgi_param SERVER_NAME $server_name;
            fastcgi_param REDIRECT_STATUS 200;
        }}
        location ~ \\.php$ {{ return 404; }}
    }}
}}'''
        (runtime / "nginx.conf").write_text(config)
        (runtime / "body").mkdir()
        (runtime / "fastcgi").mkdir()
        (runtime / "logs").mkdir()
        (runtime / "temp").mkdir()
        log = (runtime / "nginx-output.private.log").open("wb")
        logs.append(log)
        processes.append(subprocess.Popen([str(args.nginx), "-p", runtime.as_posix() + "/", "-c", "nginx.conf"],
                                          env=env, cwd=runtime, stdout=log, stderr=log, creationflags=NO_WINDOW))
        for attempt in range(30):
            if processes[-1].poll() is not None:
                raise RuntimeError("Isolated nginx could not start; inspect private local log.")
            try:
                with socket.create_connection(("127.0.0.1", 8135), timeout=0.2):
                    break
            except OSError:
                time.sleep(0.2)
        else:
            raise RuntimeError("Isolated nginx did not become ready.")
        origin = "http://127.0.0.1:8135"

        def sign_in(account):
            browser = Browser(origin)
            login_path = "/admin/login" if account["role"] == "admin" else "/login"
            status, body, _ = browser.request(login_path)
            token = FormPage(body).token
            if status != 200 or not token:
                (runtime / "login-error.private.log").write_bytes(body)
                raise RuntimeError("Fixture login page failed.")
            status, _, _ = browser.request(login_path, urllib.parse.urlencode({"_token": token, "identity": account["email"], "password": account["password"]}).encode(), "application/x-www-form-urlencoded")
            if status != 302:
                raise RuntimeError("Fixture login failed.")
            return browser, account

        with ThreadPoolExecutor(max_workers=8) as executor:
            users = list(executor.map(sign_in, accounts))
        print("Authenticated 55 independent synthetic sessions; starting bounded read workload.", flush=True)
        start = threading.Event()
        deadline = [0.0]
        results = []
        results_lock = threading.Lock()

        def browsing(user):
            browser, account = user
            paths = (["/reports", "/lora-reports", "/monitoring/reports/feed?after=600", "/admin/dashboard"]
                     if account["role"] == "admin" else ["/reports/create", "/reports/civilian-collection?scope=all&page=1"])
            start.wait()
            index = 0
            while time.perf_counter() < deadline[0]:
                path = paths[index % len(paths)]
                try:
                    code, _, elapsed = browser.request(path, accept="application/json" if "collection" in path or "/feed" in path else "text/html")
                except (OSError, TimeoutError):
                    code, elapsed = 0, 45000.0
                with results_lock:
                    results.append({"role": account["role"], "path": path.split("?")[0], "status": code, "ms": elapsed, "ok": code == 200})
                index += 1
                time.sleep(1.0 if account["role"] == "civilian" else 2.0)

        with ThreadPoolExecutor(max_workers=55) as executor:
            futures = [executor.submit(browsing, user) for user in users]
            deadline[0] = time.perf_counter() + args.seconds
            start.set()
            for future in futures:
                future.result()
        print("Read workload finished; checking five guarded fixture submissions.", flush=True)
        submissions = []
        image = (runtime / "synthetic-scene.jpg").read_bytes()
        intake_users = [user for user in users if user[1]["role"] == "civilian"][:5]
        before_calls = Stub.calls
        for browser, account in intake_users:
            status, body, _ = browser.request("/reports/create")
            if status != 200:
                raise RuntimeError("Fixture report form failed.")
            fields = {"_token": FormPage(body).token, "description": "SYNTHETIC benchmark collision fixture. No real emergency.",
                      "location_text": "LOCAL BENCHMARK ONLY", "latitude": "10.1", "longitude": "124.1",
                      "incident_type": "Road Accident", "submission_id": account["submission_id"], "liveness_proof": account["proof"]}
            data, content_type = multipart(fields, image)
            code, body, elapsed = browser.request("/reports", data, content_type, accept="application/json")
            accepted = code in (200, 201) and json.loads(body).get("received") is True
            submissions.append({"status": code, "ms": elapsed, "ok": accepted})
            if not accepted:
                (runtime / "intake-error.private.log").write_bytes(body)
        ai_calls_before_worker = Stub.calls - before_calls
        database = sqlite3.connect(runtime / "database.sqlite")
        jobs_before_worker = database.execute("select count(*) from jobs").fetchone()[0]
        created = database.execute("select count(*) from incident_reports").fetchone()[0] - 600
        if args.label == "updated" and jobs_before_worker:
            worker = subprocess.run([str(args.php), "artisan", "queue:work", "database", "--queue=ai-text", "--stop-when-empty", "--sleep=1", "--tries=3", "--timeout=20"],
                                    cwd=app, env=env, capture_output=True, text=True, timeout=120)
            (runtime / "worker.private.log").write_text(worker.stdout + worker.stderr)
            if worker.returncode:
                raise RuntimeError("Fixture queue worker failed.")
        remaining_jobs = database.execute("select count(*) from jobs").fetchone()[0]
        completed = database.execute("select count(*) from incident_reports where ai_status='complete'").fetchone()[0]
        database.close()
        result = {
            "label": args.label, "generated_at_utc": time.strftime("%Y-%m-%dT%H:%M:%SZ", time.gmtime()),
            "environment": "Windows Laragon nginx, four php-cgi workers, cached config and Blade, disposable SQLite WAL, loopback only",
            "users": {"admins": 5, "civilians": 50}, "workload_seconds": args.seconds,
            "read_workload": stats(results),
            "by_role": {role: stats([s for s in results if s["role"] == role]) for role in ("admin", "civilian")},
            "by_endpoint": {path: stats([s for s in results if s["path"] == path]) for path in sorted({s["path"] for s in results})},
            "five_fixture_submissions": stats(submissions), "new_reports": created,
            "ai_stub_delay_ms": Stub.delay * 1000, "ai_calls_before_queue_worker": ai_calls_before_worker,
            "jobs_before_worker": jobs_before_worker, "jobs_remaining": remaining_jobs, "ai_completed_reports": completed,
            "limits": ["Not a KVM 2 capacity test; local Windows/SQLite differs from Linux/MariaDB.",
                       "Synthetic preverified proof fixtures; does not measure camera recognition or spoof resistance.",
                       "AI is a fixed-latency stub, not model inference; no real reports or notifications were sent.",
                       "HTTP client simulation does not execute browser rendering or JavaScript polling.",
                       "No production CPU/RAM measurements or maximum supported user count were established."],
        }
        (runtime / "result.json").write_text(json.dumps(result, indent=2) + "\n")
        print(json.dumps(result, indent=2), flush=True)
        print("Private fixture runtime: " + str(runtime), flush=True)
        return 0 if not result["read_workload"]["errors"] and not result["five_fixture_submissions"]["errors"] and created == 5 and remaining_jobs == 0 and completed == 5 else 1
    finally:
        if stub:
            stub.shutdown()
            stub.server_close()
        for process in reversed(processes):
            if process.poll() is None:
                process.terminate()
        for process in processes:
            try:
                process.wait(timeout=5)
            except subprocess.TimeoutExpired:
                process.kill()
        for log in logs:
            log.close()


if __name__ == "__main__":
    raise SystemExit(main())
