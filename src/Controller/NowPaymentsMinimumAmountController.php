<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\Payment\NowPaymentsMinimumAmountService;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_ADMIN')]
final class NowPaymentsMinimumAmountController extends AbstractController
{
    #[Route(
        '/admin/tools/nowpayments/minimum-amount',
        name: 'app_admin_nowpayments_minimum_amount',
        methods: ['GET']
    )]
    public function __invoke(
        NowPaymentsMinimumAmountService $minimumAmountService
    ): JsonResponse {
        try {
            $results = $minimumAmountService->getAllMinimumAmounts();

            return $this->json(
                [
                    'success' => true,
                    'provider' => 'NOWPayments',
                    'message' => 'Minimum payment amounts retrieved successfully.',
                    'results' => [
                        'USDT_TRON' => $results['usdttrc20'],
                        'TRX' => $results['trx'],
                    ],
                ],
                JsonResponse::HTTP_OK,
                [
                    'Cache-Control' => 'no-store, private',
                ]
            );
        } catch (RuntimeException $exception) {
            return $this->json(
                [
                    'success' => false,
                    'provider' => 'NOWPayments',
                    'error' => $exception->getMessage(),
                ],
                JsonResponse::HTTP_BAD_GATEWAY,
                [
                    'Cache-Control' => 'no-store, private',
                ]
            );
        }
    }
}
