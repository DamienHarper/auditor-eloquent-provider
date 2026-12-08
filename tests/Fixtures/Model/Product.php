<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model;

use DH\Auditor\Attribute\DiffLabel;
use DH\Auditor\Attribute\Mask;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Resolver\CategoryLabelResolver;
use Illuminate\Database\Eloquent\Casts\AsArrayObject;
use Illuminate\Database\Eloquent\Casts\AsCollection;
use Illuminate\Database\Eloquent\Model;

#[DiffLabel(resolver: CategoryLabelResolver::class, field: 'category_id')]
#[DiffLabel(resolver: CategoryLabelResolver::class, field: 'secret_category_id')]
#[Mask(field: 'secret_category_id')]
#[Mask(field: 'secret_options')]
class Product extends Model
{
    public $timestamps = false;

    protected $table = 'products';

    protected $casts = [
        'options' => 'array',
        'settings' => 'json',
        'meta' => AsArrayObject::class,
        'tags' => AsCollection::class,
        'secret_options' => 'array',
        'encrypted_options' => 'encrypted:array',
    ];
}
