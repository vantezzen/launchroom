# Laravel's skeleton for Rust (github.com/laravel/rust) at a pinned commit, as
# "Use this template" or a clone gives it. Only the skeleton's notes for
# coding assistants are left out, so they aren't read as this repository's.
# stage: LR_FIXTURE_NODE_IMAGE skeleton
# shellcheck shell=sh disable=SC2164,SC2103,SC1091 # stages run under set -e (_lib.sh)

skeleton() {
	cd /work/app
	git init -q
	git fetch -q --depth 1 https://github.com/laravel/rust.git "$LR_FIXTURE_LARAVEL_RUST_SHA"
	git checkout -q FETCH_HEAD
	rm -rf .git .agents AGENTS.md CLAUDE.md
}
