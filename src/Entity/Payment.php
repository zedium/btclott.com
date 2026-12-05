<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\OrderStatus;
use App\Enum\PaymentStatus;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\ORM\Mapping as ORM;
use DomainException;
use InvalidArgumentException;

#[ORM\Entity]
#[ORM\Table(
    name: 'payments',
    uniqueConstraints: [
        new ORM\UniqueConstraint(
            name: 'uniq_payment_public_id',
            columns: ['public_id']
        ),
        new ORM\UniqueConstraint(
            name: 'uniq_payment_provider_id',
            columns: ['provider', 'provider_payment_id']
        ),
    ],
    indexes: [
        new ORM\Index(
            name: 'idx_payment_order_status',
            columns: ['order_id', 'status']
        ),
        new ORM\Index(
            name: 'idx_payment_created_at',
            columns: ['created_at']
        ),
    ]
)]
class Payment
{
    private const AMOUNT_SCALE = 8;

    private const SUPPORTED_PAY_CURRENCIES = [
        'usdttrc20',
        'trx',
    ];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'bigint')]
    private ?string $id = null;

    #[ORM\Column(name: 'public_id', length: 32)]
    private string $publicId;

    #[ORM\ManyToOne(targetEntity: Order::class, inversedBy: 'payments')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private Order $order;

    #[ORM\Column(length: 30)]
    private string $provider = 'NOWPAYMENTS';

    #[ORM\Column(name: 'provider_payment_id', length: 100, nullable: true)]
    private ?string $providerPaymentId = null;

    #[ORM\Column(name: 'provider_status', length: 50, nullable: true)]
    private ?string $providerStatus = null;

    #[ORM\Column(type: 'string', length: 30, enumType: PaymentStatus::class)]
    private PaymentStatus $status = PaymentStatus::CREATING;

    #[ORM\Column(name: 'price_currency', length: 10)]
    private string $priceCurrency = 'USDT';

    #[ORM\Column(name: 'price_amount', type: 'decimal', precision: 24, scale: 8)]
    private string $priceAmount;

    #[ORM\Column(name: 'pay_currency', length: 30)]
    private string $payCurrency;

    #[ORM\Column(name: 'network', length: 20)]
    private string $network;

    #[ORM\Column(name: 'pay_amount', type: 'decimal', precision: 24, scale: 8, nullable: true)]
    private ?string $payAmount = null;

    #[ORM\Column(name: 'actually_paid', type: 'decimal', precision: 24, scale: 8, nullable: true)]
    private ?string $actuallyPaid = null;

    #[ORM\Column(name: 'outcome_amount', type: 'decimal', precision: 24, scale: 8, nullable: true)]
    private ?string $outcomeAmount = null;

    #[ORM\Column(name: 'outcome_currency', length: 30, nullable: true)]
    private ?string $outcomeCurrency = null;

    #[ORM\Column(name: 'pay_address', length: 255, nullable: true)]
    private ?string $payAddress = null;

    #[ORM\Column(name: 'transaction_id', length: 150, nullable: true)]
    private ?string $transactionId = null;

    #[ORM\Column(name: 'provider_data', type: 'json', nullable: true)]
    private ?array $providerData = null;

    #[ORM\Column(name: 'last_webhook_payload', type: 'json', nullable: true)]
    private ?array $lastWebhookPayload = null;

    #[ORM\Column(name: 'created_at', type: 'datetime_immutable')]
    private DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at', type: 'datetime_immutable')]
    private DateTimeImmutable $updatedAt;

    #[ORM\Column(name: 'expires_at', type: 'datetime_immutable', nullable: true)]
    private ?DateTimeImmutable $expiresAt = null;

    #[ORM\Column(name: 'confirmed_at', type: 'datetime_immutable', nullable: true)]
    private ?DateTimeImmutable $confirmedAt = null;

    #[ORM\Column(name: 'finished_at', type: 'datetime_immutable', nullable: true)]
    private ?DateTimeImmutable $finishedAt = null;

    public function __construct(
        Order $order,
        string $payCurrency = 'usdttrc20'
    ) {
        if ($order->getStatus() !== OrderStatus::PENDING) {
            throw new DomainException(
                'Cannot create a payment for a non-pending order.'
            );
        }

        $payCurrency = self::normalizePayCurrency($payCurrency);

        $now = self::nowUtc();

        $this->publicId = bin2hex(random_bytes(16));
        $this->order = $order;
        $this->priceAmount = self::normalizeAmount($order->getAmountUsdt());

        $this->payCurrency = $payCurrency;
        $this->network = self::getNetworkForCurrency($payCurrency);

        $this->createdAt = $now;
        $this->updatedAt = $now;

        $order->addPayment($this);
    }

    public function setProviderCreated(
        string $providerPaymentId,
        string $payAddress,
        string $payAmount,
        ?DateTimeImmutable $expiresAt = null,
        ?array $providerData = null
    ): void {
        if ($this->status !== PaymentStatus::CREATING) {
            throw new DomainException(
                'Payment is not in CREATING status.'
            );
        }

        $providerPaymentId = trim($providerPaymentId);
        $payAddress = trim($payAddress);

        if (
            $providerPaymentId === '' ||
            mb_strlen($providerPaymentId) > 100
        ) {
            throw new InvalidArgumentException(
                'Invalid provider payment ID.'
            );
        }

        if (
            $payAddress === '' ||
            mb_strlen($payAddress) > 255
        ) {
            throw new InvalidArgumentException(
                'Invalid payment address.'
            );
        }

        $payAmount = self::normalizeAmount($payAmount);

        if (bccomp($payAmount, '0', self::AMOUNT_SCALE) <= 0) {
            throw new InvalidArgumentException(
                'Pay amount must be greater than zero.'
            );
        }

        $this->providerPaymentId = $providerPaymentId;
        $this->payAddress = $payAddress;
        $this->payAmount = $payAmount;
        $this->expiresAt = $expiresAt;
        $this->providerData = $providerData;
        $this->providerStatus = 'waiting';
        $this->status = PaymentStatus::WAITING;

        $this->touch();
    }

    public function markCreationFailed(?array $providerData = null): void
    {
        if ($this->status !== PaymentStatus::CREATING) {
            throw new DomainException(
                'Only a CREATING payment can fail during creation.'
            );
        }

        $this->status = PaymentStatus::CREATE_FAILED;
        $this->providerData = $providerData;

        $this->touch();
    }

    /**
     * Apply a status authenticated and mapped by the provider adapter.
     *
     * Returns false when the transition is not allowed or the update is stale.
     *
     * @param array<string, mixed>|null $webhookPayload
     */
    public function updateFromProvider(
        PaymentStatus $status,
        string $providerStatus,
        ?string $actuallyPaid = null,
        ?string $outcomeAmount = null,
        ?string $outcomeCurrency = null,
        ?string $transactionId = null,
        ?array $webhookPayload = null
    ): bool {
        if (
            in_array(
                $status,
                [
                    PaymentStatus::CREATING,
                    PaymentStatus::CREATE_FAILED,
                ],
                true
            )
        ) {
            throw new InvalidArgumentException(
                'Invalid provider update status.'
            );
        }

        $providerStatus = trim($providerStatus);

        if (
            $providerStatus === '' ||
            mb_strlen($providerStatus) > 50
        ) {
            throw new InvalidArgumentException(
                'Invalid provider status.'
            );
        }

        if ($actuallyPaid !== null) {
            $actuallyPaid = self::normalizeAmount($actuallyPaid);
        }

        if ($outcomeAmount !== null) {
            $outcomeAmount = self::normalizeAmount($outcomeAmount);
        }

        // Cumulative paid amount must never move backwards.
        if (
            $actuallyPaid !== null &&
            $this->actuallyPaid !== null &&
            bccomp(
                $actuallyPaid,
                $this->actuallyPaid,
                self::AMOUNT_SCALE
            ) < 0
        ) {
            return false;
        }

        if (
            $outcomeCurrency !== null &&
            mb_strlen($outcomeCurrency) > 30
        ) {
            throw new InvalidArgumentException(
                'Invalid outcome currency.'
            );
        }

        if (
            $transactionId !== null &&
            mb_strlen($transactionId) > 150
        ) {
            throw new InvalidArgumentException(
                'Invalid transaction ID.'
            );
        }

        if (!$this->canTransitionTo($status)) {
            return false;
        }

        $now = self::nowUtc();

        $this->status = $status;
        $this->providerStatus = $providerStatus;

        if ($actuallyPaid !== null) {
            $this->actuallyPaid = $actuallyPaid;
        }

        if ($outcomeAmount !== null) {
            $this->outcomeAmount = $outcomeAmount;
        }

        if ($outcomeCurrency !== null) {
            $this->outcomeCurrency = $outcomeCurrency;
        }

        if ($transactionId !== null) {
            $this->transactionId = $transactionId;
        }

        if ($webhookPayload !== null) {
            $this->lastWebhookPayload = $webhookPayload;
        }

        if (
            $status === PaymentStatus::CONFIRMED &&
            $this->confirmedAt === null
        ) {
            $this->confirmedAt = $now;
        }

        if (
            $status === PaymentStatus::FINISHED &&
            $this->finishedAt === null
        ) {
            $this->finishedAt = $now;
        }

        $this->updatedAt = $now;

        return true;
    }

    private function canTransitionTo(PaymentStatus $next): bool
    {
        if ($this->status === $next) {
            return true;
        }

        $transitions = [
            PaymentStatus::CREATING->value => [
                PaymentStatus::WAITING,
            ],

            PaymentStatus::CREATE_FAILED->value => [],

            PaymentStatus::WAITING->value => [
                PaymentStatus::PARTIALLY_PAID,
                PaymentStatus::CONFIRMING,
                PaymentStatus::CONFIRMED,
                PaymentStatus::SENDING,
                PaymentStatus::FINISHED,
                PaymentStatus::FAILED,
                PaymentStatus::EXPIRED,
                PaymentStatus::REFUNDED,
                PaymentStatus::MANUAL_REVIEW,
            ],

            PaymentStatus::PARTIALLY_PAID->value => [
                PaymentStatus::CONFIRMING,
                PaymentStatus::CONFIRMED,
                PaymentStatus::SENDING,
                PaymentStatus::FINISHED,
                PaymentStatus::FAILED,
                PaymentStatus::EXPIRED,
                PaymentStatus::REFUNDED,
                PaymentStatus::MANUAL_REVIEW,
            ],

            PaymentStatus::CONFIRMING->value => [
                PaymentStatus::CONFIRMED,
                PaymentStatus::SENDING,
                PaymentStatus::FINISHED,
                PaymentStatus::FAILED,
                PaymentStatus::EXPIRED,
                PaymentStatus::REFUNDED,
                PaymentStatus::MANUAL_REVIEW,
            ],

            PaymentStatus::CONFIRMED->value => [
                PaymentStatus::SENDING,
                PaymentStatus::FINISHED,
                PaymentStatus::FAILED,
                PaymentStatus::REFUNDED,
                PaymentStatus::MANUAL_REVIEW,
            ],

            PaymentStatus::SENDING->value => [
                PaymentStatus::FINISHED,
                PaymentStatus::FAILED,
                PaymentStatus::REFUNDED,
                PaymentStatus::MANUAL_REVIEW,
            ],

            // Late confirmations are possible after provider failure/expiry.
            PaymentStatus::FAILED->value => [
                PaymentStatus::CONFIRMING,
                PaymentStatus::CONFIRMED,
                PaymentStatus::FINISHED,
                PaymentStatus::REFUNDED,
                PaymentStatus::MANUAL_REVIEW,
            ],

            PaymentStatus::EXPIRED->value => [
                PaymentStatus::PARTIALLY_PAID,
                PaymentStatus::CONFIRMING,
                PaymentStatus::CONFIRMED,
                PaymentStatus::FINISHED,
                PaymentStatus::REFUNDED,
                PaymentStatus::MANUAL_REVIEW,
            ],

            // A finished payment cannot be downgraded to manual review.
            PaymentStatus::FINISHED->value => [
                PaymentStatus::REFUNDED,
            ],

            // Manual review is terminal until an explicit admin workflow exists.
            PaymentStatus::MANUAL_REVIEW->value => [],

            PaymentStatus::REFUNDED->value => [],
        ];

        return in_array(
            $next,
            $transitions[$this->status->value] ?? [],
            true
        );
    }

    private static function normalizePayCurrency(string $currency): string
    {
        $currency = strtolower(trim($currency));

        if (!in_array($currency, self::SUPPORTED_PAY_CURRENCIES, true)) {
            throw new InvalidArgumentException(
                sprintf('Unsupported payment currency: %s', $currency)
            );
        }

        return $currency;
    }

    private static function getNetworkForCurrency(string $currency): string
    {
        return match ($currency) {
            'usdttrc20' => 'TRC20',
            'trx' => 'TRON',
            default => throw new InvalidArgumentException(
                'Unsupported payment currency.'
            ),
        };
    }

    private static function normalizeAmount(string $amount): string
    {
        $amount = trim($amount);

        if (!preg_match('/^\d{1,16}(?:\.\d{1,8})?$/D', $amount)) {
            throw new InvalidArgumentException(
                'Invalid DECIMAL(24,8) amount format.'
            );
        }

        return bcadd($amount, '0', self::AMOUNT_SCALE);
    }

    private function touch(): void
    {
        $this->updatedAt = self::nowUtc();
    }

    private static function nowUtc(): DateTimeImmutable
    {
        return new DateTimeImmutable(
            'now',
            new DateTimeZone('UTC')
        );
    }

    public function getId(): ?string { return $this->id; }
    public function getPublicId(): string { return $this->publicId; }
    public function getOrder(): Order { return $this->order; }
    public function getProvider(): string { return $this->provider; }
    public function getProviderPaymentId(): ?string { return $this->providerPaymentId; }
    public function getProviderStatus(): ?string { return $this->providerStatus; }
    public function getStatus(): PaymentStatus { return $this->status; }
    public function getPriceCurrency(): string { return $this->priceCurrency; }
    public function getPriceAmount(): string { return $this->priceAmount; }
    public function getPayCurrency(): string { return $this->payCurrency; }
    public function getNetwork(): string { return $this->network; }
    public function getPayAmount(): ?string { return $this->payAmount; }
    public function getActuallyPaid(): ?string { return $this->actuallyPaid; }
    public function getOutcomeAmount(): ?string { return $this->outcomeAmount; }
    public function getOutcomeCurrency(): ?string { return $this->outcomeCurrency; }
    public function getPayAddress(): ?string { return $this->payAddress; }
    public function getTransactionId(): ?string { return $this->transactionId; }
    public function getProviderData(): ?array { return $this->providerData; }
    public function getLastWebhookPayload(): ?array { return $this->lastWebhookPayload; }
    public function getCreatedAt(): DateTimeImmutable { return $this->createdAt; }
    public function getUpdatedAt(): DateTimeImmutable { return $this->updatedAt; }
    public function getExpiresAt(): ?DateTimeImmutable { return $this->expiresAt; }
    public function getConfirmedAt(): ?DateTimeImmutable { return $this->confirmedAt; }
    public function getFinishedAt(): ?DateTimeImmutable { return $this->finishedAt; }
}
