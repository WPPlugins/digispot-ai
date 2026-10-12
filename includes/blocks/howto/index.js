/**
 * How-to block (editor). Steps live in the `steps` attribute and are rendered
 * on the server (Digispot_Schema_Blocks::render_howto), which also adds them
 * to the page's HowTo schema (Digispot_Schema_Graph).
 */
( function ( blocks, element, blockEditor, components, i18n ) {
	var el = element.createElement;
	var __ = i18n.__;
	var RichText = blockEditor.RichText;

	/** "PT1H30M" → { h: 1, m: 30 } and back. */
	function parseTime( iso ) {
		var m = /^PT(?:(\d+)H)?(?:(\d+)M)?$/.exec( iso || '' );
		return m ? { h: parseInt( m[ 1 ] || '0', 10 ), m: parseInt( m[ 2 ] || '0', 10 ) } : { h: 0, m: 0 };
	}
	function toIso( h, m ) {
		h = Math.max( 0, parseInt( h, 10 ) || 0 );
		m = Math.max( 0, parseInt( m, 10 ) || 0 );
		return h || m ? 'PT' + ( h ? h + 'H' : '' ) + ( m ? m + 'M' : '' ) : '';
	}

	function setStep( props, index, key, value ) {
		var steps = props.attributes.steps.map( function ( step, i ) {
			if ( i !== index ) {
				return step;
			}
			var next = { name: step.name || '', text: step.text || '' };
			next[ key ] = value;
			return next;
		} );
		props.setAttributes( { steps: steps } );
	}

	function moveStep( props, index, delta ) {
		var steps = props.attributes.steps.slice();
		var moved = steps.splice( index, 1 )[ 0 ];
		steps.splice( index + delta, 0, moved );
		props.setAttributes( { steps: steps } );
	}

	blocks.registerBlockType( 'digispot/howto', {
		edit: function ( props ) {
			var a = props.attributes;
			var steps = a.steps || [];
			var time = parseTime( a.totalTime );
			var level = a.headingLevel || 3;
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
							label: __( 'Name for search results (optional)', 'digispot-ai' ),
							help: __( 'Defaults to the page title.', 'digispot-ai' ),
							value: a.title,
							onChange: function ( value ) {
								props.setAttributes( { title: value } );
							},
						} ),
						el(
							'div',
							{ style: { display: 'flex', gap: '8px' } },
							el( components.TextControl, {
								type: 'number',
								min: 0,
								label: __( 'Hours', 'digispot-ai' ),
								value: String( time.h || '' ),
								onChange: function ( value ) {
									props.setAttributes( { totalTime: toIso( value, time.m ) } );
								},
							} ),
							el( components.TextControl, {
								type: 'number',
								min: 0,
								label: __( 'Minutes', 'digispot-ai' ),
								value: String( time.m || '' ),
								onChange: function ( value ) {
									props.setAttributes( { totalTime: toIso( time.h, value ) } );
								},
							} )
						),
						el( components.SelectControl, {
							label: __( 'Step heading', 'digispot-ai' ),
							value: String( level ),
							options: [ 2, 3, 4, 5, 6 ].map( function ( n ) {
								return { value: String( n ), label: 'H' + n };
							} ),
							onChange: function ( value ) {
								props.setAttributes( { headingLevel: parseInt( value, 10 ) } );
							},
						} )
					)
				),
				el(
					'div',
					blockEditor.useBlockProps( { className: 'digispot-howto' } ),
					el( RichText, {
						tagName: 'p',
						className: 'digispot-howto__description',
						value: a.description,
						placeholder: __( 'What will the reader achieve? (optional)', 'digispot-ai' ),
						onChange: function ( value ) {
							props.setAttributes( { description: value } );
						},
					} ),
					el(
						'ol',
						{ className: 'digispot-howto__steps' },
						steps.map( function ( step, index ) {
							return el(
								'li',
								{ className: 'digispot-howto__step', key: index },
								el( RichText, {
									tagName: 'h' + level,
									className: 'digispot-howto__step-name',
									value: step.name,
									allowedFormats: [],
									placeholder: __( 'Step title (optional)', 'digispot-ai' ),
									onChange: function ( value ) {
										setStep( props, index, 'name', value );
									},
								} ),
								el( RichText, {
									tagName: 'div',
									className: 'digispot-howto__step-text',
									value: step.text,
									placeholder: __( 'What to do in this step', 'digispot-ai' ),
									onChange: function ( value ) {
										setStep( props, index, 'text', value );
									},
								} ),
								el(
									'div',
									{ style: { display: 'flex', gap: '4px', marginTop: '4px' } },
									el( components.Button, { size: 'small', variant: 'tertiary', disabled: index === 0, label: __( 'Move up', 'digispot-ai' ), icon: 'arrow-up-alt2', onClick: function () { moveStep( props, index, -1 ); } } ),
									el( components.Button, { size: 'small', variant: 'tertiary', disabled: index === steps.length - 1, label: __( 'Move down', 'digispot-ai' ), icon: 'arrow-down-alt2', onClick: function () { moveStep( props, index, 1 ); } } ),
									el( components.Button, {
										size: 'small',
										variant: 'tertiary',
										isDestructive: true,
										label: __( 'Remove step', 'digispot-ai' ),
										icon: 'trash',
										onClick: function () {
											props.setAttributes( { steps: steps.filter( function ( _, i ) { return i !== index; } ) } );
										},
									} )
								)
							);
						} )
					),
					el(
						components.Button,
						{
							variant: 'secondary',
							onClick: function () {
								props.setAttributes( { steps: steps.concat( [ { name: '', text: '' } ] ) } );
							},
						},
						__( 'Add step', 'digispot-ai' )
					)
				)
			);
		},
		save: function () {
			return null;
		},
	} );
} )( window.wp.blocks, window.wp.element, window.wp.blockEditor, window.wp.components, window.wp.i18n );
