// The deployment id the shared cache prefixes its keys with. The adapter
// overwrites this file with the build's deploymentId when it installs the
// handlers into the project (install.ts); null falls back to
// NEXT_DEPLOYMENT_ID at runtime.
export const deploymentId: string | null = null;
