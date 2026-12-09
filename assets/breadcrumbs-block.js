/**
 * Block "geode/breadcrumbs": server-rendered, no attributes. Plain script without a build step.
 *
 * @package Geode
 */
( function ( blocks, element, serverSideRender, i18n ) {
	var el = element.createElement;
	var __ = i18n.__;
	blocks.registerBlockType( 'geode/breadcrumbs', {
		apiVersion: 3,
		title: __( 'Breadcrumbs (GEODE)', 'geode' ),
		description: __( 'The breadcrumb path of the current page, the same as in the structured data.', 'geode' ),
		category: 'theme',
		icon: 'menu',
		supports: { html: false },
		edit: function () {
			var props = ( window.wp.blockEditor && window.wp.blockEditor.useBlockProps ) ? window.wp.blockEditor.useBlockProps() : {};
			return el( 'div', props, el( serverSideRender, { block: 'geode/breadcrumbs' } ) );
		},
		save: function () {
			return null;
		}
	} );
} )( window.wp.blocks, window.wp.element, window.wp.serverSideRender, window.wp.i18n );
