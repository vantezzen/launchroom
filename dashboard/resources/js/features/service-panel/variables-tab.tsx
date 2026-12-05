import { useRef } from 'react';
import { useFocusSetting } from '@/features/service-settings/use-focus-setting';
import { VariablesSection } from '@/features/service-settings/variables-section';

/**
 * The panel's Variables tab (D121, docs/08 §2): the variables editor on
 * its own, right after Logs, where people look for it. Settings search
 * results for variables land here with `?focus=` (import-env, raw-env).
 */
export function VariablesTab({
    route,
}: {
    route: [project: string, environment: string, service: string];
}) {
    const root = useRef<HTMLDivElement>(null);
    useFocusSetting(root, 'variables');

    return (
        <div ref={root} data-settings-page="variables">
            <VariablesSection
                project={route[0]}
                environment={route[1]}
                service={route[2]}
            />
        </div>
    );
}
