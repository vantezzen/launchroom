# The installers' terminal output (docs/11 §2.1e): a header, a progress bar,
# one line per step (✓ done, a spinner while it runs, ✗ failed, – skipped)
# and, under the running step, the last line its commands printed, in gray.
# Commands' output goes to a log: a temporary file until the install folder
# exists, then install.log in it. Expects VERBOSE and TTY (the terminal
# prompts read from) from the including script, and lib/style.sh.
#
# Two modes, chosen by ui_init:
#   tty    stdout is a terminal of at least 40x12: the progress view, redrawn
#          in place by a renderer process (ui_renderer) that owns the
#          terminal. The installer only writes state files under UI_DIR; its
#          own stdout and stderr go to the log.
#   plain  everything else (CI, cloud-init, a pipe, --verbose, NO_COLOR has
#          nothing to do with it, an update supervisor): one line per message
#          ("launchroom: [2/5] Downloading launchroom", "launchroom: warning:
#          …"), no cursor control. --verbose streams commands' output too.
#
# The API the installers use:
#   ui_init TITLE / ui_start / ui_log_to FILE SHOWN / ui_plan TITLE…
#   step TITLE / step_done TEXT / step_skip TITLE
#   say / say_plain / warn / code LINE / detail / die
#   ask QUESTION / ask_choice QUESTION / has_tty / ui_tty_question / ui_live
#   run CMD… (output to the log) / relay CMD… (stderr shown as notes)
#   run_forward CMD… (an installer inside: its messages shown)
#   passthrough CMD… (the terminal, for interactive commands)
#   ui_on_exit FUNCTION / ui_finish / ui_heading / ui_text / ui_link / ui_hint
#   ui_blank / ui_end

UI_MODE=none UI_WANT=plain UI_TITLE="launchroom" UI_MAIN=$$
UI_LOG="" UI_LOG_SHOWN="" UI_LOG_TEMP=0 UI_LOG_OFF=0
UI_DIR="" UI_PID="" UI_DONE=0 UI_ON_EXIT=""
UI_STEP=0 UI_STEPS=0 UI_ASKED=0 UI_REPLY="" UI_TICK=0.12
UI_COLS=80 UI_ROWS=24
UI_NL="
"

# ui_init TITLE: picks the mode and keeps the terminal on fds 8 (stdout) and
# 9 (stderr). Prints nothing; messages before ui_start are plain.
ui_init() {
	UI_TITLE="$1"
	exec 8>&1 9>&2
	UI_MODE=init
	if [ -t 2 ]; then style_init 2; else style_init 99; fi
	UI_WANT=plain
	if [ -t 1 ] && [ "$VERBOSE" != 1 ] && [ "${TERM:-dumb}" != dumb ] &&
		[ "${LR_BUNDLE_VERIFIED:-}" != 1 ] && [ "${LR_INSTALL_SUPERVISED:-}" != 1 ]; then
		ui_size
		[ "$UI_COLS" -lt 40 ] || [ "$UI_ROWS" -lt 12 ] || UI_WANT="tty"
	fi
	return 0
}

# ui_size: the terminal's rows and columns (UI_ROWS, UI_COLS).
ui_size() {
	_us="$({ stty size <"$TTY"; } 2>/dev/null || true)"
	UI_ROWS="${_us% *}" UI_COLS="${_us#* }"
	case "$UI_ROWS" in "" | *[!0-9]*) UI_ROWS="${LINES:-24}" ;; esac
	case "$UI_COLS" in "" | *[!0-9]*) UI_COLS="${COLUMNS:-80}" ;; esac
	case "$UI_ROWS" in "" | *[!0-9]*) UI_ROWS=24 ;; esac
	case "$UI_COLS" in "" | *[!0-9]*) UI_COLS=80 ;; esac
	return 0
}

# ui_start: from here on, commands' output goes to the log and every exit
# goes through ui_exit (the error with the log's last lines, cleanup).
ui_start() {
	UI_DIR="$(mktemp -d "${TMPDIR:-/tmp}/launchroom-ui.XXXXXX")"
	UI_LOG="$(mktemp "${TMPDIR:-/tmp}/launchroom-install.XXXXXX")"
	UI_LOG_SHOWN="$UI_LOG" UI_LOG_TEMP=1
	printf '\n==== %s, %s ====\n' "$UI_TITLE" "$(date -u +%Y-%m-%dT%H:%M:%SZ)" >>"$UI_LOG"
	: >"$UI_DIR/err"
	trap 'ui_exit' EXIT
	trap 'exit 130' INT TERM HUP
	if [ "$UI_WANT" = tty ]; then
		UI_MODE="tty"
		style_init 1
		printf '#\n' >"$UI_DIR/steps"
		printf '#\n' >"$UI_DIR/notes"
		printf '%s\n' "$UI_LOG" >"$UI_DIR/logpath"
		printf '%s\n' "$UI_LOG_SHOWN" >"$UI_DIR/shown"
		date +%s >"$UI_DIR/t0"
		sleep 0.01 2>/dev/null || UI_TICK=1
		exec >>"$UI_LOG" 2>&1
	else
		UI_MODE=plain
		if [ -t 1 ] && [ -t 2 ]; then style_init 1; else style_init 99; fi
	fi
	return 0
}

# ui_log_to FILE SHOWN: the log moves into the install folder (FILE, shown
# as SHOWN), appended to what earlier runs wrote there.
ui_log_to() {
	[ "$UI_LOG_TEMP" = 1 ] || return 0
	_ul_before=0
	[ ! -f "$1" ] || _ul_before="$(($(wc -c <"$1")))"
	{ cat "$UI_LOG" >>"$1"; } 2>/dev/null || return 0
	rm -f "$UI_LOG"
	UI_LOG="$1" UI_LOG_SHOWN="$2" UI_LOG_TEMP=0
	UI_LOG_OFF=$((UI_LOG_OFF + _ul_before))
	if [ "$UI_MODE" = tty ]; then
		exec >>"$UI_LOG" 2>&1
		printf '%s\n' "$UI_LOG" >"$UI_DIR/logpath"
		printf '%s\n' "$UI_LOG_SHOWN" >"$UI_DIR/shown"
	fi
	return 0
}

ui_log() {
	[ -n "$UI_LOG" ] || return 0
	{ printf '%s\n' "$1" >>"$UI_LOG"; } 2>/dev/null || :
}

# ui_logm PREFIX MESSAGE: one of the installer's own messages in the log,
# every line marked, so ui_tail and the gray line leave them out.
ui_logm() {
	[ -n "$UI_LOG" ] || return 0
	case "$2" in
	*"$UI_NL"*) { printf '%s\n' "$2" | sed -e "1s/^/$1/" -e '2,$s/^/launchroom:   /' >>"$UI_LOG"; } 2>/dev/null || : ;;
	*) { printf '%s%s\n' "$1" "$2" >>"$UI_LOG"; } 2>/dev/null || : ;;
	esac
}

ui_live() { [ "$UI_MODE" = tty ] && [ -n "$UI_PID" ]; }

# ui_plan TITLE…: the steps still to come, after the current one.
ui_plan() {
	_up_i="$UI_STEP"
	for _up_t; do
		_up_i=$((_up_i + 1))
		eval "UI_T_$_up_i=\$_up_t UI_S_$_up_i=pending UI_D_$_up_i="
	done
	UI_STEPS="$_up_i"
	ui_sync
}

# step TITLE: the previous step is done, TITLE runs.
step() {
	ui_complete
	_us_t="$*"
	UI_STEP=$((UI_STEP + 1))
	[ "$UI_STEP" -le "$UI_STEPS" ] || UI_STEPS="$UI_STEP"
	eval "UI_T_$UI_STEP=\$_us_t UI_S_$UI_STEP=active UI_D_$UI_STEP="
	ui_log "### [$UI_STEP/$UI_STEPS] $_us_t"
	[ -z "$UI_LOG" ] || UI_LOG_OFF="$(($(wc -c <"$UI_LOG")))"
	[ -z "$UI_DIR" ] || : >"$UI_DIR/err"
	case "$UI_MODE" in
	tty)
		date +%s >"$UI_DIR/t0"
		ui_sync
		;;
	none) printf 'launchroom: [%s/%s] %s\n' "$UI_STEP" "$UI_STEPS" "$_us_t" ;;
	*) printf '%slaunchroom: [%s/%s] %s%s\n' "$S_BOLD" "$UI_STEP" "$UI_STEPS" "$_us_t" "$S_RESET" >&8 ;;
	esac
	return 0
}

# step_done TEXT: what the step's line says once it is done ("Downloaded
# launchroom 0.5.0 (signature verified)"); without it the title stays.
step_done() { eval "UI_D_$UI_STEP=\$1"; }

# step_skipped: the running step turned out to do nothing (– in the view).
step_skipped() {
	eval "UI_S_$UI_STEP=skipped"
	ui_log "### (skipped)"
	ui_sync
}

# step_skip TITLE: the next step doesn't apply to this run.
step_skip() {
	ui_complete
	_us_t="$*"
	UI_STEP=$((UI_STEP + 1))
	[ "$UI_STEP" -le "$UI_STEPS" ] || UI_STEPS="$UI_STEP"
	eval "UI_T_$UI_STEP=\$_us_t UI_S_$UI_STEP=skipped UI_D_$UI_STEP="
	ui_log "### [$UI_STEP/$UI_STEPS] $_us_t (skipped)"
	case "$UI_MODE" in
	tty) ui_sync ;;
	plain | init) printf 'launchroom: [%s/%s] %s (skipped)\n' "$UI_STEP" "$UI_STEPS" "$_us_t" >&8 ;;
	esac
	return 0
}

ui_complete() {
	[ "$UI_STEP" -gt 0 ] || return 0
	_uc_s="" _uc_d=""
	eval "_uc_s=\$UI_S_$UI_STEP _uc_d=\$UI_D_$UI_STEP"
	[ "$_uc_s" = active ] || return 0
	[ -z "$_uc_d" ] || eval "UI_T_$UI_STEP=\$_uc_d"
	eval "UI_S_$UI_STEP=done"
	[ -z "$_uc_d" ] || ui_log "### $_uc_d"
	ui_sync
}

# ui_sync: the steps for the renderer (started with the first step).
ui_sync() {
	[ "$UI_MODE" = tty ] || return 0
	_uy_i=1
	{
		printf '#\n'
		while [ "$_uy_i" -le "$UI_STEPS" ]; do
			eval "printf '%s\t%s\n' \"\$UI_S_$_uy_i\" \"\$UI_T_$_uy_i\""
			_uy_i=$((_uy_i + 1))
		done
	} >"$UI_DIR/steps.tmp"
	mv "$UI_DIR/steps.tmp" "$UI_DIR/steps"
	[ -n "$UI_PID" ] || [ "$UI_DONE" = 1 ] || [ "$UI_STEPS" = 0 ] || ui_renderer_start
	return 0
}

# ui_note KIND TEXT [ANSWER]: a line under the current step (tty). KIND: i
# info, w warning, d dim, c command, q question; a message's further lines
# become W (more of a warning) or, when indented by four, c.
ui_note() {
	[ -n "$UI_DIR" ] && [ -d "$UI_DIR" ] || return 0
	_un_kind="$1" _un_ans="${3:-}"
	printf '%s\n' "$2" | tr '\t' ' ' | {
		_un_first=1
		while IFS= read -r _un_line; do
			_un_k="$_un_kind"
			if [ "$_un_first" = 0 ]; then
				[ -n "$_un_line" ] || continue
				case "$_un_line" in
				"    "*) _un_k=c ;;
				*) [ "$_un_kind" != w ] || _un_k=W ;;
				esac
			fi
			_un_first=0
			printf '%s\t%s\t%s\t%s\n' "$UI_STEP" "$_un_k" "$_un_line" "$_un_ans"
		done
	} >>"$UI_DIR/notes"
}

say() {
	ui_logm "launchroom: " "$*"
	case "$UI_MODE" in
	tty) ui_note i "$*" ;;
	none) printf 'launchroom: %s\n' "$*" ;;
	*) printf 'launchroom: %s\n' "$*" >&8 ;;
	esac
	return 0
}

# say_plain TEXT: said in plain output only; in the progress view the
# step's done line says it already.
say_plain() {
	[ "$UI_MODE" = tty ] || { say "$@"; return 0; }
	ui_logm "launchroom: " "$*"
}

warn() {
	ui_logm "launchroom: warning: " "$*"
	case "$UI_MODE" in
	tty) ui_note w "$*" ;;
	none) printf 'launchroom: warning: %s\n' "$*" >&2 ;;
	*) printf '%slaunchroom: warning:%s %s\n' "$S_YELLOW" "$S_RESET" "$*" >&9 ;;
	esac
	return 0
}

# code LINE: a command for people to type (after a warning), as it is.
code() {
	ui_logm "launchroom: " "$1"
	case "$UI_MODE" in
	tty) ui_note c "$1" ;;
	none) printf '%s\n' "$1" >&2 ;;
	*) printf '%s\n' "$1" >&9 ;;
	esac
	return 0
}

# detail TEXT: what happens inside a step, in internal words. In the
# progress view it is the gray line until a command prints something; in
# plain output it shows only with --verbose.
detail() {
	ui_log "==> $*"
	[ "$VERBOSE" = 1 ] || return 0
	case "$UI_MODE" in
	none) printf 'launchroom: %s\n' "$*" ;;
	plain | init) printf 'launchroom: %s\n' "$*" >&8 ;;
	esac
	return 0
}

# die MESSAGE: stops the installer. Once the UI started, the message is
# kept and ui_exit shows it (with the log's last lines); a die inside a
# subshell ($(…)) only leaves the subshell, and its message shows when the
# installer stops after all.
die() {
	case "$UI_MODE" in
	none)
		printf 'launchroom: error: %s\n' "$*" >&2
		exit 1
		;;
	init)
		printf '%slaunchroom: error:%s %s\n' "$S_RED" "$S_RESET" "$*" >&9
		exit 1
		;;
	esac
	ui_logm "launchroom: error: " "$*"
	printf '%s\n' "$*" | sed -e '1s/^/E	/' -e '2,$s/^/C	/' >>"$UI_DIR/err"
	exit 1
}

# A terminal we can prompt on (also when the script itself comes from a pipe).
has_tty() { (: <"$TTY") 2>/dev/null; }

# ask QUESTION: asks on the terminal; Enter, y or yes is yes. No answer
# (end of input) is no. The first question of a run says that Enter is
# the recommended answer: the questions are about kernel and OS settings
# most people can't judge, and the defaults are right.
ask() {
	ui_question "$1" "[Y/n]" yesno
	case "$answer" in
	"" | [Yy] | [Yy][Ee][Ss]) return 0 ;;
	*) return 1 ;;
	esac
}

# ask_choice QUESTION: like ask, with a third answer for questions about
# several changes at once: Enter, y or yes is yes (all of them), c chooses
# each, anything else (or end of input) is no. Sets UI_CHOICE to yes,
# choose or no.
ask_choice() {
	ui_question "$1" "[Y/c/n]" choice
	case "$answer" in
	"" | [Yy] | [Yy][Ee][Ss]) UI_CHOICE=yes ;;
	[Cc] | [Cc][Hh][Oo][Oo][Ss][Ee]) UI_CHOICE=choose ;;
	*) UI_CHOICE=no ;;
	esac
}

# ui_question QUESTION SUFFIX SHOW: asks on the terminal (the progress
# view's question line, or a plain prompt) and sets answer.
ui_question() {
	if ui_live; then
		if [ "$UI_ASKED" = 0 ]; then
			UI_ASKED=1
			ui_note d "The installer asks before it changes anything outside its folder. Enter accepts the recommended choice."
		fi
		ui_tty_question "$1" "$2" 0 "$3" || UI_REPLY=n
		answer="$UI_REPLY"
	else
		if [ "$UI_ASKED" = 0 ]; then
			UI_ASKED=1
			printf 'launchroom: the installer asks before it changes anything outside its folder. Enter accepts the recommended choice.\n' >>"$TTY"
		fi
		printf 'launchroom: %s %s ' "$1" "$2" >>"$TTY"
		IFS= read -r answer <"$TTY" || answer=n
		ui_log "? $1 $2 $answer"
	fi
}

# ui_tty_question TEXT SUFFIX SECRET SHOW: the renderer draws the question as
# the last line and waits; the answer is read from the terminal into
# UI_REPLY (SECRET=1: not echoed) and stays under the step as SHOW says
# (yesno, choice for [Y/c/n], or hidden). Returns 1 at the end of input.
ui_tty_question() {
	printf '%s\n%s\n' "$1" "$2" >"$UI_DIR/ask"
	rm -f "$UI_DIR/askack"
	: >"$UI_DIR/askreq"
	ui_wait_file "$UI_DIR/askack" || printf '   %s %s %s ' "$S_ASK" "$1" "$2" >>"$TTY"
	[ "$3" != 1 ] || stty -echo <"$TTY" 2>/dev/null || :
	_uq_rc=0
	IFS= read -r UI_REPLY <"$TTY" || { _uq_rc=1 UI_REPLY=""; }
	[ "$3" != 1 ] || stty echo <"$TTY" 2>/dev/null || :
	# The renderer counts on the cursor one line down, as after an echoed Enter.
	[ "$3" != 1 ] && [ "$_uq_rc" = 0 ] || printf '\n' >>"$TTY"
	if [ "$4" = hidden ]; then
		_uq_a="(entered)"
		[ -n "$UI_REPLY" ] || _uq_a="(none)"
	else
		case "$UI_REPLY" in
		"" | [Yy] | [Yy][Ee][Ss]) _uq_a=yes ;;
		[Cc] | [Cc][Hh][Oo][Oo][Ss][Ee]) _uq_a=no; [ "$4" != choice ] || _uq_a="choose each" ;;
		*) _uq_a=no ;;
		esac
		[ "$_uq_rc" = 0 ] || _uq_a=no
	fi
	ui_log "? $1 $2 $_uq_a"
	ui_note q "$1 $2" "$_uq_a"
	rm -f "$UI_DIR/askreq"
	return "$_uq_rc"
}

ui_wait_file() {
	_uw_n=0
	while [ ! -e "$1" ]; do
		[ "$_uw_n" -lt 40 ] && [ -n "$UI_PID" ] && kill -0 "$UI_PID" 2>/dev/null || return 1
		_uw_n=$((_uw_n + 1))
		sleep "$UI_TICK"
	done
}

# run CMD…: CMD's output goes to the log (the progress view shows its last
# line; --verbose streams it). stdin is /dev/null: with curl | sh it is
# this script. Returns CMD's status; the caller's die shows the log's last
# lines.
run() {
	if [ -z "$UI_LOG" ]; then
		"$@" </dev/null
		return
	fi
	if [ "$VERBOSE" = 1 ] && [ "$UI_MODE" != tty ]; then
		_ur_st="$(mktemp)"
		{
			_ur_rc=0
			"$@" </dev/null 2>&1 8>&- 9>&- || _ur_rc=$?
			printf '%s\n' "$_ur_rc" >"$_ur_st"
		} | tee -a "$UI_LOG" >&8
		read -r _ur_rc <"$_ur_st" || _ur_rc=1
		rm -f "$_ur_st"
		return "$_ur_rc"
	fi
	"$@" </dev/null >>"$UI_LOG" 2>&1 8>&- 9>&-
}

# run_forward CMD…: like run, for a command that runs an installer itself
# (the update supervisor runs this bundle's install.sh): its own messages
# ("launchroom: …", not its step lines) show under the step; the rest goes
# to the log.
run_forward() {
	_ur_st="$(mktemp)"
	{
		_ur_rc=0
		"$@" </dev/null 2>&1 8>&- 9>&- || _ur_rc=$?
		printf '%s\n' "$_ur_rc" >"$_ur_st"
	} | ui_forward_lines
	read -r _ur_rc <"$_ur_st" || _ur_rc=1
	rm -f "$_ur_st"
	return "$_ur_rc"
}

ui_forward_lines() {
	while IFS= read -r _uf_line; do
		# launchroomd update-local indents the inner installer's output.
		_uf_bare="${_uf_line#"${_uf_line%%[! ]*}"}"
		case "$_uf_bare" in "launchroom: "*) _uf_line="$_uf_bare" ;; esac
		case "$_uf_line" in
		"launchroom: ["* | "launchroom: helper output"*) ui_log "$_uf_line" ;;
		"launchroom: warning: "*) warn "${_uf_line#launchroom: warning: }" ;;
		"launchroom: error: "*) warn "${_uf_line#launchroom: }" ;;
		"launchroom: "*) say "${_uf_line#launchroom: }" ;;
		*)
			ui_log "$_uf_line"
			[ "$VERBOSE" != 1 ] || [ "$UI_MODE" = tty ] || printf '%s\n' "$_uf_line" >&8
			;;
		esac
	done
}

# relay CMD…: CMD's stdout stays as it is (for $(…)); the lines it prints
# on stderr are messages for people (launchroom:move:receive's progress)
# and show under the step, without docker compose's container lines.
relay() {
	_ur_st="$(mktemp)"
	{
		{
			_ur_rc=0
			"$@" 2>&1 1>&3 3>&- </dev/null || _ur_rc=$?
			printf '%s\n' "$_ur_rc" >"$_ur_st"
		} | ui_relay_lines
	} 3>&1
	read -r _ur_rc <"$_ur_st" || _ur_rc=1
	rm -f "$_ur_st"
	return "$_ur_rc"
}

ui_relay_lines() {
	while IFS= read -r _ul_line; do
		case "$_ul_line" in
		"" | " Container "* | " Network "* | " Volume "* | " Image "* | "[+] "*)
			ui_log "$_ul_line"
			continue
			;;
		esac
		ui_logm "launchroom: " "$_ul_line"
		case "$UI_MODE" in
		tty) ui_note i "$_ul_line" ;;
		plain | init) printf 'launchroom: %s\n' "$_ul_line" >&9 ;;
		*) printf 'launchroom: %s\n' "$_ul_line" >&2 ;;
		esac
	done
}

# passthrough CMD…: an interactive command (the restore's questions) gets
# the terminal; the progress view continues below it.
passthrough() {
	if ui_live; then
		: >"$UI_DIR/pause"
		wait "$UI_PID" 2>/dev/null || :
		UI_PID=""
		_up_rc=0
		"$@" <"$TTY" >&8 2>&8 || _up_rc=$?
		rm -f "$UI_DIR/pause"
		ui_renderer_start
		return "$_up_rc"
	fi
	"$@" <"$TTY"
}

# ui_on_exit FUNCTION: runs on every exit, before the error is shown ("" for
# none). The installers' cleanups (the restore's plaintext keys) use it.
ui_on_exit() { UI_ON_EXIT="$1"; }

# ui_finish: the last step is done; the summary follows (ui_heading …).
ui_finish() {
	ui_complete
	ui_stop
	UI_DONE=1
}

ui_stop() {
	[ -n "$UI_PID" ] || return 0
	# Stopped at a question (Ctrl-C): the cursor goes where an Enter takes it.
	if [ -e "$UI_DIR/askreq" ]; then
		rm -f "$UI_DIR/askreq"
		printf '\n' >&8
	fi
	: >"$UI_DIR/stop"
	wait "$UI_PID" 2>/dev/null || :
	UI_PID=""
}

# ui_cap TEXT: TEXT with a capital first letter, except launchroom's name.
ui_cap() { printf '%s' "$1" | awk 'NR == 1 && !/^launchroom/ { $0 = toupper(substr($0, 1, 1)) substr($0, 2) } { print }'; }

# The summary: never logged (it holds the one-time setup link).
ui_heading() {
	if [ "$UI_MODE" = tty ]; then
		printf '\n %s%s%s %s%s%s\n' "$S_GREEN" "$S_OK" "$S_RESET" "$S_BOLD" "$(ui_cap "$1")" "$S_RESET" >&8
	else
		printf '\n%slaunchroom: %s%s\n' "$S_BOLD" "$1" "$S_RESET" >&8
	fi
}
# ui_text PARAGRAPH: in the progress view wrapped to the terminal, under
# the heading; in plain output one line.
ui_text() {
	if [ "$UI_MODE" = tty ]; then ui_wrap "$1" "" >&8; else printf '  %s\n' "$1" >&8; fi
}
ui_wrap() {
	_uw_w=$((UI_COLS - 4))
	[ "$_uw_w" -le 96 ] || _uw_w=96
	[ "$_uw_w" -ge 30 ] || _uw_w=30
	ui_cap "$1" | fold -s -w "$_uw_w" | sed -e 's/ *$//' -e "s/^/   $2/" -e "s/\$/$S_RESET/"
}
# ui_command TEXT COMMAND: a line that ends in a command to copy; in the
# progress view the command gets a line of its own.
ui_command() {
	if [ "$UI_MODE" = tty ]; then
		ui_wrap "$1" "" >&8
		printf '     %s%s%s\n' "$S_BOLD" "$2" "$S_RESET" >&8
	else
		printf '  %s %s\n' "$1" "$2" >&8
	fi
}
ui_link() {
	if [ "$UI_MODE" = tty ]; then printf '     %s%s%s\n' "$S_BOLD" "$1" "$S_RESET" >&8; else printf '    %s\n' "$1" >&8; fi
}
ui_hint() {
	if [ "$UI_MODE" = tty ]; then ui_wrap "$1" "$S_DIM" >&8; else printf '  %s\n' "$1" >&8; fi
}
ui_blank() { printf '\n' >&8; }
ui_end() {
	[ "$UI_MODE" = tty ] || return 0
	printf '\n%sFull log: %s%s\n' "$S_DIM" "$UI_LOG_SHOWN" "$S_RESET" >&8
}

# ui_tail: the last 20 lines commands printed during the current step.
ui_tail() {
	[ -n "$UI_LOG" ] && [ -f "$UI_LOG" ] || return 0
	tail -c +"$((UI_LOG_OFF + 1))" "$UI_LOG" 2>/dev/null | tr '\r' '\n' |
		sed -e "s/$(printf '\033')\[[0-9;?]*[A-Za-z]//g" |
		grep -v -e '^### ' -e '^launchroom: ' -e '^? ' -e '^[[:space:]]*$' | tail -n 20 | cut -c1-240 || :
}

# ui_exit: every exit after ui_start. On success the view ends; on a
# failure the failed step, the log's last lines and the error, last (an
# update supervisor shows the last lines of the output).
ui_exit() {
	_ue_rc=$?
	set +e
	trap '' INT TERM HUP
	[ -z "$UI_ON_EXIT" ] || "$UI_ON_EXIT"
	_ue_tail=""
	if [ "$_ue_rc" = 0 ]; then
		[ "$UI_DONE" = 1 ] || ui_finish
	else
		ui_fail "$_ue_rc"
	fi
	[ "$UI_MODE" != tty ] || printf '\033[?25h' >&8
	[ -z "$UI_DIR" ] || rm -rf "$UI_DIR"
	if [ "$UI_LOG_TEMP" = 1 ] && { [ "$_ue_rc" = 0 ] || [ -z "$_ue_tail" ]; }; then
		rm -f "$UI_LOG"
	fi
	exit "$_ue_rc"
}

ui_fail() {
	if [ "$UI_STEP" -gt 0 ]; then
		_uf_s=""
		eval "_uf_s=\$UI_S_$UI_STEP"
		if [ "$_uf_s" = active ]; then
			eval "UI_S_$UI_STEP=failed"
			UI_DONE=1
			ui_sync
		fi
	fi
	ui_stop
	UI_DONE=1
	# --verbose printed the output already.
	[ "$VERBOSE" = 1 ] || _ue_tail="$(ui_tail)"
	[ -s "$UI_DIR/err" ] || {
		if [ "$1" = 130 ]; then
			printf 'E\t%s\n' "the installer was stopped. Running it again is safe." >"$UI_DIR/err"
		else
			printf 'E\t%s\n' "the installer stopped unexpectedly (exit status $1). Running it again is safe." >"$UI_DIR/err"
		fi
	}
	if [ "$UI_MODE" = tty ]; then
		{
			printf '\n'
			if [ -n "$_ue_tail" ]; then
				printf '%s\n' "$_ue_tail" | while IFS= read -r _uf_l; do
					printf '   %s%s %s%s\n' "$S_DIM" "$S_PIPE" "$_uf_l" "$S_RESET"
				done
				printf '\n'
			fi
			while IFS='	' read -r _uf_k _uf_l; do
				if [ "$_uf_k" = E ]; then
					printf ' %s%s %s%s\n' "$S_RED$S_BOLD" "$S_FAIL" "$(ui_cap "$_uf_l")" "$S_RESET"
				else
					printf '   %s\n' "$_uf_l"
				fi
			done <"$UI_DIR/err"
			if [ -n "$_ue_tail" ] || [ "$UI_LOG_TEMP" = 0 ]; then
				printf '\n%sFull log: %s%s\n' "$S_DIM" "$UI_LOG_SHOWN" "$S_RESET"
			fi
		} >&8
	else
		{
			if [ -n "$_ue_tail" ]; then
				printf 'launchroom: the last lines of its output (full log: %s):\n' "$UI_LOG_SHOWN"
				printf '%s\n' "$_ue_tail" | sed 's/^/    /'
			fi
			while IFS='	' read -r _uf_k _uf_l; do
				if [ "$_uf_k" = E ]; then
					printf '%slaunchroom: error:%s %s\n' "$S_RED" "$S_RESET" "$_uf_l"
				else
					printf '%s\n' "$_uf_l"
				fi
			done <"$UI_DIR/err"
		} >&9
	fi
}

ui_renderer_start() {
	[ "$UI_MODE" = tty ] || return 0
	rm -f "$UI_DIR/stop"
	ui_renderer >&8 2>/dev/null </dev/null &
	UI_PID=$!
}

# ui_renderer: the only writer to the terminal while it runs. Redraws the
# whole frame in place about eight times a second: up to its first line,
# every line erased and written again, the rest of the screen cleared. A
# frame always fits the terminal's height (ui_frame shortens the notes of
# finished steps), so the cursor can reach its first line again; the final
# frame is drawn once at full length.
ui_renderer() {
	set +e
	_ur_prev=0 _ur_n=0
	printf '\033[?25l'
	while kill -0 "$UI_MAIN" 2>/dev/null; do
		_ur_mode=live
		if [ -e "$UI_DIR/stop" ]; then
			_ur_mode=final
		elif [ -e "$UI_DIR/pause" ]; then
			_ur_mode=pause
		elif [ -e "$UI_DIR/askreq" ]; then
			_ur_mode=ask
		fi
		[ $((_ur_n % 8)) != 0 ] || ui_size
		_ur_frame="$(ui_frame "$_ur_mode" "$_ur_n" 1)"
		_ur_h="${_ur_frame%%"$UI_NL"*}"
		_ur_frame="${_ur_frame#*"$UI_NL"}"
		_ur_up=""
		[ "$_ur_prev" -le 0 ] || _ur_up="$(printf '\033[%sA' "$_ur_prev")"
		if [ "$_ur_mode" = ask ]; then
			printf '\r%s%s\033[J\033[?25h' "$_ur_up" "$_ur_frame"
			: >"$UI_DIR/askack"
			while [ -e "$UI_DIR/askreq" ] && [ ! -e "$UI_DIR/stop" ] && kill -0 "$UI_MAIN" 2>/dev/null; do sleep "$UI_TICK"; done
			printf '\033[?25l'
		else
			printf '\r%s%s\n\033[J' "$_ur_up" "$_ur_frame"
		fi
		_ur_prev="$_ur_h"
		[ "$_ur_mode" != final ] || break
		if [ "$_ur_mode" = pause ]; then
			printf '\033[?25h'
			exit 0
		fi
		_ur_n=$((_ur_n + 1))
		sleep "$UI_TICK"
	done
	printf '\033[?25h'
}

# ui_frame MODE TICK TERM: the frame for MODE (live, ask, pause, final) on
# stdout, its height first. TERM=1 erases each line before it is written.
ui_frame() {
	read -r _uf_t0 <"$UI_DIR/t0" 2>/dev/null || _uf_t0=0
	read -r _uf_log <"$UI_DIR/logpath" 2>/dev/null || _uf_log=/dev/null
	read -r _uf_shown <"$UI_DIR/shown" 2>/dev/null || _uf_shown=""
	_uf_q="" _uf_sfx=""
	if [ "$1" = ask ]; then
		{ IFS= read -r _uf_q && IFS= read -r _uf_sfx; } <"$UI_DIR/ask" || :
	fi
	_uf_el=$(($(date +%s) - _uf_t0))
	_uf_color=0
	[ -z "$S_RESET" ] || _uf_color=1
	tail -c 2000 "$_uf_log" 2>/dev/null |
		UI_A_MODE="$1" UI_A_TICK="$2" UI_A_TERM="$3" UI_A_COLS="$UI_COLS" UI_A_ROWS="$UI_ROWS" \
			UI_A_COLOR="$_uf_color" UI_A_TITLE="$UI_TITLE" UI_A_SHOWN="$_uf_shown" UI_A_ELAPSED="$_uf_el" \
			UI_A_Q="$_uf_q" UI_A_SFX="$_uf_sfx" UI_A_OK="$S_OK" UI_A_FAIL="$S_FAIL" UI_A_WARN="$S_WARN" \
			UI_A_SKIP="$S_SKIP" UI_A_ASK="$S_ASK" UI_A_PIPE="$S_PIPE" UI_A_MORE="$S_MORE" UI_A_BAR="$S_BAR" \
			UI_A_BAR_REST="$S_BAR_REST" UI_A_SPIN="$S_SPIN" \
			awk "$UI_AWK" "$UI_DIR/steps" "$UI_DIR/notes" -
}

# The frame (awk, POSIX and busybox): steps (STATUS<TAB>TITLE), notes
# (STEP<TAB>KIND<TAB>TEXT<TAB>ANSWER), then the log's tail for the gray line
# (the last line after the current step's "### " marker, without the
# installer's own messages). Too tall for the terminal: the notes of other
# steps shrink to one line each, then go, and the running step keeps its
# last three.
# shellcheck disable=SC2016 # awk's own $fields
UI_AWK='
function out(s) { o[++h] = s }
function rep(s, k,   r) { r = ""; while (k-- > 0) r = r s; return r }
function cut(s, w) { return length(s) > w ? substr(s, 1, w - length(ME)) ME : s }
function cap(s) { return s ~ /^launchroom/ ? s : toupper(substr(s, 1, 1)) substr(s, 2) }
function wrap(s, w, p1, p2, col,   nw, ws, i, l, p) {
	if (w < 10) w = 10
	nw = split(s, ws, " "); l = ""; p = p1
	for (i = 1; i <= nw; i++) {
		if (l == "") l = ws[i]
		else if (length(l) + 1 + length(ws[i]) <= w) l = l " " ws[i]
		else { out(p col l X); p = p2; l = ws[i] }
		while (length(l) > w) { out(p col substr(l, 1, w) X); p = p2; l = substr(l, w + 1) }
	}
	if (l != "") out(p col l X)
}
function notes(k, level, from, active,   j, kind, t) {
	for (j = from; j <= nn[k]; j++) {
		kind = nk[k, j]; t = nt[k, j]
		if (kind == "d" && !active) continue
		if (kind == "c") sub(/^ +/, "", t)
		if (level == 1) {
			if (kind == "i" || kind == "d") out("   " CD cut(cap(t), W - 3) X)
			else if (kind == "w") out("   " CY CB GW X " " CY cut(cap(t), W - 5) X)
			else if (kind == "q") out("   " CB GQ X " " cut(t " " na[k, j], W - 5))
			continue
		}
		if (kind == "i") wrap(cap(t), W - 3, "   ", "   ", "")
		else if (kind == "w") wrap(cap(t), W - 5, "   " CY CB GW X " ", "     ", CY)
		else if (kind == "W") wrap(t, W - 5, "     ", "     ", CY)
		else if (kind == "d") wrap(t, W - 3, "   ", "   ", CD)
		else if (kind == "q") wrap(t " " na[k, j], W - 5, "   " CB GQ X " ", "     ", "")
		else if (kind == "c") out(mode == "final" ? "     " t : "     " cut(t, W - 5))
	}
}
function bar(   i, d, a, cur, f, bw, fill) {
	d = 0; a = 0; cur = 0; f = 0
	for (i = 1; i <= n; i++) {
		if (st[i] == "done" || st[i] == "skipped") d++
		else if (st[i] == "active" || st[i] == "failed") { a = 1; cur = i; if (st[i] == "failed") f = 1 }
	}
	bw = W - 8; if (bw > 32) bw = 32
	fill = n ? int(bw * (d + a / 2) / n + 0.5) : 0
	if (fill > bw) fill = bw
	return (f ? CR : "") rep(GBAR, fill) X CD rep(GREST, bw - fill) X "  " (cur ? cur : d) "/" n
}
function elapsed(e) {
	if (e < 10) return ""
	if (e < 60) return "  " CD e "s" X
	return "  " CD int(e / 60) "m " sprintf("%02d", e % 60) "s" X
}
function build(level,   i, s, g, seen, from) {
	h = 0
	out(""); out(CB title X); out(bar()); out("")
	seen = 0
	for (i = 1; i <= n; i++) {
		s = st[i]
		if (s == "pending") {
			if (mode == "ask" || mode == "pause") return
			if (!seen) { if (i > 1) out(""); seen = 1 }
			out("   " CD cut(ti[i], W - 3) X)
			continue
		}
		if (s == "done") out(" " CG GOK X " " cut(ti[i], W - 3))
		else if (s == "failed") out(" " CR GFAIL X " " cut(ti[i], W - 3))
		else if (s == "skipped") out(" " CD GSKIP " " cut(ti[i], W - 3) X)
		else out(" " CB spin X " " CB cut(ti[i], W - 12) X elapsed(el))
		if (s != "active") { if (level < 2) notes(i, level, 1, 0); continue }
		from = 1
		if (level >= 2 && nn[i] > 3) from = nn[i] - 2
		notes(i, 0, from, 1)
		if (mode == "ask") {
			wrap(question, W - 5, "   " CB GQ X " ", "     ", "")
			o[h] = o[h] " "
			return
		}
		if (mode == "pause") return
		if (mode == "live" && live != "") out("   " CD GP " " cut(live, W - 5) X)
	}
	if (mode == "live") { out(""); out(CD "Full log: " cut(shown, W - 10) X) }
}
BEGIN {
	FS = "\t"
	mode = ENVIRON["UI_A_MODE"]
	W = ENVIRON["UI_A_COLS"] - 1; if (W > 100) W = 100; if (W < 30) W = 30
	H = ENVIRON["UI_A_ROWS"] - 1
	esc = sprintf("%c", 27); cr = sprintf("%c", 13)
	if (ENVIRON["UI_A_COLOR"] == 1) {
		X = esc "[0m"; CB = esc "[1m"; CD = esc "[90m"; CG = esc "[32m"; CR = esc "[31m"; CY = esc "[33m"
	}
	EL = ENVIRON["UI_A_TERM"] == 1 ? esc "[2K" : ""
	GOK = ENVIRON["UI_A_OK"]; GFAIL = ENVIRON["UI_A_FAIL"]; GW = ENVIRON["UI_A_WARN"]
	GSKIP = ENVIRON["UI_A_SKIP"]; GQ = ENVIRON["UI_A_ASK"]; GP = ENVIRON["UI_A_PIPE"]
	ME = ENVIRON["UI_A_MORE"]; GBAR = ENVIRON["UI_A_BAR"]; GREST = ENVIRON["UI_A_BAR_REST"]
	ns = split(ENVIRON["UI_A_SPIN"], sp, " ")
	spin = ns ? sp[ENVIRON["UI_A_TICK"] % ns + 1] : "*"
	title = ENVIRON["UI_A_TITLE"]; shown = ENVIRON["UI_A_SHOWN"]; el = ENVIRON["UI_A_ELAPSED"] + 0
	question = ENVIRON["UI_A_Q"] " " ENVIRON["UI_A_SFX"]
	live = ""
}
FNR == 1 { f++ }
f == 1 && FNR > 1 { n++; st[n] = $1; ti[n] = $2; next }
f == 2 && FNR > 1 { k = $1 + 0; nn[k]++; nk[k, nn[k]] = $2; nt[k, nn[k]] = $3; na[k, nn[k]] = $4; next }
f == 3 {
	line = $0
	np = split(line, parts, cr)
	while (np > 0 && parts[np] == "") np--
	line = np ? parts[np] : ""
	gsub(esc "\\[[0-9;?]*[A-Za-z]", "", line)
	gsub(/[[:cntrl:]]/, "", line)
	if (line ~ /^### /) { live = ""; next }
	if (line ~ /^launchroom: / || line ~ /^\? / || line ~ /^[[:space:]]*$/) next
	sub(/^==> /, "", line)
	sub(/^[[:space:]]+/, "", line)
	live = line
}
END {
	build(0)
	if (mode != "final" && h > H) { build(1); if (h > H) build(2) }
	printf "%d\n", h
	for (i = 1; i <= h; i++) printf "%s%s%s", EL, o[i], (i < h ? "\n" : "")
}
'
