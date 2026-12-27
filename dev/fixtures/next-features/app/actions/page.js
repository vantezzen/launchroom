import { revalidateTag } from 'next/cache';
import { redirect } from 'next/navigation';

async function refresh() {
  'use server';
  revalidateTag('stamp', { expire: 0 });
}

async function leave() {
  'use server';
  redirect('/cached');
}

export default function Actions() {
  return (
    <main>
      <form action={refresh}>
        <button id="refresh">Refresh</button>
      </form>
      <form action={leave}>
        <button id="leave">Leave</button>
      </form>
    </main>
  );
}
