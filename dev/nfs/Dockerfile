# An NFS 4.1/4.2 server for Storage (D170): `make dev-nfs` and the
# integration tests, which start several with other settings (start.sh) and
# use iproute2 and nftables to wire them up and to make them go silent.
# The base comes from deploy/pins.env (LR_ALPINE_IMAGE, passed by make).
ARG ALPINE_IMAGE
FROM ${ALPINE_IMAGE}
RUN apk add --no-cache nfs-utils iproute2 nftables
COPY --chmod=0755 start.sh /start.sh
VOLUME /export
HEALTHCHECK --interval=2s --timeout=3s --start-period=20s CMD ["grep", "-qv", "^0$", "/proc/fs/nfsd/threads"]
ENTRYPOINT ["/start.sh"]
