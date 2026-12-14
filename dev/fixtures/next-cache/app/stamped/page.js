import { useCacheValue } from '../../lib/values.js';

// Prerendered with the cached value; revalidateTag('stamp') renders it again.
export default async function Stamped() {
  const { value } = await useCacheValue();
  return (
    <main>
      <h1>Stamped</h1>
      <p id="stamp">{value}</p>
    </main>
  );
}
