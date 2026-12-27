<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrganizationPress extends Model
{
    public const STATUS_ACTIVE = 'active';
    public const STATUS_REVOKED = 'revoked';

    public const LINKED_CREATED = 'created';
    public const LINKED_INVITE_LINK = 'invite_link';
    public const LINKED_CODE = 'code';

    protected $table = 'organization_press';

    protected $fillable = [
        'school_id',
        'printing_press_id',
        'linked_via',
        'status',
        'created_by',
        'revoked_by',
        'revoked_at',
    ];

    protected function casts(): array
    {
        return [
            'revoked_at' => 'datetime',
        ];
    }

    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }

    public function press(): BelongsTo
    {
        return $this->belongsTo(PrintingPress::class, 'printing_press_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function revoker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'revoked_by');
    }
}
