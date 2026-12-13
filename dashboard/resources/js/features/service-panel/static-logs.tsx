import { Link } from '@inertiajs/react';
import { ScrollText } from 'lucide-react';
import { EmptyState } from '@/components/patterns/empty-state';
import { Button } from '@/components/ui/button';

/**
 * The Logs tab of a static site (D149): it runs no container, so there are
 * no server logs; its requests are on Analytics.
 */
export function StaticLogs({ analyticsHref }: { analyticsHref: string }) {
    return (
        <EmptyState
            icon={ScrollText}
            className="m-5"
            action={
                <Button asChild variant="outline">
                    <Link href={analyticsHref}>Open Analytics</Link>
                </Button>
            }
        >
            Static sites have no server logs. Requests are on Analytics.
        </EmptyState>
    );
}
