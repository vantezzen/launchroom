'use client';
import { usePathname } from 'next/navigation';
import { useEffect } from 'react';
import { trackWhenReady } from '@/lib/analytics';

/** Counts visits to pages that don't exist, so broken links show up. */
export function NotFoundTracker() {
    const pathname = usePathname();
    useEffect(() => trackWhenReady('not-found', { path: pathname }), [pathname]);
    return null;
}
