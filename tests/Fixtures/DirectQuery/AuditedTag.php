<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Fixtures\DirectQuery;

use DH\Auditor\Attribute\Auditable;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Tag;

/**
 * Shares the table of Tag.
 */
#[Auditable(directQueries: Auditable::DIRECT_QUERIES_AUDIT)]
class AuditedTag extends Tag {}
