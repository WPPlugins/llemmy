/**
 * llemmy WordPress admin JS.
 *
 * Vanilla JS, no build step. Talks to admin-ajax with the localized nonce.
 * Renders the dashboard cards, the AI-traffic window selector, the connect
 * flow, and in-editor brief generation.
 *
 * Reporting integrity is enforced in the render helpers here: every proportion
 * is shown as "value% (n=NN, 95% CI lo-hi%)" and null metrics render as
 * "not enough data yet". Sentiment shows "value (mean of n)" with no CI.
 *
 * Security: API-returned strings are written with textContent (never
 * innerHTML). The brief markdown is escaped before any light formatting.
 */
( function () {
	'use strict';

	var L = window.LlemmyWP || {};
	var i18n = L.i18n || {};
	// Entitlement booleans (never the key). Safe FREE defaults when absent so a
	// missing map locks paid features rather than unlocking them.
	var ent = L.ent || { plan: 'free', paid: false, canGenerate: false, canCampaigns: false, removeBadgeAllowed: false };

	/* ------------------------------------------------------------------ */
	/*  Helpers                                                            */
	/* ------------------------------------------------------------------ */

	function t( key, fallback ) {
		return ( i18n && i18n[ key ] ) ? i18n[ key ] : ( fallback || key );
	}

	function canGenerate() {
		return !! ent.canGenerate;
	}

	function canCampaigns() {
		return !! ent.canCampaigns;
	}

	function pricingUrl( surface ) {
		var base = L.pricingUrl || ( ( L.baseUrl || '' ) + '/pricing' );
		if ( ! surface ) {
			return base;
		}
		// Attribute plugin-driven upgrade intent so it is measurable.
		var sep = base.indexOf( '?' ) === -1 ? '?' : '&';
		return base + sep + 'utm_source=wp-plugin&utm_medium=dashboard&utm_content=' + encodeURIComponent( surface );
	}

	// Build an "upgrade" nudge: an optional short message + a pricing link.
	// Returns a node.
	function upgradeNudge( message, linkText ) {
		var wrap = el( 'div', { 'class': 'llemmy-upgrade' } );
		if ( message ) {
			wrap.appendChild( el( 'span', { 'class': 'llemmy-upgrade-msg' }, message ) );
		}
		var url = pricingUrl();
		if ( url ) {
			if ( message ) {
				wrap.appendChild( document.createTextNode( ' ' ) );
			}
			wrap.appendChild( el( 'a', { 'class': 'button button-primary llemmy-upgrade-link', href: url, target: '_blank', rel: 'noopener' }, linkText || t( 'upgrade' ) ) );
		}
		return wrap;
	}

	function $( sel, root ) {
		return ( root || document ).querySelector( sel );
	}

	function el( tag, attrs, text ) {
		var node = document.createElement( tag );
		if ( attrs ) {
			Object.keys( attrs ).forEach( function ( k ) {
				if ( k === 'class' ) {
					node.className = attrs[ k ];
				} else {
					node.setAttribute( k, attrs[ k ] );
				}
			} );
		}
		if ( text !== undefined && text !== null ) {
			node.textContent = String( text );
		}
		return node;
	}

	function clear( node ) {
		if ( ! node ) {
			return;
		}
		while ( node.firstChild ) {
			node.removeChild( node.firstChild );
		}
	}

	function setStatus( node, message, kind ) {
		if ( ! node ) {
			return;
		}
		node.textContent = message || '';
		node.className = 'llemmy-inline-status' + ( kind ? ' is-' + kind : '' );
	}

	// AJAX POST as urlencoded form data (admin-ajax convention).
	function ajax( action, params ) {
		var body = new URLSearchParams();
		body.append( 'action', action );
		body.append( 'nonce', L.nonce || '' );
		if ( params ) {
			Object.keys( params ).forEach( function ( k ) {
				body.append( k, params[ k ] );
			} );
		}
		return fetch( L.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
			body: body.toString()
		} ).then( function ( res ) {
			return res.json().catch( function () {
				return { success: false, data: { message: t( 'error' ) } };
			} );
		} );
	}

	// Format a number with thousands separators.
	function num( n ) {
		var v = Number( n );
		if ( ! isFinite( v ) ) {
			return '0';
		}
		return v.toLocaleString();
	}

	// Round a percent to one decimal, trimming a trailing .0.
	function pct( v ) {
		var n = Number( v );
		if ( ! isFinite( n ) ) {
			return '0';
		}
		var s = n.toFixed( 1 );
		return s.replace( /\.0$/, '' );
	}

	// Format an ISO date(-time) string as a local date; fall back to the raw value.
	function fmtDate( iso ) {
		var d = new Date( iso );
		return isNaN( d.getTime() ) ? String( iso ) : d.toLocaleDateString();
	}

	/**
	 * Render a proportion metric with n + 95% CI, per reporting integrity.
	 * metric = { value, n, ciLow, ciHigh } as PERCENT numbers.
	 * Returns a DOM node.
	 */
	function proportionNode( label, metric ) {
		var wrap = el( 'div', { 'class': 'llemmy-metric' } );
		wrap.appendChild( el( 'div', { 'class': 'llemmy-metric-label' }, label ) );

		// n=0 means no answers behind the number: say so instead of "0% (n=0)".
		if ( ! metric || metric.value === null || metric.value === undefined || 0 === metric.n ) {
			wrap.appendChild( el( 'div', { 'class': 'llemmy-metric-value is-empty' }, t( 'notEnoughData' ) ) );
			return wrap;
		}

		var valueEl = el( 'div', { 'class': 'llemmy-metric-value' }, pct( metric.value ) + '%' );
		wrap.appendChild( valueEl );

		var parts = [];
		if ( metric.n !== null && metric.n !== undefined ) {
			parts.push( 'n=' + num( metric.n ) );
		}
		if (
			metric.ciLow !== null && metric.ciLow !== undefined &&
			metric.ciHigh !== null && metric.ciHigh !== undefined
		) {
			parts.push( t( 'ciLabel' ) + ' ' + pct( metric.ciLow ) + '-' + pct( metric.ciHigh ) + '%' );
		}
		if ( parts.length ) {
			wrap.appendChild( el( 'div', { 'class': 'llemmy-metric-meta' }, '(' + parts.join( ', ' ) + ')' ) );
		}
		return wrap;
	}

	/**
	 * Sentiment metric: "value (mean of n)" with no CI.
	 * metric = { value, n }.
	 */
	function sentimentNode( label, metric ) {
		var wrap = el( 'div', { 'class': 'llemmy-metric' } );
		wrap.appendChild( el( 'div', { 'class': 'llemmy-metric-label' }, label ) );

		if ( ! metric || metric.value === null || metric.value === undefined || 0 === metric.n ) {
			wrap.appendChild( el( 'div', { 'class': 'llemmy-metric-value is-empty' }, t( 'notEnoughData' ) ) );
			return wrap;
		}

		wrap.appendChild( el( 'div', { 'class': 'llemmy-metric-value' }, String( metric.value ) ) );
		if ( metric.n !== null && metric.n !== undefined ) {
			wrap.appendChild( el( 'div', { 'class': 'llemmy-metric-meta' }, '(' + t( 'meanOf' ) + ' ' + num( metric.n ) + ')' ) );
		}
		return wrap;
	}

	/**
	 * Plain integer metric (GEO score). Null -> not enough data.
	 */
	function scoreNode( label, value ) {
		var wrap = el( 'div', { 'class': 'llemmy-metric' } );
		wrap.appendChild( el( 'div', { 'class': 'llemmy-metric-label' }, label ) );
		if ( value === null || value === undefined ) {
			wrap.appendChild( el( 'div', { 'class': 'llemmy-metric-value is-empty' }, t( 'notEnoughData' ) ) );
		} else {
			wrap.appendChild( el( 'div', { 'class': 'llemmy-metric-value' }, num( value ) ) );
		}
		return wrap;
	}

	/* ------------------------------------------------------------------ */
	/*  Chart lib (Phase 1: rich wp-admin dashboard bands)                 */
	/*                                                                      */
	/*  Zero-build, hand-built inline SVG + CSS keyframes: no Chart.js/D3, */
	/*  no CDN, no external requests (WordPress.org Plugin Check hard-fails */
	/*  on any of those). Every renderer takes a "mount" DOM node as its    */
	/*  first argument (named `mount`/`container`, NEVER `el`, so it never  */
	/*  shadows the `el()` HTML-element helper above that these renderers   */
	/*  call internally). All dynamic label text goes through `el()`/       */
	/*  `textContent` or `setTextContent()` below — never innerHTML — since */
	/*  engine/bot/URL strings here are API- or DB-sourced.                 */
	/* ------------------------------------------------------------------ */

	var chartIdSeq = 0;

	// Unique id for a per-instance <linearGradient>, so two charts of the
	// same type on one page never collide on gradient ids.
	function nextChartId( prefix ) {
		chartIdSeq++;
		return prefix + '-' + chartIdSeq;
	}

	function prefersReducedMotion() {
		return !! ( window.matchMedia && window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches );
	}

	// SVG elements need the SVG namespace; document.createElement() (the el()
	// helper above) silently produces a non-rendering element for these.
	function svgEl( tag, attrs ) {
		var node = document.createElementNS( 'http://www.w3.org/2000/svg', tag );
		if ( attrs ) {
			Object.keys( attrs ).forEach( function ( k ) {
				node.setAttribute( k, attrs[ k ] );
			} );
		}
		return node;
	}

	// Set an SVG <text> (or any node's) text safely — textContent only, so an
	// API-sourced label can never be interpreted as markup.
	function setTextContent( node, text ) {
		node.textContent = ( text === null || text === undefined ) ? '' : String( text );
		return node;
	}

	function emptyLine( text ) {
		return el( 'p', { 'class': 'llemmy-empty-line' }, text );
	}

	// Build an SVG path "d" string from a series of values, lifting the pen
	// (starting a new subpath) across null/NaN entries instead of drawing a
	// line through them — a gap in the data must render as a gap, never a
	// false "dropped to zero" line.
	function buildPath( points, xFn, yFn ) {
		var d = '';
		var pen = false;
		( points || [] ).forEach( function ( v, i ) {
			var x = xFn( i, points.length );
			var value = ( v && typeof v === 'object' ) ? v.value : v;
			if ( value === null || value === undefined || ! isFinite( value ) ) {
				pen = false;
				return;
			}
			var y = yFn( value );
			d += ( pen ? 'L' : 'M' ) + x.toFixed( 1 ) + ' ' + y.toFixed( 1 ) + ' ';
			pen = true;
		} );
		return d.trim();
	}

	// Close a line path down to a baseline to form a filled area, honoring the
	// same gap-on-null rule (only spans from the first to the last finite
	// point; an all-null series yields no area at all).
	function areaPathFromLine( points, xFn, yFn, baselineY ) {
		var firstIdx = -1, lastIdx = -1;
		( points || [] ).forEach( function ( v, i ) {
			var value = ( v && typeof v === 'object' ) ? v.value : v;
			if ( value !== null && value !== undefined && isFinite( value ) ) {
				if ( firstIdx < 0 ) {
					firstIdx = i;
				}
				lastIdx = i;
			}
		} );
		if ( firstIdx < 0 ) {
			return '';
		}
		var d = buildPath( points, xFn, yFn );
		d += ' L' + xFn( lastIdx, points.length ).toFixed( 1 ) + ' ' + baselineY.toFixed( 1 );
		d += ' L' + xFn( firstIdx, points.length ).toFixed( 1 ) + ' ' + baselineY.toFixed( 1 ) + ' Z';
		return d;
	}

	// Extract a raw finite number from either a plain value or a { value, n, ciLow, ciHigh } point
	// object (the metric-series API shape) — mirrors the same convention buildPath/areaPathFromLine
	// already use for null-safe gap handling, so callers can pass API points straight through.
	function pointValue( v ) {
		var value = ( v && typeof v === 'object' ) ? v.value : v;
		return ( value === null || value === undefined || ! isFinite( value ) ) ? null : Number( value );
	}

	// rAF-driven number count-up with tabular-nums-friendly formatting.
	// opts: { ms, suffix, decimals }. decimals>0 uses the 1-decimal pct()
	// trim used elsewhere for proportions; decimals=0 (default) uses num().
	function countUp( node, to, opts ) {
		if ( ! node ) {
			return;
		}
		opts = opts || {};
		var ms = ( opts.ms === undefined ) ? 900 : opts.ms;
		var suffix = opts.suffix || '';
		var decimals = opts.decimals || 0;
		var toNum = Number( to );

		function fmt( v ) {
			return ( decimals > 0 ) ? pct( v ) : num( Math.round( v ) );
		}

		if ( ! isFinite( toNum ) ) {
			node.textContent = '0' + suffix;
			return;
		}
		if ( prefersReducedMotion() || ms <= 0 ) {
			node.textContent = fmt( toNum ) + suffix;
			return;
		}
		var start = null;
		var settled = false;
		function step( ts ) {
			// If the timer fallback already landed the final value (tab was
			// backgrounded), don't let a late first frame flash it back to 0.
			if ( settled ) {
				return;
			}
			if ( null === start ) {
				start = ts;
			}
			var p = Math.min( 1, ( ts - start ) / ms );
			var eased = 1 - Math.pow( 1 - p, 3 );
			node.textContent = fmt( toNum * eased ) + suffix;
			if ( p < 1 ) {
				window.requestAnimationFrame( step );
			} else {
				node.textContent = fmt( toNum ) + suffix;
			}
		}
		// Timers still fire in a background tab where requestAnimationFrame is
		// paused; this guarantees the final value lands (and the count-up isn't
		// left stuck at 0) even if the animation never gets to run.
		window.setTimeout( function () { settled = true; node.textContent = fmt( toNum ) + suffix; }, ms + 80 );
		window.requestAnimationFrame( step );
	}

	// Animate a stroked <path> drawing itself in, via the CSS `llemmy-draw`
	// keyframe (dashoffset -> 0). Uses the path's own measured length so it
	// works for any path shape, and degrades to a plain fully-drawn path
	// under prefers-reduced-motion (the CSS rule turns the animation off; we
	// still need the resting dasharray/offset to be the "drawn" state).
	function drawInPath( pathEl ) {
		if ( ! pathEl ) {
			return;
		}
		var len = 0;
		try {
			len = pathEl.getTotalLength();
		} catch ( e ) {
			return;
		}
		pathEl.style.setProperty( '--llemmy-path-len', String( len ) );
		pathEl.setAttribute( 'stroke-dasharray', String( len ) );
		pathEl.setAttribute( 'stroke-dashoffset', '0' );
		pathEl.classList.add( 'llemmy-draw-in' );
	}

	// Animate a stroked <circle> arc sweeping in from 0, via the CSS
	// `llemmy-sweep` keyframe (dasharray 0 -> val). `total` is the full
	// circumference (or track length); `toDash` is the resting dash length.
	// The final stroke-dasharray attribute is always set directly too, so the
	// resting (post-animation, or reduced-motion) state is correct either way.
	function sweepArc( circleEl, toDash, total ) {
		if ( ! circleEl ) {
			return;
		}
		circleEl.style.setProperty( '--llemmy-arc-total', total.toFixed( 2 ) );
		circleEl.style.setProperty( '--llemmy-arc-val', toDash.toFixed( 2 ) );
		circleEl.setAttribute( 'stroke-dasharray', toDash.toFixed( 2 ) + ' ' + total.toFixed( 2 ) );
		circleEl.classList.add( 'llemmy-sweep-in' );
	}

	/**
	 * Area chart (flagship trend: AI-sessions by day). Matches the app's
	 * AreaChart.tsx look: viewBox 0 0 600 160, vertical gradient fade,
	 * baseline, 2px rounded line, filled last-point dot.
	 *
	 * @param {Element} mount  Container to render into (cleared first).
	 * @param {Array}   values Array of numbers, or null/undefined for gaps.
	 * @param {Object}  opts   { color, height, emptyText }.
	 */
	function areaChart( mount, values, opts ) {
		if ( ! mount ) {
			return;
		}
		opts = opts || {};
		clear( mount );
		mount.classList.add( 'llemmy-chart', 'llemmy-area-chart' );

		var finite = ( values || [] ).filter( function ( v ) { return v !== null && v !== undefined && isFinite( v ); } );
		if ( ! finite.length ) {
			mount.appendChild( emptyLine( opts.emptyText || t( 'noData' ) ) );
			return;
		}

		var color = opts.color || 'var(--llemmy-chart-1)';
		var width = 600;
		var height = opts.height || 160;
		var padX = 8, padY = 12;
		var innerW = width - ( padX * 2 );
		var innerH = height - ( padY * 2 );
		var max = Math.max.apply( null, finite.concat( [ 1 ] ) );
		var n = values.length;

		function xFn( i ) {
			return padX + ( 1 === n ? innerW / 2 : ( i / ( n - 1 ) ) * innerW );
		}
		function yFn( v ) {
			return padY + innerH - ( Math.max( 0, v ) / max ) * innerH;
		}

		var svg = svgEl( 'svg', { viewBox: '0 0 ' + width + ' ' + height, preserveAspectRatio: 'none', 'class': 'llemmy-area-svg', 'aria-hidden': 'true' } );

		var gradId = nextChartId( 'llemmy-grad' );
		var defs = svgEl( 'defs' );
		var grad = svgEl( 'linearGradient', { id: gradId, x1: '0', y1: '0', x2: '0', y2: '1' } );
		grad.appendChild( svgEl( 'stop', { offset: '0%', 'stop-color': color, 'stop-opacity': '0.35' } ) );
		grad.appendChild( svgEl( 'stop', { offset: '100%', 'stop-color': color, 'stop-opacity': '0.02' } ) );
		defs.appendChild( grad );
		svg.appendChild( defs );

		svg.appendChild( svgEl( 'line', { x1: padX, x2: width - padX, y1: padY + innerH, y2: padY + innerH, 'class': 'llemmy-chart-baseline' } ) );

		var areaD = areaPathFromLine( values, xFn, yFn, padY + innerH );
		if ( areaD ) {
			svg.appendChild( svgEl( 'path', { d: areaD, fill: 'url(#' + gradId + ')', stroke: 'none', 'class': 'llemmy-area-fill' } ) );
		}

		var lineD = buildPath( values, xFn, yFn );
		var linePath = svgEl( 'path', {
			d: lineD, fill: 'none', stroke: color, 'stroke-width': '2',
			'stroke-linecap': 'round', 'stroke-linejoin': 'round',
			'vector-effect': 'non-scaling-stroke', 'class': 'llemmy-area-line'
		} );
		svg.appendChild( linePath );

		var lastIdx = -1;
		for ( var i = values.length - 1; i >= 0; i-- ) {
			if ( values[ i ] !== null && values[ i ] !== undefined && isFinite( values[ i ] ) ) {
				lastIdx = i;
				break;
			}
		}
		if ( lastIdx >= 0 ) {
			svg.appendChild( svgEl( 'circle', {
				cx: xFn( lastIdx ).toFixed( 1 ), cy: yFn( values[ lastIdx ] ).toFixed( 1 ), r: '3.5',
				fill: color, stroke: 'var(--llemmy-bg)', 'stroke-width': '2',
				'vector-effect': 'non-scaling-stroke', 'class': 'llemmy-area-dot'
			} ) );
		}

		mount.appendChild( svg );
		drawInPath( linePath );
	}

	/**
	 * Donut chart (e.g. AI sessions by engine, crawler hits by kind). Matches
	 * the app's DonutChart.tsx: rotated -90deg, stroke-dashoffset segments,
	 * butt caps, legend beside with chip + label + right-aligned %.
	 *
	 * @param {Element} mount    Container to render into.
	 * @param {Array}   segments [{ label, value, color }].
	 * @param {Object}  opts     { size, thickness, legend, emptyText }.
	 */
	function donutChart( mount, segments, opts ) {
		if ( ! mount ) {
			return;
		}
		opts = opts || {};
		clear( mount );
		mount.classList.add( 'llemmy-chart', 'llemmy-donut-chart' );

		var size = opts.size || 132;
		var thickness = opts.thickness || 16;
		var rows = ( segments || [] ).map( function ( s, idx ) {
			return {
				label: s.label || '',
				value: Math.max( 0, Number( s.value ) || 0 ),
				color: s.color || ( 'var(--llemmy-chart-' + ( ( idx % 5 ) + 1 ) + ')' )
			};
		} );
		var total = rows.reduce( function ( sum, r ) { return sum + r.value; }, 0 );

		var row = el( 'div', { 'class': 'llemmy-donut-row' } );

		var r = ( size - thickness ) / 2;
		var c = 2 * Math.PI * r;
		var svg = svgEl( 'svg', { viewBox: '0 0 ' + size + ' ' + size, width: size, height: size, 'class': 'llemmy-donut-svg', 'aria-hidden': 'true' } );
		svg.appendChild( svgEl( 'circle', { cx: size / 2, cy: size / 2, r: r, fill: 'none', stroke: 'var(--llemmy-border)', 'stroke-width': thickness } ) );

		if ( total > 0 ) {
			var offset = 0;
			rows.forEach( function ( s ) {
				if ( s.value <= 0 ) {
					return;
				}
				var dash = ( s.value / total ) * c;
				var circle = svgEl( 'circle', {
					cx: size / 2, cy: size / 2, r: r, fill: 'none', stroke: s.color,
					'stroke-width': thickness, 'stroke-linecap': 'butt',
					'stroke-dashoffset': ( -offset ).toFixed( 2 ), 'class': 'llemmy-donut-seg'
				} );
				svg.appendChild( circle );
				sweepArc( circle, dash, c );
				offset += dash;
			} );
		}
		row.appendChild( svg );

		if ( false !== opts.legend ) {
			var legend = el( 'div', { 'class': 'llemmy-donut-legend' } );
			if ( total <= 0 ) {
				legend.appendChild( emptyLine( opts.emptyText || t( 'notEnoughData' ) ) );
			} else {
				rows.forEach( function ( s ) {
					if ( s.value <= 0 ) {
						return;
					}
					var item = el( 'div', { 'class': 'llemmy-donut-legend-item' } );
					var chip = el( 'span', { 'class': 'llemmy-donut-chip' } );
					chip.style.background = s.color;
					item.appendChild( chip );
					item.appendChild( el( 'span', { 'class': 'llemmy-donut-legend-label' }, s.label ) );
					item.appendChild( el( 'span', { 'class': 'llemmy-donut-legend-val' }, Math.round( ( s.value / total ) * 100 ) + '%' ) );
					legend.appendChild( item );
				} );
			}
			row.appendChild( legend );
		}

		mount.appendChild( row );
	}

	/**
	 * 270-degree gauge (score / proportion tiles). Matches the app's
	 * Gauge.tsx: track + value arc, both round-capped, rotated 135deg so the
	 * gap sits at the bottom. `value` in the null/undefined/NaN "not enough
	 * data" case renders the track only (no fake zero sweep) — the caller is
	 * responsible for also showing the honest text metric (value/n/CI).
	 *
	 * @param {Element} mount Container to render into.
	 * @param {?number} value Current value on the opts.min..opts.max scale.
	 * @param {Object}  opts  { size, thickness, color, max, min, hideValue, unit, decimals }.
	 */
	function gauge( mount, value, opts ) {
		if ( ! mount ) {
			return;
		}
		opts = opts || {};
		clear( mount );
		mount.classList.add( 'llemmy-chart', 'llemmy-gauge' );

		var size = opts.size || 132;
		var thickness = opts.thickness || 12;
		var max = ( opts.max === undefined ) ? 100 : opts.max;
		var min = opts.min || 0;
		var color = opts.color || 'var(--llemmy-chart-1)';

		var ring = el( 'div', { 'class': 'llemmy-gauge-ring' } );
		ring.style.width = size + 'px';
		ring.style.height = size + 'px';

		var r = ( size - thickness ) / 2;
		var c = 2 * Math.PI * r;
		var arc = 0.75; // 270 degrees of the full circle.
		var track = arc * c;

		var svg = svgEl( 'svg', { viewBox: '0 0 ' + size + ' ' + size, width: size, height: size, 'class': 'llemmy-gauge-svg', 'aria-hidden': 'true' } );
		svg.appendChild( svgEl( 'circle', {
			cx: size / 2, cy: size / 2, r: r, fill: 'none', stroke: 'var(--llemmy-border)',
			'stroke-width': thickness, 'stroke-linecap': 'round',
			'stroke-dasharray': track.toFixed( 2 ) + ' ' + c.toFixed( 2 )
		} ) );

		var hasValue = ( value !== null && value !== undefined && isFinite( value ) );
		if ( hasValue ) {
			var frac = Math.max( 0, Math.min( 1, ( value - min ) / ( max - min ) ) );
			var val = frac * track;
			var valueCircle = svgEl( 'circle', {
				cx: size / 2, cy: size / 2, r: r, fill: 'none', stroke: color,
				'stroke-width': thickness, 'stroke-linecap': 'round', 'class': 'llemmy-gauge-value'
			} );
			svg.appendChild( valueCircle );
			sweepArc( valueCircle, val, c );
		}
		ring.appendChild( svg );

		if ( ! opts.hideValue ) {
			var center = el( 'div', { 'class': 'llemmy-gauge-center' } );
			if ( hasValue ) {
				var numEl = el( 'span', { 'class': 'llemmy-gauge-num' } );
				center.appendChild( numEl );
				countUp( numEl, value, { decimals: opts.decimals || 0 } );
				if ( opts.unit ) {
					center.appendChild( el( 'span', { 'class': 'llemmy-gauge-unit' }, opts.unit ) );
				}
			} else {
				center.appendChild( el( 'span', { 'class': 'llemmy-gauge-num is-empty' }, '—' ) );
			}
			ring.appendChild( center );
		}

		mount.appendChild( ring );
	}

	/**
	 * Sparkline (compact trend, e.g. AI sessions inside a KPI tile). Matches
	 * the app's SparkLine.tsx: viewBox 0 0 100 32, gradient area + thin line,
	 * end dot.
	 *
	 * @param {Element} mount  Container to render into.
	 * @param {Array}   values Array of numbers, or null/undefined for gaps.
	 * @param {Object}  opts   { color, height, fill, showDot }.
	 */
	function sparkline( mount, values, opts ) {
		if ( ! mount ) {
			return;
		}
		opts = opts || {};
		clear( mount );
		mount.classList.add( 'llemmy-chart', 'llemmy-sparkline' );

		var vals = ( values || [] ).map( function ( v ) {
			return ( v === null || v === undefined || ! isFinite( v ) ) ? null : Number( v );
		} );
		var finite = vals.filter( function ( v ) { return null !== v; } );
		if ( finite.length < 2 ) {
			return; // Not enough points for a meaningful trend line; leave the mount empty.
		}

		var color = opts.color || 'var(--llemmy-chart-1)';
		var width = 100;
		var height = opts.height || 32;
		var padY = 3;
		var peak = Math.max( 1, opts.max || Math.max.apply( null, finite ) );
		var n = vals.length;

		function xFn( i ) {
			return ( 1 === n ) ? width / 2 : ( i / ( n - 1 ) ) * width;
		}
		function yFn( v ) {
			return padY + ( height - ( 2 * padY ) ) - ( Math.max( 0, v ) / peak ) * ( height - ( 2 * padY ) );
		}

		var svg = svgEl( 'svg', { viewBox: '0 0 ' + width + ' ' + height, preserveAspectRatio: 'none', 'class': 'llemmy-spark-svg', 'aria-hidden': 'true' } );

		if ( false !== opts.fill ) {
			var gradId = nextChartId( 'llemmy-spark-grad' );
			var defs = svgEl( 'defs' );
			var grad = svgEl( 'linearGradient', { id: gradId, x1: '0', y1: '0', x2: '0', y2: '1' } );
			grad.appendChild( svgEl( 'stop', { offset: '0%', 'stop-color': color, 'stop-opacity': '0.28' } ) );
			grad.appendChild( svgEl( 'stop', { offset: '100%', 'stop-color': color, 'stop-opacity': '0' } ) );
			defs.appendChild( grad );
			svg.appendChild( defs );
			var areaD = areaPathFromLine( vals, xFn, yFn, height );
			if ( areaD ) {
				svg.appendChild( svgEl( 'path', { d: areaD, fill: 'url(#' + gradId + ')', stroke: 'none' } ) );
			}
		}

		var linePath = svgEl( 'path', {
			d: buildPath( vals, xFn, yFn ), fill: 'none', stroke: color, 'stroke-width': '1.5',
			'stroke-linejoin': 'round', 'stroke-linecap': 'round', 'vector-effect': 'non-scaling-stroke'
		} );
		svg.appendChild( linePath );

		if ( false !== opts.showDot ) {
			var lastIdx = -1;
			for ( var i = vals.length - 1; i >= 0; i-- ) {
				if ( null !== vals[ i ] ) {
					lastIdx = i;
					break;
				}
			}
			if ( lastIdx >= 0 ) {
				svg.appendChild( svgEl( 'circle', {
					cx: xFn( lastIdx ).toFixed( 1 ), cy: yFn( vals[ lastIdx ] ).toFixed( 1 ), r: '2',
					fill: color, stroke: 'var(--llemmy-bg)', 'stroke-width': '1.5', 'vector-effect': 'non-scaling-stroke'
				} ) );
			}
		}

		mount.appendChild( svg );
		drawInPath( linePath );
	}

	/**
	 * Multi-line chart (visibility/sentiment trend, you vs competitors). Ports
	 * the app's MultiLineChart.tsx to zero-build inline SVG: gridlines at
	 * 0/.5/1 * max, gap-on-null pen lift (reuses buildPath, which already
	 * accepts either plain numbers or { value, ... } points), your-brand
	 * emphasized (thicker stroke + end dot), competitors dimmer. A clean
	 * static multi-line is the requirement here; hover/tooltip is
	 * intentionally skipped to keep this a dependency-free primitive.
	 *
	 * @param {Element} mount  Container to render into.
	 * @param {Array}   series [{ name, color, points, primary }]. `points`
	 *                         entries are plain numbers or metric-series
	 *                         points ({ value, n, ciLow, ciHigh }); null/
	 *                         undefined values are gaps.
	 * @param {Object}  opts   { labels, height, max, unit, emptyText, legend }.
	 */
	function multiLine( mount, series, opts ) {
		if ( ! mount ) {
			return;
		}
		opts = opts || {};
		clear( mount );
		mount.classList.add( 'llemmy-chart', 'llemmy-multiline-chart' );

		series = ( series || [] ).filter( function ( s ) { return s && s.points && s.points.length; } );
		var anyFinite = series.some( function ( s ) {
			return s.points.some( function ( p ) { return null !== pointValue( p ); } );
		} );
		if ( ! series.length || ! anyFinite ) {
			mount.appendChild( emptyLine( opts.emptyText || t( 'notEnoughData' ) ) );
			return;
		}

		// Match the viewBox width to the rendered pixel width so text renders at
		// scale ~1 (no preserveAspectRatio=none stretch that fattens the labels).
		var width = Math.max( 260, Math.round( mount.clientWidth ) || 600 );
		var height = opts.height || 200;
		var padX = 38, padRight = 16, padY = 14, padBottom = 22;
		var innerW = width - padX - padRight;
		var innerH = height - padY - padBottom;
		var n = Math.max.apply( null, series.map( function ( s ) { return s.points.length; } ) );

		var max = ( opts.max === undefined || null === opts.max ) ? 0 : opts.max;
		if ( ! max ) {
			series.forEach( function ( s ) {
				s.points.forEach( function ( p ) {
					var v = pointValue( p );
					if ( null !== v && v > max ) {
						max = v;
					}
				} );
			} );
			max = Math.max( 1, max );
		}

		function xFn( i ) {
			return padX + ( n <= 1 ? innerW / 2 : ( i / ( n - 1 ) ) * innerW );
		}
		function yFn( v ) {
			return padY + innerH - ( Math.max( 0, v ) / max ) * innerH;
		}

		var svg = svgEl( 'svg', { viewBox: '0 0 ' + width + ' ' + height, 'class': 'llemmy-multiline-svg', 'aria-hidden': 'true' } );

		// Faint gridlines at 0/.25/.5/.75/1 for readable separation; value labels
		// only at 0/.5/1 so the axis stays uncluttered.
		[ 0, 0.25, 0.5, 0.75, 1 ].forEach( function ( f ) {
			var gy = yFn( max * f );
			svg.appendChild( svgEl( 'line', { x1: padX, x2: width - padRight, y1: gy.toFixed( 1 ), y2: gy.toFixed( 1 ), 'class': 'llemmy-chart-baseline' } ) );
			if ( 0 === f || 0.5 === f || 1 === f ) {
				var label = svgEl( 'text', { x: padX - 8, y: ( gy + 3 ).toFixed( 1 ), 'text-anchor': 'end', 'class': 'llemmy-chart-tick' } );
				setTextContent( label, Math.round( max * f ) + ( opts.unit || '' ) );
				svg.appendChild( label );
			}
		} );

		// x-axis labels: first, middle, last (when provided).
		var labels = opts.labels || [];
		if ( labels.length ) {
			// Distinct tick positions only: a fresh account with 1-2 buckets would
			// otherwise draw the same date 2-3 times at one x (a garbled smear).
			var tickIdx = [ 0, Math.floor( ( n - 1 ) / 2 ), n - 1 ].filter( function ( v, k, a ) { return a.indexOf( v ) === k; } );
			tickIdx.forEach( function ( i, k ) {
				if ( ! labels[ i ] ) {
					return;
				}
				var lx = xFn( i );
				// Anchor the edge labels inward (start / end) so neither half falls
				// outside the plot and gets clipped by the card (the '7/14/2C' bug);
				// a lone label stays centered.
				var anchor = 'middle';
				if ( tickIdx.length > 1 ) {
					anchor = 0 === k ? 'start' : ( k === tickIdx.length - 1 ? 'end' : 'middle' );
				}
				var lbl = svgEl( 'text', { x: lx.toFixed( 1 ), y: height - 5, 'text-anchor': anchor, 'class': 'llemmy-chart-tick' } );
				setTextContent( lbl, labels[ i ] );
				svg.appendChild( lbl );
			} );
		}

		// Draw competitors first, the primary (your-brand) series last so it sits on top.
		var ordered = series.slice().sort( function ( a, b ) { return ( a.primary ? 1 : 0 ) - ( b.primary ? 1 : 0 ); } );
		var drawn = [];
		ordered.forEach( function ( s, idx ) {
			var color = s.color || ( 'var(--llemmy-chart-' + ( ( idx % 5 ) + 1 ) + ')' );
			var lineD = buildPath( s.points, xFn, yFn );
			if ( ! lineD ) {
				return;
			}
			var path = svgEl( 'path', {
				d: lineD, fill: 'none', stroke: color,
				'stroke-width': s.primary ? '3' : '1.5',
				'stroke-linecap': 'round', 'stroke-linejoin': 'round',
				'vector-effect': 'non-scaling-stroke',
				opacity: s.primary ? '1' : '0.7',
				'class': 'llemmy-multiline-line'
			} );
			svg.appendChild( path );
			drawn.push( path );

			// End dot on the your-brand line only, matching the app's emphasis.
			if ( s.primary ) {
				var lastIdx = -1;
				for ( var i = s.points.length - 1; i >= 0; i-- ) {
					if ( null !== pointValue( s.points[ i ] ) ) {
						lastIdx = i;
						break;
					}
				}
				if ( lastIdx >= 0 ) {
					svg.appendChild( svgEl( 'circle', {
						cx: xFn( lastIdx ).toFixed( 1 ), cy: yFn( pointValue( s.points[ lastIdx ] ) ).toFixed( 1 ), r: '3.5',
						fill: color, stroke: 'var(--llemmy-bg)', 'stroke-width': '2', 'vector-effect': 'non-scaling-stroke'
					} ) );
				}
			}
		} );

		mount.appendChild( svg );
		drawn.forEach( drawInPath );

		if ( false !== opts.legend ) {
			var legend = el( 'div', { 'class': 'llemmy-chart-legend' } );
			series.forEach( function ( s, idx ) {
				var item = el( 'span', { 'class': 'llemmy-chart-legend-item' + ( s.primary ? ' is-primary' : '' ) } );
				var chip = el( 'span', { 'class': 'llemmy-chart-legend-chip' } );
				chip.style.background = s.color || ( 'var(--llemmy-chart-' + ( ( idx % 5 ) + 1 ) + ')' );
				item.appendChild( chip );
				item.appendChild( el( 'span', null, s.name || '' ) );
				legend.appendChild( item );
			} );
			mount.appendChild( legend );
		}
	}

	/**
	 * Grouped vertical bar chart (campaign baseline vs current, per metric).
	 * Ports the app's GroupedBarChart.tsx: gridlines at 0/.5/1 * max, one
	 * group per metric with a bar per series, rounded tops, group labels, a
	 * legend, and an optional signed delta label above each group.
	 *
	 * @param {Element} mount  Container to render into.
	 * @param {Array}   groups [{ label, values, delta }]. `values` aligns to
	 *                         opts.series (plain numbers or metric-series
	 *                         points); a null/undefined entry draws no bar.
	 *                         `delta` is an optional pre-formatted signed
	 *                         string (e.g. "+4.2%") shown above the group.
	 * @param {Object}  opts   { series: [{ name, color }], height, max, unit, emptyText }.
	 */
	function groupedBars( mount, groups, opts ) {
		if ( ! mount ) {
			return;
		}
		opts = opts || {};
		clear( mount );
		mount.classList.add( 'llemmy-chart', 'llemmy-grouped-bars' );

		var series = opts.series || [];
		groups = ( groups || [] ).filter( function ( g ) { return g && g.values; } );
		var anyFinite = groups.some( function ( g ) {
			return g.values.some( function ( v ) { return null !== pointValue( v ); } );
		} );
		if ( ! groups.length || ! series.length || ! anyFinite ) {
			mount.appendChild( emptyLine( opts.emptyText || t( 'notEnoughData' ) ) );
			return;
		}

		var width = Math.max( 240, Math.round( mount.clientWidth ) || 600 );
		var height = opts.height || 190;
		var padX = 34, padRight = 14, padY = 12, padBottom = 22;
		var innerW = width - padX - padRight;
		var innerH = height - padY - padBottom;

		var max = ( opts.max === undefined || null === opts.max ) ? 0 : opts.max;
		if ( ! max ) {
			groups.forEach( function ( g ) {
				g.values.forEach( function ( v ) {
					var val = pointValue( v );
					if ( null !== val && val > max ) {
						max = val;
					}
				} );
			} );
			max = Math.max( 1, max );
		}

		function yFn( v ) {
			return padY + innerH - ( Math.max( 0, v ) / max ) * innerH;
		}

		var groupW = innerW / groups.length;
		var barGap = 3;
		var barW = Math.max( 2, ( groupW * 0.6 - barGap * ( series.length - 1 ) ) / series.length );

		var svg = svgEl( 'svg', { viewBox: '0 0 ' + width + ' ' + height, 'class': 'llemmy-grouped-bars-svg', 'aria-hidden': 'true' } );

		[ 0, 0.5, 1 ].forEach( function ( f ) {
			var gy = yFn( max * f );
			svg.appendChild( svgEl( 'line', { x1: padX, x2: width - padRight, y1: gy.toFixed( 1 ), y2: gy.toFixed( 1 ), 'class': 'llemmy-chart-baseline' } ) );
			var label = svgEl( 'text', { x: padX - 6, y: ( gy + 3 ).toFixed( 1 ), 'text-anchor': 'end', 'class': 'llemmy-chart-tick' } );
			setTextContent( label, Math.round( max * f ) + ( opts.unit || '' ) );
			svg.appendChild( label );
		} );

		groups.forEach( function ( g, gi ) {
			var gx = padX + gi * groupW + ( groupW - ( barW * series.length + barGap * ( series.length - 1 ) ) ) / 2;
			var barTops = [];
			g.values.forEach( function ( v, si ) {
				var val = pointValue( v );
				if ( null === val ) {
					return;
				}
				var barY = yFn( val );
				barTops.push( barY );
				svg.appendChild( svgEl( 'rect', {
					x: ( gx + si * ( barW + barGap ) ).toFixed( 1 ), y: barY.toFixed( 1 ),
					width: barW.toFixed( 1 ), height: Math.max( 0, padY + innerH - barY ).toFixed( 1 ),
					rx: '1.5', fill: ( series[ si ] && series[ si ].color ) || 'var(--llemmy-chart-1)',
					'class': 'llemmy-grouped-bar'
				} ) );
			} );

			var groupLabel = svgEl( 'text', { x: ( padX + gi * groupW + groupW / 2 ).toFixed( 1 ), y: height - 4, 'text-anchor': 'middle', 'class': 'llemmy-chart-tick' } );
			setTextContent( groupLabel, g.label || '' );
			svg.appendChild( groupLabel );

			if ( g.delta && barTops.length ) {
				var deltaTop = Math.min.apply( null, barTops );
				var deltaCls = 'llemmy-grouped-bar-delta';
				if ( /^\+/.test( g.delta ) ) {
					deltaCls += ' is-up';
				} else if ( /^-/.test( g.delta ) ) {
					deltaCls += ' is-down';
				}
				var deltaLabel = svgEl( 'text', { x: ( padX + gi * groupW + groupW / 2 ).toFixed( 1 ), y: Math.max( 8, deltaTop - 4 ).toFixed( 1 ), 'text-anchor': 'middle', 'class': deltaCls } );
				setTextContent( deltaLabel, g.delta );
				svg.appendChild( deltaLabel );
			}
		} );

		mount.appendChild( svg );

		var legend = el( 'div', { 'class': 'llemmy-chart-legend' } );
		series.forEach( function ( s ) {
			var item = el( 'span', { 'class': 'llemmy-chart-legend-item' } );
			var chip = el( 'span', { 'class': 'llemmy-chart-legend-chip' } );
			chip.style.background = s.color || 'var(--llemmy-chart-1)';
			item.appendChild( chip );
			item.appendChild( el( 'span', null, s.name || '' ) );
			legend.appendChild( item );
		} );
		mount.appendChild( legend );
	}

	/**
	 * Horizontal bar rows (top pages/domains/bots/paths). Pure HTML/CSS, no
	 * SVG: label (truncated) | track (fill animates width) | value.
	 *
	 * @param {Element} mount Container to render into.
	 * @param {Array}   rows  [{ label, value, color, href }].
	 * @param {Object}  opts  { peak, format, emptyText }.
	 */
	function barRows( mount, rows, opts ) {
		if ( ! mount ) {
			return;
		}
		opts = opts || {};
		clear( mount );
		mount.classList.add( 'llemmy-chart', 'llemmy-bar-rows' );

		rows = rows || [];
		if ( ! rows.length ) {
			mount.appendChild( emptyLine( opts.emptyText || t( 'notEnoughData' ) ) );
			return;
		}

		var peak = Math.max( 1, opts.peak || Math.max.apply( null, rows.map( function ( r ) { return Number( r.value ) || 0; } ) ) );
		var fills = [];

		rows.forEach( function ( r, idx ) {
			var row = el( 'div', { 'class': 'llemmy-bar-row' } );
			var color = r.color || ( 'var(--llemmy-chart-' + ( ( idx % 5 ) + 1 ) + ')' );

			var label;
			var href = r.href || '';
			if ( href && /^https?:\/\//i.test( href ) ) {
				// An internal link (e.g. a cited page's wp-admin editor) opens in a new
				// tab so the dashboard is kept, and is not nofollow'd like an external URL.
				var attrs = { 'class': 'llemmy-bar-row-label', href: href, target: '_blank', rel: r.internal ? 'noopener' : 'noopener nofollow' };
				if ( r.title ) {
					attrs.title = r.title;
				}
				label = el( 'a', attrs, r.label || '' );
			} else {
				label = el( 'span', { 'class': 'llemmy-bar-row-label' }, r.label || '' );
			}
			row.appendChild( label );

			var track = el( 'span', { 'class': 'llemmy-bar-row-track' } );
			var fill = el( 'span', { 'class': 'llemmy-bar-row-fill' } );
			fill.style.background = color;
			fill.style.width = '0%';
			track.appendChild( fill );
			row.appendChild( track );

			var value = Number( r.value ) || 0;
			row.appendChild( el( 'span', { 'class': 'llemmy-bar-row-val' }, opts.format ? opts.format( value ) : num( value ) ) );

			mount.appendChild( row );
			fills.push( { fill: fill, width: Math.max( 0, Math.min( 100, ( value / peak ) * 100 ) ) } );
		} );

		// Animate widths on the next frame so the CSS `width` transition fires
		// (setting the final width in the same tick as insertion would not).
		window.requestAnimationFrame( function () {
			window.requestAnimationFrame( function () {
				fills.forEach( function ( f ) { f.fill.style.width = f.width + '%'; } );
			} );
		} );
	}

	/**
	 * KPI tile chrome (Band A hero tiles): label, hero number, meta line,
	 * optional inline gauge/sparkline mount. Returns the pieces so callers
	 * can fill them in per-metric (value formatting differs: score, percent,
	 * count, "not enough data").
	 *
	 * @param {string} label Tile label.
	 * @return {Object} { card, valueEl, metaEl, chartMount }.
	 */
	function kpiTile( label ) {
		var card = el( 'div', { 'class': 'llemmy-kpi' } );
		var main = el( 'div', { 'class': 'llemmy-kpi-main' } );
		main.appendChild( el( 'div', { 'class': 'llemmy-kpi-label' }, label ) );
		var valueEl = el( 'div', { 'class': 'llemmy-kpi-value' } );
		main.appendChild( valueEl );
		var metaEl = el( 'div', { 'class': 'llemmy-kpi-meta' } );
		main.appendChild( metaEl );
		card.appendChild( main );
		var chartMount = el( 'div', { 'class': 'llemmy-kpi-chart' } );
		card.appendChild( chartMount );
		return { card: card, valueEl: valueEl, metaEl: metaEl, chartMount: chartMount };
	}

	/* ------------------------------------------------------------------ */
	/*  Settings / connect flow                                            */
	/* ------------------------------------------------------------------ */

	function initConnect() {
		var loadBtn = $( '#llemmy-load-projects' );
		var saveBtn = $( '#llemmy-save-connection' );
		if ( ! loadBtn && ! saveBtn ) {
			return; // not the settings page.
		}

		var statusEl = $( '#llemmy-connect-status' );
		var keyInput = $( '#llemmy-api-key' );
		var baseInput = $( '#llemmy-base-url' );
		var projectSel = $( '#llemmy-project' );
		var managedInput = $( '#llemmy-managed-by' );
		var tagToggle = $( '#llemmy-tag-enabled' );
		var badgeToggle = $( '#llemmy-show-badge' );

		function currentParams() {
			return {
				api_key: keyInput ? keyInput.value : '',
				base_url: baseInput ? baseInput.value : ''
			};
		}

		if ( loadBtn ) {
			loadBtn.addEventListener( 'click', function () {
				setStatus( statusEl, t( 'testing' ) );
				loadBtn.disabled = true;
				ajax( 'llemmy_test_connection', currentParams() ).then( function ( res ) {
					loadBtn.disabled = false;
					if ( ! res || ! res.success ) {
						setStatus( statusEl, ( res && res.data && res.data.message ) || t( 'error' ), 'error' );
						return;
					}
					var projects = ( res.data && res.data.projects ) || [];
					if ( projectSel ) {
						clear( projectSel );
						if ( ! projects.length ) {
							projectSel.appendChild( el( 'option', { value: '' }, t( 'noProjects' ) ) );
						} else {
							projects.forEach( function ( p ) {
								projectSel.appendChild( el( 'option', { value: p.id }, p.name || p.id ) );
							} );
							// Never let the browser default-select the FIRST project (the account's oldest,
							// often "default") — a Save would then silently bind the wrong project's data to
							// this site. Preselect, in order: the current binding if still present, else the
							// project whose tracked domain matches THIS site, else a placeholder that forces a
							// conscious choice.
							var host = ( window.LlemmyWP && LlemmyWP.siteHost ) || '';
							var current = projectSel.getAttribute( 'data-current' ) || '';
							var stripWww = function ( d ) { return String( d || '' ).toLowerCase().replace( /^www\./, '' ); };
							var target = '';
							if ( current && projects.some( function ( p ) { return p.id === current; } ) ) {
								target = current;
							} else {
								projects.forEach( function ( p ) {
									if ( ! target && host && stripWww( p.domain ) === host ) {
										target = p.id;
									}
								} );
							}
							if ( ! target ) {
								projectSel.insertBefore( el( 'option', { value: '' }, t( 'choosePlaceholder' ) ), projectSel.firstChild );
							}
							projectSel.value = target;
						}
					}
					if ( ! projects.length ) {
						// The key works but the account has no projects yet;
						// saving needs one, so say what to do next.
						setStatus( statusEl, t( 'noProjects' ), 'error' );
						return;
					}
					setStatus(
					statusEl,
					1 === projects.length ? t( 'oneProjectFound' ) : t( 'projectsFound' ).replace( '%d', String( projects.length ) ),
					'ok'
				);
				} );
			} );
		}

		if ( saveBtn ) {
			saveBtn.addEventListener( 'click', function () {
				setStatus( statusEl, t( 'saving' ) );
				saveBtn.disabled = true;
				var params = currentParams();
				params.project_id = projectSel ? projectSel.value : '';
				params.managed_by = managedInput ? managedInput.value : '';
				params.tag_enabled = ( tagToggle && tagToggle.checked ) ? '1' : '0';
				// A disabled checkbox (free plan) is not submitted; the server
				// forces the badge on via entitlements regardless of this value.
				params.show_badge = ( badgeToggle && badgeToggle.checked ) ? '1' : '0';
				ajax( 'llemmy_save_connection', params ).then( function ( res ) {
					saveBtn.disabled = false;
					if ( ! res || ! res.success ) {
						setStatus( statusEl, ( res && res.data && res.data.message ) || t( 'error' ), 'error' );
						return;
					}
					var d = res.data || {};
					var msg = d.message || t( 'saved' );
					if ( d.external_tag ) {
						msg += ' ' + t( 'tagExternal' );
					}
					setStatus( statusEl, msg, 'ok' );
					// Clear the password field; the key is now stored.
					if ( keyInput ) {
						keyInput.value = '';
					}
					// Reload so the server-rendered state (plan pill, key
					// hint, entitlement toggles) reflects the new connection.
					window.setTimeout( function () {
						window.location.reload();
					}, 900 );
				} );
			} );
		}
	}

	/* ------------------------------------------------------------------ */
	/*  AI readiness (settings)                                            */
	/* ------------------------------------------------------------------ */

	function initAiReady() {
		var saveBtn = $( '#llemmy-save-aiready' );
		if ( ! saveBtn ) {
			return; // not the settings page.
		}

		var statusEl = $( '#llemmy-aiready-status' );
		var schemaToggle = $( '#llemmy-aiready-schema' );
		var robotsToggle = $( '#llemmy-aiready-robots' );
		var llmsToggle = $( '#llemmy-aiready-llms' );

		saveBtn.addEventListener( 'click', function () {
			setStatus( statusEl, t( 'saving' ) );
			saveBtn.disabled = true;
			ajax( 'llemmy_save_aiready', {
				schema: ( schemaToggle && schemaToggle.checked ) ? '1' : '0',
				robots: ( robotsToggle && robotsToggle.checked ) ? '1' : '0',
				llms: ( llmsToggle && llmsToggle.checked ) ? '1' : '0'
			} ).then( function ( res ) {
				saveBtn.disabled = false;
				if ( ! res || ! res.success ) {
					setStatus( statusEl, ( res && res.data && res.data.message ) || t( 'error' ), 'error' );
					return;
				}
				setStatus( statusEl, ( res.data && res.data.message ) || t( 'saved' ), 'ok' );
				// Reload so the server-rendered status lines reflect the new state.
				window.setTimeout( function () {
					window.location.reload();
				}, 900 );
			} );
		} );
	}

	/* ------------------------------------------------------------------ */
	/*  AI crawlers + IndexNow (settings)                                  */
	/* ------------------------------------------------------------------ */

	function initCrawlersIndexNow() {
		var saveBtn = $( '#llemmy-save-crawlers' );
		if ( ! saveBtn ) {
			return; // not the settings page.
		}

		var statusEl = $( '#llemmy-crawlers-status' );
		var crawlersToggle = $( '#llemmy-crawler-tracking' );
		var indexnowToggle = $( '#llemmy-indexnow-enabled' );
		var pingToggle = $( '#llemmy-install-ping' );
		var testBtn = $( '#llemmy-indexnow-test' );
		var testStatus = $( '#llemmy-indexnow-test-status' );

		saveBtn.addEventListener( 'click', function () {
			setStatus( statusEl, t( 'saving' ) );
			saveBtn.disabled = true;
			ajax( 'llemmy_save_crawlers', {
				crawler_tracking: ( crawlersToggle && crawlersToggle.checked ) ? '1' : '0',
				indexnow: ( indexnowToggle && indexnowToggle.checked ) ? '1' : '0',
				install_ping: ( pingToggle && pingToggle.checked ) ? '1' : '0'
			} ).then( function ( res ) {
				saveBtn.disabled = false;
				if ( ! res || ! res.success ) {
					setStatus( statusEl, ( res && res.data && res.data.message ) || t( 'error' ), 'error' );
					return;
				}
				setStatus( statusEl, ( res.data && res.data.message ) || t( 'saved' ), 'ok' );
				// Reload so the key-file link, test button and log reflect
				// the new state.
				window.setTimeout( function () {
					window.location.reload();
				}, 900 );
			} );
		} );

		if ( testBtn ) {
			testBtn.addEventListener( 'click', function () {
				setStatus( testStatus, t( 'testing' ) );
				testBtn.disabled = true;
				ajax( 'llemmy_indexnow_test', {} ).then( function ( res ) {
					testBtn.disabled = false;
					if ( ! res || ! res.success ) {
						setStatus( testStatus, ( res && res.data && res.data.message ) || t( 'error' ), 'error' );
						return;
					}
					setStatus( testStatus, ( res.data && res.data.message ) || t( 'saved' ), 'ok' );
				} );
			} );
		}
	}

	/* ------------------------------------------------------------------ */
	/*  Dashboard                                                          */
	/* ------------------------------------------------------------------ */

	function renderHealth( data ) {
		var node = $( '#llemmy-health' );
		if ( ! node ) {
			return;
		}
		clear( node );

		var tag = ( data && data.tag ) || {};
		var verify = ( data && data.verify ) || null;

		var statusText;
		var kind = 'neutral';
		if ( ! tag.enabled ) {
			statusText = t( 'tagDisabled' );
		} else if ( tag.external ) {
			statusText = t( 'tagExternal' );
			kind = 'info';
		} else if ( verify && verify.installed ) {
			statusText = t( 'tagDetected' );
			kind = 'ok';
		} else if ( tag.will_inject ) {
			statusText = t( 'tagWaiting' );
			kind = 'info';
		} else {
			statusText = t( 'tagWaiting' );
		}

		var row = el( 'div', { 'class': 'llemmy-health-row' } );
		row.appendChild( el( 'span', { 'class': 'llemmy-dot is-' + kind } ) );
		row.appendChild( el( 'span', { 'class': 'llemmy-health-text' }, statusText ) );
		node.appendChild( row );

		if ( verify && verify.last_seen_at ) {
			var seen = new Date( verify.last_seen_at );
			var seenText = isNaN( seen.getTime() ) ? String( verify.last_seen_at ) : t( 'lastHit' ).replace( '%s', seen.toLocaleString() );
			node.appendChild( el( 'div', { 'class': 'llemmy-health-sub' }, seenText ) );
		}
	}

	function renderSnapshot( data ) {
		var node = $( '#llemmy-snapshot' );
		if ( ! node ) {
			return;
		}
		clear( node );

		var o = ( data && data.overview ) || null;
		if ( ! o ) {
			node.appendChild( el( 'p', { 'class': 'llemmy-empty-line' }, t( 'snapshotPending', t( 'notEnoughData' ) ) ) );
			return;
		}

		node.appendChild( proportionNode( t( 'visibility' ), o.visibility ) );
		node.appendChild( proportionNode( t( 'shareOfVoice' ), o.shareOfVoice ) );
		node.appendChild( sentimentNode( t( 'sentiment' ), o.sentiment ) );
		node.appendChild( scoreNode( t( 'geoScore' ), ( o.geoScore === undefined ? null : o.geoScore ) ) );
	}

	function renderTraffic( data ) {
		var node = $( '#llemmy-traffic' );
		if ( ! node ) {
			return;
		}
		clear( node );

		var s = ( data && data.summary ) || null;
		if ( ! s ) {
			node.appendChild( el( 'p', { 'class': 'llemmy-empty-line' }, t( 'trafficPending', t( 'noData' ) ) ) );
			return;
		}

		var grid = el( 'div', { 'class': 'llemmy-traffic-grid' } );

		// Flagship trend: AI sessions by day, from the (new) by_day series.
		var trendCol = el( 'div', { 'class': 'llemmy-traffic-trend' } );
		trendCol.appendChild( el( 'h4', { 'class': 'llemmy-subhead' }, t( 'aiSessionsTrend', 'AI sessions trend' ) ) );
		var areaMount = el( 'div', { 'class': 'llemmy-area-mount' } );
		trendCol.appendChild( areaMount );
		grid.appendChild( trendCol );

		var byDay = s.by_day || [];
		areaChart( areaMount, byDay.map( function ( d ) { return d.ai_sessions; } ), { color: 'var(--llemmy-chart-1)', emptyText: t( 'noData' ) } );

		var sideCol = el( 'div', { 'class': 'llemmy-traffic-side' } );

		var engineWrap = el( 'div', { 'class': 'llemmy-traffic-engines' } );
		engineWrap.appendChild( el( 'h4', { 'class': 'llemmy-subhead' }, t( 'byEngine' ) ) );
		var donutMount = el( 'div', { 'class': 'llemmy-donut-mount' } );
		engineWrap.appendChild( donutMount );
		sideCol.appendChild( engineWrap );

		donutChart( donutMount, ( s.by_engine || [] ).map( function ( row ) {
			return { label: row.engine || '', value: row.sessions || 0 };
		} ), { size: 118, thickness: 14, emptyText: t( 'noData' ) } );

		var breakdownWrap = el( 'div', { 'class': 'llemmy-traffic-breakdown' } );
		breakdownWrap.appendChild( el( 'h4', { 'class': 'llemmy-subhead' }, t( 'trafficBreakdown', 'Confirmed vs suspected vs other' ) ) );
		var barsMount = el( 'div', { 'class': 'llemmy-bars-mount' } );
		breakdownWrap.appendChild( barsMount );
		sideCol.appendChild( breakdownWrap );

		barRows( barsMount, [
			{ label: t( 'confirmedAi', 'Confirmed AI' ), value: s.ai_sessions || 0, color: 'var(--llemmy-chart-1)' },
			{ label: t( 'suspectedAi', 'Suspected AI' ), value: s.suspected_ai_sessions || 0, color: 'var(--llemmy-chart-3)' },
			{ label: t( 'otherSessions' ), value: s.other_sessions || 0, color: 'var(--llemmy-chart-5)' }
		], { emptyText: t( 'noData' ) } );

		grid.appendChild( sideCol );
		node.appendChild( grid );

		node.appendChild( el( 'p', { 'class': 'description' }, t( 'trafficEstimatedNote', 'AI sessions are estimated from the on-site llemmy tag over the selected window.' ) ) );
	}

	function renderCitations( data ) {
		var node = $( '#llemmy-citations' );
		if ( ! node ) {
			return;
		}
		clear( node );

		var c = ( data && data.citations ) || null;
		if ( ! c ) {
			node.appendChild( el( 'p', { 'class': 'llemmy-empty-line' }, t( 'notEnoughData' ) ) );
			return;
		}

		var yourPages = c.yourPages || [];
		var sources = c.citationSources || [];
		var ownDomain = c.ownDomain || '';

		var citationFormat = function ( v ) { return num( v ) + ' ' + t( 'citations' ); };

		// YOUR pages winning AI citations (own domain only) — the headline.
		node.appendChild( el( 'h4', { 'class': 'llemmy-subhead' }, t( 'yourCitedPages' ) ) );
		var pagesMount = el( 'div', { 'class': 'llemmy-bars-mount' } );
		node.appendChild( pagesMount );
		if ( yourPages.length ) {
			barRows( pagesMount, yourPages.map( function ( row ) {
				var url = String( row.url || '' );
				var editUrl = String( row.edit_url || '' );
				// Link a cited page to its wp-admin editor when it maps to a local post,
				// so the user can inspect/edit the structure that won the citation.
				return {
					label: url,
					value: row.citations || 0,
					color: 'var(--llemmy-chart-1)',
					href: editUrl || url,
					internal: !! editUrl,
					title: editUrl ? t( 'editInWp' ) : ''
				};
			} ), { format: citationFormat } );
		} else {
			pagesMount.appendChild( el( 'p', { 'class': 'llemmy-empty-line' }, ownDomain ? t( 'noOwnPagesCited' ) : t( 'setDomainForPages' ) ) );
		}

		// Where AI sources its answers (all domains, incl. competitors) — clearly labelled as context.
		if ( sources.length ) {
			node.appendChild( el( 'h4', { 'class': 'llemmy-subhead' }, t( 'citationSources' ) ) );
			var sourcesMount = el( 'div', { 'class': 'llemmy-bars-mount' } );
			node.appendChild( sourcesMount );
			barRows( sourcesMount, sources.map( function ( row, idx ) {
				var label = ( row.domain || '' ) + ( row.isOwn ? ' (' + t( 'youLabel' ) + ')' : '' );
				return {
					label: label,
					value: row.citations || 0,
					color: row.isOwn ? 'var(--llemmy-chart-1)' : ( 'var(--llemmy-chart-' + ( ( idx % 4 ) + 2 ) + ')' )
				};
			} ), { format: citationFormat } );
		}
	}

	// Band B2: visibility over time (you vs competitors). Own ajax round trip
	// (llemmy_metric_series), independent of the Band B traffic window — this
	// chart is always the last 30 days, daily resolution.
	function renderVisibilityTrend( data ) {
		var node = $( '#llemmy-visibility-trend' );
		if ( ! node ) {
			return;
		}
		clear( node );

		var buckets = ( data && data.buckets ) || [];
		var metrics = ( data && data.metrics ) || {};
		var visibility = metrics.visibility;

		if ( ! buckets.length || ! visibility || ! visibility.brands || ! visibility.brands.length ) {
			node.appendChild( el( 'p', { 'class': 'llemmy-empty-line' }, t( 'trendPending', t( 'notEnoughData' ) ) ) );
			return;
		}

		var labels = buckets.map( function ( b ) { return fmtDate( b.date ); } );

		function toSeries( metricSeries ) {
			return ( metricSeries.brands || [] ).map( function ( b, idx ) {
				return {
					name: b.name || '',
					primary: !! b.primary,
					color: b.primary ? 'var(--llemmy-chart-1)' : ( 'var(--llemmy-chart-' + ( ( idx % 4 ) + 2 ) + ')' ),
					points: b.points || []
				};
			} );
		}

		node.appendChild( el( 'h4', { 'class': 'llemmy-subhead' }, t( 'visibility' ) ) );
		var visMount = el( 'div', { 'class': 'llemmy-multiline-mount' } );
		node.appendChild( visMount );
		multiLine( visMount, toSeries( visibility ), { labels: labels, max: 100, unit: '%', emptyText: t( 'noData' ) } );

		// Sentiment over the same window, when the metric has data — a smaller
		// companion chart, no legend duplication (same brand colors/order).
		var sentiment = metrics.sentiment;
		if ( sentiment && sentiment.brands && sentiment.brands.length ) {
			node.appendChild( el( 'h4', { 'class': 'llemmy-subhead' }, t( 'sentiment' ) ) );
			var sentMount = el( 'div', { 'class': 'llemmy-multiline-mount llemmy-multiline-mount-small' } );
			node.appendChild( sentMount );
			multiLine( sentMount, toSeries( sentiment ), { labels: labels, max: 100, height: 120, legend: false, emptyText: t( 'noData' ) } );
		}

		node.appendChild( el( 'p', { 'class': 'description' }, t( 'trendDailyNote' ) ) );
	}

	function loadVisibilityTrend() {
		ajax( 'llemmy_metric_series', { range: '30d' } ).then( function ( res ) {
			renderVisibilityTrend( ( res && res.success ) ? ( res.data || {} ) : null );
		} );
	}

	// Band F: AI referral funnel (landed -> engaged -> intent -> converted),
	// split by channel. One barRows column per channel that had any landed
	// sessions, so the drop-off within each channel reads as a shrinking bar
	// stack; channels with zero landed sessions in the window are omitted
	// rather than shown as a row of empty bars.
	function renderFunnel( data ) {
		var node = $( '#llemmy-funnel' );
		if ( ! node ) {
			return;
		}
		clear( node );

		var channels = ( data && data.channels ) || [];
		var windowDays = ( data && data.window_days ) || 0;
		var withData = channels.filter( function ( c ) { return c && c.landed > 0; } );

		if ( ! withData.length ) {
			node.appendChild( el( 'p', { 'class': 'llemmy-empty-line' }, t( 'notEnoughData' ) ) );
			return;
		}

		var stageKeys = [ 'landed', 'engaged', 'intent', 'converted' ];
		var stageLabels = {
			landed: t( 'funnelLanded' ),
			engaged: t( 'funnelEngaged' ),
			intent: t( 'funnelIntent' ),
			converted: t( 'funnelConverted' )
		};
		var channelColor = {
			'AI': 'var(--llemmy-chart-1)',
			'Suspected AI': 'var(--llemmy-chart-3)',
			'Organic': 'var(--llemmy-chart-5)'
		};
		var channelLabel = {
			'AI': t( 'funnelChannelAi' ),
			'Suspected AI': t( 'funnelChannelSuspected' ),
			'Organic': t( 'funnelChannelOrganic' )
		};

		// Size the grid to the channels that actually have traffic (1-3) so a
		// single-channel site fills the row instead of leaving dead columns.
		var grid = el( 'div', { 'class': 'llemmy-funnel-grid llemmy-funnel-grid--' + Math.min( 3, withData.length ) } );
		withData.forEach( function ( c ) {
			var col = el( 'div', { 'class': 'llemmy-funnel-col' } );
			col.appendChild( el( 'h4', { 'class': 'llemmy-subhead' }, channelLabel[ c.channel ] || c.channel || '' ) );
			var mount = el( 'div', { 'class': 'llemmy-bars-mount' } );
			col.appendChild( mount );
			barRows( mount, stageKeys.map( function ( key ) {
				return { label: stageLabels[ key ], value: c[ key ] || 0, color: channelColor[ c.channel ] || 'var(--llemmy-chart-1)' };
			} ), { peak: c.landed || 1 } );
			grid.appendChild( col );
		} );
		node.appendChild( grid );

		node.appendChild( el( 'p', { 'class': 'description' }, t( 'funnelEstimatedNote' ).replace( '%d', String( windowDays ) ) ) );
	}

	function loadFunnel() {
		ajax( 'llemmy_tag_funnel', { window: '28' } ).then( function ( res ) {
			renderFunnel( ( res && res.success ) ? ( res.data || {} ) : null );
		} );
	}

	// Fill a hero KPI tile's value/meta/gauge for a proportion metric
	// (value/n/ciLow/ciHigh, 0..100). Reuses the same "n=0/null -> not enough
	// data yet" integrity rule as proportionNode; the gauge itself never
	// draws a value arc for an empty metric.
	function renderProportionKpi( kpi, metric, color ) {
		if ( ! metric || metric.value === null || metric.value === undefined || 0 === metric.n ) {
			kpi.valueEl.classList.add( 'is-empty' );
			kpi.valueEl.textContent = t( 'notEnoughData' );
			gauge( kpi.chartMount, null, { size: 64, thickness: 7, hideValue: true, color: color } );
			return;
		}
		countUp( kpi.valueEl, metric.value, { suffix: '%', decimals: 1 } );
		var parts = [ 'n=' + num( metric.n ) ];
		if ( metric.ciLow !== null && metric.ciLow !== undefined && metric.ciHigh !== null && metric.ciHigh !== undefined ) {
			parts.push( t( 'ciLabel' ) + ' ' + pct( metric.ciLow ) + '-' + pct( metric.ciHigh ) + '%' );
		}
		kpi.metaEl.textContent = '(' + parts.join( ', ' ) + ')';
		gauge( kpi.chartMount, metric.value, { size: 64, thickness: 7, hideValue: true, color: color } );
	}

	// Band A: the hero KPI strip. AI readiness is local (always available,
	// read from a data attribute PHP already computed); the other five come
	// from the ajax payload and follow the same integrity rules as the rest
	// of the dashboard (proportions carry n + CI, sentiment carries n with no
	// CI, scores carry neither).
	function renderHero( data ) {
		var node = $( '#llemmy-hero' );
		if ( ! node ) {
			return;
		}
		clear( node );
		var grid = el( 'div', { 'class': 'llemmy-hero-grid' } );
		node.appendChild( grid );

		var o = ( data && data.overview ) || null;
		var s = ( data && data.summary ) || null;

		// 1. AI readiness (local, always populated).
		var kpi1 = kpiTile( t( 'aiReadiness', 'AI readiness' ) );
		grid.appendChild( kpi1.card );
		var readinessAttr = node.getAttribute( 'data-readiness' );
		var readiness = ( null === readinessAttr || '' === readinessAttr ) ? null : parseInt( readinessAttr, 10 );
		if ( null === readiness || isNaN( readiness ) ) {
			kpi1.valueEl.classList.add( 'is-empty' );
			kpi1.valueEl.textContent = t( 'notEnoughData' );
		} else {
			countUp( kpi1.valueEl, readiness, {} );
			kpi1.metaEl.textContent = '/100';
			gauge( kpi1.chartMount, readiness, { size: 64, thickness: 7, hideValue: true, color: 'var(--llemmy-chart-1)' } );
		}

		// 2. GEO score.
		var kpi2 = kpiTile( t( 'geoScore' ) );
		grid.appendChild( kpi2.card );
		var geoScore = o ? o.geoScore : null;
		if ( geoScore === null || geoScore === undefined ) {
			kpi2.valueEl.classList.add( 'is-empty' );
			kpi2.valueEl.textContent = t( 'notEnoughData' );
			gauge( kpi2.chartMount, null, { size: 64, thickness: 7, hideValue: true, color: 'var(--llemmy-chart-2)' } );
		} else {
			countUp( kpi2.valueEl, geoScore, {} );
			kpi2.metaEl.textContent = '/100';
			gauge( kpi2.chartMount, geoScore, { size: 64, thickness: 7, hideValue: true, color: 'var(--llemmy-chart-2)' } );
		}

		// 3. AI visibility (proportion, n + CI).
		var kpi3 = kpiTile( t( 'visibility' ) );
		grid.appendChild( kpi3.card );
		renderProportionKpi( kpi3, o && o.visibility, 'var(--llemmy-chart-1)' );

		// 4. Share of voice (proportion, n + CI).
		var kpi4 = kpiTile( t( 'shareOfVoice' ) );
		grid.appendChild( kpi4.card );
		renderProportionKpi( kpi4, o && o.shareOfVoice, 'var(--llemmy-chart-3)' );

		// 5. AI sessions: count + sparkline from by_day. A count, not a
		// proportion, so it carries no n/CI — just the window it was
		// estimated over.
		var kpi5 = kpiTile( t( 'aiSessions' ) );
		grid.appendChild( kpi5.card );
		if ( s && ( 'number' === typeof s.ai_sessions ) ) {
			countUp( kpi5.valueEl, s.ai_sessions, {} );
			kpi5.metaEl.textContent = t( 'estimatedWindow', 'estimated over last %d days' ).replace( '%d', String( s.window_days || ( data && data.window ) || '' ) );
			sparkline( kpi5.chartMount, ( s.by_day || [] ).map( function ( d ) { return d.ai_sessions; } ), { color: 'var(--llemmy-chart-4)' } );
		} else {
			kpi5.valueEl.classList.add( 'is-empty' );
			kpi5.valueEl.textContent = t( 'notEnoughData' );
		}

		// 6. Sentiment: mean of n, NO CI (it is not a proportion).
		var kpi6 = kpiTile( t( 'sentiment' ) );
		grid.appendChild( kpi6.card );
		var sentiment = o && o.sentiment;
		if ( ! sentiment || sentiment.value === null || sentiment.value === undefined || 0 === sentiment.n ) {
			kpi6.valueEl.classList.add( 'is-empty' );
			kpi6.valueEl.textContent = t( 'notEnoughData' );
			gauge( kpi6.chartMount, null, { size: 64, thickness: 7, hideValue: true, color: 'var(--llemmy-chart-5)' } );
		} else {
			countUp( kpi6.valueEl, sentiment.value, { decimals: 1 } );
			kpi6.metaEl.textContent = '(' + t( 'meanOf' ) + ' ' + num( sentiment.n ) + ')';
			gauge( kpi6.chartMount, sentiment.value, { size: 64, thickness: 7, hideValue: true, color: 'var(--llemmy-chart-5)' } );
		}
	}

	// Band C: AI crawlers (LOCAL data). Unlike the other bands this is not
	// ajax-driven — class-llemmy-admin.php already computed
	// Llemmy_Crawlers::summary() and printed it as an inline JSON <script>
	// (never innerHTML'd), so this just reads that and draws the same chart
	// primitives used everywhere else. No-ops entirely when the card is
	// absent (crawler tracking off) or we are not on the dashboard screen.
	function initCrawlersBand() {
		var band = $( '#llemmy-crawlers' );
		if ( ! band ) {
			return;
		}
		var dataNode = $( '#llemmy-crawlers-data' );
		if ( ! dataNode ) {
			return;
		}
		var payload;
		try {
			payload = JSON.parse( dataNode.textContent || '{}' );
		} catch ( e ) {
			return;
		}

		var byKind = payload.by_kind || {};
		donutChart( $( '#llemmy-crawlers-donut', band ), [
			{ label: t( 'retrieval', 'Retrieval' ), value: byKind.retrieval || 0, color: 'var(--llemmy-chart-1)' },
			{ label: t( 'training', 'Training' ), value: byKind.training || 0, color: 'var(--llemmy-chart-3)' },
			{ label: t( 'agent', 'Agent' ), value: byKind.agent || 0, color: 'var(--llemmy-chart-4)' }
		], { size: 110, thickness: 13, emptyText: t( 'noData' ) } );

		barRows( $( '#llemmy-crawlers-bots', band ), ( payload.top_bots || [] ).map( function ( b, idx ) {
			return { label: ( b.bot || '' ) + ' (' + ( b.kind || '' ) + ')', value: b.hits || 0, color: 'var(--llemmy-chart-' + ( ( idx % 5 ) + 1 ) + ')' };
		} ), { emptyText: t( 'noData' ) } );

		barRows( $( '#llemmy-crawlers-paths', band ), ( payload.top_paths || [] ).map( function ( p, idx ) {
			return { label: p.path || '', value: p.hits || 0, color: 'var(--llemmy-chart-' + ( ( idx % 5 ) + 1 ) + ')' };
		} ), { emptyText: t( 'noData' ) } );

		var count404 = $( '#llemmy-crawlers-404', band );
		if ( count404 ) {
			countUp( count404, payload.err404 || 0, {} );
		}
	}

	function loadDashboard() {
		var status = $( '#llemmy-dashboard-status' );
		var windowSel = $( '#llemmy-window' );
		var win = windowSel ? windowSel.value : '28';

		setStatus( status, t( 'loading' ) );
		ajax( 'llemmy_dashboard_data', { window: win } ).then( function ( res ) {
			if ( ! res || ! res.success ) {
				setStatus( status, ( res && res.data && res.data.message ) || t( 'error' ), 'error' );
				return;
			}
			setStatus( status, '' );
			var data = res.data || {};
			renderHealth( data );
			renderHero( data );
			renderSnapshot( data );
			renderTraffic( data );
			renderCitations( data );
		} );
	}

	// Free-tier merchandising: a locked-but-previewed "what a plan unlocks" card
	// at the bottom of the dashboard. Never shown to paid accounts, and it never
	// hides the free user's own data above — it only advertises the added depth.
	function renderUpsell() {
		var node = $( '#llemmy-upsell' );
		if ( ! node ) {
			return;
		}
		// Only advertise the paid depth to connected free accounts: a paid account
		// already has it, and an unconnected one should connect (free) first.
		if ( ent.paid || ! L.connected ) {
			node.hidden = true;
			return;
		}

		clear( node );
		node.hidden = false;
		node.appendChild( el( 'h2', null, t( 'upsellTitle' ) ) );
		node.appendChild( el( 'p', { 'class': 'description llemmy-upsell-intro' }, t( 'upsellIntro' ) ) );

		var grid = el( 'div', { 'class': 'llemmy-upsell-grid' } );

		// Left: a clearly-labelled SAMPLE of the paid campaign-impact chart.
		var preview = el( 'div', { 'class': 'llemmy-upsell-preview' } );
		preview.appendChild( el( 'div', { 'class': 'llemmy-subhead' }, t( 'upsellSampleLabel' ) ) );
		var barsMount = el( 'div', { 'class': 'llemmy-grouped-bars-mount' } );
		preview.appendChild( barsMount );
		grid.appendChild( preview );

		// Right: what a plan adds + a single attributed CTA.
		var copy = el( 'div', { 'class': 'llemmy-upsell-copy' } );
		var list = el( 'ul', { 'class': 'llemmy-upsell-list' } );
		[ t( 'upsellCampaigns' ), t( 'upsellCompetitors' ), t( 'upsellBriefs' ), t( 'upsellCrawlers' ) ].forEach( function ( item ) {
			list.appendChild( el( 'li', null, item ) );
		} );
		copy.appendChild( list );
		if ( ent.freeBriefs > 0 ) {
			copy.appendChild( el( 'p', { 'class': 'llemmy-upsell-briefs' }, t( 'freeBriefsLeft' ).replace( '%d', String( ent.freeBriefs ) ) ) );
		}
		copy.appendChild( el( 'a', { 'class': 'button button-primary', href: pricingUrl( 'dashboard-upsell' ), target: '_blank', rel: 'noopener' }, t( 'buyPlan' ) ) );
		grid.appendChild( copy );

		node.appendChild( grid );

		// Draw after the mount is in the DOM so groupedBars can measure its width.
		groupedBars( barsMount, [
			{ label: t( 'visibility' ), values: [ 41, 58 ], delta: '+17' },
			{ label: t( 'shareOfVoice' ), values: [ 24, 33 ], delta: '+9' },
			{ label: t( 'citationRate', 'Citation rate' ), values: [ 12, 21 ], delta: '+9' }
		], {
			series: [
				{ name: t( 'baselineLabel', 'Baseline' ), color: 'var(--llemmy-chart-5)' },
				{ name: t( 'currentLabel', 'Current' ), color: 'var(--llemmy-chart-1)' }
			],
			max: 100,
			unit: '%'
		} );
	}

	function initDashboard() {
		if ( ! $( '#llemmy-snapshot' ) ) {
			return; // not the dashboard page.
		}

		var refreshBtn = $( '#llemmy-refresh-dashboard' );
		if ( refreshBtn ) {
			refreshBtn.addEventListener( 'click', function () {
				loadDashboard();
				if ( $( '#llemmy-visibility-trend' ) ) {
					loadVisibilityTrend();
				}
				if ( $( '#llemmy-funnel' ) ) {
					loadFunnel();
				}
			} );
		}

		var windowSel = $( '#llemmy-window' );
		if ( windowSel ) {
			windowSel.addEventListener( 'change', loadDashboard );
		}

		var recheckBtn = $( '#llemmy-recheck-tag' );
		if ( recheckBtn ) {
			recheckBtn.addEventListener( 'click', function () {
				var status = $( '#llemmy-dashboard-status' );
				setStatus( status, t( 'recheck' ) );
				recheckBtn.disabled = true;
				ajax( 'llemmy_recheck_tag', {} ).then( function ( res ) {
					recheckBtn.disabled = false;
					if ( ! res || ! res.success ) {
						setStatus( status, ( res && res.data && res.data.message ) || t( 'error' ), 'error' );
						return;
					}
					setStatus( status, ( res.data && res.data.message ) || '', 'ok' );
					loadDashboard();
				} );
			} );
		}

		// Local (non-ajax) band: safe to draw immediately, independent of the
		// ajax-driven bands above.
		initCrawlersBand();

		loadDashboard();

		// Own ajax round trips, guarded on their mount existing (both bands are
		// dashboard-only): visibility/sentiment over time, then the referral funnel.
		if ( $( '#llemmy-visibility-trend' ) ) {
			loadVisibilityTrend();
		}
		if ( $( '#llemmy-funnel' ) ) {
			loadFunnel();
		}

		// Merchandising band (synchronous, from the localized entitlements).
		renderUpsell();
	}

	/* ------------------------------------------------------------------ */
	/*  Meta box: brief generation                                         */
	/* ------------------------------------------------------------------ */

	// Escape then apply light markdown so API output can never inject HTML.
	function escapeHtml( str ) {
		return String( str )
			.replace( /&/g, '&amp;' )
			.replace( /</g, '&lt;' )
			.replace( />/g, '&gt;' )
			.replace( /"/g, '&quot;' )
			.replace( /'/g, '&#39;' );
	}

	// Very small, safe markdown renderer: escapes first, then headings/bold/
	// list/paragraph structure only. No raw HTML from the API is ever trusted.
	function renderMarkdown( md ) {
		var lines = String( md ).split( /\r?\n/ );
		var html = '';
		var inList = false;

		function closeList() {
			if ( inList ) {
				html += '</ul>';
				inList = false;
			}
		}

		lines.forEach( function ( raw ) {
			var line = raw.replace( /\s+$/, '' );
			var esc = escapeHtml( line );

			// Inline bold **text** -> <strong> (operating on escaped text).
			esc = esc.replace( /\*\*([^*]+)\*\*/g, '<strong>$1</strong>' );

			var h = /^(#{1,6})\s+(.*)$/.exec( line );
			if ( h ) {
				closeList();
				var level = Math.min( 6, h[ 1 ].length );
				var text = escapeHtml( h[ 2 ] ).replace( /\*\*([^*]+)\*\*/g, '<strong>$1</strong>' );
				html += '<h' + level + '>' + text + '</h' + level + '>';
				return;
			}

			var li = /^[-*]\s+(.*)$/.exec( line );
			if ( li ) {
				if ( ! inList ) {
					html += '<ul>';
					inList = true;
				}
				var itemText = escapeHtml( li[ 1 ] ).replace( /\*\*([^*]+)\*\*/g, '<strong>$1</strong>' );
				html += '<li>' + itemText + '</li>';
				return;
			}

			closeList();
			if ( '' === line.trim() ) {
				return;
			}
			html += '<p>' + esc + '</p>';
		} );

		closeList();
		return html;
	}

	function initMetabox() {
		var box = $( '.llemmy-brief-box' );
		if ( ! box ) {
			return; // not on an editor screen with the meta box.
		}

		var genBtn = $( '#llemmy-generate-brief', box );
		var toneSel = $( '#llemmy-brief-tone', box );
		var spinner = $( '.llemmy-brief-spinner', box );
		var statusEl = $( '#llemmy-brief-status', box );
		var resultWrap = $( '#llemmy-brief-result', box );
		var mdNode = $( '#llemmy-brief-markdown', box );
		var copyBtn = $( '#llemmy-copy-brief', box );
		var postId = box.getAttribute( 'data-post-id' ) || '0';

		var lastText = '';

		// Grab the current editor title (classic or block editor) if available.
		function currentTitle() {
			// Block editor.
			try {
				if ( window.wp && wp.data && wp.data.select( 'core/editor' ) ) {
					var titl = wp.data.select( 'core/editor' ).getEditedPostAttribute( 'title' );
					if ( titl ) {
						return String( titl );
					}
				}
			} catch ( e ) {
				// ignore.
			}
			// Classic editor.
			var classic = document.getElementById( 'title' );
			if ( classic && classic.value ) {
				return classic.value;
			}
			return '';
		}

		function showQuotaError( message, pricingUrl ) {
			clear( statusEl );
			var wrap = el( 'div', { 'class': 'llemmy-quota-error' } );
			wrap.appendChild( el( 'p', null, message ) );
			if ( pricingUrl ) {
				var a = el( 'a', { href: pricingUrl, target: '_blank', rel: 'noopener' }, t( 'buyPlan' ) );
				wrap.appendChild( a );
			}
			statusEl.appendChild( wrap );
		}

		genBtn.addEventListener( 'click', function () {
			clear( statusEl );
			statusEl.textContent = t( 'generating' );
			if ( spinner ) {
				spinner.classList.add( 'is-active' );
			}
			genBtn.disabled = true;

			ajax( 'llemmy_generate_brief', {
				post_id: postId,
				tone: toneSel ? toneSel.value : 'neutral',
				title: currentTitle()
			} ).then( function ( res ) {
				genBtn.disabled = false;
				if ( spinner ) {
					spinner.classList.remove( 'is-active' );
				}
				if ( ! res || ! res.success ) {
					var msg = ( res && res.data && res.data.message ) || t( 'error' );
					var pricing = ( res && res.data && res.data.pricing_url ) || '';
					showQuotaError( msg, pricing );
					if ( resultWrap ) {
						resultWrap.hidden = true;
					}
					return;
				}
				statusEl.textContent = '';
				lastText = ( res.data && res.data.text ) || '';
				if ( mdNode ) {
					// Safe: renderMarkdown escapes all API content first.
					mdNode.innerHTML = renderMarkdown( lastText );
				}
				if ( resultWrap ) {
					resultWrap.hidden = false;
				}
			} );
		} );

		if ( copyBtn ) {
			copyBtn.addEventListener( 'click', function () {
				if ( ! lastText ) {
					return;
				}
				var done = function () {
					copyBtn.textContent = t( 'copied' );
					setTimeout( function () {
						copyBtn.textContent = t( 'copy' );
					}, 1500 );
				};
				if ( navigator.clipboard && navigator.clipboard.writeText ) {
					navigator.clipboard.writeText( lastText ).then( done, function () {
						fallbackCopy( lastText );
						done();
					} );
				} else {
					fallbackCopy( lastText );
					done();
				}
			} );
		}

		function fallbackCopy( text ) {
			var ta = document.createElement( 'textarea' );
			ta.value = text;
			ta.setAttribute( 'readonly', '' );
			ta.style.position = 'absolute';
			ta.style.left = '-9999px';
			document.body.appendChild( ta );
			ta.select();
			try {
				document.execCommand( 'copy' );
			} catch ( e ) {
				// ignore.
			}
			document.body.removeChild( ta );
		}
	}

	/* ------------------------------------------------------------------ */
	/*  Content Studio                                                     */
	/* ------------------------------------------------------------------ */

	// Cache of campaigns for the "track effectiveness" dropdowns.
	var studioCampaigns = [];

	function fetchCampaignsInto( cb ) {
		ajax( 'llemmy_campaigns', {} ).then( function ( res ) {
			if ( res && res.success && res.data && res.data.campaigns ) {
				studioCampaigns = res.data.campaigns;
			}
			if ( cb ) {
				cb();
			}
		} );
	}

	// Build the "track effectiveness" controls for one opportunity card.
	// Topic gaps have no prompt to track, so tracking is hidden for them.
	function buildTrackControls( op ) {
		var wrap = el( 'div', { 'class': 'llemmy-track' } );
		var trackable = ( op.type === 'visibility_gap' ) && ( ( op.promptId && op.promptId !== '' ) || ( op.prompt && op.prompt !== '' ) );
		if ( ! trackable ) {
			return wrap; // empty: draft only, no campaign linkage.
		}

		wrap.appendChild( el( 'div', { 'class': 'llemmy-track-head' }, t( 'trackHeading' ) ) );
		wrap.appendChild( el( 'div', { 'class': 'llemmy-track-help' }, t( 'trackHelp' ) ) );

		var sel = el( 'select', { 'class': 'llemmy-track-campaign' } );
		sel.appendChild( el( 'option', { value: '' }, t( 'trackNone' ) ) );
		studioCampaigns.forEach( function ( c ) {
			sel.appendChild( el( 'option', { value: 'existing:' + c.id }, c.name || c.id ) );
		} );
		sel.appendChild( el( 'option', { value: 'new' }, t( 'trackNewCampaign' ) ) );
		wrap.appendChild( sel );

		var nameInput = el( 'input', { type: 'text', 'class': 'llemmy-track-newname', placeholder: t( 'newCampaignName' ) } );
		nameInput.hidden = true;
		wrap.appendChild( nameInput );

		sel.addEventListener( 'change', function () {
			nameInput.hidden = ( sel.value !== 'new' );
		} );

		return wrap;
	}

	// Resolve the chosen campaign target from a card's track controls into
	// { campaign_id, campaign_name } params for the create_draft handler.
	function trackParams( card ) {
		var out = {};
		var sel = $( '.llemmy-track-campaign', card );
		if ( ! sel || ! sel.value ) {
			return out;
		}
		if ( sel.value === 'new' ) {
			var nameInput = $( '.llemmy-track-newname', card );
			var name = ( nameInput && nameInput.value ) ? nameInput.value.trim() : '';
			if ( name ) {
				out.campaign_name = name;
			}
		} else if ( sel.value.indexOf( 'existing:' ) === 0 ) {
			out.campaign_id = sel.value.slice( 'existing:'.length );
		}
		return out;
	}

	// Render one opportunity card.
	function opportunityCard( op ) {
		var card = el( 'div', { 'class': 'llemmy-op' } );

		var head = el( 'div', { 'class': 'llemmy-op-head' } );
		var typeLabel = ( op.type === 'visibility_gap' ) ? t( 'visibilityGap' ) : t( 'topicGap' );
		head.appendChild( el( 'span', { 'class': 'llemmy-op-type is-' + op.type }, typeLabel ) );
		head.appendChild( el( 'h3', { 'class': 'llemmy-op-title' }, op.title || '' ) );
		card.appendChild( head );

		if ( op.why ) {
			card.appendChild( el( 'p', { 'class': 'llemmy-op-why' }, op.why ) );
		}

		// Metric: proportion with n + CI for visibility gaps; none for topic gaps.
		if ( op.type === 'visibility_gap' && op.metric ) {
			var metricLine = el( 'div', { 'class': 'llemmy-op-metric' } );
			metricLine.appendChild( el( 'span', { 'class': 'llemmy-op-metric-label' }, t( 'citedIn' ) + ' ' ) );
			// Reuse the proportion renderer's meta format for integrity.
			metricLine.appendChild( proportionInline( op.metric ) );
			card.appendChild( metricLine );
		}

		// Keyword chips.
		if ( op.keywords && op.keywords.length ) {
			var chips = el( 'div', { 'class': 'llemmy-chips' } );
			op.keywords.forEach( function ( kw ) {
				chips.appendChild( el( 'span', { 'class': 'llemmy-chip' }, kw ) );
			} );
			card.appendChild( chips );
		}

		// Free tier: show the opportunity, but lock generation behind an upgrade
		// nudge instead of letting the generate/draft calls 403.
		if ( ! canGenerate() ) {
			card.appendChild( upgradeNudge( t( 'lockedGenerate' ), t( 'upgrade' ) ) );
			return card;
		}

		// Actions row.
		var actions = el( 'div', { 'class': 'llemmy-op-actions' } );

		var toneSel = el( 'select', { 'class': 'llemmy-op-tone' } );
		[ 'neutral', 'professional', 'friendly', 'authoritative', 'conversational' ].forEach( function ( tn ) {
			toneSel.appendChild( el( 'option', { value: tn }, tn ) );
		} );
		var toneLabel = el( 'label', { 'class': 'llemmy-op-tone-label' }, t( 'tone' ) + ' ' );
		toneLabel.appendChild( toneSel );
		actions.appendChild( toneLabel );

		var genBtn = el( 'button', { type: 'button', 'class': 'button llemmy-op-generate' }, t( 'generateBrief' ) );
		actions.appendChild( genBtn );

		var status = el( 'span', { 'class': 'llemmy-inline-status llemmy-op-status', 'aria-live': 'polite' } );
		actions.appendChild( status );
		card.appendChild( actions );

		// Brief panel (hidden until generated).
		var panel = el( 'div', { 'class': 'llemmy-op-panel' } );
		panel.hidden = true;

		var mdNode = el( 'div', { 'class': 'llemmy-brief-markdown llemmy-op-markdown' } );
		panel.appendChild( mdNode );

		var track = buildTrackControls( op );
		panel.appendChild( track );

		var panelActions = el( 'div', { 'class': 'llemmy-op-panel-actions' } );
		var draftBtn = el( 'button', { type: 'button', 'class': 'button button-primary llemmy-op-draft' }, t( 'createDraft' ) );
		var copyBtn = el( 'button', { type: 'button', 'class': 'button llemmy-op-copy' }, t( 'copy' ) );
		panelActions.appendChild( draftBtn );
		panelActions.appendChild( copyBtn );
		var draftStatus = el( 'span', { 'class': 'llemmy-inline-status llemmy-op-draft-status', 'aria-live': 'polite' } );
		panelActions.appendChild( draftStatus );
		panel.appendChild( panelActions );

		card.appendChild( panel );

		var briefText = '';

		genBtn.addEventListener( 'click', function () {
			setStatus( status, t( 'generating' ) );
			genBtn.disabled = true;
			var params = {
				title: op.title || '',
				topic: op.prompt || '',
				tone: toneSel.value
			};
			// Send keywords as an indexed array (admin-ajax parses keywords[]).
			( op.keywords || [] ).forEach( function ( kw, i ) {
				params[ 'keywords[' + i + ']' ] = kw;
			} );
			ajax( 'llemmy_studio_brief', params ).then( function ( res ) {
				genBtn.disabled = false;
				if ( ! res || ! res.success ) {
					var msg = ( res && res.data && res.data.message ) || t( 'error' );
					var pricing = ( res && res.data && res.data.pricing_url ) || '';
					renderQuotaInto( status, msg, pricing );
					return;
				}
				setStatus( status, '' );
				briefText = ( res.data && res.data.text ) || '';
				// Safe: renderMarkdown escapes all API content first.
				mdNode.innerHTML = renderMarkdown( briefText );
				panel.hidden = false;
			} );
		} );

		copyBtn.addEventListener( 'click', function () {
			if ( ! briefText ) {
				return;
			}
			copyText( briefText, copyBtn );
		} );

		draftBtn.addEventListener( 'click', function () {
			if ( ! briefText ) {
				return;
			}
			setStatus( draftStatus, t( 'saving' ) );
			draftBtn.disabled = true;
			var params = {
				title: op.title || '',
				brief: briefText,
				type: op.type || 'topic_gap',
				prompt: op.prompt || '',
				prompt_id: op.promptId || ''
			};
			var tp = trackParams( card );
			if ( tp.campaign_id ) {
				params.campaign_id = tp.campaign_id;
			}
			if ( tp.campaign_name ) {
				params.campaign_name = tp.campaign_name;
			}
			ajax( 'llemmy_create_draft', params ).then( function ( res ) {
				draftBtn.disabled = false;
				if ( ! res || ! res.success ) {
					setStatus( draftStatus, ( res && res.data && res.data.message ) || t( 'error' ), 'error' );
					return;
				}
				renderDraftResult( draftStatus, res.data || {} );
				// If a new campaign was created, refresh the cache for other cards.
				if ( res.data && res.data.tracked ) {
					fetchCampaignsInto( null );
				}
			} );
		} );

		return card;
	}

	// Inline proportion: "value% (n=NN, 95% CI lo-hi%)" as a single node.
	function proportionInline( metric ) {
		var span = el( 'span', { 'class': 'llemmy-op-metric-value' } );
		if ( ! metric || metric.value === null || metric.value === undefined || 0 === metric.n ) {
			span.textContent = t( 'notEnoughData' );
			span.className += ' is-empty';
			return span;
		}
		var text = pct( metric.value ) + '%';
		var parts = [];
		if ( metric.n !== null && metric.n !== undefined ) {
			parts.push( 'n=' + num( metric.n ) );
		}
		if (
			metric.ciLow !== null && metric.ciLow !== undefined &&
			metric.ciHigh !== null && metric.ciHigh !== undefined
		) {
			parts.push( t( 'ciLabel' ) + ' ' + pct( metric.ciLow ) + '-' + pct( metric.ciHigh ) + '%' );
		}
		if ( parts.length ) {
			text += ' (' + parts.join( ', ' ) + ')';
		}
		span.textContent = text;
		return span;
	}

	// Render a quota/error message with an optional pricing link into a node.
	function renderQuotaInto( node, message, pricingUrl ) {
		if ( ! node ) {
			return;
		}
		clear( node );
		node.className = 'llemmy-inline-status is-error';
		var wrap = el( 'span', { 'class': 'llemmy-quota-inline' } );
		wrap.appendChild( el( 'span', null, message ) );
		if ( pricingUrl ) {
			wrap.appendChild( document.createTextNode( ' ' ) );
			wrap.appendChild( el( 'a', { href: pricingUrl, target: '_blank', rel: 'noopener' }, t( 'buyPlan' ) ) );
		}
		node.appendChild( wrap );
	}

	// Render a "Draft created -> Edit in WordPress" result.
	function renderDraftResult( node, data ) {
		if ( ! node ) {
			return;
		}
		clear( node );
		node.className = 'llemmy-inline-status is-ok';
		node.appendChild( el( 'span', null, t( 'draftCreated' ) + '. ' ) );
		if ( data.edit_url ) {
			node.appendChild( el( 'a', { href: data.edit_url }, t( 'editInWp' ) ) );
		}
		if ( data.tracked ) {
			node.appendChild( el( 'span', { 'class': 'llemmy-pill' }, t( 'tracked' ) ) );
		}
		if ( data.notice ) {
			node.appendChild( el( 'div', { 'class': 'llemmy-track-help' }, data.notice ) );
		}
	}

	// Shared copy-to-clipboard with a "Copied" flash on the button.
	function copyText( text, btn ) {
		var done = function () {
			if ( ! btn ) {
				return;
			}
			var prev = btn.textContent;
			btn.textContent = t( 'copied' );
			setTimeout( function () {
				btn.textContent = prev;
			}, 1500 );
		};
		if ( navigator.clipboard && navigator.clipboard.writeText ) {
			navigator.clipboard.writeText( text ).then( done, function () {
				legacyCopy( text );
				done();
			} );
		} else {
			legacyCopy( text );
			done();
		}
	}

	function legacyCopy( text ) {
		var ta = document.createElement( 'textarea' );
		ta.value = text;
		ta.setAttribute( 'readonly', '' );
		ta.style.position = 'absolute';
		ta.style.left = '-9999px';
		document.body.appendChild( ta );
		ta.select();
		try {
			document.execCommand( 'copy' );
		} catch ( e ) {
			// ignore.
		}
		document.body.removeChild( ta );
	}

	var opportunitiesCache = [];

	function renderOpportunities( list ) {
		var node = $( '#llemmy-opportunities' );
		if ( ! node ) {
			return;
		}
		clear( node );
		opportunitiesCache = list || [];
		if ( ! opportunitiesCache.length ) {
			node.appendChild( el( 'p', { 'class': 'llemmy-empty-line' }, t( 'noOpportunities' ) ) );
			return;
		}
		opportunitiesCache.forEach( function ( op ) {
			node.appendChild( opportunityCard( op ) );
		} );
	}

	function loadOpportunities() {
		var status = $( '#llemmy-studio-status' );
		var node = $( '#llemmy-opportunities' );
		setStatus( status, t( 'loading' ) );

		function fetchOps() {
			ajax( 'llemmy_opportunities', {} ).then( function ( res ) {
				if ( ! res || ! res.success ) {
					setStatus( status, ( res && res.data && res.data.message ) || t( 'error' ), 'error' );
					if ( node ) {
						clear( node );
						node.appendChild( el( 'p', { 'class': 'llemmy-empty-line' }, ( res && res.data && res.data.message ) || t( 'error' ) ) );
					}
					return;
				}
				setStatus( status, '' );
				renderOpportunities( ( res.data && res.data.opportunities ) || [] );
			} );
		}

		// The "track effectiveness" dropdowns only appear when generation is
		// unlocked; skip the campaigns fetch on free (it is a paid feature and
		// would 403 needlessly). Opportunities themselves stay visible on free.
		if ( canGenerate() ) {
			fetchCampaignsInto( fetchOps );
		} else {
			fetchOps();
		}
	}

	// Batch: draft the top N opportunities in sequence, stopping on quota (403).
	function runBatch( count ) {
		var status = $( '#llemmy-studio-status' );
		var log = $( '#llemmy-batch-log' );
		var batchBtn = $( '#llemmy-batch-draft' );
		if ( ! opportunitiesCache.length ) {
			setStatus( status, t( 'noOpportunities' ), 'info' );
			return;
		}
		if ( log ) {
			log.hidden = false;
			clear( log );
			log.appendChild( el( 'div', { 'class': 'llemmy-batch-line' }, t( 'batchRunning' ) ) );
		}
		if ( batchBtn ) {
			batchBtn.disabled = true;
		}
		setStatus( status, t( 'batchRunning' ) );

		var targets = opportunitiesCache.slice( 0, count );
		var i = 0;

		function logLine( text, kind ) {
			if ( ! log ) {
				return;
			}
			var line = el( 'div', { 'class': 'llemmy-batch-line' + ( kind ? ' is-' + kind : '' ) }, text );
			log.appendChild( line );
			return line;
		}

		function finish( stopped ) {
			if ( batchBtn ) {
				batchBtn.disabled = false;
			}
			setStatus( status, stopped ? t( 'batchStopped' ) : t( 'batchDone' ), stopped ? 'error' : 'ok' );
		}

		function step() {
			if ( i >= targets.length ) {
				finish( false );
				return;
			}
			var op = targets[ i ];
			i++;
			var label = op.title || ( '#' + i );
			logLine( label + ': ' + t( 'generating' ) );

			var params = {
				title: op.title || '',
				topic: op.prompt || '',
				tone: 'neutral'
			};
			( op.keywords || [] ).forEach( function ( kw, k ) {
				params[ 'keywords[' + k + ']' ] = kw;
			} );

			ajax( 'llemmy_studio_brief', params ).then( function ( res ) {
				if ( ! res || ! res.success ) {
					var msg = ( res && res.data && res.data.message ) || t( 'error' );
					var pricing = ( res && res.data && res.data.pricing_url ) || '';
					var line = logLine( label + ': ' + msg, 'error' );
					if ( pricing && line ) {
						line.appendChild( document.createTextNode( ' ' ) );
						line.appendChild( el( 'a', { href: pricing, target: '_blank', rel: 'noopener' }, t( 'buyPlan' ) ) );
					}
					// STOP the batch only on a quota/plan (403) rejection; a
					// transient error on one opportunity moves on to the next.
					if ( res && res.data && res.data.is_quota ) {
						finish( true );
					} else {
						step();
					}
					return;
				}
				var brief = ( res.data && res.data.text ) || '';
				if ( ! brief ) {
					logLine( label + ': ' + t( 'error' ), 'error' );
					step();
					return;
				}
				// Create the draft (untracked in batch; user can attach later).
				ajax( 'llemmy_create_draft', {
					title: op.title || '',
					brief: brief,
					type: op.type || 'topic_gap',
					prompt: op.prompt || '',
					prompt_id: op.promptId || ''
				} ).then( function ( dres ) {
					if ( dres && dres.success && dres.data ) {
						var line = logLine( label + ': ' + t( 'draftCreated' ), 'ok' );
						if ( dres.data.edit_url && line ) {
							line.appendChild( document.createTextNode( ': ' ) );
							line.appendChild( el( 'a', { href: dres.data.edit_url }, t( 'editInWp' ) ) );
						}
					} else {
						logLine( label + ': ' + ( ( dres && dres.data && dres.data.message ) || t( 'error' ) ), 'error' );
					}
					step();
				} );
			} );
		}

		step();
	}

	function initContentStudio() {
		if ( ! $( '#llemmy-opportunities' ) ) {
			return; // not the Content Studio page.
		}

		var refreshBtn = $( '#llemmy-refresh-opportunities' );
		if ( refreshBtn ) {
			refreshBtn.addEventListener( 'click', loadOpportunities );
		}

		// Batch drafting is a generation feature: replace it with an upgrade
		// nudge on free rather than wiring a button that would 403.
		var batchControl = $( '.llemmy-batch-control' );
		if ( ! canGenerate() ) {
			if ( batchControl ) {
				clear( batchControl );
				batchControl.appendChild( upgradeNudge( t( 'lockedGenerate' ), t( 'upgrade' ) ) );
			}
		} else {
			var batchBtn = $( '#llemmy-batch-draft' );
			var batchCount = $( '#llemmy-batch-count' );
			if ( batchBtn ) {
				batchBtn.addEventListener( 'click', function () {
					var n = batchCount ? parseInt( batchCount.value, 10 ) : 3;
					if ( ! isFinite( n ) || n < 1 ) {
						n = 3;
					}
					runBatch( n );
				} );
			}
		}

		loadOpportunities();
	}

	/* ------------------------------------------------------------------ */
	/*  Campaigns                                                          */
	/* ------------------------------------------------------------------ */

	// Signed delta as plain text (e.g. "+4.2%"), or '' when either side lacks
	// answers behind it (n=0/null) — there is no honest delta to show then.
	// Shared by deltaNode() below and the groupedBars delta labels in
	// renderCampaignDetail().
	function formatDelta( baseline, current ) {
		if ( ! baseline || baseline.value === null || baseline.value === undefined || 0 === baseline.n ||
			! current || current.value === null || current.value === undefined || 0 === current.n ) {
			return '';
		}
		var d = Number( current.value ) - Number( baseline.value );
		var sign = ( d > 0 ) ? '+' : '';
		return sign + pct( d ) + '%';
	}

	// Signed delta between current and baseline proportion values, as a DOM node.
	function deltaNode( baseline, current ) {
		var text = formatDelta( baseline, current );
		var wrap = el( 'span', { 'class': 'llemmy-delta' } );
		if ( ! text ) {
			return wrap;
		}
		var cls = ( text.charAt( 0 ) === '+' ) ? 'is-up' : ( text.charAt( 0 ) === '-' ? 'is-down' : 'is-flat' );
		wrap.className = 'llemmy-delta ' + cls;
		wrap.textContent = text;
		return wrap;
	}

	// One impact row: label, baseline, current (+ delta). Proportions carry
	// n + 95% CI; sentiment is a mean with no CI. Null -> not enough data.
	function impactRow( label, baseline, current, isSentiment ) {
		var row = el( 'div', { 'class': 'llemmy-impact-row' } );
		row.appendChild( el( 'div', { 'class': 'llemmy-impact-label' }, label ) );

		var bWrap = el( 'div', { 'class': 'llemmy-impact-cell' } );
		bWrap.appendChild( el( 'div', { 'class': 'llemmy-impact-sub' }, t( 'baseline' ) ) );
		bWrap.appendChild( isSentiment ? sentimentValueNode( baseline ) : proportionInline( baseline ) );
		row.appendChild( bWrap );

		var cWrap = el( 'div', { 'class': 'llemmy-impact-cell' } );
		var cHead = el( 'div', { 'class': 'llemmy-impact-sub' } );
		cHead.appendChild( document.createTextNode( t( 'current' ) + ' ' ) );
		if ( ! isSentiment ) {
			cHead.appendChild( deltaNode( baseline, current ) );
		}
		cWrap.appendChild( cHead );
		cWrap.appendChild( isSentiment ? sentimentValueNode( current ) : proportionInline( current ) );
		row.appendChild( cWrap );

		return row;
	}

	// Sentiment value: "value (mean of n)" with no CI. Null -> not enough data.
	function sentimentValueNode( metric ) {
		var span = el( 'span', { 'class': 'llemmy-op-metric-value' } );
		if ( ! metric || metric.value === null || metric.value === undefined || 0 === metric.n ) {
			span.textContent = t( 'notEnoughData' );
			span.className += ' is-empty';
			return span;
		}
		var text = String( pct( metric.value ) );
		if ( metric.n !== null && metric.n !== undefined ) {
			text += ' (' + t( 'meanOf' ) + ' ' + num( metric.n ) + ')';
		}
		span.textContent = text;
		return span;
	}

	function renderCampaignDetail( data ) {
		var node = $( '#llemmy-campaign-detail' );
		if ( ! node ) {
			return;
		}
		clear( node );

		var baseline = data.baseline || {};
		var current = data.current || {};
		var meta = data.meta || {};

		// Visual: baseline vs current grouped bars, one group per metric. Sentiment
		// gets no delta label here either, mirroring impactRow()'s isSentiment skip
		// (it is a mean score, not a proportion — no apples-to-apples % delta).
		var chartGroups = [
			{ label: t( 'visibility' ), values: [ pointValue( baseline.visibility ), pointValue( current.visibility ) ], delta: formatDelta( baseline.visibility, current.visibility ) },
			{ label: t( 'shareOfVoice' ), values: [ pointValue( baseline.shareOfVoice ), pointValue( current.shareOfVoice ) ], delta: formatDelta( baseline.shareOfVoice, current.shareOfVoice ) },
			{ label: t( 'sentiment' ), values: [ pointValue( baseline.sentiment ), pointValue( current.sentiment ) ], delta: '' },
			{ label: t( 'citationRate' ), values: [ pointValue( baseline.citationRate ), pointValue( current.citationRate ) ], delta: formatDelta( baseline.citationRate, current.citationRate ) }
		];
		var chartMount = el( 'div', { 'class': 'llemmy-grouped-bars-mount' } );
		node.appendChild( chartMount );
		groupedBars( chartMount, chartGroups, {
			series: [
				{ name: t( 'baseline' ), color: 'var(--llemmy-chart-5)' },
				{ name: t( 'current' ), color: 'var(--llemmy-chart-1)' }
			],
			// No axis unit: this chart mixes percent metrics with sentiment (a
			// 0-100 mean score, not a percentage) on one shared 0-100 scale, so a
			// "%" suffix on every tick would mislabel the sentiment group.
			max: 100,
			emptyText: t( 'notEnoughData' )
		} );

		// Exact figures (n + 95% CI per proportion) below the chart — never regress
		// to the visual alone, the honest numbers stay available here.
		var grid = el( 'div', { 'class': 'llemmy-impact' } );
		grid.appendChild( impactRow( t( 'visibility' ), baseline.visibility, current.visibility, false ) );
		grid.appendChild( impactRow( t( 'shareOfVoice' ), baseline.shareOfVoice, current.shareOfVoice, false ) );
		grid.appendChild( impactRow( t( 'sentiment' ), baseline.sentiment, current.sentiment, true ) );
		grid.appendChild( impactRow( t( 'citationRate' ), baseline.citationRate, current.citationRate, false ) );
		node.appendChild( grid );

		// Meta line.
		var metaWrap = el( 'div', { 'class': 'llemmy-campaign-meta' } );
		if ( meta.elapsedDays !== null && meta.elapsedDays !== undefined ) {
			metaWrap.appendChild( el( 'span', { 'class': 'llemmy-meta-item' }, t( 'elapsedDays' ) + ': ' + num( meta.elapsedDays ) ) );
		}
		if ( meta.promptCount !== null && meta.promptCount !== undefined ) {
			metaWrap.appendChild( el( 'span', { 'class': 'llemmy-meta-item' }, t( 'promptsTracked' ) + ': ' + num( meta.promptCount ) ) );
		}
		if ( meta.startDate ) {
			metaWrap.appendChild( el( 'span', { 'class': 'llemmy-meta-item' }, t( 'started' ) + ': ' + fmtDate( meta.startDate ) ) );
		}
		node.appendChild( metaWrap );

		if ( data.appUrl ) {
			var link = el( 'p' );
			link.appendChild( el( 'a', { 'class': 'button', href: data.appUrl, target: '_blank', rel: 'noopener' }, t( 'openInLlemmy' ) ) );
			node.appendChild( link );
		}

		// Local WordPress content attached to this campaign.
		node.appendChild( el( 'h4', { 'class': 'llemmy-subhead' }, t( 'yourContent' ) ) );
		var localPosts = data.localPosts || [];
		if ( ! localPosts.length ) {
			node.appendChild( el( 'p', { 'class': 'llemmy-empty-line' }, t( 'noLocalPosts' ) ) );
		} else {
			var ul = el( 'ul', { 'class': 'llemmy-list' } );
			localPosts.forEach( function ( p ) {
				var li = el( 'li' );
				var keyWrap = el( 'span', { 'class': 'llemmy-list-key' } );
				keyWrap.appendChild( el( 'span', null, p.title || '' ) );
				keyWrap.appendChild( el( 'span', { 'class': 'llemmy-pill llemmy-status-pill' }, p.status || '' ) );
				li.appendChild( keyWrap );
				var valWrap = el( 'span', { 'class': 'llemmy-list-val' } );
				if ( p.edit_url ) {
					valWrap.appendChild( el( 'a', { href: p.edit_url }, t( 'edit' ) ) );
				}
				if ( p.view_url ) {
					valWrap.appendChild( document.createTextNode( ' ' ) );
					valWrap.appendChild( el( 'a', { href: p.view_url, target: '_blank', rel: 'noopener' }, t( 'view' ) ) );
				}
				li.appendChild( valWrap );
				ul.appendChild( li );
			} );
			node.appendChild( ul );
		}
	}

	function selectCampaign( id, listNode ) {
		var detail = $( '#llemmy-campaign-detail' );
		if ( detail ) {
			clear( detail );
			detail.appendChild( el( 'span', { 'class': 'llemmy-loading' }, t( 'loading' ) ) );
		}
		if ( listNode ) {
			var items = listNode.querySelectorAll( '.llemmy-campaign-item' );
			Array.prototype.forEach.call( items, function ( it ) {
				it.classList.toggle( 'is-active', it.getAttribute( 'data-id' ) === id );
			} );
		}
		ajax( 'llemmy_campaign_metrics', { campaign_id: id } ).then( function ( res ) {
			if ( ! res || ! res.success ) {
				if ( detail ) {
					clear( detail );
					detail.appendChild( el( 'p', { 'class': 'llemmy-empty-line' }, ( res && res.data && res.data.message ) || t( 'error' ) ) );
				}
				return;
			}
			renderCampaignDetail( res.data || {} );
		} );
	}

	function renderCampaignList( campaigns ) {
		var node = $( '#llemmy-campaigns-list' );
		if ( ! node ) {
			return;
		}
		clear( node );
		if ( ! campaigns.length ) {
			// First-campaign starter: explain the loop and pre-suggest a name so
			// the two-field form below feels like a fill-in, not a blank page.
			node.appendChild( el( 'p', { 'class': 'llemmy-empty-line' }, t( 'noCampaigns' ) ) );
			node.appendChild( el( 'p', { 'class': 'llemmy-campaign-starter' }, t( 'campaignsFirst' ) ) );
			var nameInput = $( '#llemmy-new-campaign-name' );
			if ( nameInput && ! nameInput.value && ! nameInput.getAttribute( 'data-suggested' ) ) {
				nameInput.setAttribute( 'placeholder', t( 'campaignSuggestedName' ) );
				nameInput.setAttribute( 'data-suggested', '1' );
			}
			return;
		}
		campaigns.forEach( function ( c ) {
			var item = el( 'button', { type: 'button', 'class': 'llemmy-campaign-item', 'data-id': c.id } );
			item.appendChild( el( 'span', { 'class': 'llemmy-campaign-name' }, c.name || c.id ) );
			var sub = el( 'span', { 'class': 'llemmy-campaign-sub' } );
			var bits = [];
			if ( c.status ) {
				bits.push( c.status );
			}
			bits.push( 1 === c.promptCount ? t( 'onePrompt' ) : num( c.promptCount ) + ' ' + t( 'prompts' ) );
			if ( c.startDate ) {
				bits.push( t( 'started' ) + ' ' + fmtDate( c.startDate ) );
			}
			sub.textContent = bits.join( ' · ' );
			item.appendChild( sub );
			item.addEventListener( 'click', function () {
				selectCampaign( c.id, node );
			} );
			node.appendChild( item );
		} );
	}

	function loadCampaigns() {
		var status = $( '#llemmy-campaigns-status' );
		setStatus( status, t( 'loading' ) );
		ajax( 'llemmy_campaigns', {} ).then( function ( res ) {
			if ( ! res || ! res.success ) {
				setStatus( status, ( res && res.data && res.data.message ) || t( 'error' ), 'error' );
				return;
			}
			setStatus( status, '' );
			renderCampaignList( ( res.data && res.data.campaigns ) || [] );
		} );
	}

	// Replace the whole campaigns layout with an upgrade panel on free.
	function renderCampaignsLocked() {
		var layout = $( '.llemmy-campaigns-layout' );
		var toolbar = $( '#llemmy-refresh-campaigns' );
		if ( toolbar ) {
			toolbar.hidden = true;
		}
		if ( ! layout ) {
			return;
		}
		clear( layout );
		layout.className = 'llemmy-campaigns-locked';
		var card = el( 'div', { 'class': 'llemmy-card llemmy-empty' } );
		card.appendChild( el( 'h2', null, t( 'campaignsLockedTitle' ) ) );
		card.appendChild( el( 'p', null, t( 'campaignsLockedBody' ) ) );
		card.appendChild( upgradeNudge( '', t( 'seePlans' ) ) );
		layout.appendChild( card );
	}

	function initCampaigns() {
		if ( ! $( '#llemmy-campaigns-list' ) ) {
			return; // not the Campaigns page.
		}

		// Campaigns is a paid feature: show an upgrade panel instead of the
		// create form + list on free, so nothing here can 403.
		if ( ! canCampaigns() ) {
			renderCampaignsLocked();
			return;
		}

		var refreshBtn = $( '#llemmy-refresh-campaigns' );
		if ( refreshBtn ) {
			refreshBtn.addEventListener( 'click', loadCampaigns );
		}

		var createBtn = $( '#llemmy-create-campaign' );
		if ( createBtn ) {
			createBtn.addEventListener( 'click', function () {
				var nameInput = $( '#llemmy-new-campaign-name' );
				var descInput = $( '#llemmy-new-campaign-desc' );
				var cStatus = $( '#llemmy-new-campaign-status' );
				var name = nameInput ? nameInput.value.trim() : '';
				if ( ! name ) {
					setStatus( cStatus, t( 'error' ), 'error' );
					return;
				}
				setStatus( cStatus, t( 'saving' ) );
				createBtn.disabled = true;
				ajax( 'llemmy_create_campaign', {
					name: name,
					description: descInput ? descInput.value : ''
				} ).then( function ( res ) {
					createBtn.disabled = false;
					if ( ! res || ! res.success ) {
						setStatus( cStatus, ( res && res.data && res.data.message ) || t( 'error' ), 'error' );
						return;
					}
					setStatus( cStatus, t( 'created' ), 'ok' );
					if ( nameInput ) {
						nameInput.value = '';
					}
					if ( descInput ) {
						descInput.value = '';
					}
					loadCampaigns();
				} );
			} );
		}

		loadCampaigns();
	}

	/* ------------------------------------------------------------------ */
	/*  Readiness panel (dashboard): one-click fixes, copy, review ask     */
	/* ------------------------------------------------------------------ */

	function initReadiness() {
		if ( ! $( '#llemmy-readiness' ) && ! $( '#llemmy-review-ask' ) ) {
			return;
		}

		// The panel is server-rendered and swapped wholesale after each fix,
		// so all handlers are delegated from the document.
		document.addEventListener( 'click', function ( e ) {
			var fixBtn = e.target.closest ? e.target.closest( '.llemmy-check-fix[data-toggle]' ) : null;
			if ( fixBtn ) {
				var feature = fixBtn.getAttribute( 'data-toggle' );
				var status = $( '#llemmy-readiness-status' );
				fixBtn.disabled = true;
				setStatus( status, t( 'saving' ), 'info' );
				ajax( 'llemmy_readiness_toggle', { feature: feature } ).then( function ( res ) {
					if ( ! res || ! res.success || ! res.data || ! res.data.html ) {
						fixBtn.disabled = false;
						setStatus( status, ( res && res.data && res.data.message ) || t( 'error' ), 'error' );
						return;
					}
					var panel = $( '#llemmy-readiness' );
					if ( panel ) {
						// res.data.html is our own server-rendered, escaped panel
						// markup (same origin, nonce-guarded) — not API text.
						var holder = document.createElement( 'div' );
						holder.innerHTML = res.data.html;
						var next = holder.firstElementChild;
						if ( next ) {
							panel.replaceWith( next );
						}
					}
					setStatus( $( '#llemmy-readiness-status' ), t( 'readinessSaved' ), 'ok' );
				} );
				return;
			}

			var copyBtn = e.target.closest ? e.target.closest( '#llemmy-copy-readiness' ) : null;
			if ( copyBtn ) {
				copyText( copyBtn.getAttribute( 'data-summary' ) || '', copyBtn );
				return;
			}

			var dismissBtn = e.target.closest ? e.target.closest( '#llemmy-review-dismiss' ) : null;
			if ( dismissBtn ) {
				var card = $( '#llemmy-review-ask' );
				if ( card ) {
					card.remove();
				}
				ajax( 'llemmy_dismiss_review', {} );
			}
		} );
	}

	/* ------------------------------------------------------------------ */
	/*  Boot                                                               */
	/* ------------------------------------------------------------------ */

	function boot() {
		initConnect();
		initAiReady();
		initCrawlersIndexNow();
		initDashboard();
		initMetabox();
		initContentStudio();
		initCampaigns();
		initReadiness();
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', boot );
	} else {
		boot();
	}
} )();
