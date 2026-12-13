<?php

declare(strict_types=1);

namespace SCS\Services;

use SCS\Engine\Settings\StandingsDisplaySettings;
use SCS\Engine\SettingsResolver;
use SCS\Entity\Enum\StandingsColumn;
use SCS\Entity\Enum\StandingsMetric;
use SCS\Entity\Season;
use SCS\Entity\StandingsSnapshot;
use SCS\Repository\GameRepository;
use SCS\Repository\PlayerRepository;
use SCS\Repository\RoundRepository;
use SCS\Repository\StandingsSnapshotRepository;

// A standings snapshot as the table shows it: one row per player carrying every column the display settings can pick.
final class StandingsViewService
{
    public function __construct(
        private readonly StandingsSnapshotRepository $snapshots,
        private readonly RoundRepository $rounds,
        private readonly GameRepository $games,
        private readonly PlayerRepository $players,
        private readonly PlayerDisplayService $playerDisplay,
        private readonly SettingsResolver $settings,
    ) {
    }

    /** @return array<string,mixed> */
    public function forSeason(Season $season, ?int $roundId): array
    {
        $snapshots = $roundId !== null
            ? $this->snapshots->findByRoundForSeason($roundId, $season->id)
            : $this->snapshots->findLatestForSeason($season->id);
        $display = $this->playerDisplay->mapForSeason($season->id);

        $ratings = [];
        foreach ($this->players->findAll() as $player) {
            $ratings[$player->id] = $player->knsb_elo;
        }

        // The previous snapshot-bearing round: rank movement and the previous Keizer score.
        $previous = [];
        if ($snapshots !== []) {
            $previousRoundId = $this->snapshots->findPreviousRoundId($season->id, $snapshots[0]->round_id);
            foreach ($previousRoundId !== null ? $this->snapshots->findByRound($previousRoundId) : [] as $p) {
                $previous[$p->season_player_id] = $p;
            }
        }

        $streaks   = $snapshots !== [] ? $this->colourStreaks($season->id, $snapshots[0]->round_id) : [];
        $rankByKey = $this->settings->scoring($season)->getSettings()['rankBy'] ?? null;

        $rows = array_map(function (StandingsSnapshot $s) use ($display, $ratings, $previous, $streaks, $rankByKey) {
            $d    = $display[$s->season_player_id] ?? null;
            $prev = $previous[$s->season_player_id] ?? null;

            $rankScore = $s->keizer_score !== null
                ? (float)$s->keizer_score
                : ($rankByKey !== null && isset($s->scores[$rankByKey])
                    ? (float)$s->scores[$rankByKey]
                    : $s->classical_points);

            // Every column the display settings can pick is keyed by its StandingsColumn value.
            return [
                'season_player_id'                          => $s->season_player_id,
                'player_id'                                 => $d['player_id'] ?? null,
                'rank_score'                                => $rankScore,
                StandingsColumn::Position->value            => $s->rank,
                StandingsColumn::Name->value                => $d['name'] ?? null,
                StandingsColumn::Category->value            => $d['category'] ?? null,
                StandingsColumn::Rating->value              => isset($d['player_id']) ? ($ratings[$d['player_id']] ?? null) : null,
                StandingsColumn::StartRating->value         => $d['elo'] ?? null,
                StandingsColumn::Games->value               => $s->games,
                StandingsColumn::Wins->value                => $s->wins,
                StandingsColumn::Draws->value               => $s->draws,
                StandingsColumn::Losses->value              => $s->losses,
                StandingsColumn::Byes->value                => $s->byes,
                StandingsColumn::Points->value              => $s->classical_points,
                StandingsColumn::SonnebornBerger->value     => $s->scores[StandingsMetric::SonnebornBerger->value] ?? null,
                StandingsColumn::Buchholz->value            => $s->scores[StandingsMetric::Buchholz->value] ?? null,
                StandingsColumn::PerformanceRating->value   => $s->tpr,
                StandingsColumn::ColorBalance->value        => $s->color_balance,
                StandingsColumn::ColorStreak->value         => $streaks[$s->season_player_id] ?? 0,
                StandingsColumn::KeizerScore->value         => $s->keizer_score,
                StandingsColumn::KeizerScorePrevious->value => $prev?->keizer_score,
                StandingsColumn::RankDelta->value           => $prev !== null ? $prev->rank - $s->rank : null,
            ];
        }, $snapshots);

        $display = $this->settings->display($season);

        return [
            'completed_rounds' => $this->rounds->countCompletedBySeason($season->id),
            'rank_by'          => $rankByKey,
            'columns'          => $display->getSettings()['columns'],
            'default_columns'  => StandingsDisplaySettings::defaultsFor($season->pairing_system->scoringSystem()),
            'standings'        => $rows,
        ];
    }

    /**
     * Each player's current run of one colour after the given round: positive for whites, negative for blacks.
     *
     * @return array<int,int>
     */
    private function colourStreaks(int $seasonId, int $uptoRoundId): array
    {
        $rounds = $this->rounds->findBySeason($seasonId);
        $upto   = null;
        foreach ($rounds as $round) {
            if ($round->id === $uptoRoundId) {
                $upto = $round->round_number;
            }
        }
        usort($rounds, static fn ($a, $b) => $a->round_number <=> $b->round_number);

        $streaks = [];
        foreach ($rounds as $round) {
            if ($upto === null || $round->round_number > $upto) {
                continue;
            }
            foreach ($this->games->findByRound($round->id) as $game) {
                if ($game->result === null) {
                    continue;
                }
                foreach ([[$game->white_season_player_id, 1], [$game->black_season_player_id, -1]] as [$id, $sign]) {
                    $run          = $streaks[$id] ?? 0;
                    $streaks[$id] = ($run * $sign) > 0 ? $run + $sign : $sign;
                }
            }
        }

        return $streaks;
    }
}
