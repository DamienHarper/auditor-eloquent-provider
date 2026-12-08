<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model;

use DH\Auditor\Attribute\Auditable;
use DH\Auditor\Attribute\Ignore;
use DH\Auditor\Attribute\Mask;
use DH\Auditor\Masking\MaskStrategy;
use Illuminate\Database\Eloquent\Model;

#[Auditable]
#[Mask(field: 'password')]
#[Mask(strategy: MaskStrategy::KeyedHash, field: 'email')]
#[Ignore(field: 'remember_token')]
class Account extends Model
{
    public $timestamps = false;

    protected $table = 'accounts';

    protected $fillable = ['username', 'email', 'password', 'remember_token'];
}
