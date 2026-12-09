/**
 * Blocks "geode/faq" and "geode/howto": containers for core blocks, saved as plain HTML, so the content
 * stays visible without GEODE. GEODE reads them for the structured data (FAQPage, HowTo).
 * Plain script without a build step.
 *
 * @package Geode
 */
( function ( blocks, element, blockEditor, i18n ) {
	var el = element.createElement;
	var __ = i18n.__;
	var InnerBlocks = blockEditor.InnerBlocks;
	var useBlockProps = blockEditor.useBlockProps;

	blocks.registerBlockType( 'geode/faq', {
		apiVersion: 3,
		title: __( 'FAQ (GEODE)', 'geode' ),
		description: __( 'Questions and answers as expandable sections, with FAQ structured data. Each Details block is one question.', 'geode' ),
		category: 'text',
		icon: 'editor-help',
		supports: { html: false },
		edit: function () {
			return el(
				'div',
				useBlockProps( { className: 'geode-faq' } ),
				el( InnerBlocks, {
					allowedBlocks: [ 'core/details' ],
					template: [
						[ 'core/details', { summary: __( 'Question', 'geode' ) }, [ [ 'core/paragraph', { placeholder: __( 'Answer', 'geode' ) } ] ] ]
					]
				} )
			);
		},
		save: function () {
			return el( 'div', useBlockProps.save( { className: 'geode-faq' } ), el( InnerBlocks.Content ) );
		}
	} );

	blocks.registerBlockType( 'geode/howto', {
		apiVersion: 3,
		title: __( 'How-to (GEODE)', 'geode' ),
		description: __( 'A guide with an introduction and numbered steps, with HowTo structured data. Each list item is one step.', 'geode' ),
		category: 'text',
		icon: 'editor-ol',
		supports: { html: false },
		edit: function () {
			return el(
				'div',
				useBlockProps( { className: 'geode-howto' } ),
				el( InnerBlocks, {
					allowedBlocks: [ 'core/paragraph', 'core/list', 'core/heading', 'core/image' ],
					template: [
						[ 'core/paragraph', { placeholder: __( 'What does this guide achieve?', 'geode' ) } ],
						[ 'core/list', { ordered: true }, [ [ 'core/list-item', { placeholder: __( 'Step', 'geode' ) } ] ] ]
					]
				} )
			);
		},
		save: function () {
			return el( 'div', useBlockProps.save( { className: 'geode-howto' } ), el( InnerBlocks.Content ) );
		}
	} );
} )( window.wp.blocks, window.wp.element, window.wp.blockEditor, window.wp.i18n );
