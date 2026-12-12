<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Docs;

use DH\Auditor\Provider\Eloquent\Configuration;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * The generated blocks of the documentation of this package.
 */
final class Reference
{
    public static function create(): MarkdownReference
    {
        return new MarkdownReference(static fn (string $kind, string $argument): string => match ($kind) {
            'options' => OptionsReference::render(self::configurationResolver()),
            default => throw new \InvalidArgumentException(\sprintf('Unknown reference block "%s".', $kind)),
        });
    }

    private static function configurationResolver(): OptionsResolver
    {
        $resolver = new OptionsResolver();
        $configuration = new \ReflectionClass(Configuration::class)->newInstanceWithoutConstructor();
        new \ReflectionMethod(Configuration::class, 'configureOptions')->invoke($configuration, $resolver);

        return $resolver;
    }
}
