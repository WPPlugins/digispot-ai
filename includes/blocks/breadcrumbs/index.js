/**
 * Breadcrumbs block (editor). The trail depends on the page being viewed, so
 * it is rendered on the server (Digispot_Breadcrumbs::render_block); the
 * editor shows a sample trail and the separator setting.
 */
( function ( blocks, element, blockEditor, components, i18n ) {
	var el = element.createElement;
	var __ = i18n.__;

	blocks.registerBlockType( 'digispot/breadcrumbs', {
		edit: function ( props ) {
			var sep = props.attributes.separator || '›';
			var crumb = function ( text, current ) {
				return el( current ? 'span' : 'a', current ? { 'aria-current': 'page' } : { href: '#' }, text );
			};
			var gap = function () {
				return el( 'span', { 'aria-hidden': 'true' }, ' ' + sep + ' ' );
			};
			return el(
				element.Fragment,
				null,
				el(
					blockEditor.InspectorControls,
					null,
					el(
						components.PanelBody,
						{ title: __( 'Settings', 'digispot-ai' ) },
						el( components.TextControl, {
							label: __( 'Separator', 'digispot-ai' ),
							value: props.attributes.separator,
							maxLength: 5,
							onChange: function ( value ) {
								props.setAttributes( { separator: value } );
							},
						} )
					)
				),
				el(
					'nav',
					blockEditor.useBlockProps( { className: 'digispot-breadcrumbs', 'aria-label': __( 'Breadcrumb', 'digispot-ai' ) } ),
					crumb( __( 'Home', 'digispot-ai' ) ),
					gap(),
					crumb( __( 'Category', 'digispot-ai' ) ),
					gap(),
					crumb( __( 'This page', 'digispot-ai' ), true )
				)
			);
		},
		save: function () {
			return null;
		},
	} );
} )( window.wp.blocks, window.wp.element, window.wp.blockEditor, window.wp.components, window.wp.i18n );
