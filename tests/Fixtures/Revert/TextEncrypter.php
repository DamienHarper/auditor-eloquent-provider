<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Fixtures\Revert;

use Illuminate\Contracts\Encryption\Encrypter;

/**
 * Gives another text each time, as an encrypter does.
 */
final class TextEncrypter implements Encrypter
{
    public function encrypt($value, $serialize = true): string
    {
        return bin2hex(random_bytes(4)).base64_encode($serialize ? serialize($value) : $value);
    }

    public function decrypt($payload, $unserialize = true): mixed
    {
        $value = base64_decode(mb_substr($payload, 8), true);

        return $unserialize ? unserialize($value) : $value;
    }

    public function getKey(): string
    {
        return '';
    }

    public function getAllKeys(): array
    {
        return [];
    }

    public function getPreviousKeys(): array
    {
        return [];
    }
}
