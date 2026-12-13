import { useState } from '@wordpress/element';
import { Link } from '../router/router';
import { YouTag, youRowClass } from './ui';
import { pieceForRank } from './game';

const signed = ( n ) => ( n > 0 ? `+${ n }` : `${ n }` );
const decimal = ( n, places ) =>
	Number.isFinite( Number( n ) ) ? Number( n ).toFixed( places ) : '—';
// Half points read as 1.0 / 0.5; anything finer (a 0.25 bye) keeps two places.
const points = ( n ) =>
	decimal( n, Number.isInteger( Number( n ) * 2 ) ? 1 : 2 );

// Every column the display settings can pick, keyed by its StandingsColumn
// value. `sort` names the row field it sorts on (none for the name), `dir` the
// first direction a click sorts in, and `hideEmpty` drops a column that carries
// no data for this season, e.g. Category in an undivided field.
const COLUMNS = {
	position: { label: 'Rank', sort: 'rank', dir: 'asc', width: 'w-16' },
	name: { label: 'Player' },
	category: {
		label: 'Cat',
		hideEmpty: ( r ) => r.category != null && r.category !== '',
		cell: ( r ) => r.category ?? '—',
		className: 'whitespace-nowrap text-ink-3',
	},
	rating: { label: 'Rating', sort: 'rating', dir: 'desc', mono: true },
	start_rating: { label: 'Start', sort: 'elo', dir: 'desc', mono: true },
	games: { label: 'Games', sort: 'games', dir: 'desc', mono: true },
	keizer_score: {
		label: 'Score',
		sort: 'keizer_score',
		dir: 'desc',
		mono: true,
		strong: true,
		hideEmpty: ( r ) => r.keizer_score != null,
	},
	keizer_score_previous: {
		label: 'Prev',
		sort: 'keizer_score_previous',
		dir: 'desc',
		mono: true,
		hideEmpty: ( r ) => r.keizer_score_previous != null,
	},
	points: {
		label: 'Pts',
		sort: 'classical_points',
		dir: 'desc',
		mono: true,
		strong: true,
		cell: ( r ) => points( r.classical_points ),
	},
	wins: { label: 'W', sort: 'wins', dir: 'desc', mono: true },
	draws: { label: 'D', sort: 'draws', dir: 'desc', mono: true },
	losses: { label: 'L', sort: 'losses', dir: 'desc', mono: true },
	byes: {
		label: 'Byes',
		sort: 'byes',
		dir: 'desc',
		mono: true,
		hideEmpty: ( r ) => ( r.byes ?? 0 ) > 0,
	},
	sonneborn_berger: {
		label: 'SB',
		sort: 'sonneborn_berger',
		dir: 'desc',
		mono: true,
		cell: ( r ) => decimal( r.sonneborn_berger, 2 ),
	},
	buchholz: {
		label: 'Buch',
		sort: 'buchholz',
		dir: 'desc',
		mono: true,
		cell: ( r ) => decimal( r.buchholz, 1 ),
	},
	performance_rating: { label: 'TPR', sort: 'tpr', dir: 'desc', mono: true },
	color_balance: {
		label: 'Color',
		sort: 'color_balance',
		dir: 'desc',
		mono: true,
		cell: ( r ) =>
			Number.isFinite( r.color_balance )
				? signed( r.color_balance )
				: '—',
	},
	color_streak: {
		label: 'Streak',
		sort: 'color_streak',
		dir: 'desc',
		mono: true,
		cell: ( r ) => {
			const n = r.color_streak ?? 0;
			if ( n === 0 ) {
				return '—';
			}
			return `${ Math.abs( n ) }${ n > 0 ? 'W' : 'B' }`;
		},
	},
	rank_delta: {
		label: 'Move',
		sort: 'rank_delta',
		dir: 'desc',
		mono: true,
		cell: ( r ) => {
			if ( r.rank_delta == null || r.rank_delta === 0 ) {
				return '—';
			}
			return r.rank_delta > 0
				? `▲${ r.rank_delta }`
				: `▼${ -r.rank_delta }`;
		},
	},
};

// One standings table, its columns and their order taken from `columns` (the
// tournament's display settings). Mount it with a `key` per season so a sort
// doesn't carry over to another tournament.
export function StandingsTable( {
	rows: unsorted,
	columns,
	total,
	seasonId,
	playerId = null,
	linkPlayers = true,
} ) {
	const [ sort, setSort ] = useState( { key: 'rank', dir: 'asc' } );

	const rows = [ ...unsorted ].sort( ( a, b ) => {
		const av = a[ sort.key ] ?? 0;
		const bv = b[ sort.key ] ?? 0;
		return sort.dir === 'asc' ? av - bv : bv - av;
	} );

	const onSort = ( col ) =>
		setSort( ( s ) =>
			s.key === col.sort
				? { key: col.sort, dir: s.dir === 'asc' ? 'desc' : 'asc' }
				: { key: col.sort, dir: col.dir }
		);

	const shown = columns
		.filter( ( key ) => COLUMNS[ key ] )
		.filter(
			( key ) =>
				! COLUMNS[ key ].hideEmpty ||
				rows.some( COLUMNS[ key ].hideEmpty )
		);
	// The enrolment rating sits beside the name unless a rating has its own column.
	const ratingBesideName =
		! shown.includes( 'rating' ) && ! shown.includes( 'start_rating' );

	return (
		<div className="overflow-x-auto rounded border border-rule bg-surface shadow-sm">
			<table className="w-full text-sm">
				<thead>
					<tr className="border-b border-rule text-left text-xs uppercase tracking-wide text-muted">
						{ shown.map( ( key ) => {
							const col = COLUMNS[ key ];
							return col.sort ? (
								<SortTh
									key={ key }
									col={ col }
									sort={ sort }
									onSort={ onSort }
									className={ col.width ?? '' }
								/>
							) : (
								<th
									key={ key }
									className="px-4 py-2 font-medium"
								>
									{ col.label }
								</th>
							);
						} ) }
					</tr>
				</thead>
				<tbody>
					{ rows.map( ( r ) => {
						const isMe =
							playerId !== null && r.player_id === playerId;
						return (
							<tr
								key={ r.season_player_id }
								className={ [
									'border-b border-rule-soft',
									isMe ? youRowClass : '',
								].join( ' ' ) }
							>
								{ shown.map( ( key ) =>
									key === 'name' ? (
										<td key={ key } className="px-4 py-2.5">
											<span className="mr-2 text-base text-ink-2">
												{ pieceForRank(
													r.rank,
													total
												) }
											</span>
											{ linkPlayers && r.player_id ? (
												<Link
													to={ `/seasons/${ seasonId }/players/${ r.player_id }` }
													className="text-ink no-underline hover:text-accent"
												>
													{ r.name ?? '—' }
												</Link>
											) : (
												<span className="text-ink">
													{ r.name ?? '—' }
												</span>
											) }
											{ isMe && <YouTag /> }
											{ ratingBesideName && r.elo ? (
												<span className="num ml-2 text-xs text-muted">
													{ r.elo }
												</span>
											) : null }
										</td>
									) : (
										<Cell
											key={ key }
											col={ COLUMNS[ key ] }
											row={ r }
										/>
									)
								) }
							</tr>
						);
					} ) }
				</tbody>
			</table>
		</div>
	);
}

function Cell( { col, row } ) {
	const value = col.cell ? col.cell( row ) : ( row[ col.sort ] ?? '—' );
	const tone = col.className ?? ( col.strong ? 'text-ink' : 'text-ink-3' );
	return (
		<td
			className={ `px-4 py-2.5 ${
				col.mono ? 'num font-mono' : ''
			} ${ tone }` }
		>
			{ value }
		</td>
	);
}

function SortTh( { col, sort, onSort, className = '' } ) {
	const active = sort.key === col.sort;
	return (
		<th className={ `px-4 py-2 font-medium ${ className }` }>
			<button
				type="button"
				onClick={ () => onSort( col ) }
				className="inline-flex items-center gap-1 uppercase tracking-wide text-muted hover:text-ink"
			>
				{ col.label }
				{ active && <span>{ sort.dir === 'asc' ? '▲' : '▼' }</span> }
			</button>
		</th>
	);
}
