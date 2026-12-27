<?php

declare(strict_types=1);

namespace App\Broadcasting;

/**
 * Names of the browser-facing broadcasts (`broadcastAs`). Echo listens to
 * them with a leading dot (lib/realtime.ts). Payloads are Data classes in
 * App\Data\Broadcasts, nudges only: clients refetch through authorized
 * endpoints (docs/08 §4).
 */
enum BroadcastEvent: string
{
    case CanvasChanged = 'canvas.changed';
    /** The status of some services of an environment may have changed (D108): the live-status store refetches. */
    case ServiceStatus = 'service.status';
    case DeploymentUpdated = 'deployment.updated';
    case LogsAppended = 'logs.appended';
    case ServerMetrics = 'server.metrics';
    /** A session, remote access, backup, restore or import of one service changed state. */
    case ServiceActivity = 'service.activity';
    /** A team's security findings were re-evaluated. */
    case SecurityChanged = 'security.changed';
    /** A team's backups changed: a run started, moved on or finished, or a destination was tested, added or removed. */
    case BackupsChanged = 'backups.changed';
    /** An import run of a team changed: its status, an item, a question, discovery progress. */
    case ImportChanged = 'import.changed';
    /** A team's storage changed: set up, found, missing, tested, or data on it moved (D170). */
    case StorageUpdated = 'storage.updated';
    /** A service's move to another storage took a step (D170). */
    case StorageMoveUpdated = 'storage.move_updated';
}
