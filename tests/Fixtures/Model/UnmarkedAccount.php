<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model;

use DH\Auditor\Attribute\Ignore;
use DH\Auditor\Attribute\Mask;
use DH\Auditor\Attribute\Security;
use Illuminate\Database\Eloquent\Model;

/**
 * Attributes without #[Auditable]: they apply when the class is configured explicitly.
 */
#[Mask(field: 'password')]
#[Ignore(field: 'remember_token')]
#[Security(view: ['ROLE_ADMIN'])]
class UnmarkedAccount extends Model
{
    public $timestamps = false;

    protected $table = 'accounts';

    protected $fillable = ['username', 'email', 'password', 'remember_token'];
}
