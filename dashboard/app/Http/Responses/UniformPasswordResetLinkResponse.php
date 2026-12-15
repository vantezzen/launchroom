<?php

declare(strict_types=1);

namespace App\Http\Responses;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Fortify\Contracts\FailedPasswordResetLinkRequestResponse;
use Laravel\Fortify\Contracts\SuccessfulPasswordResetLinkRequestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Forgot-password answers the same whether or not an account uses the
 * address, and whether its link was just sent or is throttled (docs/09
 * R10), so the form can't be used to find out who has an account.
 */
final readonly class UniformPasswordResetLinkResponse implements FailedPasswordResetLinkRequestResponse, SuccessfulPasswordResetLinkRequestResponse
{
    public const string MESSAGE = 'If an account uses this address, a link to reset its password is on its way.';

    /**
     * @param  Request  $request
     */
    public function toResponse($request): Response
    {
        if ($request->wantsJson()) {
            return new JsonResponse(['message' => self::MESSAGE], 200);
        }

        // The forgot-password page shows Fortify's `status` itself (its
        // `status` prop), not as a toast.
        $request->session()->flash('status', self::MESSAGE);

        return back();
    }
}
