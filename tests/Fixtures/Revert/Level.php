<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Fixtures\Revert;

enum Level: string
{
    case Silver = 'silver';
    case Gold = 'gold';
}
