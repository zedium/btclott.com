<?php

namespace App\Entity;

use App\Enum\DrawStatus;
use App\Enum\OrderStatus;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(
    name: 'orders',
    uniqueConstraints: [
        new ORM\UniqueConstraint(name: 'uniq_order_public_id', columns: ['public_id']),
        new ORM\UniqueConstraint(name: 'uniq_order_recovery_code_hash', columns: ['recovery_code_hash']),
    ],
    indexes: [
        new ORM\Index(name: 'idx_order_draw_status', columns: ['draw_id', 'status']),
        new ORM\Index(name: 'idx_order_created_at', columns: ['created_at']),
    ]
)]
class Order
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'bigint')]
    private ?string $id = null;

    #[ORM\Column(name: 'public_id', length: 32)]
    private string $publicId;

    #[ORM\Column(name: 'recovery_code_hash', length: 64)]
    private string $recoveryCodeHash;

    /**
     * Plain recovery code is transient.
     * It is never persisted in the database.
     */
    private ?string $plainRecoveryCode = null;

    #[ORM\ManyToOne(targetEntity: Draw::class, inversedBy: 'orders')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private Draw $draw;

    #[ORM\ManyToOne(targetEntity: Package::class, inversedBy: 'orders')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private Package $package;

    #[ORM\Column(name: 'payout_address', length: 120)]
    private string $payoutAddress;

    #[ORM\Column(name: 'ticket_quantity', type: 'integer')]
    private int $ticketQuantity;

    #[ORM\Column(name: 'amount_usdt', type: 'decimal', precision: 24, scale: 8)]
    private string $amountUsdt;

    #[ORM\Column(type: 'string', length: 20, enumType: OrderStatus::class)]
    private OrderStatus $status = OrderStatus::PENDING;

    #[ORM\Column(name: 'created_at', type: 'datetime_immutable')]
    private DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at', type: 'datetime_immutable')]
    private DateTimeImmutable $updatedAt;

    #[ORM\Column(name: 'paid_at', type: 'datetime_immutable', nullable: true)]
    private ?DateTimeImmutable $paidAt = null;

    #[ORM\Column(name: 'expires_at', type: 'datetime_immutable')]
    private DateTimeImmutable $expiresAt;

    /**
     * @var Collection<int, Payment>
     */
    #[ORM\OneToMany(targetEntity: Payment::class, mappedBy: 'order')]
    private Collection $payments;

    /**
     * @var Collection<int, Ticket>
     */
    #[ORM\OneToMany(targetEntity: Ticket::class, mappedBy: 'order')]
    private Collection $tickets;

    public function __construct(
        Draw $draw,
        Package $package,
        string $payoutAddress,
        DateTimeImmutable $expiresAt
    ) {
        if ($draw->getStatus() !== DrawStatus::ACTIVE) {
            throw new \DomainException('Cannot create an order for an inactive draw.');
        }

        if (!$package->isActive()) {
            throw new \DomainException('Cannot create an order with an inactive package.');
        }

        if ($package->getDraw() !== $draw) {
            throw new \DomainException('Package does not belong to the specified draw.');
        }

        $payoutAddress = trim($payoutAddress);

        if ($payoutAddress === '' || strlen($payoutAddress) > 120) {
            throw new \InvalidArgumentException('Invalid Bitcoin payout address.');
        }

        $now = self::nowUtc();

        if ($expiresAt <= $now) {
            throw new \InvalidArgumentException('Order expiration must be in the future.');
        }

        $this->publicId = bin2hex(random_bytes(16));

        // Generate a one-time recovery code.
        // Only its SHA-256 hash is stored in the database.
        $this->plainRecoveryCode = bin2hex(random_bytes(32));
        $this->recoveryCodeHash = hash('sha256', $this->plainRecoveryCode);

        $this->draw = $draw;
        $this->package = $package;
        $this->payoutAddress = $payoutAddress;

        // Snapshot package configuration.
        // Later package edits do not alter this order.
        $this->ticketQuantity = $package->getTicketQuantity();
        $this->amountUsdt = $package->getPriceUsdt();

        $this->expiresAt = $expiresAt;
        $this->createdAt = $now;
        $this->updatedAt = $now;

        $this->payments = new ArrayCollection();
        $this->tickets = new ArrayCollection();

        $draw->addOrder($this);
        $package->addOrder($this);
    }

    /**
     * Returns the plain recovery code exactly once.
     *
     * The application must deliver it securely to the customer.
     */
    public function consumePlainRecoveryCode(): string
    {
        if ($this->plainRecoveryCode === null) {
            throw new \LogicException('The recovery code is no longer available.');
        }

        $code = $this->plainRecoveryCode;
        $this->plainRecoveryCode = null;

        return $code;
    }

    /**
     * Verify a customer-supplied recovery code.
     */
    public function verifyRecoveryCode(string $code): bool
    {
        $code = trim($code);

        if ($code === '' || !preg_match('/^[a-f0-9]{64}$/i', $code)) {
            return false;
        }

        return hash_equals(
            $this->recoveryCodeHash,
            hash('sha256', strtolower($code))
        );
    }

    public function addPayment(Payment $payment): void
    {
        if ($payment->getOrder() !== $this) {
            throw new \DomainException('Payment belongs to another order.');
        }

        if (!$this->payments->contains($payment)) {
            $this->payments->add($payment);
        }
    }

    public function addTicket(Ticket $ticket): void
    {
        if (
            $ticket->getOrder() !== $this ||
            $ticket->getDraw() !== $this->draw
        ) {
            throw new \DomainException('Ticket/order/draw relationship is inconsistent.');
        }

        if (!$this->tickets->contains($ticket)) {
            $this->tickets->add($ticket);
        }
    }

    public function markAsPaid(?DateTimeImmutable $paidAt = null): void
    {
        if ($this->status === OrderStatus::PAID) {
            return;
        }

        if ($this->status !== OrderStatus::PENDING) {
            throw new \DomainException('Only pending orders can be marked as paid.');
        }

        $now = $paidAt ?? self::nowUtc();

        $this->status = OrderStatus::PAID;
        $this->paidAt = $now;
        $this->updatedAt = $now;
    }

    public function markAsExpired(): void
    {
        if ($this->status !== OrderStatus::PENDING) {
            throw new \DomainException('Only pending orders can be expired.');
        }

        $this->status = OrderStatus::EXPIRED;
        $this->updatedAt = self::nowUtc();
    }

    public function cancel(): void
    {
        if ($this->status !== OrderStatus::PENDING) {
            throw new \DomainException('Only pending orders can be cancelled.');
        }

        $this->status = OrderStatus::CANCELLED;
        $this->updatedAt = self::nowUtc();
    }

    private static function nowUtc(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    public function getId(): ?string { return $this->id; }
    public function getPublicId(): string { return $this->publicId; }
    public function getDraw(): Draw { return $this->draw; }
    public function getPackage(): Package { return $this->package; }
    public function getPayoutAddress(): string { return $this->payoutAddress; }
    public function getTicketQuantity(): int { return $this->ticketQuantity; }
    public function getAmountUsdt(): string { return $this->amountUsdt; }
    public function getStatus(): OrderStatus { return $this->status; }
    public function getCreatedAt(): DateTimeImmutable { return $this->createdAt; }
    public function getUpdatedAt(): DateTimeImmutable { return $this->updatedAt; }
    public function getPaidAt(): ?DateTimeImmutable { return $this->paidAt; }
    public function getExpiresAt(): DateTimeImmutable { return $this->expiresAt; }

    /**
     * @return Collection<int, Payment>
     */
    public function getPayments(): Collection
    {
        return $this->payments;
    }

    /**
     * @return Collection<int, Ticket>
     */
    public function getTickets(): Collection
    {
        return $this->tickets;
    }
}
