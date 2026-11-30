<?php
// src/Entity/SaleItem.php

namespace App\Entity;

use App\Service\Money;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: '`sale_items`')]
class SaleItem
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Sale::class, inversedBy: 'items')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Sale $sale;

    #[ORM\ManyToOne(targetEntity: Product::class)]
    #[ORM\JoinColumn(nullable: false)]
    private Product $product;

    #[ORM\Column(type: 'integer')]
    private int $quantity;

    /** Exact decimal string, NUMERIC(19,4). */
    #[ORM\Column(type: 'decimal', precision: 19, scale: 4)]
    private string $unitPrice = '0.0000';

    /** Exact decimal string, NUMERIC(19,4). */
    #[ORM\Column(type: 'decimal', precision: 19, scale: 4)]
    private string $subtotal = '0.0000';

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getSale(): ?Sale
    {
        return $this->sale ?? null;
    }

    public function setSale(?Sale $sale): self
    {
        if ($sale !== null) {
            $this->sale = $sale;
        }

        return $this;
    }

    public function getProduct(): Product
    {
        return $this->product;
    }

    public function setProduct(Product $product): self
    {
        $this->product = $product;
        return $this;
    }

    public function getQuantity(): int
    {
        return $this->quantity;
    }

    public function setQuantity(int $quantity): self
    {
        $this->quantity = $quantity;
        return $this;
    }

    public function getUnitPrice(): string
    {
        return $this->unitPrice;
    }

    public function setUnitPrice(mixed $unitPrice): self
    {
        $this->unitPrice = Money::normalise($unitPrice);
        return $this;
    }

    public function getSubtotal(): string
    {
        return $this->subtotal;
    }

    public function setSubtotal(mixed $subtotal): self
    {
        $this->subtotal = Money::normalise($subtotal);
        return $this;
    }

    /** Exact decimal subtotal: unit price x quantity. */
    public function calculateSubtotal(): self
    {
        $this->subtotal = Money::mul($this->unitPrice, $this->quantity);

        return $this;
    }

    /**
     * Fuel lines are sold in litres and therefore move the fuel stock ledger.
     */
    public function isFuel(): bool
    {
        return $this->product->getFuelType() !== null;
    }

    /** Litres dispensed; only meaningful when isFuel() is true. */
    public function getFuelLitres(): string
    {
        return Money::normalise($this->quantity, Money::VOLUME_SCALE);
    }
}
