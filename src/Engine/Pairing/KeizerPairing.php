<?php

declare(strict_types=1);

namespace SCS\Engine\Pairing;

use SCS\Engine\Settings\KeizerPairingSettings;
use SCS\Entity\Enum\ByeType;
use SCS\Entity\Enum\CategoryPairingMode;
use SCS\Entity\Enum\ColorPriority;
use SCS\Entity\Enum\ColorRule;
use SCS\Entity\Enum\ColorTieAward;
use SCS\Entity\Enum\ColorTieCriterion;
use SCS\Entity\Enum\GameResult;
use SCS\Entity\Enum\KeizerPairingVariant;
use SCS\Entity\Enum\PairingAlgorithm;
use SCS\Entity\Enum\PairingByeChoice;
use SCS\Entity\Game;
use SCS\Entity\Season;
use SCS\Entity\SeasonPlayer;
use SCS\Entity\StandingsSnapshot;
use SCS\Exception\ByeRequiredException;
use SCS\Exception\ConflictException;
use SCS\Exception\UnpairablePlayersException;

/**
 * Pairs one Keizer round from the standings.
 *
 * Neighbours in the ranking play each other, which is what makes the system
 * work: everyone gets opponents of their own strength, and the ladder sorts
 * itself out over a season rather than in any one round.
 *
 * The order boards are made in matters more than it looks. Working straight
 * down the list leaves whoever remains at the bottom with whatever is left, so
 * the weakest players get the strangest games. Pairing from both ends inward
 * pushes that remainder into the middle of the field, where an odd pairing
 * costs less. That is `bottomUpPairing`, and it is on by default.
 *
 * Rematches are discouraged rather than forbidden. A minimum gap and a season
 * maximum are both penalties on a candidate opponent, not filters, so a thin
 * field still produces a board instead of no game at all — which is how the
 * club's own history holds to the ten-round gap in 97 rematches and breaks it
 * in 13.
 */
final class KeizerPairing implements PerRoundPairing
{
    public function __construct(private readonly KeizerPairingSettings $settings)
    {
    }

    /**
     * @param list<SeasonPlayer>      $roster    present players for this round
     * @param list<Game>              $history   every game played so far
     * @param list<StandingsSnapshot> $standings the ranking to pair from
     */
    public function pairNextRound(Season $season, array $roster, array $history, array $standings, array $fixed = [], ?int $byeId = null): PairingResult
    {
        $order = $this->pairingOrder($roster, $history, $standings);

        // Hand-made boards stay as they are; everyone else is paired around them.
        $fixedIds = [];
        foreach ($fixed as $game) {
            $fixedIds[$game->white_season_player_id] = true;
            $fixedIds[$game->black_season_player_id] = true;
        }
        $order     = array_values(array_filter($order, static fn (SeasonPlayer $p) => !isset($fixedIds[$p->id])));

        if (count($order) < 2) {
            return PairingResult::empty();
        }

        $byes = [];
        if (count($order) % 2 === 1) {
            $bye   = $this->chooseBye($order, $standings, $byeId);
            $order = array_values(array_filter($order, static fn (SeasonPlayer $p) => $p->id !== $bye->id));
            $byes[] = ['season_player_id' => $bye->id, 'bye_type' => ByeType::PairingBye->value];
        }

        $colours  = $this->colourHistory($history);
        $mutual   = $this->mutualColours($history);
        $meetings = $this->meetings($history);

        $categories = $this->categoryOrder($season->categories);

        $pairs = $this->pairs($order, $colours, $meetings, $categories);
        $pairs = $this->placeStranded($order, $pairs, $meetings, $categories);
        $this->assertNobodyStrandedByRating($order, $pairs);
        $pairs = $this->repairCategories($pairs, $categories, $meetings, $colours);

        // Boards and colours go by the standings, whatever order the field was
        // paired in; hand-made boards are sorted in with the rest.
        $ranking = $this->rankIndex($this->sortBy($roster, $this->scores($standings)));

        $sheet = [];
        foreach ($pairs as $pair) {
            $sheet[] = ['at' => min($ranking[$pair[0]->id], $ranking[$pair[1]->id]), 'pair' => $pair, 'game' => null];
        }
        foreach ($fixed as $game) {
            $at      = min($ranking[$game->white_season_player_id] ?? PHP_INT_MAX, $ranking[$game->black_season_player_id] ?? PHP_INT_MAX);
            $sheet[] = ['at' => $at, 'pair' => null, 'game' => $game];
        }
        usort($sheet, static fn (array $x, array $y) => $x['at'] <=> $y['at']);

        $pairings    = [];
        $fixedBoards = [];
        $board       = 1;
        foreach ($sheet as $entry) {
            if ($entry['game'] !== null) {
                $fixedBoards[] = ['game_id' => $entry['game']->id, 'board' => $board++];

                continue;
            }

            [$a, $b]         = $entry['pair'];
            [$white, $black] = $this->assignColours($a, $b, $colours, $mutual, $ranking, $board);

            $pairings[] = ['white' => $white->id, 'black' => $black->id, 'board' => $board++];
        }

        return new PairingResult($pairings, $byes, $fixedBoards);
    }

    /**
     * The order to pair in, best first.
     *
     * @param  list<SeasonPlayer>      $roster
     * @param  list<Game>              $history
     * @param  list<StandingsSnapshot> $standings
     * @return list<SeasonPlayer>
     */
    private function pairingOrder(array $roster, array $history, array $standings): array
    {
        return $this->sortBy($roster, match ($this->settings->variant()) {
            KeizerPairingVariant::Score              => $this->scores($standings),
            KeizerPairingVariant::Percentage         => $this->percentages($roster, $history),
            KeizerPairingVariant::RatingTowardsScore => $this->ratingsTowardsScore($roster, $standings),
        });
    }

    /**
     * Best first by the given metric, then by rating. A player the metric
     * doesn't cover sorts last rather than being left out.
     *
     * @param  list<SeasonPlayer>   $roster
     * @param  array<int,int|float> $metric
     * @return list<SeasonPlayer>
     */
    private function sortBy(array $roster, array $metric): array
    {
        $ordered = $roster;
        usort($ordered, static function (SeasonPlayer $a, SeasonPlayer $b) use ($metric): int {
            $byMetric = ($metric[$b->id] ?? -INF) <=> ($metric[$a->id] ?? -INF);

            return $byMetric !== 0 ? $byMetric : ($b->elo_rating <=> $a->elo_rating ?: $a->id <=> $b->id);
        });

        return $ordered;
    }

    /**
     * @param  list<StandingsSnapshot> $standings
     * @return array<int,float>
     */
    private function scores(array $standings): array
    {
        $scores = [];
        foreach ($standings as $snapshot) {
            $scores[$snapshot->season_player_id] = (float)($snapshot->keizer_score ?? $snapshot->classical_points);
        }

        return $scores;
    }

    /**
     * Sevilla's "Rating towards score": `w × rating + (1 − w) × score`, with
     * `w = 1 − games / gamesToFullScore`, never below zero.
     *
     * Raw numbers, not positions, so a newcomer's rating competes directly with
     * everyone's score. Fitted to the club's 2026-27 season; byes aren't games.
     *
     * @param  list<SeasonPlayer>      $roster
     * @param  list<StandingsSnapshot> $standings
     * @return array<int,float>
     */
    private function ratingsTowardsScore(array $roster, array $standings): array
    {
        $scores = $this->scores($standings);
        $games  = array_column($standings, 'games', 'season_player_id');

        $blended = [];
        foreach ($roster as $player) {
            $weight               = max(0.0, 1 - ($games[$player->id] ?? 0) / $this->settings->gamesToFullScore());
            $blended[$player->id] = $weight * $player->elo_rating + (1 - $weight) * ($scores[$player->id] ?? 0.0);
        }

        return $blended;
    }

    /**
     * Sevilla's damped score rate: `(wins + ½ draws + SC) / (games + GC)`.
     *
     * The corrections stop someone who has played once and won from being
     * paired against the leader, which is the whole reason a club running a
     * ladder would choose this over the plain score.
     *
     * @param  list<SeasonPlayer> $roster
     * @param  list<Game>         $history
     * @return array<int,float>
     */
    private function percentages(array $roster, array $history): array
    {
        $wins = $draws = $games = [];
        foreach ($history as $game) {
            if ($game->result === null) {
                continue;
            }
            foreach ([$game->white_season_player_id, $game->black_season_player_id] as $id) {
                $games[$id] = ($games[$id] ?? 0) + 1;
            }
            if ($game->result === GameResult::Draw) {
                $draws[$game->white_season_player_id] = ($draws[$game->white_season_player_id] ?? 0) + 1;
                $draws[$game->black_season_player_id] = ($draws[$game->black_season_player_id] ?? 0) + 1;

                continue;
            }
            $winner        = $game->result === GameResult::White ? $game->white_season_player_id : $game->black_season_player_id;
            $wins[$winner] = ($wins[$winner] ?? 0) + 1;
        }

        $sc = $this->settings->scoreCorrection();
        $gc = $this->settings->gameCorrection();

        $percentages = [];
        foreach ($roster as $player) {
            $played = $games[$player->id] ?? 0;

            // Sevilla's own fallback for the degenerate case where a player has
            // no games and the correction doesn't supply any either.
            $percentages[$player->id] = ($played + $gc) === 0
                ? 0.5
                : (($wins[$player->id] ?? 0) + 0.5 * ($draws[$player->id] ?? 0) + $sc) / ($played + $gc);
        }

        return $percentages;
    }

    /**
     * Walk the ranking, taking players in the configured order and pairing each
     * with the best opponent still free.
     *
     * @param  list<SeasonPlayer>                       $order
     * @param  array<int,array{last:?bool,balance:int,run:int,seq:list<bool>}> $colours
     * @param  array<string,array{count:int,last:int,plays:int}>          $meetings
     * @param  array<string,int>                        $categories
     * @return list<array{0:SeasonPlayer,1:SeasonPlayer}>
     */
    private function pairs(array $order, array $colours, array $meetings, array $categories): array
    {
        $paired = [];
        $pairs  = [];

        foreach ($this->visitOrder(count($order)) as $index) {
            $player = $order[$index];
            if (isset($paired[$player->id])) {
                continue;
            }

            $opponent = $this->findOpponent($order, $index, $paired, $colours, $meetings, $categories);
            if ($opponent === null) {
                continue;
            }

            $paired[$player->id]   = true;
            $paired[$opponent->id] = true;
            $pairs[]               = [$player, $opponent];
        }

        return $pairs;
    }

    /**
     * Which position to pair next.
     *
     * Both ends inward when bottom-up pairing is allowed and strict order is
     * off; the top half then the bottom half when strict order is on; straight
     * down the list otherwise.
     *
     * @return list<int>
     */
    private function visitOrder(int $count): array
    {
        if (!$this->settings->pairsFromBothEnds()) {
            return range(0, $count - 1);
        }

        if ($this->settings->strictOrder()) {
            $half = (int)ceil($count / 2);

            return array_merge(range(0, $half - 1), array_reverse(range($half, $count - 1)));
        }

        $order = [];
        for ($low = 0, $high = $count - 1; $low <= $high; $low++, $high--) {
            $order[] = $low;
            if ($high !== $low) {
                $order[] = $high;
            }
        }

        return $order;
    }

    /**
     * The nearest free opponent below this player, or the nearest above if the
     * field below is exhausted.
     *
     * The colour-aware algorithm may pass over the first few candidates when a
     * later one gives both players the colour they are owed — never further
     * than the configured limit, because past that the strength gap costs more
     * than the colour is worth.
     *
     * @param list<SeasonPlayer>                       $order
     * @param array<int,true>                          $paired
     * @param array<int,array{last:?bool,balance:int,run:int,seq:list<bool>}> $colours
     * @param array<string,array{count:int,last:int,plays:int}>          $meetings
     * @param array<string,int>                                $categories
     */
    private function findOpponent(array $order, int $index, array $paired, array $colours, array $meetings, array $categories): ?SeasonPlayer
    {
        $player     = $order[$index];
        $candidates = [];
        foreach ($order as $position => $candidate) {
            if ($position === $index || isset($paired[$candidate->id])) {
                continue;
            }
            // The one bound among the preferences: too far apart on enrolment
            // rating and the board is not offered at all.
            if (!$this->withinRating($player, $candidate)) {
                continue;
            }
            $candidates[] = [
                'player'   => $candidate,
                'distance' => abs($position - $index),
                'below'    => $position > $index,
                'rematch'  => $this->rematchPenalty($player, $candidate, $meetings),
                'category' => $this->categoryPenalty($player, $candidate, $categories),
            ];
        }

        if ($candidates === []) {
            return null;
        }

        // Rematch constraints bind whatever the algorithm — Sevilla's standard
        // pairing "considers violations of the settings" too, and it is only
        // the colour look-ahead that belongs to the aware variants. A penalty
        // rather than a filter, so a thin field still gets a board rather than
        // no game at all.
        // Category first: the club's season has 444 games and not one crosses two
        // categories, so this is the firmest of the three. Still a ranking rather
        // than a filter, so a category left with an odd player out gets a board
        // instead of somebody sitting there with no game.
        usort($candidates, static fn (array $a, array $b) => $a['category'] <=> $b['category']
            ?: $a['rematch'] <=> $b['rematch']
            ?: $a['distance'] <=> $b['distance']
            ?: ($b['below'] <=> $a['below']));

        $wants = $this->wantsWhite($player, $colours);

        // Both caps are bounds, not preferences — Sevilla states them as "may
        // not exceed" and warns that setting either below 2 can leave it unable
        // to pair at all, which only a constraint on opponent choice can do.
        // Ours is consulted in assignColours, after the board exists, where the
        // only move left is which of the two players to overrule. So when the
        // obvious board would put a capped player past their limit, look for
        // someone else whatever the algorithm. Opportunistic colour improvement
        // stays with the aware variants; enforcement doesn't.
        $capClash = $this->colourCapClash($player, $candidates[0]['player'], $colours);

        if ($this->settings->algorithm() !== PairingAlgorithm::ColorAware && !$capClash) {
            return $candidates[0]['player'];
        }

        // Reach past the nearest few for an opponent who wants the opposite
        // colour, so neither player has to be overruled. Never past a candidate
        // with a worse rematch standing, and never further than the limit,
        // which is what stops this trading a sensible board for a colour
        // nobody minds. A thin field still gets a board — we are more permissive
        // than Sevilla, which would rather refuse to pair.
        $best = $candidates[0]['rematch'];

        // The limit is a budget for improving a colour nobody minds, so a cap
        // breach ignores it and scans the lot. That is not unbounded: the sort
        // leaves rematch non-decreasing, so the break below stops at the end of
        // the candidates that are equally good on category and rematch — the
        // search is over boards no worse than the one it would have taken.
        $reach = $capClash ? $candidates : array_slice($candidates, 0, $this->settings->limit() + 1);

        if ($wants !== null) {
            foreach ($reach as $candidate) {
                if ($candidate['rematch'] > $best || $candidate['category'] > $candidates[0]['category']) {
                    break;
                }
                // "Doesn't want the same", not "wants the opposite": wantsWhite
                // is ?bool, and a player with no claim resolves the clash too,
                // since assignColours serves a one-sided claim unopposed.
                if ($this->wantsWhite($candidate['player'], $colours) !== $wants) {
                    return $candidate['player'];
                }
            }
        }

        return $candidates[0]['player'];
    }

    /**
     * Trade players between boards until nobody is paired outside their
     * category limit.
     *
     * Choosing opponents one at a time is greedy, so it can strand the last few
     * players with only distant opponents left — which showed up as seven
     * cross-category boards over the club's season, where their own history has
     * none. A swap between two boards fixes that without disturbing anything
     * else: every player still has exactly one game, and only the two boards
     * involved change.
     *
     * Swaps are accepted only when they strictly reduce the total breach, so
     * this terminates. A field that genuinely cannot be paired inside its
     * categories — an odd number of players in one, and nobody adjacent to
     * trade with — keeps the pairing it had rather than losing a board.
     *
     * Only the two boards involved change, but everything findOpponent weighed
     * changes with them, so a swap is scored on all three axes it used: the
     * largest category gain wins, then the fewest colour caps left clashing,
     * then the least cost in rematches. Colour outranks rematch because a cap is
     * a bound and a rematch a preference — a swap chosen blind to colour can
     * rebuild the very board findOpponent scanned past every candidate to avoid.
     * Acceptance still turns on a strict category decrease alone, which is what
     * keeps the bound.
     *
     * @param  list<array{0:SeasonPlayer,1:SeasonPlayer}>       $pairs
     * @param  array<string,int>                                $categories
     * @param  array<string,array{count:int,last:int,plays:int}>          $meetings
     * @param  array<int,array{last:?bool,balance:int,run:int,seq:list<bool>}> $colours
     * @return list<array{0:SeasonPlayer,1:SeasonPlayer}>
     */
    private function repairCategories(array $pairs, array $categories, array $meetings, array $colours): array
    {
        if ($this->settings->categoryPairing() === CategoryPairingMode::Free) {
            return $pairs;
        }

        $breach  = fn (array $pair): int => $this->categoryPenalty($pair[0], $pair[1], $categories);
        $rematch = fn (array $pair): int => $this->rematchPenalty($pair[0], $pair[1], $meetings);
        $clash   = fn (array $pair): int => $this->colourCapClash($pair[0], $pair[1], $colours) ? 1 : 0;

        // Bounded by the number of boards: each pass either fixes one or stops.
        for ($pass = 0, $limit = count($pairs) * count($pairs); $pass < $limit; $pass++) {
            $best = null;

            foreach ($pairs as $i => $pair) {
                if ($breach($pair) === 0) {
                    continue;
                }

                foreach ($pairs as $j => $other) {
                    if ($i === $j) {
                        continue;
                    }

                    $before        = $breach($pair) + $breach($other);
                    $beforeRematch = $rematch($pair) + $rematch($other);
                    $beforeClash   = $clash($pair) + $clash($other);

                    foreach ([[$pair[0], $other[0], $pair[1], $other[1]], [$pair[0], $other[1], $pair[1], $other[0]]] as [$keep, $taken, $given, $left]) {
                        $swapA = [$keep, $taken];
                        $swapB = [$given, $left];

                        // A category gain never buys a board past the rating bound.
                        if (!$this->withinRating(...$swapA) || !$this->withinRating(...$swapB)) {
                            continue;
                        }

                        $gain = $before - ($breach($swapA) + $breach($swapB));
                        if ($gain <= 0) {
                            continue;
                        }

                        // Ordered worst-first, so the smallest ranking wins:
                        // category gain negated to sort descending, then colours,
                        // then rematches.
                        $rank = [
                            -$gain,
                            ($clash($swapA) + $clash($swapB)) - $beforeClash,
                            ($rematch($swapA) + $rematch($swapB)) - $beforeRematch,
                        ];

                        if ($best === null || $rank < $best['rank']) {
                            $best = ['rank' => $rank, 'i' => $i, 'j' => $j, 'a' => $swapA, 'b' => $swapB];
                        }
                    }
                }
            }

            if ($best === null) {
                break;
            }

            $pairs[$best['i']] = $best['a'];
            $pairs[$best['j']] = $best['b'];
        }

        return $pairs;
    }

    /**
     * How far outside the category limit this pairing would reach.
     *
     * Zero when it is within the limit, or when either player has no category —
     * categories are optional per season, and there is no distance to measure
     * from someone who isn't in one.
     *
     * @param array<string,int> $categories category => position in the season's own order
     */
    private function categoryPenalty(SeasonPlayer $a, SeasonPlayer $b, array $categories): int
    {
        if ($this->settings->categoryPairing() === CategoryPairingMode::Free) {
            return 0;
        }

        $from = $categories[$a->category ?? ''] ?? null;
        $to   = $categories[$b->category ?? ''] ?? null;
        if ($from === null || $to === null) {
            return 0;
        }

        return max(0, abs($from - $to) - $this->settings->categoryDistance());
    }

    /**
     * The season's categories in their own order, which is what "adjacent"
     * means — the admin lists them strongest first, and the distance between
     * two is how far apart they sit in that list.
     *
     * @param  array<mixed>      $categories
     * @return array<string,int>
     */
    private function categoryOrder(array $categories): array
    {
        $order = [];
        foreach (array_values($categories) as $position => $category) {
            $order[(string)$category] = $position;
        }

        return $order;
    }

    /**
     * How badly pairing these two again would breach the rematch settings.
     *
     * Zero is a clean pairing. Meeting again inside either window costs one
     * each; meeting past the season maximum costs more than both together,
     * because a fourth game between the same two players is worse than an early
     * third.
     *
     * @param array<string,array{count:int,last:int,plays:int}> $meetings
     */
    private function rematchPenalty(SeasonPlayer $a, SeasonPlayer $b, array $meetings): int
    {
        $met = $meetings[$this->pairKey($a->id, $b->id)] ?? null;
        if ($met === null) {
            return 0;
        }

        $penalty = 0;
        if ($met['count'] >= $this->settings->maxRematches()) {
            $penalty += 3;
        }
        if ($met['last'] < $this->settings->rematchWindow()) {
            $penalty += 1;
        }
        if ($met['plays'] < $this->settings->playsBetweenPairings()) {
            $penalty += 1;
        }

        return $penalty;
    }

    /**
     * How often each pair has met, and how many rounds ago they last did.
     *
     * Rounds are counted from the history's own distinct rounds rather than
     * round numbers, which the engine isn't given. That is exact whenever every
     * round has games, and a round with none would have nothing to remember
     * anyway.
     *
     * `last` counts rounds since the pair met, `plays` the games each has played
     * since — the lesser of the two, so a round one of them missed doesn't bring
     * their rematch closer.
     *
     * @param  list<Game>                                          $history
     * @return array<string,array{count:int,last:int,plays:int}>
     */
    private function meetings(array $history): array
    {
        $rounds = [];
        foreach ($history as $game) {
            $rounds[$game->round_id] = true;
        }
        $sequence = array_flip(array_keys($rounds));
        $total    = count($sequence);

        // Which round-positions each player actually played, to count games
        // rather than rounds between two meetings.
        $played = [];
        foreach ($history as $game) {
            foreach ([$game->white_season_player_id, $game->black_season_player_id] as $id) {
                $played[$id][] = $sequence[$game->round_id];
            }
        }

        $meetings = [];
        foreach ($history as $game) {
            $white = $game->white_season_player_id;
            $black = $game->black_season_player_id;
            $key   = $this->pairKey($white, $black);
            $at    = $sequence[$game->round_id];
            $ago   = $total - $at;
            $entry = $meetings[$key] ?? ['count' => 0, 'last' => PHP_INT_MAX, 'plays' => PHP_INT_MAX];

            $since = min(
                $this->playsSince($played[$white] ?? [], $at),
                $this->playsSince($played[$black] ?? [], $at)
            );

            $meetings[$key] = [
                'count' => $entry['count'] + 1,
                'last'  => min($entry['last'], $ago),
                'plays' => min($entry['plays'], $since),
            ];
        }

        return $meetings;
    }

    // Games a player has played after the given round position.
    /** @param list<int> $positions */
    private function playsSince(array $positions, int $at): int
    {
        $since = 0;
        foreach ($positions as $position) {
            if ($position > $at) {
                $since++;
            }
        }

        return $since;
    }

    /**
     * The rating bound can leave a player with no legal opponent, which the
     * preferences never do. Saying so beats handing back a round that quietly
     * drops them: they would appear on no board and take no bye.
     *
     * @param list<SeasonPlayer>                 $order
     * @param list<array{0:SeasonPlayer,1:SeasonPlayer}> $pairs
     */
    private function assertNobodyStrandedByRating(array $order, array $pairs): void
    {
        if ($this->settings->maxRatingDifference() === 0) {
            return;
        }

        $stranded = $this->unpaired($order, $pairs);
        if ($stranded === []) {
            return;
        }

        throw new UnpairablePlayersException(
            sprintf(
                'Could not pair %s within %d rating points.',
                implode(', ', array_map(static fn (SeasonPlayer $p) => '#' . $p->id, $stranded)),
                $this->settings->maxRatingDifference()
            ),
            array_map(static fn (SeasonPlayer $p) => $p->id, $stranded)
        );
    }

    /**
     * Greedy pairing can strand two players whose only legal opponents were
     * taken earlier. Trade them into an existing board when both new boards stay
     * within the bound, cheapest on category then rematch first.
     *
     * @param  list<SeasonPlayer>                                 $order
     * @param  list<array{0:SeasonPlayer,1:SeasonPlayer}>         $pairs
     * @param  array<string,array{count:int,last:int,plays:int}> $meetings
     * @param  array<string,int>                                  $categories
     * @return list<array{0:SeasonPlayer,1:SeasonPlayer}>
     */
    private function placeStranded(array $order, array $pairs, array $meetings, array $categories): array
    {
        if ($this->settings->maxRatingDifference() === 0) {
            return $pairs;
        }

        $cost = fn (SeasonPlayer $a, SeasonPlayer $b): array => [
            $this->categoryPenalty($a, $b, $categories),
            $this->rematchPenalty($a, $b, $meetings),
        ];

        // Each trade places two players, so this ends.
        while (count($stranded = $this->unpaired($order, $pairs)) >= 2) {
            $best = null;

            foreach ($stranded as $s => $x) {
                foreach ($stranded as $t => $y) {
                    if ($t <= $s) {
                        continue;
                    }

                    foreach ($pairs as $i => [$a, $b]) {
                        foreach ([[$a, $b], [$b, $a]] as [$p, $q]) {
                            if (!$this->withinRating($x, $p) || !$this->withinRating($y, $q)) {
                                continue;
                            }

                            [$cx, $rx] = $cost($x, $p);
                            [$cy, $ry] = $cost($y, $q);
                            $rank      = [$cx + $cy, $rx + $ry];

                            if ($best === null || $rank < $best['rank']) {
                                $best = ['rank' => $rank, 'i' => $i, 'a' => [$x, $p], 'b' => [$y, $q]];
                            }
                        }
                    }
                }
            }

            if ($best === null) {
                break;
            }

            $pairs[$best['i']] = $best['a'];
            $pairs[]           = $best['b'];
        }

        return $pairs;
    }

    private function withinRating(SeasonPlayer $a, SeasonPlayer $b): bool
    {
        $max = $this->settings->maxRatingDifference();

        return $max === 0 || abs($a->elo_rating - $b->elo_rating) <= $max;
    }

    /**
     * @param  list<SeasonPlayer>                         $order
     * @param  list<array{0:SeasonPlayer,1:SeasonPlayer}> $pairs
     * @return list<SeasonPlayer>
     */
    private function unpaired(array $order, array $pairs): array
    {
        $paired = [];
        foreach ($pairs as [$white, $black]) {
            $paired[$white->id] = true;
            $paired[$black->id] = true;
        }

        return array_values(array_filter($order, static fn (SeasonPlayer $p) => !isset($paired[$p->id])));
    }

    private function pairKey(int $a, int $b): string
    {
        return $a < $b ? "{$a}:{$b}" : "{$b}:{$a}";
    }

    /**
     * White and black for a board, in Sevilla's order.
     *
     * Two players who have met before follow the mutual colour preference,
     * which outranks even the caps. Otherwise each player is owed the colour
     * that evens out their season, and when both are owed the same one the
     * chain in sameClaim decides, starting with whoever is at a cap.
     *
     * @param  array<int,array{last:?bool,balance:int,run:int,seq:list<bool>}> $colours
     * @param  array<string,list<int>>                                         $mutual
     * @param  array<int,int>                                                  $rank
     * @return array{0:SeasonPlayer,1:SeasonPlayer}
     */
    private function assignColours(SeasonPlayer $a, SeasonPlayer $b, array $colours, array $mutual, array $rank, int $board): array
    {
        $wantsA = $this->wantsWhite($a, $colours);
        $wantsB = $this->wantsWhite($b, $colours);

        // The rematch rule outranks the caps. In the club's 2025-26 season a run or
        // imbalance of four happened only in rematches, never on a first meeting.
        $white = $this->mutualWhite($a, $b, $mutual);
        if ($white !== null) {
            return $white->id === $a->id ? [$a, $b] : [$b, $a];
        }

        // Nobody has a claim at all — an opening round, or two players both back
        // from an absence. The tiebreak picks who is favoured and the award says
        // what they get, which alternating spreads evenly down the sheet rather
        // than handing white to every favoured player.
        if ($wantsA === null && $wantsB === null) {
            return $this->tieRule($a, $b, $rank, $board);
        }

        // Only one of them has a claim, so it goes unopposed.
        if ($wantsA === null || $wantsB === null) {
            $served = $wantsA === null ? $b : $a;
            $wants  = $wantsA ?? $wantsB;
            $other  = $served->id === $a->id ? $b : $a;

            return $wants ? [$served, $other] : [$other, $served];
        }

        // Opposite claims: both get what they are owed.
        if ($wantsA !== $wantsB) {
            return $wantsA ? [$a, $b] : [$b, $a];
        }

        return $this->sameClaim($a, $b, $wantsA, $colours, $rank, $board);
    }

    /**
     * Both players are owed the same colour, so one of them goes without.
     *
     * Sevilla's chain: a player at a cap wins; then the stronger preference if
     * that option is on, the larger colour imbalance if it is off; then the two
     * histories compared backwards; then the preferred player; then the rule for
     * when nothing decides.
     *
     * @param  array<int,array{last:?bool,balance:int,run:int,seq:list<bool>}> $colours
     * @param  array<int,int>                                                  $rank
     * @return array{0:SeasonPlayer,1:SeasonPlayer}
     */
    private function sameClaim(SeasonPlayer $a, SeasonPlayer $b, bool $wantsWhite, array $colours, array $rank, int $board): array
    {
        $serve = static fn (SeasonPlayer $served): array => ($served->id === $a->id) === $wantsWhite ? [$a, $b] : [$b, $a];

        $urgencyA = $this->colourUrgency($a, $colours);
        $urgencyB = $this->colourUrgency($b, $colours);

        if ($urgencyA !== $urgencyB && max($urgencyA, $urgencyB) === 3) {
            return $serve($urgencyA > $urgencyB ? $a : $b);
        }

        if ($this->settings->strongerPreferenceWins()) {
            if ($urgencyA !== $urgencyB) {
                return $serve($urgencyA > $urgencyB ? $a : $b);
            }
        } else {
            $imbalanceA = abs($colours[$a->id]['balance'] ?? 0);
            $imbalanceB = abs($colours[$b->id]['balance'] ?? 0);
            if ($imbalanceA !== $imbalanceB) {
                return $serve($imbalanceA > $imbalanceB ? $a : $b);
            }
        }

        $white = $this->historyWhite($a, $b, $colours);
        if ($white !== null) {
            return $white->id === $a->id ? [$a, $b] : [$b, $a];
        }

        // No priority set: Sevilla moves on to the rule for when nothing decides.
        if ($this->settings->colorPriority() === ColorPriority::None) {
            return $this->tieRule($a, $b, $rank, $board);
        }

        return $serve($this->preferredPlayer($a, $b, $rank));
    }

    /**
     * Who takes white under the mutual colour preference, or null when it
     * doesn't decide: they have never met, or the rule leaves an even pair to
     * the ordinary rules.
     *
     * @param array<string,list<int>> $mutual
     */
    private function mutualWhite(SeasonPlayer $a, SeasonPlayer $b, array $mutual): ?SeasonPlayer
    {
        $whites = $mutual[$this->pairKey($a->id, $b->id)] ?? [];
        if ($whites === []) {
            return null;
        }

        $alternate = end($whites) === $a->id ? $b : $a;

        // A's whites minus A's blacks in their games against each other.
        $balance = 2 * count(array_filter($whites, static fn (int $id) => $id === $a->id)) - count($whites);
        $behind  = $balance === 0 ? null : ($balance < 0 ? $a : $b);

        return match ($this->settings->colorRule()) {
            ColorRule::Alternating      => $alternate,
            ColorRule::BalanceToZero    => $behind,
            ColorRule::BalanceAlternate => $behind ?? $alternate,
            ColorRule::NoExtraRules     => null,
        };
    }

    /**
     * Sevilla's history comparison: walk both players' games back from the
     * latest until their colours differ, and white goes to whoever had black
     * there. Absent rounds aren't in the history, so they're ignored, as the
     * club has it. When one player runs out first, the other alternates from
     * their older game, which is Sevilla's "stop when out of games" switched off.
     * Null when the histories are the same throughout.
     *
     * @param array<int,array{last:?bool,balance:int,run:int,seq:list<bool>}> $colours
     */
    private function historyWhite(SeasonPlayer $a, SeasonPlayer $b, array $colours): ?SeasonPlayer
    {
        $seqA = $colours[$a->id]['seq'] ?? [];
        $seqB = $colours[$b->id]['seq'] ?? [];

        for ($back = 1, $longest = max(count($seqA), count($seqB)); $back <= $longest; $back++) {
            $colourA = $seqA[count($seqA) - $back] ?? null;
            $colourB = $seqB[count($seqB) - $back] ?? null;

            if ($colourA === $colourB) {
                continue;
            }
            if ($colourA === null) {
                return $colourB ? $a : $b;
            }
            if ($colourB === null) {
                return $colourA ? $b : $a;
            }

            return $colourA ? $b : $a;
        }

        return null;
    }

    /**
     * True if this player is owed white, false if black, null if they have no
     * claim either way.
     *
     * A run at its cap must break, whatever the balance says. Otherwise the
     * colour that evens out the season, and with an even season the opposite of
     * their last game.
     *
     * @param array<int,array{last:?bool,balance:int,run:int,seq:list<bool>}> $colours
     */
    private function wantsWhite(SeasonPlayer $player, array $colours): ?bool
    {
        $entry = $colours[$player->id] ?? null;
        if ($entry === null || $entry['last'] === null) {
            return null;
        }

        if ($entry['run'] >= $this->settings->maxSameColourRun()) {
            return !$entry['last'];
        }

        if ($entry['balance'] !== 0) {
            return $entry['balance'] < 0;
        }

        return !$entry['last'];
    }

    /**
     * Which player the colour tiebreak favours when neither has a claim.
     *
     * @param array<int,int> $rank
     */
    private function colourTieWinner(SeasonPlayer $a, SeasonPlayer $b, array $rank): SeasonPlayer
    {
        return match ($this->settings->colorTie()) {
            ColorTieCriterion::HigherRanked => ($rank[$a->id] ?? PHP_INT_MAX) <= ($rank[$b->id] ?? PHP_INT_MAX) ? $a : $b,
            ColorTieCriterion::HigherRated  => $a->elo_rating >= $b->elo_rating ? $a : $b,
            // Seeded from the pair itself so the same board always resolves the
            // same way, however often it is regenerated.
            ColorTieCriterion::Random       => crc32($a->id . ':' . $b->id) % 2 === 0 ? $a : $b,
            // Enrolment order is our pairing number: the order the field was
            // written down in, which results never change.
            default                         => ($a->enrolled_at <=> $b->enrolled_at ?: $a->id <=> $b->id) <= 0 ? $a : $b,
        };
    }

    /**
     * The rule for when nothing else decides: the tiebreak picks who is
     * favoured, and the award says what they get.
     *
     * @param  array<int,int>                       $rank
     * @return array{0:SeasonPlayer,1:SeasonPlayer}
     */
    private function tieRule(SeasonPlayer $a, SeasonPlayer $b, array $rank, int $board): array
    {
        $favoured = $this->colourTieWinner($a, $b, $rank);
        $other    = $favoured->id === $a->id ? $b : $a;

        return $this->tieAwardIsWhite($board) ? [$favoured, $other] : [$other, $favoured];
    }

    // Whether the favoured player on this board takes white.
    private function tieAwardIsWhite(int $board): bool
    {
        return match ($this->settings->colorTieAward()) {
            ColorTieAward::White  => true,
            ColorTieAward::Black  => false,
            ColorTieAward::Alternate => $board % 2 === 1
                ? $this->settings->firstBoardColour()->startsWhite()
                : !$this->settings->firstBoardColour()->startsWhite(),
        };
    }

    /** @param array<int,int> $rank */
    private function preferredPlayer(SeasonPlayer $a, SeasonPlayer $b, array $rank): SeasonPlayer
    {
        return match ($this->settings->colorPriority()) {
            ColorPriority::HigherRated => $a->elo_rating >= $b->elo_rating ? $a : $b,
            default                    => ($rank[$a->id] ?? PHP_INT_MAX) <= ($rank[$b->id] ?? PHP_INT_MAX) ? $a : $b,
        };
    }

    /**
     * Each player's last colour, running balance, current run and the colours
     * of every game they played, oldest first.
     *
     * Absences never appear here, which is Sevilla's "ignore absent rounds for
     * colour assignment": a player who missed three weeks still wants the
     * opposite of whatever they last actually played.
     *
     * @param  list<Game>                                                       $history
     * @return array<int,array{last:?bool,balance:int,run:int,seq:list<bool>}>
     */
    private function colourHistory(array $history): array
    {
        $colours = [];
        foreach ($history as $game) {
            foreach ([[$game->white_season_player_id, true], [$game->black_season_player_id, false]] as [$id, $isWhite]) {
                $entry            = $colours[$id] ?? ['last' => null, 'balance' => 0, 'run' => 0, 'seq' => []];
                $entry['run']     = $entry['last'] === $isWhite ? $entry['run'] + 1 : 1;
                $entry['last']    = $isWhite;
                $entry['balance'] = $entry['balance'] + ($isWhite ? 1 : -1);
                $entry['seq'][]   = $isWhite;
                $colours[$id]     = $entry;
            }
        }

        return $colours;
    }

    /**
     * Who had white each time two players met, oldest first, keyed by pair.
     *
     * @param  list<Game>              $history
     * @return array<string,list<int>>
     */
    private function mutualColours(array $history): array
    {
        $mutual = [];
        foreach ($history as $game) {
            $mutual[$this->pairKey($game->white_season_player_id, $game->black_season_player_id)][] = $game->white_season_player_id;
        }

        return $mutual;
    }

    /**
     * Whether putting these two on a board would leave a cap breached.
     *
     * Both want the same colour and at least one is already at a limit, so
     * whichever assignColours overrules goes past it. Read by findOpponent
     * before a board exists and by repairCategories once one does, which is the
     * point of it being one predicate: the two disagreeing is how a repair pass
     * undid the opponent search.
     *
     * @param array<int,array{last:?bool,balance:int,run:int,seq:list<bool>}> $colours
     */
    private function colourCapClash(SeasonPlayer $a, SeasonPlayer $b, array $colours): bool
    {
        $wants = $this->wantsWhite($a, $colours);

        return $wants !== null
            && $this->wantsWhite($b, $colours) === $wants
            && max(
                $this->colourUrgency($a, $colours),
                $this->colourUrgency($b, $colours),
            ) === 3;
    }

    /**
     * How strongly a player's colour claim has to be honoured.
     *
     * Three when a cap has been reached — their balance is as far out as it is
     * allowed to go, or they have had one colour as many times running as the
     * settings permit — and at that point the pairing works around them rather
     * than the other way about. Two when they are merely out of balance. One
     * for a bare alternation claim by someone whose colours are already even,
     * which is the "mild" preference the settings can discount. Zero for no
     * claim at all.
     *
     * @param array<int,array{last:?bool,balance:int,run:int,seq:list<bool>}> $colours
     */
    private function colourUrgency(SeasonPlayer $player, array $colours): int
    {
        $entry = $colours[$player->id] ?? null;
        if ($entry === null || $this->wantsWhite($player, $colours) === null) {
            return 0;
        }

        if (abs($entry['balance']) >= $this->settings->maxColourDifference()
            || $entry['run'] >= $this->settings->maxSameColourRun()) {
            return 3;
        }

        if ($entry['balance'] !== 0) {
            return 2;
        }

        // Even colours and nothing but the alternation behind the claim.
        return $this->settings->ignoresMildColourPrefs() ? 1 : 2;
    }

    /**
     * @param  list<SeasonPlayer> $order
     * @return array<int,int>     season_player_id => position
     */
    private function rankIndex(array $order): array
    {
        $rank = [];
        foreach ($order as $position => $player) {
            $rank[$player->id] = $position;
        }

        return $rank;
    }

    /**
     * The odd player out.
     *
     * Restricted to whoever has sat out fewest times, which isn't configurable
     * — it is what stops the same regular losing two evenings while others lose
     * none. Fewest rather than none, so the rule survives the wrap-around: a
     * field on one apiece is wholly eligible, while somebody on three waits for
     * the rest to catch up. The byeChoice setting only picks among those left;
     * a random draw skips the top byeProtectedTop of the ranking unless that
     * leaves nobody, and is drawn afresh each time the round is generated.
     *
     * @param  non-empty-list<SeasonPlayer> $order only reached on an odd field, so never fewer than three
     * @param  list<StandingsSnapshot>      $standings
     */
    private function chooseBye(array $order, array $standings, ?int $byeId): SeasonPlayer
    {
        $taken = [];
        foreach ($standings as $snapshot) {
            $taken[$snapshot->season_player_id] = $snapshot->byes;
        }

        $count = static fn (SeasonPlayer $p): int => $taken[$p->id] ?? 0;

        if ($this->settings->byeChoice() === PairingByeChoice::Manual) {
            return $this->manualBye($order, $count, $byeId);
        }

        $fewest   = min(array_map($count, $order));
        $eligible = array_values(array_filter($order, static fn (SeasonPlayer $p) => $count($p) === $fewest));

        if ($this->settings->byeChoice() === PairingByeChoice::LowestRanked) {
            return $eligible[count($eligible) - 1];
        }

        $protected = array_map(static fn (SeasonPlayer $p) => $p->id, array_slice($order, 0, $this->settings->byeProtectedTop()));
        $drawable  = array_values(array_filter($eligible, static fn (SeasonPlayer $p) => !in_array($p->id, $protected, true)));
        $pool      = $drawable !== [] ? $drawable : $eligible;

        return $pool[random_int(0, count($pool) - 1)];
    }

    /**
     * The organiser's pick, from anyone left to pair; without one, the players to offer.
     *
     * @param  non-empty-list<SeasonPlayer>   $order
     * @param  \Closure(SeasonPlayer): int   $count pairing byes taken so far
     */
    private function manualBye(array $order, \Closure $count, ?int $byeId): SeasonPlayer
    {
        if ($byeId === null) {
            $offer = $order;
            usort($offer, static fn (SeasonPlayer $a, SeasonPlayer $b) => [$count($a), $a->elo_rating, $a->id] <=> [$count($b), $b->elo_rating, $b->id]);

            throw new ByeRequiredException(array_map(
                static fn (SeasonPlayer $p) => ['season_player_id' => $p->id, 'byes' => $count($p)],
                $offer,
            ));
        }

        foreach ($order as $player) {
            if ($player->id === $byeId) {
                return $player;
            }
        }

        throw new ConflictException(sprintf('Player %d is not left to pair in this round.', $byeId));
    }
}
