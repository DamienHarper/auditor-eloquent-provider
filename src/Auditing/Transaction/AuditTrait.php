<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Auditing\Transaction;

use DH\Auditor\User\UserInterface;
use Illuminate\Database\Eloquent\Model;

trait AuditTrait
{
    /**
     * Returns a summary array describing the model (used in audit diffs).
     *
     * @param array<string, mixed> $extra
     *
     * @return array<string, mixed>
     */
    private function summarize(Model $model, array $extra = []): array
    {
        $key = $model->getKey();

        if (method_exists($model, '__toString')) {
            try {
                $label = (string) $model;
            } catch (\Throwable) {
                $label = $model::class.'#'.$key;
            }
        } else {
            $label = $model::class.'#'.$key;
        }

        return array_merge([
            'id' => $key,
            'class' => $model::class,
            'label' => $label,
            'table' => $model->getTable(),
        ], $extra);
    }

    /**
     * Builds a diff array for an INSERT operation from all model attributes.
     *
     * @param array<string, mixed> $attributes
     *
     * @return array<string, mixed>
     */
    private function insertDiff(Model $model, array $attributes): array
    {
        $diff = ['@source' => $this->summarize($model)];
        $configuration = $this->provider->getConfiguration();
        $globalIgnored = $configuration->getIgnoredColumns();
        $entityIgnored = $configuration->getEntities()[$model::class]['ignored_columns'] ?? [];

        foreach ($attributes as $field => $value) {
            if (\in_array($field, $globalIgnored, true)) {
                continue;
            }

            if (\in_array($field, $entityIgnored, true)) {
                continue;
            }

            if (null !== $value) {
                $diff[$field] = ['new' => $value];
            }
        }

        return array_filter($diff, static fn (mixed $v): bool => [] !== $v);
    }

    /**
     * Builds a diff array for an UPDATE operation from dirty/original pairs.
     *
     * @param array<string, mixed> $dirty     new values (getDirty())
     * @param array<string, mixed> $originals old values (getOriginal() per dirty key)
     *
     * @return array<string, mixed>
     */
    private function updateDiff(Model $model, array $dirty, array $originals): array
    {
        $diff = [];
        $configuration = $this->provider->getConfiguration();
        $globalIgnored = $configuration->getIgnoredColumns();
        $entityIgnored = $configuration->getEntities()[$model::class]['ignored_columns'] ?? [];

        foreach ($dirty as $field => $new) {
            if (\in_array($field, $globalIgnored, true)) {
                continue;
            }

            if (\in_array($field, $entityIgnored, true)) {
                continue;
            }

            $old = $originals[$field] ?? null;

            if ($old === $new) {
                continue;
            }

            $entry = [];

            if (null !== $old) {
                $entry['old'] = $old;
            }

            if (null !== $new) {
                $entry['new'] = $new;
            }

            if ([] !== $entry) {
                $diff[$field] = $entry;
            }
        }

        return $diff;
    }

    /**
     * Returns blame information (user, IP, firewall).
     *
     * @return array{client_ip: null|string, user_firewall: null|string, user_fqdn: null|string, user_id: null|int|string, username: null|string}
     */
    private function blame(): array
    {
        $user_id = null;
        $username = null;
        $client_ip = null;
        $user_fqdn = null;
        $user_firewall = null;

        $securityProvider = $this->provider->getAuditor()->getConfiguration()->getSecurityProvider();
        if (null !== $securityProvider) {
            [$client_ip, $user_firewall] = $securityProvider();
        }

        $userProvider = $this->provider->getAuditor()->getConfiguration()->getUserProvider();
        $user = null === $userProvider ? null : $userProvider();
        if ($user instanceof UserInterface) {
            $user_id = $user->identifier;
            $username = $user->username;
            $user_fqdn = $user::class;
        }

        return [
            'client_ip' => $client_ip,
            'user_firewall' => $user_firewall,
            'user_fqdn' => $user_fqdn,
            'user_id' => $user_id,
            'username' => $username,
        ];
    }

    /**
     * Returns JSON-encoded extra data or null if no extra_data provider configured.
     */
    private function extraData(): ?string
    {
        $extraDataProvider = $this->provider->getAuditor()->getConfiguration()->getExtraDataProvider();
        if (null === $extraDataProvider) {
            return null;
        }

        $data = $extraDataProvider();

        return null === $data ? null : json_encode($data, JSON_THROW_ON_ERROR);
    }
}
