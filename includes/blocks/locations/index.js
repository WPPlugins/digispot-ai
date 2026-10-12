/**
 * Locations block (editor). Rendered on the server from Local SEO data
 * (Digispot_Location_Blocks); the editor shows the same output through
 * ServerSideRender. Location list: window.digispotLocations (id, name).
 */
( function ( blocks, element, blockEditor, components, i18n, ServerSideRender ) {
	var el = element.createElement;
	var __ = i18n.__;

	blocks.registerBlockType( 'digispot/locations', {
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
						toggle( 'groupByCity', __( 'Group by city', 'digispot-ai' ) ),
						toggle( 'showFilter', __( 'Search box', 'digispot-ai' ) ),
						toggle( 'showNearMe', __( '"Near me" button', 'digispot-ai' ) ),
						el( components.SelectControl, {
							label: __( 'Distance unit', 'digispot-ai' ),
							value: a.unit,
							options: [
								{ label: __( 'Automatic', 'digispot-ai' ), value: '' },
								{ label: __( 'Kilometres', 'digispot-ai' ), value: 'km' },
								{ label: __( 'Miles', 'digispot-ai' ), value: 'mi' },
							],
							onChange: function ( v ) {
								props.setAttributes( { unit: v } );
							},
						} )
					)
				),
				el(
					'div',
					blockEditor.useBlockProps(),
					el( ServerSideRender, { block: 'digispot/locations', attributes: a } )
				)
			);
		},
		save: function () {
			return null;
		},
	} );
} )( window.wp.blocks, window.wp.element, window.wp.blockEditor, window.wp.components, window.wp.i18n, window.wp.serverSideRender );
