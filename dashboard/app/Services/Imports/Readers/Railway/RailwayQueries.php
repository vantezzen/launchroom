<?php

declare(strict_types=1);

namespace App\Services\Imports\Readers\Railway;

/**
 * The GraphQL documents the Railway reader sends, built from the fields of
 * Railway's published schema (docs.railway.com/integrations/api and its API
 * collection). Few large documents, because the free plan allows 100
 * requests an hour: one for the token, one page of projects per workspace,
 * one per project for its structure, one per few services of an
 * environment for their variables, domains and TCP proxies.
 */
final class RailwayQueries
{
    /** Services per environment document (each reads four fields). */
    public const int SERVICES_PER_DOCUMENT = 6;

    public const int PAGE = 50;

    /** `me` fails for a workspace token; `apiToken.workspaces` answers for both kinds. */
    public const string ACCOUNT = <<<'GRAPHQL'
        query account {
          apiToken { workspaces { id name } }
          me { name email }
        }
        GRAPHQL;

    public const string PROJECTS = <<<'GRAPHQL'
        query projects($workspaceId: String, $first: Int, $after: String) {
          projects(workspaceId: $workspaceId, first: $first, after: $after) {
            edges { node { id name } }
            pageInfo { hasNextPage endCursor }
          }
        }
        GRAPHQL;

    public const string PROJECT = <<<'GRAPHQL'
        query project($id: String!) {
          project(id: $id) {
            id
            name
            primaryEnvironmentId
            services(first: 100) {
              edges { node { id name repoTriggers(first: 20) { edges { node { repository branch provider environmentId } } } } }
              pageInfo { hasNextPage }
            }
            environments(first: 50) {
              edges { node {
                id
                name
                isEphemeral
                serviceInstances(first: 100) { edges { node {
                  serviceId serviceName startCommand buildCommand rootDirectory healthcheckPath
                  numReplicas cronSchedule builder dockerfilePath preDeployCommand
                  source { image repo }
                } } }
                volumeInstances(first: 100) { edges { node { serviceId mountPath currentSizeMB volume { name } } } }
              } }
            }
          }
        }
        GRAPHQL;

    /**
     * Shared variables (rendered and unrendered, when $shared) and, per
     * service, its variables both ways, its domains and its TCP proxies,
     * aliased `v<n>`, `u<n>`, `d<n>`, `t<n>`.
     *
     * @param  list<string>  $serviceIds
     * @return array{string, array<string, string>}
     */
    public static function environment(string $projectId, string $environmentId, array $serviceIds, bool $shared): array
    {
        $arguments = '$projectId: String!, $environmentId: String!';
        $fields = $shared ? [
            'shared: variables(projectId: $projectId, environmentId: $environmentId)',
            'sharedRaw: variables(projectId: $projectId, environmentId: $environmentId, unrendered: true)',
        ] : [];
        $variables = ['projectId' => $projectId, 'environmentId' => $environmentId];

        foreach ($serviceIds as $n => $serviceId) {
            $arguments .= ", \$s{$n}: String!";
            $variables["s{$n}"] = $serviceId;
            $fields[] = "v{$n}: variables(projectId: \$projectId, environmentId: \$environmentId, serviceId: \$s{$n})";
            $fields[] = "u{$n}: variables(projectId: \$projectId, environmentId: \$environmentId, serviceId: \$s{$n}, unrendered: true)";
            $fields[] = "d{$n}: domains(projectId: \$projectId, environmentId: \$environmentId, serviceId: \$s{$n}) { serviceDomains { domain targetPort } customDomains { domain targetPort } }";
            $fields[] = "t{$n}: tcpProxies(environmentId: \$environmentId, serviceId: \$s{$n}) { domain proxyPort applicationPort }";
        }

        return ["query environment({$arguments}) {\n  ".implode("\n  ", $fields)."\n}", $variables];
    }
}
