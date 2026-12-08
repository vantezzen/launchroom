'use client';
import { usePathname } from 'next/navigation';
import { useEffect } from 'react';
import { track } from '@/lib/analytics';

/** What a copied code block is, without sending its text. */
function kindOf(code: string): 'install' | 'server-join' | 'cli' | 'other' {
    if (code.includes('/install/server.sh')) return 'server-join';
    if (code.includes('launchroom.vantezzen.io/install')) return 'install';
    if (/^\s*(sudo\s+)?(\.\/)?launchroom\s/m.test(code)) return 'cli';
    return 'other';
}

/**
 * Counts the copy buttons of the docs' code blocks. fumadocs renders them
 * without a callback, so one listener on the document picks up their clicks.
 */
export function DocsCopyTracker() {
    const pathname = usePathname();

    useEffect(() => {
        function onClick(event: MouseEvent) {
            const button = (event.target as Element | null)?.closest('figure button[aria-label="Copy Text"]');
            const code = button?.closest('figure')?.querySelector('pre')?.textContent;
            if (code) track('docs-code-copy', { kind: kindOf(code), page: pathname });
        }
        document.addEventListener('click', onClick);
        return () => document.removeEventListener('click', onClick);
    }, [pathname]);

    return null;
}
