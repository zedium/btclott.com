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

final class NowPaymentsIpnHandler
{
    private const PROVIDER = 'NOWPAYMENTS';
    private const PRICE_CURRENCY = 'usd';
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

                $transactionId = $this->optionalString(
                        $payload,
                        'payin_hash'
                    ) ?? $this->optionalString(
                        $payload,
                        'transaction_id'
                    );

                /*
                 * Wrong asset or provider-reported wrong asset confirmation.
                 *
                 * Do not interpret amounts from a different asset as the
                 * expected payment currency.
                 */
                $priceCurrency = $this->optionalString(
                    $payload,
                    'price_currency'
                );

                $payCurrency = $this->optionalString(
                    $payload,
                    'pay_currency'
                );

                $currencyMismatch =
                    $priceCurrency === null ||
                    strtolower($priceCurrency) !== self::PRICE_CURRENCY ||
                    $payCurrency === null ||
                    strtolower($payCurrency) !== $payment->getPayCurrency();

                if (
                    $nextStatus === PaymentStatus::MANUAL_REVIEW ||
                    $currencyMismatch
                ) {
                    $payment->updateFromProvider(
                        PaymentStatus::MANUAL_REVIEW,
                        $providerStatus,
                        null,
                        null,
                        null,
                        $transactionId,
                        $payload
                    );

                    return;
                }

                /*
                 * Amount validation.
                 *
                 * A mismatch is not treated as a successful payment.
                 * It is retained for manual investigation.
                 */
                if (!$this->amountsMatch($payment, $payload, $nextStatus)) {
                    $payment->updateFromProvider(
                        PaymentStatus::MANUAL_REVIEW,
                        $providerStatus,
                        null,
                        null,
                        null,
                        $transactionId,
                        $payload
                    );

                    return;
                }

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

                /*
                 * A late payment must not fulfill an expired order.
                 * Only a PENDING order can be fulfilled.
                 */
                if ($lockedOrder->getStatus() !== OrderStatus::PENDING) {
                    return;
                }

                $now = self::nowUtc();

                if ($lockedOrder->getExpiresAt() <= $now) {
                    $lockedOrder->markAsExpired();
                    return;
                }

                /*
                 * Mark the order paid and create its tickets in the same
                 * database transaction.
                 */
                $lockedOrder->markAsPaid($now);

                for (
                    $i = 0;
                    $i < $lockedOrder->getTicketQuantity();
                    $i++
                ) {
                    $ticket = new Ticket($lockedOrder);
                    $entityManager->persist($ticket);
                }
            }
        );
    }

    /**
     * Verify provider price and cryptocurrency amounts.
     *
     * For FINISHED payments, actually_paid and pay_amount are mandatory.
     * The received amount must be at least the expected amount.
     *
     * @param array<string, mixed> $payload
     */
    private function amountsMatch(
        Payment $payment,
        array $payload,
        PaymentStatus $nextStatus
    ): bool {
        $priceAmount = $this->optionalAmount(
            $payload,
            'price_amount'
        );

        if ($priceAmount === null) {
            return false;
        }

        if (
            bccomp(
                $priceAmount,
                $payment->getPriceAmount(),
                self::AMOUNT_SCALE
            ) !== 0
        ) {
            return false;
        }

        $storedPayAmount = $payment->getPayAmount();

        $providerPayAmount = $this->optionalAmount(
            $payload,
            'pay_amount'
        );

        if (
            $providerPayAmount !== null &&
            $storedPayAmount !== null &&
            bccomp(
                $providerPayAmount,
                $storedPayAmount,
                self::AMOUNT_SCALE
            ) !== 0
        ) {
            return false;
        }

        if ($nextStatus !== PaymentStatus::FINISHED) {
            return true;
        }

        /*
         * A finished payment must contain both the expected cryptocurrency
         * amount and the provider-reported amount actually received.
         */
        if (
            $storedPayAmount === null ||
            $providerPayAmount === null
        ) {
            return false;
        }

        $actuallyPaid = $this->optionalAmount(
            $payload,
            'actually_paid'
        );

        if ($actuallyPaid === null) {
            return false;
        }

        if (
            bccomp(
                $actuallyPaid,
                $storedPayAmount,
                self::AMOUNT_SCALE
            ) < 0
        ) {
            return false;
        }

        return true;
    }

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

            // Requires investigation; never fulfills an order.
            'wrong_asset_confirmed' => PaymentStatus::MANUAL_REVIEW,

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
