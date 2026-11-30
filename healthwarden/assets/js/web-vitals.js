/**
 * HealthWarden – opt-in Core Web Vitals measurement.
 *
 * Loaded only for logged-in HealthWarden administrators when the setting is enabled.
 * Measures LCP, CLS and an INP approximation with the browser's PerformanceObserver
 * API and sends one sample per page view to the site's own REST API. No third-party
 * services, no visitor tracking.
 */
( function () {
	'use strict';

	var config = window.healthWardenVitals;
	if ( ! config || ! ( 'PerformanceObserver' in window ) || ! navigator.sendBeacon ) {
		return;
	}
	var supported = PerformanceObserver.supportedEntryTypes || [];
	var metrics = {};
	var sent = false;

	function observe( type, callback, options ) {
		if ( supported.indexOf( type ) === -1 ) {
			return;
		}
		try {
			var po = new PerformanceObserver( function ( list ) {
				list.getEntries().forEach( callback );
			} );
			po.observe( Object.assign( { type: type, buffered: true }, options || {} ) );
		} catch ( e ) {
			// Unsupported option combination: skip this metric.
		}
	}

	// Largest Contentful Paint: last candidate before user input.
	observe( 'largest-contentful-paint', function ( entry ) {
		metrics.lcp = entry.renderTime || entry.loadTime || entry.startTime;
	} );

	// Cumulative Layout Shift: largest session window (1s gap, 5s max).
	var clsValue = 0, sessionValue = 0, sessionEntries = [];
	observe( 'layout-shift', function ( entry ) {
		if ( entry.hadRecentInput ) {
			return;
		}
		var first = sessionEntries[ 0 ], last = sessionEntries[ sessionEntries.length - 1 ];
		if ( sessionValue && entry.startTime - last.startTime < 1000 && entry.startTime - first.startTime < 5000 ) {
			sessionValue += entry.value;
			sessionEntries.push( entry );
		} else {
			sessionValue = entry.value;
			sessionEntries = [ entry ];
		}
		clsValue = Math.max( clsValue, sessionValue );
		metrics.cls = clsValue;
	} );

	// Interaction to Next Paint (approximation): longest interaction duration.
	observe( 'event', function ( entry ) {
		if ( entry.interactionId ) {
			metrics.inp = Math.max( metrics.inp || 0, entry.duration );
		}
	}, { durationThreshold: 16 } );

	function send() {
		if ( sent || ( metrics.lcp === undefined && metrics.cls === undefined && metrics.inp === undefined ) ) {
			return;
		}
		sent = true;
		var body = new FormData();
		body.append( '_wpnonce', config.nonce );
		body.append( 'path', location.pathname );
		[ 'lcp', 'cls', 'inp' ].forEach( function ( key ) {
			if ( metrics[ key ] !== undefined ) {
				body.append( key, String( metrics[ key ] ) );
			}
		} );
		navigator.sendBeacon( config.endpoint, body );
	}

	document.addEventListener( 'visibilitychange', function () {
		if ( document.visibilityState === 'hidden' ) {
			send();
		}
	} );
	window.addEventListener( 'pagehide', send );
}() );
