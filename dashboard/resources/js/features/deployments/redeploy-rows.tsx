import { useQuery } from '@tanstack/react-query';
import { requestJson } from '@/lib/http';
import { redeployPreview } from '@/routes/deployments/service';
import { SettingRows } from './rollback-rows';

/**
 * Redeploy confirm body (D176): a redeploy uses the settings applied last.
 * Where those differ from what the live version runs with (after a failed
 * deploy or a rollback), it lists them; else it shows nothing.
 */
export function RedeployRows({
    project,
    environment,
    service,
}: {
    project: string;
    environment: string;
    service: string;
}) {
    const { data } = useQuery({
        queryKey: ['redeploy-preview', environment, service],
        queryFn: ({ signal }) =>
            requestJson<{ items: App.Data.Specs.ChangeItem[] }>(
                'get',
                redeployPreview({ project, environment, service }).url,
                undefined,
                signal,
            ),
        staleTime: 0,
    });

    return data && data.items.length > 0 ? (
        <SettingRows
            title="These settings differ from the live version’s"
            items={data.items}
        />
    ) : null;
}
