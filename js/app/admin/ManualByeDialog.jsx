import { useState, useId } from '@wordpress/element';
import { Dialog } from '../components/Dialog';
import { primaryBtn, ghostBtn, errorMessage } from './tournamentShared';

// ADMIN. Asked when Generate meets an odd field under a manual bye. The
// candidates arrive sorted by the server: fewest pairing byes, then lowest
// enrolment rating.
export function ManualByeDialog( {
	candidates,
	busy,
	error,
	onChoose,
	onClose,
} ) {
	const [ chosen, setChosen ] = useState( null );
	const name = useId();

	const submit = ( e ) => {
		e.preventDefault();
		if ( chosen !== null ) {
			onChoose( chosen );
		}
	};

	return (
		<Dialog
			title="Odd number of players"
			description="Choose the player to bye."
			size="sm"
			scroll
			busy={ busy }
			onClose={ onClose }
			onSubmit={ submit }
		>
			<table className="mt-4 w-full text-sm">
				<thead>
					<tr className="text-xs uppercase tracking-wide text-muted">
						<th
							className="py-1 text-left font-normal"
							colSpan={ 2 }
						>
							Player
						</th>
						<th className="py-1 text-center font-normal">Rating</th>
						<th className="py-1 text-center font-normal">Byes</th>
					</tr>
				</thead>
				<tbody>
					{ candidates.map( ( c ) => {
						const id = `${ name }-${ c.season_player_id }`;
						return (
							<tr
								key={ c.season_player_id }
								className="border-t border-rule"
							>
								<td className="w-6 py-1.5">
									<input
										id={ id }
										type="radio"
										name={ name }
										checked={
											chosen === c.season_player_id
										}
										onChange={ () =>
											setChosen( c.season_player_id )
										}
									/>
								</td>
								<td className="py-1.5">
									<label htmlFor={ id }>{ c.name }</label>
								</td>
								<td className="py-1.5 text-center font-mono">
									{ c.rating }
								</td>
								<td className="py-1.5 text-center font-mono">
									{ c.byes }
								</td>
							</tr>
						);
					} ) }
				</tbody>
			</table>

			{ error && (
				<p className="mt-3 text-sm text-loss">
					{ errorMessage( error ) }
				</p>
			) }

			<div className="mt-6 flex justify-end gap-2">
				<button
					type="button"
					className={ ghostBtn }
					onClick={ onClose }
					disabled={ busy }
				>
					Cancel
				</button>
				<button
					type="submit"
					className={ primaryBtn }
					disabled={ busy || chosen === null }
				>
					{ busy ? 'Pairing…' : 'Bye and pair' }
				</button>
			</div>
		</Dialog>
	);
}
