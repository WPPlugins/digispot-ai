/**
 * HTML Sitemap block (editor). The list is rendered on the server
 * (Digispot_Html_Sitemap::render), so the editor shows a live preview and the
 * block saves nothing but its comment.
 */
( function ( blocks, element, blockEditor, ServerSideRender ) {
	var el = element.createElement;

	blocks.registerBlockType( 'digispot/html-sitemap', {
		edit: function () {
			return el(
				'div',
				blockEditor.useBlockProps(),
				el( ServerSideRender, { block: 'digispot/html-sitemap' } )
			);
		},
		save: function () {
			return null;
		},
	} );
} )( window.wp.blocks, window.wp.element, window.wp.blockEditor, window.wp.serverSideRender );
