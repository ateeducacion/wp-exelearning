import { afterEach, expect, it, vi } from 'vitest';

async function load( host, frame ) {
	vi.stubGlobal( 'window', host );
	vi.stubGlobal( 'document', frame );
	vi.resetModules();
	await import( '../../assets/js/wp-exe-bridge.js' );
}

afterEach( () => vi.unstubAllGlobals() );

const origin = 'https://school.test';

it( 'relays only save shortcuts to the configured parent, leaving imports and exports to eXe', async () => {
	const parent = { postMessage: vi.fn() };
	const config = { attachmentId: 5 };
	const host = { parent, __EXE_EMBEDDING_CONFIG__: { parentOrigin: origin }, __WP_EXE_CONFIG__: config };
	const frame = { addEventListener: vi.fn() };
	await load( host, frame );
	expect( frame.addEventListener ).toHaveBeenCalledTimes( 1 );
	const [ type, onKey ] = frame.addEventListener.mock.calls[ 0 ];
	expect( type ).toBe( 'keydown' );
	const preventDefault = vi.fn();
	onKey( { key: 's', preventDefault } );
	onKey( { key: 'p', ctrlKey: true, preventDefault } );
	expect( parent.postMessage ).not.toHaveBeenCalled();
	onKey( { key: 's', ctrlKey: true, preventDefault } );
	onKey( { key: 'S', metaKey: true, preventDefault } );
	expect( preventDefault ).toHaveBeenCalledTimes( 2 );
	expect( host.wpExeBridge.config ).toBe( config );
	host.wpExeBridge.requestSave();
	expect( parent.postMessage ).toHaveBeenCalledTimes( 3 );
	for ( const call of parent.postMessage.mock.calls ) {
		expect( call ).toEqual( [ { source: 'wp-exe-editor', type: 'request-save' }, origin ] );
	}
} );

it( 'does not catch keys in a standalone page, an export worker or an unconfigured frame', async () => {
	const frame = { addEventListener: vi.fn() };
	const host = { __EXE_EMBEDDING_CONFIG__: { parentOrigin: origin } };
	host.parent = host;
	await load( host, frame );
	await load( { ...host, __EXE_EXPORT_MODE__: true }, frame );
	await load( {}, frame );
	expect( frame.addEventListener ).not.toHaveBeenCalled();
} );
