<?php

declare(strict_types=1);

namespace SCS\Entity\Enum;

/**
 * Who sits out when an odd number of players turn up.
 *
 * The rule chosen here only breaks a tie: the bye is restricted first to
 * whoever has taken fewest pairing byes, which isn't configurable and is what
 * stops the same regular losing an evening twice while others never do. Fewest
 * is counted among the players present, from the last completed round's
 * standings — so a round paired before its predecessor is completed cannot see
 * that predecessor's bye.
 *
 * Random is Sevilla's default for ladder systems. It is drawn afresh each time
 * a round is generated, and skips the top of the ranking set by
 * `byeProtectedTop` (Sevilla's "Avoid pairing allocated bye for top").
 *
 * Manual is the club's: the organiser names the bye when Generate meets an odd
 * field, from everyone left to pair (KeizerPairing::manualBye), so the fewest-byes
 * rule does not bind it. The engine never sees that player.
 *
 * The unimplemented entries are not really alternative *choices*: three of them
 * are different mechanics, where the bye falls out of the pairing rather than
 * being picked beforehand, and a pairing number is a round-robin idea with no
 * meaning in a ladder.
 */
enum PairingByeChoice: string
{
    case Random             = 'random';
    case LowestRanked       = 'lowest_ranked';
    case DuringPairing      = 'during_pairing';
    case Remainder          = 'remainder';
    case LowestRankedColour = 'lowest_ranked_with_color';
    case Manual             = 'manual';
    case LowestRating       = 'lowest_rating';
    case PairingNumber      = 'pairing_number';

    public function label(): string
    {
        return match ($this) {
            self::Random             => 'At random',
            self::LowestRanked       => 'Lowest ranked of those eligible',
            self::DuringPairing      => 'Whoever is left as the pairing runs',
            self::Remainder          => 'The remainder after pairing',
            self::LowestRankedColour => 'Lowest ranked, taking colour into account',
            self::Manual             => 'Chosen by the organiser',
            self::LowestRating       => 'Lowest rated of those eligible',
            self::PairingNumber      => 'By pairing number',
        };
    }

    public function isImplemented(): bool
    {
        return $this === self::Random || $this === self::LowestRanked || $this === self::Manual;
    }
}
