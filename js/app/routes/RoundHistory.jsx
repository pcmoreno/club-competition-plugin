import { useState, useMemo } from '@wordpress/element';
import { useQuery } from '@tanstack/react-query';
import { api } from '../api/client';
import { Page } from '../layout/Page';
import { Link } from '../router/router';
import { useAuth } from '../auth/AuthContext';
import { Notice, YouTag, youRowClass, formatDate } from '../components/ui';
import { Square, resultToken } from '../components/game';
import { keys } from '../api/keys';

// MEMBER. Browse any played round: a round navigator + the round's games, with
// the standings as of that round (movers ▲/▼ vs the previous round) alongside.
// Backed by GET /seasons/{id}/rounds (navigator), GET /rounds/{id} (games +
// byes) and GET /seasons/{id}/standings?round={id} (the frozen snapshot).

// Name with category + elo inline, e.g. "Peter de Roode (A · 2121)". The name
// links to the player's season detail when a season + player_id are known.
function PlayerInline( { player, color, seasonId } ) {
	const cat = player?.category;
	const elo = player?.elo;
	const meta = [ cat, elo ? String( elo ) : null ]
		.filter( Boolean )
		.join( ' · ' );
	const name = player?.name ?? '—';
	const to =
		seasonId != null && player?.player_id != null
			? `/seasons/${ seasonId }/players/${ player.player_id }`
			: null;
	return (
		<span className="inline-flex items-center gap-2">
			<Square color={ color } />
			<span>
				{ to ? (
					<Link
						to={ to }
						className="text-ink no-underline hover:text-accent"
					>
						{ name }
					</Link>
				) : (
					name
				) }
				{ meta && (
					<span className="num ml-1 text-ink-3">({ meta })</span>
				) }
			</span>
		</span>
	);
}

export function RoundHistory( { seasonId } ) {
	const { playerId } = useAuth();
	const roundsQuery = useQuery( {
		queryKey: keys.rounds( seasonId ),
		queryFn: () => api.get( `seasons/${ seasonId }/rounds` ),
		enabled: seasonId !== null,
	} );

	// History is for played rounds only — a published/finalised round whose
	// results aren't in yet belongs on Pairings, not here.
	const rounds = useMemo(
		() =>
			( roundsQuery.data ?? [] )
				.filter( ( r ) => r.status === 'complete' )
				.sort( ( a, b ) => a.round_number - b.round_number ),
		[ roundsQuery.data ]
	);

	// What the user clicked, which may belong to a tournament they've since
	// switched away from.
	const [ picked, setPicked ] = useState( null );

	// Derived, not stored via an effect. An effect would leave one render where
	// `picked` still held the previous tournament's round id while `rounds` was
	// already the new tournament's — and the round query below runs in that same
	// render, so it would fetch that stale id and (usually straight from cache)
	// paint the previous tournament's games under the new tournament.
	const selectedId = rounds.some( ( r ) => r.id === picked )
		? picked
		: ( rounds[ rounds.length - 1 ]?.id ?? null );

	const roundQuery = useQuery( {
		queryKey: keys.round( selectedId ),
		queryFn: () => api.get( `rounds/${ selectedId }` ),
		enabled: selectedId !== null,
	} );

	if ( seasonId === null || roundsQuery.isLoading ) {
		return <Shell>{ <Notice>Loading…</Notice> }</Shell>;
	}
	if ( roundsQuery.isError ) {
		return (
			<Shell>
				<Notice>Couldn’t load rounds. Please try again.</Notice>
			</Shell>
		);
	}
	if ( rounds.length === 0 ) {
		return (
			<Shell>
				<Notice>No rounds have been played yet.</Notice>
			</Shell>
		);
	}

	const selected = rounds.find( ( r ) => r.id === selectedId ) ?? null;
	const index = rounds.findIndex( ( r ) => r.id === selectedId );

	return (
		<Shell
			nav={
				<RoundNavigator
					rounds={ rounds }
					selectedId={ selectedId }
					onSelect={ setPicked }
					onPrev={ () =>
						index > 0 && setPicked( rounds[ index - 1 ].id )
					}
					onNext={ () =>
						index < rounds.length - 1 &&
						setPicked( rounds[ index + 1 ].id )
					}
					canPrev={ index > 0 }
					canNext={ index < rounds.length - 1 }
				/>
			}
		>
			<div className="grid gap-6 lg:grid-cols-3">
				<div className="lg:col-span-2">
					{ roundQuery.isLoading && <Notice>Loading round…</Notice> }
					{ ( roundQuery.isError || ! roundQuery.data ) &&
						! roundQuery.isLoading && (
							<Notice>Couldn’t load this round.</Notice>
						) }
					{ roundQuery.data && (
						<GamesCard
							round={ selected }
							data={ roundQuery.data }
							meId={ playerId }
							seasonId={ seasonId }
						/>
					) }
				</div>
				<div className="print:hidden">
					<StandingsAfter
						round={ selected }
						seasonId={ seasonId }
						meId={ playerId }
					/>
				</div>
			</div>
		</Shell>
	);
}

function Shell( { children, nav } ) {
	return (
		<Page>
			<div className="mb-6 flex items-baseline justify-between gap-4">
				<h1 className="font-serif text-[38px] leading-[1.1]">
					Round history
				</h1>
				<button
					type="button"
					onClick={ () => window.print() }
					className="text-sm text-ink-3 hover:text-ink print:hidden"
				>
					Print
				</button>
			</div>
			{ nav }
			<div className="mt-6">{ children }</div>
		</Page>
	);
}

function RoundNavigator( {
	rounds,
	selectedId,
	onSelect,
	onPrev,
	onNext,
	canPrev,
	canNext,
} ) {
	const btn =
		'rounded border border-rule px-2.5 py-1 text-sm disabled:opacity-40';
	return (
		<div className="flex items-center gap-2 print:hidden">
			<button
				type="button"
				className={ btn }
				onClick={ onPrev }
				disabled={ ! canPrev }
			>
				← Prev
			</button>
			<div className="flex flex-1 flex-wrap gap-1">
				{ rounds.map( ( r ) => (
					<button
						key={ r.id }
						type="button"
						onClick={ () => onSelect( r.id ) }
						className={ [
							'num inline-flex h-7 w-7 items-center justify-center rounded text-sm',
							r.id === selectedId
								? 'bg-ink text-paper'
								: 'text-ink-3 hover:bg-surface-2',
						].join( ' ' ) }
					>
						{ r.round_number }
					</button>
				) ) }
			</div>
			<button
				type="button"
				className={ btn }
				onClick={ onNext }
				disabled={ ! canNext }
			>
				Next →
			</button>
		</div>
	);
}

function GamesCard( { round, data, meId, seasonId } ) {
	const { games = [], byes = [] } = data;
	const dateLabel = formatDate( round?.date );

	return (
		<div className="overflow-x-auto rounded border border-rule bg-surface shadow-sm">
			<div className="flex items-center justify-between gap-3 border-b border-rule px-5 py-3.5">
				<h2 className="font-serif text-xl">
					Round { round?.round_number } games
				</h2>
				{ dateLabel && (
					<span className="text-sm text-ink-3">{ dateLabel }</span>
				) }
			</div>

			<table className="w-full text-sm">
				<thead>
					<tr className="border-b border-rule text-left text-xs uppercase tracking-wide text-muted">
						<th className="w-10 px-4 py-2 font-medium">Bd</th>
						<th className="px-4 py-2 font-medium">White</th>
						<th className="w-20 px-4 py-2 text-center font-medium">
							Result
						</th>
						<th className="px-4 py-2 font-medium">Black</th>
					</tr>
				</thead>
				<tbody>
					{ games.map( ( g ) => {
						const whiteIsMe =
							meId !== null && g.white?.player_id === meId;
						const blackIsMe =
							meId !== null && g.black?.player_id === meId;
						return (
							<tr
								key={ g.id }
								className={ [
									'border-b border-rule-soft',
									whiteIsMe || blackIsMe ? youRowClass : '',
								].join( ' ' ) }
							>
								<td className="num px-4 py-2.5 text-ink-3">
									{ g.board ?? '' }
								</td>
								<td className="px-4 py-2.5">
									<PlayerInline
										player={ g.white }
										color="white"
										seasonId={ seasonId }
									/>
									{ whiteIsMe && <YouTag /> }
								</td>
								<td className="num px-4 py-2.5 text-center font-mono text-ink">
									{ resultToken( g.result ) }
								</td>
								<td className="px-4 py-2.5">
									<PlayerInline
										player={ g.black }
										color="black"
										seasonId={ seasonId }
									/>
									{ blackIsMe && <YouTag /> }
								</td>
							</tr>
						);
					} ) }
				</tbody>
			</table>

			{ byes.length > 0 && (
				<div className="border-t border-rule px-5 py-3 text-sm text-ink-3">
					<span className="font-medium text-ink-2">Bye:</span>{ ' ' }
					{ byes.map( ( b ) => b.name ?? '—' ).join( ', ' ) }
				</div>
			) }
		</div>
	);
}

// Rank change vs the previous round: ▲ up (good), ▼ down, = unchanged. Null
// (first round / new entrant) renders nothing.
function Mover( { delta } ) {
	if ( delta === null || delta === undefined ) {
		return null;
	}
	if ( delta === 0 ) {
		return <span className="text-xs text-draw">=</span>;
	}
	const up = delta > 0;
	return (
		<span className={ `text-xs ${ up ? 'text-win' : 'text-loss' }` }>
			{ up ? '▲' : '▼' }
			{ Math.abs( delta ) }
		</span>
	);
}

// The frozen standings snapshot for the selected round, with movers (▲/▼)
// diffed against the previous round's snapshot.
function StandingsAfter( { round, seasonId, meId } ) {
	const { data, isLoading, isError } = useQuery( {
		// Same endpoint the admin pairings tab reads, so it must be the same
		// key: it used to be ['round-standings', …], which the ['standings']
		// prefix invalidation deliberately doesn't match, so this panel served a
		// stale snapshot after a round was completed.
		queryKey: keys.standings( seasonId, round?.id ),
		queryFn: () =>
			api.get( `seasons/${ seasonId }/standings`, {
				params: { round: round.id },
			} ),
		enabled: seasonId !== null && Boolean( round?.id ),
	} );

	const rows = data?.standings ?? [];
	// Point-ranked seasons have no Keizer score — hide the Score column.
	const hasScore = rows.some( ( r ) => r.keizer_score != null );

	let body;
	if ( isLoading ) {
		body = <div className="p-5 text-sm text-ink-3">Loading…</div>;
	} else if ( isError ) {
		body = (
			<div className="p-5 text-sm text-ink-3">
				Couldn’t load standings.
			</div>
		);
	} else if ( rows.length === 0 ) {
		body = (
			<div className="p-5 text-sm text-ink-3">
				No standings snapshot for this round yet.
			</div>
		);
	} else {
		body = (
			<table className="w-full text-sm">
				<thead>
					<tr className="border-b border-rule text-left text-xs uppercase tracking-wide text-muted">
						<th className="w-10 px-4 py-2 text-center font-medium">
							#
						</th>
						<th className="px-4 py-2 font-medium">Player</th>
						<th className="w-12 px-2 py-2 text-center font-medium">
							±
						</th>
						{ hasScore && (
							<th className="w-16 px-4 py-2 text-center font-medium">
								Score
							</th>
						) }
						<th className="w-12 px-4 py-2 text-center font-medium">
							Pts
						</th>
					</tr>
				</thead>
				<tbody>
					{ rows.map( ( r ) => {
						const isMe = meId !== null && r.player_id === meId;
						return (
							<tr
								key={ r.season_player_id }
								className={ [
									'border-b border-rule-soft',
									isMe ? youRowClass : '',
								].join( ' ' ) }
							>
								<td className="num px-4 py-2 text-center text-ink-3">
									{ r.position }
								</td>
								<td className="px-4 py-2">
									{ r.player_id ? (
										<Link
											to={ `/seasons/${ seasonId }/players/${ r.player_id }` }
											className="text-ink no-underline hover:text-accent"
										>
											{ r.name ?? '—' }
										</Link>
									) : (
										( r.name ?? '—' )
									) }
									{ isMe && <YouTag /> }
								</td>
								<td className="num px-2 py-2 text-center">
									<Mover delta={ r.rank_delta } />
								</td>
								{ hasScore && (
									<td className="num px-4 py-2 text-center font-mono text-ink">
										{ r.keizer_score ?? '—' }
									</td>
								) }
								<td className="num px-4 py-2 text-center font-mono text-ink-3">
									{ Number( r.points ).toFixed( 1 ) }
								</td>
							</tr>
						);
					} ) }
				</tbody>
			</table>
		);
	}

	return (
		<div className="overflow-x-auto rounded border border-rule bg-surface shadow-sm">
			<div className="border-b border-rule px-5 py-3.5">
				<h2 className="font-serif text-xl">
					Standings after Round { round?.round_number }
				</h2>
			</div>
			{ body }
		</div>
	);
}
