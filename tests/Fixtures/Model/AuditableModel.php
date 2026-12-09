<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model;

use DH\Auditor\Attribute\Auditable;
use DH\Auditor\Attribute\Ignore;
use DH\Auditor\Attribute\Security;
use Illuminate\Database\Eloquent\Model;

#[Auditable(enabled: true, maxAge: 'P1Y', maxEntries: 100)]
#[Security(view: ['ROLE_ADMIN'])]
class AuditableModel extends Model
{
    public string $name = '';

    #[Ignore]
    public string $secret = '';
}
