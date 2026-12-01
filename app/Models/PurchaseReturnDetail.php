<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PurchaseReturnDetail extends Model
{
    protected $table = 'purchase_return_details';

    protected $fillable = [
        'company_id', 'branch_id', 'store_id', 'return_id', 'original_detail_id',
        'item_id', 'karat_id', 'gold_type', 'description',
        'weight', 'original_weight', 'stone_weight', 'net_weight', 'gross_weight',
        'gram_price', 'making_charge', 'quantity',
        'tax_id', 'tax_rate', 'price_before_tax', 'tax_amount',
        'discount_amount', 'discount_percent', 'price_after_discount', 'price_with_tax',
        'currency_id', 'exchange_rate', 'price_with_exchange', 'net_amount', 'user_id',
    ];

    protected $casts = [
        'weight' => 'decimal:3',
        'original_weight' => 'decimal:3',
        'stone_weight' => 'decimal:3',
        'net_weight' => 'decimal:3',
        'gross_weight' => 'decimal:3',
        'gram_price' => 'decimal:4',
        'making_charge' => 'decimal:4',
        'quantity' => 'decimal:3',
        'tax_rate' => 'decimal:4',
        'price_before_tax' => 'decimal:2',
        'tax_amount' => 'decimal:2',
        'discount_amount' => 'decimal:2',
        'discount_percent' => 'decimal:4',
        'price_after_discount' => 'decimal:2',
        'price_with_tax' => 'decimal:2',
        'exchange_rate' => 'decimal:6',
        'price_with_exchange' => 'decimal:2',
        'net_amount' => 'decimal:2',
    ];

    public function returnDoc(): BelongsTo
    {
        return $this->belongsTo(PurchaseReturn::class, 'return_id');
    }

    public function originalDetail(): BelongsTo
    {
        return $this->belongsTo(PurchaseInvoiceDetail::class, 'original_detail_id');
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class, 'item_id');
    }

    public function karat(): BelongsTo
    {
        return $this->belongsTo(Karat::class, 'karat_id');
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class, 'store_id');
    }
}
