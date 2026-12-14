/**
 * A picture of the player with a look (TTS-347): Player › Look shows the
 * look being edited, Home the saved one. It plays nothing.
 */
import { __ } from '@wordpress/i18n';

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
			<span aria-hidden="true">▶</span>
			<span>{ __( 'Listen', 'text-to-audio' ) }</span>
		</div>
	);
}
