<?php

declare(strict_types=1);

namespace SCS\Engine\Settings\Setting;

use SCS\Entity\Enum\FieldType;

// Sevilla's "Avoid pairing allocated bye for top": how many players at the top of the ranking a random bye skips.
final class ByeProtectedTop implements SettingInterface
{
    public const KEY = 'byeProtectedTop';

    public const DEFAULT = 0;

    public const MAX = 100;

    public function key(): string
    {
        return self::KEY;
    }

    /** @return array<string,mixed> */
    public function field(): array
    {
        return [
            'key'     => self::KEY,
            'label'   => 'Avoid the pairing bye for the top',
            'type'    => FieldType::Number->value,
            'hint'    => 'How many players at the top of the ranking never draw the pairing bye. Zero leaves everyone at risk. Applies only when the bye is drawn at random; one of them still takes it if nobody else can.',
            'default' => self::DEFAULT,
            'min'     => 0,
            'max'     => self::MAX,
            'step'    => 1,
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
