<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OpeningDuePayment extends TenantModel
{
    protected $fillable = ['organization_id', 'contact_id', 'branch_id', 'created_by', 'amount', 'payment_method', 'payment_date', 'notes'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'payment_date' => 'date'];
    }

    public function receiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
