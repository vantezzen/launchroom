"""Dev-only replay server for the hosted import sources (Heroku, Vercel, Fly,
Netlify, Render): answers each platform's API from the fixtures the reader
contract tests use (dashboard/tests/Fixtures/imports/<kind>/manifest.json),
so imports run end to end in dev without live accounts.

GET /<kind>/<path>?<query> answers the manifest entry with the same method,
path and query (order and encoding don't matter, as in
tests/Support/RecordedSource.php), with the entry's status and headers.
Unknown requests answer 404 and are logged. A request without a bearer
token, or with the token `wrong-token`, answers 401.

Database hosts in the answers are rewritten to the dev replay database
(rewrites.json {"from": "to"}, `{db}` is the address of REPLAY_DB_HOST,
resolved at start: nested containers on the fake servers can't resolve dev
network names), so the copies really run.
GET /files/<name> serves dump files from REPLAY_FILES (Heroku's
`pg:backups:url` links point there).

Python stdlib only; runs in the pinned python image, read-only mounts.
"""

import json
import os
import socket
import sys
import time
import urllib.parse
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

FIXTURES = os.environ.get("REPLAY_FIXTURES", "/fixtures")
FILES = os.environ.get("REPLAY_FILES", "/files")
KINDS = ("heroku", "vercel", "netlify", "render", "fly", "supabase")


def database_address():
    host = os.environ.get("REPLAY_DB_HOST", "launchroom-dev-src-replay-db")
    for _ in range(60):
        try:
            return socket.gethostbyname(host)
        except OSError:
            time.sleep(1)
    raise SystemExit("can't resolve " + host)


def supabase_address():
    """The dev "cloud" Supabase database (supabase-db), when it runs."""
    host = os.environ.get("REPLAY_SUPABASE_HOST", "launchroom-dev-src-supabase-db")
    try:
        return socket.gethostbyname(host)
    except OSError:
        return None


def load_rewrites():
    """{db} now; {supabase} once the optional dev Supabase database runs
    (`make up-import-supabase`), looked up again until it does."""
    path = os.path.join(os.path.dirname(os.path.abspath(__file__)), "rewrites.json")
    with open(path, encoding="utf-8") as handle:
        table = json.load(handle)
    address = database_address()
    supabase = supabase_address()
    rewrites = {}
    for old, new in table.items():
        if old.startswith("//") or ("{supabase}" in new and supabase is None):
            continue
        rewrites[old] = new.replace("{db}", address).replace("{supabase}", supabase or "")
    return rewrites, supabase is not None


REWRITES, SUPABASE_RESOLVED = load_rewrites()


def split(target):
    path, _, query = target.partition("?")
    pairs = {}
    for pair in query.split("&") if query else []:
        name, _, value = pair.partition("=")
        pairs[urllib.parse.unquote_plus(name)] = urllib.parse.unquote_plus(value)
    return urllib.parse.unquote(path), sorted(pairs.items())


def load(kind):
    with open(os.path.join(FIXTURES, kind, "manifest.json"), encoding="utf-8") as handle:
        entries = json.load(handle)
    table = {}
    for entry in entries:
        path, query = split(entry["path"])
        table[(entry["method"], path, tuple(query))] = entry
    return table


MANIFESTS = {kind: load(kind) for kind in KINDS}


def rewrite(body):
    global REWRITES, SUPABASE_RESOLVED
    if not SUPABASE_RESOLVED:
        REWRITES, SUPABASE_RESOLVED = load_rewrites()
    for old, new in REWRITES.items():
        body = body.replace(old, new)
    return body


class Handler(BaseHTTPRequestHandler):
    server_version = "launchroom-dev-replay/1"

    def log_message(self, fmt, *args):
        sys.stderr.write("%s %s\n" % (self.address_string(), fmt % args))

    def send(self, status, body, headers=None, content_type="application/json"):
        data = body.encode("utf-8") if isinstance(body, str) else body
        self.send_response(status)
        self.send_header("Content-Type", content_type)
        self.send_header("Content-Length", str(len(data)))
        for name, value in (headers or {}).items():
            self.send_header(name, str(value))
        self.end_headers()
        self.wfile.write(data)

    def do_POST(self):
        # Supabase's documented POSTs that read (read-only SQL, the temporary
        # login role): answered by method and path, the body is read and ignored.
        length = int(self.headers.get("Content-Length") or 0)
        if length:
            self.rfile.read(min(length, 1 << 20))
        return self.answer("POST")

    def do_GET(self):
        return self.answer("GET")

    def answer(self, method):
        parts = self.path.split("/", 2)
        if self.path == "/health":
            return self.send(200, '{"ok":true}')
        if len(parts) == 3 and parts[1] == "files":
            return self.file(parts[2])
        if len(parts) < 3 or parts[1] not in MANIFESTS:
            return self.send(404, '{"error":"unknown source"}')

        token = self.headers.get("Authorization", "")
        if not token.startswith("Bearer ") or token == "Bearer wrong-token":
            return self.send(401, '{"id":"unauthorized","message":"Invalid credentials provided."}')

        kind = parts[1]
        path, query = split("/" + parts[2])
        entry = MANIFESTS[kind].get((method, path, tuple(query)))
        if entry is None:
            sys.stderr.write("unmatched %s %s %s\n" % (kind, path, query))
            return self.send(404, '{"id":"not_found","message":"Not found."}')

        with open(os.path.join(FIXTURES, kind, entry["file"]), encoding="utf-8") as handle:
            body = rewrite(handle.read())
        content_type = "text/plain" if entry["file"].endswith(".txt") else "application/json"
        return self.send(entry.get("status", 200), body, entry.get("headers") or {}, content_type)

    def file(self, name):
        name = os.path.basename(urllib.parse.unquote(name.split("?", 1)[0]))
        path = os.path.join(FILES, name)
        if not name or not os.path.isfile(path):
            return self.send(404, '{"error":"no such file"}')
        with open(path, "rb") as handle:
            data = handle.read()
        return self.send(200, data, content_type="application/octet-stream")


if __name__ == "__main__":
    port = int(os.environ.get("REPLAY_PORT", "8080"))
    sys.stderr.write("replaying %s on :%d, %d rewrites\n" % (", ".join(KINDS), port, len(REWRITES)))
    ThreadingHTTPServer(("0.0.0.0", port), Handler).serve_forever()
