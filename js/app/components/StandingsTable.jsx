import { useState } from '@wordpress/element';
import { Link } from '../router/router';
import { YouTag, youRowClass } from './ui';
import { pieceForRank } from './game';

const signed = ( n ) => ( n > 0 ? `+${ n }` : `${ n }` );
const decimal = ( n, places ) =>
	Number.isFinite( Number( n ) ) ? Number( n ).toFixed( places ) : '—';

// Every column the display settings can pick, keyed by its StandingsColumn
// value, which is also the row field it reads. `dir` makes it sortable and is
// the first direction a click sorts in; `hideEmpty` drops a column that carries
// no data for this season, e.g. Category in an undivided field; `cell` formats
// the value.
const COLUMNS = {
	position: { label: 'Rank', dir: 'asc', width: 'w-16' },
	name: { label: 'Player', left: true },
	category: {
		label: 'Cat',
		left: true,
		hideEmpty: ( v ) => v != null && v !== '',
		className: 'whitespace-nowrap text-ink-3',
	},
	rating: { label: 'KNSB Rating', dir: 'desc', mono: true },
	start_rating: { label: 'Rating', dir: 'desc', mono: true },
	games: { label: 'Games', dir: 'desc', mono: true },
	keizer_score: {
		label: 'Score',
		dir: 'desc',
		mono: true,
		strong: true,
		hideEmpty: ( v ) => v != null,
	},
	keizer_score_previous: {
		label: 'Prev',
		dir: 'desc',
		mono: true,
		hideEmpty: ( v ) => v != null,
	},
	points: {
		label: 'Pts',
		dir: 'desc',
		mono: true,
		strong: true,
		cell: ( v ) => decimal( v, 1 ),
	},
	wins: { label: 'W', dir: 'desc', mono: true },
	draws: { label: 'D', dir: 'desc', mono: true },
	losses: { label: 'L', dir: 'desc', mono: true },
	byes: {
		label: 'Byes',
		dir: 'desc',
		mono: true,
		hideEmpty: ( v ) => ( v ?? 0 ) > 0,
	},
	sonneborn_berger: {
		label: 'SB',
		dir: 'desc',
		mono: true,
		cell: ( v ) => decimal( v, 2 ),
	},
	buchholz: {
		label: 'Buch',
		dir: 'desc',
		mono: true,
		cell: ( v ) => decimal( v, 1 ),
	},
	performance_rating: { label: 'TPR', dir: 'desc', mono: true },
	color_balance: {
		label: 'Color',
		dir: 'desc',
		mono: true,
		cell: ( v ) => ( Number.isFinite( v ) ? signed( v ) : '—' ),
	},
	color_streak: {
		label: 'Streak',
		dir: 'desc',
		mono: true,
		cell: ( v ) => ( v ? `${ Math.abs( v ) }${ v > 0 ? 'W' : 'B' }` : '—' ),
	},
	rank_delta: {
		label: 'Move',
		dir: 'desc',
		mono: true,
		cell: ( v ) => {
			if ( ! v ) {
				return '—';
			}
			return v > 0 ? `▲${ v }` : `▼${ -v }`;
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
	const [ sort, setSort ] = useState( { key: 'position', dir: 'asc' } );

	const rows = [ ...unsorted ].sort( ( a, b ) => {
		const av = a[ sort.key ] ?? 0;
		const bv = b[ sort.key ] ?? 0;
		return sort.dir === 'asc' ? av - bv : bv - av;
	} );

	const onSort = ( key ) =>
		setSort( ( s ) =>
			s.key === key
				? { key, dir: s.dir === 'asc' ? 'desc' : 'asc' }
				: { key, dir: COLUMNS[ key ].dir }
		);

	const shown = columns
		.filter( ( key ) => COLUMNS[ key ] )
		.filter(
			( key ) =>
				! COLUMNS[ key ].hideEmpty ||
				rows.some( ( r ) => COLUMNS[ key ].hideEmpty( r[ key ] ) )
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
							return col.dir ? (
								<SortTh
									key={ key }
									colKey={ key }
									col={ col }
									sort={ sort }
									onSort={ onSort }
									className={ `text-center ${ col.width ?? '' }` }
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
													r.position,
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
											{ ratingBesideName &&
											r.start_rating ? (
												<span className="num ml-2 text-xs text-muted">
													{ r.start_rating }
												</span>
											) : null }
										</td>
									) : (
										<Cell
											key={ key }
											col={ COLUMNS[ key ] }
											value={ r[ key ] }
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

function Cell( { col, value } ) {
	const shown = col.cell ? col.cell( value ) : ( value ?? '—' );
	const tone = col.className ?? ( col.strong ? 'text-ink' : 'text-ink-3' );
	return (
		<td
			className={ `px-4 py-2.5 ${ col.left ? '' : 'text-center' } ${
				col.mono ? 'num font-mono' : ''
			} ${ tone }` }
		>
			{ shown }
		</td>
	);
}

function SortTh( { colKey, col, sort, onSort, className = '' } ) {
	const active = sort.key === colKey;
	return (
		<th className={ `px-4 py-2 font-medium ${ className }` }>
			<button
				type="button"
				onClick={ () => onSort( colKey ) }
				className="inline-flex items-center gap-1 uppercase tracking-wide text-muted hover:text-ink"
			>
				{ col.label }
				{ active && <span>{ sort.dir === 'asc' ? '▲' : '▼' }</span> }
			</button>
		</th>
	);
}
