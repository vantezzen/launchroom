# launchroom task runner. `make` / `make help` lists the targets.
#
# Everything runs in Docker: the dev stack (dev/compose.yml, project
# `launchroom-dev`), dashboard tooling (composer, artisan, npm, tests) inside the
# dev dashboard image, Go via the dev `go` image. Nothing is installed on the
# host, and nothing outside the launchroom-dev project/label is touched.

# Image and tool pins (docs/09 R31): the runtime images in
# deploy/control-plane/images.env, build/test/dev tools in deploy/pins.env.
include deploy/pins.env
GO_IMAGE       ?= $(LR_GO_IMAGE)
GOLANGCI_IMAGE ?= golangci/golangci-lint:$(LR_GOLANGCI_LINT_VERSION)
# Node for packages/* (npm packages such as the Next.js adapter).
NODE_IMAGE     ?= node:24
# Release version: the root VERSION file is the single source of truth
# (dashboard image, launchroomd ldflags, release tag v<VERSION>).
LR_VERSION := $(shell cat VERSION 2>/dev/null || echo 0.0.0)
# The dev dashboard reports $(LR_VERSION)-dev like the dev daemons (dev/compose.yml).
export LR_VERSION

SVC  ?= dashboard
ARGS ?=

# dev/.env (ports, optional UID/GID override) is plain KEY=VALUE.
-include dev/.env
LR_DEV_UID ?= $(shell id -u)
LR_DEV_GID ?= $(shell id -g)
export LR_DEV_UID LR_DEV_GID
export LR_GO_IMAGE := $(GO_IMAGE)
export LR_GOLANGCI_IMAGE := $(GOLANGCI_IMAGE)

COMPOSE       := sh dev/bin/compose.sh
# Full suites and integration runs share one machine-wide lock (dev/bin/heavy-lock.sh),
# so parallel workstreams queue instead of saturating every core. Targeted runs
# (check-dashboard, test-daemon PKG=..., -test.run) skip it.
HEAVY         = sh dev/bin/heavy-lock.sh
# Files changed under dashboard/ since the last staged checkpoint (paths relative to dashboard/).
CHANGED_DASHBOARD = $(shell git diff --name-only --relative=dashboard -- dashboard 2>/dev/null; git ls-files --others --exclude-standard -- dashboard 2>/dev/null | sed 's|^dashboard/||')
COMPOSE_MULTI := $(COMPOSE) -f dev/compose.multi.yml
# Runs a command in the dashboard container: `exec` when it is up, else a one-off `run`.
IN_DASHBOARD = if [ -n "$$($(COMPOSE) ps -q --status running dashboard 2>/dev/null)" ]; \
	then $(COMPOSE) exec dashboard $(1); else $(COMPOSE) run --rm dashboard $(1); fi

.DEFAULT_GOAL := help
.PHONY: test-next-cache go-image test-db test-dashboard-pest check-dashboard lint-templates help up up-multi down nuke logs ps shell artisan composer npm migrate seed restart-workers \
	up-backups test test-dashboard lint lint-dashboard test-daemon test-daemon-integration test-daemon-integration-rootless go lint-daemon lint-deploy gen-installers test-server-sh test-install-sh test-cli-sh test-launchroom-sh lint-workflows test-install test-cloud-init test-install-side-by-side test-update test-move dev-daemon \
	dev-enroll-2 dev-enroll-3 test-failover gen gen-protocol gen-types gen-openapi gen-cli design-tools-image device-art world-map fixtures test-next-adapter next-adapter caddy-image caddy-image-load caddy-image-pin storage-tools-image storage-tools-image-pin update-crawler-ranges \
	site-install site-dev site-build site-preview site-format lint-site test-cli lint-cli cli test-cli-e2e up-forgejo up-mcp test-git-e2e \
	test-apps fixture-gen dev-status dev-clean down-dev-extras dev-disk dev-disk-detach dev-disk-attach dev-disk-delete dev-disks dev-nfs dev-nfs-image dev-nfs-delete

help: ## Show this help
	@awk 'BEGIN {FS = ":.*## "; printf "Usage: make <target> [SVC=...] [ARGS=...]\n\n"} \
		/^[a-zA-Z0-9_-]+:.*## / {printf "  \033[36m%-16s\033[0m %s\n", $$1, $$2} \
		/^## / {printf "\n%s\n", substr($$0, 4)}' $(MAKEFILE_LIST)

dev/.env:
	cp dev/.env.example dev/.env
	@echo "Created dev/.env from dev/.env.example (edit it to change ports)."

## Dev stack

up: dev/.env ## Start the dev stack (builds images, installs deps on first run, migrates)
	$(COMPOSE) build
	@# First run on a fresh clone: vendor/ and dashboard/.env are created inside the container.
	@test -d dashboard/vendor || $(COMPOSE) run --rm --no-deps dashboard composer install --no-interaction
	@if [ ! -f dashboard/.env ]; then \
		cp dashboard/.env.example dashboard/.env && \
		$(COMPOSE) run --rm --no-deps dashboard php artisan key:generate --no-interaction; fi
	@# Key files (KEK, CP signing key, registry token key) before Zot starts: Zot
	@# verifies registry tokens with the public key from the keys volume. Never overwrites.
	@$(COMPOSE) run --rm --no-deps dashboard php artisan launchroom:keys:generate --no-interaction >/dev/null
	$(COMPOSE) up -d --wait --wait-timeout 600
	-$(COMPOSE) exec dashboard php artisan migrate --no-interaction
	@if [ -f daemon/go.mod ]; then $(MAKE) --no-print-directory dev-daemon || \
		echo "warning: daemon build failed; server-1 runs dockerd without launchroomd until \`make dev-daemon\` succeeds"; fi
	@echo ""
	@echo "dashboard  http://localhost:$${LR_DEV_DASHBOARD_PORT:-8000}"
	@echo "mailpit    http://localhost:$${LR_DEV_MAILPIT_PORT:-8025}"
	@echo "apps       http://<name>.localhost:$${LR_DEV_HTTP_PORT:-8080}  https://<name>.localhost:$${LR_DEV_HTTPS_PORT:-8443}"

up-backups: dev/.env ## Start the dev S3 target for backups (versitygw, http://versitygw:7070)
	$(COMPOSE) --profile backups up -d --wait versitygw

up-forgejo: dev/.env ## Start the dev Forgejo (git providers e2e, http://127.0.0.1:3300; docs/19 §8)
	$(COMPOSE) --profile forgejo up -d --wait forgejo

up-mcp: dev/.env go-image ## Start the MCP server at http://localhost:8000/mcp (docs/16 §7.7); again after changing its Go code
	$(COMPOSE) --profile mcp up -d --wait --force-recreate --no-deps mcp

test-git-e2e: dev/.env ## Git providers e2e against the dev Forgejo: connect, import, push → deploy, PR → preview (make up + dev-daemon)
	sh dev/git-e2e.sh

up-multi: dev/.env ## Start the dev stack plus Headscale, server-2 and server-3 (home build box behind NAT)
	$(COMPOSE_MULTI) up -d --build --wait --wait-timeout 600
	@# The first Headscale API key can only be minted inside its container; it
	@# goes to the dashboard over stdin (never argv/output), which replaces it
	@# with its own encrypted key when the mesh turns on (docs/05 §2).
	@if $(COMPOSE_MULTI) exec -T dashboard php artisan launchroom:mesh:bootstrap-key --check >/dev/null 2>&1; then \
		$(COMPOSE_MULTI) exec -T headscale headscale apikeys create --expiration 87600h 2>/dev/null | tail -n 1 | \
			$(COMPOSE_MULTI) exec -T dashboard php artisan launchroom:mesh:bootstrap-key; fi
	@# Headscale's keys are 0600 root; the dashboard's group may read them so
	@# control-plane backups include the mesh state (docs/14 §9.6).
	@$(COMPOSE_MULTI) run --rm --no-deps --user 0 -v launchroom-dev_headscale:/headscale --entrypoint sh dashboard -c \
		'for f in /headscale/noise_private.key /headscale/derp_server_private.key; do [ ! -f "$$f" ] || { chgrp $(LR_DEV_GID) "$$f" && chmod 0640 "$$f"; }; done'
	@echo "Next: make dev-enroll-2 (enrolls server-2; the mesh turns on when it joins), make dev-enroll-3 (server-3)."

# Further fake servers (dev/bin/enroll.sh): needs `make up-multi` and an
# enrolled server-1 (`make dev-enroll`); server-2's enrollment switches the
# mesh on (docs/05 §2). ROLES overrides the roles.
comma := ,
dev-enroll-2: dev/.env ## Enroll server-2's launchroomd (multi-server dev; after dev-enroll; ROLES=runtime,build)
	sh dev/bin/enroll.sh server-2 $(if $(ROLES),$(ROLES),runtime$(comma)build)

# server-3: the home build box behind NAT (role build). Its label
# location=home is set afterwards (launchroom:servers:update).
dev-enroll-3: dev/.env ## Enroll server-3 (home build box behind NAT, role build; ROLES=build)
	sh dev/bin/enroll.sh server-3 $(if $(ROLES),$(ROLES),build)

down: dev/.env ## Stop the dev stack (keeps volumes)
	$(COMPOSE_MULTI) --profile tools down --remove-orphans

# What `make up` doesn't start: the import sources, Forgejo, the backups S3,
# the up-multi servers and the website containers. Their state stays (start
# them again with their up-* target); they only stop using CPU and memory.
down-dev-extras: dev/.env ## Stop every optional dev part (import sources, Forgejo, S3, MCP server, NFS, up-multi servers, site); state is kept, but dev disks are deleted
	-@sh dev/bin/dev-disk.sh delete-all
	-@sh dev/bin/dev-nfs.sh stop
	-@$(SRC_COMPOSE) --profile dokploy --profile coolify --profile caprover --profile portainer --profile replay --profile supabase stop >/dev/null 2>&1
	-@$(COMPOSE_MULTI) --profile forgejo --profile backups --profile mcp stop forgejo versitygw mcp server-2 server-3 nat-router loadgen headscale >/dev/null 2>&1
	-@ids=$$(docker ps -q --filter label=launchroom.dev=true --filter name=launchroom-dev-site); [ -z "$$ids" ] || docker stop $$ids >/dev/null
	@echo "Optional dev parts stopped (import sources, Forgejo, S3, MCP server, NFS, up-multi servers, site), dev disks deleted."

dev-status: ## CPU, memory and disk of the dev setup, optional parts running, test databases (read-only)
	@sh dev/bin/dev-status.sh

# Run it when you finish e2e work (AGENTS.md "Tooling"). PROJECTS="slug ..."
# also deletes these projects of the dev dashboard.
dev-clean: dev/.env down-dev-extras ## Remove e2e leftovers: e2e projects (through launchroom), imports, e2e tokens, extra test DBs, unused images and build cache (PROJECTS=...)
	@PROJECTS="$(PROJECTS)" sh dev/bin/dev-clean.sh

nuke: dev/.env ## Remove ALL launchroom-dev containers, volumes, networks and images (FORCE=1 skips the prompt)
	@if [ "$(FORCE)" != "1" ]; then \
		printf "This deletes every launchroom-dev container, volume (DB, nested Docker state) and image. Continue? [y/N] "; \
		read answer; [ "$$answer" = "y" ] || [ "$$answer" = "Y" ] || { echo "Aborted."; exit 1; }; fi
	-@sh dev/bin/dev-disk.sh delete-all # else the kernel keeps their loop devices
	$(COMPOSE_MULTI) --profile tools down --volumes --remove-orphans
	@# Sweep anything left over, selected strictly by our label / compose project.
	@ids=$$(docker ps -aq --filter label=launchroom.dev=true); [ -z "$$ids" ] || docker rm -f $$ids
	@ids=$$(docker volume ls -q --filter label=launchroom.dev=true; docker volume ls -q --filter label=com.docker.compose.project=launchroom-dev); \
		[ -z "$$ids" ] || docker volume rm $$(echo "$$ids" | sort -u)
	@ids=$$(docker network ls -q --filter label=launchroom.dev=true); [ -z "$$ids" ] || docker network rm $$ids
	@ids=$$(docker image ls -q --filter label=launchroom.dev=true | sort -u); [ -z "$$ids" ] || docker image rm -f $$ids
	@echo "launchroom-dev removed."

ps: dev/.env ## Show dev stack containers
	$(COMPOSE_MULTI) ps

logs: dev/.env ## Follow logs (SVC=dashboard; SVC= for all)
	$(COMPOSE_MULTI) logs -f --tail=200 $(SVC)

shell: dev/.env ## Open a shell in a running service (SVC=dashboard)
	$(COMPOSE_MULTI) exec $(SVC) sh -c 'exec $$(command -v bash || command -v sh)'

artisan: dev/.env ## Run artisan in the dashboard container (ARGS="migrate:status")
	@$(call IN_DASHBOARD,php artisan $(ARGS))

composer: dev/.env ## Run composer in the dashboard container (ARGS="require foo/bar")
	@$(call IN_DASHBOARD,composer $(ARGS))

npm: dev/.env ## Run npm against the Linux node_modules volume (ARGS="install foo")
	$(COMPOSE) run --rm --no-deps vite /opt/launchroom-dev/with-node-modules.sh npm $(ARGS)

migrate: dev/.env ## Run dashboard migrations
	@$(call IN_DASHBOARD,php artisan migrate --no-interaction)

seed: dev/.env ## Seed the dev database
	@$(call IN_DASHBOARD,php artisan db:seed --no-interaction)

restart-workers: dev/.env ## Restart horizon, reverb and scheduler (pick up PHP code changes)
	$(COMPOSE) restart horizon reverb scheduler

# The Go tools image bakes in the host UID/GID; rebuilding is a fast cache hit
# but guarantees the image matches the cache volumes' ownership.
go-image: dev/.env
	@$(COMPOSE) build -q go

dev-daemon: dev/.env go-image ## Rebuild launchroomd; the fake servers restart it automatically
	@# restic (pinned, checksum-verified) next to launchroomd binary, before launchroomd restarts.
	$(COMPOSE) run --rm --no-deps -T go sh -s -- /out/restic < dev/go/fetch-restic.sh
	$(COMPOSE) run --rm --no-deps -e CGO_ENABLED=0 go sh build.sh /out $(LR_VERSION)-dev

# Enrolls server-1's launchroomd as the control-plane server (docs/03 §3,
# dev/bin/enroll.sh). Needs `make up` and a finished /setup.
dev-enroll: dev/.env ## Enroll server-1's launchroomd with the local dashboard (after /setup)
	@sh dev/bin/enroll.sh server-1

# Multi-server failover test (dev/failover-test/failover.sh):
# needs `make up-multi`, the three fake servers enrolled (dev-enroll,
# dev-enroll-2, dev-enroll-3) and launchroomd built. Takes ~10 minutes; kills
# and restores server-2, server-3 and the control plane. Evidence in
# dev/failover-test/out/.
test-failover: dev/.env ## Failover test: 3 servers, kills under load, redeploy (needs up-multi + all servers enrolled)
	sh dev/failover-test/failover.sh

dev-setup-token: dev/.env ## Print a first-run setup URL for the local dashboard
	@$(COMPOSE) exec -T dashboard php artisan launchroom:setup-token

## Quality

test: test-dashboard test-daemon ## Run all tests and checks

# TEST_DB lets parallel workstreams use separate databases, e.g.
# `make test-dashboard TEST_DB=launchroom_test_ui`. Must start with launchroom_test.
# Full Pest runs are parallel (LR_TOOL_CPUS workers): Laravel gives every
# worker its own copy, $(TEST_DB)_test_<n>, created on first use.
TEST_DB ?= launchroom_test

test-db: dev/.env
	@case "$(TEST_DB)" in launchroom_test|launchroom_test_[a-z0-9]*) ;; *) echo "TEST_DB must be launchroom_test or launchroom_test_<suffix>"; exit 2;; esac
	@$(COMPOSE) up -d --wait postgres >/dev/null
	@$(COMPOSE) exec -T postgres psql -U launchroom -d postgres -tAc "SELECT 1 FROM pg_database WHERE datname='$(TEST_DB)'" | grep -q 1 \
		|| $(COMPOSE) exec -T postgres createdb -U launchroom -O launchroom "$(TEST_DB)"

# After a parallel run with a workstream's own TEST_DB, its worker copies
# ($(TEST_DB)_test_<n>) go: the default database keeps them for the next run.
DROP_TEST_WORKERS = $(if $(filter launchroom_test,$(TEST_DB)),,; for db in $$($(COMPOSE) exec -T postgres psql -U launchroom -d postgres -tAc "SELECT datname FROM pg_database WHERE datname ~ '^$(TEST_DB)_test_[0-9]+$$'"); do $(COMPOSE) exec -T postgres dropdb -U launchroom --if-exists "$$db" >/dev/null 2>&1; done)

test-dashboard: dev/.env test-db ## Dashboard: FULL gate (vp check, tsc, pint, rector, phpstan, all tests). Heavy: run once at integration, not per change
	@status=0; $(HEAVY) test-dashboard $(COMPOSE) run --rm -e LR_TEST_DATABASE=$(TEST_DB) -e LR_TEST_PROCESSES=$(LR_TOOL_CPUS) test composer ci:check || status=$$?$(DROP_TEST_WORKERS); exit $$status

check-dashboard: dev/.env test-db ## Dashboard: targeted checks on FILES="app/X.php tests/Feature/XTest.php ..." (paths relative to dashboard/; default: everything changed since the last checkpoint). Pint/rector/phpstan on them, tsc, Pest on the test files + ARGS="--filter=..."
	$(COMPOSE) run --rm -e LR_TEST_DATABASE=$(TEST_DB) -e FILES="$(strip $(if $(FILES),$(FILES),$(CHANGED_DASHBOARD)))" -e ARGS="$(ARGS)" test sh /opt/launchroom-dev/check-changed.sh

test-dashboard-pest: dev/.env test-db ## Dashboard: only Pest (ARGS="--filter=Deploy" etc.; TEST_DB as above). Without ARGS: the full suite, in parallel (heavy)
	@status=0; $(if $(strip $(ARGS)),,$(HEAVY) test-dashboard-pest )$(COMPOSE) run --rm -e LR_TEST_DATABASE=$(TEST_DB) test php vendor/bin/pest $(if $(strip $(ARGS)),$(ARGS),--parallel --processes=$(LR_TOOL_CPUS) --max-batch-size=40) || status=$$?$(if $(strip $(ARGS)),,$(DROP_TEST_WORKERS)); exit $$status

lint: lint-dashboard lint-daemon lint-deploy lint-workflows ## Run all linters

lint-templates: dev/.env test-db ## Templates: schema, digest-pinned images, the Compose allow-list (docs/17 §3.3)
	$(COMPOSE) run --rm -e LR_TEST_DATABASE=$(TEST_DB) test php artisan launchroom:templates:lint

lint-dashboard: dev/.env ## Dashboard: pint --test, phpstan, vp check, tsc
	$(COMPOSE) run --rm --no-deps test sh -c 'composer lint:check && composer types:check && npm run check && npm run types:check'

PKG ?= ./...
test-daemon: dev/.env go-image ## launchroomd: go test -race $(PKG) (PKG=./internal/foo/... for a targeted run; the full run is heavy)
	$(if $(filter ./...,$(PKG)),$(HEAVY) test-daemon )$(COMPOSE) run --rm --no-deps go go test -race $(PKG)

# launchroom CLI (cli/, docs/16-api-and-cli.md): its own Go module, built and
# tested in the same Go tools container as launchroomd.
test-cli: dev/.env go-image ## CLI: go test -race -count=1 ./... (cli/)
	$(COMPOSE) run --rm --no-deps -w /src/cli go go test -race -count=1 ./...

lint-cli: dev/.env ## CLI: golangci-lint run (cli/)
	$(COMPOSE) run --rm --no-deps -w /src/cli golangci-lint golangci-lint run ./...

# launchroom-caddy's own modules: the request trace (deploy/images/caddy/lrtrace,
# docs/23 §3), hibernation (deploy/images/caddy/lrwake, docs/24 §6), rate
# limits (deploy/images/caddy/lrratelimit, D147) and bot protection
# (deploy/images/caddy/lrbotcheck, D158). Each is
# its own Go module, tested in the same Go tools container.
CADDY_MODULES := lrtrace lrwake lrratelimit lrbotcheck
test-caddy-module: dev/.env go-image ## launchroom-caddy modules: go test -race ./... (deploy/images/caddy/lrtrace, lrwake, lrratelimit, lrbotcheck)
	@set -e; for m in $(CADDY_MODULES); do echo "== $$m"; $(COMPOSE) run --rm --no-deps -w /src/deploy/images/caddy/$$m go go test -race ./...; done

# The search engines' published address ranges the bot check trusts (D158),
# pinned in the module like the Cloudflare ranges in launchroomd: refresh
# before a release, review the diff, run make test-caddy-module.
CRAWLER_RANGES := googlebot=https://developers.google.com/static/search/apis/ipranges/googlebot.json \
	bingbot=https://www.bing.com/toolbox/bingbot.json \
	applebot=https://search.developer.apple.com/applebot.json \
	duckduckbot=https://duckduckgo.com/duckduckbot.json
update-crawler-ranges: dev/.env go-image ## Download the search engines' address ranges into deploy/images/caddy/lrbotcheck/crawlers
	@$(COMPOSE) run --rm --no-deps -v "$(CURDIR)/deploy/images/caddy/lrbotcheck/crawlers:/crawlers" go sh -c 'set -e; for e in $(CRAWLER_RANGES); do n=$${e%%=*}; u=$${e#*=}; curl -fsSL --max-time 30 -o /crawlers/$$n.json.new "$$u"; mv /crawlers/$$n.json.new /crawlers/$$n.json; echo "$$n: $$(grep -c Prefix /crawlers/$$n.json) ranges"; done'

lint-caddy-module: dev/.env ## launchroom-caddy modules: golangci-lint run (deploy/images/caddy/lrtrace, lrwake, lrratelimit, lrbotcheck)
	@set -e; for m in $(CADDY_MODULES); do echo "== $$m"; $(COMPOSE) run --rm --no-deps -w /src/deploy/images/caddy/$$m golangci-lint golangci-lint run --config /src/daemon/.golangci.yml ./...; done

# CLI_OS/CLI_ARCH default to this machine (cross-compiled in Linux, CGO off).
CLI_OS   ?= $(shell uname -s | tr '[:upper:]' '[:lower:]')
CLI_ARCH ?= $(shell uname -m | sed -e 's/x86_64/amd64/' -e 's/aarch64/arm64/')

cli: dev/.env go-image ## CLI: build launchroom for this machine into cli/bin/ (CLI_OS/CLI_ARCH override)
	$(COMPOSE) run --rm --no-deps -w /src/cli -e CGO_ENABLED=0 -e GOOS=$(CLI_OS) -e GOARCH=$(CLI_ARCH) go \
		go build -trimpath -ldflags "-s -w -X main.version=$(LR_VERSION)-dev" -o bin/launchroom ./cmd/launchroom
	@echo "cli/bin/launchroom ($(CLI_OS)/$(CLI_ARCH))"

test-cli-e2e: dev/.env go-image ## CLI: end-to-end against the running dev stack (make up; signs in through the device flow)
	sh dev/cli-e2e.sh

# Integration tests run INSIDE the ephemeral dind-test daemon container (its
# network + PID namespaces, like launchroomd on a real server). The test binary is
# built in the go container into the itest-bin volume, then executed in
# dind-test; dind-test is removed afterwards (its image cache volume stays).
# ITEST=<name> runs the integration suite in its own compose project
# (launchroom-dev-itest-<name>: own dind-test, itest-bin and Go caches), so
# parallel workstreams don't kill each other's runs.
ITEST ?=
ITEST_COMPOSE = $(COMPOSE)$(if $(ITEST), -p launchroom-dev-itest-$(ITEST))
# After a run the test daemon keeps only its pulled images (the next run's
# cache): the tests' containers, volumes (BuildKit's state included), build
# cache and the images the tests built go, so dind-test-docker doesn't grow
# run by run. ARGS=-test.short skips the tests that take minutes each (full
# framework builds, every database engine) for a quick pass; the full gate runs them.
ITEST_PRUNE = docker ps -aq | xargs -r docker rm -f; docker volume prune -af; docker builder prune -af; docker image prune -f

test-daemon-integration: dev/.env go-image ## launchroomd: integration tests against an ephemeral dind Docker daemon (ITEST=<name> isolates parallel runs)
	$(ITEST_COMPOSE) --profile tools up -d --wait --wait-timeout 120 dind-test
	@# launchroom's Caddy build (make caddy-image) for the multi-edge test; skipped when absent.
	@if docker image inspect $(CADDY_DEV_IMAGE) >/dev/null 2>&1; then docker save $(CADDY_DEV_IMAGE) | $(ITEST_COMPOSE) --profile tools exec -T dind-test docker load -q; fi
	@# The storage helpers' image (make storage-tools-image) for the storage tests; skipped when absent.
	@if docker image inspect $(STORAGE_TOOLS_DEV_IMAGE) >/dev/null 2>&1; then docker save $(STORAGE_TOOLS_DEV_IMAGE) | $(ITEST_COMPOSE) --profile tools exec -T dind-test docker load -q; fi
	@# The NFS server (make dev-nfs-image) for the network storage tests; skipped when absent.
	@if docker image inspect $(NFS_DEV_IMAGE) >/dev/null 2>&1; then docker save $(NFS_DEV_IMAGE) | $(ITEST_COMPOSE) --profile tools exec -T dind-test docker load -q; fi
	@# The fake server (built by make up) for the tests with two servers; skipped when absent.
	@if docker image inspect $(DIND_DEV_IMAGE) >/dev/null 2>&1; then docker save $(DIND_DEV_IMAGE) | $(ITEST_COMPOSE) --profile tools exec -T dind-test docker load -q; fi
	$(ITEST_COMPOSE) run --rm --no-deps -e CGO_ENABLED=0 go sh -c 'go test -c -tags integration -o /itest/integration.test ./test/integration && sh build.sh /itest && cp /src/dev/zot/config.json /itest/zot-config.json && rm -rf /itest/fixtures && mkdir -p /itest/fixtures && cp /src/dev/import-sources/data/supabase-platform.sql /src/dev/import-sources/data/supabase.sql /itest/fixtures/ && rm -rf /itest/deploy && mkdir -p /itest/deploy && cp -r /src/deploy/install /src/deploy/daemon /src/deploy/control-plane /itest/deploy/'
	$(ITEST_COMPOSE) run --rm --no-deps -T go sh -s -- /itest/restic < dev/go/fetch-restic.sh
	@status=0; $(if $(findstring -test.run,$(ARGS)),,$(HEAVY) test-daemon-integration )$(ITEST_COMPOSE) --profile tools exec -T dind-test /opt/launchroom/bin/integration.test -test.v -test.timeout 120m $(ARGS) || status=$$?; \
		$(ITEST_COMPOSE) --profile tools exec -T dind-test sh -c '$(ITEST_PRUNE)' >/dev/null 2>&1; \
		$(ITEST_COMPOSE) --profile tools rm --stop --force dind-test >/dev/null 2>&1; \
		$(if $(ITEST),$(ITEST_COMPOSE) --profile tools down -v >/dev/null 2>&1;) exit $$status

# Rootless Docker (D49, docs/11 §3.2): the same integration binary, run as a
# host-network container of a docker:dind-rootless daemon (RootlessKit's
# network namespace, like launchroomd on a rootless server) with
# dockerd-guard in front of the rootless socket and RootlessKit's API for
# the edge ports; only the TestRootless* tests (deploy, routing from outside
# through the exposed ports, nftables and the mesh client). ITEST=<name> isolates it.
ITEST_ROOTLESS_RUN = export DOCKER_HOST=unix:///run/user/1000/docker.sock && mkdir -p /tmp/lr-runner/tmp && cp /opt/launchroom/bin/integration.test /tmp/lr-runner/ && \
	tar -C /tmp/lr-runner -cf - . | docker import - lr-itest-runner:1 >/dev/null && \
	rm -rf /tmp/lr-runner && outer=$$(hostname -i | cut -d" " -f1) && api=$$(ls /tmp/rootlesskit*/api.sock /run/user/1000/dockerd-rootless/api.sock 2>/dev/null | head -n 1) && \
	docker run --rm --network host --pid host --cap-add NET_ADMIN --label launchroom.dev=true \
		-v /run/user/1000/docker.sock:/var/run/docker.sock -v $$api:/run/rootlesskit/api.sock \
		-e LR_ITEST_ROOTLESS=1 -e LR_GUARD_ROOTLESSKIT_API=/run/rootlesskit/api.sock -e LR_ITEST_OUTER_IP=$$outer \
		lr-itest-runner:1 /integration.test -test.v -test.timeout 20m -test.run TestRootless $(ARGS)

test-daemon-integration-rootless: dev/.env go-image ## launchroomd: TestRootless* against an ephemeral docker:dind-rootless daemon (ITEST=<name> isolates parallel runs)
	$(ITEST_COMPOSE) --profile tools up -d --wait --wait-timeout 180 dind-rootless-test
	$(ITEST_COMPOSE) run --rm --no-deps -e CGO_ENABLED=0 go sh -c 'go test -c -tags integration -o /itest/integration.test ./test/integration'
	@status=0; $(ITEST_COMPOSE) --profile tools exec -T dind-rootless-test sh -c '$(ITEST_ROOTLESS_RUN)' || status=$$?; \
		$(ITEST_COMPOSE) --profile tools rm --stop --force dind-rootless-test >/dev/null 2>&1; \
		$(if $(ITEST),$(ITEST_COMPOSE) --profile tools down -v >/dev/null 2>&1;) exit $$status

# launchroom's edge Caddy (deploy/images/caddy): xcaddy build with the Redis
# storage and DNS modules, for this machine's platform, labelled. `make
# caddy-image-load` puts it into the dev fake servers and prints the digest
# to pin (LR_SYSTEM_IMAGE_DIGESTS on the servers, LAUNCHROOM_CADDY_IMAGE on
# the dashboard; docs/11-installation-and-dev.md).
CADDY_DEV_IMAGE ?= launchroom-dev-caddy:dev

caddy-image: ## Build launchroom's Caddy image (xcaddy, pinned modules) as launchroom-dev-caddy:dev
	docker buildx build --load --label launchroom.dev=true -t $(CADDY_DEV_IMAGE) -f deploy/images/caddy/Dockerfile deploy/images/caddy

caddy-image-load: dev/.env ## Load launchroom-dev-caddy:dev into the dev fake servers and print its digest
	@for svc in $$($(COMPOSE_MULTI) ps --services --status running | grep '^server-'); do \
		docker save $(CADDY_DEV_IMAGE) | $(COMPOSE_MULTI) exec -T $$svc docker load -q >/dev/null && \
		echo "$$svc: $$($(COMPOSE_MULTI) exec -T $$svc docker image inspect $(CADDY_DEV_IMAGE) --format '{{index .RepoDigests 0}}')"; \
	done

# Pins the loaded launchroom-dev-caddy:dev for the dev stack (host config
# only, like a real server's): LR_DEV_SYSTEM_IMAGE_DIGESTS for the fake
# servers' launchroomd and LR_DEV_CADDY_IMAGE for the dashboard, written to
# dev/.env. `make up` (or up-multi) recreates them with the pin; edges then
# run the web firewall (docs/22 §6.1). Remove both lines to go back to stock Caddy.
caddy-image-pin: caddy-image-load ## Pin the loaded launchroom-dev-caddy:dev on the dev servers and the dashboard (dev/.env)
	@ref=$$($(COMPOSE) exec -T server-1 docker image inspect $(CADDY_DEV_IMAGE) --format '{{index .RepoDigests 0}}') || exit 1; \
	digest=$${ref#*@}; \
	case "$$digest" in sha256:*) ;; *) echo "no digest for $(CADDY_DEV_IMAGE) on server-1: $$ref"; exit 1;; esac; \
	others=$$(sed -n 's/^LR_DEV_SYSTEM_IMAGE_DIGESTS=//p' dev/.env | tr ',' '\n' | grep -v '^caddy=\|^$$' | sed 's/^/,/' | tr -d '\n'); \
	grep -v '^LR_DEV_SYSTEM_IMAGE_DIGESTS=\|^LR_DEV_CADDY_IMAGE=' dev/.env > dev/.env.tmp; \
	echo "LR_DEV_SYSTEM_IMAGE_DIGESTS=caddy=$$digest$$others" >> dev/.env.tmp; \
	echo "LR_DEV_CADDY_IMAGE=docker.io/library/launchroom-dev-caddy@$$digest" >> dev/.env.tmp; \
	mv dev/.env.tmp dev/.env; \
	echo "pinned launchroom-dev-caddy@$$digest in dev/.env; run \`make up\` (or up-multi) to apply"

# The storage helpers' image (D170, deploy/images/storage-tools). launchroomd
# asks for it by its published name, so the dev servers get it under that name.
STORAGE_TOOLS_DEV_IMAGE ?= launchroom-dev-storage-tools:dev
NFS_DEV_IMAGE = launchroom-dev-nfs:dev
DIND_DEV_IMAGE := launchroom-dev-dind:dev
STORAGE_TOOLS_NAME = ghcr.io/vantezzen/launchroom-storage-tools:dev

storage-tools-image: ## Build launchroom's storage tools image as launchroom-dev-storage-tools:dev
	docker buildx build --load --label launchroom.dev=true -t $(STORAGE_TOOLS_DEV_IMAGE) -f deploy/images/storage-tools/Dockerfile daemon

storage-tools-image-pin: dev/.env ## Load launchroom-dev-storage-tools:dev into the dev fake servers and pin it (dev/.env)
	@digest=; for svc in $$($(COMPOSE_MULTI) ps --services --status running | grep '^server-'); do \
		docker save $(STORAGE_TOOLS_DEV_IMAGE) | $(COMPOSE_MULTI) exec -T $$svc docker load -q >/dev/null || exit 1; \
		$(COMPOSE_MULTI) exec -T $$svc docker tag $(STORAGE_TOOLS_DEV_IMAGE) $(STORAGE_TOOLS_NAME) || exit 1; \
		ref=$$($(COMPOSE_MULTI) exec -T $$svc docker image inspect $(STORAGE_TOOLS_NAME) --format '{{index .RepoDigests 0}}') || exit 1; digest=$${ref#*@}; \
	done; \
	case "$$digest" in sha256:*) ;; *) echo "no dev server runs, or it has no digest for the image"; exit 1;; esac; \
	others=$$(sed -n 's/^LR_DEV_SYSTEM_IMAGE_DIGESTS=//p' dev/.env | tr ',' '\n' | grep -v '^storage=\|^$$' | sed 's/$$/,/' | tr -d '\n'); \
	grep -v '^LR_DEV_SYSTEM_IMAGE_DIGESTS=' dev/.env > dev/.env.tmp; \
	echo "LR_DEV_SYSTEM_IMAGE_DIGESTS=$${others}storage=$$digest" >> dev/.env.tmp; \
	mv dev/.env.tmp dev/.env; \
	echo "pinned launchroom-storage-tools@$$digest in dev/.env; run \`make up\` (or up-multi) to apply"

# Disks for the fake servers (dev/bin/dev-disk.sh, docs/11 §6): sparse files as
# loop disks. The first one restarts the server with dockerd-guard and disks
# on. `make down-dev-extras` deletes them all.
SERVER ?= server-1
dev-disk: dev/.env ## Attach a new disk to a fake server (SERVER=server-1 SIZE=3 FS=blank|ext4|xfs|btrfs)
	@sh dev/bin/dev-disk.sh add $(SERVER) $(or $(SIZE),3) $(or $(FS),blank)

dev-disk-detach: dev/.env ## Pull a fake server's disk, its data stays (SERVER=server-1 DISK=1)
	@sh dev/bin/dev-disk.sh detach $(SERVER) "$(DISK)"

dev-disk-attach: dev/.env ## Put a pulled disk back (SERVER=server-1 DISK=1)
	@sh dev/bin/dev-disk.sh attach $(SERVER) "$(DISK)"

dev-disk-delete: dev/.env ## Delete a fake server's disk and its data (SERVER=server-1 DISK=1)
	@sh dev/bin/dev-disk.sh delete $(SERVER) "$(DISK)"

dev-disks: dev/.env ## List the fake servers' disks
	@sh dev/bin/dev-disk.sh list

# An NFS server for the fake servers (dev/bin/dev-nfs.sh, docs/11 §6).
dev-nfs: dev/.env ## Start the dev NFS server (address "nfs", port 2049, folder "/")
	@sh dev/bin/dev-nfs.sh up

dev-nfs-image: dev/.env ## Build the NFS server's image for the network storage integration tests
	@$(COMPOSE) --profile nfs build nfs

dev-nfs-delete: dev/.env ## Delete the dev NFS server and its files (only while no fake server has it mounted)
	@sh dev/bin/dev-nfs.sh delete

go: dev/.env go-image ## launchroomd: run a go command in the Go tools container (ARGS="get example.com/mod@v1.2.3")
	@# GOPATH in the home dir: the sum database cache ($$GOPATH/pkg/sumdb) must be writable.
	$(COMPOSE) run --rm --no-deps -e GOPATH=/home/launchroom/go go go $(ARGS)

lint-daemon: dev/.env ## launchroomd: golangci-lint run $(PKG) (PKG=./internal/foo/... for a targeted run)
	$(if $(filter ./...,$(PKG)),$(HEAVY) lint-daemon )$(COMPOSE) run --rm --no-deps golangci-lint golangci-lint run $(PKG)

SHELLCHECK_IMAGE ?= $(LR_SHELLCHECK_IMAGE)
BUSYBOX_IMAGE ?= $(LR_BUSYBOX_IMAGE)

SHELL_SCRIPTS = deploy/install/install.sh deploy/install/server.sh deploy/install/cli.sh deploy/install/splice.sh deploy/actions/launchroom/run.sh \
	deploy/install/lib/release.sh deploy/control-plane/launchroom \
	deploy/test/lib.sh deploy/test/e2e-install.sh deploy/test/e2e-cloud-init.sh deploy/test/e2e-update.sh deploy/test/e2e-move.sh deploy/test/e2e-side-by-side.sh deploy/test/e2e-docker-host.sh \
	deploy/test/server-sh-test.sh deploy/test/install-sh-test.sh deploy/test/launchroom-sh-test.sh deploy/test/cli-sh-test.sh deploy/test/ui-sh-test.sh deploy/test/hardening-real.sh \
	deploy/release/build-bundle.sh deploy/release/check-pinned-images.sh deploy/release/check-pins.sh \
	release.sh daemon/build.sh dev/bin/compose.sh dev/bin/enroll.sh dev/bin/dev-disk.sh dev/bin/dev-nfs.sh dev/nfs/start.sh dev/dind/disks.sh dev/bin/checks.sh dev/bin/heavy-lock.sh dev/bin/dev-status.sh dev/bin/dev-clean.sh \
	dev/cli-e2e.sh dev/git-e2e.sh dev/next-e2e.sh dev/go/fetch-restic.sh \
	dev/apps-e2e.sh dev/apps-e2e/fixture-gen.sh dev/apps-e2e/lib.sh $(wildcard dev/apps-e2e/gen/*.sh dev/apps-e2e/cases/*.sh)

lint-deploy: ## Install bundle and tooling: shellcheck, generated installers up to date, pin copies, digest-pinned release Dockerfiles
	docker run --rm --label launchroom.dev=true -v "$(CURDIR):/repo:ro" -w /repo $(SHELLCHECK_IMAGE) -s sh -x $(SHELL_SCRIPTS)
	@# install.sh, server.sh and cli.sh match deploy/install/src + lib (make gen-installers).
	docker run --rm --label launchroom.dev=true -v "$(CURDIR)/deploy:/mnt:ro" $(BUSYBOX_IMAGE) sh /mnt/install/splice.sh --check
	@# Pins: copies match images.env / pins.env; release Dockerfiles pull by digest only (docs/09 R31).
	docker run --rm --label launchroom.dev=true -v "$(CURDIR):/repo:ro" -w /repo $(BUSYBOX_IMAGE) sh -c 'sh deploy/release/check-pins.sh && sh deploy/release/check-pinned-images.sh'

gen-installers: ## Install bundle: build install.sh, server.sh and cli.sh from deploy/install/src and lib (docs/11 §2.1e)
	docker run --rm --label launchroom.dev=true --user $(LR_DEV_UID):$(LR_DEV_GID) -v "$(CURDIR)/deploy:/mnt" $(BUSYBOX_IMAGE) sh /mnt/install/splice.sh

# server.sh's platform branches (macOS engines, refused setups, Linux layout)
# with stubbed uname/docker in a throwaway busybox container (D53).
test-server-sh: ## Install bundle: unit tests of server.sh's macOS/Linux branches (stubbed docker, busybox)
	docker run --rm --label launchroom.dev=true -v "$(CURDIR)/deploy:/mnt:ro" $(BUSYBOX_IMAGE) sh /mnt/test/server-sh-test.sh

# install.sh's host preparation (Docker and inotify prompts, update channel)
# and plain output with stubbed docker/curl/sysctl, a file as terminal and a
# fake /proc/sys; then the progress view (lib/ui.sh) with a pseudo-terminal.
test-install-sh: ## Install bundle: unit tests of install.sh's prompts, update channel and output, and of the progress view (stubs, busybox)
	docker run --rm --label launchroom.dev=true -v "$(CURDIR)/deploy:/mnt:ro" $(BUSYBOX_IMAGE) sh /mnt/test/install-sh-test.sh
	docker run --rm -t --label launchroom.dev=true -v "$(CURDIR)/deploy:/mnt:ro" $(BUSYBOX_IMAGE) sh /mnt/test/ui-sh-test.sh

# cli.sh's signature verification: refuses to install without a verified
# signature unless --allow-unsigned (stubbed curl/cosign, busybox).
test-cli-sh: ## Install bundle: unit tests of cli.sh's release verification (stubs, busybox)
	docker run --rm --label launchroom.dev=true -v "$(CURDIR)/deploy:/mnt:ro" $(BUSYBOX_IMAGE) sh /mnt/test/cli-sh-test.sh

# ./launchroom ps and console: names, options and what reaches docker (stubs).
test-launchroom-sh: ## Install bundle: unit tests of ./launchroom ps and console (stubbed docker, busybox)
	docker run --rm --label launchroom.dev=true -v "$(CURDIR)/deploy:/mnt:ro" $(BUSYBOX_IMAGE) sh /mnt/test/launchroom-sh-test.sh

ACTIONLINT_IMAGE ?= $(LR_ACTIONLINT_IMAGE)

lint-workflows: ## GitHub Actions workflows: actionlint (with its shellcheck integration)
	docker run --rm --label launchroom.dev=true -v "$(CURDIR):/repo:ro" -w /repo $(ACTIONLINT_IMAGE) -color

# Fresh-install e2e (deploy/test/e2e-install.sh): builds the production
# dashboard, launchroom-caddy and daemon images (launchroomd with the caddy
# digest compiled in, like a release), starts an ephemeral privileged
# docker:dind "VPS" (labelled launchroom.dev=true, no host ports, removed
# afterwards; KEEP=1 keeps it), loads the images into it and runs install.sh +
# uninstall there. Needs internet in the VPS for postgres/valkey/zot pulls.
test-install: lint-deploy test-server-sh test-install-sh test-cli-sh test-launchroom-sh ## Install bundle: e2e fresh install + uninstall inside an ephemeral dind VPS
	$(HEAVY) test-install sh deploy/test/e2e-install.sh

# Unattended install e2e (deploy/test/e2e-cloud-init.sh, D179): the docs'
# cloud-init block run by the distribution's own cloud-init in a systemd
# container without Docker (Debian and Ubuntu): a stopped first boot, the
# install, a third run. Same images and rules as test-install (KEEP=1,
# SKIP_BUILD=1; DISTROS="debian:13" for others).
test-cloud-init: lint-deploy test-install-sh ## Install bundle: e2e unattended install through cloud-init on Debian and Ubuntu (systemd containers)
	$(HEAVY) test-cloud-init sh deploy/test/e2e-cloud-init.sh

# Side-by-side e2e (deploy/test/e2e-side-by-side.sh, D141): a dind VPS in
# swarm mode with a stand-in "dokploy-traefik" on 80/443; install.sh
# --side-by-side, the standby edge on loopback, sign-in over
# http://localhost:8000 in Chromium, Firefox and WebKit (proof V3), the
# refused switch, the user's stop, Switch now with the signed check, Switch
# back and uninstall (the old proxy and the swarm untouched). Same images and
# rules as test-install (KEEP=1, SKIP_BUILD=1).
test-install-side-by-side: lint-deploy test-install-sh ## Install bundle: e2e side-by-side install, switch and switch back (dind VPS)
	$(HEAVY) test-install-side-by-side sh deploy/test/e2e-side-by-side.sh

# Docker host e2e (deploy/test/e2e-docker-host.sh, D142, D143): a dind VPS
# running a plain Compose project (app, Postgres, Redis, a volume) and a
# stand-in proxy on 80/443; install.sh --side-by-side with dockerd-guard,
# ./launchroom host-inspection on --volumes, the import as a Docker host
# through the dashboard's Actions: Postgres and Redis through the import
# relay, the volume as a stopped-source copy (checksums, the foreign volume
# unchanged), then the side-by-side switch. Same images and rules as
# test-install (KEEP=1, SKIP_BUILD=1).
test-install-docker-host: lint-deploy ## Install bundle: e2e Docker host import on the same server (relay, volume copy) and the switch (dind VPS)
	$(HEAVY) test-install-docker-host sh deploy/test/e2e-docker-host.sh

test-update: lint-deploy dev/.env ## Control-plane update e2e: install 1.0.0, update to 1.1.0 from the dashboard, roll back a broken 1.2.0 (dind VPS)
	$(HEAVY) test-update sh deploy/test/e2e-update.sh

# Move e2e (deploy/test/e2e-move.sh, docs/14 §13): the control plane with its
# apps, data and domain moves from dind VPS A to B (install.sh --move), then a
# regular server C moves to D. Same images and rules as test-install
# (labelled, no host ports, removed afterwards; KEEP=1, SKIP_BUILD=1).
test-move: lint-deploy ## Move e2e: control plane A → B (install.sh --move), then server C → D (dind VPSes)
	$(HEAVY) test-move sh deploy/test/e2e-move.sh

## Packages

# packages/next-adapter (@vantezzen/launchroom-next-adapter) builds and tests
# in a throwaway node container (labelled; npm cache in the named volume
# launchroom-dev-npm-cache). Files it creates are handed back to the host user.
NPM_CACHE_VOLUME := launchroom-dev-npm-cache
NODE_RUN = docker run --rm --label launchroom.dev=true \
	--mount type=volume,src=$(NPM_CACHE_VOLUME),dst=/root/.npm,volume-label=launchroom.dev=true \
	-v "$(CURDIR)/packages/next-adapter:/w" -w /w

test-next-adapter: ## Next.js adapter package: npm ci, tsc build, node:test unit tests (in Docker)
	$(NODE_RUN) $(NODE_IMAGE) sh -c 'npm ci --no-audit --no-fund && npm test; s=$$?; chown -R $(LR_DEV_UID):$(LR_DEV_GID) node_modules dist; exit $$s'

# Vendors the built adapter into launchroomd (daemon/internal/build/nextadapter):
# the Next.js preset writes these files into the Railpack build step, so builds
# never fetch the adapter from npm. SHA256SUMS pins the exact bytes.
next-adapter: test-next-adapter ## Next.js adapter: build, test and vendor dist/ into launchroomd (updates SHA256SUMS)
	$(NODE_RUN) -v "$(CURDIR)/daemon/internal/build/nextadapter:/vendor" $(NODE_IMAGE) sh -c '\
		rm -rf /vendor/assets && mkdir -p /vendor/assets/dist/cache && cp dist/*.js dist/*.cjs /vendor/assets/dist/ && cp dist/cache/*.mjs /vendor/assets/dist/cache/ && \
		node -e "const p=require(\"./package.json\");process.stdout.write(JSON.stringify({name:p.name,version:p.version,type:\"module\",main:\"./dist/index.js\",license:p.license},null,2)+\"\\n\")" > /vendor/assets/package.json && \
		cd /vendor/assets && find . -type f | sed "s|^\./||" | LC_ALL=C sort | xargs sha256sum > /vendor/SHA256SUMS && \
		chown -R $(LR_DEV_UID):$(LR_DEV_GID) /vendor/assets /vendor/SHA256SUMS'
	@echo "Vendored $$(sed -n 's/.*\"version\": \"\(.*\)\".*/\1/p' daemon/internal/build/nextadapter/assets/package.json) into daemon/internal/build/nextadapter."

## Website

# site/ (@vantezzen/launchroom-site): the public website and user docs at
# launchroom.vantezzen.io, a plain Next.js app (fumadocs; docs/21). The targets
# only wrap its npm scripts (dev, build, start, check) in a throwaway node
# container: the repo is mounted read-only (prebuild refreshes the installer
# and JSON Schemas in site/public from it), site/ read-write, node_modules and
# the Next build/cache live in labelled named volumes. Files it creates on the
# host are handed back to the host user. CPU capped like the other tool
# containers (LR_TOOL_CPUS).
LR_TOOL_CPUS   ?= 4
LR_DEV_SITE_PORT ?= 3200
SITE_GENERATED = .source next-env.d.ts public/install public/schema public/devices package-lock.json
SITE_RUN = docker run --rm --label launchroom.dev=true --cpus $(LR_TOOL_CPUS) \
	--mount type=volume,src=$(NPM_CACHE_VOLUME),dst=/root/.npm,volume-label=launchroom.dev=true \
	--mount type=volume,src=launchroom-dev-site-node-modules,dst=/repo/site/node_modules,volume-label=launchroom.dev=true \
	--mount type=volume,src=launchroom-dev-site-next,dst=/repo/site/.next,volume-label=launchroom.dev=true \
	-v "$(CURDIR):/repo:ro" -v "$(CURDIR)/site:/repo/site" -w /repo/site -e NEXT_TELEMETRY_DISABLED=1
# Hands the generated files back to the host user; SITE_CHOWN exits with the
# previous command's status, SITE_CHOWN_KEEP keeps it in $$s.
SITE_CHOWN_KEEP = s=$$?; for f in $(SITE_GENERATED); do [ ! -e "$$f" ] || chown -R $(LR_DEV_UID):$(LR_DEV_GID) "$$f"; done
SITE_CHOWN = $(SITE_CHOWN_KEEP); exit $$s
SITE_DEPS = if [ -f package-lock.json ]; then npm ci --no-audit --no-fund; else npm install --no-audit --no-fund; fi

site-install: ## Website: install site/ dependencies (npm ci; writes package-lock.json on the first run)
	$(SITE_RUN) --name launchroom-dev-site-install $(NODE_IMAGE) sh -c '$(SITE_DEPS); $(SITE_CHOWN)'

site-dev: ## Website: dev server (npm run dev) on http://127.0.0.1:$(LR_DEV_SITE_PORT) (LR_DEV_SITE_PORT in dev/.env)
	$(SITE_RUN) -it --name launchroom-dev-site -p 127.0.0.1:$(LR_DEV_SITE_PORT):3000 $(NODE_IMAGE) \
		sh -c '[ -x node_modules/.bin/next ] || $(SITE_DEPS); npm run dev -- -H 0.0.0.0 -p 3000; $(SITE_CHOWN)'

site-build: ## Website: production build (npm run build) into the launchroom-dev-site-next volume
	$(SITE_RUN) --name launchroom-dev-site-build $(NODE_IMAGE) sh -c '[ -x node_modules/.bin/next ] || $(SITE_DEPS); npm run build; $(SITE_CHOWN)'

site-preview: ## Website: npm run build && npm run start on http://127.0.0.1:$(LR_DEV_SITE_PORT), in the background
	$(SITE_RUN) -d --name launchroom-dev-site-preview -p 127.0.0.1:$(LR_DEV_SITE_PORT):3000 $(NODE_IMAGE) \
		sh -c '[ -x node_modules/.bin/next ] || $(SITE_DEPS); npm run build; $(SITE_CHOWN_KEEP); [ $$s -eq 0 ] && exec npm run start -- -H 0.0.0.0 -p 3000'
	@echo "site preview  http://127.0.0.1:$(LR_DEV_SITE_PORT)  (builds first; logs: docker logs -f launchroom-dev-site-preview; stop: docker rm -f launchroom-dev-site-preview)"

site-format: ## Website: format site/ with Prettier
	$(SITE_RUN) --name launchroom-dev-site-format $(NODE_IMAGE) sh -c '[ -x node_modules/.bin/next ] || $(SITE_DEPS); npm run format; s=$$?; chown -R $(LR_DEV_UID):$(LR_DEV_GID) app components lib scripts *.json *.mjs *.md 2>/dev/null; exit $$s'

lint-site: ## Website: typecheck, ESLint and Prettier check of site/
	$(SITE_RUN) --name launchroom-dev-site-lint $(NODE_IMAGE) sh -c '[ -x node_modules/.bin/next ] || $(SITE_DEPS); npm run check; $(SITE_CHOWN)'

## Code generation

gen: gen-protocol gen-types gen-openapi gen-cli ## Run all generators (protocol schemas, TS types, OpenAPI, CLI enums, wayfinder routes)
	@$(call IN_DASHBOARD,php artisan wayfinder:generate --with-form)

gen-protocol: dev/.env go-image ## Generate protocol JSON Schemas + signing/sealing test vectors from Go types, and refresh the site's copies
	$(COMPOSE) run --rm --no-deps go sh -c 'go generate ./internal/state && go test ./internal/identity -run TestSigningVectors -update && go test ./internal/sealed -run TestSealingVectors -update'
	$(SITE_RUN) --name launchroom-dev-site-sync $(NODE_IMAGE) sh -c 'node scripts/sync-public.mjs; $(SITE_CHOWN)'

gen-types: dev/.env ## Generate TypeScript types from PHP Data objects, the enums' vocabulary and launchroomd's grammars (protocol vocabulary)
	@$(call IN_DASHBOARD,php artisan launchroom:protocol-vocabulary)
	@$(call IN_DASHBOARD,php artisan typescript:transform)
	@$(call IN_DASHBOARD,php artisan launchroom:vocabulary)

gen-openapi: dev/.env ## Regenerate the public API's OpenAPI document (dashboard/resources/api/openapi.json, docs/16)
	@$(call IN_DASHBOARD,php artisan launchroom:api:openapi)

gen-cli: dev/.env go-image ## Regenerate the CLI's API enums from the OpenAPI document (cli/internal/api/enums_gen.go) and the AI-editor table fixture (protocol/fixtures/cli/mcp-clients.json)
	$(COMPOSE) run --rm --no-deps -w /src/cli go sh -c 'go test ./internal/api -run TestEnumsMatchOpenAPI -update && go test ./internal/mcpclients -run TestClientsFixture -update'

## Design assets

# Tool image for the device art and world map generators (Python + Pillow/numpy/scipy).
DESIGN_TOOLS_IMAGE := launchroom-dev-device-art
DESIGN_TOOLS_RUN = docker run --rm --label launchroom.dev=true --user $(LR_DEV_UID):$(LR_DEV_GID)

design-tools-image:
	@docker build -q --label launchroom.dev=true -t $(DESIGN_TOOLS_IMAGE) dashboard/scripts/device-art >/dev/null

device-art: design-tools-image ## Rebuild the device cut-outs in dashboard/public/images/devices from docs/design/devices (offline)
	@mkdir -p dashboard/public/images/devices
	$(DESIGN_TOOLS_RUN) --network none -v "$(CURDIR)/docs/design/devices:/src:ro" \
		-v "$(CURDIR)/dashboard/public/images/devices:/out" -v "$(CURDIR)/dashboard/resources/js/components/devices:/ts" \
		-v "$(CURDIR)/dashboard/scripts/device-art:/work:ro" \
		$(DESIGN_TOOLS_IMAGE) python /work/process.py

world-map: design-tools-image ## Regenerate the dotted world map (Natural Earth 110 m) for ServerMap (downloads the data)
	$(DESIGN_TOOLS_RUN) -v "$(CURDIR)/dashboard/scripts/world-map:/work:ro" \
		-v "$(CURDIR)/dashboard/resources/js/components/map:/out" \
		$(DESIGN_TOOLS_IMAGE) python /work/build.py

## Fixtures

fixtures: dev/.env ## List fixture apps with their git-fixtures clone URLs and SHAs (rescans dev/fixtures; rebuilds git-fixtures if its code changed)
	@echo "Fixture apps in dev/fixtures/ (see dev/fixtures/README.md):"
	@if [ -n "$$($(COMPOSE) ps -q --status running git-fixtures 2>/dev/null)" ]; then \
		$(COMPOSE) up -d --build --wait git-fixtures >/dev/null 2>&1 || echo "(could not rebuild git-fixtures; listing the running one)"; \
		$(COMPOSE) exec -T git-fixtures wget -qO- http://127.0.0.1:8080/ | tr '{' '\n' | \
			sed -n 's/.*"name":"\([^"]*\)","sha":"\([^"]*\)","cloneUrl":"\([^"]*\)".*/  \1  \3  \2/p'; \
	else \
		ls -1 dev/fixtures | grep -v README.md | sed 's/^/  /'; \
		echo "(start the dev stack to serve them over git: make up)"; \
	fi

fixture-gen: ## Generate a pristine sample app with its framework's generator into dev/fixtures/NAME (NAME=all: every recipe in dev/apps-e2e/gen; pinned in deploy/pins.env)
	@test -n "$(NAME)" || { echo "usage: make fixture-gen NAME=<name>|all" >&2; exit 2; }
	sh dev/apps-e2e/fixture-gen.sh $(NAME)

test-next-cache: dev/.env ## Shared Next.js cache e2e (D155): e2e-next-cache at two replicas, revalidateTag on one reaches the other (make up + dev-daemon; KEEP=1 keeps the project)
	sh dev/next-cache-e2e.sh

test-next-features: dev/.env ## Next.js hosting e2e (D171): e2e-next-features at two replicas, real address, streaming, images, files of the previous version after an update (make up + dev-daemon; KEEP=1 keeps the project)
	sh dev/next-e2e.sh

test-apps: dev/.env ## Sample apps end to end: import each fixture with no settings, deploy, assert from outside, pr-1 preview (APPS="next16-stock …"|all; make up + dev-daemon)
	@test -n "$(APPS)" || { echo "usage: make test-apps APPS=\"<fixture> …\"|all" >&2; exit 2; }
	APPS="$(APPS)" sh dev/apps-e2e.sh


## Import sources (dev only: Dokploy, Coolify, CapRover and Portainer in dind "old VPS" containers, dev/import-sources/README.md)

.PHONY: up-import-sources seed-import-sources down-import-sources lint-import-sources up-import-replay down-import-replay up-import-supabase down-import-supabase

# Default: the two phase-1 panels; CapRover and Portainer by name (SRC=caprover, SRC=portainer).
SRC ?= dokploy coolify
SRC_COMPOSE := docker compose --project-directory dev/import-sources --env-file deploy/pins.env --env-file dev/.env -f dev/import-sources/compose.yml
SRC_PINS := $(foreach v,$(filter LR_SRC_%,$(.VARIABLES)),-e $(v)=$($(v)))

up-import-sources: dev/.env ## Start and install the import sources one at a time (SRC=dokploy|coolify|caprover|portainer, default dokploy and coolify; needs `make up`)
	@docker network inspect launchroom-dev_default >/dev/null 2>&1 || { echo "the dev stack's network is missing: run \`make up\` first" >&2; exit 1; }
	@for s in $(SRC); do \
		case "$$s" in dokploy|coolify|caprover|portainer) ;; *) echo "SRC must be dokploy, coolify, caprover or portainer, not $$s" >&2; exit 2;; esac; \
		echo "== $$s"; \
		$(SRC_COMPOSE) --profile $$s up -d --build --wait --wait-timeout 180 $$s || exit 1; \
		docker exec $(SRC_PINS) launchroom-dev-src-$$s bash /src/$$s/install.sh || exit 1; \
	done

seed-import-sources: ## Seed the running import sources through their APIs and record the API fixtures (SRC=dokploy|coolify|caprover|portainer)
	@for s in $(SRC); do \
		docker container inspect launchroom-dev-src-$$s >/dev/null 2>&1 || { echo "skipping $$s (not running: make up-import-sources SRC=$$s)"; continue; }; \
		echo "== $$s"; \
		docker exec $(SRC_PINS) -e LR_DEV_UID=$(LR_DEV_UID) -e LR_DEV_GID=$(LR_DEV_GID) launchroom-dev-src-$$s bash /src/$$s/seed.sh || exit 1; \
		docker exec -e LR_DEV_UID=$(LR_DEV_UID) -e LR_DEV_GID=$(LR_DEV_GID) launchroom-dev-src-$$s bash /src/$$s/record.sh || exit 1; \
	done

down-import-sources: ## Remove the import-source containers and their volumes (SRC=dokploy|coolify|caprover|portainer)
	$(SRC_COMPOSE) $(foreach s,$(SRC),--profile $(s)) rm --stop --force -v $(SRC)
	@for s in $(SRC); do docker volume ls -q --filter label=launchroom.dev=true --filter label=com.docker.compose.project=launchroom-dev-src | grep "^launchroom-dev-src_$$s-" | xargs -r docker volume rm; done

up-import-replay: dev/.env ## Start the replay server for Heroku, Vercel, Netlify and Render imports and seed its database (dev/import-sources/README.md; needs `make up`)
	@docker network inspect launchroom-dev_default >/dev/null 2>&1 || { echo "the dev stack's network is missing: run \`make up\` first" >&2; exit 1; }
	$(SRC_COMPOSE) --profile replay up -d --wait --wait-timeout 120 replay
	docker exec launchroom-dev-src-replay-db sh /src/replay/seed.sh
	@echo "Replay server: http://launchroom-dev-src-replay:8080 (dashboard: LAUNCHROOM_IMPORT_DEV_REPLAY_URL)"
	@echo "Heroku backup link: http://$$(docker inspect -f '{{(index .NetworkSettings.Networks "launchroom-dev_default").IPAddress}}' launchroom-dev-src-replay):8080/files/heroku-private.dump"

up-import-supabase: dev/.env ## Start the dev Supabase "cloud" database for Supabase imports through the replay server (dev/import-sources/README.md; needs `make up-import-replay`)
	$(SRC_COMPOSE) --profile supabase up -d --wait --wait-timeout 300 supabase-db
	docker exec launchroom-dev-src-supabase-db sh /src/supabase/seed.sh
	@echo "Supabase pooler (replayed): $$(docker inspect -f '{{(index .NetworkSettings.Networks "launchroom-dev_default").IPAddress}}' launchroom-dev-src-supabase-db):5432"

down-import-supabase: ## Remove the dev Supabase database and its volume
	$(SRC_COMPOSE) --profile supabase rm --stop --force -v supabase-db
	@docker volume ls -q --filter label=launchroom.dev=true --filter label=com.docker.compose.project=launchroom-dev-src | grep "^launchroom-dev-src_supabase-db$$" | xargs -r docker volume rm

down-import-replay: ## Remove the replay server, its database and their volumes
	$(SRC_COMPOSE) --profile replay rm --stop --force -v replay replay-db replay-certs
	@docker volume ls -q --filter label=launchroom.dev=true --filter label=com.docker.compose.project=launchroom-dev-src | grep "^launchroom-dev-src_replay-" | xargs -r docker volume rm

lint-import-sources: ## Shellcheck the import-source scripts (bash, run inside the containers)
	docker run --rm --label launchroom.dev=true -v "$(CURDIR):/repo:ro" -w /repo $(SHELLCHECK_IMAGE) -x \
		dev/import-sources/host/entrypoint.sh dev/import-sources/lib.sh dev/import-sources/topology.sh \
		$(wildcard dev/import-sources/dokploy/*.sh dev/import-sources/coolify/*.sh dev/import-sources/caprover/*.sh dev/import-sources/portainer/*.sh dev/import-sources/replay/*.sh dev/import-sources/supabase/*.sh)
