<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Order;
use App\Entity\Package;
use App\Enum\DrawStatus;
use App\Service\Bitcoin\BitcoinAddressValidator;
use App\Service\Payment\PaymentService;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\ORM\EntityManagerInterface;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class CheckoutController extends AbstractController
{
    private const SUPPORTED_PAY_CURRENCIES = [
        'usdttrc20',
        'trx',
    ];

    #[Route(
        '/checkout/{code}',
        name: 'app_checkout',
        methods: ['GET', 'POST']
    )]
    public function index(
        string $code,
        Request $request,
        EntityManagerInterface $entityManager,
        BitcoinAddressValidator $bitcoinAddressValidator,
        PaymentService $paymentService
    ): Response {
        $package = $entityManager
            ->getRepository(Package::class)
            ->findOneBy([
                'code' => $code,
                'isActive' => true,
            ]);

        if (!$package instanceof Package) {
            throw $this->createNotFoundException(
                'The requested package was not found or is inactive.'
            );
        }

        // Every package belongs to exactly one Draw.
        $draw = $package->getDraw();

        if ($draw->getStatus() !== DrawStatus::ACTIVE) {
            $this->addFlash(
                'error',
                'The draw associated with this package is not currently active.'
            );

            return $this->redirectToRoute('app_home');
        }

        $payoutAddress = '';
        $payCurrency = 'usdttrc20';

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid(
                'checkout_' . $package->getId(),
                (string) $request->request->get('_token', '')
            )) {
                throw $this->createAccessDeniedException(
                    'Invalid request.'
                );
            }

            $payoutAddress = trim(
                (string) $request->request->get('payout_address', '')
            );

            $payCurrency = strtolower(trim(
                (string) $request->request->get('pay_currency', '')
            ));

            // Validate the selected payment currency.
            if (!in_array(
                $payCurrency,
                self::SUPPORTED_PAY_CURRENCIES,
                true
            )) {
                $this->addFlash(
                    'error',
                    'Please select a valid payment currency.'
                );

                return $this->render('checkout/index.html.twig', [
                    'package' => $package,
                    'draw' => $draw,
                    'payoutAddress' => $payoutAddress,
                    'payCurrency' => $payCurrency,
                ]);
            }

            // Validate the Bitcoin prize payout address.
            if (!$bitcoinAddressValidator->isValid($payoutAddress)) {
                $this->addFlash(
                    'error',
                    'The Bitcoin wallet address is invalid. Please enter a valid Bitcoin Mainnet address.'
                );

                return $this->render('checkout/index.html.twig', [
                    'package' => $package,
                    'draw' => $draw,
                    'payoutAddress' => $payoutAddress,
                    'payCurrency' => $payCurrency,
                ]);
            }

            $now = new DateTimeImmutable(
                'now',
                new DateTimeZone('UTC')
            );

            $expiresAt = $now->modify('+30 minutes');

            $order = new Order(
                $draw,
                $package,
                $payoutAddress,
                $expiresAt
            );

            // Save the order before creating the external payment.
            $entityManager->persist($order);
            $entityManager->flush();

            // Retrieve the plain recovery code exactly once.
            // Only its hash is stored in the database.
            $recoveryCode = $order->consumePlainRecoveryCode();

            try {
                $payment = $paymentService->createPayment(
                    $order,
                    $payCurrency
                );

                return $this->render('checkout/created.html.twig', [
                    'order' => $order,
                    'package' => $package,
                    'draw' => $draw,
                    'payment' => $payment,
                    'paymentError' => null,
                    'recoveryCode' => $recoveryCode,
                ]);

            } catch (RuntimeException $exception) {
                // Keep the order and failed payment attempt for auditing.
                return $this->render('checkout/created.html.twig', [
                    'order' => $order,
                    'package' => $package,
                    'draw' => $draw,
                    'payment' => null,
                    'paymentError' => 'We could not create your payment. Please contact support before trying again.',
                    'recoveryCode' => $recoveryCode,
                ]);
            }
        }

        return $this->render('checkout/index.html.twig', [
            'package' => $package,
            'draw' => $draw,
            'payoutAddress' => $payoutAddress,
            'payCurrency' => $payCurrency,
        ]);
    }
}
