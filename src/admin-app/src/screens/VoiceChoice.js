/**
 * The voice choice of Voice › Voice: what makes the sound, the language,
 * the voice, and for the browser voice its speed, volume and pitch.
 *
 * The free plugin has two engines: the browser voice and the natural voice
 * (AtlasVoice TTS). A Pro engine that is in use is shown and named, and its
 * voices are still chosen on the classic screen.
 *
 * Nothing is written until Save is pressed. The fields are the ones the
 * classic screens store, so both can be used on the same site.
 */
import { __, sprintf } from '@wordpress/i18n';
import {
	Button,
	Card,
	CardBody,
	Notice,
	RangeControl,
	SelectControl,
} from '@wordpress/components';
import { useRef } from '@wordpress/element';

import { useApp } from '../app-context';
import Slot, { getSlotFills } from '../extend/Slot';
import { classicHashFor } from '../routes';
import { freeMonthlyCharsText } from '../util/free-allowance';
import { Chip, Facts, Section } from '../shell/parts';
import {
	BROWSER_PLAYER,
	fieldsForEngine,
	languagesOf,
	naturalLanguages,
	naturalSpeaks,
	useBrowserVoices,
	useServiceLanguages,
	voiceForLanguage,
} from './voice-options';

/**
 * Id of the card that connects AtlasVoice TTS (VoiceVoice's ConnectCard).
 */
export const CONNECT_CARD_ID = 'atlasvoice-connect-card';

/**
 * The words of an engine tile.
 *
 * @param {Object}  player     { id, name, pro, stores_audio }.
 * @param {number}  natural    Id of the natural voice engine.
 * @param {boolean} voicesHere Whether an extension shows its engines' voices on this screen.
 * @return {Object} { title, text }.
 */
export function engineWords( player, natural, voicesHere ) {
	if ( player.id === BROWSER_PLAYER ) {
		return {
			title: __( 'Browser voice', 'text-to-audio' ),
			text: __(
				'Free, no account. The voice is read by each visitor’s own device, so it can sound different from one device to the next.',
				'text-to-audio'
			),
		};
	}

	if ( player.id === natural ) {
		const chars = freeMonthlyCharsText();
		return {
			title: __( 'AtlasVoice TTS', 'text-to-audio' ),
			text: chars
				? sprintf(
						/* translators: %s: characters a month on the free plan, for example 5,000. */
						__(
							'Saved as an MP3 on your site, so it sounds the same on every device. %s characters a month are free.',
							'text-to-audio'
						),
						chars
				  )
				: __(
						'Saved as an MP3 on your site, so it sounds the same on every device.',
						'text-to-audio'
				  ),
		};
	}

	return {
		title: player.name,
		text: voicesHere
			? __( 'A voice engine of AtlasVoice Pro.', 'text-to-audio' )
			: __(
					'A voice engine of AtlasVoice Pro. Its voices are chosen on the classic screen.',
					'text-to-audio'
			  ),
	};
}

/**
 * The engines as the setup shows them with Pro: AtlasVoice Cloud, AtlasVoice
 * TTS, every other engine of the site (the browser players Default and
 * Default Pro), and one tile for all the engines that run on the owner's own
 * account. Every engine stays choosable, so no site loses its player.
 *
 * It applies only when a plugin says what kind its engines are (Pro sets
 * "cloud" and "own"); otherwise the setup lists the engines one by one.
 *
 * @param {Object[]} players  The site's engines.
 * @param {number}   natural  Id of the natural voice engine.
 * @param {number[]} keep     Ids preferred for the own-account tile.
 * @param {number}   playerId The engine chosen now.
 * @return {Object[]|null} The tiles, or null when nothing is grouped.
 */
export function groupedTiles( players, natural, keep, playerId ) {
	const own = players.filter( ( player ) => player.kind === 'own' );
	if ( ! own.length && ! players.some( ( p ) => p.kind === 'cloud' ) ) {
		return null;
	}

	const ownPick =
		own.find( ( player ) => player.id === playerId ) ||
		own.find( ( player ) => keep.includes( player.id ) ) ||
		own[ 0 ];

	return [
		...players.filter( ( player ) => player.kind === 'cloud' ),
		...players.filter( ( player ) => player.id === natural ),
		...players.filter(
			( player ) =>
				player.kind !== 'own' &&
				player.kind !== 'cloud' &&
				player.id !== natural
		),
		...( ownPick ? [ { ...ownPick, group: 'own' } ] : [] ),
	];
}

/**
 * The words of a tile in the grouped setup, or null for the usual words.
 *
 * @param {Object} player  The tile's engine.
 * @param {number} natural Id of the natural voice engine.
 * @return {Object|null} { title, text }.
 */
function groupedWords( player, natural ) {
	if ( player.group === 'own' ) {
		return {
			title: __( 'Your own provider', 'text-to-audio' ),
			text: __(
				'Google Cloud, OpenAI or ElevenLabs. Billed by them.',
				'text-to-audio'
			),
		};
	}
	if ( player.kind === 'cloud' ) {
		return {
			title: player.name,
			text: __(
				'Studio voices in many languages, saved as MP3. Nothing to set up.',
				'text-to-audio'
			),
		};
	}
	if ( player.id === natural ) {
		return {
			title: __( 'AtlasVoice TTS', 'text-to-audio' ),
			text: __( 'Saved as MP3. Unlimited with Pro.', 'text-to-audio' ),
		};
	}
	if ( player.id === BROWSER_PLAYER ) {
		return {
			title: __( 'Default · Browser voice', 'text-to-audio' ),
			text: __(
				'A Listen button, read by each visitor’s own device. No account needed.',
				'text-to-audio'
			),
		};
	}
	if ( ! player.stores_audio ) {
		return {
			title: sprintf(
				/* translators: %s: name of a player, for example Default Pro. */
				__( '%s · Browser voice', 'text-to-audio' ),
				player.name
			),
			text: __(
				'The Pro player, read by each visitor’s own device. No account needed.',
				'text-to-audio'
			),
		};
	}

	return null;
}

/**
 * What a tile says about the account its engine needs.
 *
 * @param {Object}   player            The tile's engine ({ id, kind, stores_audio, account, group }).
 * @param {Object}   context
 * @param {number}   context.natural   Id of AtlasVoice TTS.
 * @param {boolean}  context.connected Whether AtlasVoice TTS is connected.
 * @param {boolean}  context.pending   Whether that connection waits for approval.
 * @param {Object[]} context.own       The engines that run on the owner's own account.
 * @return {Object|null} { tone, text }, or null to say nothing.
 */
export function engineStatus( player, { natural, connected, pending, own } ) {
	const yes = { tone: 'ok', text: __( 'Connected', 'text-to-audio' ) };
	const no = { tone: 'warn', text: __( 'Not connected', 'text-to-audio' ) };

	if ( player.group === 'own' ) {
		const ready = own.filter(
			( engine ) => engine.account === 'connected'
		).length;

		return {
			tone: ready ? 'ok' : 'warn',
			text: sprintf(
				/* translators: 1: providers with a working key, 2: all providers. */
				__( '%1$d of %2$d connected', 'text-to-audio' ),
				ready,
				own.length
			),
		};
	}
	if ( player.id === natural ) {
		if ( pending ) {
			return {
				tone: 'warn',
				text: __( 'Not approved yet', 'text-to-audio' ),
			};
		}

		return connected ? yes : no;
	}
	// AtlasVoice Cloud connects by itself with the Pro licence.
	if ( player.kind === 'cloud' ) {
		return connected
			? yes
			: { tone: 'ok', text: __( 'In your licence', 'text-to-audio' ) };
	}
	if ( player.account === 'connected' ) {
		return yes;
	}
	if ( player.account === 'missing' ) {
		return no;
	}
	if ( ! player.stores_audio ) {
		return {
			tone: '',
			text: __( 'No account needed', 'text-to-audio' ),
		};
	}

	return null;
}

/**
 * A provider in the Provider list, with whether its key works.
 *
 * @param {Object} player The engine ({ name, account }).
 * @return {string} "Google Cloud TTS · Connected".
 */
export function providerLabel( player ) {
	if ( player.account === 'connected' ) {
		return sprintf(
			/* translators: %s: name of a voice provider. */
			__( '%s · Connected', 'text-to-audio' ),
			player.name
		);
	}
	if ( player.account === 'missing' ) {
		return sprintf(
			/* translators: %s: name of a voice provider. */
			__( '%s · Not connected', 'text-to-audio' ),
			player.name
		);
	}

	return player.name;
}

/**
 * Says whether the chosen provider's key works, and where to add one.
 *
 * @param {Object}   props
 * @param {Object}   props.player The chosen engine.
 * @param {Function} props.onOpen Opens Voice › Your own provider.
 * @return {*} The notice, or nothing when the provider does not say.
 */
function ProviderNotice( { player, onOpen } ) {
	if ( ! player || ! player.account ) {
		return null;
	}
	const ready = player.account === 'connected';

	return (
		<div className="atlasvoice-notice-gap">
			<Notice
				status={ ready ? 'success' : 'warning' }
				isDismissible={ false }
				actions={ [
					{
						label: ready
							? __( 'Change the key', 'text-to-audio' )
							: __( 'Add the key', 'text-to-audio' ),
						onClick: onOpen,
					},
				] }
			>
				{ ready
					? sprintf(
							/* translators: %s: name of a voice provider. */
							__(
								'%s is connected. The key works; they bill you directly.',
								'text-to-audio'
							),
							player.name
					  )
					: sprintf(
							/* translators: %s: name of a voice provider. */
							__(
								'%s is not connected yet. Add its key in Your own provider to use it.',
								'text-to-audio'
							),
							player.name
					  ) }
			</Notice>
		</div>
	);
}

/**
 * Reads a sentence aloud with the browser voice on screen.
 *
 * @param {Object} values The form values.
 */
function playSample( values ) {
	const synth = window.speechSynthesis;
	if ( ! synth || typeof window.SpeechSynthesisUtterance !== 'function' ) {
		return;
	}

	const sentence = new window.SpeechSynthesisUtterance(
		__( 'This is how your posts will sound.', 'text-to-audio' )
	);
	const voice = ( synth.getVoices() || [] ).find(
		( item ) => item.name === values.voice && item.lang === values.language
	);
	if ( voice ) {
		sentence.voice = voice;
	}
	sentence.lang = values.language || '';
	sentence.rate = values.rate;
	sentence.volume = values.volume;
	sentence.pitch = values.pitch;

	synth.cancel();
	synth.speak( sentence );
}

/**
 * The choice.
 *
 * @param {Object}   props
 * @param {Object}   props.form            What use-settings-form returns for tta/v1/voice.
 * @param {boolean}  props.connected       Whether the natural voice is connected right now.
 * @param {boolean}  props.pending         Whether the connection still waits for approval.
 * @param {boolean}  props.inSetup         Shown inside the setup.
 * @param {Function} props.onExtensionSave Registers what an extension's part saves
 *                                         when Save is pressed, or null for nothing.
 * @return {*} The sections.
 */
export default function VoiceChoice( {
	form,
	connected,
	pending,
	onExtensionSave,
	inSetup,
} ) {
	const { boot, go } = useApp();
	const voices = useBrowserVoices();
	// TTS-378: the natural voice's languages as AtlasVoice Cloud lists them,
	// for a connected site; the plugin's own list until then and without it.
	const serviceLanguages = useServiceLanguages( boot, connected );
	const { values, set } = form;
	const natural = values.natural_player_id;
	const playerId = values.player_id;
	const inUse = values.players.find( ( player ) => player.id === playerId );

	// The free engines, plus the Pro engine the site uses. It stays listed
	// while another engine is tried out, so the owner can go back to it
	// without leaving the screen.
	const startedWith = useRef( playerId );
	// An older AtlasVoice Pro fills nothing: its voices stay on the classic screen.
	const hasEngineFill = getSlotFills( 'voice.engine' ).length > 0;
	// With an extension that shows an engine's voices here, every engine it
	// brings can be chosen here too.
	const tiles = values.players.filter(
		( player ) =>
			! player.pro ||
			hasEngineFill ||
			player.id === playerId ||
			player.id === startedWith.current
	);

	const grouped = inSetup
		? groupedTiles(
				values.players,
				natural,
				[ playerId, startedWith.current ],
				playerId
		  )
		: null;
	const ownInUse = !! inUse && inUse.kind === 'own';
	const ownEngines = values.players.filter(
		( player ) => player.kind === 'own'
	);

	// An engine that stores no audio reads with the visitor's browser: its
	// voices are the browser's, whichever plugin brings the engine.
	const readsInBrowser = ( player ) =>
		!! player &&
		( player.id === BROWSER_PLAYER ||
			( hasEngineFill && player.pro && ! player.stores_audio ) );

	const chooseEngine = ( id ) => {
		set( 'player_id', id );
		// Back to the engine that is saved: its saved language, voice and speed
		// come back too. Trying another engine changes them, and without this a
		// look at another engine would cost the voice that was chosen.
		if ( form.saved && id === form.saved.player_id ) {
			set( 'language', form.saved.language );
			set( 'voice', form.saved.voice );
			set( 'rate', form.saved.rate );

			return;
		}
		const chosen = values.players.find( ( player ) => player.id === id );
		const also = fieldsForEngine(
			readsInBrowser( chosen ) ? BROWSER_PLAYER : id,
			values,
			voices,
			serviceLanguages
		);
		for ( const name of Object.keys( also ) ) {
			set( name, also[ name ] );
		}
	};

	const chooseBrowserLanguage = ( language ) => {
		set( 'language', language );
		set( 'voice', voiceForLanguage( language, values.voice, voices ) );
	};

	// A saved value is always offered, even when this browser does not have
	// it: the owner's computer is not the only device.
	const browserLanguages = languagesOf( voices );
	if ( values.language && ! browserLanguages.includes( values.language ) ) {
		browserLanguages.unshift( values.language );
	}
	const browserVoices = voices
		.filter( ( voice ) => voice.lang === values.language )
		.map( ( voice ) => voice.name );
	if ( values.voice && ! browserVoices.includes( values.voice ) ) {
		browserVoices.unshift( values.voice );
	}

	const naturalOptions = naturalLanguages( serviceLanguages );
	const wideSpeed = values.rate < 0.5 || values.rate > 2;
	const classicUrl = boot.classicUrl + classicHashFor( 'voice:voice' );

	return (
		<>
			<Section
				title={ __( 'What makes the sound', 'text-to-audio' ) }
				description={ __(
					'After you save a new engine, language or voice, each post gets audio in the new voice the next time it is played.',
					'text-to-audio'
				) }
			>
				<fieldset className="atlasvoice-tiles">
					<legend className="screen-reader-text">
						{ __( 'What makes the sound', 'text-to-audio' ) }
					</legend>
					{ ( grouped || tiles ).map( ( player ) => {
						const isGroup = player.group === 'own';
						const words =
							( grouped && groupedWords( player, natural ) ) ||
							engineWords( player, natural, hasEngineFill );
						const status = engineStatus( player, {
							natural,
							connected,
							pending,
							own: ownEngines,
						} );
						const checked = isGroup
							? ownInUse
							: player.id === playerId;
						const id =
							'atlasvoice-engine-' +
							( isGroup ? 'own' : player.id );

						return (
							// A locked tile is a way to the Connect card: a click
							// anywhere on it goes there. Keyboard users get the
							// same through the button in its text.
							// eslint-disable-next-line jsx-a11y/click-events-have-key-events, jsx-a11y/no-static-element-interactions
							<div
								key={ isGroup ? 'own' : player.id }
								className={
									'atlasvoice-tile' +
									( checked ? ' is-on' : '' )
								}
							>
								<input
									type="radio"
									id={ id }
									name="atlasvoice-engine"
									checked={ checked }
									aria-describedby={ id + '-text' }
									onChange={ () => chooseEngine( player.id ) }
								/>
								<label htmlFor={ id }>
									<b>{ words.title }</b>
									{ status && (
										<Chip
											tone={ status.tone || undefined }
											dot={ !! status.tone }
										>
											{ status.text }
										</Chip>
									) }
								</label>
								<p
									id={ id + '-text' }
									className="atlasvoice-weak atlasvoice-tile-text"
								>
									{ words.text }
								</p>
							</div>
						);
					} ) }
				</fieldset>
				{ grouped && ownInUse && (
					<div className="atlasvoice-section">
						<SelectControl
							__nextHasNoMarginBottom
							__next40pxDefaultSize
							label={ __( 'Provider', 'text-to-audio' ) }
							value={ String( playerId ) }
							options={ ownEngines.map( ( player ) => ( {
								label: providerLabel( player ),
								value: String( player.id ),
							} ) ) }
							onChange={ ( value ) =>
								chooseEngine( Number( value ) )
							}
						/>
						<ProviderNotice
							player={ inUse }
							onOpen={ () => go( 'voice:providers' ) }
						/>
					</div>
				) }
			</Section>

			{ readsInBrowser( inUse ) && (
				<Section
					title={ __( 'Language and voice', 'text-to-audio' ) }
					description={ __(
						'These are the voices of the browser you are using now. A visitor whose device does not have this voice hears another voice of the same language.',
						'text-to-audio'
					) }
				>
					<Card>
						<CardBody>
							{ voices.length === 0 && ! values.voice ? (
								<p className="atlasvoice-weak">
									{ __(
										'This browser offers no voices, so there is nothing to choose here. Visitors hear a voice of their own device.',
										'text-to-audio'
									) }
								</p>
							) : (
								<div className="atlasvoice-form atlasvoice-voice-form">
									<SelectControl
										__nextHasNoMarginBottom
										__next40pxDefaultSize
										label={ __(
											'Language',
											'text-to-audio'
										) }
										value={ values.language }
										options={ [
											...( values.language
												? []
												: [
														{
															value: '',
															label: __(
																'Choose a language',
																'text-to-audio'
															),
														},
												  ] ),
											...browserLanguages.map(
												( code ) => ( {
													value: code,
													label: code,
												} )
											),
										] }
										onChange={ chooseBrowserLanguage }
									/>
									<SelectControl
										__nextHasNoMarginBottom
										__next40pxDefaultSize
										label={ __( 'Voice', 'text-to-audio' ) }
										value={ values.voice }
										options={ [
											...( values.voice
												? []
												: [
														{
															value: '',
															label: __(
																'Choose a voice',
																'text-to-audio'
															),
														},
												  ] ),
											...browserVoices.map(
												( name ) => ( {
													value: name,
													label: name,
												} )
											),
										] }
										onChange={ ( value ) =>
											set( 'voice', value )
										}
									/>
									<RangeControl
										__nextHasNoMarginBottom
										__next40pxDefaultSize
										label={ __( 'Speed', 'text-to-audio' ) }
										help={ __(
											'1 is the normal speed.',
											'text-to-audio'
										) }
										value={ values.rate }
										// A speed saved outside the usual range keeps working.
										min={ wideSpeed ? 0.1 : 0.5 }
										max={ wideSpeed ? 10 : 2 }
										step={ 0.1 }
										onChange={ ( value ) =>
											set( 'rate', value ?? 1 )
										}
									/>
									<RangeControl
										__nextHasNoMarginBottom
										__next40pxDefaultSize
										label={ __(
											'Volume',
											'text-to-audio'
										) }
										value={ values.volume }
										min={ 0 }
										max={ 1 }
										step={ 0.1 }
										onChange={ ( value ) =>
											set( 'volume', value ?? 1 )
										}
									/>
									<SelectControl
										__nextHasNoMarginBottom
										__next40pxDefaultSize
										label={ __( 'Pitch', 'text-to-audio' ) }
										value={ String( values.pitch ) }
										options={ [
											{
												value: '0',
												label: __(
													'Lower',
													'text-to-audio'
												),
											},
											{
												value: '1',
												label: __(
													'Normal',
													'text-to-audio'
												),
											},
											{
												value: '2',
												label: __(
													'Higher',
													'text-to-audio'
												),
											},
										] }
										onChange={ ( value ) =>
											set( 'pitch', Number( value ) )
										}
									/>
									{ voices.length > 0 && (
										<div className="atlasvoice-actions">
											<Button
												variant="secondary"
												onClick={ () =>
													playSample( values )
												}
												__next40pxDefaultSize
											>
												{ __(
													'Play a sample',
													'text-to-audio'
												) }
											</Button>
										</div>
									) }
								</div>
							) }
						</CardBody>
					</Card>
				</Section>
			) }

			{ playerId === natural && (
				<Section
					title={ __( 'Language', 'text-to-audio' ) }
					description={ __(
						'AtlasVoice TTS has one voice for each language.',
						'text-to-audio'
					) }
				>
					<Card>
						<CardBody>
							<div className="atlasvoice-form atlasvoice-voice-form">
								<SelectControl
									__nextHasNoMarginBottom
									__next40pxDefaultSize
									label={ __( 'Language', 'text-to-audio' ) }
									value={ values.language }
									options={ [
										// A saved language the list does not know is kept and shown.
										...( naturalSpeaks(
											values.language,
											serviceLanguages
										)
											? []
											: [
													{
														value: values.language,
														label: values.language
															? sprintf(
																	/* translators: %s: a language code. */
																	__(
																		'%s (not offered any more)',
																		'text-to-audio'
																	),
																	values.language
															  )
															: __(
																	'Choose a language',
																	'text-to-audio'
															  ),
													},
											  ] ),
										...naturalOptions,
									] }
									onChange={ ( value ) =>
										set( 'language', value )
									}
								/>
							</div>
						</CardBody>
					</Card>
				</Section>
			) }

			{ /*
			 * The voices and settings of an engine that is not the free plugin's
			 * are the extension's (AtlasVoice Pro) to show. Free ships the place,
			 * never the form (wp.org guideline 5).
			 */ }
			{ inUse && inUse.pro && hasEngineFill && inUse.stores_audio && (
				<Slot
					name="voice.engine"
					fillProps={ {
						form,
						player: inUse,
						onSave: onExtensionSave,
					} }
				/>
			) }

			{ inUse && inUse.pro && ! hasEngineFill && (
				<Section
					title={ __( 'Language and voice', 'text-to-audio' ) }
					description={ __(
						'The voices of a Pro engine are chosen on the classic screen in this version.',
						'text-to-audio'
					) }
				>
					<Card>
						<CardBody>
							<Facts
								rows={ [
									[
										__( 'Language', 'text-to-audio' ),
										values.language,
									],
									[
										__( 'Voice', 'text-to-audio' ),
										values.voice.split( '::' ).pop(),
									],
								] }
							/>
							<div className="atlasvoice-actions">
								<Button
									variant="secondary"
									href={ classicUrl }
									__next40pxDefaultSize
								>
									{ __(
										'Change the voice on the classic screen',
										'text-to-audio'
									) }
								</Button>
							</div>
						</CardBody>
					</Card>
				</Section>
			) }
		</>
	);
}
