<?php

declare(strict_types=1);

namespace SCS\Engine\Settings\Setting;

use SCS\Entity\Enum\FieldType;

/**
 * How many personal absences still score, or null for all of them.
 *
 * Sevilla's "Maximum abs with msg allowed". Only the personal type counts
 * towards it: club duty and the pairing bye always score.
 */
final class MaxScoredAbsences implements SettingInterface
{
    public const KEY = 'maxScoredAbsences';

    public const MAX = 255;

    public function key(): string
    {
        return self::KEY;
    }

    /** @return array<string,mixed> */
    public function field(): array
    {
        return [
            'key'       => self::KEY,
            'label'     => 'Personal absences that score',
            'type'      => FieldType::Number->value,
            'nullable'  => true,
            'nullLabel' => 'All of them',
            'hint'      => 'A player’s personal absences past this number score nothing. Other bye types always score.',
            'default'   => null,
            'min'       => 0,
            'max'       => self::MAX,
            'step'      => 1,
        ];
    }

    public function normalise(mixed $raw): ?int
    {
        return is_numeric($raw) ? max(0, min((int)$raw, self::MAX)) : null;
    }
}
