<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Fixtures\Revert;

use Illuminate\Database\Eloquent\Relations\Pivot;

class InvoiceLabel extends Pivot
{
    public $timestamps = false;

    protected $table = 'invoice_label';
}
