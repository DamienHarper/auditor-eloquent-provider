<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Service;

use DH\Auditor\Provider\Service\AbstractService;
use Illuminate\Database\Connection;

abstract class EloquentService extends AbstractService
{
    public function __construct(string $name, private readonly Connection $connection)
    {
        parent::__construct($name);
    }

    public function getConnection(): Connection
    {
        return $this->connection;
    }
}
