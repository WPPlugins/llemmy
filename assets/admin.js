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

	function pricingUrl() {
		return L.pricingUrl || ( ( L.baseUrl || '' ) + '/pricing' );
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
		var testBtn = $( '#llemmy-indexnow-test' );
		var testStatus = $( '#llemmy-indexnow-test-status' );

		saveBtn.addEventListener( 'click', function () {
			setStatus( statusEl, t( 'saving' ) );
			saveBtn.disabled = true;
			ajax( 'llemmy_save_crawlers', {
				crawler_tracking: ( crawlersToggle && crawlersToggle.checked ) ? '1' : '0',
				indexnow: ( indexnowToggle && indexnowToggle.checked ) ? '1' : '0'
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

		var totals = el( 'div', { 'class': 'llemmy-metrics' } );
		totals.appendChild( scoreNode( t( 'aiSessions' ), ( s.ai_sessions === undefined ? null : s.ai_sessions ) ) );
		totals.appendChild( scoreNode( t( 'otherSessions' ), ( s.other_sessions === undefined ? null : s.other_sessions ) ) );
		node.appendChild( totals );

		var engines = ( s.by_engine || [] );
		if ( engines.length ) {
			node.appendChild( el( 'h4', { 'class': 'llemmy-subhead' }, t( 'byEngine' ) ) );
			var table = el( 'table', { 'class': 'llemmy-table widefat striped' } );
			var thead = el( 'thead' );
			var htr = el( 'tr' );
			htr.appendChild( el( 'th', null, 'Engine' ) );
			htr.appendChild( el( 'th', null, t( 'sessions' ) ) );
			htr.appendChild( el( 'th', null, t( 'events' ) ) );
			thead.appendChild( htr );
			table.appendChild( thead );
			var tbody = el( 'tbody' );
			engines.forEach( function ( row ) {
				var tr = el( 'tr' );
				tr.appendChild( el( 'td', null, row.engine || '' ) );
				tr.appendChild( el( 'td', null, num( row.sessions ) ) );
				tr.appendChild( el( 'td', null, num( row.events ) ) );
				tbody.appendChild( tr );
			} );
			table.appendChild( tbody );
			node.appendChild( table );
		}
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

		// YOUR pages winning AI citations (own domain only) — the headline.
		node.appendChild( el( 'h4', { 'class': 'llemmy-subhead' }, t( 'yourCitedPages' ) ) );
		if ( yourPages.length ) {
			var pul = el( 'ul', { 'class': 'llemmy-list' } );
			yourPages.forEach( function ( row ) {
				var li = el( 'li' );
				var url = String( row.url || '' );
				var a = el( 'a', { 'class': 'llemmy-list-key' }, url );
				if ( /^https?:\/\//i.test( url ) ) {
					a.setAttribute( 'href', url );
					a.setAttribute( 'target', '_blank' );
					a.setAttribute( 'rel', 'noopener nofollow' );
				}
				li.appendChild( a );
				li.appendChild( el( 'span', { 'class': 'llemmy-list-val' }, num( row.citations ) + ' ' + t( 'citations' ) ) );
				pul.appendChild( li );
			} );
			node.appendChild( pul );
		} else {
			node.appendChild( el( 'p', { 'class': 'llemmy-empty-line' }, ownDomain ? t( 'noOwnPagesCited' ) : t( 'setDomainForPages' ) ) );
		}

		// Where AI sources its answers (all domains, incl. competitors) — clearly labelled as context.
		if ( sources.length ) {
			node.appendChild( el( 'h4', { 'class': 'llemmy-subhead' }, t( 'citationSources' ) ) );
			var dul = el( 'ul', { 'class': 'llemmy-list' } );
			sources.forEach( function ( row ) {
				var li = el( 'li' );
				var key = el( 'span', { 'class': 'llemmy-list-key' }, row.domain || '' );
				if ( row.isOwn ) {
					key.appendChild( el( 'span', { 'class': 'llemmy-pill' }, t( 'youLabel' ) ) );
				}
				li.appendChild( key );
				li.appendChild( el( 'span', { 'class': 'llemmy-list-val' }, num( row.citations ) + ' ' + t( 'citations' ) ) );
				dul.appendChild( li );
			} );
			node.appendChild( dul );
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
			renderSnapshot( data );
			renderTraffic( data );
			renderCitations( data );
		} );
	}

	function initDashboard() {
		if ( ! $( '#llemmy-snapshot' ) ) {
			return; // not the dashboard page.
		}

		var refreshBtn = $( '#llemmy-refresh-dashboard' );
		if ( refreshBtn ) {
			refreshBtn.addEventListener( 'click', loadDashboard );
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

		loadDashboard();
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

	// Signed delta between current and baseline proportion values.
	function deltaNode( baseline, current ) {
		var wrap = el( 'span', { 'class': 'llemmy-delta' } );
		// No delta unless BOTH sides have answers behind them (n > 0).
		if ( ! baseline || baseline.value === null || baseline.value === undefined || 0 === baseline.n ||
			! current || current.value === null || current.value === undefined || 0 === current.n ) {
			wrap.textContent = '';
			return wrap;
		}
		var d = Number( current.value ) - Number( baseline.value );
		var sign = ( d > 0 ) ? '+' : '';
		var cls = ( d > 0 ) ? 'is-up' : ( d < 0 ? 'is-down' : 'is-flat' );
		wrap.className = 'llemmy-delta ' + cls;
		wrap.textContent = sign + pct( d ) + '%';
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
