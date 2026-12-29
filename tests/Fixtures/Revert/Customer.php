<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Fixtures\Revert;

use DH\Auditor\Attribute\Ignore;
use DH\Auditor\Attribute\Mask;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A column of each kind, with timestamps.
 */
#[Mask(field: 'secret')]
#[Ignore(field: 'note')]
class Customer extends Model
{
    protected $table = 'customers';

    protected $guarded = [];

    protected $casts = [
        'level' => Level::class,
        'balance' => 'decimal:2',
        'active' => 'boolean',
        'born_on' => 'date',
        'settings' => 'array',
        'code' => 'encrypted',
    ];

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }
}
