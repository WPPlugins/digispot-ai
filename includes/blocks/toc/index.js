/**
 * Table of Contents block (editor). The list is built from the page's
 * headings on the server (Digispot_Schema_Blocks::render_toc), which also
 * gives those headings their jump-link ids; the editor previews the same
 * list from the blocks being edited.
 */
( function ( blocks, element, blockEditor, components, i18n, data ) {
	var el = element.createElement;
	var __ = i18n.__;

	function headings( list, levels, out ) {
		( list || [] ).forEach( function ( block ) {
			if ( 'core/heading' === block.name && levels.indexOf( block.attributes.level || 2 ) !== -1 ) {
				var text = String( block.attributes.content || '' ).replace( /<[^>]+>/g, '' ).trim();
				if ( text ) {
					out.push( { level: block.attributes.level || 2, text: text } );
				}
			}
			headings( block.innerBlocks, levels, out );
		} );
		return out;
	}

	blocks.registerBlockType( 'digispot/toc', {
		edit: function ( props ) {
			var a = props.attributes;
			var levels = a.levels && a.levels.length ? a.levels : [ 2, 3 ];
			var all = data.useSelect( function ( select ) {
				return select( 'core/block-editor' ).getBlocks();
			}, [] );
			var items = headings( all, levels, [] );
			var min = items.reduce( function ( acc, h ) {
				return Math.min( acc, h.level );
			}, 6 );
			var title = a.title || __( 'Table of contents', 'digispot-ai' );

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
							label: __( 'Title', 'digispot-ai' ),
							value: a.title,
							placeholder: __( 'Table of contents', 'digispot-ai' ),
							onChange: function ( value ) {
								props.setAttributes( { title: value } );
							},
						} ),
						el( 'p', { style: { marginBottom: '4px', fontWeight: 600 } }, __( 'Include headings', 'digispot-ai' ) ),
						[ 2, 3, 4, 5, 6 ].map( function ( n ) {
							return el( components.CheckboxControl, {
								key: n,
								label: 'H' + n,
								checked: levels.indexOf( n ) !== -1,
								onChange: function ( on ) {
									var next = levels.filter( function ( l ) {
										return l !== n;
									} );
									if ( on ) {
										next.push( n );
									}
									props.setAttributes( { levels: next.sort() } );
								},
							} );
						} ),
						el( components.ToggleControl, {
							label: __( 'Numbered list', 'digispot-ai' ),
							checked: !! a.ordered,
							onChange: function ( on ) {
								props.setAttributes( { ordered: on } );
							},
						} ),
						el( components.ToggleControl, {
							label: __( 'Collapsible', 'digispot-ai' ),
							checked: !! a.collapsible,
							onChange: function ( on ) {
								props.setAttributes( { collapsible: on } );
							},
						} )
					)
				),
				el(
					'nav',
					blockEditor.useBlockProps( { className: 'digispot-toc', 'aria-label': title } ),
					el( 'p', { className: 'digispot-toc__title' }, title ),
					items.length
						? el(
								a.ordered ? 'ol' : 'ul',
								null,
								items.map( function ( h, i ) {
									return el( 'li', { key: i, style: { marginLeft: ( h.level - min ) * 16 + 'px' } }, el( 'a', { href: '#' }, h.text ) );
								} )
						  )
						: el( 'p', { style: { opacity: 0.7 } }, __( 'Add headings to this page and they appear here.', 'digispot-ai' ) )
				)
			);
		},
		save: function () {
			return null;
		},
	} );
} )( window.wp.blocks, window.wp.element, window.wp.blockEditor, window.wp.components, window.wp.i18n, window.wp.data );
