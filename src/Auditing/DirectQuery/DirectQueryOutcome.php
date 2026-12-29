<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Auditing\DirectQuery;

/**
 * What became of a direct statement on the table of audited models, once it has run.
 */
enum DirectQueryOutcome: string
{
    /** `direct_queries: 'warn'`: its changes are not audited, a warning was logged if it changed rows. */
    case Reported = 'reported';

    /** `direct_queries: 'audit'`: its changes are recorded, their entries written when the transaction is committed. */
    case Audited = 'audited';

    /** `direct_queries: 'audit'` with `direct_queries_unsupported: 'log'`: it could not be audited and ran without. */
    case NotAudited = 'not_audited';
}
