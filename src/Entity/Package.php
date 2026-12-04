<?php

declare(strict_types=1);

namespace App\Entity;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(
    name: 'packages',
    uniqueConstraints: [
        new ORM\UniqueConstraint(name: 'uniq_package_code', columns: ['code']),
    ],
    indexes: [
        new ORM\Index(name: 'idx_package_active_sort', columns: ['is_active', 'sort_order']),
        new ORM\Index(name: 'idx_package_draw', columns: ['draw_id']),
    ]
)]
class Package
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'bigint')]
    private ?string $id = null;

    #[ORM\ManyToOne(targetEntity: Draw::class, inversedBy: 'packages')]
    #[ORM\JoinColumn(
        name: 'draw_id',
        referencedColumnName: 'id',
        nullable: false,
        onDelete: 'RESTRICT'
    )]
    private Draw $draw;

    #[ORM\Column(length: 50)]
    private string $code;

    #[ORM\Column(length: 100)]
    private string $name;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $description = null;

    #[ORM\Column(name: 'ticket_quantity', type: 'integer')]
    private int $ticketQuantity;

    #[ORM\Column(name: 'price_usdt', type: 'decimal', precision: 24, scale: 8)]
    private string $priceUsdt;

    #[ORM\Column(name: 'is_active', type: 'boolean')]
    private bool $isActive = true;

    #[ORM\Column(name: 'is_featured', type: 'boolean')]
    private bool $isFeatured = false;

    #[ORM\Column(name: 'sort_order', type: 'integer')]
    private int $sortOrder = 0;

    #[ORM\Column(name: 'created_at', type: 'datetime_immutable')]
    private DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at', type: 'datetime_immutable')]
    private DateTimeImmutable $updatedAt;

    /** @var Collection<int, Order> */
    #[ORM\OneToMany(targetEntity: Order::class, mappedBy: 'package')]
    private Collection $orders;

    public function __construct(
        Draw $draw,
        string $code,
        string $name,
        int $ticketQuantity,
        string $priceUsdt
    ) {
        $code = trim($code);
        $name = trim($name);
        $priceUsdt = self::normalizePrice($priceUsdt);

        self::validateCode($code);
        self::validateName($name);
        self::validateTicketQuantity($ticketQuantity);

        $now = self::nowUtc();

        $this->draw = $draw;
        $this->code = $code;
        $this->name = $name;
        $this->ticketQuantity = $ticketQuantity;
        $this->priceUsdt = $priceUsdt;
        $this->createdAt = $now;
        $this->updatedAt = $now;
        $this->orders = new ArrayCollection();

        $draw->addPackage($this);
    }

    private static function validateCode(string $code): void
    {
        if (
            strlen($code) > 50 ||
            !preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $code)
        ) {
            throw new \InvalidArgumentException(
                'Package code must contain lowercase letters, numbers and single hyphens.'
            );
        }
    }

    private static function validateName(string $name): void
    {
        if ($name === '' || mb_strlen($name) > 100) {
            throw new \InvalidArgumentException(
                'Package name is required and must not exceed 100 characters.'
            );
        }
    }

    private static function validateTicketQuantity(int $quantity): void
    {
        if ($quantity < 1) {
            throw new \InvalidArgumentException(
                'Ticket quantity must be greater than zero.'
            );
        }
    }

    private static function normalizePrice(string $price): string
    {
        $price = trim($price);

        if (!preg_match('/^\d{1,16}(?:\.\d{1,8})?$/D', $price)) {
            throw new \InvalidArgumentException(
                'Invalid USDT price. Maximum precision is DECIMAL(24,8).'
            );
        }

        if (bccomp($price, '0', 8) <= 0) {
            throw new \InvalidArgumentException(
                'Package price must be greater than zero.'
            );
        }

        return bcadd($price, '0', 8);
    }

    public function updateDetails(
        string $name,
        ?string $description,
        int $ticketQuantity,
        string $priceUsdt
    ): void {
        $name = trim($name);

        self::validateName($name);
        self::validateTicketQuantity($ticketQuantity);

        $priceUsdt = self::normalizePrice($priceUsdt);

        $description = $description === null
            ? null
            : trim($description);

        $this->name = $name;
        $this->description = $description === '' ? null : $description;
        $this->ticketQuantity = $ticketQuantity;
        $this->priceUsdt = $priceUsdt;

        $this->touch();
    }

    public function activate(): void
    {
        if (!$this->isActive) {
            $this->isActive = true;
            $this->touch();
        }
    }

    public function deactivate(): void
    {
        if ($this->isActive) {
            $this->isActive = false;
            $this->touch();
        }
    }

    public function setFeatured(bool $featured): void
    {
        if ($this->isFeatured !== $featured) {
            $this->isFeatured = $featured;
            $this->touch();
        }
    }

    public function setSortOrder(int $sortOrder): void
    {
        if ($sortOrder < 0) {
            throw new \InvalidArgumentException(
                'Sort order cannot be negative.'
            );
        }

        if ($this->sortOrder !== $sortOrder) {
            $this->sortOrder = $sortOrder;
            $this->touch();
        }
    }

    public function addOrder(Order $order): void
    {
        if ($order->getPackage() !== $this) {
            throw new \DomainException(
                'Order belongs to another package.'
            );
        }

        if ($order->getDraw() !== $this->draw) {
            throw new \DomainException(
                'Order draw does not match package draw.'
            );
        }

        if (!$this->orders->contains($order)) {
            $this->orders->add($order);
        }
    }

    private function touch(): void
    {
        $this->updatedAt = self::nowUtc();
    }

    private static function nowUtc(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    public function getId(): ?string
    {
        return $this->id;
    }

    public function getDraw(): Draw
    {
        return $this->draw;
    }

    public function getCode(): string
    {
        return $this->code;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function getTicketQuantity(): int
    {
        return $this->ticketQuantity;
    }

    public function getPriceUsdt(): string
    {
        return $this->priceUsdt;
    }

    public function isActive(): bool
    {
        return $this->isActive;
    }

    public function isFeatured(): bool
    {
        return $this->isFeatured;
    }

    public function getSortOrder(): int
    {
        return $this->sortOrder;
    }

    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }

    /** @return Collection<int, Order> */
    public function getOrders(): Collection
    {
        return $this->orders;
    }
}
