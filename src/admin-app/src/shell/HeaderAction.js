/**
 * The main action of a screen, at the end of the header (TTS-347): the one
 * thing people most often do there. A screen has one or none; an extension
 * adds its own through the "header.action" place, which gets the route.
 */
import { __ } from '@wordpress/i18n';
import { Button } from '@wordpress/components';

import { useApp } from '../app-context';
import Slot from '../extend/Slot';
import { safeLink } from '../help/topics';
import { AppIcon } from './parts';
import usePicker from './use-picker';

/**
 * Page areas: pick the article text on a real page.
 *
 * @return {*} The button.
 */
function PickOnPage() {
	const { opening, openPicker } = usePicker();

	return (
		<Button
			variant="secondary"
			size="compact"
			isBusy={ opening }
			disabled={ opening }
			accessibleWhenDisabled={ opening }
			onClick={ openPicker }
		>
			{ __( 'Pick it on a page', 'text-to-audio' ) }
		</Button>
	);
}

/**
 * Home: the newest post, as visitors see it.
 *
 * @return {*} The link, or nothing without one.
 */
function ViewNewestPost() {
	const { boot } = useApp();
	const url = safeLink( boot.visitorUrl );

	return url ? (
		<Button
			variant="secondary"
			size="compact"
			href={ url }
			target="_blank"
			rel="noreferrer"
			icon={ <AppIcon name="external" /> }
			iconPosition="right"
		>
			{ __( 'View your newest post', 'text-to-audio' ) }
		</Button>
	) : null;
}

/** The built-in actions, by route. */
const ACTIONS = {
	overview: ViewNewestPost,
	'content:areas': PickOnPage,
};

/**
 * @return {*} The action of the screen in front, and any an extension adds.
 */
export default function HeaderAction() {
	const { route } = useApp();
	const Action = ACTIONS[ route.id ];

	return (
		<>
			{ Action && <Action /> }
			<Slot name="header.action" fillProps={ { route } } />
		</>
	);
}
