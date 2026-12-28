<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Task types of protocol v1 (protocol/schema/v1/task.json).
 */
enum DaemonTaskType: string
{
    case Build = 'build';
    case Plan = 'plan';
    case RunOnce = 'run_once';
    case Backup = 'backup';
    case Restore = 'restore';
    case BackupMaintenance = 'backup_maintenance';
    case Logs = 'logs';
    case SelfUpdate = 'self_update';
    case BackupSnapshots = 'backup_snapshots';
    /** Restore a snapshot into a throwaway container and check it (docs/14 §10.4). */
    case VerifyRestore = 'verify_restore';
    /** Interactive console / database data session (docs/03 §11). */
    case Session = 'session';
    /** Import a dump or a connection URL into a managed database (D55, docs/14 §12). */
    case DbImport = 'db_import';
    /** Extract an archive into a service volume (D55). */
    case VolumeImport = 'volume_import';
    /** A database's data in its native format, for download (D55). */
    case DbExport = 'db_export';
    /** A volume's files as a .tar.gz, for download (D55). */
    case VolumeExport = 'volume_export';
    /** Temporary remote access: SSH into a container or a database endpoint (D61, docs/03 §12). */
    case Access = 'access';
    /** List the packages and runtimes of an image (docs/22 §3.2, docs/03 §13.1). */
    case Inventory = 'inventory';
    /** Read a workload container's changes and processes for an investigation (docs/22 §7.2, docs/03 §13.2). */
    case InspectContainer = 'inspect_container';
    /** Frees disk space now with the disk-pressure settings ("Free space now"; feature `cleanupTask`). */
    case Cleanup = 'cleanup';
    /** Retries certificates of some hosts on an edge now (feature `certificateRetry`). */
    case CertRetry = 'cert_retry';
    /** Wake a hibernation group or hibernate it now (Wake now, Hibernate now; feature hibernation, docs/24). */
    case Hibernation = 'hibernation';
    /** Requests a request-path cron's path once now (Run now, D139; feature `cronRequest`). */
    case CronRequest = 'cron_request';
    /** Lists, copies or scans objects (Bucket services and imports, D144; feature `objectCopy`). */
    case ObjectCopy = 'object_copy';
    /** Reads another platform's containers, volumes and networks on a server for an import, while the server's own switch allows it (D143; feature `hostInspection`). */
    case HostInspection = 'host_inspection';
    /** Measures a server's CPU and disk for about a minute ("Test this server", D168; feature `serverTest`). */
    case ServerTest = 'server_test';
    /** Measures a managed database's tables or cleans them up (D169; feature `dbMaintenance`). */
    case DbMaintenance = 'db_maintenance';
    /** Changes the password of a managed database in the running engine (D180; feature `dbPassword`). */
    case DbPassword = 'db_password';
    /** Takes a picture of a live deployment's home page for its site preview (D166; feature `screenshot`). */
    case Screenshot = 'screenshot';
    /** Prepares a disk or network share for service data (D170; feature `storage`). */
    case StorageSetup = 'storage_setup';
    /** Copies a volume to another storage of the same server (D170; feature `storage`). */
    case VolumeCopy = 'volume_copy';
}
