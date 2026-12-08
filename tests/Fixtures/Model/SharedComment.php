<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model;

/**
 * A second model on the comments table: its entries share the audit table of Comment.
 */
class SharedComment extends Comment {}
