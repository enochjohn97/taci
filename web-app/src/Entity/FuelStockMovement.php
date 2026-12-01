<?php

declare(strict_types=1);

namespace App\Entity;

use App\Service\Money;
use Doctrine\ORM\Mapping as ORM;

/**
 * Immutable audit trail for every fuel stock change, tied to the sale that
 * caused it so stock movements and sales reconcile.
 */
#[ORM\Entity]
#[ORM\Table(name: '`fuel_stock_movements`')]
#[ORM\Index(columns: ['sale_id'], name: 'idx_fuel_movements_sale')]
#[ORM\Index(columns: ['fuel_stock_id'], name: 'idx_fuel_movements_stock')]
#[ORM\Index(columns: ['pos_shift_id'], name: 'idx_fuel_movements_shift')]
class FuelStockMovement
{
    public const TYPE_SALE = 'sale';
    public const TYPE_VOID = 'void';
    public const TYPE_REFUND = 'refund';
    public const TYPE_RECEIPT = 'receipt';
    public const TYPE_ADJUSTMENT = 'adjustment';
    public const TYPE_DIP = 'dip';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: FuelStock::class)]
    #[ORM\JoinColumn(name: 'fuel_stock_id', nullable: false, onDelete: 'CASCADE')]
    private FuelStock $fuelStock;

    #[ORM\ManyToOne(targetEntity: Sale::class)]
    #[ORM\JoinColumn(name: 'sale_id', nullable: true, onDelete: 'SET NULL')]
    private ?Sale $sale = null;

    #[ORM\ManyToOne(targetEntity: PosShift::class)]
    #[ORM\JoinColumn(name: 'pos_shift_id', nullable: true, onDelete: 'SET NULL')]
    private ?PosShift $shift = null;

    #[ORM\Column(type: 'string', length: 20)]
    private string $type = self::TYPE_SALE;

    /** Litres moved, or measured for a dip; direction is implied by type. */
    #[ORM\Column(type: 'decimal', precision: 19, scale: 4)]
    private string $liters = '0.0000';

    #[ORM\Column(name: 'balance_after', type: 'decimal', precision: 19, scale: 4)]
    private string $balanceAfter = '0.0000';

    /**
     * Dip readings only: physically measured litres minus the litres the ledger
     * expected. Negative means the tank holds less than the books say.
     */
    #[ORM\Column(name: 'variance', type: 'decimal', precision: 19, scale: 4, nullable: true)]
    private ?string $variance = null;

    /**
     * A dip measured outside the tank's tolerance: the reading is kept for audit
     * but the ledger is untouched until a human confirms it.
     */
    #[ORM\Column(name: 'pending_confirmation', type: 'boolean', options: ['default' => false])]
    private bool $pendingConfirmation = false;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'performed_by_id', nullable: false, onDelete: 'CASCADE')]
    private User $performedBy;

    #[ORM\Column(type: 'string', length: 100, nullable: true)]
    private ?string $reference = null;

    #[ORM\Column(name: 'created_at', type: 'datetime')]
    private \DateTime $createdAt;

    public function __construct()
    {
        $this->createdAt = new \DateTime();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getFuelStock(): FuelStock
    {
        return $this->fuelStock;
    }

    public function setFuelStock(FuelStock $fuelStock): self
    {
        $this->fuelStock = $fuelStock;
        return $this;
    }

    public function getSale(): ?Sale
    {
        return $this->sale;
    }

    public function setSale(?Sale $sale): self
    {
        $this->sale = $sale;
        return $this;
    }

    public function getShift(): ?PosShift
    {
        return $this->shift;
    }

    public function setShift(?PosShift $shift): self
    {
        $this->shift = $shift;
        return $this;
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function setType(string $type): self
    {
        $this->type = $type;
        return $this;
    }

    public function getLiters(): string
    {
        return $this->liters;
    }

    public function setLiters(mixed $liters): self
    {
        $this->liters = Money::normalise($liters, Money::VOLUME_SCALE);
        return $this;
    }

    public function getBalanceAfter(): string
    {
        return $this->balanceAfter;
    }

    public function setBalanceAfter(mixed $balanceAfter): self
    {
        $this->balanceAfter = Money::normalise($balanceAfter, Money::VOLUME_SCALE);
        return $this;
    }

    public function getVariance(): ?string
    {
        return $this->variance;
    }

    public function setVariance(mixed $variance): self
    {
        $this->variance = $variance === null ? null : Money::normalise($variance, Money::VOLUME_SCALE);
        return $this;
    }

    public function isPendingConfirmation(): bool
    {
        return $this->pendingConfirmation;
    }

    public function setPendingConfirmation(bool $pendingConfirmation): self
    {
        $this->pendingConfirmation = $pendingConfirmation;
        return $this;
    }

    public function getPerformedBy(): User
    {
        return $this->performedBy;
    }

    public function setPerformedBy(User $performedBy): self
    {
        $this->performedBy = $performedBy;
        return $this;
    }

    public function getReference(): ?string
    {
        return $this->reference;
    }

    public function setReference(?string $reference): self
    {
        $this->reference = $reference;
        return $this;
    }

    public function getCreatedAt(): \DateTime
    {
        return $this->createdAt;
    }

    public function getReconciliationVariance(): ?string
    {
        if ($this->type !== self::TYPE_DIP) {
            return null;
        }

        // Older dips only stored the two readings; derive the variance for them.
        return $this->variance ?? Money::sub($this->liters, $this->balanceAfter);
    }
}
