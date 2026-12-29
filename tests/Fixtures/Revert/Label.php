<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Fixtures\Revert;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A generated key that is not a number, and a soft deletion.
 */
class Label extends Model
{
    use HasUlids;
    use SoftDeletes;

    public $timestamps = false;

    protected $table = 'labels';

    protected $guarded = [];

    public function invoices(): BelongsToMany
    {
        return $this->belongsToMany(Invoice::class, 'invoice_label', 'label_id', 'invoice_id')->using(InvoiceLabel::class);
    }
}
