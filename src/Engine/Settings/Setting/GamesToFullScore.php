<?php

declare(strict_types=1);

namespace SCS\Engine\Settings\Setting;

use SCS\Entity\Enum\FieldType;
use SCS\Entity\Enum\KeizerPairingVariant;

// Games after which "rating towards score" pairs a player on score alone.
final class GamesToFullScore implements SettingInterface
{
    public const KEY = 'gamesToFullScore';

    public const DEFAULT = 5;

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
            'label'     => 'Games until score counts fully',
            'type'      => FieldType::Number->value,
            'hint'      => 'A player with no games is placed by rating, and each game played shifts the weight towards their score. From this many games on, only the score counts.',
            'default'   => self::DEFAULT,
            'min'       => 1,
            'max'       => self::MAX,
            'step'      => 1,
            'enabledBy' => ['key' => PairingVariant::KEY, 'value' => KeizerPairingVariant::RatingTowardsScore->value],
        ];
    }

    public function normalise(mixed $raw): int
    {
        if (!is_numeric($raw)) {
            return self::DEFAULT;
        }

        return max(1, min((int)$raw, self::MAX));
    }
}
