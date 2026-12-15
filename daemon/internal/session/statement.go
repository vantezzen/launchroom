package session

import "regexp"

// Statement checks of the query console (docs/03 §11.4). The clients run
// in modes without client-side commands; these refusals are the second
// layer and keep the message clear. They are not a SQL parser: a refused
// word inside a string literal is refused too.

var (
	// psql runs a -c string that starts with a backslash as a meta-command
	// (\! starts a shell); anything else goes to the server as SQL.
	reLeadingBackslash = regexp.MustCompile(`^\s*\\`)
	// COPY … TO/FROM PROGRAM runs a program on the database server as its
	// OS user, read-only transactions included (COPY TO is a read). This
	// catches the plain form only: dynamic SQL (EXECUTE with concatenated
	// strings) or a C-language function gets the same with the superuser
	// login, so it is a seatbelt, not a boundary (docs/03 §11.4).
	reCopy    = regexp.MustCompile(`(?i)\bcopy\b`)
	reProgram = regexp.MustCompile(`(?i)\bprogram\b`)
	// clickhouse-client itself writes INTO OUTFILE and reads FROM INFILE
	// inside the container, so the server's readonly=1 doesn't stop them.
	reClientFile = regexp.MustCompile(`(?i)\b(?:out|in)file\b`)
)

// clientCommandRefusal refuses a statement the client could take as one
// of its own commands ("" = allowed).
func clientCommandRefusal(statement string) string {
	if reLeadingBackslash.MatchString(statement) {
		return `Client commands (starting with \) are not available in the data console. Type SQL instead.`
	}
	return ""
}

// postgresRefusal is the Postgres console's statement check.
func postgresRefusal(statement string) string {
	if msg := clientCommandRefusal(statement); msg != "" {
		return msg
	}
	if reCopy.MatchString(statement) && reProgram.MatchString(statement) {
		return "COPY … PROGRAM runs a program on the database server and is not available in the data console."
	}
	return ""
}

// clickhouseRefusal is the ClickHouse console's statement check.
func clickhouseRefusal(statement string) string {
	if msg := clientCommandRefusal(statement); msg != "" {
		return msg
	}
	if reClientFile.MatchString(statement) {
		return "INTO OUTFILE and FROM INFILE read and write files in the database container and are not available in the data console."
	}
	return ""
}

// reRedisCommand is a command name: redis-cli takes every leading word
// that starts with "-" as one of its own options (-h, -n, --eval, …), so
// the first word must be a command.
var reRedisCommand = regexp.MustCompile(`^[A-Za-z][A-Za-z0-9_.|-]*$`)
