<?php

declare(strict_types=1);

namespace App\Service\Payment;

use App\Entity\Order;
use App\Entity\Payment;
use App\Enum\OrderStatus;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\ORM\EntityManagerInterface;
use RuntimeException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Throwable;

final class PaymentService
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly NowPaymentsClient $nowPaymentsClient,
                #[Autowire('%env(NOWPAYMENTS_IPN_CALLBACK_URL)%')]
        private readonly string $callbackUrl,
    ) {
    }

    public function createPayment(
        Order $order,
        string $payCurrency
    ): Payment {
        if ($order->getStatus() !== OrderStatus::PENDING) {
            throw new RuntimeException(
                'A payment can only be created for a pending order.'
            );
        }

        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));

        if ($order->getExpiresAt() <= $now) {
            throw new RuntimeException('This order has expired.');
        }

        // Create and persist the payment attempt before contacting the provider.
        $payment = new Payment($order, $payCurrency);

        $this->entityManager->persist($payment);
        $this->entityManager->flush();

        // Contact NOWPayments.
        try {
            $response = $this->nowPaymentsClient->createPayment(
                $payment->getPriceAmount(),
                $payment->getPayCurrency(),
                $order->getPublicId(),
                $this->callbackUrl
            );
        } catch (Throwable $exception) {
            try {
                $payment->markCreationFailed();

                $this->entityManager->flush();
            } catch (Throwable $persistenceException) {
                throw new RuntimeException(
                    'Payment creation failed, and its failure status could not be saved.',
                    0,
                    $persistenceException
                );
            }

            throw new RuntimeException(
                'Could not create the payment with NOWPayments.',
                0,
                $exception
            );
        }

        // Extract the provider expiration date, if available.
        $expiresAt = null;

        if (
            isset($response['expiration_estimate_date']) &&
            is_string($response['expiration_estimate_date']) &&
            $response['expiration_estimate_date'] !== ''
        ) {
            $expiresAt = new DateTimeImmutable(
                $response['expiration_estimate_date'],
                new DateTimeZone('UTC')
            );
        }

        // Store the provider-created payment details.
        $payment->setProviderCreated(
            (string) $response['payment_id'],
            $response['pay_address'],
            (string) $response['pay_amount'],
            $expiresAt,
            $response
        );

        $this->entityManager->flush();

        return $payment;
    }
}
