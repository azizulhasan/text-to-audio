/**
 * A picture of the player with a look (TTS-347): Player › Look shows the
 * look being edited, Home and Voice the saved one. It plays nothing.
 *
 * Its first button word, its icon and whether the icon shows come from the
 * saved button words (tta/v1/words), as on the site: a picture that ignored
 * them showed an icon the owner had turned off.
 */
import { __ } from '@wordpress/i18n';

import useRead from './use-read';

/**
 * What the button shows before it is pressed, from tta/v1/words.
 *
 * @param {Object|null} words The answer of tta/v1/words, or null.
 * @return {{text: string, svg: string, showIcon: boolean}} The first state.
 */
export function listenParts( words ) {
	const fallback = {
		text: __( 'Listen', 'text-to-audio' ),
		svg: '',
		showIcon: true,
	};
	// Players that play an audio file have no button with words.
	if ( ! words || ! words.applies || ! words.players ) {
		return fallback;
	}
	const listen = ( words.players[ words.player_id ] || {} ).listen || {};
	const icon = ( words.icons || [] ).find(
		( item ) => item.id === listen.icon
	);

	return {
		text: listen.text || fallback.text,
		svg: icon && typeof icon.svg === 'string' ? icon.svg : '',
		showIcon: !! words.show_icon,
	};
}

/**
 * The player as visitors see it.
 *
 * @param {Object}  props
 * @param {Object}  props.values The look (tta/v1/look).
 * @param {boolean} props.hover  Draw the hover colours.
 * @param {string}  props.label  What a screen reader hears.
 * @param {Object}  props.rest   Focus and pointer handlers, tabIndex.
 * @return {*} The picture.
 */
export default function PlayerPicture( {
	values,
	hover = false,
	label,
	...rest
} ) {
	const words = useRead(
		'tta/v1/words',
		( data ) => !! data && typeof data.show_icon === 'boolean'
	);
	const parts = listenParts( words );

	return (
		<div
			className="atlasvoice-look-player"
			// A picture of the player, not a control.
			role="img"
			aria-label={ label }
			{ ...rest }
			style={ {
				background: hover ? values.hover_background : values.background,
				color: hover ? values.hover_text : values.text,
				width: values.width + '%',
				height: values.height,
				fontSize: values.font_size,
				border: `${ values.border }px solid ${ values.border_color }`,
				borderRadius: values.radius,
				marginTop: values.margin_top,
				marginBottom: values.margin_bottom,
				marginLeft: values.margin_left,
				marginRight: values.margin_right,
			} }
		>
			{ parts.showIcon &&
				( parts.svg ? (
					<span
						className="atlasvoice-look-icon"
						aria-hidden="true"
						// An icon the plugin ships (TTA_Player_Icons::presets()),
						// never one a person typed in, as Player › Words shows it.
						// eslint-disable-next-line react/no-danger
						dangerouslySetInnerHTML={ { __html: parts.svg } }
					/>
				) : (
					<span aria-hidden="true">▶</span>
				) ) }
			<span>{ parts.text }</span>
		</div>
	);
}

/**
 * The player of an engine that saves audio (MP3), as visitors see it: a play
 * button, the title with the voice, a progress line and the time. It plays
 * nothing; it shows what the chosen engine looks like before it is saved.
 *
 * @param {Object}  props
 * @param {Object}  props.look     { background, text, radius } of the player.
 * @param {string}  props.voice    The engine or voice named in the title.
 * @param {boolean} props.download Draw the download button.
 * @param {string}  props.label    What a screen reader hears.
 * @param {boolean} props.hover    Draw the hover colours (Player › Look).
 * @param {Object}  props.rest     Focus and pointer handlers, tabIndex.
 * @return {*} The picture.
 */
export function AudioPlayerPicture( {
	look,
	voice,
	download = true,
	label,
	hover = false,
	...rest
} ) {
	const background =
		hover && look.hover_background
			? look.hover_background
			: look.background;
	const text = hover && look.hover_text ? look.hover_text : look.text;

	return (
		<div
			className="atlasvoice-audio-player"
			role="img"
			aria-label={ label }
			{ ...rest }
			style={ {
				background,
				color: text,
				borderRadius: Number( look.radius ) || 0,
			} }
		>
			<span
				className="atlasvoice-audio-play"
				style={ { background: text, color: background } }
				aria-hidden="true"
			>
				▶
			</span>
			<span className="atlasvoice-audio-mid">
				<span className="atlasvoice-audio-title">
					{ __( 'Listen to this article', 'text-to-audio' ) }
					{ voice && <span> · { voice }</span> }
				</span>
				<span className="atlasvoice-audio-line" aria-hidden="true" />
			</span>
			<span className="atlasvoice-audio-tools" aria-hidden="true">
				<span>4:05</span>
				<span className="atlasvoice-audio-chip">1×</span>
				{ download && <span className="atlasvoice-audio-chip">↓</span> }
			</span>
		</div>
	);
}
