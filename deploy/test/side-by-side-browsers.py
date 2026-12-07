# Proof V3 (docs/notes/2026-12-imports/phase3/p3h-design.md §7), run by
# deploy/test/e2e-side-by-side.sh: sign in to a side-by-side install through
# its loopback port (what an SSH tunnel gives the browser) in Chromium,
# Firefox and WebKit (Safari's engine). The session and XSRF cookies are
# Secure; browsers must keep them on http://localhost for the sign-in to
# hold. Prints one line per browser and exits non-zero when one fails.
#
#   E2E_URL=http://localhost:8000 E2E_EMAIL=… E2E_PASSWORD=… python3 side-by-side-browsers.py
import os
import sys

from playwright.sync_api import sync_playwright

url = os.environ.get("E2E_URL", "http://localhost:8000")
email = os.environ["E2E_EMAIL"]
password = os.environ["E2E_PASSWORD"]
failed = False

with sync_playwright() as p:
    for name in ("chromium", "firefox", "webkit"):
        browser = getattr(p, name).launch()
        try:
            context = browser.new_context()
            page = context.new_page()
            page.goto(url + "/login")
            page.fill("#email", email)
            page.fill("#password", password)
            page.click("button[type=submit]")
            page.wait_for_url(lambda u: "/login" not in u, timeout=20000)
            # A second page load: the session cookie came back.
            page.goto(url + "/settings/profile")
            signed_in = "/login" not in page.url and page.url.startswith(url)
            cookies = {c["name"]: c for c in context.cookies()}
            flags = ", ".join(
                f"{n} secure={c['secure']} sameSite={c.get('sameSite')}" for n, c in sorted(cookies.items())
            )
            status = "signed in" if signed_in else f"NOT signed in (at {page.url})"
            print(f"{name} {browser.version}: {status}; cookies: {flags}")
            failed = failed or not signed_in
        except Exception as e:  # noqa: BLE001 - report every browser
            print(f"{name}: FAILED: {e}")
            failed = True
        finally:
            browser.close()

sys.exit(1 if failed else 0)
