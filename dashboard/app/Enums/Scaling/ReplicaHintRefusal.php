<?php

declare(strict_types=1);

namespace App\Enums\Scaling;

/**
 * Why the CPU-bound hint (D153, docs/15 §2.5) doesn't suggest another
 * replica for a service. The first that applies wins, in the order
 * App\Support\Scaling\ReplicaHint checks them: what the service is, then
 * whether the numbers show a CPU limit a replica would lift, then room.
 */
enum ReplicaHintRefusal: string
{
    /** Only app and image services that answer requests (workers and crons have no latency to compare). */
    case NotWeb = 'not_web';
    /** Databases keep their data in one place. */
    case Database = 'database';
    /** A volume (own or shared) pins the service to one replica on one server. */
    case Volume = 'volume';
    /** An SQLite file per replica would split the data. */
    case Sqlite = 'sqlite';
    /** Settings → Scaling already warns about running it more than once (file sessions, a scheduler, ISR). */
    case ReplicaWarnings = 'replica_warnings';
    /** Stopped (0 replicas) or at the 64 replica maximum. */
    case Replicas = 'replicas';
    /** Fewer than 45 of the last 60 minutes have usage samples. */
    case NotEnoughData = 'not_enough_data';
    /** Replicas weren't busy for most of the hour. */
    case CpuNotHigh = 'cpu_not_high';
    /** Memory is close to its limit: more CPU wouldn't be what helps. */
    case MemoryBound = 'memory_bound';
    /** Too few requests to see latency follow load. */
    case NoTraffic = 'no_traffic';
    /** Slow requests didn't get slower when traffic rose. */
    case LatencyFlat = 'latency_flat';
    /** No server has the memory and idle CPU for one more replica. */
    case NoRoom = 'no_room';
}
