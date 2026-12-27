import Image from 'next/image';
import Link from 'next/link';

import { Counter } from '../components/counter.js';
import photo from '../public/photo.png';

export default function Home() {
  return (
    <main>
      <h1>Hello from launchroom (next-features)</h1>
      <Counter />
      <Image id="photo" src={photo} alt="Gradient" width={800} />
      <Image id="photo-public" src="/photo.png" alt="Gradient" width={400} height={250} />
      <p>
        <Link href="/stream">Stream</Link>, <Link href="/cached">Cached</Link>, <Link href="/actions">Actions</Link>
      </p>
    </main>
  );
}
