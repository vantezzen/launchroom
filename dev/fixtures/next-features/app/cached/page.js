import { cacheLife, cacheTag } from 'next/cache';

async function stamp() {
  'use cache';
  cacheLife({ stale: 300, revalidate: 5, expire: 3600 });
  cacheTag('stamp');
  return crypto.randomUUID();
}

export default async function Cached() {
  return <p id="stamp">{await stamp()}</p>;
}
