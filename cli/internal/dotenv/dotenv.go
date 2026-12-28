// Package dotenv writes `.env` files the dashboard's parser reads back
// verbatim (same rules as App\Support\Variables\EnvFileWriter): simple
// values unquoted, everything else double-quoted with \\ \" \n \r \t.
//
// The files are also sourced by shells (`set -a; . ./.env`), where `$` and
// backticks inside double quotes run commands. A value with either is
// single-quoted (literal everywhere), or, when it also holds a single quote
// or a line break, double-quoted with \$ and \` escaped as well (API-2).
package dotenv

import (
	"fmt"
	"regexp"
	"sort"
	"strings"
)

var (
	simple = regexp.MustCompile(`^[A-Za-z0-9_.,:/@+=%{}-]*$`)
	keyRe  = regexp.MustCompile(`^[A-Za-z_][A-Za-z0-9_]*$`)
)

// ValidKey reports whether key is a variable name launchroom accepts.
func ValidKey(key string) bool { return len(key) <= 256 && keyRe.MatchString(key) }

// Line renders KEY=value.
func Line(key, value string) string {
	if simple.MatchString(value) {
		return key + "=" + value
	}
	expands := strings.ContainsAny(value, "$`")
	if expands && !strings.ContainsAny(value, "'\n\r") {
		return key + "='" + value + "'"
	}
	r := strings.NewReplacer(`\`, `\\`, `"`, `\"`, "\n", `\n`, "\r", `\r`, "\t", `\t`, `$`, `\$`, "`", "\\`")
	return key + `="` + r.Replace(value) + `"`
}

// Render writes every variable, sorted by key, with a header comment.
func Render(vars map[string]string, header string) string {
	keys := make([]string, 0, len(vars))
	for k := range vars {
		keys = append(keys, k)
	}
	sort.Strings(keys)
	var b strings.Builder
	for _, line := range strings.Split(strings.TrimSpace(header), "\n") {
		if line != "" {
			b.WriteString("# " + line + "\n")
		}
	}
	for _, k := range keys {
		b.WriteString(Line(k, vars[k]) + "\n")
	}
	return b.String()
}

// Parse reads a `.env` file, a person's own included, by the rules of the
// dashboard's EnvFileParser: comments, `export`, quoted values over several
// lines, inline comments after unquoted ones. Nothing is expanded. Errors
// name the line, never its content.
func Parse(content string) (map[string]string, error) {
	out := map[string]string{}
	lines := strings.Split(strings.TrimPrefix(content, "\ufeff"), "\n")
	for i := 0; i < len(lines); i++ {
		start := i
		line := strings.TrimSpace(lines[i])
		if line == "" || strings.HasPrefix(line, "#") {
			continue
		}
		line = strings.TrimSpace(strings.TrimPrefix(line, "export "))
		key, value, ok := strings.Cut(line, "=")
		key = strings.TrimSpace(key)
		if !ok || !ValidKey(key) {
			return nil, fmt.Errorf("line %d: expected KEY=value", start+1)
		}
		value = strings.TrimLeft(value, " \t")
		if value == "" || !strings.ContainsRune("\"'`", rune(value[0])) {
			out[key] = unquoted(value)
			continue
		}
		quote := value[0]
		body := value[1:]
		end := closingQuote(body, quote)
		for end < 0 {
			i++
			if i == len(lines) {
				return nil, fmt.Errorf("line %d: unterminated quote", start+1)
			}
			body += "\n" + strings.TrimSuffix(lines[i], "\r")
			end = closingQuote(body, quote)
		}
		out[key] = body[:end]
		if quote == '"' {
			out[key] = unescape(body[:end])
		}
	}
	return out, nil
}

// unquoted cuts an inline comment: whitespace followed by '#'.
func unquoted(value string) string {
	for i := 1; i < len(value); i++ {
		if value[i] == '#' && (value[i-1] == ' ' || value[i-1] == '\t') {
			value = value[:i]
			break
		}
	}
	return strings.TrimSpace(value)
}

// closingQuote is the index of the quote that ends s, or -1. Only double
// quotes can be escaped.
func closingQuote(s string, quote byte) int {
	for i := 0; i < len(s); i++ {
		if quote == '"' && s[i] == '\\' {
			i++
			continue
		}
		if s[i] == quote {
			return i
		}
	}
	return -1
}

func unescape(s string) string {
	var b strings.Builder
	for i := 0; i < len(s); i++ {
		c := s[i]
		if c != '\\' || i == len(s)-1 {
			b.WriteByte(c)
			continue
		}
		i++
		switch s[i] {
		case 'n':
			b.WriteByte('\n')
		case 'r':
			b.WriteByte('\r')
		case 't':
			b.WriteByte('\t')
		default:
			b.WriteByte(s[i])
		}
	}
	return b.String()
}
