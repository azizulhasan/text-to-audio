import { __, sprintf } from '@wordpress/i18n';
import { Button, Notice } from '@wordpress/components';

import { useApp } from '../app-context';
import { formatDay } from '../screens/account-format';
import { rememberProSource, tagPlace } from '../util/pro-source';

/**
 * TTS-347 gap 5: the natural voice's monthly allowance, read from the boot
 * data (the saved usage; no call to the service on page load).
 *
 * @param {Object} boot Boot data with `usage` from usage_summary().
 * @return {Object|null} { band, percent, tone, left, resets } or null without a monthly limit.
 */
export function usageFromBoot( boot ) {
	const usage = boot?.usage;
	const limited = [ 'ok', 'heads', 'low', 'out' ];

	if (
		! usage ||
		! limited.includes( usage.band ) ||
		! ( usage.limit > 0 )
	) {
		return null;
	}

	const percent = Math.min(
		100,
		Math.max( 0, Math.round( ( usage.used / usage.limit ) * 100 ) )
	);
	const tone = { ok: 'ok', heads: 'warn', low: 'err', out: 'err' }[
		usage.band
	];

	return {
		band: usage.band,
		percent: usage.band === 'out' ? 100 : percent,
		tone,
		left: usage.left,
		resets: usage.resets_at
			? formatDay( new Date( usage.resets_at * 1000 ).toISOString() )
			: '',
	};
}

/**
 * A small meter in the status bar. From 80% it adds "See plans".
 *
 * @return {*} The meter, or nothing without a monthly limit.
 */
export function UsageMeter() {
	const { boot, go } = useApp();
	const usage = usageFromBoot( boot );

	if ( ! usage ) {
		return null;
	}

	return (
		<span
			className={
				'atlasvoice-status-item atlasvoice-usage is-' + usage.tone
			}
		>
			<Button
				variant="link"
				className="atlasvoice-usage-meter"
				onClick={ () => go( 'account:usage' ) }
				aria-label={ sprintf(
					/* translators: %d: a percentage. */
					__(
						'%d%% of the free AtlasVoice TTS characters used this month',
						'text-to-audio'
					),
					usage.percent
				) }
			>
				<span className="atlasvoice-usage-bar" aria-hidden="true">
					<span style={ { width: usage.percent + '%' } } />
				</span>
				<span aria-hidden="true">{ usage.percent + '%' }</span>
			</Button>
			{ usage.band !== 'ok' && (
				<Button
					variant="link"
					onClick={ () => {
						rememberProSource( 'status_usage' );
						go( 'account:plans' );
					} }
				>
					{ __( 'See plans', 'text-to-audio' ) }
				</Button>
			) }
		</span>
	);
}

/**
 * The warning on a screen that makes audio: at 95% and when used up, with the
 * upgrade link. The link's utm_content names the place and the band.
 *
 * @param {Object} props
 * @param {string} props.place Short name of the screen, e.g. "voice".
 * @return {*} The notice, or nothing below 95%.
 */
export function UsageNotice( { place } ) {
	const { boot } = useApp();
	const usage = usageFromBoot( boot );

	if ( ! usage || ( usage.band !== 'low' && usage.band !== 'out' ) ) {
		return null;
	}

	const out = usage.band === 'out';
	const upgrade = boot.upgrade || {};
	let text;
	if ( out ) {
		text = usage.resets
			? sprintf(
					/* translators: %s: a date such as "1 January". */
					__(
						'This month’s natural-voice characters are used. New audio uses the device voice until %s. Audio already made keeps playing.',
						'text-to-audio'
					),
					usage.resets
			  )
			: __(
					'This month’s natural-voice characters are used. New audio uses the device voice until the allowance resets. Audio already made keeps playing.',
					'text-to-audio'
			  );
	} else {
		text = sprintf(
			/* translators: %d: a percentage, e.g. 96. */
			__(
				'%d%% of this month’s natural-voice characters are used. When they run out, new audio uses the device voice until the allowance resets.',
				'text-to-audio'
			),
			usage.percent
		);
	}

	return (
		<div className="atlasvoice-notice-gap">
			<Notice
				status={ out ? 'error' : 'warning' }
				isDismissible={ false }
			>
				{ text }
				{ upgrade.url && upgrade.text && (
					<>
						{ ' ' }
						<Button
							variant="link"
							href={ tagPlace(
								upgrade.url,
								`${ place }_usage_${ usage.band }`
							) }
							target="_blank"
							rel="noopener noreferrer"
						>
							{ upgrade.text }
						</Button>
					</>
				) }
			</Notice>
		</div>
	);
}
