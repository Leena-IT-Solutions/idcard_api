<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PrintingPressUser extends Model
{
    public const ROLE_OWNER = 'owner';
    public const ROLE_STAFF = 'staff';

    protected $fillable = [
        'printing_press_id',
        'user_id',
        'role',
    ];

    public function press(): BelongsTo
    {
        return $this->belongsTo(PrintingPress::class, 'printing_press_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
