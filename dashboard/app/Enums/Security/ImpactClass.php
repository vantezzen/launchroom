<?php

declare(strict_types=1);

namespace App\Enums\Security;

/**
 * What an attacker could do with an advisory, from its weakness types
 * (CWE, D140, docs/22 §5.2 rule A8), most serious first: the case order is
 * the ranking. Only the urgent classes can make a finding "Action needed"
 * without being known exploited; denial of service and the other limited
 * classes never do. `Unknown` is an advisory without a mapped CWE.
 */
enum ImpactClass: string
{
    case CodeExecution = 'code_execution';
    case DatabaseAccess = 'database_access';
    case AccessBypass = 'access_bypass';
    case ServerRequests = 'server_requests';
    case FileRead = 'file_read';
    case DataDisclosure = 'data_disclosure';
    case RequestSmuggling = 'request_smuggling';
    case ObjectTampering = 'object_tampering';
    case CachePoisoning = 'cache_poisoning';
    case ScriptInjection = 'script_injection';
    case OpenRedirect = 'open_redirect';
    case DenialOfService = 'denial_of_service';
    case Unknown = 'unknown';

    /**
     * Code execution, getting past authentication or authorization,
     * injection that reaches data (SQL and NoSQL, requests from the server
     * to internal addresses) and reading data or files.
     */
    public function urgent(): bool
    {
        return match ($this) {
            self::CodeExecution, self::DatabaseAccess, self::AccessBypass, self::ServerRequests, self::FileRead, self::DataDisclosure => true,
            default => false,
        };
    }

    /** "Attackers could …": the impact line of a fix group and the finding title. */
    public function words(): ?string
    {
        return match ($this) {
            self::CodeExecution => 'run code on the server',
            self::DatabaseAccess => 'read or change the database',
            self::AccessBypass => 'get past authorization',
            self::ServerRequests => 'make the server send requests for them',
            self::FileRead => 'read files on the server',
            self::DataDisclosure => 'read data they shouldn’t see',
            self::RequestSmuggling => 'smuggle requests past checks',
            self::ObjectTampering => 'change the app’s objects',
            self::CachePoisoning => 'serve poisoned pages from the cache',
            self::ScriptInjection => 'inject scripts into pages',
            self::OpenRedirect => 'send visitors to other sites',
            self::DenialOfService => 'crash or slow down the service',
            self::Unknown => null,
        };
    }

    /** Why a finding of this class isn't "Action needed" (rule A8). */
    public function reason(): ?FindingReason
    {
        return match (true) {
            $this->urgent() => null,
            $this === self::DenialOfService => FindingReason::DenialOfService,
            $this === self::Unknown => FindingReason::ImpactUnknown,
            default => FindingReason::LimitedImpact,
        };
    }

    public function rank(): int
    {
        return count(self::cases()) - (int) array_search($this, self::cases(), true);
    }
}
