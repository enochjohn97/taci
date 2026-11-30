<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\PosShiftRepository;
use App\Service\Money;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

/**
 * A POS till session: opened with a cash float, closed with a counted cash
 * reconciliation. Distinct from Shift, which is a recurring rota template.
 */
#[ORM\Entity(repositoryClass: PosShiftRepository::class)]
#[ORM\Table(name: '`pos_shifts`')]
#[ORM\Index(columns: ['status'], name: 'idx_pos_shifts_status')]
#[ORM\Index(columns: ['opened_by_id'], name: 'idx_pos_shifts_opened_by')]
class PosShift
{
    public const STATUS_OPEN = 'open';
    public const STATUS_CLOSED = 'closed';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'opened_by_id', nullable: false, onDelete: 'CASCADE')]
    private User $openedBy;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'closed_by_id', nullable: true, onDelete: 'SET NULL')]
    private ?User $closedBy = null;

    #[ORM\Column(type: 'string', length: 20, options: ['default' => 'open'])]
    private string $status = self::STATUS_OPEN;

    #[ORM\Column(type: 'decimal', precision: 19, scale: 4)]
    private string $openingFloat = '0.0000';

    #[ORM\Column(type: 'decimal', precision: 19, scale: 4)]
    private string $cashSales = '0.0000';

    #[ORM\Column(type: 'decimal', precision: 19, scale: 4)]
    private string $cashlessSales = '0.0000';

    #[ORM\Column(type: 'decimal', precision: 19, scale: 4)]
    private string $totalSales = '0.0000';

    #[ORM\Column(type: 'integer', options: ['default' => 0])]
    private int $transactionCount = 0;

    #[ORM\Column(type: 'decimal', precision: 19, scale: 4, nullable: true)]
    private ?string $countedCash = null;

    #[ORM\Column(type: 'decimal', precision: 19, scale: 4, nullable: true)]
    private ?string $expectedCash = null;

    /** countedCash - expectedCash; negative means the drawer is short. */
    #[ORM\Column(type: 'decimal', precision: 19, scale: 4, nullable: true)]
    private ?string $variance = null;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $notes = null;

    #[ORM\Column(type: 'datetime')]
    private \DateTime $openedAt;

    #[ORM\Column(type: 'datetime', nullable: true)]
    private ?\DateTime $closedAt = null;

    #[ORM\OneToMany(mappedBy: 'shift', targetEntity: Sale::class)]
    private Collection $sales;

    public function __construct()
    {
        $this->openedAt = new \DateTime();
        $this->sales = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getOpenedBy(): User
    {
        return $this->openedBy;
    }

    public function setOpenedBy(User $openedBy): self
    {
        $this->openedBy = $openedBy;
        return $this;
    }

    public function getClosedBy(): ?User
    {
        return $this->closedBy;
    }

    public function setClosedBy(?User $closedBy): self
    {
        $this->closedBy = $closedBy;
        return $this;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function isOpen(): bool
    {
        return $this->status === self::STATUS_OPEN;
    }

    public function setStatus(string $status): self
    {
        $this->status = $status;
        return $this;
    }

    public function getOpeningFloat(): string
    {
        return $this->openingFloat;
    }

    public function setOpeningFloat(mixed $openingFloat): self
    {
        $this->openingFloat = Money::normalise($openingFloat);
        return $this;
    }

    public function getCashSales(): string
    {
        return $this->cashSales;
    }

    public function setCashSales(mixed $cashSales): self
    {
        $this->cashSales = Money::normalise($cashSales);
        return $this;
    }

    public function getCashlessSales(): string
    {
        return $this->cashlessSales;
    }

    public function setCashlessSales(mixed $cashlessSales): self
    {
        $this->cashlessSales = Money::normalise($cashlessSales);
        return $this;
    }

    public function getTotalSales(): string
    {
        return $this->totalSales;
    }

    public function setTotalSales(mixed $totalSales): self
    {
        $this->totalSales = Money::normalise($totalSales);
        return $this;
    }

    public function getTransactionCount(): int
    {
        return $this->transactionCount;
    }

    public function setTransactionCount(int $transactionCount): self
    {
        $this->transactionCount = max(0, $transactionCount);
        return $this;
    }

    public function getCountedCash(): ?string
    {
        return $this->countedCash;
    }

    public function setCountedCash(mixed $countedCash): self
    {
        $this->countedCash = $countedCash === null ? null : Money::normalise($countedCash);
        return $this;
    }

    public function getExpectedCash(): ?string
    {
        return $this->expectedCash;
    }

    public function setExpectedCash(mixed $expectedCash): self
    {
        $this->expectedCash = $expectedCash === null ? null : Money::normalise($expectedCash);
        return $this;
    }

    public function getVariance(): ?string
    {
        return $this->variance;
    }

    public function setVariance(mixed $variance): self
    {
        $this->variance = $variance === null ? null : Money::normalise($variance);
        return $this;
    }

    public function getNotes(): ?string
    {
        return $this->notes;
    }

    public function setNotes(?string $notes): self
    {
        $this->notes = $notes;
        return $this;
    }

    public function getOpenedAt(): \DateTime
    {
        return $this->openedAt;
    }

    public function getClosedAt(): ?\DateTime
    {
        return $this->closedAt;
    }

    public function setClosedAt(?\DateTime $closedAt): self
    {
        $this->closedAt = $closedAt;
        return $this;
    }

    /** @return Collection<int, Sale> */
    public function getSales(): Collection
    {
        return $this->sales;
    }

    /**
     * Expected drawer cash when closing: opening float + completed cash sales.
     */
    public function computeExpectedCash(): string
    {
        return Money::add($this->openingFloat, $this->cashSales);
    }

    public function isShort(): bool
    {
        return $this->variance !== null && Money::isNegative($this->variance);
    }
}
