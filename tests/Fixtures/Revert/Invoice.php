<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Fixtures\Revert;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * Refers to its customer and to the invoice it corrects, by foreign keys of the database.
 */
class Invoice extends Model
{
    public $timestamps = false;

    protected $table = 'invoices';

    protected $guarded = [];

    // without return type, as in many applications
    public function labels()
    {
        return $this->belongsToMany(Label::class, 'invoice_label')->using(InvoiceLabel::class)->withPivot('position');
    }

    public function namedLabels(): BelongsToMany
    {
        return $this->belongsToMany(Label::class, 'invoice_label', 'invoice_id', 'label_id', 'id', 'name');
    }
}
