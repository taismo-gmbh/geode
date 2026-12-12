/**
 * GEODE: Search Console data through Site Kit by Google (includes/Modules/Connections/SearchConsole.php).
 * Fills the boxes .geode-gsc[data-path] (overview: loads at once; editor: loads when the section is opened) with data
 * from Site Kit's own REST route. wp.apiFetch sends the nonce of the logged-in user, Site Kit checks the rights and
 * uses the Google account connected in Site Kit. GEODE keeps no Google access and stores nothing.
 * Values are written with textContent only; page addresses become links only for http(s).
 *
 * @package Geode
 */
( function () {
	'use strict';
	if ( ! window.wp || ! window.wp.apiFetch || ! window.URLSearchParams || ! window.Promise ) {
		return;
	}

	function format( value, options ) {
		try {
			return new Intl.NumberFormat( document.documentElement.lang || undefined, options ).format( value );
		} catch ( e ) {
			return String( value );
		}
	}
	var STYLE = {
		count: { maximumFractionDigits: 0 },
		percent: { style: 'percent', minimumFractionDigits: 1, maximumFractionDigits: 1 },
		decimal: { minimumFractionDigits: 1, maximumFractionDigits: 1 }
	};
	var METRICS = { clicks: 'count', impressions: 'count', ctr: 'percent', position: 'decimal' };

	/* Totals of a request without dimensions: one row, or none (null or []) without data. */
	function totals( rows ) {
		var row = Array.isArray( rows ) && rows.length && rows[ 0 ] ? rows[ 0 ] : {};
		var impressions = Number( row.impressions ) || 0;
		return {
			clicks: Number( row.clicks ) || 0,
			impressions: impressions,
			ctr: impressions ? Number( row.ctr ) || 0 : null,
			position: impressions ? Number( row.position ) || 0 : null
		};
	}

	function show( box, metric, value ) {
		return null === value ? box.getAttribute( 'data-l-none' ) : format( value, STYLE[ METRICS[ metric ] ] );
	}

	/* Change against the period before: relative for clicks, impressions and CTR, in positions for the position. */
	function change( metric, now, before ) {
		if ( null === now || null === before ) {
			return null;
		}
		if ( 'position' === metric ) {
			var diff = Math.round( ( now - before ) * 10 ) / 10;
			return { text: ( diff > 0 ? '+' : '' ) + format( diff, STYLE.decimal ), better: diff < 0, worse: diff > 0 };
		}
		if ( ! before ) {
			return null;
		}
		var rate = ( now - before ) / before;
		var rounded = Math.round( rate * 1000 ) / 1000;
		return { text: ( rounded > 0 ? '+' : '' ) + format( rounded, STYLE.percent ), better: rounded > 0, worse: rounded < 0 };
	}

	function tile( box, metric, now, before ) {
		var el = box.querySelector( '.geode-gsc-tile[data-metric="' + metric + '"]' );
		if ( ! el ) {
			return;
		}
		el.querySelector( '.geode-gsc-value' ).textContent = show( box, metric, now );
		var diff = change( metric, now, before );
		var span = el.querySelector( '.geode-gsc-change' );
		span.textContent = diff ? diff.text : '';
		span.className = 'geode-gsc-change' + ( diff && diff.better ? ' is-better' : '' ) + ( diff && diff.worse ? ' is-worse' : '' );
		el.querySelector( '.geode-gsc-before' ).textContent = box.getAttribute( 'data-l-before' ).replace( '%s', show( box, metric, before ) );
	}

	/* Page address without the own host, so the table stays readable. */
	function shortUrl( url ) {
		try {
			var parsed = new URL( url );
			return parsed.host === window.location.host ? parsed.pathname + parsed.search : url;
		} catch ( e ) {
			return url;
		}
	}

	function cell( row, text, className ) {
		var td = document.createElement( 'td' );
		td.textContent = text;
		if ( className ) {
			td.className = className;
		}
		row.appendChild( td );
		return td;
	}

	function table( box, dimension, rows ) {
		var body = box.querySelector( 'table[data-dimension="' + dimension + '"] tbody' );
		if ( ! body ) {
			return;
		}
		body.textContent = '';
		rows = Array.isArray( rows ) ? rows : [];
		if ( ! rows.length ) {
			var empty = document.createElement( 'tr' );
			cell( empty, box.getAttribute( 'data-l-empty' ) ).colSpan = 5;
			body.appendChild( empty );
			return;
		}
		rows.forEach( function ( row ) {
			var key = row && Array.isArray( row.keys ) && null !== row.keys[ 0 ] && undefined !== row.keys[ 0 ] ? String( row.keys[ 0 ] ) : '';
			var values = totals( [ row ] );
			var tr = document.createElement( 'tr' );
			var first = cell( tr, '' );
			if ( 'page' === dimension && /^https?:\/\//i.test( key ) ) {
				var link = document.createElement( 'a' );
				link.href = key;
				link.textContent = shortUrl( key );
				first.appendChild( link );
			} else {
				first.textContent = key;
			}
			[ 'clicks', 'impressions', 'ctr', 'position' ].forEach( function ( metric ) {
				cell( tr, show( box, metric, values[ metric ] ), 'num' );
			} );
			body.appendChild( tr );
		} );
	}

	function message( box, text, error ) {
		var el = box.querySelector( '.geode-gsc-message' );
		if ( ! el ) {
			return;
		}
		el.textContent = text;
		el.hidden = '' === text;
		el.className = 'geode-gsc-message' + ( error ? ' is-error' : '' );
	}

	function load( box ) {
		if ( box.getAttribute( 'data-loaded' ) ) {
			return;
		}
		box.setAttribute( 'data-loaded', 'loading' );
		var url = box.getAttribute( 'data-url' ) || '';
		var dimensions = ( box.getAttribute( 'data-dimensions' ) || '' ).split( ',' ).filter( Boolean );
		function request( start, end, dimension ) {
			var params = new URLSearchParams();
			params.set( 'startDate', start );
			params.set( 'endDate', end );
			if ( dimension ) {
				params.set( 'dimensions', dimension );
				params.set( 'limit', box.getAttribute( 'data-rows' ) || '10' );
			}
			if ( url ) {
				params.set( 'url', url );
			}
			return window.wp.apiFetch( { path: box.getAttribute( 'data-path' ) + '?' + params.toString() } );
		}
		var start = box.getAttribute( 'data-start' );
		var end = box.getAttribute( 'data-end' );
		var jobs = [ request( start, end ), request( box.getAttribute( 'data-prev-start' ), box.getAttribute( 'data-prev-end' ) ) ];
		dimensions.forEach( function ( dimension ) {
			jobs.push( request( start, end, dimension ) );
		} );
		Promise.all( jobs ).then( function ( results ) {
			var now = totals( results[ 0 ] );
			var before = totals( results[ 1 ] );
			Object.keys( METRICS ).forEach( function ( metric ) {
				tile( box, metric, now[ metric ], before[ metric ] );
			} );
			dimensions.forEach( function ( dimension, i ) {
				table( box, dimension, results[ 2 + i ] );
			} );
			message( box, '' );
			box.setAttribute( 'data-loaded', 'done' );
		} ).catch( function ( error ) {
			var detail = error && ( error.message || error.code ) ? String( error.message || error.code ) : '';
			message( box, box.getAttribute( 'data-l-error' ).replace( '%s', detail ), true );
			box.setAttribute( 'data-loaded', 'error' );
		} );
	}

	Array.prototype.forEach.call( document.querySelectorAll( '.geode-gsc[data-path]' ), function ( box ) {
		if ( 'open' === box.getAttribute( 'data-load' ) && 'DETAILS' === box.tagName ) {
			box.addEventListener( 'toggle', function () {
				if ( box.open ) {
					load( box );
				}
			} );
			if ( box.open ) {
				load( box );
			}
			return;
		}
		load( box );
	} );
}() );
