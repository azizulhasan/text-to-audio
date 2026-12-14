/**
 * TTS-347 gap 9: the screens of AtlasVoice in WordPress's command palette
 * (Ctrl+K), and the main action of a screen in the header.
 */
import '@testing-library/jest-dom';
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { addFilter, removeAllFilters } from '@wordpress/hooks';

import { renderWithApp } from '../test-utils';
import { commandList, registerCommands } from './commands';
import HeaderAction from './HeaderAction';

/**
 * A stand-in for WordPress's command store.
 *
 * @return {Object} { commands, unregistered }.
 */
function fakeStore() {
	const store = { commands: [], unregistered: [] };
	window.wp = {
		data: {
			dispatch: ( name ) =>
				name === 'core/commands'
					? {
							registerCommand: ( command ) =>
								store.commands.push( command ),
							unregisterCommand: ( name2 ) =>
								store.unregistered.push( name2 ),
					  }
					: null,
		},
	};

	return store;
}

afterEach( () => {
	cleanup();
	delete window.wp;
	removeAllFilters( 'atlasvoice.slot.header.action' );
} );

describe( 'commandList', () => {
	it( 'names each screen and tab once, as AtlasVoice › …', () => {
		const list = commandList( { isPro: false, setupFinished: true } );

		const names = list.map( ( command ) => command.name );
		expect( new Set( names ).size ).toBe( names.length );
		expect( list ).toContainEqual( {
			name: 'atlasvoice/voice:pronunciation',
			label: 'AtlasVoice: Voice › Pronunciation',
			route: 'voice:pronunciation',
		} );
		// Setup is offered only until it is finished, as in the search box.
		expect( names ).not.toContain( 'atlasvoice/setup' );
	} );
} );

describe( 'registerCommands', () => {
	it( 'adds the screens to the palette and opens one when chosen', () => {
		const store = fakeStore();
		const go = jest.fn();
		const close = jest.fn();

		const undo = registerCommands( go, {
			isPro: false,
			setupFinished: true,
		} );
		const pronunciation = store.commands.find(
			( command ) => command.name === 'atlasvoice/voice:pronunciation'
		);
		pronunciation.callback( { close } );

		expect( close ).toHaveBeenCalled();
		expect( go ).toHaveBeenCalledWith( 'voice:pronunciation' );

		undo();
		expect( store.unregistered ).toEqual(
			store.commands.map( ( command ) => command.name )
		);
	} );

	it( 'does nothing on a WordPress without the palette', () => {
		window.wp = { data: { dispatch: () => null } };
		const undo = registerCommands( jest.fn(), { isPro: false } );

		expect( () => undo() ).not.toThrow();
	} );
} );

describe( 'HeaderAction', () => {
	it( 'opens the newest post from Home', () => {
		renderWithApp( <HeaderAction />, {
			hash: '#/overview',
			boot: { visitorUrl: 'https://site.test/the-old-mill/' },
		} );

		expect(
			screen.getByRole( 'link', { name: /View your newest post/ } )
		).toHaveAttribute( 'href', 'https://site.test/the-old-mill/' );
	} );

	it( 'offers no link without a web address', () => {
		renderWithApp( <HeaderAction />, {
			hash: '#/overview',
			boot: { visitorUrl: 'javascript:alert(1)' },
		} );

		expect( screen.queryByRole( 'link' ) ).toBeNull();
	} );

	it( 'opens the on-page picker from Page areas', async () => {
		window.open = jest.fn();
		window.fetch = jest.fn( () =>
			Promise.resolve( {
				ok: true,
				status: 200,
				json: async () => ( { url: 'https://site.test/?pick=1' } ),
			} )
		);
		renderWithApp( <HeaderAction />, { hash: '#/content/areas' } );

		fireEvent.click(
			screen.getByRole( 'button', { name: 'Pick it on a page' } )
		);
		await screen.findByRole( 'button', { name: 'Pick it on a page' } );
		await new Promise( ( resolve ) => setTimeout( resolve, 0 ) );

		expect( window.open ).toHaveBeenCalledWith(
			'https://site.test/?pick=1',
			'_blank',
			'noopener'
		);
		delete window.fetch;
	} );

	it( 'has no action on a screen without one, and lets an extension add it', () => {
		const { unmount } = renderWithApp( <HeaderAction />, {
			hash: '#/voice',
		} );
		expect( screen.queryByRole( 'button' ) ).toBeNull();
		unmount();

		addFilter( 'atlasvoice.slot.header.action', 'test', ( fills ) => [
			...fills,
			( { route } ) =>
				route.id === 'voice:voice' ? <button>Hear it</button> : null,
		] );
		renderWithApp( <HeaderAction />, { hash: '#/voice' } );
		expect(
			screen.getByRole( 'button', { name: 'Hear it' } )
		).toBeVisible();
	} );
} );

describe( 'render without the app', () => {
	it( 'keeps the stand-in store out of other tests', () => {
		render( <p>ok</p> );
		expect( window.wp ).toBeUndefined();
	} );
} );
