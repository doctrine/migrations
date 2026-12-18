<?php

declare(strict_types=1);

namespace Doctrine\Migrations;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Type;

use function array_map;
use function implode;
use function is_array;
use function is_bool;
use function is_float;
use function is_int;
use function is_string;
use function method_exists;
use function sprintf;

/**
 * The InlineParameterFormatter class is responsible for formatting SQL query parameters to a string
 * for display output.
 *
 * @internal
 */
final class InlineParameterFormatter implements ParameterFormatter
{
    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * @param mixed[] $params
     * @param mixed[] $types
     */
    public function formatParameters(array $params, array $types): string
    {
        if ($params === []) {
            return '';
        }

        $formattedParameters = [];

        foreach ($params as $key => $value) {
            $type = $types[$key] ?? 'string';

            $formattedParameter = '[' . $this->formatParameter($value, $type) . ']';

            $formattedParameters[] = is_string($key)
                ? sprintf(':%s => %s', $key, $formattedParameter)
                : $formattedParameter;
        }

        return sprintf('with parameters (%s)', implode(', ', $formattedParameters));
    }

    private function formatParameter(mixed $value, mixed $type): string|int|bool|float|null
    {
        if (! is_string($type)) {
            return $this->parameterToString($value);
        }

        $configuration = $this->connection->getConfiguration();

        /** @phpstan-ignore function.alreadyNarrowedType (DBAL < 4.6 has no type provider) */
        if (! method_exists($configuration, 'getTypeProvider')) {
            /** @phpstan-ignore staticMethod.deprecated (DBAL < 4.6) */
            if (! Type::hasType($type)) {
                return $this->parameterToString($value);
            }

            /** @phpstan-ignore staticMethod.deprecated (DBAL < 4.6) */
            return Type::getType($type)->convertToDatabaseValue(
                $value,
                $this->connection->getDatabasePlatform(),
            );
        }

        $typeProvider = $configuration->getTypeProvider();

        if (! $typeProvider->has($type)) {
            return $this->parameterToString($value);
        }

        return $typeProvider->get($type)->convertToDatabaseValue(
            $value,
            $this->connection->getDatabasePlatform(),
        );
    }

    /** @param int[]|bool[]|string[]|float[]|array|int|string|float|bool|null $value */
    private function parameterToString(array|int|string|float|bool|null $value): string
    {
        if (is_array($value)) {
            return implode(', ', array_map($this->parameterToString(...), $value));
        }

        if ($value === null || is_int($value) || is_string($value) || is_float($value)) {
            return (string) $value;
        }

        if (is_bool($value)) {
            return $value === true ? 'true' : 'false';
        }
    }
}
