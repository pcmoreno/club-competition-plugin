<?php

declare(strict_types=1);

namespace SCS\Exception;

// An odd field under a manual bye: the admin must name the bye before the round can be paired.
class ByeRequiredException extends ConflictException
{
    /** @param list<array{season_player_id:int,name:string,rating:int,byes:int}> $candidates */
    public function __construct(public readonly array $candidates)
    {
        parent::__construct('An odd number of players is present and the pairing bye is chosen by hand.');
    }
}
