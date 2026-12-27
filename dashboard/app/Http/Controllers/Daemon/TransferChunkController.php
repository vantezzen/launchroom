<?php

declare(strict_types=1);

namespace App\Http\Controllers\Daemon;

use App\Actions\Transfers\StoreStreamChunk;
use App\Actions\Transfers\StoreTransferChunk;
use App\Data\Transfers\StreamChunkReceipt;
use App\Enums\Transfers\StreamChunkOutcome;
use App\Enums\Transfers\TransferStatus;
use App\Http\Controllers\Controller;
use App\Http\Middleware\AuthenticateDaemon;
use App\Models\Transfers\DataTransfer;
use App\Services\Daemon\ResponseBinding;
use App\Services\Transfers\DaemonTransfers;
use App\Services\Transfers\TransferStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\Response as BaseResponse;

/**
 * Transfer chunks for launchroomd (docs/14 §12.2). GET answers chunk n of an
 * upload an import task on this server reads; PUT stores chunk n of an
 * export task on this server (covered by the request signature's
 * content-digest). Only transfers of runs whose task this server holds
 * right now: else 404. A stream (D170) is written and read at once: PUT
 * takes the next chunk only, GET says 425 for one that isn't there yet.
 *
 * A chunk holds bytes the uploader chose, so GET answers only requests that
 * asked for response binding (protocol/SIGNING.md §3.1): SignResponse then
 * signs the chunk as the answer to this request and nothing else. A
 * launchroomd from before that gets 426 (update it), never a chunk signed
 * over its bytes alone.
 */
final class TransferChunkController extends Controller
{
    public function show(Request $request, string $transfer, int $index, DaemonTransfers $transfers, TransferStore $store): BaseResponse
    {
        $server = AuthenticateDaemon::server($request);

        if (! AuthenticateDaemon::responseBinding($request) instanceof ResponseBinding) {
            return new JsonResponse([
                'error' => 'response_binding_required',
                'message' => 'Update launchroomd on this server to read uploaded files.',
            ], 426);
        }

        $gone = false;
        $readable = $transfers->readable($server, $transfer, $gone);

        if ($gone) {
            return new Response('', 410);
        }

        abort_if(! $readable instanceof DataTransfer, 404);
        if ($readable->isStream() && $index >= $readable->next_chunk && $readable->status === TransferStatus::Receiving) {
            return new Response('', 425, ['Retry-After' => '1']);
        }

        // Deleted: the target said it has it.
        if ($readable->isStream() && $index < $readable->acked_chunk) {
            return new Response('', 410);
        }

        abort_if($index < 0 || $index >= ($readable->isStream() ? $readable->next_chunk : $readable->chunk_count), 422, 'chunk index out of range');

        return new Response($store->get($readable, $index), 200, [
            'Content-Type' => 'application/octet-stream',
            'Cache-Control' => 'no-store',
        ]);
    }

    public function store(Request $request, string $transfer, int $index, DaemonTransfers $transfers, StoreTransferChunk $store, StoreStreamChunk $stream): BaseResponse
    {
        $server = AuthenticateDaemon::server($request);
        $gone = false;
        $writable = $transfers->writable($server, $transfer, $gone);

        if ($gone) {
            return new Response('', 410);
        }

        abort_if(! $writable instanceof DataTransfer, 404);
        if ($writable->isStream()) {
            $claimed = $request->query('sha256');

            return $this->streamed($stream->handle($server, $writable, $index, $request->getContent(), is_string($claimed) ? $claimed : null));
        }

        $store->handle($writable, $index, $request->getContent());

        return new Response('', 204);
    }

    private function streamed(StreamChunkReceipt $receipt): BaseResponse
    {
        return match ($receipt->outcome) {
            StreamChunkOutcome::Stored => new Response('', 204),
            StreamChunkOutcome::NotNext => new JsonResponse(['next' => $receipt->next], 409),
            StreamChunkOutcome::Refused => new JsonResponse(['error' => 'chunk_refused'], 422),
            StreamChunkOutcome::Full => new Response('', 429, ['Retry-After' => '1']),
            StreamChunkOutcome::Ended => new Response('', 410),
        };
    }
}
