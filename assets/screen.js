/* global trimwiseAdmin */
( function ( wp ) {
	'use strict';

	var __ = wp.i18n.__;
	var sprintf = wp.i18n.sprintf;
	var apiFetch = wp.apiFetch;
	var app = document.getElementById( 'trimwise-app' );

	var state = {
		status: null,
		report: null,
		errors: [],
		plugins: null,
		busy: false,
		message: null,
		rulesCode: null,
		measure: null,
	};

	/* ---------- helpers ---------- */

	function esc( value ) {
		return String( value === null || value === undefined ? '' : value )
			.replace( /&/g, '&amp;' )
			.replace( /</g, '&lt;' )
			.replace( />/g, '&gt;' )
			.replace( /"/g, '&quot;' )
			.replace( /'/g, '&#039;' );
	}

	function kb( bytes ) {
		if ( ! bytes ) {
			return '—';
		}
		return ( bytes / 1024 ).toFixed( 1 ) + ' KB';
	}

	function ability( name, method, input ) {
		var options = { path: '/wp-abilities/v1/abilities/' + name + '/run', method: method };
		if ( input !== undefined ) {
			if ( method === 'GET' || method === 'DELETE' ) {
				options.path += '?input=' + encodeURIComponent( JSON.stringify( input ) );
			} else {
				options.data = { input: input };
			}
		}
		return apiFetch( options );
	}

	function setMessage( text, type ) {
		state.message = text ? { text: text, type: type || 'info' } : null;
		render();
	}

	function fail( error ) {
		state.busy = false;
		setMessage( ( error && error.message ) || __( 'Something went wrong.', 'trimwise' ), 'error' );
	}

	function previewUrl( url ) {
		return url + ( url.indexOf( '?' ) === -1 ? '?' : '&' ) + 'trimwise_preview=1';
	}

	function ownerLabel( owner ) {
		var parts = String( owner ).split( ':' );
		if ( parts[ 0 ] === 'plugin' ) {
			return sprintf( /* translators: %s: plugin folder name. */ __( 'Plugin: %s', 'trimwise' ), parts[ 1 ] );
		}
		if ( parts[ 0 ] === 'theme' ) {
			return sprintf( /* translators: %s: theme folder name. */ __( 'Theme: %s', 'trimwise' ), parts[ 1 ] );
		}
		return owner;
	}

	/* ---------- data ---------- */

	function loadAll() {
		return Promise.all( [
			ability( 'trimwise/get-status', 'GET' ),
			ability( 'trimwise/get-report', 'GET' ),
			ability( 'trimwise/get-test-errors', 'GET' ),
			ability( 'trimwise/get-measure', 'GET' ),
		] ).then( function ( results ) {
			state.status = results[ 0 ];
			state.report = results[ 1 ];
			state.errors = results[ 2 ];
			state.measure = results[ 3 ];
			render();
		} );
	}

	function runScan() {
		state.busy = true;
		state.rulesCode = null;
		setMessage( __( 'Building the list of pages…', 'trimwise' ) );
		ability( 'trimwise/start-scan', 'POST' )
			.then( function ( summary ) {
				return scanLoop( 0, summary.total );
			} )
			.then( function () {
				setMessage( __( 'Analyzing…', 'trimwise' ) );
				return ability( 'trimwise/analyze', 'POST' );
			} )
			.then( function () {
				state.busy = false;
				state.plugins = null;
				return loadAll();
			} )
			.then( function () {
				setMessage( __( 'Scan finished. Review the proposals below.', 'trimwise' ), 'success' );
			} )
			.catch( fail );
	}

	function scanLoop( done, total ) {
		setMessage( sprintf( /* translators: 1: pages visited, 2: total pages. */ __( 'Visiting pages: %1$d of %2$d…', 'trimwise' ), done, total ) );
		return ability( 'trimwise/scan-next', 'POST', {} ).then( function ( result ) {
			if ( result.finished ) {
				return result;
			}
			return scanLoop( result.done, result.total );
		} );
	}

	function setStatus( ids, status, thenMessage ) {
		if ( ! ids.length ) {
			setMessage( __( 'Select at least one row.', 'trimwise' ), 'error' );
			return Promise.resolve();
		}
		state.busy = true;
		render();
		return ability( 'trimwise/set-rule-status', 'POST', { ids: ids, status: status } )
			.then( function () {
				state.busy = false;
				return loadAll();
			} )
			.then( function () {
				if ( thenMessage ) {
					setMessage( thenMessage, 'success' );
				}
			} )
			.catch( fail );
	}

	function setTestMode( enabled ) {
		return ability( 'trimwise/set-test-mode', 'POST', { enabled: enabled } ).then( loadAll ).catch( fail );
	}

	function writeFile() {
		state.busy = true;
		render();
		ability( 'trimwise/write-rules-file', 'POST' )
			.then( function ( result ) {
				state.busy = false;
				if ( result.written ) {
					state.rulesCode = null;
					return loadAll().then( function () {
						setMessage( sprintf( /* translators: %s: file path. */ __( 'Rules file written: %s. Trimwise is no longer needed for these rules to work.', 'trimwise' ), result.path ), 'success' );
					} );
				}
				if ( result.deleted ) {
					return loadAll().then( function () {
						setMessage( __( 'No rule is applied, so the rules file was removed.', 'trimwise' ), 'success' );
					} );
				}
				state.rulesCode = result.code || null;
				setMessage( result.error, 'error' );
			} )
			.catch( fail );
	}

	function restoreRules( id ) {
		state.busy = true;
		state.rulesCode = null;
		render();
		ability( 'trimwise/restore-rules', 'POST', { id: id } )
			.then( function ( result ) {
				var file = result.rules_file;
				state.busy = false;
				return loadAll().then( function () {
					if ( file && file.error ) {
						state.rulesCode = file.code || null;
						setMessage( file.error, 'error' );
						return;
					}
					setMessage( __( 'Previous rules restored. The ones you had are still in the list, in case you want them back. If you use a page cache, clear it.', 'trimwise' ), 'success' );
				} );
			} )
			.catch( fail );
	}

	function runMeasure() {
		var step = function ( report ) {
			state.measure = report;
			if ( report.finished ) {
				state.busy = false;
				setMessage( __( 'Measurement finished.', 'trimwise' ), 'success' );
				return report;
			}
			setMessage( sprintf( /* translators: 1: pages measured, 2: total pages. */ __( 'Measuring pages: %1$d of %2$d…', 'trimwise' ), report.done, report.total ) );
			return ability( 'trimwise/measure-next', 'POST' ).then( step );
		};
		state.busy = true;
		setMessage( __( 'Preparing the measurement…', 'trimwise' ) );
		ability( 'trimwise/start-measure', 'POST' ).then( step ).catch( fail );
	}

	function loadPlugins() {
		state.busy = true;
		setMessage( __( 'Looking for traces of each plugin (content, data, front end)… This can take a minute the first time.', 'trimwise' ) );
		var step = function () {
			return ability( 'trimwise/get-plugin-usage', 'GET' ).then( function ( report ) {
				state.plugins = report.plugins;
				if ( ! report.complete ) {
					render();
					return step();
				}
				state.busy = false;
				setMessage( null );
			} );
		};
		step().catch( fail );
	}

	function selectedIds( scope ) {
		return Array.prototype.map.call(
			app.querySelectorAll( 'input[data-rule]:checked' + ( scope ? '[data-scope="' + scope + '"]' : '' ) ),
			function ( input ) {
				return input.getAttribute( 'data-rule' );
			}
		);
	}

	/* ---------- render ---------- */

	function render() {
		var html = '';
		if ( state.message ) {
			html += '<div class="notice notice-' + esc( state.message.type ) + ' inline"><p>' + esc( state.message.text ) + '</p></div>';
		}
		if ( ! state.status ) {
			app.innerHTML = html + '<p>' + esc( __( 'Loading…', 'trimwise' ) ) + '</p>';
			return;
		}
		html += renderScan();
		html += renderProposals();
		html += renderTest();
		html += renderApplied();
		html += renderMeasure();
		html += renderDoubtful();
		html += renderPlugins();
		app.innerHTML = html;
		app.classList.toggle( 'is-busy', state.busy );
	}

	function section( id, step, title, body ) {
		return '<section class="trimwise-card" id="' + id + '"><h2><span class="trimwise-step">' + esc( step ) + '</span>' + esc( title ) + '</h2>' + body + '</section>';
	}

	function renderScan() {
		var s = state.status.scan;
		var body = '<p>' + esc( __( 'Trimwise requests a sample of your pages as an anonymous visitor: the front page, posts and pages of every template, archives, search results and a 404 page.', 'trimwise' ) ) + '</p>';
		if ( s.started ) {
			body += '<p class="description">' + esc( sprintf( /* translators: 1: date and time, 2: pages visited, 3: total pages. */ __( 'Last scan: %1$s — %2$d of %3$d pages visited.', 'trimwise' ), new Date( s.started * 1000 ).toLocaleString(), s.done, s.total ) ) + '</p>';
		}
		if ( state.status.changes && state.status.changes.length ) {
			var changeLabels = {
				updated: /* translators: 1: plugin or theme name, 2: old version, 3: new version. */ __( '%1$s updated from %2$s to %3$s', 'trimwise' ),
				added: /* translators: %1$s: plugin or theme name. */ __( '%1$s activated', 'trimwise' ),
				removed: /* translators: %1$s: plugin or theme name. */ __( '%1$s deactivated', 'trimwise' ),
			};
			body += '<div class="notice notice-warning inline"><p>' + esc( __( 'Something has changed since the last scan. An update may need files it did not use before, so scan again:', 'trimwise' ) ) + '</p><ul class="trimwise-changes">';
			state.status.changes.forEach( function ( c ) {
				body += '<li>' + esc( sprintf( changeLabels[ c.change ], c.name, c.from, c.to ) ) + '</li>';
			} );
			body += '</ul></div>';
		}
		body += '<p><button type="button" class="button button-primary" data-action="scan"' + ( state.busy ? ' disabled' : '' ) + '>' + esc( s.started ? __( 'Scan again', 'trimwise' ) : __( 'Scan the site', 'trimwise' ) ) + '</button></p>';
		if ( state.report && state.report.errors && state.report.errors.length ) {
			body += '<details><summary>' + esc( sprintf( /* translators: %d: number of pages. */ __( '%d pages could not be analyzed', 'trimwise' ), state.report.errors.length ) ) + '</summary><ul>';
			state.report.errors.forEach( function ( e ) {
				body += '<li><a href="' + esc( e.url ) + '" target="_blank" rel="noopener">' + esc( e.url ) + '</a> — ' + esc( e.error ) + '</li>';
			} );
			body += '</ul></details>';
		}
		return section( 'trimwise-scan', '1', __( 'Scan', 'trimwise' ), body );
	}

	function renderProposals() {
		var report = state.report || {};
		var proposals = ( report.proposals || [] ).filter( function ( p ) {
			return p.status === 'proposed';
		} );
		var body;
		if ( ! report.generated ) {
			body = '<p>' + esc( __( 'Run a scan to get proposals.', 'trimwise' ) ) + '</p>';
			return section( 'trimwise-proposals', '2', __( 'Proposals', 'trimwise' ), body );
		}
		if ( ! proposals.length ) {
			body = '<p>' + esc( __( 'Nothing left to propose. Every asset is either used, being tested, applied or rejected.', 'trimwise' ) ) + '</p>';
			return section( 'trimwise-proposals', '2', __( 'Proposals', 'trimwise' ), body );
		}

		var total = proposals.reduce( function ( sum, p ) {
			return sum + ( p.size || 0 );
		}, 0 );
		body = '<p>' + esc( __( 'These files load on a type of page but nothing on any sampled page of that type uses them. High confidence: Trimwise found at least 3 things the file looks for, none is on the page, and the sampled pages cover the content of that type. Medium: fewer clues, too few pages sampled, or other scripts may rely on it. Start with high confidence.', 'trimwise' ) ) + '</p>';
		body += '<p class="description">' + esc( sprintf( /* translators: 1: number of proposals, 2: size in KB. */ __( '%1$d proposals, %2$s per page view in total across page types.', 'trimwise' ), proposals.length, kb( total ) ) ) + '</p>';
		body += '<p class="trimwise-actions">' +
			'<button type="button" class="button" data-action="select-high">' + esc( __( 'Select high confidence', 'trimwise' ) ) + '</button> ' +
			'<button type="button" class="button button-primary" data-action="test-selected">' + esc( __( 'Test selected', 'trimwise' ) ) + '</button> ' +
			'<button type="button" class="button" data-action="reject-selected">' + esc( __( 'Keep selected (reject)', 'trimwise' ) ) + '</button></p>';

		var byContext = {};
		proposals.forEach( function ( p ) {
			( byContext[ p.context ] = byContext[ p.context ] || [] ).push( p );
		} );
		Object.keys( byContext ).forEach( function ( context ) {
			var list = byContext[ context ];
			var info = ( report.contexts || {} )[ context ] || { label: context, urls: [] };
			body += '<details class="trimwise-context" open><summary><strong>' + esc( info.label ) + '</strong> <span class="description">' +
				esc( sprintf( /* translators: 1: number of files, 2: number of sample pages. */ __( '%1$d files · %2$d sample pages', 'trimwise' ), list.length, info.urls.length ) ) + '</span></summary>';
			if ( info.partial ) {
				body += '<p class="description">' + esc( __( 'The sampled pages do not cover all the content of this type: a page that was not sampled may need some of these files. Check it in test mode before applying anything.', 'trimwise' ) ) + '</p>';
			}
			body += '<table class="widefat striped"><thead><tr><td class="check-column"></td><th>' + esc( __( 'File', 'trimwise' ) ) + '</th><th>' + esc( __( 'From', 'trimwise' ) ) + '</th><th>' + esc( __( 'Size', 'trimwise' ) ) + '</th><th>' + esc( __( 'Confidence', 'trimwise' ) ) + '</th></tr></thead><tbody>';
			list.forEach( function ( p ) {
				body += '<tr><th class="check-column"><input type="checkbox" data-scope="proposed" data-rule="' + esc( p.id ) + '" data-confidence="' + esc( p.confidence ) + '" aria-label="' + esc( p.handle ) + '"></th>' +
					'<td><code>' + esc( p.handle ) + '</code> <span class="trimwise-type">' + esc( p.type === 'script' ? __( 'script', 'trimwise' ) : __( 'style', 'trimwise' ) ) + '</span>' +
					( p.everywhere ? ' <span class="trimwise-badge">' + esc( __( 'unused on every page type', 'trimwise' ) ) + '</span>' : '' ) +
					'<br><span class="description trimwise-src">' + esc( p.src ) + '</span></td>' +
					'<td>' + esc( ownerLabel( p.owner ) ) + '</td><td>' + esc( kb( p.size ) ) + '</td>' +
					'<td><span class="trimwise-confidence is-' + esc( p.confidence ) + '">' + esc( p.confidence === 'high' ? __( 'High', 'trimwise' ) : __( 'Medium', 'trimwise' ) ) + '</span>' +
					( p.library ? '<br><span class="description">' + esc( __( 'Other scripts may depend on it', 'trimwise' ) ) + '</span>' : '' ) + '</td></tr>';
			} );
			body += '</tbody></table>';
			body += sampleLinks( info.urls, false );
			body += '</details>';
		} );
		return section( 'trimwise-proposals', '2', __( 'Proposals', 'trimwise' ), body );
	}

	function sampleLinks( urls, preview ) {
		if ( ! urls || ! urls.length ) {
			return '';
		}
		var html = '<p class="description">' + esc( preview ? __( 'Open in test mode:', 'trimwise' ) : __( 'Sampled pages:', 'trimwise' ) ) + ' ';
		html += urls.slice( 0, 8 ).map( function ( url ) {
			return '<a href="' + esc( preview ? previewUrl( url ) : url ) + '" target="_blank" rel="noopener">' + esc( url.replace( trimwiseAdmin.homeUrl, '/' ) ) + '</a>';
		} ).join( ' · ' );
		if ( urls.length > 8 ) {
			html += ' ' + esc( sprintf( /* translators: %d: number of pages not listed. */ __( 'and %d more', 'trimwise' ), urls.length - 8 ) );
		}
		return html + '</p>';
	}

	function rulesIn( status ) {
		return ( ( state.report && state.report.rules ) || [] ).filter( function ( r ) {
			return r.status === status;
		} );
	}

	function contextLabel( key ) {
		var contexts = ( state.report && state.report.contexts ) || {};
		return contexts[ key ] ? contexts[ key ].label : key;
	}

	function rulesTable( rules, scope ) {
		var html = '<table class="widefat striped"><thead><tr><td class="check-column"></td><th>' + esc( __( 'File', 'trimwise' ) ) + '</th><th>' + esc( __( 'Page type', 'trimwise' ) ) + '</th><th>' + esc( __( 'From', 'trimwise' ) ) + '</th><th>' + esc( __( 'Size', 'trimwise' ) ) + '</th></tr></thead><tbody>';
		rules.forEach( function ( r ) {
			html += '<tr><th class="check-column"><input type="checkbox" data-scope="' + esc( scope ) + '" data-rule="' + esc( r.id ) + '" aria-label="' + esc( r.handle ) + '"></th>' +
				'<td><code>' + esc( r.handle ) + '</code> <span class="trimwise-type">' + esc( r.type === 'script' ? __( 'script', 'trimwise' ) : __( 'style', 'trimwise' ) ) + '</span></td>' +
				'<td>' + esc( contextLabel( r.context ) ) + '</td><td>' + esc( ownerLabel( r.owner ) ) + '</td><td>' + esc( kb( r.size ) ) + '</td></tr>';
		} );
		return html + '</tbody></table>';
	}

	function renderTest() {
		var testing = rulesIn( 'testing' );
		var on = state.status.test_mode;
		var body = '<p>' + esc( __( 'Rules under test apply only to you while test mode is on. Browse your site normally: Trimwise records any JavaScript error and shows it here. Also check visually that sliders, maps, forms, menus and pop-ups still work.', 'trimwise' ) ) + '</p>';
		body += '<p><label class="trimwise-toggle"><input type="checkbox" data-action="toggle-test"' + ( on ? ' checked' : '' ) + '> ' + esc( __( 'Test mode on for me', 'trimwise' ) ) + '</label></p>';

		if ( ! testing.length ) {
			body += '<p class="description">' + esc( __( 'No rule is being tested. Select proposals above and click "Test selected".', 'trimwise' ) ) + '</p>';
			return section( 'trimwise-test', '3', __( 'Test', 'trimwise' ), body );
		}

		body += rulesTable( testing, 'testing' );
		var contexts = {};
		testing.forEach( function ( r ) {
			contexts[ r.context ] = true;
		} );
		Object.keys( contexts ).forEach( function ( key ) {
			var info = ( state.report.contexts || {} )[ key ];
			if ( info ) {
				body += '<p><strong>' + esc( info.label ) + '</strong></p>' + sampleLinks( info.urls, true );
			}
		} );

		body += '<h3>' + esc( sprintf( /* translators: %d: number of errors. */ __( 'JavaScript errors recorded (%d)', 'trimwise' ), state.errors.length ) ) + '</h3>';
		if ( state.errors.length ) {
			body += '<table class="widefat striped"><thead><tr><th>' + esc( __( 'Error', 'trimwise' ) ) + '</th><th>' + esc( __( 'Page', 'trimwise' ) ) + '</th></tr></thead><tbody>';
			state.errors.forEach( function ( e ) {
				body += '<tr><td><code>' + esc( e.message ) + '</code>' + ( e.source ? '<br><span class="description">' + esc( e.source + ( e.line ? ':' + e.line : '' ) ) + '</span>' : '' ) + '</td>' +
					'<td><a href="' + esc( e.url ) + '" target="_blank" rel="noopener">' + esc( e.url.replace( trimwiseAdmin.homeUrl, '/' ) ) + '</a><br><span class="description">' + esc( contextLabel( e.context ) ) + '</span></td></tr>';
			} );
			body += '</tbody></table><p><button type="button" class="button" data-action="clear-errors">' + esc( __( 'Clear errors', 'trimwise' ) ) + '</button></p>';
			body += '<p class="description">' + esc( __( 'An error on a page type usually means one of the rules for that type is wrong. Send the rules of that page type back to proposals, or reject them, and test again.', 'trimwise' ) ) + '</p>';
		} else {
			body += '<p class="description">' + esc( __( 'None so far.', 'trimwise' ) ) + '</p>';
		}

		body += '<p class="trimwise-actions">' +
			'<button type="button" class="button button-primary" data-action="apply-selected">' + esc( __( 'Apply selected', 'trimwise' ) ) + '</button> ' +
			'<button type="button" class="button" data-action="back-selected" data-scope="testing">' + esc( __( 'Back to proposals', 'trimwise' ) ) + '</button> ' +
			'<button type="button" class="button" data-action="reject-testing">' + esc( __( 'Keep selected (reject)', 'trimwise' ) ) + '</button></p>';
		return section( 'trimwise-test', '3', __( 'Test', 'trimwise' ), body );
	}

	function renderApplied() {
		var applied = rulesIn( 'applied' );
		var file = state.status.rules_file;
		var body = '';
		if ( ! applied.length && ! file.exists ) {
			body = '<p>' + esc( __( 'Nothing applied yet. Applied rules are written to a standalone file that keeps working after you delete Trimwise.', 'trimwise' ) ) + '</p>' + renderHistory();
			return section( 'trimwise-applied', '4', __( 'Apply', 'trimwise' ), body );
		}
		if ( applied.length ) {
			body += rulesTable( applied, 'applied' );
		}
		body += '<p>' + ( file.exists ?
			esc( sprintf( /* translators: %s: file path. */ __( 'Rules file: %s', 'trimwise' ), file.path ) ) :
			esc( __( 'The rules file has not been written yet. Until then Trimwise applies these rules itself.', 'trimwise' ) ) ) + '</p>';
		body += '<p class="trimwise-actions">' +
			'<button type="button" class="button button-primary" data-action="write-file">' + esc( file.exists ? __( 'Rewrite rules file', 'trimwise' ) : __( 'Write rules file', 'trimwise' ) ) + '</button> ' +
			( applied.length ? '<button type="button" class="button" data-action="back-applied">' + esc( __( 'Back to testing', 'trimwise' ) ) + '</button> ' : '' ) +
			'</p>';
		if ( state.rulesCode ) {
			body += '<p>' + esc( __( 'Save this code as wp-content/mu-plugins/trimwise-rules.php:', 'trimwise' ) ) + '</p><textarea class="large-text code" rows="12" readonly>' + esc( state.rulesCode ) + '</textarea>';
		}
		body += '<p class="description">' + esc( __( 'Once the file is written you can deactivate and delete Trimwise. To switch the rules off later: add ?trimwise_off=1 to a URL while logged in, add define( \'TRIMWISE_DISABLE_RULES\', true ); to wp-config.php, or delete the file.', 'trimwise' ) ) + '</p>' + renderHistory();
		return section( 'trimwise-applied', '4', __( 'Apply', 'trimwise' ), body );
	}

	function renderHistory() {
		var list = ( state.report && state.report.history ) || [];
		if ( ! list.length ) {
			return '';
		}
		var body = '<details class="trimwise-history"><summary>' + esc( sprintf( /* translators: %d: number of previous sets of rules. */ __( 'Previous rules (%d)', 'trimwise' ), list.length ) ) + '</summary>' +
			'<p class="description">' + esc( __( 'Each time the applied rules change, the ones you had are kept here. When you go back to them, the rules they did not include return to testing.', 'trimwise' ) ) + '</p>' +
			'<table class="widefat striped"><thead><tr><th>' + esc( __( 'In use until', 'trimwise' ) ) + '</th><th>' + esc( __( 'Rules', 'trimwise' ) ) + '</th><th>' + esc( __( 'Compared with now', 'trimwise' ) ) + '</th><td></td></tr></thead><tbody>';
		list.forEach( function ( h ) {
			var same = ! h.adds && ! h.removes;
			var date = new Date( h.until * 1000 ).toLocaleString();
			body += '<tr><td>' + esc( date ) + '</td><td>' + esc( h.rules ) + '</td><td>' +
				esc( same ? __( 'The same rules', 'trimwise' ) : sprintf( /* translators: 1: rules applied again, 2: rules no longer applied. */ __( '%1$d more, %2$d fewer', 'trimwise' ), h.adds, h.removes ) ) + '</td><td>' +
				( same ? '' : '<button type="button" class="button" data-action="restore" data-id="' + esc( h.id ) + '" aria-label="' + esc( sprintf( /* translators: %s: date and time. */ __( 'Go back to the rules in use until %s', 'trimwise' ), date ) ) + '">' + esc( __( 'Go back to these', 'trimwise' ) ) + '</button>' ) + '</td></tr>';
		} );
		return body + '</tbody></table></details>';
	}

	function measureCell( totals, before ) {
		var saved = before ? before.size - totals.size : 0;
		var html = '<td>' + esc( sprintf( /* translators: 1: number of files, 2: size in KB. */ __( '%1$d files · %2$s', 'trimwise' ), totals.scripts + totals.styles, kb( totals.size ) ) );
		if ( totals.compressed ) {
			html += '<br><span class="description">' + esc( sprintf( /* translators: %s: size in KB. */ __( '%s compressed', 'trimwise' ), kb( totals.compressed ) ) ) + '</span>';
		}
		if ( saved > 0 ) {
			html += '<br><span class="trimwise-badge">' + esc( sprintf( /* translators: 1: number of files, 2: size in KB, 3: percentage. */ __( '%1$d fewer files, −%2$s (%3$d%%)', 'trimwise' ), before.scripts + before.styles - totals.scripts - totals.styles, kb( saved ), Math.round( saved * 100 / before.size ) ) ) + '</span>';
		} else if ( before ) {
			html += '<br><span class="description">' + esc( __( 'No savings', 'trimwise' ) ) + '</span>';
		}
		return html + '</td>';
	}

	function renderMeasure() {
		if ( ! rulesIn( 'testing' ).length && ! rulesIn( 'applied' ).length ) {
			return '';
		}
		var m = state.measure || { items: [] };
		var body = '<p>' + esc( __( 'Trimwise requests a page of each type with rules, with and without them, and adds up the scripts and styles it loads.', 'trimwise' ) ) + '</p>';
		if ( m.measured ) {
			body += '<p class="description">' + esc( sprintf( /* translators: %s: date and time. */ __( 'Last measurement: %s', 'trimwise' ), new Date( m.measured * 1000 ).toLocaleString() ) ) + '</p>';
			if ( m.outdated && ! state.busy ) {
				body += '<div class="notice notice-warning inline"><p>' + esc( __( 'The rules have changed since this measurement. Measure again.', 'trimwise' ) ) + '</p></div>';
			}
			body += '<table class="widefat striped"><thead><tr><th>' + esc( __( 'Page type', 'trimwise' ) ) + '</th><th>' + esc( __( 'Without rules', 'trimwise' ) ) + '</th><th>' + esc( __( 'With the applied rules', 'trimwise' ) ) + '</th>' +
				( m.testing ? '<th>' + esc( __( 'Adding the ones under test', 'trimwise' ) ) + '</th>' : '' ) + '</tr></thead><tbody>';
			m.items.forEach( function ( item ) {
				body += '<tr><td><strong>' + esc( item.label ) + '</strong>' + ( item.url ? '<br><a href="' + esc( item.url ) + '" target="_blank" rel="noopener">' + esc( item.url.replace( trimwiseAdmin.homeUrl, '/' ) ) + '</a>' : '' ) + '</td>';
				if ( item.status === 'done' ) {
					body += measureCell( item.before ) + measureCell( item.applied, item.before ) + ( m.testing ? measureCell( item.testing, item.before ) : '' );
				} else {
					body += '<td colspan="' + ( m.testing ? 3 : 2 ) + '">' + esc( item.error || __( 'Pending', 'trimwise' ) ) + '</td>';
				}
				body += '</tr>';
			} );
			body += '</tbody></table><p class="description">' + esc( __( 'Compressed is an estimate of what travels to the browser if your server compresses files. The size of files from other servers is not included.', 'trimwise' ) ) + '</p>';
		}
		body += '<p><button type="button" class="button" data-action="measure"' + ( state.busy ? ' disabled' : '' ) + '>' + esc( m.measured ? __( 'Measure again', 'trimwise' ) : __( 'Measure the savings', 'trimwise' ) ) + '</button></p>';
		return section( 'trimwise-measure', '5', __( 'Savings', 'trimwise' ), body );
	}

	function renderDoubtful() {
		var list = ( state.report && state.report.doubtful ) || [];
		if ( ! list.length ) {
			return '';
		}
		var body = '<p>' + esc( __( 'Trimwise could not tell whether these files are used: they come from another server or contain nothing it recognises. They are not proposed.', 'trimwise' ) ) + '</p><ul class="trimwise-list">';
		list.forEach( function ( d ) {
			body += '<li><code>' + esc( d.handle ) + '</code> <span class="trimwise-type">' + esc( d.type === 'script' ? __( 'script', 'trimwise' ) : __( 'style', 'trimwise' ) ) + '</span> — ' + esc( ownerLabel( d.owner ) ) + ' · ' + esc( kb( d.size ) ) + '<br><span class="description trimwise-src">' + esc( d.src ) + '</span></li>';
		} );
		body += '</ul>';
		return '<section class="trimwise-card"><details><summary><h2 class="trimwise-inline">' + esc( sprintf( /* translators: %d: number of files. */ __( 'Could not decide (%d)', 'trimwise' ), list.length ) ) + '</h2></summary>' + body + '</details></section>';
	}

	function renderPlugins() {
		var body = '<p>' + esc( __( 'Traces of use for each active plugin: its shortcodes, blocks and widgets in your content, the data it keeps in the database, its files and comments on the front end, and other plugins that need it.', 'trimwise' ) ) + '</p>' +
			'<p class="description">' + esc( __( '"No traces found" does not mean the plugin is unused: it may only work in the admin, keep settings or run tasks in the background. Check it before removing it.', 'trimwise' ) ) + '</p>';
		if ( ! state.plugins ) {
			body += '<p><button type="button" class="button" data-action="plugins">' + esc( __( 'Check plugins', 'trimwise' ) ) + '</button></p>';
			return section( 'trimwise-plugins', '+', __( 'Plugin usage', 'trimwise' ), body );
		}
		var labels = {
			no_evidence: __( 'No traces found', 'trimwise' ),
			pending: __( 'Checking…', 'trimwise' ),
			in_use: __( 'Traces of use', 'trimwise' ),
		};
		var dataLabels = {
			table: /* translators: 1: database table name, 2: number of rows. */ __( 'Table %1$s: %2$d rows', 'trimwise' ),
			postmeta: /* translators: 1: meta key prefix, 2: number of posts. */ __( 'Data %1$s in %2$d posts', 'trimwise' ),
			termmeta: /* translators: 1: meta key prefix, 2: number of terms. */ __( 'Data %1$s in %2$d terms', 'trimwise' ),
			usermeta: /* translators: 1: meta key prefix, 2: number of users. */ __( 'Data %1$s in %2$d users', 'trimwise' ),
			option: /* translators: 1: option name, 2: size in KB. */ __( 'Saved data %1$s: %2$d KB', 'trimwise' ),
			gateway: /* translators: 1: payment method name, 2: number of orders. */ __( 'Payment method %1$s: %2$d orders', 'trimwise' ),
		};
		body += '<table class="widefat striped"><thead><tr><th>' + esc( __( 'Plugin', 'trimwise' ) ) + '</th><th>' + esc( __( 'Result', 'trimwise' ) ) + '</th><th>' + esc( __( 'Evidence', 'trimwise' ) ) + '</th></tr></thead><tbody>';
		state.plugins.forEach( function ( p ) {
			var evidence = [];
			var unused = [];
			p.required_by.forEach( function ( name ) {
				evidence.push( esc( sprintf( /* translators: %s: plugin name. */ __( 'Required by %s', 'trimwise' ), name ) ) );
			} );
			p.signatures.forEach( function ( text ) {
				evidence.push( esc( sprintf( /* translators: %s: text of an HTML comment. */ __( 'Appears in the page code: "%s"', 'trimwise' ), text ) ) );
			} );
			p.data.forEach( function ( item ) {
				( item.uses ? evidence : unused ).push( esc( sprintf( dataLabels[ item.kind ] || '%1$s: %2$d', item.name, item.uses ) ) );
			} );
			[ 'shortcodes', 'blocks', 'widgets', 'elementor' ].forEach( function ( kind ) {
				p[ kind ].forEach( function ( item ) {
					( item.uses ? evidence : unused ).push( esc( item.name ) + ': ' + esc( sprintf( /* translators: %d: number of uses. */ __( '%d uses', 'trimwise' ), item.uses ) ) );
				} );
			} );
			if ( p.frontend.assets ) {
				( p.frontend.used ? evidence : unused ).push( esc( sprintf( /* translators: 1: number of files, 2: number of files used. */ __( '%1$d front-end files, %2$d used', 'trimwise' ), p.frontend.assets, p.frontend.used ) ) );
			}
			var detail = evidence.join( '<br>' );
			if ( unused.length ) {
				detail += ( detail ? '<br>' : '' ) + '<span class="description">' + esc( __( 'Not used:', 'trimwise' ) ) + ' ' + unused.join( ', ' ) + '</span>';
			}
			body += '<tr><td><strong>' + esc( p.name ) + '</strong><br><span class="description">' + esc( p.version ) + '</span></td>' +
				'<td><span class="trimwise-verdict is-' + esc( p.verdict ) + '">' + esc( labels[ p.verdict ] ) + '</span></td>' +
				'<td>' + ( detail ? '<details><summary>' + esc( sprintf( /* translators: %d: number of traces of use. */ __( '%d traces', 'trimwise' ), evidence.length ) ) + '</summary>' + detail + '</details>' : '—' ) + '</td></tr>';
		} );
		body += '</tbody></table>';
		return section( 'trimwise-plugins', '+', __( 'Plugin usage', 'trimwise' ), body );
	}

	/* ---------- events ---------- */

	app.addEventListener( 'click', function ( event ) {
		var button = event.target.closest( '[data-action]' );
		if ( ! button || state.busy || button.tagName === 'INPUT' ) {
			return;
		}
		switch ( button.getAttribute( 'data-action' ) ) {
			case 'scan':
				runScan();
				break;
			case 'select-high':
				app.querySelectorAll( 'input[data-scope="proposed"]' ).forEach( function ( input ) {
					input.checked = input.getAttribute( 'data-confidence' ) === 'high';
				} );
				break;
			case 'test-selected':
				setStatus( selectedIds( 'proposed' ), 'testing', __( 'Rules moved to testing and test mode switched on for you. Open the sample pages below and check them.', 'trimwise' ) ).then( function () {
					if ( ! state.status.test_mode ) {
						return setTestMode( true );
					}
				} );
				break;
			case 'reject-selected':
				setStatus( selectedIds( 'proposed' ), 'rejected' );
				break;
			case 'apply-selected':
				setStatus( selectedIds( 'testing' ), 'applied', __( 'Rules applied. Write the rules file to make them independent from Trimwise.', 'trimwise' ) );
				break;
			case 'back-selected':
				setStatus( selectedIds( 'testing' ), 'none' );
				break;
			case 'reject-testing':
				setStatus( selectedIds( 'testing' ), 'rejected' );
				break;
			case 'back-applied':
				setStatus( selectedIds( 'applied' ), 'testing' );
				break;
			case 'clear-errors':
				ability( 'trimwise/clear-test-errors', 'DELETE' ).then( loadAll ).catch( fail );
				break;
			case 'write-file':
				writeFile();
				break;
			case 'restore':
				restoreRules( button.getAttribute( 'data-id' ) );
				break;
			case 'measure':
				runMeasure();
				break;
			case 'plugins':
				loadPlugins();
				break;
		}
	} );

	app.addEventListener( 'change', function ( event ) {
		if ( event.target.getAttribute( 'data-action' ) === 'toggle-test' ) {
			setTestMode( event.target.checked );
		}
	} );

	render();
	loadAll().catch( fail );
} )( window.wp );
