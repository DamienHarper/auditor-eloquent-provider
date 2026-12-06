<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Model;

/**
 * An audit root a model belongs to (see #[AuditRoot]), resolved when the change is recorded.
 *
 * @internal
 */
final readonly class RootReference
{
    /**
     * @param string $path  root path that led to the root, such as "post" or "comment.post"
     * @param string $class FQCN of the root model
     * @param string $id    key of the root, in the format of the object_id column
     */
    public function __construct(
        public string $path,
        public string $class,
        public string $id,
    ) {}

    public function key(): string
    {
        return $this->path."\0".$this->class."\0".$this->id;
    }

    /**
     * @return array{root_class: string, root_id: string, root_path: string}
     */
    public function toArray(): array
    {
        return [
            'root_class' => $this->class,
            'root_id' => $this->id,
            'root_path' => $this->path,
        ];
    }
}
