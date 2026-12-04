<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\DrawStatus;
use App\Enum\TicketStatus;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(
    name: 'draws',
    uniqueConstraints: [
        new ORM\UniqueConstraint(name: 'uniq_draw_slug', columns: ['slug']),
    ],
    indexes: [
        new ORM\Index(name: 'idx_draw_status', columns: ['status']),
        new ORM\Index(name: 'idx_draw_created_at', columns: ['created_at']),
    ]
)]
class Draw
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: Types::BIGINT)]
    private ?string $id = null;

    #[ORM\Column(length: 120)]
    private ?string $slug = null;

    #[ORM\Column(length: 150)]
    private ?string $title = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $description = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 18, scale: 8)]
    private ?string $prizeBtc = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 20, scale: 8, nullable: true)]
    private ?string $btcUsdtRate = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeImmutable $priceUpdatedAt = null;

    #[ORM\Column(length: 50, nullable: true)]
    private ?string $priceSource = null;

    #[ORM\Column(
        type: Types::DECIMAL,
        precision: 5,
        scale: 4,
        options: ['default' => '1.2000']
    )]
    private string $targetMultiplier = '1.2000';

    #[ORM\Column(type: Types::DECIMAL, precision: 31, scale: 8, nullable: true)]
    private ?string $targetUsdt = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 20, scale: 8, nullable: true)]
    private ?string $finalBtcUsdtRate = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 31, scale: 8, nullable: true)]
    private ?string $finalTargetUsdt = null;

    #[ORM\Column(enumType: DrawStatus::class, length: 20)]
    private DrawStatus $status = DrawStatus::DRAFT;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private DateTimeImmutable $createdAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private DateTimeImmutable $updatedAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeImmutable $startedAt = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeImmutable $stoppedAt = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeImmutable $completedAt = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeImmutable $cancelledAt = null;

    #[ORM\OneToOne(targetEntity: Ticket::class)]
    #[ORM\JoinColumn(
        name: 'winning_ticket_id',
        referencedColumnName: 'id',
        nullable: true,
        onDelete: 'RESTRICT'
    )]
    private ?Ticket $winningTicket = null;

    /** @var Collection<int, Order> */
    #[ORM\OneToMany(mappedBy: 'draw', targetEntity: Order::class)]
    private Collection $orders;

    /** @var Collection<int, Ticket> */
    #[ORM\OneToMany(mappedBy: 'draw', targetEntity: Ticket::class)]
    private Collection $tickets;

    /** @var Collection<int, Package> */
    #[ORM\OneToMany(mappedBy: 'draw', targetEntity: Package::class)]
    private Collection $packages;

    public function __construct()
    {
        $now = $this->now();

        $this->createdAt = $now;
        $this->updatedAt = $now;
        $this->orders = new ArrayCollection();
        $this->tickets = new ArrayCollection();
        $this->packages = new ArrayCollection();
    }

    public function setSlug(string $slug): void
    {
        $this->assertDraft();
        $slug = strtolower(trim($slug));

        if (
            strlen($slug) > 120 ||
            !preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $slug)
        ) {
            throw new \InvalidArgumentException('Invalid draw slug.');
        }

        $this->slug = $slug;
        $this->touch();
    }

    public function setTitle(string $title): void
    {
        $this->assertDraft();
        $title = trim($title);

        if ($title === '' || mb_strlen($title) > 150) {
            throw new \InvalidArgumentException(
                'Draw title is required and must not exceed 150 characters.'
            );
        }

        $this->title = $title;
        $this->touch();
    }

    public function setDescription(?string $description): void
    {
        $this->assertDraft();
        $description = $description === null ? null : trim($description);
        $this->description = $description === '' ? null : $description;
        $this->touch();
    }

    public function setPrizeBtc(string $prizeBtc): void
    {
        $this->assertDraft();
        $this->prizeBtc = $this->normalizePositiveDecimal($prizeBtc, 18, 8);
        $this->recalculateTarget();
        $this->touch();
    }

    public function setTargetMultiplier(string $multiplier): void
    {
        $this->assertDraft();
        $this->targetMultiplier = $this->normalizePositiveDecimal($multiplier, 5, 4);
        $this->recalculateTarget();
        $this->touch();
    }

    /**
     * May be called before activation to establish the initial quote,
     * and while ACTIVE to refresh the live quote.
     */
    public function updateMarketPrice(
        string $btcUsdtRate,
        string $source,
        ?DateTimeImmutable $updatedAt = null
    ): void {
        if (!in_array($this->status, [DrawStatus::DRAFT, DrawStatus::ACTIVE], true)) {
            throw new \DomainException('Market price cannot be changed in this draw status.');
        }

        $source = trim($source);

        if ($source === '' || mb_strlen($source) > 50) {
            throw new \InvalidArgumentException('A valid price source is required.');
        }

        $updatedAt ??= $this->now();

        if ($updatedAt > $this->now()) {
            throw new \InvalidArgumentException('Price timestamp cannot be in the future.');
        }

        $this->btcUsdtRate = $this->normalizePositiveDecimal($btcUsdtRate, 20, 8);
        $this->priceSource = $source;
        $this->priceUpdatedAt = $updatedAt;

        $this->recalculateTarget();
        $this->touch();
    }

    private function recalculateTarget(): void
    {
        if ($this->prizeBtc === null || $this->btcUsdtRate === null) {
            $this->targetUsdt = null;
            return;
        }

        // Calculate at 16 decimal places, then round half-up to 8 places.
        $base = bcmul($this->prizeBtc, $this->btcUsdtRate, 16);
        $raw = bcmul($base, $this->targetMultiplier, 20);
        $rounded = bcadd($raw, '0.000000005', 20);
        $this->targetUsdt = bcadd($rounded, '0', 8);
    }

    public function activate(): void
    {
        $this->assertStatus(DrawStatus::DRAFT);

        if (
            $this->slug === null ||
            $this->title === null ||
            $this->prizeBtc === null ||
            $this->btcUsdtRate === null ||
            $this->targetUsdt === null ||
            $this->priceUpdatedAt === null
        ) {
            throw new \DomainException(
                'Slug, title, prize, and a valid BTC/USDT quote are required before activation.'
            );
        }

        $this->status = DrawStatus::ACTIVE;
        $this->startedAt = $this->now();
        $this->touch();
    }

    public function stop(): void
    {
        $this->assertStatus(DrawStatus::ACTIVE);

        if ($this->btcUsdtRate === null || $this->targetUsdt === null) {
            throw new \DomainException('Cannot stop a draw without a valid quote and target.');
        }

        $this->finalBtcUsdtRate = $this->btcUsdtRate;
        $this->finalTargetUsdt = $this->targetUsdt;
        $this->status = DrawStatus::STOPPED;
        $this->stoppedAt = $this->now();
        $this->touch();
    }

    public function complete(Ticket $winningTicket): void
    {
        $this->assertStatus(DrawStatus::STOPPED);

        if ($winningTicket->getDraw() !== $this) {
            throw new \DomainException('Winning ticket must belong to this draw.');
        }

        if ($winningTicket->getStatus() !== TicketStatus::ACTIVE) {
            throw new \DomainException('Winning ticket must be active.');
        }

        $this->winningTicket = $winningTicket;
        $this->status = DrawStatus::COMPLETED;
        $this->completedAt = $this->now();
        $this->touch();
    }

    public function cancel(): void
    {
        if (!in_array($this->status, [DrawStatus::DRAFT, DrawStatus::ACTIVE], true)) {
            throw new \DomainException('Only draft or active draws can be cancelled.');
        }

        $this->status = DrawStatus::CANCELLED;
        $this->cancelledAt = $this->now();
        $this->touch();
    }

    public function addOrder(Order $order): void
    {
        if ($order->getDraw() !== $this) {
            throw new \DomainException('Order belongs to another draw.');
        }

        if (!$this->orders->contains($order)) {
            $this->orders->add($order);
        }
    }

    public function addTicket(Ticket $ticket): void
    {
        if ($ticket->getDraw() !== $this) {
            throw new \DomainException('Ticket belongs to another draw.');
        }

        if (!$this->tickets->contains($ticket)) {
            $this->tickets->add($ticket);
        }
    }

    public function addPackage(Package $package): void
    {
        if ($package->getDraw() !== $this) {
            throw new \DomainException('Package belongs to another draw.');
        }

        if (!$this->packages->contains($package)) {
            $this->packages->add($package);
        }
    }

    private function assertDraft(): void
    {
        $this->assertStatus(DrawStatus::DRAFT);
    }

    private function assertStatus(DrawStatus $expected): void
    {
        if ($this->status !== $expected) {
            throw new \DomainException(sprintf(
                'Invalid draw status. Expected %s, got %s.',
                $expected->value,
                $this->status->value
            ));
        }
    }

    private function normalizePositiveDecimal(
        string $value,
        int $precision,
        int $scale
    ): string {
        $value = trim($value);
        $maxIntegerDigits = $precision - $scale;
        $pattern = '/^\d{1,' . $maxIntegerDigits . '}(?:\.\d{1,' . $scale . '})?$/D';

        if (!preg_match($pattern, $value) || bccomp($value, '0', $scale) <= 0) {
            throw new \InvalidArgumentException('Invalid positive decimal value.');
        }

        return bcadd($value, '0', $scale);
    }

    private function touch(): void
    {
        $this->updatedAt = $this->now();
    }

    private function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    public function getId(): ?string { return $this->id; }
    public function getSlug(): ?string { return $this->slug; }
    public function getTitle(): ?string { return $this->title; }
    public function getDescription(): ?string { return $this->description; }
    public function getPrizeBtc(): ?string { return $this->prizeBtc; }
    public function getBtcUsdtRate(): ?string { return $this->btcUsdtRate; }
    public function getPriceUpdatedAt(): ?DateTimeImmutable { return $this->priceUpdatedAt; }
    public function getPriceSource(): ?string { return $this->priceSource; }
    public function getTargetMultiplier(): string { return $this->targetMultiplier; }
    public function getTargetUsdt(): ?string { return $this->targetUsdt; }
    public function getFinalBtcUsdtRate(): ?string { return $this->finalBtcUsdtRate; }
    public function getFinalTargetUsdt(): ?string { return $this->finalTargetUsdt; }
    public function getStatus(): DrawStatus { return $this->status; }
    public function getWinningTicket(): ?Ticket { return $this->winningTicket; }
    public function getCreatedAt(): DateTimeImmutable { return $this->createdAt; }
    public function getUpdatedAt(): DateTimeImmutable { return $this->updatedAt; }
    public function getStartedAt(): ?DateTimeImmutable { return $this->startedAt; }
    public function getStoppedAt(): ?DateTimeImmutable { return $this->stoppedAt; }
    public function getCompletedAt(): ?DateTimeImmutable { return $this->completedAt; }
    public function getCancelledAt(): ?DateTimeImmutable { return $this->cancelledAt; }

    /** @return Collection<int, Order> */
    public function getOrders(): Collection
    {
        return $this->orders;
    }

    /** @return Collection<int, Ticket> */
    public function getTickets(): Collection
    {
        return $this->tickets;
    }

    /** @return Collection<int, Package> */
    public function getPackages(): Collection
    {
        return $this->packages;
    }
}
