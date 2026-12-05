# "Old VPS" for the import sources (dev only, dev/import-sources/README.md):
# a privileged docker:dind container in which Dokploy or Coolify runs against
# its own nested Docker, the way it would on a fresh server. Same base as the
# fake servers (LR_DIND_IMAGE, deploy/pins.env).
ARG DIND_IMAGE
FROM ${DIND_IMAGE}

# What the platforms' installers expect on the host: bash, curl, jq, openssl.
# openssh-server: Coolify manages even its own host over SSH
# (host.docker.internal, root, key only); the entrypoint binds sshd to the
# nested Docker bridge, so nothing outside this container can reach it.
# (--upgrade: the base pins an older openssh-client the server package breaks.)
RUN apk add --no-cache --upgrade bash curl jq openssl openssh-server openssh-client-default openssh-client-common

COPY --chmod=0755 entrypoint.sh /usr/local/bin/launchroom-dev-src-host

ENTRYPOINT ["launchroom-dev-src-host"]
