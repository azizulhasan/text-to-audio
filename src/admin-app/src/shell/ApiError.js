import { __ } from '@wordpress/i18n';
import { Button } from '@wordpress/components';
import { useState } from '@wordpress/element';

import {
	KIND_BLOCKED,
	KIND_NOT_JSON,
	KIND_NO_ANSWER,
	KIND_ROUTE_MISSING,
	KIND_SIGNED_OUT,
	supportLine,
} from '../api';
import { useApp } from '../app-context';
import { Empty, Pane, Scroll } from './parts';

/**
 * TTS-347: what each kind of failure means and what the admin can do, in
 * plain words. Only the causes that fit the failure are shown.
 *
 * @param {string} kind A failure kind from api.js.
 * @return {{title: string, cause: string, fix: string}} The text.
 */
export function explain( kind ) {
	switch ( kind ) {
		case KIND_NOT_JSON:
			return {
				title: __(
					'AtlasVoice can’t read your site’s answer',
					'text-to-audio'
				),
				cause: __(
					'WordPress answered with a page instead of data. This usually happens when another plugin or the theme prints a PHP notice, or when a login or firewall page is shown instead.',
					'text-to-audio'
				),
				fix: __(
					'Turn off showing PHP errors on screen (WP_DEBUG_DISPLAY in wp-config.php), or deactivate the plugin that prints the notice, then try again.',
					'text-to-audio'
				),
			};
		case KIND_BLOCKED:
			return {
				title: __( 'Your site’s REST API is blocked', 'text-to-audio' ),
				cause: __(
					'A security plugin, a firewall or your host refuses the WordPress REST API, which this screen needs.',
					'text-to-audio'
				),
				fix: __(
					'Allow the REST API for signed-in administrators in your security plugin, or ask your host to allow it, then try again.',
					'text-to-audio'
				),
			};
		case KIND_ROUTE_MISSING:
			return {
				title: __(
					'Your site’s REST API address doesn’t answer',
					'text-to-audio'
				),
				cause: __(
					'The address WordPress uses for its REST API was not found. The permalink rules may need saving again, or a plugin removed the API.',
					'text-to-audio'
				),
				fix: __(
					'Open Settings → Permalinks and click Save Changes without changing anything, then try again.',
					'text-to-audio'
				),
			};
		case KIND_SIGNED_OUT:
			return {
				title: __( 'Your login has expired', 'text-to-audio' ),
				cause: __(
					'WordPress signed you out, so it no longer accepts changes from this page.',
					'text-to-audio'
				),
				fix: __(
					'Log in again in a new tab, then try again here. Nothing you saved is lost.',
					'text-to-audio'
				),
			};
		case KIND_NO_ANSWER:
		default:
			return {
				title: __( 'Your site didn’t answer', 'text-to-audio' ),
				cause: __(
					'The browser got no answer at all. You may be offline, or the site mixes http and https addresses.',
					'text-to-audio'
				),
				fix: __(
					'Check your connection and that Settings → General uses the same https address you opened, then try again.',
					'text-to-audio'
				),
			};
	}
}

/**
 * Full "can't reach the site's API" state, shown in place of a screen when a
 * read fails site-wide. Rail and header stay, so the admin can still move on.
 *
 * @param {Object}   props
 * @param {Error}    props.failure The failure from api.js.
 * @param {Function} props.onRetry Loads the screen again.
 * @return {*} The state.
 */
export default function ApiError( { failure, onRetry } ) {
	const { boot } = useApp();
	const [ copied, setCopied ] = useState( false );
	const text = explain( failure.kind );
	const line = supportLine( boot, failure, window.location.protocol );

	const copy = async () => {
		try {
			await window.navigator.clipboard.writeText( line );
			setCopied( true );
		} catch ( error ) {
			// No clipboard (http page or old browser): the line stays selectable.
		}
	};

	return (
		<Pane canvas>
			<Scroll width={ 720 }>
				<div role="alert" className="atlasvoice-api-error">
					<Empty
						title={ text.title }
						action={
							<div className="atlasvoice-api-error-actions">
								<Button
									variant="primary"
									onClick={ onRetry }
									__next40pxDefaultSize
								>
									{ __( 'Try again', 'text-to-audio' ) }
								</Button>
								{ failure.kind === KIND_SIGNED_OUT &&
									boot.loginUrl && (
										<Button
											variant="secondary"
											href={ boot.loginUrl }
											target="_blank"
											rel="noopener noreferrer"
											__next40pxDefaultSize
										>
											{ __(
												'Log in again',
												'text-to-audio'
											) }
										</Button>
									) }
								{ boot.classicUrl && (
									<Button
										variant="tertiary"
										href={ boot.classicUrl }
										__next40pxDefaultSize
									>
										{ __(
											'Use the classic screens',
											'text-to-audio'
										) }
									</Button>
								) }
							</div>
						}
					>
						{ text.cause }
					</Empty>
					<p className="atlasvoice-api-error-fix">{ text.fix }</p>
					<div className="atlasvoice-api-error-support">
						<p>
							{ __(
								'Still stuck? Send this line to support. It holds no password or key.',
								'text-to-audio'
							) }
						</p>
						<code>{ line }</code>
						<div className="atlasvoice-api-error-actions">
							<Button
								variant="secondary"
								size="compact"
								onClick={ copy }
							>
								{ copied
									? __( 'Copied', 'text-to-audio' )
									: __( 'Copy', 'text-to-audio' ) }
							</Button>
							{ boot.supportUrl && (
								<Button
									variant="link"
									href={ boot.supportUrl }
									target="_blank"
									rel="noopener noreferrer"
								>
									{ __( 'Contact support', 'text-to-audio' ) }
								</Button>
							) }
						</div>
					</div>
				</div>
			</Scroll>
		</Pane>
	);
}
