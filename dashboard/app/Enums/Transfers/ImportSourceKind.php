<?php

declare(strict_types=1);

namespace App\Enums\Transfers;

/**
 * Where an import reads from (protocol ImportSourceKind).
 */
enum ImportSourceKind: string
{
    /** An uploaded file (a transfer). */
    case File = 'file';
    /** A database connection URL launchroomd dumps from directly. */
    case Url = 'url';
    /** A dump file at an https URL launchroomd downloads (D134). */
    case RemoteFile = 'remote_file';
    /**
     * Another platform's database or volume on the same server (D142): a
     * database through launchroomd's import relay, a volume copied
     * read-only while its containers are stopped (`source_label` names it).
     */
    case SameHost = 'same_host';
    /**
     * Another database workload of the same server and environment: the
     * old major version of an upgrade (D148). Only the upgrade's own copy
     * task uses it, never an import run.
     */
    case Workload = 'workload';
}
