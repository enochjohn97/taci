<?php
// src/Entity/Sale.php

namespace App\Entity;

use App\Repository\SaleRepository;
use App\Service\Money;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: SaleRepository::class)]
#[ORM\Table(name: '`sales`')]
#[ORM\Index(columns: ['cashier_id'], name: 'idx_cashier')]
#[ORM\Index(columns: ['created_at'], name: 'idx_created_at')]
#[ORM\Index(columns: ['pos_shift_id'], name: 'idx_sales_pos_shift')]
#[ORM\UniqueConstraint(name: 'uniq_sales_cashier_idempotency', columns: ['cashier_id', 'idempotency_key'])]
class Sale
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private User $cashier;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'customer_id', nullable: true, onDelete: 'SET NULL')]
    private ?User $customer = null;

    /** Exact decimal string, NUMERIC(19,4). */
    #[ORM\Column(type: 'decimal', precision: 19, scale: 4)]
    private string $totalAmount = '0.0000';

    /** Exact decimal string, NUMERIC(19,4). */
    #[ORM\Column(type: 'decimal', precision: 19, scale: 4)]
    private string $discountAmount = '0.0000';

    /** Exact decimal string, NUMERIC(19,4). */
    #[ORM\Column(type: 'decimal', precision: 19, scale: 4)]
    private string $loyaltyPointsUsed = '0.0000';

    #[ORM\Column(type: 'string', length: 50)]
    private string $paymentMethod; // cash, card, transfer, pos, paystack

    /**
     * Key supplied by the register for the submission that created this sale.
     * A retried or double-submitted sale reuses it so the request resolves to
     * this row instead of charging and debiting stock a second time.
     */
    #[ORM\Column(type: 'string', length: 80, nullable: true)]
    private ?string $idempotencyKey = null;

    #[ORM\Column(type: 'string', length: 50, options: ['default' => 'completed'])]
    private string $status = 'completed'; // completed, voided, refunded

    /** The till session the sale belongs to. Nullable for historical sales. */
    #[ORM\ManyToOne(targetEntity: PosShift::class, inversedBy: 'sales')]
    #[ORM\JoinColumn(name: 'pos_shift_id', nullable: true, onDelete: 'SET NULL')]
    private ?PosShift $shift = null;

    #[ORM\OneToMany(mappedBy: 'sale', targetEntity: SaleItem::class, cascade: ['persist', 'remove'])]
    private Collection $items;

    #[ORM\Column(type: 'datetime')]
    private \DateTime $createdAt;

    #[ORM\Column(type: 'datetime')]
    private \DateTime $updatedAt;

    #[ORM\Column(type: 'string', length: 255, nullable: true)]
    private ?string $receiptPath = null;

    public function __construct()
    {
        $this->items = new ArrayCollection();
        $this->createdAt = new \DateTime();
        $this->updatedAt = new \DateTime();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getCashier(): User
    {
        return $this->cashier;
    }

    public function setCashier(User $cashier): self
    {
        $this->cashier = $cashier;
        return $this;
    }

    public function getCustomer(): ?User
    {
        return $this->customer;
    }

    public function setCustomer(?User $customer): self
    {
        $this->customer = $customer;
        return $this;
    }

    public function getTotalAmount(): string
    {
        return $this->totalAmount;
    }

    public function setTotalAmount(mixed $totalAmount): self
    {
        $this->totalAmount = Money::normalise($totalAmount);
        return $this;
    }

    public function getDiscountAmount(): string
    {
        return $this->discountAmount;
    }

    public function setDiscountAmount(mixed $discountAmount): self
    {
        $this->discountAmount = Money::normalise($discountAmount);
        return $this;
    }

    public function getLoyaltyPointsUsed(): string
    {
        return $this->loyaltyPointsUsed;
    }

    public function setLoyaltyPointsUsed(mixed $loyaltyPointsUsed): self
    {
        $this->loyaltyPointsUsed = Money::normalise($loyaltyPointsUsed);
        return $this;
    }

    public function getPaymentMethod(): string
    {
        return $this->paymentMethod;
    }

    public function setPaymentMethod(string $paymentMethod): self
    {
        $this->paymentMethod = $paymentMethod;
        return $this;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function setStatus(string $status): self
    {
        $this->status = $status;
        return $this;
    }

    public function getIdempotencyKey(): ?string
    {
        return $this->idempotencyKey;
    }

    public function setIdempotencyKey(?string $idempotencyKey): self
    {
        $this->idempotencyKey = $idempotencyKey;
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

    public function getItems(): Collection
    {
        return $this->items;
    }

    public function addItem(SaleItem $item): self
    {
        if (!$this->items->contains($item)) {
            $this->items->add($item);
            $item->setSale($this);
        }
        return $this;
    }

    public function removeItem(SaleItem $item): self
    {
        if ($this->items->removeElement($item) && $item->getSale() === $this) {
            $item->setSale(null);
        }
        return $this;
    }

    public function getCreatedAt(): \DateTime
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): \DateTime
    {
        return $this->updatedAt;
    }

    public function setUpdatedAt(\DateTime $updatedAt): self
    {
        $this->updatedAt = $updatedAt;
        return $this;
    }

    public function getReceiptPath(): ?string
    {
        return $this->receiptPath;
    }

    public function setReceiptPath(?string $receiptPath): self
    {
        $this->receiptPath = $receiptPath;
        return $this;
    }

    /**
     * Net amount after discount, as an exact decimal string.
     */
    public function getNetAmount(): string
    {
        return Money::sub($this->totalAmount, $this->discountAmount);
    }

    public function getItemCount(): int
    {
        return $this->items->count();
    }

    /** True when any line sells fuel (litres), which touches the fuel ledger. */
    public function hasFuelItems(): bool
    {
        foreach ($this->items as $item) {
            if ($item->isFuel()) {
                return true;
            }
        }

        return false;
    }
}
