<?php

declare(strict_types=1);

namespace SCS\Services;

use SCS\Engine\Pairing\FullSchedulePairing;
use SCS\Engine\Pairing\PairingResult;
use SCS\Engine\Pairing\PerRoundPairing;
use SCS\Engine\PairingEngineResolver;
use SCS\Engine\ScoringStrategyResolver;
use SCS\Engine\Settings\KeizerPairingSettings;
use SCS\Engine\SettingsResolver;
use SCS\Entity\Enum\AttendanceStatus;
use SCS\Entity\Enum\ByeType;
use SCS\Entity\Enum\GameResult;
use SCS\Entity\Enum\PairingByeChoice;
use SCS\Entity\Enum\RoundStatus;
use SCS\Entity\Game;
use SCS\Entity\Round;
use SCS\Entity\Season;
use SCS\Entity\SeasonPlayer;
use SCS\Entity\StandingsSnapshot;
use SCS\Exception\ByeRequiredException;
use SCS\Exception\ConflictException;
use SCS\Exception\NotFoundException;
use SCS\Exception\UnpairablePlayersException;
use SCS\Exception\ValidationException;
use SCS\Repository\AttendanceRepository;
use SCS\Repository\GameRepository;
use SCS\Repository\PlayerRepository;
use SCS\Repository\RoundRepository;
use SCS\Repository\SeasonPlayerRepository;
use SCS\Repository\SeasonRepository;
use SCS\Repository\StandingsSnapshotRepository;

// Orchestrates rounds: manual pairing changes, and round completion (scoring strategy + standings snapshot).
final class RoundService
{
    public function __construct(
        private readonly ScoringStrategyResolver $scoringResolver,
        private readonly TransactionManager $transactions,
        private readonly SeasonRepository $seasons,
        private readonly SeasonPlayerRepository $seasonPlayers,
        private readonly RoundRepository $rounds,
        private readonly GameRepository $games,
        private readonly AttendanceRepository $attendance,
        private readonly StandingsSnapshotRepository $snapshots,
        private readonly PairingEngineResolver $pairingEngines,
        private readonly SettingsResolver $settings,
        private readonly SeasonLifecycleService $lifecycle,
        private readonly PlayerRepository $players,
    ) {
    }

    // Append a round to a season that pairs one at a time.
    public function createRound(Season $season, ?string $date): Round
    {
        $this->lifecycle->assertNotCompleted($season);

        // A full schedule is the round set: every round comes from the fixture,
        // so there is no such thing as one made by hand.
        if ($season->pairing_system->cadence() === 'full') {
            throw new ConflictException('This tournament’s rounds come from its generated schedule.');
        }

        return $this->transactions->transactional(function () use ($season, $date): Round {
            $this->lifecycle->lock($season->id);

            $round = $this->rounds->createNextForSeason(
                season_id: $season->id,
                date:      $date,
                maxRounds: $this->settings->roundLimit($season),
            );

            // The only trigger: flagging an enrolment later doesn't backfill rounds that already exist.
            foreach ($this->seasonPlayers->findBySeason($season->id) as $enrolment) {
                if ($enrolment->default_absent) {
                    $this->attendance->save($round->id, $enrolment->id, AttendanceStatus::Absent, ByeType::Personal->value);
                }
            }

            return $round;
        });
    }

    /**
     * Build a full-schedule tournament's entire fixture in one go, as a run of
     * draft rounds.
     *
     * Regenerating is only allowed while every round is still draft. The whole
     * schedule is derived from pairing numbers, so rebuilding it rewrites boards
     * from round 1 — harmless before anyone has seen them, and unacceptable once
     * a round is published. The roster is effectively locked from here on for the
     * same reason: a late enrolment shifts every number after it.
     *
     * @return list<Round>
     */
    public function generateSchedule(Season $season): array
    {
        $this->lifecycle->assertNotCompleted($season);

        $engine = $this->pairingEngines->resolve($season);
        if (!$engine instanceof FullSchedulePairing) {
            throw new ConflictException('This tournament pairs one round at a time, not as a whole schedule.');
        }

        /** @var list<\SCS\Entity\SeasonPlayer> $roster */
        $roster = $this->seasonPlayers->findBySeason($season->id);

        // Outside the transaction: the engine is pure, and its guards (too few
        // players, too many rounds) should fail before anything is deleted.
        $schedule = $engine->pairSchedule($season, $roster);

        return $this->transactions->transactional(function () use ($season, $schedule): array {
            $this->lifecycle->lock($season->id);

            // Read under the lock, and delete exactly what was read. Deciding
            // from an earlier read would destroy rounds it never examined —
            // one published in between takes its games and snapshots with it.
            $existing = $this->rounds->findBySeason($season->id);
            foreach ($existing as $round) {
                if ($round->status !== RoundStatus::Draft) {
                    throw new ConflictException(sprintf(
                        'Round %d is already %s, so the schedule can no longer be generated.',
                        $round->round_number,
                        $round->status->value
                    ));
                }
            }

            if ($existing !== []) {
                $roundIds = array_values(array_map(static fn (Round $r): int => $r->id, $existing));

                // No FK cascade, so clear the child rows first — snapshots
                // included, or they outlive the round ids they point at and the
                // read paths' inner join hides them.
                $this->snapshots->deleteByRounds($roundIds);
                $this->games->deleteByRounds($roundIds);
                $this->attendance->deleteByRounds($roundIds);
                $this->rounds->deleteByIds($roundIds);
            }

            $created = [];
            foreach ($schedule as $index => $result) {
                $round = $this->rounds->create($season->id, $index + 1, null, RoundStatus::Draft);

                foreach ($result->pairings as $pairing) {
                    $this->games->create(
                        $round->id,
                        $pairing['white'],
                        $pairing['black'],
                        $pairing['board'],
                        null,
                        $season->time_control,
                    );
                }

                // The odd player out is present, not absent — a pairing bye is
                // "here, but nobody to play", which is what scoring prices.
                // Saved one at a time rather than through saveMany, which opens
                // a transaction of its own and would nest inside this one.
                foreach ($result->byes as $bye) {
                    $this->attendance->save(
                        $round->id,
                        $bye['season_player_id'],
                        AttendanceStatus::Present,
                        (string)$bye['bye_type'],
                    );
                }

                $created[] = $round;
            }

            return $created;
        });
    }

    /**
     * Build one round's boards from the standings.
     *
     * The counterpart to generateSchedule for systems that pair a round at a
     * time. Only players who are actually present are paired: an absence
     * recorded before the board is built takes that player out of it, which is
     * the whole reason the attendance window comes first.
     *
     * Boards already on the round are kept as fixed games: only the players
     * left off them are paired, and the whole sheet is renumbered by ranking.
     * Starting over means removing the boards first.
     *
     * Also refused unless every earlier round is complete — see
     * requireStandingsAreCurrent.
     *
     * Under a manual bye an odd field needs `$byePlayerId`; without it nothing
     * is paired and ByeRequiredException lists who could take it.
     *
     * @return list<Game>
     */
    public function pairRound(Round $round, ?int $byePlayerId = null): array
    {
        $this->requireEditableRound($round);

        $season = $this->seasons->findById($round->season_id);
        if ($season === null) {
            throw new NotFoundException('Season not found for round.');
        }

        $engine = $this->pairingEngines->resolve($season);
        if (!$engine instanceof PerRoundPairing) {
            throw new ConflictException('This tournament lays out its whole schedule at once, not a round at a time.');
        }

        $this->requireStandingsAreCurrent($round);

        $fixed    = $this->games->findByRound($round->id);
        $onBoards = [];
        foreach ($fixed as $game) {
            $onBoards[$game->white_season_player_id] = true;
            $onBoards[$game->black_season_player_id] = true;
        }

        $present  = $this->presentPlayers($round);
        $unpaired = array_values(array_filter($present, static fn ($p) => !isset($onBoards[$p->id])));
        if (count($unpaired) < 2) {
            throw new ConflictException('Fewer than two present players are left off the boards, so there is nothing to generate.');
        }

        $standings = array_values($this->snapshots->findLatestForSeason($season->id));
        $manualBye = $this->manualBye($season, $unpaired, $standings, $byePlayerId);
        if ($manualBye !== null) {
            $present = array_values(array_filter($present, static fn ($p) => $p->id !== $manualBye));
        }

        try {
            $result = $engine->pairNextRound(
                $season,
                $present,
                $this->gamesBefore($season->id, $round),
                $standings,
                $fixed,
            );
        } catch (UnpairablePlayersException $e) {
            throw new ConflictException($this->nameTheUnpairable($e, $season->id));
        }

        if ($manualBye !== null) {
            $result = new PairingResult(
                $result->pairings,
                [...$result->byes, ['season_player_id' => $manualBye, 'bye_type' => ByeType::PairingBye->value]],
                $result->fixedBoards,
            );
        }

        return $this->transactions->transactional(function () use ($round, $season, $result): array {
            // The bye is an attendance row, not a board, so deleting the
            // pairings to regenerate leaves it behind, and save() upserts one
            // player rather than replacing the round's set. Scoring reads games
            // and byes from separate tables, so a holder who ends up on a board
            // this time is priced for both.
            $this->attendance->deleteByRoundAndByeType($round->id, ByeType::PairingBye);

            foreach ($result->fixedBoards as $renumber) {
                $this->games->update($renumber['game_id'], ['board' => $renumber['board']]);
            }

            $games = [];
            foreach ($result->pairings as $pairing) {
                $games[] = $this->games->create(
                    $round->id,
                    $pairing['white'],
                    $pairing['black'],
                    $pairing['board'],
                    null,
                    $season->time_control,
                );
            }

            // Saved one at a time rather than through saveMany, which opens a
            // transaction of its own and would nest inside this one.
            foreach ($result->byes as $bye) {
                $this->attendance->save(
                    $round->id,
                    $bye['season_player_id'],
                    AttendanceStatus::Present,
                    (string)$bye['bye_type'],
                );
            }

            return $games;
        });
    }

    /**
     * The organiser's pick for the pairing bye, or null when the engine chooses.
     *
     * @param  list<SeasonPlayer>       $present   the players still to be paired
     * @param  list<StandingsSnapshot>  $standings
     */
    private function manualBye(Season $season, array $present, array $standings, ?int $byePlayerId): ?int
    {
        $settings = $this->settings->pairing($season);
        $manual   = $settings instanceof KeizerPairingSettings
            && $settings->byeChoice() === PairingByeChoice::Manual
            && count($present) % 2 === 1;

        if (!$manual) {
            if ($byePlayerId !== null) {
                throw new ConflictException('This round takes no hand-picked bye: the field is even or the bye is chosen automatically.');
            }

            return null;
        }

        foreach ($present as $player) {
            if ($player->id === $byePlayerId) {
                return $byePlayerId;
            }
        }

        if ($byePlayerId !== null) {
            throw new ConflictException(sprintf('Player %d is not present in this round.', $byePlayerId));
        }

        throw new ByeRequiredException($this->byeCandidates($present, $standings));
    }

    /**
     * Everyone present, fewest pairing byes first, then lowest enrolment rating.
     *
     * @param  list<SeasonPlayer>      $present
     * @param  list<StandingsSnapshot> $standings
     * @return list<array{season_player_id:int,name:string,rating:int,byes:int}>
     */
    private function byeCandidates(array $present, array $standings): array
    {
        $byes = [];
        foreach ($standings as $snapshot) {
            $byes[$snapshot->season_player_id] = $snapshot->byes;
        }

        $candidates = [];
        foreach ($present as $player) {
            $candidates[] = [
                'season_player_id' => $player->id,
                'name'             => $this->players->findById($player->player_id)->name ?? ('#' . $player->id),
                'rating'           => $player->elo_rating,
                'byes'             => $byes[$player->id] ?? 0,
            ];
        }

        usort($candidates, static fn (array $a, array $b) => [$a['byes'], $a['rating'], $a['name']] <=> [$b['byes'], $b['rating'], $b['name']]);

        return $candidates;
    }

    /**
     * A round may only be generated once every round before it is complete.
     *
     * Everything a per-round engine reads is written by completeRound: the
     * standings it pairs from, and the bye counts it rations the pairing bye by.
     * Pair ahead of completion and both are frozen at some earlier round — the
     * ranking is visibly stale, but the bye counts are not, so the same player
     * can sit out twice running while the rule that forbids it reads as
     * satisfied.
     *
     * Only generation is gated. Building a future board by hand stays open,
     * which is the way to lay out a round early, and the way past a round that
     * can't be completed.
     */
    private function requireStandingsAreCurrent(Round $round): void
    {
        $blocking = null;
        foreach ($this->rounds->findBySeason($round->season_id) as $earlier) {
            if ($earlier->round_number >= $round->round_number || $earlier->status === RoundStatus::Complete) {
                continue;
            }
            $blocking = min($blocking ?? PHP_INT_MAX, $earlier->round_number);
        }

        if ($blocking !== null) {
            throw new ConflictException(sprintf(
                'Round %d has to be completed before round %d can be generated — the pairing reads the standings it writes.',
                $blocking,
                $round->round_number
            ));
        }
    }

    /**
     * The roster minus anyone recorded absent for this round.
     *
     * Absence is opt-out: a player with no attendance row at all is assumed to
     * be coming, because the club pairs on the expectation that people turn up
     * and only hears about the ones who can't.
     *
     * @return list<\SCS\Entity\SeasonPlayer>
     */
    private function presentPlayers(Round $round): array
    {
        $absent = [];
        foreach ($this->attendance->findByRound($round->id) as $row) {
            if ($row->status === AttendanceStatus::Absent) {
                $absent[$row->season_player_id] = true;
            }
        }

        $present = [];
        foreach ($this->seasonPlayers->findBySeason($round->season_id) as $player) {
            if (!isset($absent[$player->id])) {
                $present[] = $player;
            }
        }

        return $present;
    }

    /**
     * Every game played in earlier rounds, for colour history and rematches.
     *
     * @return list<Game>
     */
    private function gamesBefore(int $seasonId, Round $round): array
    {
        $games = [];
        foreach ($this->rounds->findBySeason($seasonId) as $earlier) {
            if ($earlier->round_number >= $round->round_number) {
                continue;
            }
            $games = array_merge($games, $this->games->findByRound($earlier->id));
        }

        return $games;
    }

    public function addPairing(int $roundId, int $white, int $black, ?int $board): Game
    {
        $round = $this->requireEditableRound($this->rounds->findById($roundId));
        $this->assertPairingValid($round, $white, $black, null);

        // The game inherits the tournament's tempo, fixed at the moment it is
        // paired: changing the season's time control later must not rewrite the
        // games already played under the old one.
        $season = $this->seasons->findById($round->season_id);
        if ($season === null) {
            throw new NotFoundException('Season not found for round.');
        }

        return $this->transactions->transactional(function () use ($round, $season, $white, $black, $board): Game {
            $this->releaseFromBye($round->id, $white, $black);

            return $this->games->create(
                $round->id,
                $white,
                $black,
                $board ?? $this->nextBoard($round->id),
                null,
                $season->time_control,
            );
        });
    }

    public function updatePairing(int $gameId, ?int $white, ?int $black, ?int $board): Game
    {
        $game  = $this->requireGame($gameId);
        $round = $this->requireEditableRound($this->rounds->findById($game->round_id));

        $white ??= $game->white_season_player_id;
        $black ??= $game->black_season_player_id;
        $this->assertPairingValid($round, $white, $black, $game->id);

        $data = [
            'white_season_player_id' => $white,
            'black_season_player_id' => $black,
        ];
        if ($board !== null) {
            $data['board'] = $board;
        }

        return $this->transactions->transactional(function () use ($game, $round, $data, $white, $black): Game {
            $this->releaseFromBye($round->id, $white, $black);
            $this->games->update($game->id, $data);

            return $this->requireGame($game->id);
        });
    }

    public function removePairing(int $gameId): void
    {
        $game = $this->requireGame($gameId);
        $this->requireEditableRound($this->rounds->findById($game->round_id));

        $this->games->delete($game->id);
    }

    /**
     * Remove every board of a round and its pairing bye; other byes are absences and stay.
     */
    public function clearPairings(Round $round): void
    {
        $this->requireEditableRound($round);

        $season = $this->seasons->findById($round->season_id);
        if ($season !== null && $this->pairingEngines->resolve($season) instanceof FullSchedulePairing) {
            throw new ConflictException('A full schedule is changed by regenerating it, not by clearing a round.');
        }

        $this->transactions->transactional(function () use ($round): void {
            $this->games->deleteByRound($round->id);
            $this->attendance->deleteByRoundAndByeType($round->id, ByeType::PairingBye);
        });
    }

    /**
     * Mark a round complete and freeze its standings, along with every later
     * round already completed.
     *
     * Standings are cumulative, so a correction in round 3 also moves rounds 4
     * and 5. Recomputing only the round being completed is what made a
     * post-completion result edit desync the games from the snapshots
     * permanently.
     */
    public function completeRound(Round $round): void
    {
        $season = $this->seasons->findById($round->season_id);
        if ($season === null) {
            throw new NotFoundException('Season not found for round.');
        }
        $this->lifecycle->assertNotCompleted($season);

        /** @var list<\SCS\Entity\SeasonPlayer> $roster */
        $roster = $this->seasonPlayers->findBySeason($season->id);

        /** @var list<Round> $seasonRounds */
        $seasonRounds = $this->rounds->findBySeason($season->id);

        // This round plus every later completed one, oldest first.
        $targets = array_values(array_filter(
            $seasonRounds,
            static fn (Round $r) => $r->id === $round->id
                || ($r->round_number > $round->round_number && $r->status === RoundStatus::Complete)
        ));
        usort($targets, static fn (Round $a, Round $b) => $a->round_number <=> $b->round_number);

        $strategy = $this->scoringResolver->resolve($season);

        // One transaction over the whole rewrite. Each round's delete and its
        // per-player inserts are a unit — a failure part-way through would
        // leave a partial standings table (some players, ranks with holes), and
        // findLatestForSeason picks the highest round_number with *any*
        // snapshot, so that fragment would become the published standings.
        // Keizer prices every round against the one before it, so the cascade
        // has to hand each target the ranking it steps forward from. Rounds are
        // rewritten oldest first, so a target's predecessor is either one we
        // just computed here or the stored snapshot of a round we aren't
        // touching.
        $computed = [];

        $this->transactions->transactional(function () use ($round, $season, $roster, $seasonRounds, $targets, $strategy, &$computed): void {
            // Completing takes a round out of draft, which is what generating a
            // schedule requires of every round — so the two must not overlap.
            $this->lifecycle->lock($season->id);

            // In the same transaction as the scoring, because scoring can
            // refuse: Keizer prices a round against the one before it and
            // throws when that has no standings. A status committed outside
            // would survive the refusal and leave the round locked and complete
            // with nothing published behind it.
            $this->rounds->updateStatus($round->id, RoundStatus::Complete);

            foreach ($targets as $target) {
                // Standard scoring is cumulative over all games/attendance up to this round.
                /** @var list<\SCS\Entity\Game> $games */
                $games = [];
                /** @var list<\SCS\Entity\Attendance> $attendance */
                $attendance = [];
                foreach ($seasonRounds as $r) {
                    if ($r->round_number > $target->round_number) {
                        continue;
                    }
                    $games      = array_merge($games, $this->games->findByRound($r->id));
                    $attendance = array_merge($attendance, $this->attendance->findByRound($r->id));
                }

                $previousRound = $this->roundBefore($seasonRounds, $target);
                $previous      = $previousRound === null
                    ? []
                    : array_values($computed[$previousRound->id] ?? $this->snapshots->findByRound($previousRound->id));

                $snapshots            = $strategy->computeStandings($season, $target, $roster, $games, $attendance, $previous);
                $computed[$target->id] = $snapshots;

                $this->snapshots->deleteByRound($target->id);
                foreach ($snapshots as $snapshot) {
                    $this->snapshots->create(
                        $snapshot->season_id,
                        $snapshot->round_id,
                        $snapshot->season_player_id,
                        $snapshot->rank,
                        $snapshot->keizer_score,
                        $snapshot->classical_points,
                        $snapshot->wins,
                        $snapshot->draws,
                        $snapshot->losses,
                        $snapshot->games,
                        $snapshot->byes,
                        $snapshot->color_balance,
                        $snapshot->tpr,
                        $snapshot->scores,
                    );
                }
            }
        });
    }

    /**
     * Record a game result. Guarded on the round's status: a completed round's
     * standings are frozen, so editing a result there would leave the games and
     * the snapshot disagreeing with nothing to reconcile them.
     */
    public function updateGameResult(int $gameId, ?GameResult $result): Game
    {
        $game = $this->requireGame($gameId);
        $this->requireScorableRound($this->rounds->findById($game->round_id));

        $this->games->updateResult($game->id, $result);

        return $this->requireGame($game->id);
    }

    /**
     * Save a round's attendance. Same status guard as results, and the same
     * reason: attendance feeds byes, which feed the frozen standings.
     *
     * @param list<array{season_player_id:int,status:AttendanceStatus,bye_type:?string}> $entries
     */
    public function saveAttendance(int $roundId, array $entries): void
    {
        $round = $this->requireScorableRound($this->rounds->findById($roundId));

        // Attendance must belong to this round's season; assertPairingValid
        // makes the same check for pairings.
        $roster = array_column($this->seasonPlayers->findBySeason($round->season_id), 'id');
        foreach ($entries as $entry) {
            if (!in_array($entry['season_player_id'], $roster, true)) {
                throw new ValidationException(['attendance' => 'Every player must be enrolled in this season.']);
            }
        }

        // A bye must be one this tournament defines. The pairing bye is present
        // (unpaired), every other bye an absence, which is what pairing reads.
        $season  = $this->seasons->findById($round->season_id);
        $allowed = $season !== null ? $this->settings->scoring($season)->byeKeys() : [];
        foreach ($entries as $entry) {
            $bye = $entry['bye_type'];
            if ($bye === null) {
                continue;
            }
            if (!in_array($bye, $allowed, true)) {
                throw new ValidationException(['attendance' => sprintf(
                    'Bye type "%s" is not configured for season %d (configured: %s).',
                    $bye,
                    $round->season_id,
                    implode(', ', $allowed)
                )]);
            }
            $expected = $bye === ByeType::PairingBye->value ? AttendanceStatus::Present : AttendanceStatus::Absent;
            if ($entry['status'] !== $expected) {
                throw new ValidationException(['attendance' => sprintf(
                    'Bye type "%s" must be recorded as %s, got %s.',
                    $bye,
                    $expected->value,
                    $entry['status']->value
                )]);
            }
        }

        $this->attendance->saveMany($round->id, $entries);
    }

    /**
     * Reopen a completed round so a wrong result can be corrected.
     *
     * The snapshot is deliberately left in place: it's the last known-good
     * standings, and dropping it would blank the public table for as long as
     * the round stays open. Re-completing overwrites it, along with every later
     * completed round's.
     */
    public function reopenRound(Round $round): void
    {
        $this->lifecycle->assertOpen($round->season_id);

        if ($round->status !== RoundStatus::Complete) {
            throw new ConflictException('Only a completed round can be reopened.');
        }

        // Reopening makes a round incomplete, which is exactly what closing the
        // tournament checks against — so the two must not overlap.
        $this->transactions->transactional(function () use ($round): void {
            $this->lifecycle->lock($round->season_id);

            $this->rounds->updateStatus($round->id, RoundStatus::Finalised);
        });
    }

    /**
     * The round immediately before this one by number, which is not simply the
     * previous array element — a season can have gaps once rounds are deleted.
     *
     * @param list<Round> $rounds
     */
    private function roundBefore(array $rounds, Round $target): ?Round
    {
        $previous = null;
        foreach ($rounds as $round) {
            if ($round->round_number >= $target->round_number) {
                continue;
            }
            if ($previous === null || $round->round_number > $previous->round_number) {
                $previous = $round;
            }
        }

        return $previous;
    }

    // The engine knows enrolment ids and nothing else, so it says "#14"; here
    // the roster is in reach and the admin gets the name they recognise.
    private function nameTheUnpairable(UnpairablePlayersException $e, int $seasonId): string
    {
        $enrolments = [];
        foreach ($this->seasonPlayers->findBySeason($seasonId) as $sp) {
            $enrolments[$sp->id] = $sp->player_id;
        }

        $names = [];
        foreach ($e->seasonPlayerIds as $id) {
            $player  = isset($enrolments[$id]) ? $this->players->findById($enrolments[$id]) : null;
            $names[] = $player !== null ? $player->name : ('#' . $id);
        }

        return sprintf(
            '%s could not be paired within the tournament\'s maximum rating difference. Widen it on the Settings tab, or pair the round by hand.',
            implode(', ', $names)
        );
    }

    private function requireGame(int $gameId): Game
    {
        $game = $this->games->findById($gameId);
        if ($game === null) {
            throw new NotFoundException('Game not found.');
        }

        return $game;
    }

    /**
     * Results and attendance are writable until the round is completed, which
     * freezes its standings snapshot. Reopening the round (see reopenRound)
     * is the supported way to correct one afterwards.
     */
    private function requireScorableRound(?Round $round): Round
    {
        if ($round === null) {
            throw new NotFoundException('Round not found.');
        }
        $this->lifecycle->assertOpen($round->season_id);
        if ($round->status === RoundStatus::Complete) {
            throw new ConflictException(
                'This round is complete and its standings are frozen. Reopen the round to correct a result.'
            );
        }

        return $round;
    }

    // Pairings are editable while draft/published; finalised and complete are locked.
    private function requireEditableRound(?Round $round): Round
    {
        if ($round === null) {
            throw new NotFoundException('Round not found.');
        }
        $this->lifecycle->assertOpen($round->season_id);
        if ($round->status === RoundStatus::Finalised || $round->status === RoundStatus::Complete) {
            throw new ConflictException('Pairings are locked once the round is finalised.');
        }

        return $round;
    }

    private function assertPairingValid(Round $round, int $white, int $black, ?int $excludeGameId): void
    {
        if ($white === $black) {
            throw new ValidationException(['players' => 'A player cannot be paired against themselves.']);
        }

        $roster = array_column($this->seasonPlayers->findBySeason($round->season_id), 'id');

        if (!in_array($white, $roster, true) || !in_array($black, $roster, true)) {
            throw new ValidationException(['players' => 'Both players must be enrolled in this season.']);
        }

        foreach ($this->games->findByRound($round->id) as $existing) {
            if ($existing->id === $excludeGameId) {
                continue;
            }
            $paired = [$existing->white_season_player_id, $existing->black_season_player_id];
            if (in_array($white, $paired, true) || in_array($black, $paired, true)) {
                throw new ConflictException('A player is already paired in this round.');
            }
        }
    }

    // A board says the player turned up after all, which settles both columns of
    // an attendance row that says otherwise. Pairing reads status and scoring
    // reads bye_type, so leaving either behind misreports: a bye alongside a game
    // scores twice, and a stale absence drops the player from a regenerated
    // board. The whole row goes — no row is how this model says present. Every
    // bye type, not only the member's own: club duty double-counts identically.
    private function releaseFromBye(int $roundId, int ...$seasonPlayerIds): void
    {
        foreach ($seasonPlayerIds as $seasonPlayerId) {
            $row = $this->attendance->findByRoundAndSeasonPlayer($roundId, $seasonPlayerId);
            if ($row !== null && ($row->bye_type !== null || $row->status === AttendanceStatus::Absent)) {
                $this->attendance->delete($roundId, $seasonPlayerId);
            }
        }
    }

    private function nextBoard(int $roundId): int
    {
        $max = 0;
        foreach ($this->games->findByRound($roundId) as $game) {
            $max = max($max, $game->board ?? 0);
        }

        return $max + 1;
    }
}
