<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\FuelStockRepository;
use App\Service\Money;
use Doctrine\ORM\Mapping as ORM;

/**
 * On-hand fuel balance per fuel type (PMS/AGO/DPK/LPG), in litres.
 * Mutated only through debit()/credit() so a negative balance is impossible.
 */
#[ORM\Entity(repositoryClass: FuelStockRepository::class)]
#[ORM\Table(name: '`fuel_stocks`')]
#[ORM\UniqueConstraint(name: 'uniq_fuel_stocks_type', columns: ['fuel_type'])]
class FuelStock
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\Column(name: 'fuel_type', type: 'string', length: 20)]
    private string $fuelType;

    /** Exact litres, NUMERIC(19,4). */
    #[ORM\Column(name: 'liters_on_hand', type: 'decimal', precision: 19, scale: 4)]
    private string $litersOnHand = '0.0000';

    /**
     * Dip variance accepted without confirmation: the larger of this many litres
     * and this percentage of the ledger balance. Both zero demands confirmation
     * for any variance at all.
     */
    #[ORM\Column(name: 'dip_tolerance_liters', type: 'decimal', precision: 19, scale: 4, options: ['default' => '0.0000'])]
    private string $dipToleranceLiters = '0.0000';

    #[ORM\Column(name: 'dip_tolerance_percent', type: 'decimal', precision: 5, scale: 2, options: ['default' => '0.00'])]
    private string $dipTolerancePercent = '0.00';

    #[ORM\Column(name: 'updated_at', type: 'datetime')]
    private \DateTime $updatedAt;

    public function __construct(string $fuelType)
    {
        $this->fuelType = strtoupper(trim($fuelType));
        $this->updatedAt = new \DateTime();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getFuelType(): string
    {
        return $this->fuelType;
    }

    public function getLitersOnHand(): string
    {
        return $this->litersOnHand;
    }

    public function setLitersOnHand(mixed $liters): self
    {
        $value = Money::normalise($liters, Money::VOLUME_SCALE);
        if (Money::isNegative($value)) {
            throw new \DomainException(sprintf('%s stock cannot be negative.', $this->fuelType));
        }

        $this->litersOnHand = $value;
        $this->updatedAt = new \DateTime();

        return $this;
    }

    /**
     * Remove litres for a sale. Throws before any state change when the
     * balance is insufficient, so a failed deduction never leaves a partial edit.
     */
    public function debit(mixed $liters): self
    {
        $amount = Money::normalise($liters, Money::VOLUME_SCALE);
        if (Money::isNegative($amount) || Money::isZero($amount)) {
            throw new \InvalidArgumentException('Fuel quantity to deduct must be greater than zero.');
        }

        if (Money::compare($this->litersOnHand, $amount) < 0) {
            throw new \DomainException(sprintf(
                'Insufficient %s stock: %s L available, %s L required.',
                $this->fuelType,
                $this->litersOnHand,
                $amount,
            ));
        }

        $this->litersOnHand = Money::sub($this->litersOnHand, $amount);
        $this->updatedAt = new \DateTime();

        return $this;
    }

    /** Return litres (voids/reversals). */
    public function credit(mixed $liters): self
    {
        $amount = Money::normalise($liters, Money::VOLUME_SCALE);
        if (Money::isNegative($amount) || Money::isZero($amount)) {
            throw new \InvalidArgumentException('Fuel quantity to restore must be greater than zero.');
        }

        $this->litersOnHand = Money::add($this->litersOnHand, $amount);
        $this->updatedAt = new \DateTime();

        return $this;
    }

    public function getDipToleranceLiters(): string
    {
        return $this->dipToleranceLiters;
    }

    public function setDipToleranceLiters(mixed $liters): self
    {
        $value = Money::normalise($liters, Money::VOLUME_SCALE);
        if (Money::isNegative($value)) {
            throw new \InvalidArgumentException('Dip tolerance cannot be negative.');
        }

        $this->dipToleranceLiters = $value;

        return $this;
    }

    public function getDipTolerancePercent(): string
    {
        return $this->dipTolerancePercent;
    }

    public function setDipTolerancePercent(mixed $percent): self
    {
        $value = Money::normalise($percent, 2);
        if (Money::isNegative($value) || Money::compare($value, 100) > 0) {
            throw new \InvalidArgumentException('Dip tolerance percent must be between 0 and 100.');
        }

        $this->dipTolerancePercent = $value;

        return $this;
    }

    public function getUpdatedAt(): \DateTime
    {
        return $this->updatedAt;
    }
}
