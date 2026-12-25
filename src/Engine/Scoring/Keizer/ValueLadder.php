<?php

declare(strict_types=1);

namespace SCS\Engine\Scoring\Keizer;

use SCS\Engine\Settings\KeizerScoringSettings;
use SCS\Entity\Enum\ValuationMethod;

/**
 * Turns a ranking into the values its players are worth.
 *
 * Position range: the top of the ranking takes the top value, the bottom takes
 * the bottom value, and everyone else is spread evenly between them. The step
 * is therefore a fraction — 200 down to 100 across fifty players moves about
 * two points a rung — and rounding is what lands it on whole numbers.
 *
 * The ladder is built over the whole enrolled roster, not just the players who
 * have appeared. That is what the club's own history computes back to, and it
 * matters: values depend on how many rungs there are, so counting only the
 * players who have turned up would move everyone's value every time a new
 * member played their first game.
 */
final class ValueLadder
{
    /**
     * @param  list<int>            $rankedSeasonPlayerIds best first
     * @param  array<int,float>|null $strengths            what the ranking was made on, or null before round 1
     * @return array<int,float>  season_player_id => value
     */
    public function build(array $rankedSeasonPlayerIds, KeizerScoringSettings $settings, ?array $strengths = null): array
    {
        $count = count($rankedSeasonPlayerIds);
        if ($count === 0) {
            return [];
        }

        $decimals   = $settings->valueDecimals();
        $multiplier = (float)$settings->valueMultiplier();

        // Relative strength has nothing to measure before round 1, so it opens
        // on the position ladder, as Sevilla does.
        $byStrength = $settings->valuation() === ValuationMethod::Strength && ($strengths ?? []) !== [];

        $values = [];
        foreach ($rankedSeasonPlayerIds as $position => $seasonPlayerId) {
            $value = $multiplier * ($byStrength
                ? $this->strengthValue($strengths[$seasonPlayerId] ?? 0.0, $strengths, $settings)
                : $this->rungValue($position, $count, $settings));

            $values[$seasonPlayerId] = $decimals === null ? $value : round($value, $decimals);
        }

        return $values;
    }

    /**
     * The strongest player is worth the top value, the weakest the bottom value,
     * and everyone else falls between them in proportion to their strength.
     *
     * @param non-empty-array<int,float> $strengths
     */
    private function strengthValue(float $strength, array $strengths, KeizerScoringSettings $settings): float
    {
        $strongest = max($strengths);
        $weakest   = min($strengths);
        $top       = (float)$settings->topValue();
        if ($strongest === $weakest) {
            return $top;
        }

        return $top - ($top - $settings->bottomValue()) * ($strongest - $strength) / ($strongest - $weakest);
    }

    /**
     * What the rung at this position is worth, before the multiplier.
     *
     * Position range spreads the whole field between the two configured values,
     * so its step depends on how many players there are — add a member and
     * everyone's value shifts slightly. The stepped methods instead walk a fixed
     * amount per group of rungs, which keeps a player's value stable as the
     * field grows but lets the bottom of a large field fall a long way, or
     * below zero.
     */
    private function rungValue(int $position, int $count, KeizerScoringSettings $settings): float
    {
        $top    = (float)$settings->topValue();
        $bottom = (float)$settings->bottomValue();
        $method = $settings->valuation();

        if (!$method->usesStep()) {
            // A one-player ladder has no spread to divide, and its single rung
            // is the top one.
            $step = $count > 1 ? ($top - $bottom) / ($count - 1) : 0.0;

            return $top - $step * $position;
        }

        $rung = intdiv($position, max(1, $settings->valueStepEvery()));
        $step = (float)$settings->valueStep();

        if ($method === ValuationMethod::PositionFromBottom) {
            $fromBottom = intdiv($count - 1 - $position, max(1, $settings->valueStepEvery()));

            return $bottom + $step * $fromBottom;
        }

        // Floored, because from the top a large enough step walks past zero —
        // with the default 200, any step over 200/(N-1) does it, which is 5 on a
        // forty-player field. Snapshots store the score unsigned, so a negative
        // aborts the round-completion transaction under strict mode and is
        // silently clamped without it.
        return max(0.0, $top - $step * $rung);
    }
}
