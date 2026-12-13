<?php

declare(strict_types=1);

namespace SCS\Engine\Settings\Setting;

use SCS\Entity\Enum\FieldType;

// What a pairing bye adds to the points column under Keizer; the Keizer score prices it through the bye types instead.
final class PairingByePoints implements SettingInterface
{
    public const KEY = 'pairingByePoints';

    public const DEFAULT = 1.0;

    public const CHOICES = [0.0, 0.5, 1.0];

    public function key(): string
    {
        return self::KEY;
    }

    /** @return array<string,mixed> */
    public function field(): array
    {
        return [
            'key'     => self::KEY,
            'label'   => 'Points for a pairing bye',
            'type'    => FieldType::Select->value,
            'hint'    => 'What a pairing bye adds to the points column. It doesn’t change the Keizer score, which prices the bye through the bye types. Other byes add no points.',
            'default' => self::DEFAULT,
            'options' => [
                ['value' => '0', 'label' => 'None'],
                ['value' => '0.5', 'label' => 'Half a point'],
                ['value' => '1', 'label' => 'A full point'],
            ],
        ];
    }

    public function normalise(mixed $raw): float
    {
        if (!is_numeric($raw)) {
            return self::DEFAULT;
        }

        return ByeTypes::nearest((float)$raw, self::CHOICES);
    }
}
