# launchroom.json

An optional file in the root of the repository. It describes services and their settings, and launchroom reads it with every push. Settings that aren't in the file stay in the dashboard.

Use it when the user wants settings in the repository, or when the project has the file already. A project works without it.

## Start from the current settings

```sh
launchroom config pull       # writes launchroom.json
launchroom config validate   # checks the file
launchroom config diff       # shows what it would change
```

Run `validate` and `diff` after each edit, and show the user the diff before you push.

## Example

```json
{
  "$schema": "https://launchroom.vantezzen.io/schema/launchroom.v1.json",
  "version": 1,
  "services": {
    "web": {
      "kind": "app",
      "deploy": {
        "port": 3000,
        "releaseCommand": ["npx", "prisma", "migrate", "deploy"],
        "healthcheck": { "path": "/api/health" }
      },
      "domains": ["shop.example.com"],
      "variables": {
        "LOG_LEVEL": "info",
        "STRIPE_SECRET_KEY": { "secret": true, "description": "Live key from the Stripe dashboard" }
      },
      "volumes": ["/data"],
      "connections": ["postgres"]
    },
    "postgres": { "kind": "database", "engine": "postgres", "version": "18" }
  }
}
```

## Rules

- It is strict JSON: no comments, no trailing commas, no unknown keys.
- Service keys must match the slugs in launchroom. A new key creates a new service.
- `kind` is `app`, `image`, `database`, `worker`, `cron`, `bucket` or `external`.
- Commands are lists such as `["npm", "start"]`, never one string.
- Never write a secret value. `{ "secret": true }` declares it, and the user enters the value. The file isn't applied while a required secret is missing.
- `"connections": ["postgres"]` adds the variables for the database. Don't set `DATABASE_URL` yourself.
- Removing a service from the file doesn't delete it. Removing a variable or domain that the file managed does.
- An invalid file fails the deployment. The live version keeps serving.
- Overrides for one environment go under `environments`, for example `environments.staging.services.web`.

All fields: https://launchroom.vantezzen.io/docs/config-as-code
