#!/bin/sh
# launchroom CLI installer (docs/16-api-and-cli.md §5.3).
#
#   curl -fsSL https://github.com/vantezzen/launchroom/releases/latest/download/cli.sh | sh
#   curl -fsSL …/cli.sh | sh -s -- --version 0.4.0 --dir /usr/local/bin
#
# Options:
#   --version V        release to install (default: latest)
#   --dir DIR          where to put `launchroom` (default: ~/.local/bin)
#   --allow-unsigned   install on the checksum alone when the release has no
#                      signature or neither cosign nor Docker is there to
#                      check it (development builds only; a signature that is
#                      present but does not verify always stops the install)
#   -h, --help
#
# Downloads the archive for this OS/architecture, its release's checksum file
# and the checksum file's cosign signature from the GitHub release, verifies
# the signature against the exact release identity (with `cosign` when it is
# installed, else with the digest-pinned cosign container through Docker),
# then the archive's SHA-256. Nothing is installed outside --dir.
#
# Environment: LAUNCHROOM_RELEASE_BASE overrides the release host (mirrors,
# tests): <base>/download/v<version>/<file>. LR_ALLOW_UNSIGNED=1 is
# --allow-unsigned.

set -eu

REPO_URL="https://github.com/vantezzen/launchroom"

#include lib/style.sh
#include lib/release.sh

# Messages go to stderr. In a terminal, done lines get a ✓ and warnings and
# errors their colour (lib/style.sh); piped output stays plain words.
say() { printf '%s\n' "$*" >&2; }
ok() { if [ -t 2 ]; then say "$S_GREEN$S_OK$S_RESET $*"; else say "$*"; fi; }
warn() { say "${S_YELLOW}warning:$S_RESET $*"; }
die() { say "${S_RED}error:$S_RESET $*"; exit 1; }

usage() {
	sed -n '2,/^set -eu$/p' "$0" 2>/dev/null | sed -e '$d' -e '/^# GENERATED/,/^#$/d' -e 's/^# \{0,1\}//' >&2 || true
}

# latest_version: the tag GitHub's /releases/latest redirects to, without "v".
latest_version() {
	location=""
	if command -v curl >/dev/null 2>&1; then
		location="$(curl -fsSLI --proto '=https' -o /dev/null -w '%{url_effective}' "$REPO_URL/releases/latest")" || true
	elif command -v wget >/dev/null 2>&1; then
		location="$(wget -q -S --max-redirect=0 --spider "$REPO_URL/releases/latest" 2>&1 | sed -n 's/^ *[Ll]ocation: *//p' | tail -n 1 | tr -d '\r')" || true
	fi
	tag="${location##*/}"
	case "$tag" in
		v[0-9]*) printf '%s' "${tag#v}" ;;
		*) die "could not find the latest release (pass --version)" ;;
	esac
}

# verify_sums DIR FILE: FILE's keyless signature must name the release
# identity of $version exactly. Fails closed: without a signature, or
# without cosign or Docker to check it, only --allow-unsigned continues.
verify_sums() {
	if ! download "$base/$2.sigstore.json" "$1/$2.sigstore.json" 2>/dev/null; then
		[ "$allow_unsigned" = 1 ] || die "this release has no signature for its checksum file, so it cannot be verified. Pass --allow-unsigned to install on the checksum alone (development builds only)."
		warn "this release has no signature; continuing because of --allow-unsigned (checksum only)."
		return
	fi
	if command -v cosign >/dev/null 2>&1; then
		cosign verify-blob \
			--bundle "$1/$2.sigstore.json" \
			--certificate-identity "$SIGNER_IDENTITY$version" \
			--certificate-oidc-issuer "$SIGNER_ISSUER" \
			"$1/$2" >"$1/cosign.log" 2>&1 \
			|| { tail -n 8 "$1/cosign.log" | sed 's/^/  cosign: /' >&2; die "the checksum file's signature could not be verified for $SIGNER_IDENTITY$version (cosign's output above). Not installing."; }
	elif command -v docker >/dev/null 2>&1 && docker version >/dev/null 2>&1; then
		cosign_verify "$1" "$2" "$version"
	elif [ "$allow_unsigned" = 1 ]; then
		warn "neither cosign nor Docker is installed, so the signature was not checked; continuing because of --allow-unsigned (checksum only)."
		return
	else
		die "verifying the release signature needs cosign (https://docs.sigstore.dev/cosign/system_config/installation/) or Docker. Install one and run this again, or pass --allow-unsigned to install on the checksum alone."
	fi
	ok "Signature verified: $SIGNER_IDENTITY$version"
}

# main does all the work and is called on the last line: a download cut
# short (`curl … | sh`) defines functions at most and runs nothing.
main() {
	version="latest"
	dir="${HOME:-}/.local/bin"
	allow_unsigned="${LR_ALLOW_UNSIGNED:-0}"
	style_init 2

	while [ $# -gt 0 ]; do
		case "$1" in
			--version) [ $# -ge 2 ] || die "--version needs a value"; version="$2"; shift 2 ;;
			--version=*) version="${1#*=}"; shift ;;
			--dir) [ $# -ge 2 ] || die "--dir needs a value"; dir="$2"; shift 2 ;;
			--dir=*) dir="${1#*=}"; shift ;;
			--allow-unsigned) allow_unsigned=1; shift ;;
			-h|--help) usage; exit 0 ;;
			*) die "unknown option: $1 (see --help)" ;;
		esac
	done

	[ -n "$dir" ] || die "no install directory (set --dir)"

	os="$(uname -s)"
	case "$os" in
		Linux) os=linux ;;
		Darwin) os=darwin ;;
		*) die "unsupported system $os: download the Windows build from $REPO_URL/releases" ;;
	esac
	arch="$(uname -m)"
	case "$arch" in
		x86_64|amd64) arch=amd64 ;;
		aarch64|arm64) arch=arm64 ;;
		*) die "unsupported architecture $arch" ;;
	esac

	if [ "$version" = latest ]; then
		version="$(latest_version)"
	fi
	version="${version#v}"
	is_release_version "$version" || die "$version is not a release version"

	archive="launchroom_${version}_${os}_${arch}.tar.gz"
	sums="launchroom_${version}_SHA256SUMS"
	base="$RELEASE_BASE/download/v$version"

	tmp="$(mktemp -d 2>/dev/null || mktemp -d -t launchroom-cli)"
	trap 'rm -rf "$tmp"' EXIT INT TERM

	say "Downloading launchroom $version ($os/$arch)…"
	download "$base/$archive" "$tmp/$archive" || die "could not download $base/$archive"
	download "$base/$sums" "$tmp/$sums" || die "could not download $base/$sums"
	verify_sums "$tmp" "$sums"

	expected="$(awk -v f="$archive" '$2 == f || $2 == "*"f { print $1 }' "$tmp/$sums")"
	[ -n "$expected" ] || die "$archive is not listed in $sums"
	actual="$(sha256_of "$tmp/$archive")"
	[ "$expected" = "$actual" ] || die "checksum mismatch for $archive (expected $expected, got $actual)"

	tar -xzf "$tmp/$archive" -C "$tmp" launchroom || die "the archive has no launchroom binary"
	mkdir -p "$dir"
	cp "$tmp/launchroom" "$dir/.launchroom.new"
	chmod 0755 "$dir/.launchroom.new"
	mv -f "$dir/.launchroom.new" "$dir/launchroom"

	ok "Installed $dir/launchroom ($("$dir/launchroom" --version 2>/dev/null || echo "launchroom $version"))."
	case ":${PATH:-}:" in
		*":$dir:"*) ;;
		*) say "Add $dir to your PATH, e.g.: export PATH=\"$dir:\$PATH\"" ;;
	esac
	say "Next: launchroom login --url https://your-launchroom"
}

main "$@"
