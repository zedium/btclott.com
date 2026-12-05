<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\Payment\NowPaymentsIpnHandler;
use App\Service\Payment\NowPaymentsIpnSignatureValidator;
use JsonException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

final class NowPaymentsIpnController
{
    public function __construct(
        private readonly NowPaymentsIpnSignatureValidator $signatureValidator,
        private readonly NowPaymentsIpnHandler $ipnHandler,
    ) {
    }

    #[Route(
        '/payment/nowpayments/ipn',
        name: 'app_payment_nowpayments_ipn',
        methods: ['POST']
    )]
    public function __invoke(Request $request): JsonResponse
    {
        $content = $request->getContent();

        if ($content === '') {
            return new JsonResponse(
                ['error' => 'Empty request body.'],
                JsonResponse::HTTP_BAD_REQUEST
            );
        }

        try {
            $payload = json_decode(
                $content,
                true,
                512,
                JSON_THROW_ON_ERROR
            );
        } catch (JsonException) {
            return new JsonResponse(
                ['error' => 'Invalid JSON payload.'],
                JsonResponse::HTTP_BAD_REQUEST
            );
        }

        if (!is_array($payload) || array_is_list($payload)) {
            return new JsonResponse(
                ['error' => 'Invalid IPN payload structure.'],
                JsonResponse::HTTP_BAD_REQUEST
            );
        }

        $signature = $request->headers->get('x-nowpayments-sig', '');

        if (
            !$this->signatureValidator->isValid(
                $payload,
                $signature
            )
        ) {
            return new JsonResponse(
                ['error' => 'Invalid IPN signature.'],
                JsonResponse::HTTP_UNAUTHORIZED
            );
        }

        // Processing exceptions are intentionally not swallowed.
        // Symfony returns HTTP 500 so the provider can retry the IPN.
        $this->ipnHandler->handle($payload);

        return new JsonResponse([
            'success' => true,
            'message' => 'IPN processed successfully.',
        ]);
    }
}
