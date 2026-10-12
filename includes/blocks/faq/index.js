/**
 * FAQ block (editor). Questions and answers live in the `items` attribute and
 * are rendered on the server (Digispot_Schema_Blocks::render_faq), which is
 * also what adds them to the page's FAQPage schema (Digispot_Schema_Graph).
 */
( function ( blocks, element, blockEditor, components, i18n ) {
	var el = element.createElement;
	var __ = i18n.__;
	var RichText = blockEditor.RichText;

	function setItem( props, index, key, value ) {
		var items = props.attributes.items.map( function ( item, i ) {
			if ( i !== index ) {
				return item;
			}
			var next = { question: item.question || '', answer: item.answer || '' };
			next[ key ] = value;
			return next;
		} );
		props.setAttributes( { items: items } );
	}

	function moveItem( props, index, delta ) {
		var items = props.attributes.items.slice();
		var moved = items.splice( index, 1 )[ 0 ];
		items.splice( index + delta, 0, moved );
		props.setAttributes( { items: items } );
	}

	blocks.registerBlockType( 'digispot/faq', {
		edit: function ( props ) {
			var items = props.attributes.items || [];
			var level = props.attributes.headingLevel || 3;
			return el(
				element.Fragment,
				null,
				el(
					blockEditor.InspectorControls,
					null,
					el(
						components.PanelBody,
						{ title: __( 'Settings', 'digispot-ai' ) },
						el( components.SelectControl, {
							label: __( 'Question heading', 'digispot-ai' ),
							value: String( level ),
							options: [ 2, 3, 4, 5, 6 ].map( function ( n ) {
								return { value: String( n ), label: 'H' + n };
							} ),
							onChange: function ( value ) {
								props.setAttributes( { headingLevel: parseInt( value, 10 ) } );
							},
						} ),
						el( components.SelectControl, {
							label: __( 'Layout', 'digispot-ai' ),
							value: props.attributes.layout,
							options: [
								{ value: 'list', label: __( 'Open list', 'digispot-ai' ) },
								{ value: 'accordion', label: __( 'Accordion (click to open)', 'digispot-ai' ) },
							],
							onChange: function ( value ) {
								props.setAttributes( { layout: value } );
							},
						} ),
						el( 'p', { className: 'components-base-control__help' }, __( 'Every question with an answer is added to this page’s FAQPage schema.', 'digispot-ai' ) )
					)
				),
				el(
					'div',
					blockEditor.useBlockProps( { className: 'digispot-faq' } ),
					items.map( function ( item, index ) {
						return el(
							'div',
							{ className: 'digispot-faq__item', key: index },
							el( RichText, {
								tagName: 'h' + level,
								className: 'digispot-faq__question',
								value: item.question,
								allowedFormats: [],
								placeholder: __( 'Question', 'digispot-ai' ),
								onChange: function ( value ) {
									setItem( props, index, 'question', value );
								},
							} ),
							el( RichText, {
								tagName: 'div',
								className: 'digispot-faq__answer',
								value: item.answer,
								placeholder: __( 'Answer', 'digispot-ai' ),
								onChange: function ( value ) {
									setItem( props, index, 'answer', value );
								},
							} ),
							el(
								'div',
								{ className: 'digispot-faq__tools', style: { display: 'flex', gap: '4px', marginTop: '4px' } },
								el( components.Button, { size: 'small', variant: 'tertiary', disabled: index === 0, label: __( 'Move up', 'digispot-ai' ), icon: 'arrow-up-alt2', onClick: function () { moveItem( props, index, -1 ); } } ),
								el( components.Button, { size: 'small', variant: 'tertiary', disabled: index === items.length - 1, label: __( 'Move down', 'digispot-ai' ), icon: 'arrow-down-alt2', onClick: function () { moveItem( props, index, 1 ); } } ),
								el( components.Button, {
									size: 'small',
									variant: 'tertiary',
									isDestructive: true,
									label: __( 'Remove question', 'digispot-ai' ),
									icon: 'trash',
									onClick: function () {
										props.setAttributes( { items: items.filter( function ( _, i ) { return i !== index; } ) } );
									},
								} )
							)
						);
					} ),
					el(
						components.Button,
						{
							variant: 'secondary',
							onClick: function () {
								props.setAttributes( { items: items.concat( [ { question: '', answer: '' } ] ) } );
							},
						},
						__( 'Add question', 'digispot-ai' )
					)
				)
			);
		},
		save: function () {
			return null;
		},
	} );
} )( window.wp.blocks, window.wp.element, window.wp.blockEditor, window.wp.components, window.wp.i18n );
