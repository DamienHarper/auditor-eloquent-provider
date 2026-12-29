<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Diagnostic;

/**
 * #[Auditable] is not inherited.
 */
class ChildOfMarkedTag extends MarkedTag {}
