/**
 * The cards Home shows once AtlasVoice is set up (TTS-347): the numbers of
 * the last 7 days, what needs attention, the player, what is new and a way
 * to test the player on a phone.
 *
 * Each card reads its own route, so a slow or failing one never holds back
 * Home or the other cards; a card that cannot read its data stays out.
 */
import { __, sprintf } from '@wordpress/i18n';
import {
	Button,
	Card,
	CardBody,
	CardHeader,
	ExternalLink,
	Notice,
} from '@wordpress/components';
import { useState } from '@wordpress/element';
import qrcode from 'qrcode-generator';

import { request } from '../api';
import { useApp } from '../app-context';
import Slot, { getSlotFills } from '../extend/Slot';
import { safeLink } from '../help/topics';
import { Chip, Count } from '../shell/parts';
import { EnginePicture } from './engine-player';
import useRead from '../shell/use-read';
import { listeningTime, percentOf, Stat } from './InsightsReport';

/**
 * The numbers of the last 7 days, the same as Insights shows.
 *
 * @return {*} The strip, a line about counting, or nothing.
 */
export function HomeStats() {
	const { go } = useApp();
	const report = useRead(
		'tta/v1/report',
		( data ) => !! data && !! data.totals,
		{
			range: '7',
		}
	);

	if ( ! report ) {
		return null;
	}

	if ( ! report.counting ) {
		return (
			<div className="atlasvoice-section">
				<Notice
					status="info"
					isDismissible={ false }
					actions={ [
						{
							label: __( 'Turn on counting', 'text-to-audio' ),
							onClick: () => go( 'insights:tracking' ),
						},
					] }
				>
					{ __(
						'Plays are not counted, so Home has no numbers to show.',
						'text-to-audio'
					) }
				</Notice>
			</div>
		);
	}

	const { totals } = report;
	const number = ( value ) => ( Number( value ) || 0 ).toLocaleString();

	return (
		<section
			className="atlasvoice-stats atlasvoice-section"
			aria-label={ __( 'The last 7 days', 'text-to-audio' ) }
		>
			<Stat
				label={ __( 'Plays, last 7 days', 'text-to-audio' ) }
				value={ number( totals.plays ) }
			/>
			<Stat
				label={ __( 'Listening time', 'text-to-audio' ) }
				value={ listeningTime( totals.seconds ) }
			/>
			<Stat
				label={ __( 'Finished listening', 'text-to-audio' ) }
				value={ sprintf(
					/* translators: %d: a percentage. */
					__( '%d%%', 'text-to-audio' ),
					percentOf( totals.finished, totals.plays )
				) }
			/>
			<Stat
				label={ __( 'Listeners', 'text-to-audio' ) }
				value={ number( totals.listeners ) }
			/>
		</section>
	);
}

/**
 * What needs the owner, from the health checks; or that all is well.
 *
 * @return {*} The card, or nothing while it loads.
 */
export function AttentionCard() {
	const { go } = useApp();
	const health = useRead(
		'tta/v1/health',
		( data ) => !! data && Array.isArray( data.checks )
	);

	if ( ! health ) {
		return null;
	}

	const issues = health.checks.filter( ( check ) =>
		[ 'warn', 'error' ].includes( check.status )
	);

	return (
		<Card>
			<CardHeader>
				<h2 className="atlasvoice-card-title">
					{ issues.length
						? __( 'Needs your attention', 'text-to-audio' )
						: __( 'Everything is working', 'text-to-audio' ) }
				</h2>
				{ issues.length ? (
					<Count>{ issues.length }</Count>
				) : (
					<Chip tone="ok" dot>
						{ __( 'All good', 'text-to-audio' ) }
					</Chip>
				) }
			</CardHeader>
			{ issues.length ? (
				<ul className="atlasvoice-rows">
					{ issues.map( ( check ) => (
						<li className="atlasvoice-row" key={ check.id }>
							<div className="atlasvoice-issue">
								<div className="atlasvoice-issue-text">
									<b>{ check.title }</b>
									{ check.detail && (
										<span className="atlasvoice-weak">
											{ check.detail }
										</span>
									) }
								</div>
								{ check.route && (
									<Button
										variant="secondary"
										size="compact"
										label={ sprintf(
											/* translators: %s: the title of a health check. */
											__( 'Fix: %s', 'text-to-audio' ),
											check.title
										) }
										showTooltip={ false }
										onClick={ () => go( check.route ) }
									>
										{ __( 'Fix it', 'text-to-audio' ) }
									</Button>
								) }
							</div>
						</li>
					) ) }
				</ul>
			) : (
				<CardBody>
					<p className="atlasvoice-weak">
						{ __(
							'Every check of AtlasVoice on this site passed.',
							'text-to-audio'
						) }
					</p>
					<Button
						variant="link"
						onClick={ () => go( 'site:health' ) }
					>
						{ __( 'Open Health', 'text-to-audio' ) }
					</Button>
				</CardBody>
			) }
		</Card>
	);
}

/**
 * The player visitors get, with its saved look: the player of the saved
 * engine (the MP3 player for an engine that saves audio), not always the
 * Listen button. It reads the engine from Home's one summary, so Home still
 * asks the site for one thing.
 *
 * @param {Object} props
 * @param {Object} props.voice `voice` of the summary.
 * @return {*} The card, or nothing while it loads.
 */
export function PlayerCard( { voice = {} } ) {
	const { go } = useApp();
	const look = useRead(
		'tta/v1/look',
		( data ) => !! data && typeof data.background === 'string'
	);
	if ( ! look ) {
		return null;
	}
	const name = voice.engine || '';
	const player = {
		id: voice.player_id,
		stores_audio: !! voice.stores_audio,
		pro: !! voice.pro,
	};

	return (
		<Card>
			<CardHeader>
				<h2 className="atlasvoice-card-title">
					{ __( 'Your player', 'text-to-audio' ) }
				</h2>
				<Button
					variant="tertiary"
					size="compact"
					onClick={ () => go( 'player:look' ) }
				>
					{ __( 'Change look', 'text-to-audio' ) }
				</Button>
			</CardHeader>
			<CardBody>
				<EnginePicture
					look={ look }
					player={ player }
					name={ name }
					label={ __(
						'Your player with its saved look',
						'text-to-audio'
					) }
				/>
				{ name && (
					<p className="atlasvoice-weak">
						{ sprintf(
							/* translators: %s: name of the voice engine, for example AtlasVoice Cloud. */
							__(
								'Your player for %s. It follows the voice you chose in Voice.',
								'text-to-audio'
							),
							name
						) }
					</p>
				) }
			</CardBody>
		</Card>
	);
}

/**
 * Plays per day, when an extension (AtlasVoice Pro) draws it; otherwise
 * the card that was there before.
 *
 * @param {Object} props
 * @param {Object} props.summary The Home summary.
 * @param {*}      props.next    What shows when nothing fills the place.
 * @return {*} The card.
 */
export function TrendOrNext( { summary, next } ) {
	return getSlotFills( 'home.trend' ).length ? (
		<Slot name="home.trend" fillProps={ { summary } } />
	) : (
		next
	);
}

/**
 * What changed in AtlasVoice, from the site (atlasvoice_whats_new).
 *
 * @return {*} The card, or nothing without items.
 */
export function WhatsNew() {
	const { boot, go } = useApp();
	const items = Array.isArray( boot.whatsNew ) ? boot.whatsNew : [];
	if ( ! items.length ) {
		return null;
	}

	const changelog = safeLink( boot.changelogUrl );

	return (
		<Card>
			<CardHeader>
				<h2 className="atlasvoice-card-title">
					{ __( 'What’s new', 'text-to-audio' ) }
				</h2>
				{ changelog && (
					<ExternalLink href={ changelog }>
						{ __( 'Full changelog', 'text-to-audio' ) }
					</ExternalLink>
				) }
			</CardHeader>
			<ul className="atlasvoice-rows">
				{ items.map( ( item ) => (
					<li className="atlasvoice-row" key={ item.title }>
						<div className="atlasvoice-issue">
							<div className="atlasvoice-issue-text">
								<b>{ item.title }</b>
								{ item.help && (
									<span className="atlasvoice-weak">
										{ item.help }
									</span>
								) }
							</div>
							{ item.route && (
								<Button
									variant="secondary"
									size="compact"
									label={ sprintf(
										/* translators: %s: what is new. */
										__( 'Open: %s', 'text-to-audio' ),
										item.title
									) }
									showTooltip={ false }
									onClick={ () => go( item.route ) }
								>
									{ __( 'Open', 'text-to-audio' ) }
								</Button>
							) }
						</div>
					</li>
				) ) }
			</ul>
		</Card>
	);
}

/**
 * A QR code of a web address, as an image.
 *
 * @param {Object} props
 * @param {string} props.url The address.
 * @return {*} The image.
 */
function QrCode( { url } ) {
	const qr = qrcode( 0, 'M' );
	qr.addData( url );
	qr.make();

	return (
		<img
			className="atlasvoice-qr"
			src={ qr.createDataURL( 4, 8 ) }
			alt={ __(
				'QR code of the link to your newest post',
				'text-to-audio'
			) }
			width="180"
			height="180"
		/>
	);
}

/**
 * Hear the player on a phone: a QR code of the newest post. In staging only
 * admins see the player, so the code holds a private link that works for 24
 * hours (tta/v1/preview-link).
 *
 * @param {Object} props
 * @param {Object} props.summary The Home summary ({ live, links }).
 * @return {*} The card.
 */
export function PhoneTest( { summary } ) {
	const { boot, notify } = useApp();
	const [ link, setLink ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const [ failure, setFailure ] = useState( '' );
	const visitor = safeLink( summary?.links?.visitor );
	const url = summary?.live ? visitor : link;

	const makeLink = async () => {
		setBusy( true );
		setFailure( '' );
		try {
			const answer = await request( boot, 'tta/v1/preview-link', {
				method: 'POST',
			} );
			setLink( safeLink( answer && answer.url ) );
		} catch ( error ) {
			setFailure( error.message );
		}
		setBusy( false );
	};

	const copy = async () => {
		try {
			await window.navigator.clipboard.writeText( url );
			notify( __( 'Link copied.', 'text-to-audio' ) );
		} catch ( error ) {
			notify(
				__( 'The link could not be copied.', 'text-to-audio' ),
				'error'
			);
		}
	};

	return (
		<Card>
			<CardHeader>
				<h2 className="atlasvoice-card-title">
					{ __( 'Test on your phone', 'text-to-audio' ) }
				</h2>
			</CardHeader>
			<CardBody>
				<p className="atlasvoice-weak">
					{ summary?.live
						? __(
								'Scan the code with your phone to hear your newest post as visitors do.',
								'text-to-audio'
						  )
						: __(
								'Only you see the player while AtlasVoice is in staging. The code opens your newest post with a private link, so your phone shows the player too.',
								'text-to-audio'
						  ) }
				</p>
				{ failure && (
					<Notice status="error" isDismissible={ false }>
						{ sprintf(
							/* translators: %s: error message from the site. */
							__(
								'The link could not be made: %s',
								'text-to-audio'
							),
							failure
						) }
					</Notice>
				) }
				{ url ? (
					<div className="atlasvoice-qr-row">
						<QrCode url={ url } />
						<div>
							{ ! summary?.live && (
								<p className="atlasvoice-weak">
									{ __(
										'The link works for 24 hours. Visitors without it still see nothing.',
										'text-to-audio'
									) }
								</p>
							) }
							<Button variant="secondary" onClick={ copy }>
								{ __( 'Copy the link', 'text-to-audio' ) }
							</Button>
						</div>
					</div>
				) : (
					! summary?.live && (
						<Button
							variant="secondary"
							isBusy={ busy }
							disabled={ busy }
							accessibleWhenDisabled={ !! busy }
							onClick={ makeLink }
						>
							{ __( 'Show a QR code', 'text-to-audio' ) }
						</Button>
					)
				) }
			</CardBody>
		</Card>
	);
}
