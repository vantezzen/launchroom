import { Head } from '@inertiajs/react';
import { traceHref } from '@/features/request-trace/links';
import { TraceEmpty } from '@/features/request-trace/trace-empty';
import { TraceView } from '@/features/request-trace/trace-view';

/**
 * `/trace?t=…` (docs/23 §6): a decoded ray (X-Launchroom-Ray) drawn as
 * the request's path, or the paste field without one (and with the
 * server's answer when it couldn't read the last one), and "Find a recent
 * request" with its answer for `?url=`.
 */
export default function TracePage({
    trace,
    error,
    input,
    find,
    findInput,
}: {
    trace?: App.Data.Traces.RequestTraceData;
    error?: string;
    input?: string;
    find?: App.Data.Traces.TraceFindData | null;
    findInput?: { url: string; at: string | null };
}) {
    if (trace) {
        return (
            <>
                <Head title="Ray" />
                <TraceView key={trace.requestId} trace={trace} />
            </>
        );
    }

    return (
        <>
            <Head title="Paste a ray" />
            <TraceEmpty
                error={error}
                input={input}
                find={find}
                findInput={findInput}
            />
        </>
    );
}

TracePage.layout = {
    breadcrumbs: [{ title: 'Ray', href: traceHref() }],
};
