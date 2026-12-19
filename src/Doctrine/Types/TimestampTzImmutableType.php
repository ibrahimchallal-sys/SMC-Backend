<?php

namespace App\Doctrine\Types;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\DateTimeTzImmutableType;
use Doctrine\DBAL\Types\Exception\InvalidFormat;
use Doctrine\DBAL\Types\Exception\InvalidType;

/**
 * PostgreSQL TIMESTAMPTZ -> \DateTimeImmutable.
 *
 * The built-in DBAL type does not accept the fractional seconds returned by
 * PostgreSQL (e.g. "2026-12-14 17:06:56.003703+00"), which Supabase columns use.
 */
class TimestampTzImmutableType extends DateTimeTzImmutableType
{
    public const NAME = 'timestamptz_immutable';

    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?\DateTimeImmutable
    {
        if ($value === null || $value instanceof \DateTimeImmutable) {
            return $value;
        }

        try {
            return new \DateTimeImmutable((string) $value);
        } catch (\Exception $e) {
            throw InvalidFormat::new(
                (string) $value,
                static::class,
                $platform->getDateTimeTzFormatString(),
                $e,
            );
        }
    }

    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        if ($value === null) {
            return null;
        }

        if ($value instanceof \DateTimeImmutable) {
            return $value->format('Y-m-d H:i:s.uP');
        }

        throw InvalidType::new(
            $value,
            static::class,
            ['null', \DateTimeImmutable::class],
        );
    }
}
