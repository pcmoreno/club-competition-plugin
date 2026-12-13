<?php

declare(strict_types=1);

namespace SCS\Engine\Settings;

use SCS\Entity\Enum\FieldType;
use SCS\Entity\Enum\ScoringSystem;
use SCS\Entity\Enum\StandingsColumn;

// Which standings columns show, and in what order — universal, not system-specific.
final class StandingsDisplaySettings implements TournamentStandingsDisplaySettings
{
    public const STANDARD_COLUMNS = [
        'position', 'name', 'category', 'games', 'points', 'wins', 'draws', 'losses', 'byes', 'color_balance', 'performance_rating',
    ];

    public const KEIZER_COLUMNS = [
        'position', 'name', 'category', 'games', 'keizer_score', 'points', 'wins', 'draws', 'losses', 'byes', 'color_balance', 'performance_rating',
    ];

    /**
     * @param list<string> $columns  ordered StandingsColumn values
     * @param list<string> $defaults what a tournament that never chose shows
     */
    public function __construct(
        public readonly array $columns = self::STANDARD_COLUMNS,
        private readonly array $defaults = self::STANDARD_COLUMNS,
    ) {
    }

    /** @return list<string> */
    public static function defaultsFor(ScoringSystem $system): array
    {
        return $system === ScoringSystem::Keizer ? self::KEIZER_COLUMNS : self::STANDARD_COLUMNS;
    }

    /** @return array<string,mixed> */
    public function getSettings(): array
    {
        return ['columns' => $this->columns];
    }

    /** @return list<array<string,mixed>> */
    public function getSettingsFields(): array
    {
        return [
            [
                'group'   => 'columns',
                'type'    => FieldType::OrderedMultiSelect->value,
                'options' => array_map(
                    static fn (StandingsColumn $c) => ['value' => $c->value, 'label' => $c->label()],
                    StandingsColumn::cases()
                ),
                'default' => $this->defaults,
            ],
        ];
    }

    /** @param array<string,mixed> $values */
    public static function fromArray(array $values): static
    {
        return self::forSystem($values, ScoringSystem::Standard);
    }

    /** @param array<string,mixed> $values */
    public static function forSystem(array $values, ScoringSystem $system): self
    {
        $defaults = self::defaultsFor($system);
        $columns  = isset($values['columns']) && is_array($values['columns'])
            ? array_values(array_filter(array_map(
                static fn ($v) => StandingsColumn::tryFrom((string)$v)?->value,
                $values['columns']
            )))
            : [];

        return new self($columns ?: $defaults, $defaults);
    }
}
