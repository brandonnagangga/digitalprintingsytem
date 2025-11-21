<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrderItem extends Model
{
    protected $fillable = [
        'order_id', 'file_id', 'copies', 'paper_size', 'color_mode', 'sides', 'binding', 'lamination', 'unit_price', 'subtotal',
    ];

    protected $casts = [
        'lamination' => 'boolean',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function file(): BelongsTo
    {
        return $this->belongsTo(File::class);
    }
}
