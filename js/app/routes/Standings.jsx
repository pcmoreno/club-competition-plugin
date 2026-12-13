import { useState, useEffect } from '@wordpress/element';
import { useQuery } from '@tanstack/react-query';
import { api } from '../api/client';
import { Page } from '../layout/Page';
import { useAuth } from '../auth/AuthContext';
import { Notice } from '../components/ui';
import { StandingsTable } from '../components/StandingsTable';
import { keys } from '../api/keys';

// PUBLIC. Pieces-ladder standings for the selected tournament, read from the
// latest frozen StandingsSnapshot (no live compute). The piece reflects the
// engine's default ranking (Keizer score) and stays attached to the player
// even when the table is re-sorted by another column — sort is a temporary
// view, the piece always shows true standing. Δrank/Movers need a prior
// snapshot and are omitted until the scoring engine produces per-round ones.

export function Standings( { seasonId } ) {
	const { playerId } = useAuth();
	const [ category, setCategory ] = useState( 'Overall' );

	// The category is a per-season view; reset it when the selected tournament
	// changes. The table's sort resets with its key.
	useEffect( () => {
		setCategory( 'Overall' );
	}, [ seasonId ] );

	const { data, isLoading, isError } = useQuery( {
		queryKey: keys.standings( seasonId ),
		queryFn: () => api.get( `seasons/${ seasonId }/standings` ),
		enabled: seasonId !== null,
	} );

	if ( seasonId === null || isLoading ) {
		return (
			<Wrap>
				<Notice>Loading…</Notice>
			</Wrap>
		);
	}
	if ( isError || ! data ) {
		return (
			<Wrap>
				<Notice>Couldn’t load standings. Please try again.</Notice>
			</Wrap>
		);
	}
	const all = data.standings ?? [];
	if ( all.length === 0 ) {
		return (
			<Wrap>
				<Notice>
					No standings yet — they appear once the first round is
					complete.
				</Notice>
			</Wrap>
		);
	}

	const total = all.length;
	const categories = [
		'Overall',
		...[
			...new Set( all.map( ( r ) => r.category ).filter( Boolean ) ),
		].sort(),
	];

	const rows = all.filter(
		( r ) => category === 'Overall' || r.category === category
	);

	return (
		<Wrap
			rounds={ data.completed_rounds }
			categories={ categories }
			category={ category }
			onCategory={ setCategory }
		>
			<StandingsTable
				key={ seasonId }
				rows={ rows }
				columns={ data.columns }
				total={ total }
				seasonId={ seasonId }
				playerId={ playerId }
			/>
		</Wrap>
	);
}

function Wrap( { children, rounds, categories, category, onCategory } ) {
	const title =
		rounds > 0
			? `Standings (after ${ rounds } ${
					rounds === 1 ? 'round' : 'rounds'
				})`
			: 'Standings';
	return (
		<Page>
			<div className="mb-6 flex flex-wrap items-center justify-between gap-4">
				<h1 className="font-serif text-[38px] leading-[1.1]">
					{ title }
				</h1>
				<div className="flex flex-wrap items-center gap-3">
					{ categories && categories.length > 2 && (
						<div className="flex flex-wrap gap-1 print:hidden">
							{ categories.map( ( c ) => (
								<button
									key={ c }
									type="button"
									onClick={ () => onCategory( c ) }
									className={ [
										'rounded-full border px-3 py-1 text-sm',
										c === category
											? 'border-accent bg-accent-soft text-accent-2'
											: 'border-rule text-ink-3 hover:text-ink',
									].join( ' ' ) }
								>
									{ c }
								</button>
							) ) }
						</div>
					) }
					<button
						type="button"
						onClick={ () => window.print() }
						className="text-sm text-ink-3 hover:text-ink print:hidden"
					>
						Print
					</button>
				</div>
			</div>
			{ children }
		</Page>
	);
}
