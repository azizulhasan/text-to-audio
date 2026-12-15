/**
 * TTS-347: the new admin screens show the free allowance the page was given
 * (Admin_App::boot_data() 'freeChars'), never a number written into a string.
 */
import { freeMonthlyChars, freeMonthlyCharsText } from './free-allowance';
import { getComparison } from '../screens/plans-data';

describe( 'free allowance', () => {
	afterEach( () => {
		delete window.atlasvoiceBoot;
	} );

	it( 'reads the number the page was given', () => {
		window.atlasvoiceBoot = { freeChars: 50000 };
		expect( freeMonthlyChars() ).toBe( 50000 );
		expect( freeMonthlyCharsText() ).toBe( ( 50000 ).toLocaleString() );
	} );

	it( 'is unknown, not invented, when the page gave none', () => {
		window.atlasvoiceBoot = {};
		expect( freeMonthlyChars() ).toBe( 0 );
		expect( freeMonthlyCharsText() ).toBe( '' );
	} );

	it( 'the plans table shows that number for the natural voice', () => {
		window.atlasvoiceBoot = { freeChars: 50000 };
		const row = getComparison()[ 1 ];
		expect( row[ 1 ] ).toBe(
			`${ ( 50000 ).toLocaleString() } characters a month`
		);
		expect( JSON.stringify( getComparison() ) ).not.toMatch( /100,000/ );
	} );
} );
