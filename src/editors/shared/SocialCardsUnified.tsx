// Declare WordPress global types
import { __ } from '@wordpress/i18n';
declare const wp: any;

// Types inlined — ImageData import removed (unused)

const { useState, useEffect } = wp.element;
const { useEntityProp } = wp.coreData;
const { useSelect } = wp.data;
const { MediaUpload, MediaUploadCheck } = wp.blockEditor;
const { Button } = wp.components;

interface SocialCardsUnifiedProps {
    postId: number;
}

export default function SocialCardsUnified({ postId: _postId }: SocialCardsUnifiedProps) {
    const postType = useSelect((select: any) => select('core/editor').getCurrentPostType(), []);
    const [meta, setMeta] = useEntityProp('postType', postType, 'meta');

    // Get post data for smart defaults
    const postTitle = useSelect((select: any) => select('core/editor').getEditedPostAttribute('title'), []);
    const postExcerpt = useSelect((select: any) => select('core/editor').getEditedPostAttribute('excerpt'), []);
    const featuredImageId = useSelect((select: any) => select('core/editor').getEditedPostAttribute('featured_media'), []);
    const siteName = useSelect((select: any) => select('core').getSite()?.title || '', []);

    // Get featured image data
    const featuredImage = useSelect((select: any) => {
        if (!featuredImageId) return null;
        const media = select('core').getMedia(featuredImageId);
        if (!media) return null;
        return {
            url: media.source_url,
            alt: media.alt_text || '',
            width: media.media_details?.width || 1200,
            height: media.media_details?.height || 630
        };
    }, [featuredImageId]);

    // Mode: 'default' (auto-populate) or 'custom' (user overrides)
    const [mode, setMode] = useState('default' as 'default' | 'custom');

    // Unified social data (applies to both OG and Twitter)
    const socialData = meta._digispot_social_unified || {};

    // Check if there's any custom data saved
    useEffect(() => {
        const hasCustomData = socialData.title || socialData.description || socialData.image?.url;
        if (hasCustomData) {
            setMode('custom');
        }
    }, []);

    const updateField = (key: string, value: any) => {
        const updated = { ...socialData, [key]: value };
        setMeta({ ...meta, _digispot_social_unified: updated });
    };

    // Smart defaults with fallback chain
    const getDefaultTitle = () => meta._digispot_meta_title || postTitle || '';
    const getDefaultDescription = () => meta._digispot_meta_description || postExcerpt || '';
    const getDefaultImage = () => featuredImage;

    // Get effective values (custom or default, with fallback)
    const effectiveTitle = mode === 'custom' ? (socialData.title || getDefaultTitle()) : getDefaultTitle();
    const effectiveDescription = mode === 'custom' ? (socialData.description || getDefaultDescription()) : getDefaultDescription();
    const effectiveImage = mode === 'custom' ? (socialData.image || getDefaultImage()) : (getDefaultImage() || socialData.image);
    const effectiveTwitterHandle = socialData.twitter_handle || '';

    const toggleMode = () => {
        if (mode === 'default') {
            // Switching to custom - populate current defaults as starting values, in one write
            // (separate updateField calls each spread the same stale meta, so only the last stuck).
            const defaultImage = getDefaultImage();
            setMeta({
                ...meta,
                _digispot_social_unified: {
                    ...socialData,
                    title: getDefaultTitle(),
                    description: getDefaultDescription(),
                    site_name: siteName,
                    og_type: postType === 'post' ? 'article' : 'website',
                    ...(defaultImage ? { image: defaultImage } : {}),
                },
            });
            setMode('custom');
        } else {
            // Switching to default - clear custom data
            setMeta({ ...meta, _digispot_social_unified: {} });
            setMode('default');
        }
    };

    const handleImageSelect = (media: any) => {
        if (mode === 'default') return;
        updateField('image', {
            url: media.url,
            alt: media.alt || '',
            width: media.width || 1200,
            height: media.height || 630
        });
    };

    const el = wp.element.createElement;

    return el('div', { style: { padding: '16px' } }, [
        // Mode Toggle
        el('div', {
            key: 'mode-toggle',
            style: {
                display: 'flex',
                alignItems: 'center',
                justifyContent: 'space-between',
                padding: '10px 12px',
                backgroundColor: mode === 'default' ? '#eff6ff' : '#f8fafc',
                borderRadius: '4px',
                border: '1px solid #e2e8f0',
                marginBottom: '16px'
            }
        }, [
            el('span', {
                key: 'mode-label',
                style: { fontSize: '12px', color: '#64748b' }
            }, mode === 'default' ? __('Using defaults from SEO meta & post data', 'digispot-ai') : __('Using custom social card values', 'digispot-ai')),
            el('button', {
                key: 'toggle-btn',
                onClick: toggleMode,
                style: {
                    padding: '6px 12px',
                    fontSize: '11px',
                    borderRadius: '3px',
                    border: 'none',
                    backgroundColor: mode === 'custom' ? '#e2e8f0' : '#004aad',
                    color: mode === 'custom' ? '#475569' : '#fff',
                    cursor: 'pointer',
                    fontWeight: '600',
                    transition: 'all 0.15s ease'
                }
            }, mode === 'default' ? 'Customize' : 'Reset')
        ]),

        // Unified Fields
        el('div', { key: 'fields', style: { display: 'flex', flexDirection: 'column', gap: '16px' } }, [
            // Title
            el('div', { key: 'title-field' }, [
                el('label', {
                    key: 'title-label',
                    style: {
                        display: 'block',
                        fontWeight: '500',
                        marginBottom: '6px',
                        color: '#374151',
                        fontSize: '13px'
                    }
                }, 'Title'),
                el('input', {
                    key: 'title-input',
                    type: 'text',
                    value: effectiveTitle,
                    onChange: (e: any) => updateField('title', e.target.value),
                    disabled: mode === 'default',
                    placeholder: getDefaultTitle() || __('Social card title', 'digispot-ai'),
                    style: {
                        width: '100%',
                        padding: '8px 10px',
                        fontSize: '13px',
                        borderRadius: '4px',
                        border: '1px solid #d1d5db',
                        backgroundColor: mode === 'default' ? '#f9fafb' : '#fff',
                        color: mode === 'default' ? '#6b7280' : '#1f2937',
                        cursor: mode === 'default' ? 'not-allowed' : 'text'
                    }
                })
            ]),

            // Description
            el('div', { key: 'description-field' }, [
                el('label', {
                    key: 'desc-label',
                    style: {
                        display: 'block',
                        fontWeight: '500',
                        marginBottom: '6px',
                        color: '#374151',
                        fontSize: '13px'
                    }
                }, 'Description'),
                el('textarea', {
                    key: 'desc-input',
                    value: effectiveDescription,
                    onChange: (e: any) => updateField('description', e.target.value),
                    disabled: mode === 'default',
                    placeholder: getDefaultDescription() || __('Social card description', 'digispot-ai'),
                    rows: 3,
                    style: {
                        width: '100%',
                        padding: '8px 10px',
                        fontSize: '13px',
                        borderRadius: '4px',
                        border: '1px solid #d1d5db',
                        backgroundColor: mode === 'default' ? '#f9fafb' : '#fff',
                        color: mode === 'default' ? '#6b7280' : '#1f2937',
                        cursor: mode === 'default' ? 'not-allowed' : 'text',
                        resize: 'vertical',
                        lineHeight: '1.5'
                    }
                })
            ]),

            // Image
            el('div', { key: 'image-field' }, [
                el('label', {
                    key: 'img-label',
                    style: {
                        display: 'block',
                        fontWeight: '500',
                        marginBottom: '6px',
                        color: '#374151',
                        fontSize: '13px'
                    }
                }, 'Image'),
                mode === 'default' && featuredImage && el('div', {
                    key: 'img-helper',
                    style: {
                        fontSize: '11px',
                        color: '#059669',
                        marginBottom: '8px',
                        fontWeight: '500'
                    }
                }, __('Featured image', 'digispot-ai')),
                el(MediaUploadCheck, { key: 'media-check' },
                    el(MediaUpload, {
                        key: 'media-upload',
                        onSelect: handleImageSelect,
                        allowedTypes: ['image'],
                        render: ({ open }: any) => el(Button, {
                            onClick: open,
                            isSecondary: true,
                            disabled: mode === 'default',
                            style: {
                                cursor: mode === 'default' ? 'not-allowed' : 'pointer',
                                opacity: mode === 'default' ? 0.6 : 1
                            }
                        }, effectiveImage?.url ? __('Change Image', 'digispot-ai') : __('Select Image', 'digispot-ai'))
                    })
                ),
                effectiveImage?.url && el('div', {
                    key: 'img-preview',
                    style: {
                        marginTop: '8px',
                        padding: '8px',
                        backgroundColor: '#f9fafb',
                        borderRadius: '4px',
                        border: '1px solid #e5e7eb'
                    }
                }, [
                    el('img', {
                        key: 'img',
                        src: effectiveImage.url,
                        alt: effectiveImage.alt || '',
                        style: {
                            maxWidth: '100%',
                            height: 'auto',
                            borderRadius: '4px',
                            marginBottom: '8px'
                        }
                    }),
                    el('p', {
                        key: 'img-info',
                        style: {
                            fontSize: '11px',
                            color: '#6b7280',
                            margin: 0
                        }
                    }, `${effectiveImage.width}x${effectiveImage.height}`)
                ])
            ]),

            // Twitter Handle (always visible, optional)
            el('div', { key: 'twitter-handle-field', style: { paddingTop: '8px', borderTop: '1px solid #f1f5f9' } }, [
                el('label', {
                    key: 'twitter-label',
                    style: {
                        display: 'block',
                        fontWeight: '500',
                        marginBottom: '6px',
                        color: '#64748b',
                        fontSize: '12px'
                    }
                }, __('Twitter Handle (optional)', 'digispot-ai')),
                el('input', {
                    key: 'twitter-input',
                    type: 'text',
                    value: effectiveTwitterHandle,
                    onChange: (e: any) => updateField('twitter_handle', e.target.value),
                    placeholder: __('@yourhandle', 'digispot-ai'),
                    style: {
                        width: '100%',
                        padding: '7px 10px',
                        fontSize: '13px',
                        borderRadius: '4px',
                        border: '1px solid #d1d5db',
                        backgroundColor: '#fff'
                    }
                })
            ])
        ])
    ]);
}
