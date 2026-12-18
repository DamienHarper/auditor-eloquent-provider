<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model;

use DH\Auditor\Attribute\Auditable;

/**
 * A model of the tags table whose entries are chained by its attribute (integrity).
 */
#[Auditable(integrity: true)]
class ChainedTag extends Tag {}
