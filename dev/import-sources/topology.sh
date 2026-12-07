#!/bin/bash
# Names, hosts and fake credentials of the seeded import sources. Fixed values
# (dev only, never reuse them), so the recorded fixtures are stable and the
# same password shows up wherever the platforms repeat it.
# shellcheck disable=SC2034 # sourced by the seeds

# Dokploy: owner login of the panel (http://127.0.0.1:3010).
DOKPLOY_OWNER_EMAIL=owner@shop.example
DOKPLOY_OWNER_PASSWORD=Dev-owner-pass-1
# appName prefixes. Dokploy appends a random 6-character suffix; the result is
# the Swarm service name and the hostname on dokploy-network. The seed writes
# the real names to .state/dokploy.env.
DOKPLOY_SHOP_DB_APPNAME=shop-db
DOKPLOY_SHOP_REDIS_APPNAME=shop-cache
DOKPLOY_SHOP_WEB_APPNAME=shop-web
DOKPLOY_SHOP_WORKER_APPNAME=shop-worker
DOKPLOY_BLOG_WEB_APPNAME=blog-web
DOKPLOY_TOOLS_APPNAME=tools-stack
DOKPLOY_SHOP_DB_EXTERNAL_PORT=5433
DOKPLOY_BACKUP_BUCKET=dokploy-backups

SHOP_DB_PASSWORD=Shop-pg-dev-2f7c9a41
BLOG_DB_PASSWORD=Blog-pg-dev-91d3e5c0
SHOP_REDIS_PASSWORD=Shop-redis-dev-5b8e1d07
SHOP_SESSION_SECRET=dev-session-secret-0f4b8c2e6a1d9f37
TOOLS_DB_PASSWORD=Tools-pg-dev-6c0a2b9e
TOOLS_ADMIN_TOKEN=dev-tools-admin-token-3e9d7c1a
LEGACY_MYSQL_PASSWORD=Crm-mysql-dev-8e2a4f10
LEGACY_MYSQL_ROOT_PASSWORD=Crm-mysql-root-dev-1b7c3d9e
LEGACY_MARIADB_PASSWORD=Wiki-maria-dev-5f0e6a2c
LEGACY_MARIADB_ROOT_PASSWORD=Wiki-maria-root-dev-9d4b1e73
LEGACY_MONGO_PASSWORD=Events-mongo-dev-2c8f5a06

# Coolify: root login of the panel (http://127.0.0.1:8010).
COOLIFY_ROOT_EMAIL=owner@acme.example
COOLIFY_ROOT_PASSWORD=Dev-owner-pass-1!
COOLIFY_DB_PUBLIC_PORT=5434
ACME_DB_PASSWORD=Acme-pg-dev-4d1e8b72
ACME_STAGING_DB_PASSWORD=Acme-stg-pg-dev-7a3f0c55
ACME_SECRET_KEY=dev-acme-secret-key-8b2f6e0d4c1a
ACME_LOCKED_STRIPE_KEY=sk_test_dev_locked_51Hx9e2LmQ
ANALYTICS_DB_PASSWORD=Analytics-pg-dev-0e5d9a3b

# CapRover: dashboard password (http://127.0.0.1:3011; the installer's default
# captain42 is changed by the seed) and the one-click Postgres's published port.
CAPROVER_PASSWORD=Dev-captain-pass-1
CAPROVER_ROOT_DOMAIN=caprover.example.test
CAPROVER_DB_HOST_PORT=5435
NOTES_DB_PASSWORD=Notes-pg-dev-3a9c7e15
NOTES_REDIS_PASSWORD=Notes-redis-dev-6b1d4f82
NOTES_SESSION_SECRET=dev-notes-session-5e2a9c7d1f0b

# Portainer: admin login (http://127.0.0.1:9010) and the standalone database's published port.
PORTAINER_ADMIN_USER="admin"
PORTAINER_ADMIN_PASSWORD=Dev-portainer-pass-1
PORTAINER_DB_HOST_PORT=5436
INVENTORY_DB_PASSWORD=Inventory-pg-dev-8d2f5b90
LEDGER_DB_PASSWORD=Ledger-pg-dev-1c7e4a36
INVENTORY_API_KEY=dev-inventory-api-key-4f8b2d6e
