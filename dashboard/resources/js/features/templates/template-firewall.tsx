import { ShieldOff } from 'lucide-react';
import { Callout } from '@/components/patterns/callout';
import { plural } from '@/lib/format';

type Service = App.Data.Blueprints.BlueprintServicePreviewData;

type Group = {
    service: string;
    path: string;
    rules: App.Data.Blueprints.BlueprintFirewallPreviewData[];
};

/** One group per service and path, in the template's order. */
export function firewallGroups(services: Service[]): Group[] {
    const groups: Group[] = [];

    for (const service of services) {
        for (const exception of service.firewallExceptions) {
            const group = groups.find(
                (candidate) =>
                    candidate.service === service.name &&
                    candidate.path === exception.path &&
                    (candidate.rules[0].rule === null) ===
                        (exception.rule === null),
            );

            if (group) {
                group.rules.push(exception);
            } else {
                groups.push({
                    service: service.name,
                    path: exception.path,
                    rules: [exception],
                });
            }
        }
    }

    return groups;
}

/** "This template turns off 4 firewall rules under /remote.php/ on Nextcloud." */
export function firewallSentence(group: Group): string {
    if (group.rules[0].rule === null) {
        return `The firewall doesn’t inspect what is sent to ${group.path} on ${group.service}.`;
    }

    const where = group.path === '/' ? '' : ` under ${group.path}`;

    return `This template turns off ${plural(group.rules.length, 'firewall rule')}${where} on ${group.service}.`;
}

/**
 * Firewall exceptions a template brings (D137), shown before anything is
 * created: what each turned-off rule checks and where. A team's template
 * says that launchroom didn't review it.
 */
export function TemplateFirewall({
    services,
    team = false,
}: {
    services: Service[];
    team?: boolean;
}) {
    const groups = firewallGroups(services);

    if (groups.length === 0) {
        return null;
    }

    return (
        <div className="flex flex-col gap-3">
            {groups.map((group) => (
                <Callout
                    key={`${group.service}-${group.path}-${group.rules[0].rule === null}`}
                    icon={<ShieldOff aria-hidden="true" className="size-4" />}
                    title={firewallSentence(group)}
                >
                    {group.rules[0].rule !== null && (
                        <ul className="mt-1 flex flex-col gap-1">
                            {group.rules.map((rule) => (
                                <li
                                    key={rule.rule}
                                    className="flex min-w-0 gap-2 type-small"
                                >
                                    <code className="shrink-0 type-mono-small text-foreground">
                                        {rule.rule}
                                    </code>
                                    <span className="min-w-0 text-muted-foreground">
                                        {rule.message}
                                    </span>
                                </li>
                            ))}
                        </ul>
                    )}
                    <p className="mt-2 type-small text-muted-foreground">
                        {team
                            ? 'Your team’s template asks for this; launchroom didn’t review it. '
                            : ''}
                        {group.path === '/'
                            ? 'All other rules still apply. '
                            : 'Requests elsewhere are still checked. '}
                        The exceptions show in the service’s firewall settings,
                        where you can remove them.
                    </p>
                </Callout>
            ))}
        </div>
    );
}
