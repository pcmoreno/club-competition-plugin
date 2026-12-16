<?php

declare(strict_types=1);

namespace SCS\Engine\Scoring\Keizer;

use SCS\Entity\Enum\GameResult;
use SCS\Entity\Game;
use SCS\Entity\SeasonPlayer;

/**
 * Each player's rating now: their enrolment rating plus K times how far their
 * results differ from the Elo expectation.
 *
 * Sevilla's "Full" rating iteration: expectations use both players' new
 * ratings, not the ones they started with, so all ratings are solved together.
 */
final class CurrentRatings
{
    private const TOLERANCE = 0.01;

    private const MAX_PASSES = 100;

    /**
     * @param  list<SeasonPlayer> $roster
     * @param  list<Game>         $games
     * @return array<int,float>   season_player_id => rating
     */
    public static function compute(array $roster, array $games, int $kFactor): array
    {
        $start = [];
        foreach ($roster as $player) {
            $start[$player->id] = (float)$player->elo_rating;
        }

        $opponents = [];
        $points    = [];
        foreach ($games as $game) {
            $white = $game->white_season_player_id;
            $black = $game->black_season_player_id;
            if ($game->result === null || !isset($start[$white], $start[$black])) {
                continue;
            }

            $whitePoints = match ($game->result) {
                GameResult::White => 1.0,
                GameResult::Draw  => 0.5,
                GameResult::Black => 0.0,
            };

            $opponents[$white][] = $black;
            $opponents[$black][] = $white;
            $points[$white]      = ($points[$white] ?? 0.0) + $whitePoints;
            $points[$black]      = ($points[$black] ?? 0.0) + 1 - $whitePoints;
        }

        // One Newton step per player per pass: plain re-substitution overshoots
        // once players have enough games.
        $ratings = $start;
        $slope   = log(10) / 400;
        for ($pass = 0; $pass < self::MAX_PASSES; $pass++) {
            $largest = 0.0;
            foreach ($opponents as $id => $faced) {
                $expected  = 0.0;
                $steepness = 0.0;
                foreach ($faced as $opponent) {
                    $chance     = 1 / (1 + 10 ** (($ratings[$opponent] - $ratings[$id]) / 400));
                    $expected  += $chance;
                    $steepness += $chance * (1 - $chance) * $slope;
                }

                $change = ($start[$id] + $kFactor * ($points[$id] - $expected) - $ratings[$id]) / (1 + $kFactor * $steepness);
                $ratings[$id] += $change;
                $largest       = max($largest, abs($change));
            }

            if ($largest < self::TOLERANCE) {
                break;
            }
        }

        return $ratings;
    }
}
