// Package text cuts strings for terminals and file names without
// splitting a UTF-8 sequence, and makes remote text safe to print.
package text

import (
	"fmt"
	"strings"
	"unicode/utf8"
)

// Clip returns s cut to at most n bytes at a rune boundary.
func Clip(s string, n int) string {
	if len(s) <= n {
		return s
	}
	for n > 0 && !utf8.RuneStart(s[n]) {
		n--
	}
	return s[:n]
}

// Terminal makes remote text (log lines, command output, failure excerpts)
// safe to print on a terminal (API-5): escape sequences could otherwise
// rewrite earlier lines, set the window title or, where a terminal allows
// OSC 52, the clipboard. Colour (SGR: ESC [ digits/; m) is kept when
// keepColor is set and dropped otherwise; every other C0/C1 control
// character except tab, and DEL, is shown as a visible escape (\x1b, \u009b),
// invalid UTF-8 as U+FFFD. JSON output keeps the raw text.
func Terminal(s string, keepColor bool) string {
	clean := true
	for i := 0; i < len(s); i++ {
		if c := s[i]; c < 0x20 && c != '\t' || c == 0x7f || c >= 0x80 {
			clean = false
			break
		}
	}
	if clean {
		return s
	}
	s = strings.ToValidUTF8(s, "�")
	var b strings.Builder
	b.Grow(len(s))
	for i := 0; i < len(s); {
		if n := sgrLen(s[i:]); n > 0 {
			if keepColor {
				b.WriteString(s[i : i+n])
			}
			i += n
			continue
		}
		r, size := utf8.DecodeRuneInString(s[i:])
		switch {
		case r == '\t':
			b.WriteRune(r)
		case r < 0x20 || r == 0x7f:
			fmt.Fprintf(&b, `\x%02x`, r)
		case r >= 0x80 && r <= 0x9f:
			fmt.Fprintf(&b, `\u%04x`, r)
		default:
			b.WriteString(s[i : i+size])
		}
		i += size
	}
	return b.String()
}

// sgrLen is the length of the SGR sequence (ESC [ params m) s starts with,
// 0 when it starts with none.
func sgrLen(s string) int {
	if len(s) < 3 || s[0] != 0x1b || s[1] != '[' {
		return 0
	}
	for i := 2; i < len(s) && i < 64; i++ {
		switch c := s[i]; {
		case c == 'm':
			return i + 1
		case c >= '0' && c <= '9', c == ';':
		default:
			return 0
		}
	}
	return 0
}
