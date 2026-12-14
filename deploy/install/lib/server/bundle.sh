# server.sh: the release bundle, downloaded and verified (docs/09 R30,
# docs/11 §3), or the compose file the dashboard embedded.

# Placeholders survive only when the script is run from a bundle, not
# downloaded from a dashboard.
unfilled() { case "$1" in *__LAUNCHROOM_*) return 0 ;; *) return 1 ;; esac; }

# fetch_bundle: downloads the signed release bundle of LR_RELEASE_VERSION,
# checks its checksum and cosign signature (exact identity for that tag)
# and sets LR_BUNDLE_DIR to the unpacked bundle. Without a signed release
# (development builds) it stops unless LR_ALLOW_UNSIGNED=1, in which case
# the compose file the dashboard embedded is used unverified.
fetch_bundle() {
	if [ -n "${LR_BUNDLE_DIR:-}" ]; then
		[ -f "$LR_BUNDLE_DIR/daemon/compose.yml" ] || die "$LR_BUNDLE_DIR is not a launchroom bundle (expected daemon/compose.yml)"
		if [ "${LR_BUNDLE_VERIFIED:-}" = 1 ]; then
			step_done "Using the bundle launchroomd verified"
		else
			warn "using the local bundle $LR_BUNDLE_DIR; it is NOT signature-verified."
			step_done "Using the bundle in $LR_BUNDLE_DIR"
		fi
		return
	fi
	if unfilled "$LR_RELEASE_VERSION" || ! is_semver "$LR_RELEASE_VERSION"; then
		[ "${LR_ALLOW_UNSIGNED:-}" = 1 ] || die "this dashboard does not name a release version, so the bundle cannot be verified. Set LR_RELEASE_VERSION, or LR_ALLOW_UNSIGNED=1 for a development build."
		warn "no release version; using the compose file from the dashboard, NOT signature-verified (LR_ALLOW_UNSIGNED=1)."
		step_done "Using the dashboard's compose file (not verified)"
		return
	fi
	base="$RELEASE_BASE/download/v$LR_RELEASE_VERSION"
	tmp="$DIR/.tmp"
	rm -rf "$tmp" && mkdir -p "$tmp/bundle"
	detail "downloading the release bundle v$LR_RELEASE_VERSION from $base"
	if ! download "$base/launchroom-deploy.tar.gz" "$tmp/bundle.tar.gz" 2>/dev/null ||
		! download "$base/launchroom-deploy.tar.gz.sha256" "$tmp/bundle.tar.gz.sha256" 2>/dev/null; then
		rm -rf "$tmp"
		[ "${LR_ALLOW_UNSIGNED:-}" = 1 ] || die "could not download release v$LR_RELEASE_VERSION from $RELEASE_BASE. Development build? Set LR_ALLOW_UNSIGNED=1 to use the dashboard's compose file unverified."
		warn "release v$LR_RELEASE_VERSION is not available; using the compose file from the dashboard, NOT signature-verified (LR_ALLOW_UNSIGNED=1)."
		step_done "Using the dashboard's compose file (not verified)"
		return
	fi
	[ "$(sha256_of "$tmp/bundle.tar.gz")" = "$(awk '{ print $1 }' "$tmp/bundle.tar.gz.sha256")" ] ||
		die "the bundle checksum does not match. Not installing."
	if download "$base/launchroom-deploy.tar.gz.sigstore.json" "$tmp/bundle.tar.gz.sigstore.json" 2>/dev/null; then
		bundle_version="$(tar -xzOf "$tmp/bundle.tar.gz" VERSION 2>/dev/null | tr -d ' \r\n' || true)"
		[ "$bundle_version" = "$LR_RELEASE_VERSION" ] || die "the bundle is version '$bundle_version', not $LR_RELEASE_VERSION. Not installing."
		detail "checking the signature with cosign"
		cosign_verify "$tmp" bundle.tar.gz "$LR_RELEASE_VERSION"
		say_plain "download verified: launchroom $LR_RELEASE_VERSION, signed by its release on GitHub"
		detail "signature: $SIGNER_IDENTITY$LR_RELEASE_VERSION"
		step_done "Downloaded launchroom $LR_RELEASE_VERSION (signature verified)"
	elif [ "${LR_ALLOW_UNSIGNED:-}" = 1 ]; then
		warn "release v$LR_RELEASE_VERSION has no signature; continuing because of LR_ALLOW_UNSIGNED=1 (checksum only)."
		step_done "Downloaded launchroom $LR_RELEASE_VERSION (checksum only)"
	else
		die "release v$LR_RELEASE_VERSION has no cosign signature. Set LR_ALLOW_UNSIGNED=1 to accept a checksum-only bundle (development builds only)."
	fi
	tar -xzf "$tmp/bundle.tar.gz" -C "$tmp/bundle"
	LR_BUNDLE_DIR="$(cd "$tmp/bundle" && pwd)"
	pinned="$(sed -n 's/^LR_DAEMON_IMAGE=//p' "$LR_BUNDLE_DIR/control-plane/images.env" | tail -n 1)"
	if [ -n "$pinned" ] && [ "$pinned" != "$LR_DAEMON_IMAGE" ]; then
		die "the dashboard's launchroomd image ($LR_DAEMON_IMAGE) is not the one release v$LR_RELEASE_VERSION pins ($pinned)."
	fi
}

write_compose() {
	if [ -n "${LR_BUNDLE_DIR:-}" ]; then
		cp "$LR_BUNDLE_DIR/daemon/compose.yml" "$DIR/compose.yml"
		return
	fi
	# The dashboard replaces the marker line below with deploy/daemon/compose.yml.
	cat >"$DIR/compose.yml" <<'LAUNCHROOM_DAEMON_COMPOSE_EOF'
#__LAUNCHROOM_DAEMON_COMPOSE__
LAUNCHROOM_DAEMON_COMPOSE_EOF
	if grep -q '^#__LAUNCHROOM_DAEMON_COMPOSE__$' "$DIR/compose.yml"; then
		die "no compose file embedded: download this script from your dashboard (/install/server.sh) or set LR_BUNDLE_DIR."
	fi
}

