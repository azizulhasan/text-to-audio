/**
 * Setup: the first-run steps, top to bottom.
 *
 * Hear it, choose where the player appears, the voice, the look, then check
 * a real post and go live. Without Pro, "Hear the difference" follows the
 * voice: the Pro voices, played on the public demo page. Each step saves through the service of its own
 * screen when Continue is pressed (tta/v1/where, tta/v1/look,
 * tta/v1/tracking), so the wizard stores nothing of its own; the last step
 * ends the setup (tta/v1/setup/finish, TTA\Setup\Wizard).
 *
 * "Hear it" reads the newest post with the voice built into the browser:
 * nothing is sent anywhere.
 *
 * An extension (AtlasVoice Pro) adds a step with the `atlasvoice_setup_steps`
 * filter in PHP, names it with the `atlasvoice.setupStepNames` filter and
 * fills the slot "setup.step.<id>" with its part. The part gets:
 *   - `setup`: where the setup stands;
 *   - `onSave( fn )`: `fn` runs when Continue is pressed; a rejected promise
 *     keeps the step open and shows its message;
 *   - `setBlocked( text )`: why Continue cannot be pressed yet, or ''.
 */
import { applyFilters } from '@wordpress/hooks';
import { __, sprintf } from '@wordpress/i18n';
import {
	Button,
	Card,
	CardBody,
	CardHeader,
	CheckboxControl,
	ExternalLink,
	Notice,
	RadioControl,
	Spinner,
	ToggleControl,
} from '@wordpress/components';
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';

import { request } from '../api';
import { useApp } from '../app-context';
import Slot, { getSlotFills } from '../extend/Slot';
import useSettingsForm from '../hooks/use-settings-form';
import {
	AppIcon,
	Chip,
	Facts,
	Pane,
	ProBadge,
	ProNote,
	Scroll,
} from '../shell/parts';
import Tiles from '../shell/Tiles';
import { MODE_LIVE, MODE_STAGING } from '../shell/use-mode-switch';
import { SHAPES, shapeOf, stylePresets } from './PlayerLook';
import { rememberProSource } from '../util/pro-source';
import { setHelpPlace } from '../help/place';
import { OneContentType } from './ContentWhere';
import { safeWebLink } from './home-words';
import { VoiceAndConnection } from './VoiceVoice';
import { engineWords } from './VoiceChoice';
import useRead from '../shell/use-read';
import { EnginePicture, playerKind } from './engine-player';

const ROUTE = 'tta/v1/setup';

/** The steps this screen draws itself. */
const BUILT_IN = [ 'hear', 'where', 'voice', 'compare', 'look', 'live' ];

/** The route of the voice choice, the one Voice › Voice saves to. */
const CHOICE = 'tta/v1/voice';

/**
 * The names of the steps: the built-in ones, and those an extension named.
 *
 * @return {Object} Step id => name.
 */
export function stepNames() {
	const names = {
		hear: __( 'Hear it', 'text-to-audio' ),
		where: __( 'Where', 'text-to-audio' ),
		voice: __( 'Voice', 'text-to-audio' ),
		compare: __( 'Hear the difference', 'text-to-audio' ),
		look: __( 'Look', 'text-to-audio' ),
		live: __( 'Check and go live', 'text-to-audio' ),
		done: __( 'Done', 'text-to-audio' ),
	};
	const all = applyFilters( 'atlasvoice.setupStepNames', { ...names } );

	// A filter that returns something else than a map is ignored.
	return all && typeof all === 'object' ? { ...all, ...names } : names;
}

/**
 * The heading of an extension's step, when it wants one other than the
 * step's name in the list: `{ id: { title, description } }`, from the
 * `atlasvoice.setupStepHeads` filter.
 *
 * @return {Object} Step id => { title, description }.
 */
export function stepHeads() {
	const heads = applyFilters( 'atlasvoice.setupStepHeads', {} );

	return heads && typeof heads === 'object' ? heads : {};
}

/**
 * The steps this screen can show: the built-in ones and those an extension
 * brought a part for. A step nobody draws is left out.
 *
 * Without Pro, "Hear the difference" follows the voice step. It saves
 * nothing, so the site's own list (and `wp atlasvoice setup`) leaves it out.
 *
 * @param {string[]} steps   Step ids from the site.
 * @param {boolean}  compare Add "Hear the difference" after the voice.
 * @return {string[]} The ids to show, in order.
 */
export function shownSteps( steps, compare = false ) {
	const shown = ( Array.isArray( steps ) ? steps : [] ).filter(
		( id ) =>
			BUILT_IN.includes( id ) ||
			getSlotFills( 'setup.step.' + id ).length > 0
	);
	const voice = shown.indexOf( 'voice' );
	if ( compare && voice > -1 && ! shown.includes( 'compare' ) ) {
		shown.splice( voice + 1, 0, 'compare' );
	}

	return shown;
}

/**
 * The heading of a step.
 *
 * @param {Object} props
 * @param {number} props.number      Which step, from 1.
 * @param {number} props.of          How many steps.
 * @param {string} props.title       What the step asks.
 * @param {string} props.description One line under it.
 * @return {*} The heading.
 */
function StepHead( { number, of, title, description } ) {
	return (
		<div className="atlasvoice-stephead">
			<p className="atlasvoice-weak">
				{ sprintf(
					/* translators: 1: step number, 2: number of steps. */
					__( 'Step %1$d of %2$d', 'text-to-audio' ),
					number,
					of
				) }
			</p>
			<h2>{ title }</h2>
			{ description && (
				<p className="atlasvoice-weak">{ description }</p>
			) }
		</div>
	);
}

/**
 * Step: hear the newest post, read by the browser's own voice.
 *
 * @param {Object} props
 * @param {Object} props.sample { title, text, language } or null.
 * @param {string} props.voice  The voice in use on the site.
 * @return {*} The step.
 */
function Hear( { sample, voice } ) {
	const [ state, setState ] = useState( 'idle' );
	const speech =
		typeof window !== 'undefined' && window.speechSynthesis
			? window.speechSynthesis
			: null;

	// Leaving the step stops the voice.
	useEffect( () => () => speech && speech.cancel(), [ speech ] );

	if ( ! sample ) {
		return (
			<Notice status="info" isDismissible={ false }>
				{ __(
					'There is no published post to read yet. Publish one, or continue and come back later.',
					'text-to-audio'
				) }
			</Notice>
		);
	}

	const play = () => {
		const words = new window.SpeechSynthesisUtterance( sample.text );
		words.lang = sample.language;
		words.onend = () => setState( 'done' );
		words.onerror = () => setState( 'failed' );
		speech.cancel();
		speech.speak( words );
		setState( 'playing' );
	};

	const stop = () => {
		speech.cancel();
		setState( 'idle' );
	};

	return (
		<>
			<Card>
				<CardBody>
					<p className="atlasvoice-setup-sample">
						<b>{ sample.title }</b>
					</p>
					{ ! speech && (
						<Notice status="warning" isDismissible={ false }>
							{ __(
								'This browser has no built-in voice, so it cannot play a sample here. You can continue.',
								'text-to-audio'
							) }
						</Notice>
					) }
					{ speech && state === 'done' && (
						<Notice status="success" isDismissible={ false }>
							{ __(
								'That is it. Next, choose where the player appears.',
								'text-to-audio'
							) }
						</Notice>
					) }
					{ speech && state === 'failed' && (
						<Notice status="warning" isDismissible={ false }>
							{ __(
								'The browser could not play the sample. Check the volume of your device, or try another browser. You can continue.',
								'text-to-audio'
							) }
						</Notice>
					) }
					{ speech && (
						<div className="atlasvoice-actions">
							{ state === 'playing' ? (
								<Button
									variant="secondary"
									onClick={ stop }
									__next40pxDefaultSize
								>
									{ __( 'Stop', 'text-to-audio' ) }
								</Button>
							) : (
								<Button
									variant="primary"
									onClick={ play }
									__next40pxDefaultSize
								>
									{ state === 'idle'
										? __(
												'Play my newest post',
												'text-to-audio'
										  )
										: __(
												'Play it again',
												'text-to-audio'
										  ) }
								</Button>
							) }
							{ state === 'playing' && (
								<span className="atlasvoice-weak" role="status">
									{ __( 'Playing…', 'text-to-audio' ) }
								</span>
							) }
						</div>
					) }
				</CardBody>
			</Card>
			<p className="atlasvoice-weak">
				{ voice
					? sprintf(
							/* translators: %s: the name of the voice in use, e.g. "Default". */
							__(
								'Nothing is sent anywhere: this sample uses the voice built into your browser. On your site, visitors hear the voice you choose (now: %s).',
								'text-to-audio'
							),
							voice
					  )
					: __(
							'Nothing is sent anywhere: this sample uses the voice built into your browser.',
							'text-to-audio'
					  ) }
			</p>
		</>
	);
}

/**
 * Step: the voice, chosen right here with Voice › Voice's own parts (the
 * engine, the language, the voice, and the form that connects the natural
 * voice). Continue saves what changed, through the same route.
 *
 * @param {Object} props
 * @param {Object} props.saveRef Gets what Continue runs while the step is open.
 * @return {*} The step.
 */
function SetupVoice( { saveRef } ) {
	const form = useSettingsForm(
		CHOICE,
		__( 'Voice saved.', 'text-to-audio' )
	);
	// What an extension's part (the voices of a Pro engine) saves.
	const extensionSave = useRef( null );
	const onExtensionSave = useCallback( ( run ) => {
		extensionSave.current = typeof run === 'function' ? run : null;
	}, [] );

	useEffect( () => {
		saveRef.current = async () => {
			if ( extensionSave.current ) {
				await extensionSave.current();
			}
			if ( form.dirty ) {
				await form.save();
			}
		};

		return () => {
			saveRef.current = null;
		};
	} );

	return (
		<VoiceAndConnection
			form={ form }
			onExtensionSave={ onExtensionSave }
			inSetup
		/>
	);
}

/**
 * The Look step's picture of the player: the player of the voice chosen in
 * the step before, never a stand-in. An engine that saves audio plays in the
 * MP3 player; the browser voice in the Listen button.
 *
 * @param {Object} props
 * @param {Object} props.draft The look on screen ({ background, text, radius }).
 * @return {*} The picture and a line that names the player.
 */
export function SetupLookPreview( { draft } ) {
	const choice = useRead(
		CHOICE,
		( data ) => !! data && Array.isArray( data.players )
	);
	const player =
		( choice &&
			choice.players.find( ( item ) => item.id === choice.player_id ) ) ||
		null;
	const engine = player
		? engineWords( player, choice.natural_player_id, true ).title
		: '';

	return (
		<>
			<div className="atlasvoice-setup-preview" aria-hidden="true">
				{ playerKind( player ) !== 'button' ? (
					<EnginePicture
						look={ draft }
						player={ player }
						naturalId={ choice.natural_player_id }
					/>
				) : (
					<span
						className="atlasvoice-setup-button"
						style={ {
							background: draft.background,
							color: draft.text,
							borderRadius: Number( draft.radius ) || 0,
						} }
					>
						{ __( 'Listen', 'text-to-audio' ) }
					</span>
				) }
			</div>
			{ player && (
				<p className="atlasvoice-weak">
					{ sprintf(
						/* translators: %s: name of the voice engine, for example AtlasVoice Cloud. */
						__(
							'Your player for %s. It follows the voice you chose in the Voice step.',
							'text-to-audio'
						),
						engine
					) }
				</p>
			) }
		</>
	);
}

/**
 * What Pro adds to the voices, for a site without Pro: the voices play on
 * the public demo page, and the plans open in Account.
 *
 * @param {Object}   props
 * @param {string}   props.demo    Address of the demo page, or ''.
 * @param {Function} props.onPlans Opens Account › Plans.
 * @return {*} The card.
 */
function MoreVoicesWithPro( { demo, onPlans } ) {
	const rows = [
		[
			__( 'AtlasVoice Cloud premium voices', 'text-to-audio' ),
			__(
				'Studio-quality voices in many languages, made for you with your Pro licence, with no monthly character limit.',
				'text-to-audio'
			),
		],
		[
			__( 'Google Cloud and ElevenLabs', 'text-to-audio' ),
			__(
				'Use your own account with them; they bill you directly.',
				'text-to-audio'
			),
		],
		[
			__( 'More player designs', 'text-to-audio' ),
			__(
				'A floating player, an MP3 download button and more.',
				'text-to-audio'
			),
		],
	];

	return (
		<Card className="atlasvoice-setup-pro">
			<CardHeader>
				<h3 className="atlasvoice-card-title">
					{ __( 'More voices with Pro', 'text-to-audio' ) }
				</h3>
				<ProBadge />
			</CardHeader>
			<ul className="atlasvoice-rows">
				{ rows.map( ( [ title, text ] ) => (
					<li key={ title } className="atlasvoice-row">
						<span className="atlasvoice-row-text">
							<b>{ title }</b>
							<span className="atlasvoice-weak">{ text }</span>
						</span>
						{ demo && (
							<ExternalLink href={ demo }>
								{ __(
									'Hear them on the demo page',
									'text-to-audio'
								) }
							</ExternalLink>
						) }
					</li>
				) ) }
			</ul>
			<CardBody size="small">
				<div className="atlasvoice-actions">
					<Button
						variant="secondary"
						onClick={ onPlans }
						__next40pxDefaultSize
					>
						{ __( 'See Pro plans', 'text-to-audio' ) }
					</Button>
					<span className="atlasvoice-weak">
						{ __(
							'You can finish the setup first.',
							'text-to-audio'
						) }
					</span>
				</div>
			</CardBody>
		</Card>
	);
}

/**
 * Step (without Pro): the voice in use next to the Pro voices. The Pro
 * voices play on the public demo page; nothing is sent from this site.
 *
 * @param {Object}   props
 * @param {Object}   props.setup   Where the setup stands.
 * @param {Function} props.onPlans Opens Account › Plans.
 * @return {*} The step.
 */
function Compare( { setup, onPlans } ) {
	const demo = safeWebLink( setup.links && setup.links.demo );
	const proVoices = [
		[ 'AtlasVoice Cloud', __( 'Premium voices', 'text-to-audio' ) ],
		[ 'Google Cloud', __( 'Your own account', 'text-to-audio' ) ],
		[ 'ElevenLabs', __( 'Your own account', 'text-to-audio' ) ],
	];

	return (
		<>
			<Card>
				<ul className="atlasvoice-rows">
					<li className="atlasvoice-row">
						<span className="atlasvoice-row-text">
							<b>{ __( 'Your voice now', 'text-to-audio' ) }</b>
							<span className="atlasvoice-weak">
								{ setup.voice }
							</span>
						</span>
						{ setup.sample && (
							<Button
								variant="secondary"
								href={ setup.sample.url }
								target="_blank"
								rel="noreferrer"
								__next40pxDefaultSize
							>
								{ __(
									'Listen on your newest post',
									'text-to-audio'
								) }
							</Button>
						) }
					</li>
					{ proVoices.map( ( [ name, kind ] ) => (
						<li key={ name } className="atlasvoice-row">
							<span className="atlasvoice-row-text">
								<b>
									{ name } <ProBadge />
								</b>
								<span className="atlasvoice-weak">
									{ kind }
								</span>
							</span>
							{ demo && (
								<ExternalLink href={ demo }>
									{ sprintf(
										/* translators: %s: a voice provider, for example ElevenLabs. */
										__(
											'Hear %s on the demo page',
											'text-to-audio'
										),
										name
									) }
								</ExternalLink>
							) }
						</li>
					) ) }
				</ul>
			</Card>
			<div className="atlasvoice-section">
				<Card>
					<CardBody>
						<div className="atlasvoice-actions">
							<span className="atlasvoice-row-text">
								<b>
									{ __(
										'Every visitor hears the same studio voice',
										'text-to-audio'
									) }
								</b>
								<span className="atlasvoice-weak">
									{ __(
										'Pro adds premium voices, more player designs and no monthly character limit.',
										'text-to-audio'
									) }
								</span>
							</span>
							<Button
								variant="secondary"
								onClick={ onPlans }
								__next40pxDefaultSize
							>
								{ __( 'See Pro plans', 'text-to-audio' ) }
							</Button>
						</div>
					</CardBody>
				</Card>
			</div>
			<p className="atlasvoice-weak">
				{ __(
					'Optional. Continue to keep the voice you picked.',
					'text-to-audio'
				) }
			</p>
		</>
	);
}

/**
 * The offer of AtlasMCP on the last step: a box, ticked from the start, that
 * makes "Go to Home" install and activate it first. Shown only to a user who
 * may add plugins, while AtlasMCP is not active.
 *
 * @param {Object}   props
 * @param {Object}   props.state    { status, can_add, wporg_url }.
 * @param {boolean}  props.checked  Whether the box is ticked.
 * @param {Function} props.onChange Receives the new value of the box.
 * @return {*} The offer.
 */
function AtlasmcpOffer( { state, checked, onChange } ) {
	const wporg = safeWebLink( state.wporg_url );
	const installed = state.status === 'installed';

	return (
		<Card className="atlasvoice-setup-atlasmcp">
			<CardBody>
				<div className="atlasvoice-setup-offer">
					<span className="atlasvoice-tile-icon" aria-hidden="true">
						<AppIcon name="plugins" />
					</span>
					<div>
						<p className="atlasvoice-weak">
							{ __( 'Free plugin · AtlasMCP', 'text-to-audio' ) }
						</p>
						<CheckboxControl
							__nextHasNoMarginBottom
							label={
								installed
									? __(
											'Activate AtlasMCP: run your site from Claude, ChatGPT and more',
											'text-to-audio'
									  )
									: __(
											'Install AtlasMCP: run your site from Claude, ChatGPT and more',
											'text-to-audio'
									  )
							}
							help={
								installed
									? __(
											'Posts, WooCommerce, media and SEO, by chat. It is already on your site and is activated when you press “Activate and go to Home”. Untick to skip it.',
											'text-to-audio'
									  )
									: __(
											'Posts, WooCommerce, media and SEO, by chat. Free, from WordPress.org, installed and activated when you press “Install and go to Home”. Untick to skip it.',
											'text-to-audio'
									  )
							}
							checked={ checked }
							onChange={ onChange }
						/>
						{ wporg && (
							<ExternalLink href={ wporg }>
								{ __(
									'Learn more on WordPress.org',
									'text-to-audio'
								) }
							</ExternalLink>
						) }
					</div>
				</div>
			</CardBody>
		</Card>
	);
}

/**
 * The last step on a site where AtlasMCP is already active: it says so and
 * what it does for the site and for AtlasVoice, with the way to connect an
 * AI app, instead of offering a plugin that is already there.
 *
 * @param {Object} props
 * @param {Object} props.state { connect_url, wporg_url }.
 * @return {*} The card.
 */
export function AtlasmcpInstalled( { state } ) {
	const wporg = safeWebLink( state.wporg_url );

	return (
		<Card className="atlasvoice-setup-atlasmcp">
			<CardBody>
				<div className="atlasvoice-setup-offer">
					<span className="atlasvoice-tile-icon" aria-hidden="true">
						<AppIcon name="plugins" />
					</span>
					<div>
						<p>
							<b>
								{ __(
									'AtlasMCP is installed',
									'text-to-audio'
								) }
							</b>{ ' ' }
							<Chip tone="ok" dot>
								{ __( 'Active', 'text-to-audio' ) }
							</Chip>
						</p>
						<p className="atlasvoice-weak">
							{ __(
								'Connect Claude, ChatGPT or another AI app once, then ask it to manage your site: posts, WooCommerce, media and SEO. It manages AtlasVoice too: make audio for posts, change the voice and read your listening numbers.',
								'text-to-audio'
							) }
						</p>
						<div className="atlasvoice-actions">
							{ state.connect_url && (
								<Button
									variant="secondary"
									href={ state.connect_url }
									__next40pxDefaultSize
								>
									{ __(
										'Connect an AI app',
										'text-to-audio'
									) }
								</Button>
							) }
							{ wporg && (
								<ExternalLink href={ wporg }>
									{ __(
										'Learn more on WordPress.org',
										'text-to-audio'
									) }
								</ExternalLink>
							) }
						</div>
					</div>
				</div>
			</CardBody>
		</Card>
	);
}

/**
 * A link on the last step: an icon, a bold line and a short line under it.
 * With href it opens in a new tab; with onClick it moves inside the app.
 *
 * @param {Object}   props
 * @param {string}   props.icon    Key of the shell icons.
 * @param {string}   props.title   The bold line.
 * @param {string}   props.text    The line under it.
 * @param {string}   props.href    Address to open in a new tab.
 * @param {Function} props.onClick What a click does instead.
 * @return {*} The tile.
 */
function LinkTile( { icon, title, text, href, onClick } ) {
	const inside = (
		<>
			<span className="atlasvoice-tile-icon" aria-hidden="true">
				<AppIcon name={ icon } />
			</span>
			<span>
				<b>{ title }</b>
				<small>{ text }</small>
			</span>
		</>
	);

	if ( href ) {
		return (
			<a
				className="atlasvoice-help-link is-tile"
				href={ href }
				target="_blank"
				rel="noreferrer"
			>
				{ inside }
				<span className="screen-reader-text">
					{ __( '(opens in a new tab)', 'text-to-audio' ) }
				</span>
			</a>
		);
	}

	return (
		<button
			type="button"
			className="atlasvoice-help-link is-tile"
			onClick={ onClick }
		>
			{ inside }
		</button>
	);
}

// Where a site owner leaves a review of the free plugin on WordPress.org.
const REVIEW_URL =
	'https://wordpress.org/support/plugin/text-to-audio/reviews/#new-post';

/**
 * What the setup chose, for the summary on the last step. A step whose
 * settings were not read leaves its row out.
 *
 * @param {Object} setup The setup state from the site.
 * @param {Object} parts What each step loaded: { saved }.
 * @return {Array} [ label, value ] rows.
 */
function doneFacts( setup, parts ) {
	const saved = ( id ) => ( parts[ id ] && parts[ id ].saved ) || null;
	const where = saved( 'where' );
	const look = saved( 'look' );
	const tracking = saved( 'live' );
	const rows = [];

	if ( where && where.choices ) {
		rows.push( [
			__( 'Where', 'text-to-audio' ),
			where.choices.post_types
				.filter( ( type ) => where.post_types.includes( type.id ) )
				.map( ( type ) => type.name )
				.join( ', ' ),
		] );
	}
	rows.push( [ __( 'Voice', 'text-to-audio' ), setup.voice || '' ] );
	if ( look ) {
		const preset = stylePresets().find(
			( one ) => one.id === presetOf( look )
		);
		const shapes = {
			square: __( 'Square', 'text-to-audio' ),
			rounded: __( 'Rounded', 'text-to-audio' ),
			pill: __( 'Pill', 'text-to-audio' ),
		};
		const shape = shapes[ shapeOf( Number( look.radius ) ) ] || '';
		rows.push( [
			__( 'Style', 'text-to-audio' ),
			preset ? preset.name + ', ' + shape : shape,
		] );
	}
	if ( tracking ) {
		rows.push( [
			__( 'Counting plays', 'text-to-audio' ),
			tracking.count_plays
				? __( 'On', 'text-to-audio' )
				: __( 'Off', 'text-to-audio' ),
		] );
	}

	return rows;
}

/**
 * The style a look stands for, when it is one of the ready-made ones.
 *
 * @param {Object} look { background, text }.
 * @return {string} The preset's id, or nothing.
 */
function presetOf( look ) {
	const match = stylePresets().find(
		( preset ) =>
			preset.background === look.background && preset.text === look.text
	);

	return match ? match.id : '';
}

/**
 * The screen.
 *
 * @return {*} Setup.
 */
export default function Setup() {
	const { boot, go, isPro, notify, setMode, setSetupFinished } = useApp();
	const [ setup, setSetup ] = useState( null );
	const [ failure, setFailure ] = useState( '' );
	const [ index, setIndex ] = useState( 0 );
	const [ busy, setBusy ] = useState( false );
	const [ done, setDone ] = useState( false );
	// What each step loaded and what is chosen in it: { saved, draft }.
	const [ parts, setParts ] = useState( {} );
	const [ goLive, setGoLive ] = useState( MODE_STAGING );
	const [ opened, setOpened ] = useState( false );
	const heading = useRef( null );
	// The step rail; at phone width it scrolls sideways (app.css).
	const stepRail = useRef( null );
	// At phone width only a few steps fit: keep the current one in view, so
	// "Done" and the later steps are not hidden off the edge.
	useEffect( () => {
		const list = stepRail.current;
		const current = list && list.querySelector( '[aria-current="step"]' );
		if ( ! current || list.scrollWidth <= list.clientWidth ) {
			return;
		}
		const box = list.getBoundingClientRect();
		const item = current.getBoundingClientRect();
		if ( item.left < box.left || item.right > box.right ) {
			list.scrollLeft +=
				item.left - box.left - ( box.width - item.width ) / 2;
		}
	}, [ index, done, setup ] );
	// What an extension's step asked to run on Continue, and why it blocks it.
	const extensionSave = useRef( null );
	const [ extensionBlocked, setExtensionBlocked ] = useState( '' );
	// What the voice step saves on Continue.
	const voiceSave = useRef( null );
	// The last step: add AtlasMCP on the way to Home (ticked from the start).
	const [ addAtlasmcp, setAddAtlasmcp ] = useState( true );
	const [ leaving, setLeaving ] = useState( false );

	const load = useCallback( async () => {
		setFailure( '' );
		try {
			const data = await request( boot, ROUTE );
			setSetup( data );
			setGoLive( data.mode === MODE_LIVE ? MODE_LIVE : MODE_STAGING );
		} catch ( error ) {
			setFailure( error.message );
		}
	}, [ boot ] );

	useEffect( () => {
		load();
	}, [ load ] );

	const steps = setup ? shownSteps( setup.steps, ! isPro ) : [];
	const step = steps[ index ];

	// "How to" explains the step in front (help topics "setup:<step>").
	useEffect( () => {
		setHelpPlace( step && ! done ? 'setup:' + step : '' );

		return () => setHelpPlace( '' );
	}, [ step, done ] );

	// A step's settings are read when the step is opened, from its own service.
	const sources = {
		where: 'tta/v1/where',
		look: 'tta/v1/look',
		live: 'tta/v1/tracking',
	};
	const source = sources[ step ];
	const part = parts[ step ];

	useEffect( () => {
		if ( ! source || part ) {
			return;
		}
		let gone = false;
		request( boot, source )
			.then( ( saved ) => {
				if ( ! gone ) {
					setParts( ( all ) => ( {
						...all,
						[ step ]: { saved, draft: saved },
					} ) );
				}
			} )
			.catch( ( error ) => {
				if ( ! gone ) {
					setParts( ( all ) => ( {
						...all,
						[ step ]: { failed: error.message },
					} ) );
				}
			} );

		return () => {
			gone = true;
		};
	}, [ boot, part, source, step ] );

	// What one step asked for never reaches the next one.
	useEffect( () => {
		extensionSave.current = null;
		setExtensionBlocked( '' );
	}, [ index ] );

	const onExtensionSave = useCallback( ( run ) => {
		extensionSave.current = typeof run === 'function' ? run : null;
	}, [] );

	// A new step starts at its heading, for the keyboard and the screen reader.
	useEffect( () => {
		if ( heading.current ) {
			heading.current.focus();
		}
	}, [ index, done ] );

	if ( failure ) {
		return (
			<Pane canvas>
				<Scroll width={ 900 }>
					<Notice
						status="error"
						isDismissible={ false }
						actions={ [
							{
								label: __( 'Try again', 'text-to-audio' ),
								onClick: load,
							},
						] }
					>
						{ sprintf(
							/* translators: %s: error message from the site. */
							__(
								'The setup could not be loaded: %s',
								'text-to-audio'
							),
							failure
						) }
					</Notice>
				</Scroll>
			</Pane>
		);
	}

	if ( ! setup ) {
		return (
			<Pane canvas>
				<Scroll width={ 900 }>
					<div className="atlasvoice-loading" role="status">
						<Spinner />
						{ __( 'Loading…', 'text-to-audio' ) }
					</div>
				</Scroll>
			</Pane>
		);
	}

	const names = stepNames();
	const draft = part && part.draft;
	const change = ( values ) =>
		setParts( ( all ) => ( {
			...all,
			[ step ]: {
				...all[ step ],
				draft: { ...all[ step ].draft, ...values },
			},
		} ) );

	// Why Continue cannot be pressed yet, in words. Empty when it can.
	const waiting = !! source && ! part;
	let blocked = '';
	if ( step === 'where' && draft && ! draft.post_types.length ) {
		// Only Pro can untick the last one; without Pro one is always picked.
		blocked = __( 'Choose at least one content type', 'text-to-audio' );
	} else if ( ! BUILT_IN.includes( step ) ) {
		blocked = extensionBlocked;
	}

	/**
	 * Sends what a step changed to the step's own service.
	 *
	 * @param {string[]} keys The settings the step may change.
	 */
	const saveChanged = async ( keys ) => {
		const changed = {};
		keys.forEach( ( key ) => {
			if (
				JSON.stringify( draft[ key ] ) !==
				JSON.stringify( part.saved[ key ] )
			) {
				changed[ key ] = draft[ key ];
			}
		} );
		if ( ! Object.keys( changed ).length ) {
			return;
		}

		const saved = await request( boot, source, {
			method: 'POST',
			data: changed,
		} );
		setParts( ( all ) => ( {
			...all,
			[ step ]: { saved, draft: saved },
		} ) );
	};

	const next = async () => {
		setBusy( true );
		try {
			if ( part && part.saved ) {
				const keys = {
					where: [ 'post_types' ],
					look: [ 'background', 'text', 'radius' ],
					live: [ 'count_plays' ],
				}[ step ];
				await saveChanged( keys );
			}
			if ( step === 'voice' && voiceSave.current ) {
				await voiceSave.current();
			}
			if ( extensionSave.current ) {
				await extensionSave.current();
			}

			if ( index < steps.length - 1 ) {
				setIndex( index + 1 );
			} else {
				const after = await request( boot, ROUTE + '/finish', {
					method: 'POST',
					data: { go_live: goLive === MODE_LIVE },
				} );
				setSetup( after );
				setMode( after.mode === MODE_LIVE ? MODE_LIVE : MODE_STAGING );
				if ( setSetupFinished ) {
					setSetupFinished( true );
				}
				setDone( true );
			}
		} catch ( error ) {
			notify(
				sprintf(
					/* translators: %s: error message from the site. */
					__( 'This step was not saved: %s', 'text-to-audio' ),
					error.message
				),
				'error'
			);
		}
		setBusy( false );
	};

	const seePlans = ( from ) => {
		rememberProSource( from );
		go( 'account:plans' );
	};

	// The last page, Done, after the setup is finished.
	const live = setup.mode === MODE_LIVE;
	const atlasmcp = setup.atlasmcp || {};
	const offerAtlasmcp = !! atlasmcp.can_add && atlasmcp.status !== 'active';
	const adding = offerAtlasmcp && addAtlasmcp;
	const demo = safeWebLink( setup.links && setup.links.demo );

	let homeLabel = __( 'Go to Home', 'text-to-audio' );
	if ( adding ) {
		homeLabel =
			atlasmcp.status === 'installed'
				? __( 'Activate and go to Home', 'text-to-audio' )
				: __( 'Install and go to Home', 'text-to-audio' );
	}

	const goHome = async () => {
		if ( adding ) {
			setLeaving( true );
			try {
				await request( boot, ROUTE + '/atlasmcp', {
					method: 'POST',
				} );
				notify(
					__( 'AtlasMCP is installed and active.', 'text-to-audio' )
				);
			} catch ( error ) {
				setLeaving( false );
				notify(
					sprintf(
						/* translators: %s: error message from the site. */
						__(
							'AtlasMCP was not added: %s Untick it to go on without it.',
							'text-to-audio'
						),
						error.message
					),
					'error'
				);

				return;
			}
			setLeaving( false );
		}
		go( 'overview' );
	};

	const head = stepHeads()[ step ] || {};
	let title = head.title || names[ step ] || '';
	let description = head.description || '';
	let body = (
		<Slot
			name={ 'setup.step.' + step }
			fillProps={ {
				setup,
				onSave: onExtensionSave,
				setBlocked: setExtensionBlocked,
			} }
		/>
	);

	if ( ! done && part && part.failed ) {
		body = (
			<Notice status="error" isDismissible={ false }>
				{ sprintf(
					/* translators: %s: error message from the site. */
					__(
						'This step could not be loaded: %s You can continue and set it later.',
						'text-to-audio'
					),
					part.failed
				) }
			</Notice>
		);
	}

	if ( done ) {
		title = live
			? __( 'You are live', 'text-to-audio' )
			: __( 'You are set up, still in staging', 'text-to-audio' );
		description = live
			? __( 'Visitors can hear your posts now.', 'text-to-audio' )
			: __(
					'Only administrators get the player until you go live. The switch is in the bar at the bottom.',
					'text-to-audio'
			  );
		body = (
			<>
				<Card>
					<CardBody>
						<Facts rows={ doneFacts( setup, parts ) } />
					</CardBody>
				</Card>
				<div className="atlasvoice-section atlasvoice-grid is-2">
					{ setup.sample && (
						<LinkTile
							href={ setup.sample.url }
							icon="seen"
							title={ __(
								'See the player on your site',
								'text-to-audio'
							) }
							text={ __(
								'Opens your newest post in a new tab',
								'text-to-audio'
							) }
						/>
					) }
					{ ! isPro && demo && (
						<LinkTile
							href={ demo }
							icon="audio"
							title={ __(
								'Hear the live demo',
								'text-to-audio'
							) }
							text={ __(
								'Every Pro voice and player, on our site',
								'text-to-audio'
							) }
						/>
					) }
					<LinkTile
						onClick={ () => go( 'help:more' ) }
						icon="plugins"
						title={ __(
							'Explore all AtlasAiDev plugins',
							'text-to-audio'
						) }
						text={ __( 'Free on WordPress.org', 'text-to-audio' ) }
					/>
				</div>
				{ atlasmcp.status === 'active' && (
					<div className="atlasvoice-section">
						<AtlasmcpInstalled state={ atlasmcp } />
					</div>
				) }
				{ offerAtlasmcp && (
					<div className="atlasvoice-section">
						<AtlasmcpOffer
							state={ atlasmcp }
							checked={ addAtlasmcp }
							onChange={ setAddAtlasmcp }
						/>
					</div>
				) }
				<div className="atlasvoice-section">
					<Notice status="info" isDismissible={ false }>
						{ __(
							'Enjoying AtlasVoice? A quick review helps other site owners find it.',
							'text-to-audio'
						) }{ ' ' }
						<ExternalLink href={ REVIEW_URL }>
							{ __( 'Leave a review', 'text-to-audio' ) }
						</ExternalLink>
					</Notice>
				</div>
			</>
		);
	} else if ( step === 'hear' ) {
		title = __( 'Here is your newest post, read aloud', 'text-to-audio' );
		description = __(
			'Press play to hear how a post sounds.',
			'text-to-audio'
		);
		body = <Hear sample={ setup.sample } voice={ setup.voice } />;
	} else if ( step === 'where' ) {
		title = __( 'Where should people be able to listen?', 'text-to-audio' );
		description = isPro
			? __(
					'Choose as many as you like. You can also place the player anywhere with the shortcode or the block.',
					'text-to-audio'
			  )
			: __(
					'Choose the content type that gets the player. You can also place the player anywhere with the shortcode or the block.',
					'text-to-audio'
			  );
		if ( draft && ! isPro ) {
			body = (
				<Card>
					<CardBody>
						<OneContentType
							types={ draft.choices.post_types }
							chosen={ draft.post_types }
							onPick={ ( id ) =>
								change( { post_types: [ id ] } )
							}
						/>
					</CardBody>
				</Card>
			);
		} else if ( draft ) {
			body = (
				<Card>
					<CardBody>
						<fieldset className="atlasvoice-setup-types">
							<legend className="screen-reader-text">
								{ __( 'Content types', 'text-to-audio' ) }
							</legend>
							{ draft.choices.post_types.map( ( type ) => (
								<CheckboxControl
									key={ type.id }
									__nextHasNoMarginBottom
									label={ type.name }
									checked={ draft.post_types.includes(
										type.id
									) }
									onChange={ ( checked ) =>
										change( {
											post_types: checked
												? [
														...draft.post_types,
														type.id,
												  ]
												: draft.post_types.filter(
														( id ) => id !== type.id
												  ),
										} )
									}
								/>
							) ) }
						</fieldset>
					</CardBody>
				</Card>
			);
		}
	} else if ( step === 'voice' ) {
		title = __( 'How should your posts sound?', 'text-to-audio' );
		description = __(
			'Pick the voice here. You can change it any time in Voice.',
			'text-to-audio'
		);
		body = (
			<>
				<SetupVoice saveRef={ voiceSave } />
				{ ! isPro && (
					<div className="atlasvoice-section">
						<MoreVoicesWithPro
							demo={ safeWebLink(
								setup.links && setup.links.demo
							) }
							onPlans={ () => seePlans( 'setup_voice' ) }
						/>
					</div>
				) }
			</>
		);
	} else if ( step === 'compare' ) {
		title = __( 'Hear the difference', 'text-to-audio' );
		description = __(
			'Your voice next to the Pro voices. The Pro voices play on our demo page.',
			'text-to-audio'
		);
		body = (
			<Compare
				setup={ setup }
				onPlans={ () => seePlans( 'setup_compare' ) }
			/>
		);
	} else if ( step === 'look' ) {
		title = __( 'Make it look like your site', 'text-to-audio' );
		description = __(
			'Pick a style. Fine-tune it later in Player.',
			'text-to-audio'
		);
		if ( draft ) {
			const shape = shapeOf( Number( draft.radius ) );
			body = (
				<>
					<div
						className="atlasvoice-presets"
						role="group"
						aria-label={ __( 'Style', 'text-to-audio' ) }
					>
						{ stylePresets().map( ( preset ) => (
							<button
								key={ preset.id }
								type="button"
								className={
									'atlasvoice-preset' +
									( presetOf( draft ) === preset.id
										? ' is-on'
										: '' )
								}
								aria-pressed={ presetOf( draft ) === preset.id }
								onClick={ () =>
									change( {
										background: preset.background,
										text: preset.text,
									} )
								}
							>
								<span
									style={ { background: preset.background } }
								/>
								{ preset.name }
							</button>
						) ) }
					</div>
					<div className="atlasvoice-section">
						<Tiles
							name="atlasvoice-setup-shape"
							legend={ __( 'Shape', 'text-to-audio' ) }
							value={ shape }
							onChange={ ( id ) =>
								change( { radius: SHAPES[ id ] } )
							}
							options={ [
								{
									id: 'square',
									title: __( 'Square', 'text-to-audio' ),
								},
								{
									id: 'rounded',
									title: __( 'Rounded', 'text-to-audio' ),
								},
								{
									id: 'pill',
									title: __( 'Pill', 'text-to-audio' ),
								},
							] }
						/>
					</div>
					<SetupLookPreview draft={ draft } />
					{ ! isPro && (
						<div className="atlasvoice-section">
							<ProNote
								from="setup_look"
								onSeePro={ () => go( 'account:plans' ) }
							>
								{ __(
									'More player designs, a floating player and an MP3 download button.',
									'text-to-audio'
								) }{ ' ' }
								{ safeWebLink(
									setup.links && setup.links.designs
								) && (
									<ExternalLink
										href={ safeWebLink(
											setup.links.designs
										) }
									>
										{ __(
											'See the designs',
											'text-to-audio'
										) }
									</ExternalLink>
								) }
							</ProNote>
						</div>
					) }
				</>
			);
		}
	} else if ( step === 'live' ) {
		title = __( 'Check it, then go live', 'text-to-audio' );
		description = __(
			'Open a post, listen, and check that the right text is read.',
			'text-to-audio'
		);
		if ( draft ) {
			body = (
				<>
					<Card>
						<ul className="atlasvoice-rows">
							{ setup.sample && (
								<li className="atlasvoice-row">
									<span className="atlasvoice-row-text">
										<b>
											{ __(
												'Open a post and listen',
												'text-to-audio'
											) }
										</b>
										<span className="atlasvoice-weak">
											{ setup.sample.title }
										</span>
									</span>
									{ opened && (
										<Chip tone="ok" dot>
											{ __( 'Opened', 'text-to-audio' ) }
										</Chip>
									) }
									<Button
										variant="secondary"
										href={ setup.sample.url }
										target="_blank"
										rel="noreferrer"
										onClick={ () => setOpened( true ) }
										__next40pxDefaultSize
									>
										{ __(
											'Open and listen',
											'text-to-audio'
										) }
									</Button>
								</li>
							) }
							<li className="atlasvoice-row">
								<ToggleControl
									__nextHasNoMarginBottom
									label={ __(
										'Count plays',
										'text-to-audio'
									) }
									help={ __(
										'Counted on your own site, without cookies.',
										'text-to-audio'
									) }
									checked={ !! draft.count_plays }
									onChange={ ( value ) =>
										change( { count_plays: value } )
									}
								/>
							</li>
						</ul>
					</Card>
					{ ! isPro && (
						<div className="atlasvoice-section">
							<ProNote
								from="setup_live"
								onSeePro={ () => go( 'account:plans' ) }
							>
								{ __(
									'Pro counts plays on every post and emails you a listening report.',
									'text-to-audio'
								) }
							</ProNote>
						</div>
					) }
					<div className="atlasvoice-section">
						<RadioControl
							label={ __( 'When you finish', 'text-to-audio' ) }
							selected={ goLive }
							onChange={ setGoLive }
							options={ [
								{
									label: __(
										'Go live: visitors hear your posts now',
										'text-to-audio'
									),
									value: MODE_LIVE,
								},
								{
									label: __(
										'Stay in staging: only administrators get the player',
										'text-to-audio'
									),
									value: MODE_STAGING,
								},
							] }
						/>
					</div>
				</>
			);
		}
	}

	const last = index === steps.length - 1;
	// The rail ends with Done, the page shown after the setup is finished.
	const rail = [ ...steps, 'done' ];
	const at = done ? steps.length : index;

	return (
		<Pane
			canvas
			footer={
				<div className="atlasvoice-footer">
					<span className="atlasvoice-footer-note" role="status">
						{ blocked }
					</span>
					{ at > 0 && (
						<Button
							variant="tertiary"
							disabled={ busy || leaving }
							accessibleWhenDisabled={ busy || leaving }
							onClick={ () =>
								done ? setDone( false ) : setIndex( index - 1 )
							}
							__next40pxDefaultSize
						>
							{ __( 'Back', 'text-to-audio' ) }
						</Button>
					) }
					{ done && (
						<Button
							variant="primary"
							onClick={ goHome }
							isBusy={ leaving }
							disabled={ leaving }
							accessibleWhenDisabled
							__next40pxDefaultSize
						>
							{ homeLabel }
						</Button>
					) }
					{ ! done && (
						<Button
							variant="primary"
							disabled={ busy || waiting || !! blocked }
							accessibleWhenDisabled={ !! busy }
							isBusy={ busy }
							onClick={ next }
							__next40pxDefaultSize
						>
							{ last
								? __( 'Finish setup', 'text-to-audio' )
								: __( 'Continue', 'text-to-audio' ) }
						</Button>
					) }
				</div>
			}
		>
			<Scroll width={ 980 }>
				<div className="atlasvoice-setup">
					<nav
						className="atlasvoice-setup-steps"
						aria-label={ __( 'Setup steps', 'text-to-audio' ) }
					>
						<ol ref={ stepRail }>
							{ rail.map( ( id, position ) => (
								<li key={ id }>
									<button
										type="button"
										className={
											'atlasvoice-setup-step' +
											( position === at
												? ' is-current'
												: '' ) +
											( position < at ? ' is-done' : '' )
										}
										aria-current={
											position === at ? 'step' : undefined
										}
										// Forward only with Continue, so a step is never skipped unsaved.
										disabled={
											busy ||
											leaving ||
											position > at ||
											position === steps.length
										}
										onClick={ () => {
											setDone( false );
											setIndex( position );
										} }
									>
										<span
											className="atlasvoice-setup-number"
											aria-hidden="true"
										>
											{ position < at
												? '✓'
												: position + 1 }
										</span>
										{ names[ id ] || id }
									</button>
								</li>
							) ) }
						</ol>
					</nav>
					<div className="atlasvoice-setup-main">
						<div
							className="atlasvoice-setup-focus"
							tabIndex={ -1 }
							ref={ heading }
						>
							<StepHead
								number={ at + 1 }
								of={ rail.length }
								title={ title }
								description={ description }
							/>
						</div>
						{ waiting && ! done ? (
							<div className="atlasvoice-loading" role="status">
								<Spinner />
								{ __( 'Loading…', 'text-to-audio' ) }
							</div>
						) : (
							body
						) }
					</div>
				</div>
			</Scroll>
		</Pane>
	);
}
