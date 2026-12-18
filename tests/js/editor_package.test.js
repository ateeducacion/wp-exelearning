// @vitest-environment node
import { execFileSync } from 'node:child_process';
import { cpSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { expect, it } from 'vitest';
import { artifactHash } from '../../assets/js/exe_external_media/verify.mjs';

it( 'checks player provenance in source checkouts and requires a matching editor for releases', () => {
	const root = join( __dirname, '../..' );
	const cwd = mkdtempSync( join( tmpdir(), 'exelearning-package-' ) );
	const player = join( cwd, 'assets/js/exe_external_media' );
	const bundled = join( cwd, 'dist/static/app/common/exe_external_media/dist' );
	const check = () => execFileSync( 'make', [ 'check-editor-viewer' ], { cwd, stdio: 'pipe' } );
	try {
		cpSync( join( root, 'Makefile' ), join( cwd, 'Makefile' ) );
		cpSync( join( root, 'assets/js/exe_external_media' ), player, { recursive: true } );
		execFileSync( 'make', [ 'verify-player' ], { cwd, stdio: 'pipe' } );
		cpSync( player, bundled, { recursive: true } );
		writeFileSync( join( cwd, 'dist/static/index.html' ), '<!doctype html>' );
		expect( check ).toThrow( /preview\.html/ );
		writeFileSync( join( cwd, 'dist/static/app/preview.html' ), '<!doctype html>' );
		check();

		const file = 'exe-external-media.manifest.json';
		const manifest = JSON.parse( readFileSync( join( player, file ), 'utf8' ) );
		manifest.libraryVersion += '-other';
		manifest.buildHash = artifactHash( manifest );
		writeFileSync( join( bundled, file ), JSON.stringify( manifest ) );
		expect( check ).toThrow( /builds differ/ );

		// Two identical, internally consistent copies still have to match the release pin.
		cpSync( join( bundled, file ), join( player, file ) );
		expect( check ).toThrow( /not the build you expected/ );
	} finally {
		rmSync( cwd, { recursive: true, force: true } );
	}
} );
