<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Diagnostic;

use Illuminate\Database\Eloquent\Model;

/**
 * The attributes of the core are not imported: PHP reads them in the namespace of the class, where they do not exist.
 */
#[Auditable]
class ForgottenImport extends Model
{
    protected $table = 'authors';

    #[Ignore]
    private ?string $internal = null;
}
