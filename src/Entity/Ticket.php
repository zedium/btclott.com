<?php

namespace App\Entity;

use App\Enum\OrderStatus;
use App\Enum\TicketStatus;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(
    name: 'tickets',
    uniqueConstraints: [
        new ORM\UniqueConstraint(
            name: 'uniq_ticket_number_per_draw',
            columns: ['draw_id', 'ticket_number']
        ),
        new ORM\UniqueConstraint(
            name: 'uniq_ticket_claim_token_hash',
            columns: ['claim_token_hash']
        ),
    ],
    indexes: [
        new ORM\Index(name: 'idx_ticket_order', columns: ['order_id']),
        new ORM\Index(name: 'idx_ticket_draw_status', columns: ['draw_id', 'status']),
    ]
)]
class Ticket
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'bigint')]
    private ?string $id = null;

    #[ORM\Column(name: 'ticket_number', length: 20)]
    private string $ticketNumber;

    #[ORM\ManyToOne(targetEntity: Draw::class, inversedBy: 'tickets')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private Draw $draw;

    #[ORM\ManyToOne(targetEntity: Order::class, inversedBy: 'tickets')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private Order $order;

    #[ORM\Column(name: 'claim_token_hash', length: 64)]
    private string $claimTokenHash;

    /** Raw token is transient and must be delivered securely by the application. */
    private ?string $plainClaimToken = null;

    #[ORM\Column(type: 'string', length: 20, enumType: TicketStatus::class)]
    private TicketStatus $status = TicketStatus::ACTIVE;

    #[ORM\Column(name: 'created_at', type: 'datetime_immutable')]
    private DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'claimed_at', type: 'datetime_immutable', nullable: true)]
    private ?DateTimeImmutable $claimedAt = null;

    public function __construct(Order $order)
    {
        if ($order->getStatus() !== OrderStatus::PAID) {
            throw new \DomainException('Tickets can only be issued for paid orders.');
        }

        $this->order = $order;
        $this->draw = $order->getDraw();
        $this->ticketNumber = 'BT-' . strtoupper(bin2hex(random_bytes(8)));

        $this->plainClaimToken = bin2hex(random_bytes(32));
        $this->claimTokenHash = hash('sha256', $this->plainClaimToken);

        $this->status = TicketStatus::ACTIVE;
        $this->createdAt = new DateTimeImmutable('now', new DateTimeZone('UTC'));

        $order->addTicket($this);
        $this->draw->addTicket($this);
    }

    public function consumePlainClaimToken(): string
    {
        if ($this->plainClaimToken === null) {
            throw new \LogicException('The claim token is no longer available.');
        }

        $token = $this->plainClaimToken;
        $this->plainClaimToken = null;
        return $token;
    }

    public function verifyClaimToken(string $token): bool
    {
        if ($token === '') {
            return false;
        }

        return hash_equals($this->claimTokenHash, hash('sha256', $token));
    }

    public function markAsClaimed(): void
    {
        if ($this->status !== TicketStatus::ACTIVE) {
            throw new \DomainException('Only active tickets can be claimed.');
        }

        $this->status = TicketStatus::CLAIMED;
        $this->claimedAt = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    public function void(): void
    {
        if ($this->status !== TicketStatus::ACTIVE) {
            throw new \DomainException('Only active tickets can be voided.');
        }

        $this->status = TicketStatus::VOID;
    }

    public function getId(): ?string { return $this->id; }
    public function getTicketNumber(): string { return $this->ticketNumber; }
    public function getDraw(): Draw { return $this->draw; }
    public function getOrder(): Order { return $this->order; }
    public function getStatus(): TicketStatus { return $this->status; }
    public function getCreatedAt(): DateTimeImmutable { return $this->createdAt; }
    public function getClaimedAt(): ?DateTimeImmutable { return $this->claimedAt; }
}
