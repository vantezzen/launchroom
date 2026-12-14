# Colours and symbols of the installers' output (docs/11 §2.1e), shared by
# lib/ui.sh and cli.sh. Colour only says what a symbol already says: ✓ done,
# ✗ failed, ! warning (docs/design-system.md).

# shellcheck disable=SC2034 # not every includer uses every one
S_RESET="" S_BOLD="" S_DIM="" S_RED="" S_GREEN="" S_YELLOW=""
# shellcheck disable=SC2034
S_OK="✓" S_FAIL="✗" S_WARN="!" S_SKIP="–" S_ASK="?" S_PIPE="│" S_MORE="…"
# shellcheck disable=SC2034
S_BAR="━" S_BAR_REST="─" S_SPIN="◐ ◓ ◑ ◒"

# style_init FD: colours when FD is a terminal, NO_COLOR is unset or empty
# (no-color.org) and TERM isn't dumb; without colour the rest of the
# progress bar is a lighter line. ASCII symbols on the Linux console, whose
# font has none of the others.
# shellcheck disable=SC2034
style_init() {
	S_RESET="" S_BOLD="" S_DIM="" S_RED="" S_GREEN="" S_YELLOW="" S_BAR_REST="─"
	if [ -t "$1" ] && [ -z "${NO_COLOR:-}" ] && [ "${TERM:-dumb}" != dumb ]; then
		_s_esc="$(printf '\033')"
		S_RESET="${_s_esc}[0m" S_BOLD="${_s_esc}[1m" S_DIM="${_s_esc}[90m"
		S_RED="${_s_esc}[31m" S_GREEN="${_s_esc}[32m" S_YELLOW="${_s_esc}[33m"
		S_BAR_REST="━"
	fi
	if [ "${TERM:-}" = linux ]; then
		S_OK="+" S_FAIL="x" S_SKIP="-" S_PIPE="|" S_MORE="..." S_BAR="#" S_BAR_REST="-" S_SPIN='- \ | /'
	fi
	return 0
}
