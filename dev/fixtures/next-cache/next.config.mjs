// cacheComponents turns on 'use cache' (the cacheHandlers API); unstable_cache
// and the prerendered page use the cacheHandler API. No cacheHandler here:
// launchroom's adapter sets both when LAUNCHROOM_NEXT_CACHE=redis.
/** @type {import('next').NextConfig} */
const nextConfig = { cacheComponents: true };

export default nextConfig;
