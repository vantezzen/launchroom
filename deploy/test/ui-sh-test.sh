#!/bin/sh
# Unit tests for the installers' terminal output (deploy/install/lib/ui.sh,
# lib/style.sh; docs/11 §2.1e): when colours and the progress view are on,
# and what a frame of the progress view looks like (steps, notes, the gray
# line, questions, narrow and short terminals). Runs in a throwaway busybox
# container with a pseudo-terminal (make test-install-sh: docker run -t), so
# `[ -t 1 ]` is true here; install-sh-test.sh covers the plain output.
set -eu

LIB="${1:-/mnt/install/lib}"
FAILED=0
fail() {
	printf 'FAIL: %s\n' "$*" >&2
	FAILED=1
}
ESC="$(printf '\033')"
VERBOSE=0
TTY=/nonexistent
# shellcheck source=deploy/install/lib/style.sh
. "$LIB/style.sh"
# shellcheck source=deploy/install/lib/ui.sh
. "$LIB/ui.sh"

# --- colours (no-color.org) and symbols ------------------------------------
if [ -t 1 ]; then
	(TERM=xterm style_init 1 && [ -n "$S_RESET" ]) || fail "a terminal gets no colours"
	(TERM=xterm NO_COLOR=1 style_init 1 && [ -z "$S_RESET" ] && [ "$S_BAR_REST" = "─" ]) || fail "NO_COLOR keeps colours"
	(TERM=xterm NO_COLOR='' style_init 1 && [ -n "$S_RESET" ]) || fail "an empty NO_COLOR turns colours off"
	(TERM=dumb style_init 1 && [ -z "$S_RESET" ]) || fail "TERM=dumb gets colours"
else
	fail "no terminal: run this with docker run -t"
fi
(TERM=xterm style_init 99 && [ -z "$S_RESET" ]) || fail "a file gets colours"
(TERM=linux style_init 99 && [ "$S_OK" = "+" ] && [ "$S_PIPE" = "|" ]) || fail "the Linux console gets Unicode symbols"

# --- which mode: the progress view only on a big enough terminal -----------
# mode: what ui_init picks with stdout on the terminal (not the $(…) pipe).
WANT="$(mktemp)"
mode() {
	(TERM="${T:-xterm}" COLUMNS="${C:-100}" LINES="${L:-30}" VERBOSE="${V:-0}" ui_init test >/dev/tty && printf '%s' "$UI_WANT" >"$WANT")
	cat "$WANT"
}
[ "$(mode)" = tty ] || fail "a 100x30 terminal gets no progress view"
[ "$(V=1 mode)" = plain ] || fail "--verbose gets the progress view"
[ "$(T=dumb mode)" = plain ] || fail "TERM=dumb gets the progress view"
[ "$(C=39 mode)" = plain ] || fail "39 columns get the progress view"
[ "$(L=11 mode)" = plain ] || fail "11 rows get the progress view"
[ "$(LR_BUNDLE_VERIFIED=1 mode)" = plain ] || fail "an update supervisor's run gets the progress view"
[ "$(LR_INSTALL_SUPERVISED=1 mode)" = plain ] || fail "a supervised run gets the progress view"
[ "$( (TERM=xterm ui_init test >/dev/null && printf '%s' "$UI_WANT") )" = plain ] || fail "output to a file gets the progress view"

# --- frames ----------------------------------------------------------------
UI_DIR="$(mktemp -d)"
LOG="$UI_DIR/install.log"
printf '%s\n' "$LOG" >"$UI_DIR/logpath"
printf './launchroom/install.log\n' >"$UI_DIR/shown"
date +%s >"$UI_DIR/t0"
UI_TITLE="launchroom installer"
printf '#\ndone\tChecked this server\ndone\tDownloaded launchroom 0.2.0 (signature verified)\nactive\tPreparing the install folder\npending\tStarting launchroom\npending\tConnecting this server\n' >"$UI_DIR/steps"
printf '#\n1\tw\tthis server has less than 2 GB of memory. The control plane fits, but builds may run out of memory without swap or a separate build server.\t\n1\tc\t    sysctl -w fs.inotify.max_user_watches=524288 fs.inotify.max_user_instances=512\t\n3\ti\traised the inotify limits\t\n' >"$UI_DIR/notes"
printf '### [3/5] Preparing the install folder\n==> generating keys\n' >"$LOG"
# frame MODE [TICK]: a frame without line erasing, its height dropped.
frame() { ui_frame "$1" "${2:-0}" 0 | sed 1d; }
height() { ui_frame "$1" 0 0 | head -n 1; }
# width FILE: the longest line without colour codes, in bytes (ASCII symbols).
width() { sed "s/$ESC\[[0-9;]*m//g" "$1" | awk '{ if (length($0) > w) w = length($0) } END { print w + 0 }'; }

TERM=xterm NO_COLOR=1 style_init 99
UI_COLS=100 UI_ROWS=30
frame live >"$UI_DIR/f"
grep -q "$ESC" "$UI_DIR/f" && fail "NO_COLOR frame has escape codes"
grep -qx 'launchroom installer' "$UI_DIR/f" || fail "no header: $(cat "$UI_DIR/f")"
grep -q '^━.*─  3/5$' "$UI_DIR/f" || fail "no progress bar with 3/5"
grep -qx ' ✓ Checked this server' "$UI_DIR/f" || fail "no done step"
grep -qx ' ◐ Preparing the install folder' "$UI_DIR/f" || fail "no running step with the spinner"
grep -qx '   │ generating keys' "$UI_DIR/f" || fail "no gray line with the detail"
grep -qx '   Starting launchroom' "$UI_DIR/f" || fail "no pending step"
grep -qx 'Full log: ./launchroom/install.log' "$UI_DIR/f" || fail "no log path"
grep -q '^   ! This server has less than 2 GB of memory.' "$UI_DIR/f" || fail "no warning, capitalised, with its symbol"
grep -qx '     sysctl -w fs.inotify.max_user_watches=524288 fs.inotify.max_user_instances=512' "$UI_DIR/f" || fail "no command line"
grep -qx '   Raised the inotify limits' "$UI_DIR/f" || fail "no note under the running step"
[ "$(frame live 1 | grep -c '◓ Preparing')" = 1 ] || fail "the spinner does not turn"

# The gray line: the last line after the step marker, not the installer's own
# messages, not progress overwritten by \r, no colour codes, no leading blanks.
printf ' Container launchroom-postgres-1 Creating\r Container launchroom-postgres-1 %sHealthy%s\nlaunchroom: warning: something\n' "${ESC}[32m" "${ESC}[0m" >>"$LOG"
frame live | grep -qx '   │ Container launchroom-postgres-1 Healthy' || fail "the gray line is not the last output line: $(frame live)"
printf '### [4/5] Starting launchroom\n' >>"$LOG"
frame live | grep -q '│' && fail "the gray line shows the previous step's output"

# Colours: ✓ in green, the warning in yellow.
TERM=xterm style_init 1
frame live >"$UI_DIR/fc"
grep -q "$ESC\[32m✓" "$UI_DIR/fc" || fail "the done symbol is not green"
grep -q "$ESC\[33m$ESC\[1m!" "$UI_DIR/fc" || fail "the warning symbol is not yellow"

# A question: the frame ends at the question, the cursor after it.
TERM=xterm NO_COLOR=1 style_init 99
printf "Docker is not installed. Install it now with Docker's official script (get.docker.com)?\n[Y/n]\n" >"$UI_DIR/ask"
frame ask >"$UI_DIR/fa"
[ "$(tail -c 7 "$UI_DIR/fa")" = " [Y/n] " ] || fail "the question frame does not end with the question: $(tail -c 30 "$UI_DIR/fa")"
grep -q 'Starting launchroom\|Full log' "$UI_DIR/fa" && fail "the question frame shows what comes after the question"

# Narrow: every line fits 50 columns (ASCII symbols, so bytes are columns).
TERM=linux NO_COLOR=1 style_init 99
UI_COLS=50 UI_ROWS=40
frame live >"$UI_DIR/fn"
[ "$(width "$UI_DIR/fn")" -le 49 ] || fail "a line is wider than 49 columns: $(cat "$UI_DIR/fn")"
grep -q '^   ! This server has less than 2 GB of memory\.' "$UI_DIR/fn" || fail "the warning is not wrapped"

# Short: the frame fits the terminal; finished steps' notes go first.
for i in 1 2 3 4 5 6 7 8; do printf '1\tw\twarning number %s, long enough to wrap on a narrow terminal like this one here\t\n' "$i" >>"$UI_DIR/notes"; done
UI_COLS=60 UI_ROWS=14
[ "$(height live)" -le 13 ] || fail "a 14-row terminal gets a frame of $(height live) lines"
frame live | grep -q 'Preparing the install folder' || fail "the short frame lost the running step"
# The final frame (drawn once, below everything) keeps every note.
[ "$(frame final | grep -c 'Warning number')" = 8 ] || fail "the final frame lost notes"

# --- ask_choice (plain): Enter is all, c chooses each, anything else no ----
choice() {
	(
		UI_MODE=plain UI_LOG="" UI_ASKED=1 TTY="$UI_DIR/choice-tty"
		if [ "$1" = eof ]; then : >"$TTY"; else printf '%s\n' "$1" >"$TTY"; fi
		ask_choice "Turn on both?"
		printf '%s' "$UI_CHOICE"
	)
}
[ "$(choice '')" = yes ] || fail "Enter is not yes"
[ "$(choice c)" = choose ] || fail "c doesn't choose each"
[ "$(choice Choose)" = choose ] || fail "choose doesn't choose each"
[ "$(choice n)" = no ] || fail "n is not no"
[ "$(choice eof)" = no ] || fail "the end of input is not no"
grep -q 'Turn on both? \[Y/c/n\]' "$UI_DIR/choice-tty" || fail "ask_choice doesn't show [Y/c/n]"

rm -rf "$UI_DIR" "$WANT"
if [ "$FAILED" != 0 ]; then
	exit 1
fi
printf 'ui tests passed\n'
