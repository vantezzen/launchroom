<?php

declare(strict_types=1);

namespace App\Broadcasting;

use Illuminate\Broadcasting\Broadcasters\PusherBroadcaster;
use Illuminate\Http\Request;

/**
 * Reverb (Pusher protocol) with every private-channel authorization bound
 * to the signed-in user (docs/09 R7): the signature covers channel data
 * `{"user_id": "<id>"}`, which Reverb keeps on the subscription. A client
 * can't drop it (the signature would no longer match), so ending a user's
 * connections (`POST /users/{id}/terminate_connections`) reaches every
 * socket they subscribed with. That is how a removed or demoted member
 * loses the subscriptions their old access allowed
 * (DisconnectRealtimeOnAccessChange): Pusher-protocol servers never
 * re-check a channel after subscribing. The browser reconnects by itself
 * and subscribes again under the current access.
 */
final class UserBoundPusherBroadcaster extends PusherBroadcaster
{
    /**
     * @param  Request  $request
     */
    public function validAuthenticationResponse($request, $result)
    {
        $channel = $request->string('channel_name')->toString();
        $user = $request->user();

        if (! str_starts_with($channel, 'private-') || $user === null) {
            return parent::validAuthenticationResponse($request, $result);
        }

        $identifier = $user->getAuthIdentifier();
        $data = json_encode(['user_id' => is_scalar($identifier) ? (string) $identifier : ''], JSON_THROW_ON_ERROR);

        return $this->decodePusherResponse(
            $request,
            $this->pusher->authorizeChannel($channel, $request->string('socket_id')->toString(), $data),
        );
    }
}
