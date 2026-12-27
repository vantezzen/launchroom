# syntax=docker/dockerfile:1@sha256:4edf897a3ffa55b89f906fc8cc78afdb3f1834cc9c7083565e611a8a7d5fe99e
# ghcr.io/vantezzen/launchroom-storage-tools: the one program of the storage
# helpers (D170, docs/09 §6.7) and the mkfs.ext4 it runs for a new disk. No
# shell, no package manager. dockerd-guard runs it only by the digest its own
# release pins, with fixed commands and no network.
#
# Build (from the repo root; the context is the Go module):
#   docker build -f deploy/images/storage-tools/Dockerfile daemon

# GO_IMAGE and ALPINE_IMAGE are copies of deploy/pins.env (check-pins.sh).
ARG GO_IMAGE=golang:1.27@sha256:69a66737734b5ce5a8fd0d5f4a6f2cfa052d4c5771d9617947b0603680551deb
ARG ALPINE_IMAGE=docker.io/library/alpine:3.23@sha256:469c9ea410b9215eaee7976ba6c0639039b444be8e5d638f7abbada189971eb2

FROM --platform=$BUILDPLATFORM ${GO_IMAGE} AS build
ARG TARGETOS
ARG TARGETARCH
WORKDIR /src
COPY go.mod go.sum ./
RUN --mount=type=cache,target=/go/pkg/mod go mod download
COPY . .
RUN --mount=type=cache,target=/go/pkg/mod \
    --mount=type=cache,target=/root/.cache/go-build \
    CGO_ENABLED=0 GOOS="$TARGETOS" GOARCH="$TARGETARCH" go build -trimpath -buildvcs=false -ldflags "-s -w" -o /storage-tools ./cmd/storage-tools

# mkfs.ext4 with the libraries ldd names, its configuration, and nothing else.
FROM ${ALPINE_IMAGE} AS mkfs
RUN set -eu; \
    apk add --no-cache e2fsprogs; \
    mkdir -p /out/sbin /out/etc; \
    cp -L /sbin/mkfs.ext4 /out/sbin/mkfs.ext4; \
    cp /etc/mke2fs.conf /out/etc/mke2fs.conf; \
    ldd /sbin/mkfs.ext4 | grep -o '/[^ ]*' | sort -u | while read -r lib; do mkdir -p "/out$(dirname "$lib")"; cp -L "$lib" "/out$lib"; done

FROM scratch
ARG VERSION=0.0.0-dev
LABEL org.opencontainers.image.title="launchroom-storage-tools" \
      org.opencontainers.image.description="launchroom's helpers for disks and storages" \
      org.opencontainers.image.source="https://github.com/vantezzen/launchroom" \
      org.opencontainers.image.version="${VERSION}"
COPY --from=mkfs /out/ /
COPY --from=build /storage-tools /storage-tools
USER 0:0
ENTRYPOINT ["/storage-tools"]
