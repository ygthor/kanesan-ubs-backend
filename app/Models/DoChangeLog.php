<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class DoChangeLog extends Model
{
    use HasFactory;

    protected $table = 'do_change_logs';

    protected $fillable = [
        'order_id',
        'reference_no',
        'action',
        'remark',
        'old_data',
        'created_by',
        'created_by_name',
    ];

    protected $casts = [
        'old_data' => 'array',
    ];

    public function order()
    {
        return $this->belongsTo(Order::class, 'order_id');
    }
}
