<?php

declare(strict_types=1);

namespace App\Service\Payment;

use App\Entity\Order;
use App\Entity\Payment;
use App\Entity\Ticket;
use App\Enum\OrderStatus;
use App\Enum\PaymentStatus;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use RuntimeException;
use Throwable;

final class NowPaymentsIpnHandler
{
    private const PROVIDER = 'NOWPAYMENTS';
    private const PRICE_CURRENCY = 'usd';
    private const PAY_CURRENCY = 'usdttrc20';
    private const AMOUNT_SCALE = 8;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * Process an authenticated NOWPayments IPN payload.
     *
     * @param array<string, mixed> $payload
     */
    public function handle(array $payload): void
    {
        $providerPaymentId = $this->requiredString(
            $payload,
            'payment_id'
        );

        $orderPublicId = $this->requiredString(
            $payload,
            'order_id'
        );

        $providerStatus = strtolower(
            $this->requiredString($payload, 'payment_status')
        );

        $nextStatus = $this->mapStatus($providerStatus);

        $this->validateCurrency($payload);

        $this->entityManager->wrapInTransaction(
            function (EntityManagerInterface $entityManager) use (
                $payload,
                $providerPaymentId,
                $orderPublicId,
                $providerStatus,
                $nextStatus
            ): void {
                $payment = $entityManager
                    ->createQueryBuilder()
                    ->select('p')
                    ->from(Payment::class, 'p')
                    ->where('p.provider = :provider')
                    ->andWhere('p.providerPaymentId = :paymentId')
                    ->setParameter('provider', self::PROVIDER)
                    ->setParameter('paymentId', $providerPaymentId)
                    ->getQuery()
                    ->setLockMode(LockMode::PESSIMISTIC_WRITE)
                    ->getOneOrNullResult();

                if (!$payment instanceof Payment) {
                    throw new RuntimeException(
                        'NOWPayments payment was not found.'
                    );
                }

                $order = $payment->getOrder();

                $lockedOrder = $entityManager->find(
                    Order::class,
                    $order->getId(),
                    LockMode::PESSIMISTIC_WRITE
                );

                if (!$lockedOrder instanceof Order) {
                    throw new RuntimeException(
                        'Payment order was not found.'
                    );
                }

                if ($lockedOrder->getPublicId() !== $orderPublicId) {
                    throw new RuntimeException(
                        'Payment order ID does not match the IPN payload.'
                    );
                }

                $this->validateAmounts($payment, $payload);

                $actuallyPaid = $this->optionalAmount(
                    $payload,
                    'actually_paid'
                );

                $outcomeAmount = $this->optionalAmount(
                    $payload,
                    'outcome_amount'
                );

                $outcomeCurrency = $this->optionalString(
                    $payload,
                    'outcome_currency'
                );

                $transactionId = $this->optionalString(
                        $payload,
                        'payin_hash'
                    ) ?? $this->optionalString(
                        $payload,
                        'transaction_id'
                    );

                $updated = $payment->updateFromProvider(
                    $nextStatus,
                    $providerStatus,
                    $actuallyPaid,
                    $outcomeAmount,
                    $outcomeCurrency,
                    $transactionId,
                    $payload
                );

                if (!$updated) {
                    return;
                }

                if ($nextStatus !== PaymentStatus::FINISHED) {
                    return;
                }

                // A late payment must not fulfill an expired order.
                if ($lockedOrder->getStatus() === OrderStatus::PENDING) {
                    $now = self::nowUtc();

                    if ($lockedOrder->getExpiresAt() <= $now) {
                        $lockedOrder->markAsExpired();
                        return;
                    }

                    $lockedOrder->markAsPaid($now);

                    for (
                        $i = 0;
                        $i < $lockedOrder->getTicketQuantity();
                        $i++
                    ) {
                        $ticket = new Ticket($lockedOrder);
                        $entityManager->persist($ticket);
                    }

                    return;
                }

                // Already paid, expired or cancelled orders are never fulfilled again.
            }
        );
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function validateCurrency(array $payload): void
    {
        $priceCurrency = strtolower(
            $this->requiredString($payload, 'price_currency')
        );

        $payCurrency = strtolower(
            $this->requiredString($payload, 'pay_currency')
        );

        if ($priceCurrency !== self::PRICE_CURRENCY) {
            throw new RuntimeException(
                'Unexpected payment price currency.'
            );
        }

        if ($payCurrency !== self::PAY_CURRENCY) {
            throw new RuntimeException(
                'Unexpected payment cryptocurrency.'
            );
        }
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function validateAmounts(
        Payment $payment,
        array $payload
    ): void {
        $priceAmount = $this->requiredAmount(
            $payload,
            'price_amount'
        );

        if (
            bccomp(
                $priceAmount,
                $payment->getPriceAmount(),
                self::AMOUNT_SCALE
            ) !== 0
        ) {
            throw new RuntimeException(
                'Payment price amount does not match the order.'
            );
        }

        $providerPayAmount = $this->optionalAmount(
            $payload,
            'pay_amount'
        );

        if (
            $providerPayAmount !== null &&
            $payment->getPayAmount() !== null &&
            bccomp(
                $providerPayAmount,
                $payment->getPayAmount(),
                self::AMOUNT_SCALE
            ) !== 0
        ) {
            throw new RuntimeException(
                'Payment cryptocurrency amount does not match.'
            );
        }
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function mapStatus(string $status): PaymentStatus
    {
        return match ($status) {
            'waiting' => PaymentStatus::WAITING,
            'partially_paid' => PaymentStatus::PARTIALLY_PAID,
            'confirming' => PaymentStatus::CONFIRMING,
            'confirmed' => PaymentStatus::CONFIRMED,
            'sending' => PaymentStatus::SENDING,
            'finished' => PaymentStatus::FINISHED,
            'failed' => PaymentStatus::FAILED,
            'expired' => PaymentStatus::EXPIRED,
            'refunded' => PaymentStatus::REFUNDED,
            default => throw new RuntimeException(
                'Unsupported NOWPayments payment status.'
            ),
        };
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function requiredString(
        array $payload,
        string $key
    ): string {
        $value = $payload[$key] ?? null;

        if (!is_string($value) && !is_int($value)) {
            throw new RuntimeException(
                sprintf('Invalid or missing IPN field: %s.', $key)
            );
        }

        $value = trim((string) $value);

        if ($value === '') {
            throw new RuntimeException(
                sprintf('Empty IPN field: %s.', $key)
            );
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function optionalString(
        array $payload,
        string $key
    ): ?string {
        $value = $payload[$key] ?? null;

        if ($value === null || $value === '') {
            return null;
        }

        if (!is_string($value) && !is_int($value)) {
            throw new RuntimeException(
                sprintf('Invalid IPN field: %s.', $key)
            );
        }

        return trim((string) $value);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function requiredAmount(
        array $payload,
        string $key
    ): string {
        $amount = $this->optionalAmount($payload, $key);

        if ($amount === null) {
            throw new RuntimeException(
                sprintf('Missing IPN amount: %s.', $key)
            );
        }

        return $amount;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function optionalAmount(
        array $payload,
        string $key
    ): ?string {
        $value = $payload[$key] ?? null;

        if ($value === null || $value === '') {
            return null;
        }

        if (!is_string($value) && !is_int($value) && !is_float($value)) {
            throw new RuntimeException(
                sprintf('Invalid IPN amount: %s.', $key)
            );
        }

        $amount = trim((string) $value);

        if (!preg_match('/^\d{1,16}(?:\.\d{1,8})?$/D', $amount)) {
            throw new RuntimeException(
                sprintf('Malformed IPN amount: %s.', $key)
            );
        }

        return bcadd($amount, '0', self::AMOUNT_SCALE);
    }

    private static function nowUtc(): DateTimeImmutable
    {
        return new DateTimeImmutable(
            'now',
            new DateTimeZone('UTC')
        );
    }
}
