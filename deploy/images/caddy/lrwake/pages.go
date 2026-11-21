package lrwake

import (
	"crypto/sha256"
	"encoding/base64"
	"html"
	"net/http"
	"strings"
)

// The edge's own answers for a hibernating route (docs/24 §6.4, §6.5):
// constant text plus the request's host (the route's host matcher passed),
// HTML-escaped. Nothing about the app, project, server or timing.

// pageMark is the launchroom mark. It must match pageMark in
// daemon/internal/ingress/caddy/errorpages.go.
const pageMark = `<svg viewBox="0 0 100 100" aria-hidden="true"><path fill="currentColor" d="M93.75 53.12C93.75 68.66 81.16 81.25 65.62 81.25H56.25V62.5C56.25 59.05 53.45 56.25 50 56.25C46.55 56.25 43.75 59.05 43.75 62.5V81.25H25C14.64 81.25 6.25 72.86 6.25 62.5C6.25 52.14 14.64 43.75 25 43.75C29.96 43.75 34.47 45.68 37.83 48.82C39.9 35.33 51.55 25 65.62 25C81.16 25 93.75 37.59 93.75 53.12Z"/></svg>`

// wakeScript is the wake screen's only script (its CSP hash is computed
// at init).
const wakeScript = `
(function(){var s=Date.now(),t=document.getElementById("t"),d=document.getElementById("d"),b=document.getElementById("b"),r=document.getElementById("r");
r.onclick=function(){location.replace(location.href)};
function end(h,x){t.textContent=h;d.textContent=x;b.hidden=true;r.hidden=false}
function poll(){var e=Date.now()-s;if(e>150000){end("This app didn't start","It's taking longer than expected. Try again in a moment.");return}
if(e>20000){d.textContent="Still starting. Larger apps can take up to a minute."}
fetch("/.well-known/launchroom/wake",{cache:"no-store",credentials:"same-origin"}).then(function(x){return x.json()}).then(function(j){
if(j.state==="awake"){location.replace(location.href);return}
if(j.state==="refused"){end("This app can't start right now","Its server is short on memory. Try again in a few minutes.");return}
setTimeout(poll,e<10000?500:1000)}).catch(function(){setTimeout(poll,1000)})}
setTimeout(poll,500)})();
`

// wakeHTML is the wake screen of docs/24 §6.5 with {{MARK}} in place.
const wakeHTML = `<!doctype html><html lang="en"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex">
<noscript><meta http-equiv="refresh" content="3"></noscript>
<title>Waking up</title><style>
:root{color-scheme:light dark;--bg:#fff;--fg:#171717;--mu:#4d4d4d;--bd:#ebebeb;--rc:#fafafa;--tr:#ebebeb}
@media (prefers-color-scheme:dark){:root{--bg:#0a0a0a;--fg:#ededed;--mu:#a1a1a1;--bd:#1f1f1f;--rc:#111;--tr:#1f1f1f}}
*{box-sizing:border-box}
body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:48px 16px;background:var(--bg);color:var(--fg);font:400 14px/20px Geist,"Geist Sans",ui-sans-serif,system-ui,-apple-system,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;-webkit-font-smoothing:antialiased}
main{width:100%;max-width:420px}
header{display:flex;align-items:center;gap:8px;margin-bottom:40px;font-size:15px;font-weight:600;letter-spacing:-.01em}
svg{width:24px;height:24px;flex:none}
h1{margin:0 0 8px;font-size:24px;line-height:30px;font-weight:600;letter-spacing:-.02em;text-wrap:balance}
p{margin:0;color:var(--mu)}
.h{margin-top:24px;padding:10px 12px;border:1px solid var(--bd);border-radius:8px;background:var(--rc);color:var(--fg);font-family:"Geist Mono",ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;font-size:13px;overflow-wrap:anywhere}
.t{position:relative;height:2px;margin-top:24px;overflow:hidden;border-radius:1px;background:var(--tr)}
.t i{position:absolute;inset:0 auto 0 0;width:30%;background:var(--fg);animation:m 1.6s cubic-bezier(.4,0,.2,1) infinite}
@keyframes m{from{transform:translateX(-100%)}to{transform:translateX(340%)}}
@media (prefers-reduced-motion:reduce){.t i{animation:none;width:100%;opacity:.35}}
[hidden]{display:none}
button{margin-top:24px;height:32px;padding:0 12px;border:1px solid var(--bd);border-radius:6px;background:var(--bg);color:var(--fg);font:inherit;font-weight:500;cursor:pointer}
</style></head><body><main>
<header>` + pageMark + `launchroom</header>
<h1 id="t">This app is waking up</h1>
<p id="d" role="status" aria-live="polite">It was hibernating while nobody used it. The page opens by itself in a few seconds.</p>
<div class="h">{{HOST}}</div>
<div class="t" id="b" aria-hidden="true"><i></i></div>
<button id="r" type="button" hidden>Try again</button>
</main><script>` + wakeScript + `</script></body></html>
`

// The refused state: the same markup with the refused texts in place, the
// bar hidden and the button shown, so it works without JavaScript too.
var refusedHTML = strings.NewReplacer(
	`<h1 id="t">This app is waking up</h1>`, `<h1 id="t">This app can't start right now</h1>`,
	`It was hibernating while nobody used it. The page opens by itself in a few seconds.`, `Its server is short on memory. Try again in a few minutes.`,
	`<div class="t" id="b" aria-hidden="true"><i></i></div>`, `<div class="t" id="b" aria-hidden="true" hidden><i></i></div>`,
	`<button id="r" type="button" hidden>`, `<button id="r" type="button">`,
).Replace(wakeHTML)

// wakeCSP allows only the inline script by its hash.
var wakeCSP = func() string {
	sum := sha256.Sum256([]byte(wakeScript))
	return "default-src 'none'; style-src 'unsafe-inline'; script-src 'sha256-" + base64.StdEncoding.EncodeToString(sum[:]) +
		"'; connect-src 'self'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'"
}()

// pageCSS is the edge error pages' style (pageCSS in errorpages.go).
const pageCSS = `:root{color-scheme:light dark;--bg:#fff;--fg:#171717;--mu:#4d4d4d;--bd:#ebebeb;--rc:#fafafa}` +
	`@media (prefers-color-scheme:dark){:root{--bg:#0a0a0a;--fg:#ededed;--mu:#a1a1a1;--bd:#1f1f1f;--rc:#111}}` +
	`*{box-sizing:border-box}` +
	`body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:48px 16px;background:var(--bg);color:var(--fg);` +
	`font:400 14px/20px Geist,"Geist Sans",ui-sans-serif,system-ui,-apple-system,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;-webkit-font-smoothing:antialiased}` +
	`main{width:100%;max-width:420px}` +
	`header{display:flex;align-items:center;gap:8px;margin-bottom:40px;font-size:15px;font-weight:600;letter-spacing:-.01em}` +
	`svg{width:24px;height:24px;flex:none}` +
	`.c,.h{font-family:"Geist Mono",ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;font-size:13px}` +
	`.c{margin:0 0 8px;color:var(--mu);font-variant-numeric:tabular-nums}` +
	`h1{margin:0 0 8px;font-size:24px;line-height:30px;font-weight:600;letter-spacing:-.02em;text-wrap:balance}` +
	`p{margin:0;color:var(--mu)}` +
	`.h{margin-top:24px;padding:10px 12px;border:1px solid var(--bd);border-radius:8px;background:var(--rc);color:var(--fg);overflow-wrap:anywhere}`

// startingHTML is the "This app is starting" page (errorPage style,
// refreshing every 5 s).
const startingHTML = `<!doctype html><html lang="en"><head><meta charset="utf-8">` +
	`<meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex">` +
	`<meta http-equiv="refresh" content="5">` +
	`<title>This app is starting</title><style>` + pageCSS + `</style></head><body><main>` +
	`<header>` + pageMark + `launchroom</header>` +
	`<p class="c">Error 503</p>` +
	`<h1>This app is starting</h1><p>It was hibernating and is taking longer than usual to start. This page refreshes automatically.</p>` +
	`<div class="h">{{HOST}}</div>` +
	`</main></body></html>`

// Plain answers for clients that don't accept text/html.
const (
	plainStarting = "launchroom: this app is starting. Try again in a moment.\n"
	plainRefused  = "launchroom: this app can't start right now because its server is short on memory. Try again in a few minutes.\n"
)

// hostOf is the request's host without the port, HTML-escaped.
func hostOf(r *http.Request) string {
	h := r.Host
	if i := strings.LastIndexByte(h, ':'); i >= 0 && !strings.HasSuffix(h, "]") {
		h = h[:i]
	}
	return html.EscapeString(h)
}

func withHost(page string, r *http.Request) string {
	return strings.Replace(page, "{{HOST}}", hostOf(r), 1)
}

func acceptsHTML(r *http.Request) bool {
	return strings.Contains(strings.ToLower(r.Header.Get("Accept")), "text/html")
}

func noStore(w http.ResponseWriter) {
	w.Header().Set("Cache-Control", "no-store")
}

// writeWakeScreen serves the wake screen (refused: its refused state).
func writeWakeScreen(w http.ResponseWriter, r *http.Request, refused bool) {
	page, status := wakeHTML, http.StatusOK
	if refused {
		page, status = refusedHTML, http.StatusServiceUnavailable
		w.Header().Set("Retry-After", "30")
	}
	h := w.Header()
	h.Set("Content-Type", "text/html; charset=utf-8")
	h.Set("Cache-Control", "no-store, private")
	h.Set("X-Robots-Tag", "noindex")
	h.Set("Referrer-Policy", "no-referrer")
	h.Set("Content-Security-Policy", wakeCSP)
	w.WriteHeader(status)
	if r.Method != http.MethodHead {
		_, _ = w.Write([]byte(withHost(page, r)))
	}
}

// writeStarting answers a request that waited the whole hold, or found
// too many requests waiting: 503, Retry-After 5.
func writeStarting(w http.ResponseWriter, r *http.Request) {
	noStore(w)
	w.Header().Set("Retry-After", "5")
	if acceptsHTML(r) {
		w.Header().Set("Content-Type", "text/html; charset=utf-8")
		w.WriteHeader(http.StatusServiceUnavailable)
		if r.Method != http.MethodHead {
			_, _ = w.Write([]byte(withHost(startingHTML, r)))
		}
		return
	}
	w.Header().Set("Content-Type", "text/plain; charset=utf-8")
	w.WriteHeader(http.StatusServiceUnavailable)
	if r.Method != http.MethodHead {
		_, _ = w.Write([]byte(plainStarting))
	}
}

// writeRefused answers a request whose wake launchroomd refused.
func writeRefused(w http.ResponseWriter, r *http.Request) {
	if acceptsHTML(r) {
		writeWakeScreen(w, r, true)
		return
	}
	noStore(w)
	w.Header().Set("Retry-After", "30")
	w.Header().Set("Content-Type", "text/plain; charset=utf-8")
	w.WriteHeader(http.StatusServiceUnavailable)
	if r.Method != http.MethodHead {
		_, _ = w.Write([]byte(plainRefused))
	}
}
