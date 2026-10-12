/**
 * Location details block (editor). Rendered on the server from Local SEO data
 * (Digispot_Location_Blocks); the editor shows the same output through
 * ServerSideRender. Location list: window.digispotLocations (id, name).
 */
( function ( blocks, element, blockEditor, components, i18n, ServerSideRender ) {
	var el = element.createElement;
	var __ = i18n.__;

	blocks.registerBlockType( 'digispot/location-details', {
		edit: function ( props ) {
			var a = props.attributes;
			var toggle = function ( key, label ) {
				return el( components.ToggleControl, {
					label: label,
					checked: !! a[ key ],
					onChange: function ( v ) {
						var next = {};
						next[ key ] = v;
						props.setAttributes( next );
					},
				} );
			};
			var picker = function () {
				var list = window.digispotLocations || [];
				return el( components.SelectControl, {
					label: __( 'Location', 'digispot-ai' ),
					value: String( a.locationId || 0 ),
					options: [ { label: __( 'This page\'s location, or the main one', 'digispot-ai' ), value: '0' } ].concat(
						list.map( function ( l ) {
							return { label: l.name, value: String( l.id ) };
						} )
					),
					onChange: function ( v ) {
						props.setAttributes( { locationId: parseInt( v, 10 ) || 0 } );
					},
				} );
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
						picker(),
						toggle( 'showName', __( 'Name', 'digispot-ai' ) ),
						toggle( 'showAddress', __( 'Address', 'digispot-ai' ) ),
						toggle( 'showPhone', __( 'Phone', 'digispot-ai' ) ),
						toggle( 'showEmail', __( 'Email', 'digispot-ai' ) ),
						toggle( 'showHours', __( 'Opening hours', 'digispot-ai' ) ),
						toggle( 'showOpenNow', __( '"Open now" line', 'digispot-ai' ) ),
						toggle( 'showDirections', __( 'Directions link', 'digispot-ai' ) )
					)
				),
				el(
					'div',
					blockEditor.useBlockProps(),
					el( ServerSideRender, { block: 'digispot/location-details', attributes: a } )
				)
			);
		},
		save: function () {
			return null;
		},
	} );
} )( window.wp.blocks, window.wp.element, window.wp.blockEditor, window.wp.components, window.wp.i18n, window.wp.serverSideRender );
