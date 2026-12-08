<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model;

use DH\Auditor\Attribute\Auditable;
use DH\Auditor\Attribute\AuditRoot;

#[Auditable]
#[AuditRoot('post')]
#[AuditRoot('post.author')]
class RootedComment extends Comment {}
