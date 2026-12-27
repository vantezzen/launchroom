<?php

declare(strict_types=1);

namespace App\Http\Controllers\Daemon;

use App\Actions\Transfers\AcknowledgeStream;
use App\Data\Protocol\V1\TransferAck;
use App\Data\Protocol\V1\TransferStream;
use App\Http\Controllers\Controller;
use App\Http\Daemon\ProtocolPayload;
use App\Http\Daemon\ProtocolResponse;
use App\Http\Middleware\AuthenticateDaemon;
use App\Models\Transfers\DataTransfer;
use App\Services\Transfers\DaemonTransfers;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * How far a stream between two servers is, and what the target has written
 * (D170, docs/14 §13.5). Only for the servers that hold its export or
 * import task right now: else 404.
 */
final class TransferStreamController extends Controller
{
    public function show(Request $request, string $transfer, DaemonTransfers $transfers): Response
    {
        $stream = $transfers->stream(AuthenticateDaemon::server($request), $transfer);
        abort_if(! $stream instanceof DataTransfer, 404);

        return ProtocolResponse::make(TransferStream::of($stream));
    }

    public function ack(Request $request, string $transfer, DaemonTransfers $transfers, AcknowledgeStream $acknowledge): Response
    {
        $server = AuthenticateDaemon::server($request);
        $ack = ProtocolPayload::decode($request, TransferAck::class);
        $gone = false;
        $stream = $transfers->readable($server, $transfer, $gone);

        if ($gone) {
            return new Response('', 410);
        }

        abort_if(! $stream instanceof DataTransfer || ! $stream->isStream(), 404);

        return new Response('', $acknowledge->handle($server, $stream, $ack->next, $ack->attempt) ? 204 : 410);
    }
}
