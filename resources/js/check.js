/**
 * Siteinel browser check. Tells this site whether the browser is being driven by software.
 *
 * Runs on every page and keeps count from page to page, so software that clicks once per page is seen
 * as well. Sends five numbers and the page path to this site, nothing else: no text, keystrokes, form
 * data, identity, cookies or browser fingerprint.
 */
( function () {
	'use strict';

	var script = document.currentScript;
	var config = { url: script && script.getAttribute( 'data-url' ) };
	if ( ! config.url || ! navigator.sendBeacon || ! window.URLSearchParams ) {
		return;
	}

	// Always to the site the visitor is on, also when it is open under another name (www).
	var target = new URL( config.url, location.href );
	var url = location.origin + target.pathname + target.search;
	var framed = window.top !== window.self;

	var STORAGE_KEY = 'siteinel-check';
	var REPEAT_MS = 10 * 60 * 1000;
	var JUMP_PX = 100;
	var MIN_JUMPS = 2;
	var JUMPS_MS = 30 * 60 * 1000;
	var MIN_IDLE = 8;
	var IDLE_PAGE_MS = 30 * 1000;
	var SETTLED_MS = 1000;

	// What this tab did on the pages before: kept in the tab only, and gone when it is closed.
	var visit = read();
	var opened = Date.now();
	var touched = false;
	var startedHidden = document.visibilityState === 'hidden';

	function read() {
		var kept = {};
		try {
			kept = JSON.parse( sessionStorage.getItem( STORAGE_KEY ) ) || {};
		} catch ( e ) {
			// Storage is off or holds something else: every page starts over.
		}
		return {
			sent: Number( kept.sent ) || 0,
			jumps: Date.now() - ( Number( kept.jumped ) || 0 ) < JUMPS_MS ? Number( kept.jumps ) || 0 : 0,
			jumped: Number( kept.jumped ) || 0,
			idle: Number( kept.idle ) || 0,
			last: kept.last && isFinite( kept.last.x ) && isFinite( kept.last.y ) ? kept.last : null
		};
	}

	function keep() {
		try {
			sessionStorage.setItem( STORAGE_KEY, JSON.stringify( visit ) );
		} catch ( e ) {
			// See read().
		}
	}

	function webdriver() {
		return navigator.webdriver === true ? 1 : 0;
	}

	/**
	 * Whether a script set this name. Browsers also list elements by their id or name, so a link
	 * with id="callPhantom" in a post or comment would otherwise make every reader look like a bot.
	 */
	function isSet( owner, name ) {
		if ( ! Object.prototype.hasOwnProperty.call( owner, name ) ) {
			return false;
		}
		var value = owner[ name ];
		return ! ( value instanceof Element || value instanceof HTMLCollection || ( value && value.window === value ) );
	}

	/** Names that automation tools leave behind in the page. */
	function globals() {
		var names = [ '__playwright__binding__', '__pwInitScripts', '__puppeteer_evaluation_script__', '__webdriver_evaluate', '__selenium_unwrapped', '__nightmare', '_phantom', 'callPhantom', 'domAutomation', 'domAutomationController' ];
		var found = names.filter( function ( name ) {
			return isSet( window, name ) || isSet( document, name );
		} ).length;
		return [ window, document ].reduce( function ( total, owner ) {
			return total + Object.keys( owner ).filter( function ( name ) {
				return /^\$?cdc_/.test( name ) && isSet( owner, name );
			} ).length;
		}, found );
	}

	function headless() {
		var brands = ( navigator.userAgentData && navigator.userAgentData.brands ) || [];
		var named = brands.some( function ( brand ) {
			return /headless/i.test( brand.brand );
		} );
		return ( named ? 1 : 0 ) + ( navigator.languages && navigator.languages.length === 0 ? 1 : 0 );
	}

	function report() {
		return { webdriver: webdriver(), globals: globals(), headless: headless(), jumps: visit.jumps, idle: visit.idle };
	}

	function send() {
		var values = report();
		values.siteinel_signal = '1';
		values.page = location.pathname;
		visit.sent = Date.now();
		navigator.sendBeacon( url, new URLSearchParams( values ) );
		keep();
	}

	if ( webdriver() || globals() || headless() || opened - visit.sent > REPEAT_MS ) {
		send();
	}

	// In a frame, the page around it can move this one under a mouse that stands still.
	if ( framed ) {
		return;
	}

	function touch( event ) {
		if ( event.isTrusted && ! touched ) {
			touched = true;
			visit.idle = 0;
			keep();
		}
	}
	// "click" is also what a screen reader or voice control sends.
	[ 'pointermove', 'pointerdown', 'keydown', 'wheel', 'touchstart', 'click' ].forEach( function ( name ) {
		window.addEventListener( name, touch, { passive: true, capture: true } );
	} );

	// Opening page after page without one touch is software. Not a tab in the background, a reload, the
	// back button, or a screen on a wall that shows the next page every minute.
	function isNewPage() {
		var entry = window.performance && performance.getEntriesByType && performance.getEntriesByType( 'navigation' )[ 0 ];
		return ! entry || entry.type === 'navigate';
	}

	window.addEventListener( 'pagehide', function () {
		visit.idle = ! touched && ! startedHidden && isNewPage() && Date.now() - opened < IDLE_PAGE_MS ? visit.idle + 1 : 0;
		if ( visit.idle > 0 && visit.idle % MIN_IDLE === 0 ) {
			send();
		}
		keep();
	} );

	// A hand moves the mouse across the page; software puts the pointer on the next button at once.
	var moves = 0;
	var fresh = true;

	window.addEventListener( 'pointermove', function ( event ) {
		if ( event.pointerType === 'mouse' ) {
			moves += event.getCoalescedEvents ? Math.max( 1, event.getCoalescedEvents().length ) : 1;
		}
	}, { passive: true, capture: true } );

	window.addEventListener( 'pointerdown', function ( event ) {
		if ( event.pointerType !== 'mouse' || ! event.isTrusted ) {
			return;
		}
		// The first click of a page counts too, but only when the mouse had time to rest here: it may
		// have moved while the page was loading.
		var known = visit.last && ( ! fresh || Date.now() - opened > SETTLED_MS );
		if ( known && moves <= 1 && Math.hypot( event.clientX - visit.last.x, event.clientY - visit.last.y ) > JUMP_PX ) {
			visit.jumps++;
			visit.jumped = Date.now();
			if ( visit.jumps >= MIN_JUMPS && visit.jumps % MIN_JUMPS === 0 ) {
				send();
			}
		}
		visit.last = { x: event.clientX, y: event.clientY };
		moves = 0;
		fresh = false;
		keep();
	}, { passive: true, capture: true } );
}() );
