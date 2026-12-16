# Tournament settings

Every tournament has a **Settings** tab with three groups:

| Group | What it decides | When it locks |
|---|---|---|
| **Pairing** | How a round's boards are built | Editable while the tournament runs. Changing the pairing system resets them, and the system itself can only be changed in preparation |
| **Scoring** | What a result, a bye and a tiebreak are worth | Locked once the first round is completed |
| **Standings display** | Which columns the public standings show | Never locks, not even on a completed tournament |

A completed tournament is read-only apart from the standings display.

The pairing system decides which settings exist:

| Pairing system | Pairing settings | Scoring |
|---|---|---|
| [Keizer](#keizer) | The full Keizer set | [Keizer scoring](#keizer-scoring) |
| [Manual](#manual) | Number of rounds | [Standard scoring](#standard-scoring) |
| [Round-robin](#round-robin) | Legs, seeding, colours per leg | [Standard scoring](#standard-scoring) |
| Swiss | Not selectable: there is no Swiss pairing engine yet | — |
| [Team](#team) | — | — |

Options marked *(not implemented)* in a dropdown can't be chosen; they're
listed because Sevilla offers them.

---

## Keizer

A ladder competition: a round is added each evening, the field is ranked, and
neighbours in the ranking are paired.

### Pairing

**Order**

- **Pair on** (default *Keizer score*) — the order players are matched in.
  *Keizer score* is the plain ranking. *Score percentage, damped* uses
  `(wins + ½ draws + score correction) / (games + game correction)`, so someone
  who has played once and won isn't paired straight against the leader.
  *Rating towards score* (Sevilla's option of the same name) places a player
  without games by their enrolment rating and moves towards their score with
  every game, so a strong player who joins late meets strong opponents.
  Whatever you pick here, boards are numbered by the Keizer ranking.
- **Score correction** (3) — imaginary half-points added before the percentage
  is worked out. Can't exceed the game correction. Only used with the damped
  percentage.
- **Game correction** (6) — imaginary games added before the percentage is
  worked out. Higher damps newcomers harder. Only used with the damped
  percentage.
- **Games until score counts fully** (5) — from this many games on, only the
  score counts. Byes aren't games. Only used with *Rating towards score*.

**Algorithm**

- **Pairing algorithm** (*Standard*) — *Standard* pairs each player with the
  nearest suitable neighbour. *Colour aware* may reach further down the ranking
  to give both players the colour they are owed.
- **Look-ahead limit** (5) — how far *Colour aware* may reach for a better
  colour. *Standard* never reaches. A player already at a colour limit is
  paired around whatever this says.
- **Pair from both ends** (on) — pairs inward from the top and the bottom of
  the ranking at once, so the hardest pairings land in the middle of the field
  rather than on the weakest players. Off, pairing runs straight down the list.
- **Pair the top half first** (off) — only matters with *Pair from both ends*
  on. Off, pairing alternates: top, bottom, next top, next bottom. On, the whole
  top half is paired first, then the bottom half from the lowest up.

**Boards made by hand** are kept when you press Generate: you can pair a
couple of players yourself first and let Keizer pair the rest. The whole
sheet is then numbered by ranking, your boards included.

**Pairing bye** — given when an odd number of players are present.

- **Who takes the bye** (*At random*) — *At random* and *Lowest ranked* give
  the bye to someone among the present players with the **fewest pairing byes
  so far**: once everyone has had one, everyone is eligible again. *At random*
  draws again each time the round is generated. *Lowest ranked* takes the
  bottom player of that group. *Chosen by the organiser* (Sevilla's "Manual")
  asks when Generate meets an odd number of players: a popup lists everyone
  present, fewest byes first and then lowest enrolment rating, and the player
  you pick goes into the pairing-bye box while the rest are paired. Anyone
  present can be picked; the bye counts in the list are your guide.
- **Avoid the pairing bye for the top** (0) — Sevilla's "Avoid pairing
  allocated bye for top". With 10, the top 10 of the ranking are never drawn,
  unless nobody else is eligible. Zero protects nobody. Only used with *At
  random*.

Only pairing byes count towards "fewest". Club duty, personal absence and
no-shows don't.

**Colours**

Each player is owed the colour that evens out their season, or with an even
season the opposite of their last game. These settings handle the exceptions.

- **Colours in a rematch** (*Alternate from their last game together*) — only
  for two players who have met before, and it comes before the caps below.
  *Even out their games against each other* keeps their head-to-head within one
  of even. *Even out, then alternate* does both. *No extra rule* skips it.

When both players are owed the same colour, it is settled in this order:

1. A player at a colour limit (see *Limits* below) gets it.
2. **Colour goes to whoever needs it most** (off) — on, the stronger claim
   wins: someone out of colour balance beats someone who only wants to
   alternate. Off, the player with the larger imbalance wins.
3. Their colour histories are compared backwards, game by game, and white goes
   to whoever had black at the latest point where they differ.
4. **Colour goes to** (*The higher ranked player*) — the higher ranked or the
   higher rated player. *Neither* skips straight to the "nothing decides" rule
   below.

- **Ignore weak colour preferences** (on) — a player whose colours are already
  even and who only wants to alternate counts as having a weak claim, which
  loses to a real one. Only matters with *Colour goes to whoever needs it most*
  on.
- **When nothing decides the colours** (*Whoever enrolled first*) — used when
  neither player has any colour claim, mostly in round 1: whoever enrolled
  first, the higher ranked, the higher rated, or at random.
- **…and that player gets** (*Alternating colours down the boards*) — white,
  black, or alternating board by board, which spreads white evenly.
- **…starting on board one with** (*Let the pairing decide*) — which colour the
  alternation starts with on board 1.

**Categories**

- **Pairing across categories** (*Within a set number of categories*) — *No
  limit* lets any two players meet. Otherwise players are kept within…
- **…how many apart** (1) — 1 means their own category or the next one either
  way, so with A/B/C an A player never meets a C player.

This is a strong preference rather than a rule. A field that can't be paired
inside its categories still gets boards. Players without a category are never
restricted.

**Rematches** — all three are preferences: a thin field still gets a board.

- **Rounds between rematches** (10) — how many rounds before the same two
  players may meet again.
- **Games between rematches** (5) — how many games each must play against
  others first. Rounds a player missed don't count, which is what separates
  this from the rounds gap for someone who plays half the evenings.
- **Most meetings per pair** (4) — how often two players may meet over the
  season. Breaking this weighs more than both gaps together.

**Limits**

- **Most colour imbalance** (2) — how many more games of one colour than the
  other a player may have. Below 2 leaves too little room to pair.
- **Most games in a row with one colour** (2) — the longest run of one colour.
  Below 2 leaves too little room to pair.
- **Maximum rating difference** (0 = no limit) — the widest gap between two
  opponents, on the rating they enrolled with. Unlike every other setting this
  one **refuses** a pairing rather than preferring against it, so a narrow value
  can leave a player with nobody to play, and the round won't generate.
- **Number of rounds** (*Unlimited*) — with a number set, no round can be added
  past it.

### Keizer scoring

A player's score is their own value plus a share of their opponents' values:

```
score = own value
      + for each game:  result points × opponent's value
      + for each bye:   bye points × own value
```

Values come from the ranking after the previous round, and the whole season is
re-scored with them every round, so a win against someone who has since climbed
is worth more today.

**Game outcomes** — Win 1, Draw 0.5, Loss 0. Here they are fractions of the
opponent's value.

**Bye types** — see [Bye types](#bye-types). Defaults: pairing bye 0.6667,
club duty 0.6667, personal 0.3333, absent without notice 0. Here they are
fractions of the player's own value.

**Calculation**

- **Add own value to the score** (on) — each score starts from the player's own
  value. Off, a score is only what was taken off opponents, and a loss scores
  exactly zero.
- **Points for a pairing bye** (*A full point*) — none, half a point or a full
  point: what a pairing bye adds to the points column, which counts game results
  alongside the Keizer score. It doesn't change the Keizer score itself. No other
  bye type adds points under Keizer: their values are fractions of the player's
  own value, not points.
- **Personal absences that score** (*All of them*) — with a number set, a
  player's personal absences past it score nothing (Sevilla's "Maximum abs with
  msg allowed"). Club duty, pairing byes and other bye types always score.

**Player valuation**

- **Valuation method** (*Position range, top to bottom*) — how a position in
  the ranking becomes a value. *Position range* spreads values evenly from the
  top value to the bottom value. *Position from top* / *from bottom* start at
  one end and step by a fixed amount. *Relative strength* gives the strongest
  player the top value and the weakest the bottom value, and everyone else a
  value in proportion to their strength; round 1 uses *Position range*.
- **Take values from** (*The Keizer score*) — what players are valued on: their
  score, or their *Current rating*. The current rating is the enrolment rating
  moved by the results so far. It only prices players: it isn't shown, and the
  enrolment rating doesn't change.
- **Rating K-factor** (17) — how strongly results move the current rating. Only
  used with *Current rating*.
- **Opening value order** (*Rating, highest first*) — round 1 has no scores, so
  the first values follow rating or enrolment order. They price round 1's games
  and carry forward all season.
- **Revaluation** (*Once per round*) — values come from the previous round, and
  the season is scored again with them.
- **Top value** (200) / **Bottom value** (100) — what a win against the top and
  the bottom player is worth. Each is used by the methods that start from its
  end. The value ladder spans every enrolled player, not only those who have
  played.
- **Value step** (1) / **Players per rung** (1) — for the fixed-step methods:
  how much the value drops per rung, and how many players share a rung.
- **Multiply values by** (1) — scales every value. Changes the size of the
  numbers, not the standings.

**Rounding**

- **Round values to** (0 decimals) — whole numbers keep the ladder readable.
  *Don't round* keeps every decimal.

**Aalsmeer bonus** — off at the defaults.

- **Aalsmeer bonus** (0) — extra helpings of a player's own value in the
  opening rounds, dropping by one each round, so a strong player who loses
  early doesn't fall through the field.
- **Aalsmeer full-strength rounds** (0) — how many opening rounds keep the full
  bonus before it starts dropping. With 5 and 3: rounds 1–3 get five extra,
  then 4, 3, 2, 1, and nothing from round 8.

**Tiebreakers** — see [Tiebreakers](#tiebreakers).

---

## Manual

Nothing is paired for you: every board is built by hand on the Pairings tab.

### Pairing

- **Number of rounds** (*Unlimited*) — with a number set, no round can be added
  past it.

### Scoring

[Standard scoring](#standard-scoring).

---

## Round-robin

Everyone plays everyone. The whole schedule is generated at once as a FIDE
Berger table, so there is no round count to set: it follows from the field
(players − 1 rounds per leg for an even field, players for an odd one, where
each player sits out once with a pairing bye).

The schedule can be regenerated only while every round is still a draft.

### Pairing

- **Legs** (1) — how many times each pair meets. 1 is a single round-robin, 2
  the usual double.
- **Seeding** (*Rating, highest first*) — the order players are numbered in:
  rating, drawing of lots, or enrolment order. The schedule follows from the
  numbers.
- **Alternate colours each leg** (on) — even legs are played with the colours
  reversed. No effect with a single leg.

### Scoring

[Standard scoring](#standard-scoring).

---

## Team

---

## Shared settings

### Standard scoring

Used by Manual and Round-robin. Points are simply added up.

- **Game outcomes** — Win 1, Draw 0.5, Loss 0.
- **Bye types** — see below. Here a bye's value is points, so it is 0, 0.5 or 1.
  Defaults: pairing bye 1, club duty 0.5, personal 0, absent without notice 0.
- **Rank by** (*Points*) — what the standings are sorted on: points, TPR,
  Sonneborn-Berger, Buchholz or wins.
- **Tiebreakers** — see below.

### Bye types

The reasons a player can sit out a round, each with a **key**, a **label** and
the **points** it scores (Standard: points added; Keizer: a fraction of the
player's own value). Each type except the pairing bye gets a box on the
Pairings tab to drag players into; the pairing bye has its own seat under the
boards.

| Default key | Label | Recorded as |
|---|---|---|
| `pairing_bye` | Pairing bye | Present — given to the odd player out |
| `club_duty` | Club duty | Absent |
| `personal` | Personal (absent) | Absent — absence with notice |
| `no_show` | Absent without notice | Absent |

- Types can be added, relabelled and re-priced. A key is lowercase letters,
  digits and underscores, at most 20 characters.
- **Pairing bye** and **Personal** are used by the app itself (the engine's bye,
  member self-report and standing absence), so they can't be removed or renamed.
- A type that a round already records can't be removed or renamed either.
- Points can't go below 0.

### Tiebreakers

An ordered list: the first criterion that separates two tied players decides.
Default: Sonneborn-Berger, then wins, then direct encounter.

- **Points**, **Wins** — as they say.
- **TPR** — tournament performance rating (FIDE dp table).
- **Sonneborn-Berger** — the scores of the opponents a player beat, plus half
  those they drew.
- **Buchholz** — the sum of the opponents' scores (*Classic*).
- **Direct encounter** — the result between the tied players, applied only
  when at most *N* players are tied (2 by default).

### Standings display

**Columns** — which columns the public Standings page shows, in order.
Available: position, name, category, rating (current KNSB rating), start rating
(the rating the player enrolled with), games, wins, draws, losses, byes, points,
Sonneborn-Berger, Buchholz, TPR, colour balance, colour streak, Keizer score,
previous Keizer score, movement.

A tournament that never chose a list shows the default for its system:

- **Keizer** — position, name, category, games, Keizer score, points, wins,
  draws, losses, byes, colour balance, TPR.
- **Standard** — the same without the Keizer score.

Category, byes and both Keizer score columns hide themselves when no player has
a value, so an undivided field shows no category column. The enrolment rating
is shown beside the name unless a rating column is in the list.

The standings block on the admin Pairings tab always shows the default for the
system, whatever this list says.
