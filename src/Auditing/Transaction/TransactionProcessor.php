<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Auditing\Transaction;

use DH\Auditor\Event\LifecycleEvent;
use DH\Auditor\Model\TransactionInterface;
use DH\Auditor\Model\TransactionType;
use DH\Auditor\Provider\Eloquent\EloquentProvider;
use DH\Auditor\Provider\Eloquent\Model\PivotTarget;
use DH\Auditor\Provider\Eloquent\Model\Transaction;
use DH\Auditor\Transaction\TransactionProcessorInterface;
use Illuminate\Database\Eloquent\Model;

final class TransactionProcessor implements TransactionProcessorInterface
{
    use AuditTrait;

    private ?\DateTimeZone $dateTimeZone = null;

    public function __construct(private readonly EloquentProvider $provider) {}

    /**
     * @param Transaction $transaction
     */
    public function process(TransactionInterface $transaction): void
    {
        $blame = $this->blame();

        $this->processInsertions($transaction, $blame);
        $this->processUpdates($transaction, $blame);
        $this->processAssociations($transaction, $blame);
        $this->processDissociations($transaction, $blame);
        $this->processDeletions($transaction, $blame);
    }

    /**
     * @param array<string, mixed> $blame
     */
    private function processInsertions(Transaction $transaction, array $blame): void
    {
        foreach ($transaction->getInserted() as $dto) {
            $model = $dto->source;
            \assert($model instanceof Model);

            $diff = $this->insertDiff($model, $dto->getChangeset());

            $this->audit([
                'action' => TransactionType::Insert,
                'blame' => $blame,
                'diff' => $diff,
                'entity' => $model::class,
                'id' => $model->getKey(),
                'transaction_hash' => $transaction->getTransactionHash(),
                'entity_object' => $model,
            ]);
        }
    }

    /**
     * @param array<string, mixed> $blame
     */
    private function processUpdates(Transaction $transaction, array $blame): void
    {
        foreach ($transaction->getUpdated() as $dto) {
            $model = $dto->source;
            \assert($model instanceof Model);

            $changeset = $dto->getChangeset();
            $dirty = $changeset['dirty'] ?? [];
            $originals = $changeset['originals'] ?? [];
            $diff = $this->updateDiff($model, $dirty, $originals);

            if ([] === $diff) {
                continue;
            }

            $this->audit([
                'action' => TransactionType::Update,
                'blame' => $blame,
                'diff' => $diff,
                'entity' => $model::class,
                'id' => $model->getKey(),
                'transaction_hash' => $transaction->getTransactionHash(),
                'entity_object' => $model,
            ]);
        }
    }

    /**
     * @param array<string, mixed> $blame
     */
    private function processDeletions(Transaction $transaction, array $blame): void
    {
        foreach ($transaction->getRemoved() as $dto) {
            $model = $dto->source;
            \assert($model instanceof Model);

            $id = $dto->getId();
            $diff = $this->summarize($model, ['id' => $id]);

            // Check for a per-model extra_data override (e.g., soft_delete flag)
            $extraDataOverride = $transaction->getRemoveExtraData($model);

            $this->audit([
                'action' => TransactionType::Remove,
                'blame' => $blame,
                'diff' => $diff,
                'entity' => $model::class,
                'id' => $id,
                'transaction_hash' => $transaction->getTransactionHash(),
                'entity_object' => $model,
                'extra_data_override' => $extraDataOverride,
            ]);
        }
    }

    /**
     * @param array<string, mixed> $blame
     */
    private function processAssociations(Transaction $transaction, array $blame): void
    {
        foreach ($transaction->getAssociated() as $dto) {
            $source = $dto->source;
            \assert($source instanceof Model);
            $target = $dto->getTarget();
            $mapping = $dto->getMapping();

            $this->auditPivot(TransactionType::Associate, $source, $target, $mapping, $transaction->getTransactionHash(), $blame);
        }
    }

    /**
     * @param array<string, mixed> $blame
     */
    private function processDissociations(Transaction $transaction, array $blame): void
    {
        foreach ($transaction->getDissociated() as $dto) {
            $source = $dto->source;
            \assert($source instanceof Model);
            $target = $dto->getTarget();
            $mapping = $dto->getMapping();

            $this->auditPivot(TransactionType::Dissociate, $source, $target, $mapping, $transaction->getTransactionHash(), $blame);
        }
    }

    /**
     * @param array<string, mixed> $mapping
     * @param array<string, mixed> $blame
     */
    private function auditPivot(TransactionType $type, Model $source, object $target, array $mapping, string $hash, array $blame): void
    {
        $targetId = $target instanceof PivotTarget ? $target->id : ($target instanceof Model ? $target->getKey() : null);
        $targetClass = $mapping['target_class'] ?? ($target instanceof Model ? $target::class : null);
        $joinTable = $mapping['join_table'] ?? null;

        $diff = [
            'source' => $this->summarize($source, ['field' => $mapping['relation'] ?? null]),
            'target' => [
                'id' => $targetId,
                'class' => $targetClass,
                'table' => $joinTable,
            ],
        ];

        $this->audit([
            'action' => $type,
            'blame' => $blame,
            'diff' => $diff,
            'entity' => $source::class,
            'id' => $source->getKey(),
            'transaction_hash' => $hash,
            'entity_object' => $source,
        ]);
    }

    private function notify(array $payload, ?object $entity = null): void
    {
        $dispatcher = $this->provider->getAuditor()->getEventDispatcher();
        $dispatcher->dispatch(new LifecycleEvent($payload, $entity));
    }

    /**
     * @param array{action: TransactionType, blame: array<string, mixed>, diff: mixed, entity: string, id: mixed, transaction_hash: string, entity_object: ?object, extra_data_override?: ?string} $data
     */
    private function audit(array $data): void
    {
        $entity = $data['entity'];
        $entityObject = $data['entity_object'] ?? null;
        $configuration = $this->provider->getConfiguration();
        $entities = $configuration->getEntities();

        if (!isset($entities[$entity]['computed_audit_table_name'])) {
            return;
        }

        $auditTable = $entities[$entity]['computed_audit_table_name'];
        $tz = $this->dateTimeZone ??= new \DateTimeZone($this->provider->getAuditor()->getConfiguration()->timezone);
        $dt = new \DateTimeImmutable('now', $tz);

        // If a per-entry extra_data override is provided, use it; otherwise use the global provider
        $extraData = \array_key_exists('extra_data_override', $data)
            ? $data['extra_data_override']
            : $this->extraData();

        $payload = [
            'entity' => $entity,
            'table' => $auditTable,
            'type' => $data['action']->value,
            'object_id' => (string) $data['id'],
            'discriminator' => null,
            'transaction_hash' => (string) $data['transaction_hash'],
            'diffs' => json_encode($data['diff'], JSON_THROW_ON_ERROR),
            'extra_data' => $extraData,
            'blame_id' => $data['blame']['user_id'],
            'blame_user' => $data['blame']['username'],
            'blame_user_fqdn' => $data['blame']['user_fqdn'],
            'blame_user_firewall' => $data['blame']['user_firewall'],
            'ip' => $data['blame']['client_ip'],
            'created_at' => $dt->format('Y-m-d H:i:s'),
        ];

        $this->notify($payload, $entityObject);
    }
}
