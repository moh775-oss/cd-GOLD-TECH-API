<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PurchaseInvoice extends Model
{
    protected $table = 'purchase_invoices';

    protected $fillable = [
        'company_id', 'branch_id', 'store_id', 'doc_no', 'doc_date',
        'contact_id', 'cost_center_id', 'safe_id', 'bank_id',
        'payment_method', 'currency_id', 'exchange_rate', 'price_with_exchange',
        'tax_id', 'tax_rate', 'price_before_tax', 'tax_amount',
        'discount_amount', 'price_after_discount', 'price_with_tax',
        'total_weight', 'total_quantity', 'total_original_weight', 'total_gross_weight',
        'total_making', 'total_amount', 'paid_amount', 'remaining_amount',
        'transaction_type', 'gold_type', 'status', 'notes', 'user_id',
    ];

    protected $casts = [
        'doc_date' => 'date',
        'exchange_rate' => 'decimal:6',
        'price_with_exchange' => 'decimal:2',
        'tax_rate' => 'decimal:4',
        'price_before_tax' => 'decimal:2',
        'tax_amount' => 'decimal:2',
        'discount_amount' => 'decimal:2',
        'price_after_discount' => 'decimal:2',
        'price_with_tax' => 'decimal:2',
        'total_weight' => 'decimal:3',
        'total_quantity' => 'decimal:3',
        'total_original_weight' => 'decimal:3',
        'total_gross_weight' => 'decimal:3',
        'total_making' => 'decimal:2',
        'total_amount' => 'decimal:2',
        'paid_amount' => 'decimal:2',
        'remaining_amount' => 'decimal:2',
    ];

    public function details(): HasMany
    {
        return $this->hasMany(PurchaseInvoiceDetail::class, 'invoice_id');
    }

    public function returns(): HasMany
    {
        return $this->hasMany(PurchaseReturn::class, 'invoice_id');
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'contact_id');
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class, 'store_id');
    }
}
