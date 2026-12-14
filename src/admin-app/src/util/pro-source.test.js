import { fireEvent, render, screen } from '@testing-library/react';

import { ProNote } from '../shell/parts';
import { rememberProSource, withProSource } from './pro-source';

// TTS-347 gap 2: the pricing link says which Pro line sent the admin there.
describe( 'pro source', () => {
	afterEach( () => window.sessionStorage.clear() );

	it( 'puts the remembered source in utm_content', () => {
		rememberProSource( 'voice_providers' );
		expect(
			withProSource(
				'https://atlasaidev.com/pricing/?utm_source=wp&utm_content=pricing'
			)
		).toBe(
			'https://atlasaidev.com/pricing/?utm_source=wp&utm_content=voice_providers'
		);
	} );

	it( 'leaves the link alone without a source, and refuses odd text', () => {
		const url = 'https://atlasaidev.com/pricing/?utm_content=pricing';
		expect( withProSource( url ) ).toBe( url );
		rememberProSource( '"><script>' );
		expect( withProSource( url ) ).toBe( url );
		expect( withProSource( '' ) ).toBe( '' );
	} );

	it( 'is remembered when a Pro line is clicked', () => {
		const seePro = jest.fn();
		render(
			<ProNote from="voice_providers" onSeePro={ seePro }>
				Text
			</ProNote>
		);
		fireEvent.click( screen.getByRole( 'button', { name: 'See Pro' } ) );
		expect( seePro ).toHaveBeenCalledTimes( 1 );
		expect( withProSource( 'https://atlasaidev.com/p/' ) ).toBe(
			'https://atlasaidev.com/p/?utm_content=voice_providers'
		);
	} );
} );
