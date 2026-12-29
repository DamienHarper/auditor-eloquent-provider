<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Diagnostic;

use DH\Auditor\Attribute\Auditable;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Tag;

#[Auditable]
class MarkedTag extends Tag {}
