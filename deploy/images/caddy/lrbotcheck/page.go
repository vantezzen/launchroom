package lrbotcheck

import (
	"html"
	"net/http"
	"strconv"
	"strings"

	"github.com/caddyserver/caddy/v2/modules/caddyhttp"
)

// The challenge page (D158): self-contained (inline CSS and script, no
// third-party requests), styled like the edge's other pages
// (docs/design-system.md), one sentence of explanation, a live region that
// tells screen readers what happens, a message instead of a dead page
// without JavaScript, and no animation under prefers-reduced-motion. The
// proof of work runs in a Web Worker (WebCrypto SHA-256), on the page's
// thread where workers are blocked. 200 with no-store and noindex, like
// Anubis: nothing caches or indexes it.

// challenge answers with the challenge page.
func (h *Handler) challenge(w http.ResponseWriter, r *http.Request, v visitor) error {
	nonce := b64.EncodeToString(randomBytes(16))
	hdr := w.Header()
	hdr.Set("Content-Type", "text/html; charset=utf-8")
	hdr.Set("Cache-Control", "no-store")
	hdr.Set("X-Robots-Tag", "noindex, nofollow")
	hdr.Set("Referrer-Policy", "same-origin")
	hdr.Set("Content-Security-Policy", "default-src 'none'; script-src 'nonce-"+nonce+"'; worker-src blob:; style-src 'unsafe-inline'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'")
	w.WriteHeader(http.StatusOK)
	_, err := w.Write([]byte(challengePage(host(r), h.newChallenge(r, v), h.Difficulty, returnTo(r.URL.RequestURI()), nonce)))
	return err
}

// solve checks a solution: the pass cookie and a redirect back to the page
// (303), or the edge's 403 page.
func (h *Handler) solve(w http.ResponseWriter, r *http.Request) error {
	q := r.URL.Query()
	back := returnTo(q.Get("r"))
	hdr := w.Header()
	hdr.Set("Cache-Control", "no-store")
	hdr.Set("X-Robots-Tag", "noindex, nofollow")
	caddyhttp.SetVar(r.Context(), originVar, "edge")
	if !h.checkSolution(r, Visitor(r), q.Get("c"), q.Get("n")) {
		caddyhttp.SetVar(r.Context(), Var, Failed)
		hdr.Set("Content-Type", "text/html; charset=utf-8")
		hdr.Set("Content-Security-Policy", "default-src 'none'; style-src 'unsafe-inline'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'")
		w.WriteHeader(http.StatusForbidden)
		_, err := w.Write([]byte(failedPage(host(r), back)))
		return err
	}
	caddyhttp.SetVar(r.Context(), Var, Passed)
	http.SetCookie(w, &http.Cookie{
		Name: CookieName, Value: h.newPass(r, Visitor(r)), Path: "/",
		MaxAge: int(PassTTL.Seconds()), Secure: true, HttpOnly: true, SameSite: http.SameSiteLaxMode,
	})
	hdr.Set("Location", back)
	w.WriteHeader(http.StatusSeeOther)
	return nil
}

// returnTo is a same-site path to go back to, else "/".
func returnTo(p string) string {
	if p == "" || len(p) > 2048 || p[0] != '/' || strings.HasPrefix(p, "//") || strings.HasPrefix(p, "/\\") || strings.HasPrefix(p, SolvePath) {
		return "/"
	}
	for i := 0; i < len(p); i++ {
		if p[i] < 0x20 || p[i] == 0x7f || p[i] == '\\' {
			return "/"
		}
	}
	return p
}

// pageCSS follows daemon/internal/ingress/caddy/errorpages.go (the edge's pages).
const pageCSS = `:root{color-scheme:light dark;--bg:#fff;--fg:#171717;--mu:#4d4d4d;--bd:#ebebeb;--rc:#fafafa}` +
	`@media (prefers-color-scheme:dark){:root{--bg:#0a0a0a;--fg:#ededed;--mu:#a1a1a1;--bd:#1f1f1f;--rc:#111}}` +
	`*{box-sizing:border-box}` +
	`body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:48px 16px;background:var(--bg);color:var(--fg);` +
	`font:400 14px/20px Geist,"Geist Sans",ui-sans-serif,system-ui,-apple-system,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;-webkit-font-smoothing:antialiased}` +
	`main{width:100%;max-width:440px}` +
	`.k,.c{font-family:"Geist Mono",ui-monospace,SFMono-Regular,Menlo,Consolas,monospace}` +
	`.k{margin:0 0 24px;font-size:13px;color:var(--mu);overflow-wrap:anywhere}` +
	`.c{margin:0 0 8px;font-size:13px;color:var(--mu)}` +
	`h1{margin:0 0 8px;font-size:24px;line-height:30px;font-weight:600;letter-spacing:-.02em;text-wrap:balance}` +
	`p{margin:0;color:var(--mu)}` +
	`a{color:var(--fg)}` +
	`.b{position:relative;height:4px;margin-top:24px;border-radius:2px;background:var(--bd);overflow:hidden}` +
	`.b i{position:absolute;inset:0 auto 0 0;width:30%;border-radius:2px;background:var(--fg);animation:lrs 1.2s ease-in-out infinite alternate}` +
	`@keyframes lrs{from{left:0}to{left:70%}}` +
	`@media (prefers-reduced-motion:reduce){.b i{animation:none;width:100%;opacity:.35}}` +
	`.s{margin-top:12px;font-size:13px;color:var(--mu)}` +
	`.n{margin-top:24px;padding:10px 12px;border:1px solid var(--bd);border-radius:8px;background:var(--rc);color:var(--fg)}` +
	`footer{display:flex;align-items:center;gap:6px;margin-top:40px;font-size:12px;color:var(--mu)}` +
	`svg{width:14px;height:14px;flex:none}`

const pageMark = `<svg viewBox="0 0 100 100" aria-hidden="true"><path fill="currentColor" d="M93.75 53.12C93.75 68.66 81.16 81.25 65.62 81.25H56.25V62.5C56.25 59.05 53.45 56.25 50 56.25C46.55 56.25 43.75 59.05 43.75 62.5V81.25H25C14.64 81.25 6.25 72.86 6.25 62.5C6.25 52.14 14.64 43.75 25 43.75C29.96 43.75 34.47 45.68 37.83 48.82C39.9 35.33 51.55 25 65.62 25C81.16 25 93.75 37.59 93.75 53.12Z"/></svg>`

// pageScript solves the challenge and goes to SolvePath. solve() runs in a
// Web Worker built from its own source (Function.prototype.toString, no
// eval), or on the page when workers are blocked.
const pageScript = `(function(){` +
	`var e=document.getElementById("lr"),c=e.getAttribute("data-c"),d=+e.getAttribute("data-d"),r=e.getAttribute("data-r"),s=document.getElementById("s");` +
	`function say(t){s.textContent=t}` +
	`async function solve(c,d){var t=new TextEncoder();function z(b){for(var n=0,i=0;i<b.length;i++){if(b[i]===0){n+=8;continue}return n+Math.clz32(b[i])-24}return n}` +
	`for(var base=0;;base+=256){var p=[];for(var i=0;i<256;i++)p.push(crypto.subtle.digest("SHA-256",t.encode(c+"."+(base+i))));` +
	`var h=await Promise.all(p);for(var j=0;j<256;j++)if(z(new Uint8Array(h[j]))>=d)return base+j}}` +
	`function go(n){say("Done. Opening the page.");location.replace("` + SolvePath + `?c="+encodeURIComponent(c)+"&n="+n+"&r="+encodeURIComponent(r))}` +
	`function here(){solve(c,d).then(go,function(){say("Your browser couldn’t run the check. Try another browser.")})}` +
	`if(!window.crypto||!crypto.subtle){say("Your browser can’t run the check here. Try another browser.");return}` +
	`setTimeout(function(){if(s.textContent.indexOf("Done")<0)say("Still checking. Older devices take a little longer.")},15000);` +
	`try{var w=new Worker(URL.createObjectURL(new Blob(["onmessage=async function(m){postMessage(await (",solve.toString(),")(m.data.c,m.data.d))}"],{type:"text/javascript"})));` +
	`w.onmessage=function(m){go(m.data)};w.onerror=function(ev){ev.preventDefault();here()};w.postMessage({c:c,d:d})}catch(x){here()}` +
	`})();`

func challengePage(site, challenge string, difficulty int, back, nonce string) string {
	var b strings.Builder
	b.WriteString(`<!doctype html><html lang="en"><head><meta charset="utf-8">`)
	b.WriteString(`<meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow">`)
	b.WriteString(`<title>Checking your browser</title><style>` + pageCSS + `</style></head><body><main id="lr"`)
	b.WriteString(` data-c="` + html.EscapeString(challenge) + `" data-d="` + strconv.Itoa(difficulty) + `" data-r="` + html.EscapeString(back) + `">`)
	b.WriteString(`<p class="k">` + html.EscapeString(site) + `</p>`)
	b.WriteString(`<h1>Checking your browser</h1>`)
	b.WriteString(`<p>This site checks that your browser isn’t an automated scraper before it opens, which takes about a second.</p>`)
	b.WriteString(`<noscript><style>.b,.s{display:none}</style><p class="n">This check needs JavaScript. Turn it on for this site and reload the page.</p></noscript>`)
	b.WriteString(`<div class="b" aria-hidden="true"><i></i></div>`)
	b.WriteString(`<p class="s" id="s" role="status" aria-live="polite">Checking…</p>`)
	b.WriteString(`<footer>` + pageMark + `Served by launchroom</footer></main>`)
	b.WriteString(`<script nonce="` + nonce + `">` + pageScript + `</script></body></html>`)
	return b.String()
}

func failedPage(site, back string) string {
	var b strings.Builder
	b.WriteString(`<!doctype html><html lang="en"><head><meta charset="utf-8">`)
	b.WriteString(`<meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow">`)
	b.WriteString(`<title>The check didn’t go through</title><style>` + pageCSS + `</style></head><body><main>`)
	b.WriteString(`<p class="k">` + html.EscapeString(site) + `</p><p class="c">Error 403</p>`)
	b.WriteString(`<h1>The check didn’t go through</h1>`)
	b.WriteString(`<p>It may have taken too long, or your network changed. <a href="` + html.EscapeString(back) + `">Open the page again</a> to retry.</p>`)
	b.WriteString(`<footer>` + pageMark + `Served by launchroom</footer></main></body></html>`)
	return b.String()
}
