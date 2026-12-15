<?php

declare(strict_types=1);

namespace App\Http\Api;

use App\Data\Api\Events\StreamReconnectEvent;
use Closure;
use Illuminate\Support\Sleep;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Server-sent events by polling stored rows (docs/16 §2.3). `$tick` gets the
 * cursor and returns the events to send, the new cursor and whether the
 * stream is done. Pings every few seconds; after the configured maximum the
 * stream ends with `reconnect` so a client resumes with `Last-Event-ID`.
 * Every stream holds a StreamSlot (acquired before any work), released when
 * it ends (and, from StreamSlots, when the request shuts down).
 */
final class EventStream
{
    /** Sent by every stream at its maximum length. */
    public const string RECONNECT = 'reconnect';

    /**
     * @param  Closure(int): array{events: list<ServerSentEvent>, cursor: int, done: bool}  $tick
     */
    public static function response(StreamSlot $slot, int $cursor, Closure $tick): StreamedResponse
    {
        return new StreamedResponse(static function () use ($slot, $cursor, $tick): void {
            try {
                self::run($cursor, $tick);
            } finally {
                $slot->release();
            }
        }, 200, [
            'Content-Type' => 'text/event-stream',
            'Cache-Control' => 'no-store',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    public static function resumeCursor(?string $lastEventId, int $after): int
    {
        return $lastEventId !== null && preg_match('/^[0-9]{1,18}$/D', $lastEventId) === 1 ? (int) $lastEventId : $after;
    }

    /**
     * @param  Closure(int): array{events: list<ServerSentEvent>, cursor: int, done: bool}  $tick
     */
    private static function run(int $cursor, Closure $tick): void
    {
        $deadline = microtime(true) + config()->integer('api.streams.max_seconds');
        $pollMicros = config()->integer('api.streams.poll_milliseconds') * 1000;
        $pingEvery = (float) config()->integer('api.streams.ping_seconds');
        $lastWrite = microtime(true);

        echo "retry: 2000\n\n";
        self::flush();

        while (true) {
            $result = $tick($cursor);
            $cursor = $result['cursor'];

            foreach ($result['events'] as $event) {
                self::write($event);
                $lastWrite = microtime(true);
            }

            if ($result['done']) {
                return;
            }

            if (microtime(true) >= $deadline || connection_aborted() === 1) {
                self::write(new ServerSentEvent(self::RECONNECT, new StreamReconnectEvent($cursor), $cursor));

                return;
            }

            if (microtime(true) - $lastWrite >= $pingEvery) {
                echo ": ping\n\n";
                self::flush();
                $lastWrite = microtime(true);
            }

            Sleep::usleep($pollMicros);
        }
    }

    private static function write(ServerSentEvent $event): void
    {
        if ($event->id !== null) {
            echo "id: {$event->id}\n";
        }

        echo "event: {$event->event}\n";
        echo 'data: '.json_encode($event->data->toArray(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n\n";
        self::flush();
    }

    private static function flush(): void
    {
        if (ob_get_level() > 0) {
            ob_flush();
        }

        flush();
    }
}
