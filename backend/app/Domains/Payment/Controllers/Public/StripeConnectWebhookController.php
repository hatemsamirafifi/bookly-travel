<?php

namespace App\Domains\Payment\Controllers\Public;

use App\Domains\Payment\Actions\ProcessStripeConnectWebhookAction;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Stripe\Exception\SignatureVerificationException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use UnexpectedValueException;

class StripeConnectWebhookController
{
    public function __invoke(Request $request, ProcessStripeConnectWebhookAction $action): JsonResponse
    {
        $payload = $request->getContent();
        $signature = $request->header('Stripe-Signature');

        if (! $signature) {
            throw new BadRequestHttpException('Missing Stripe-Signature header.');
        }

        try {
            $action->execute($payload, $signature);
        } catch (UnexpectedValueException) {
            throw new BadRequestHttpException('Invalid Connect webhook payload or configuration.');
        } catch (SignatureVerificationException) {
            throw new BadRequestHttpException('Invalid Connect webhook signature.');
        }

        return response()
            ->json(['received' => true])
            ->header('Cache-Control', 'private, no-store');
    }
}
