<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Model;

use Illuminate\Database\Eloquent\Model;

/**
 * An audit root a model belongs to (see #[AuditRoot] and the "root_resolver" option), resolved when the change is
 * recorded.
 *
 * The key of a root that is not saved yet (a root given by the "root_resolver" and saved later in the transaction) is
 * read from the root when the audit entries are written.
 *
 * @internal
 */
final readonly class RootReference
{
    /**
     * @param string      $path  root path (or resolver key) that led to the root, such as "post" or "comment.post"
     * @param string      $class FQCN of the root model
     * @param null|string $id    key of the root, in the format of the object_id column; null while it is not saved
     * @param null|Model  $root  the root itself, kept to read its key later when it is not saved yet
     */
    public function __construct(
        public string $path,
        public string $class,
        public ?string $id,
        public ?Model $root = null,
    ) {}

    /**
     * Key of a model in the format of the object_id column, or null when it has none (yet).
     */
    public static function identify(Model $model): ?string
    {
        $key = $model->getKey();

        return (\is_scalar($key) || $key instanceof \Stringable) && '' !== (string) $key ? (string) $key : null;
    }

    public function key(): string
    {
        return $this->path."\0".$this->class."\0".($this->id ?? '#'.spl_object_id($this->root ?? $this));
    }

    /**
     * @return null|array{root_class: string, root_id: string, root_path: string} null when the root has no key
     */
    public function toArray(): ?array
    {
        $id = $this->id ?? ($this->root instanceof Model ? self::identify($this->root) : null);
        if (null === $id) {
            return null;
        }

        return [
            'root_class' => $this->class,
            'root_id' => $id,
            'root_path' => $this->path,
        ];
    }
}
