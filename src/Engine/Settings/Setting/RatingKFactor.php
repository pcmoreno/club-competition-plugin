<?php

declare(strict_types=1);

namespace SCS\Engine\Settings\Setting;

use SCS\Entity\Enum\AssignValuesOn;
use SCS\Entity\Enum\FieldType;

// How fast the current rating that prices players moves with their results.
final class RatingKFactor implements SettingInterface
{
    public const KEY = 'ratingKFactor';

    // Reproduces the ratings the club's Sevilla published in 2026-27.
    public const DEFAULT = 17;

    public const MAX = 100;

    public function key(): string
    {
        return self::KEY;
    }

    /** @return array<string,mixed> */
    public function field(): array
    {
        return [
            'key'       => self::KEY,
            'label'     => 'Rating K-factor',
            'type'      => FieldType::Number->value,
            'hint'      => 'How strongly results move the current rating. Higher moves it faster; 0 keeps everyone at their enrolment rating.',
            'default'   => self::DEFAULT,
            'min'       => 0,
            'max'       => self::MAX,
            'step'      => 1,
            'enabledBy' => ['key' => AssignValues::KEY, 'value' => AssignValuesOn::Rating->value],
        ];
    }

    public function normalise(mixed $raw): int
    {
        if (!is_numeric($raw)) {
            return self::DEFAULT;
        }

        return max(0, min((int)$raw, self::MAX));
    }
}
