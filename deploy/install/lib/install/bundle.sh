# install.sh step 2: the release bundle, downloaded and verified (docs/09
# R30, docs/11 §2.1), or the one --bundle names. Sets BUNDLE to the
# unpacked bundle.

# resolve_unstable: VERSION = the newest published release, pre-releases
# included. GitHub's "latest" skips pre-releases, so read the release list
# (newest first) and take the first tag that is a semantic version.
resolve_unstable() {
	list="$(download "$RELEASES_API" - 2>/dev/null)" || die "could not read the release list from $RELEASES_API"
	newest="$(printf '%s' "$list" | grep -o '"tag_name"[[:space:]]*:[[:space:]]*"v[^"]*"' |
		sed 's/.*"v\([^"]*\)"$/\1/' | while IFS= read -r v; do
		if is_semver "$v"; then printf '%s\n' "$v"; break; fi
	done)"
	[ -n "$newest" ] || die "no release found in $RELEASES_API"
	VERSION="$newest"
	say "--unstable: installing $VERSION, the newest release including pre-releases"
}

# verify_signature DIR: DIR/bundle.tar.gz must carry the release signature
# of the version it says it is (its VERSION file, grammar-checked first,
# then bound by the signature) and, unless installing latest, the asked one.
verify_signature() {
	bundle_version="$(tar -xzOf "$1/bundle.tar.gz" VERSION 2>/dev/null | tr -d ' \r\n' || true)"
	is_semver "$bundle_version" || die "the bundle has no valid VERSION. Not installing."
	if [ "$VERSION" != "latest" ] && [ "$bundle_version" != "$VERSION" ]; then
		die "asked for version $VERSION but the bundle is version $bundle_version. Not installing."
	fi
	cosign_verify "$1" bundle.tar.gz "$bundle_version"
}

fetch_bundle() {
	if [ -n "$BUNDLE" ]; then
		[ -f "$BUNDLE/control-plane/compose.yml" ] || die "$BUNDLE is not a launchroom bundle (expected control-plane/compose.yml)"
		BUNDLE="$(cd "$BUNDLE" && pwd)"
		if [ "${LR_INSTALL_SUPERVISED:-}" = 1 ]; then
			# Handed over by this installer itself (supervised_update), which
			# checked the bundle before.
			say "updating from the bundle the installer checked ($BUNDLE)"
		elif [ "${LR_BUNDLE_VERIFIED:-}" = 1 ]; then
			# Started by launchroomd's update supervisor, which verified this
			# bundle against the pinned release identity (docs/11 §4).
			say "using the release bundle verified by launchroomd ($BUNDLE)"
		elif [ "$MOVE_CONTINUE" = 1 ] && [ "$BUNDLE" = "$(move_option bundle)" ]; then
			# `./launchroom move continue`: the bundle this move started
			# with (a downloaded one was verified then, and stays in the
			# install folder until the move finished).
			say "continuing with the bundle this move started with ($BUNDLE)"
		else
			warn "using the local bundle $BUNDLE; it is NOT signature-verified."
		fi
		step_done "Using the bundle in $BUNDLE"
		return
	fi

	[ "$UNSTABLE" = 0 ] || resolve_unstable
	if [ "$VERSION" = "latest" ]; then base="$RELEASE_BASE/latest/download"; else base="$RELEASE_BASE/download/v$VERSION"; fi
	tmp="$DIR/.tmp"
	rm -rf "$tmp" && mkdir -p "$tmp/bundle"
	detail "downloading the release bundle ($VERSION) from $base"
	download "$base/launchroom-deploy.tar.gz" "$tmp/bundle.tar.gz" || die "could not download $base/launchroom-deploy.tar.gz"
	download "$base/launchroom-deploy.tar.gz.sha256" "$tmp/bundle.tar.gz.sha256" || die "could not download the bundle checksum"
	[ "$(sha256_of "$tmp/bundle.tar.gz")" = "$(awk '{ print $1 }' "$tmp/bundle.tar.gz.sha256")" ] ||
		die "the bundle checksum does not match. Not installing."

	# Releases are signed by .github/workflows/release.yml (cosign keyless +
	# SLSA provenance, docs/09 R30). A signature that is present must verify;
	# only a release without one can be accepted, and only with --allow-unsigned.
	if download "$base/launchroom-deploy.tar.gz.sigstore.json" "$tmp/bundle.tar.gz.sigstore.json" 2>/dev/null; then
		detail "checking the signature with cosign"
		verify_signature "$tmp"
		say_plain "download verified: launchroom $bundle_version, signed by its release on GitHub"
		detail "signature: $SIGNER_IDENTITY$bundle_version ($SIGNER_ISSUER)"
		step_done "Downloaded launchroom $bundle_version (signature verified)"
	elif [ "$ALLOW_UNSIGNED" = 1 ]; then
		warn "this release has no signature; continuing because of --allow-unsigned. The bundle was only checksum-verified."
		step_done "Downloaded launchroom (checksum only)"
	else
		die "this release has no cosign signature, so it cannot be verified. Re-run with --allow-unsigned to accept a checksum-only bundle (development builds only)."
	fi
	tar -xzf "$tmp/bundle.tar.gz" -C "$tmp/bundle"
	BUNDLE="$(cd "$tmp/bundle" && pwd)"
}
