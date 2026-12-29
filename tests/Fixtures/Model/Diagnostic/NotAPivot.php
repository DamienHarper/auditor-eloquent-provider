<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Diagnostic;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Concerns\AsPivot;

/**
 * Laravel accepts it in using(), and the auditor does not hear it.
 */
class NotAPivot extends Model
{
    use AsPivot;

    public $timestamps = false;

    protected $table = 'post_tag';
}
