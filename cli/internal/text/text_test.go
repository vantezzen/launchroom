package text

import "testing"

func TestClip(t *testing.T) {
	for _, c := range []struct {
		in   string
		n    int
		want string
	}{
		{"abc", 5, "abc"},
		{"abcdef", 3, "abc"},
		{"aé", 2, "a"},
		{"日本語", 4, "日"},
		{"日本語", 0, ""},
	} {
		if got := Clip(c.in, c.n); got != c.want {
			t.Errorf("Clip(%q, %d) = %q, want %q", c.in, c.n, got, c.want)
		}
	}
}

func TestTerminal(t *testing.T) {
	for _, c := range []struct {
		in, color, plain string
	}{
		{"plain line", "plain line", "plain line"},
		{"tab\tstays", "tab\tstays", "tab\tstays"},
		{"é ✓ 日本", "é ✓ 日本", "é ✓ 日本"},
		{"\x1b[31mred\x1b[0m", "\x1b[31mred\x1b[0m", "red"},
		{"\x1b[1;32mok\x1b[m", "\x1b[1;32mok\x1b[m", "ok"},
		// OSC 52 (clipboard), title, cursor movement, erase line, C1 CSI, CR, BEL, DEL.
		{"x\x1b]52;c;ZWNobyBldmls\x07y", `x\x1b]52;c;ZWNobyBldmls\x07y`, `x\x1b]52;c;ZWNobyBldmls\x07y`},
		{"\x1b]0;title\x1b\\", `\x1b]0;title\x1b\`, `\x1b]0;title\x1b\`},
		{"fail\x1b[1A\x1b[2Kok", `fail\x1b[1A\x1b[2Kok`, `fail\x1b[1A\x1b[2Kok`},
		{"a\u009b31mb", `a\u009b31mb`, `a\u009b31mb`},
		{"progress\rdone\a\x7f", `progress\x0ddone\x07\x7f`, `progress\x0ddone\x07\x7f`},
		{"bad \xff byte", "bad � byte", "bad � byte"},
	} {
		if got := Terminal(c.in, true); got != c.color {
			t.Errorf("Terminal(%q, colour) = %q, want %q", c.in, got, c.color)
		}
		if got := Terminal(c.in, false); got != c.plain {
			t.Errorf("Terminal(%q) = %q, want %q", c.in, got, c.plain)
		}
	}
}
