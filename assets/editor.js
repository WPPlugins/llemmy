/**
 * llemmy block-editor panel: a live "AI readability" check for the post being
 * edited. Everything is computed in the browser from the editor's own content;
 * nothing is sent anywhere and no llemmy account is needed.
 *
 * Plain script, no build step: uses the wp.* globals the block editor ships.
 *
 * @package Llemmy
 */
( function ( wp ) {
	'use strict';

	if ( ! wp || ! wp.plugins || ! wp.element || ! wp.data ) {
		return;
	}

	var el = wp.element.createElement;
	var __ = wp.i18n.__;
	var sprintf = wp.i18n.sprintf;
	var cfg = window.LlemmyEditor || {};

	// PluginDocumentSettingPanel moved from wp.editPost to wp.editor in 6.6.
	var Panel =
		( wp.editor && wp.editor.PluginDocumentSettingPanel ) ||
		( wp.editPost && wp.editPost.PluginDocumentSettingPanel );
	if ( ! Panel ) {
		return;
	}

	function countWords( text ) {
		var t = ( text || '' ).replace( /\s+/g, ' ' ).trim();
		return t ? t.split( ' ' ).length : 0;
	}

	/**
	 * Run the checks over the post HTML. Pure function, safe to memoize.
	 *
	 * @param {string} html     Serialized post content.
	 * @param {string} modified ISO date the post was last modified, or ''.
	 * @param {string} status   Post status.
	 * @return {{score:number, checks:Array, words:number}} Result.
	 */
	function analyze( html, modified, status ) {
		var doc = new window.DOMParser().parseFromString( '<div>' + ( html || '' ) + '</div>', 'text/html' );
		var root = doc.body;
		var words = countWords( root.textContent );
		var paras = root.querySelectorAll( 'p' );
		var firstWords = 0;
		var i;
		for ( i = 0; i < paras.length; i++ ) {
			firstWords = countWords( paras[ i ].textContent );
			if ( firstWords > 0 ) {
				break;
			}
		}
		var heads = root.querySelectorAll( 'h2, h3' );
		var questionHeads = 0;
		for ( i = 0; i < heads.length; i++ ) {
			if ( /\?\s*$/.test( heads[ i ].textContent || '' ) ) {
				questionHeads++;
			}
		}
		var lists = root.querySelectorAll( 'ul, ol, table' ).length;
		var links = root.querySelectorAll( 'a[href]' );
		var external = 0;
		var host = window.location.host;
		for ( i = 0; i < links.length; i++ ) {
			var href = links[ i ].getAttribute( 'href' ) || '';
			if ( /^https?:\/\//i.test( href ) && href.indexOf( '//' + host ) === -1 ) {
				external++;
			}
		}
		var imgs = root.querySelectorAll( 'img' );
		var missingAlt = 0;
		for ( i = 0; i < imgs.length; i++ ) {
			if ( ! ( imgs[ i ].getAttribute( 'alt' ) || '' ).trim() ) {
				missingAlt++;
			}
		}
		var ageDays = null;
		if ( modified && 'publish' === status ) {
			var ts = Date.parse( modified );
			if ( ! isNaN( ts ) ) {
				ageDays = Math.floor( ( Date.now() - ts ) / 86400000 );
			}
		}

		var checks = [
			{
				id: 'depth',
				points: 15,
				ok: words >= 300,
				label: __( 'Enough substance', 'llemmy' ),
				good: sprintf( /* translators: %d: word count */ __( '%d words. Enough for an engine to find a full answer.', 'llemmy' ), words ),
				tip: sprintf( /* translators: %d: word count */ __( '%d words so far. Very short pages rarely carry a complete answer; aim for 300 or more.', 'llemmy' ), words ),
			},
			{
				id: 'opening',
				points: 20,
				ok: firstWords >= 15 && firstWords <= 80,
				label: __( 'Answer up front', 'llemmy' ),
				good: __( 'The opening paragraph is short enough to be quoted whole.', 'llemmy' ),
				tip: firstWords > 80
					? __( 'The opening paragraph is long. Lead with a 2 to 3 sentence answer that stands on its own.', 'llemmy' )
					: __( 'Open with a 2 to 3 sentence answer to the question this page is about.', 'llemmy' ),
			},
			{
				id: 'headings',
				points: 15,
				ok: heads.length >= 2,
				label: __( 'Clear sections', 'llemmy' ),
				good: sprintf( /* translators: %d: heading count */ __( '%d subheadings split the page into quotable sections.', 'llemmy' ), heads.length ),
				tip: __( 'Add at least two subheadings so each section answers one thing.', 'llemmy' ),
			},
			{
				id: 'questions',
				points: 15,
				ok: questionHeads >= 1,
				label: __( 'A heading phrased as a question', 'llemmy' ),
				good: __( 'At least one subheading matches how people ask AI assistants.', 'llemmy' ),
				tip: __( 'Phrase one subheading the way a person would ask it, then answer it directly underneath.', 'llemmy' ),
			},
			{
				id: 'lists',
				points: 10,
				ok: lists >= 1,
				label: __( 'A list or table', 'llemmy' ),
				good: __( 'Steps, options or figures are set out in a list or table.', 'llemmy' ),
				tip: __( 'Put steps, options or figures in a list or table. They are easy to lift into an answer.', 'llemmy' ),
			},
			{
				id: 'sources',
				points: 10,
				ok: external >= 1,
				label: __( 'Links to a source', 'llemmy' ),
				good: __( 'The page links out, so its claims can be checked.', 'llemmy' ),
				tip: __( 'Link to at least one outside source for a fact or figure you state.', 'llemmy' ),
			},
			{
				id: 'alt',
				points: 5,
				ok: 0 === missingAlt,
				label: __( 'Images described', 'llemmy' ),
				good: imgs.length ? __( 'Every image has alt text.', 'llemmy' ) : __( 'No images to describe.', 'llemmy' ),
				tip: sprintf( /* translators: %d: image count */ __( '%d image(s) have no alt text. Describe what each one shows.', 'llemmy' ), missingAlt ),
			},
			{
				id: 'fresh',
				points: 10,
				ok: null === ageDays || ageDays <= 365,
				label: __( 'Recently updated', 'llemmy' ),
				good: null === ageDays ? __( 'Not published yet. It will carry today\'s date.', 'llemmy' ) : __( 'Updated within the last year.', 'llemmy' ),
				tip: __( 'Last updated over a year ago. Review the facts and republish with what changed.', 'llemmy' ),
			},
		];

		var score = 0;
		for ( i = 0; i < checks.length; i++ ) {
			if ( checks[ i ].ok ) {
				score += checks[ i ].points;
			}
		}
		return { score: score, checks: checks, words: words };
	}

	function Ring( props ) {
		var r = 26;
		var circ = 2 * Math.PI * r;
		var color = props.score >= 80 ? '#1f9d55' : ( props.score >= 50 ? '#e0a800' : '#d9534f' );
		return el(
			'div',
			{ className: 'llemmy-ed-ring', role: 'img', 'aria-label': sprintf( /* translators: %d: score */ __( 'AI readability: %d out of 100', 'llemmy' ), props.score ) },
			el(
				'svg',
				{ width: 68, height: 68, viewBox: '0 0 68 68', 'aria-hidden': 'true' },
				el( 'circle', { cx: 34, cy: 34, r: r, fill: 'none', stroke: '#e6e6e6', strokeWidth: 7 } ),
				el( 'circle', {
					cx: 34, cy: 34, r: r, fill: 'none', stroke: color, strokeWidth: 7, strokeLinecap: 'round',
					strokeDasharray: ( circ * props.score / 100 ).toFixed( 1 ) + ' ' + circ.toFixed( 1 ),
					transform: 'rotate(-90 34 34)',
					style: { transition: 'stroke-dasharray .4s ease, stroke .4s ease' },
				} )
			),
			el( 'span', { className: 'llemmy-ed-ring-num', style: { color: color } }, String( props.score ) )
		);
	}

	function LlemmyPanel() {
		var data = wp.data.useSelect( function ( select ) {
			var ed = select( 'core/editor' );
			return {
				html: ed.getEditedPostContent(),
				modified: ed.getEditedPostAttribute( 'modified' ) || '',
				status: ed.getEditedPostAttribute( 'status' ) || '',
			};
		}, [] );

		// Debounce: re-analyze at most every 600ms while typing.
		var state = wp.element.useState( function () {
			return analyze( data.html, data.modified, data.status );
		} );
		var result = state[ 0 ];
		var setResult = state[ 1 ];
		wp.element.useEffect( function () {
			var t = window.setTimeout( function () {
				setResult( analyze( data.html, data.modified, data.status ) );
			}, 600 );
			return function () {
				window.clearTimeout( t );
			};
		}, [ data.html, data.modified, data.status ] );

		var todo = result.checks.filter( function ( c ) {
			return ! c.ok;
		} );
		var headline = 0 === result.words
			? __( 'Start writing and this updates as you go.', 'llemmy' )
			: ( 0 === todo.length
				? __( 'Easy for AI to read and quote.', 'llemmy' )
				: sprintf( /* translators: %d: number of suggestions */ __( '%d things would make this easier to quote.', 'llemmy' ), todo.length ) );

		return el(
			Panel,
			{ name: 'llemmy-ai-readability', title: __( 'llemmy: AI readability', 'llemmy' ), className: 'llemmy-ed-panel' },
			el(
				'div',
				{ className: 'llemmy-ed-top' },
				el( Ring, { score: result.score } ),
				el( 'p', { className: 'llemmy-ed-headline' }, headline )
			),
			el(
				'ul',
				{ className: 'llemmy-ed-checks' },
				result.checks.map( function ( c ) {
					return el(
						'li',
						{ key: c.id, className: 'llemmy-ed-check ' + ( c.ok ? 'is-ok' : 'is-todo' ) },
						el( 'span', { className: 'llemmy-ed-dot', 'aria-hidden': 'true' }, c.ok ? '✓' : '' ),
						el(
							'span',
							{ className: 'llemmy-ed-body' },
							el( 'strong', null, c.label ),
							el( 'span', { className: 'llemmy-ed-detail' }, c.ok ? c.good : c.tip )
						)
					);
				} )
			),
			el(
				'p',
				{ className: 'llemmy-ed-note' },
				__( 'Checked in your browser as you type. Clear structure makes a page easier to quote; being cited also depends on what other sites say about you.', 'llemmy' )
			),
			cfg.connected
				? null
				: el(
					'p',
					{ className: 'llemmy-ed-cta' },
					el( 'a', { href: cfg.dashboardUrl || '#' }, __( 'See which questions AI is asked about your brand', 'llemmy' ) )
				)
		);
	}

	wp.plugins.registerPlugin( 'llemmy-ai-readability', { render: LlemmyPanel, icon: null } );
} )( window.wp );
