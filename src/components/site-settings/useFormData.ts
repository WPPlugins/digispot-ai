"use client"

import { useState, useEffect, useCallback } from "react"
import { useWpMedia } from "../../hooks/use-wp-media"
import { saveSiteSettings, getSiteSettings, saveSiteSchemaConfig } from "../../api/siteSettingsApi"
import { toUserApiMessage } from "../../api/apiErrors"
import type { FormData, CustomSocialPlatform, PhoneNumber } from "./types"
import { __ } from '@wordpress/i18n';

export type SaveNotice = { type: "ok" | "err"; msg: string }

export function useFormData() {
  const { openMediaLibrary } = useWpMedia()
  
  const [formData, setFormData] = useState<FormData>({
    site_title: "",
    meta_description: "",
    site_logo: "",
    site_url: "",
    favicon_logo: "",
    facebook_url: "",
    twitter_url: "",
    linkedin_url: "",
    instagram_url: "",
    youtube_url: "",
    crunchbase_url: "",
    custom_social_platforms: [],
    schema_data: {
      organization_name: "",
      organization_type: "Organization",
      description: "",
      logo: "",
      business_type: "",
      price_range: "",
      industry: [],
      phone_numbers: [{ id: "1", number: "", type: "primary" }],
      email: "",
      business_hours: {
        monday: "",
        tuesday: "",
        wednesday: "",
        thursday: "",
        friday: "",
        saturday: "",
        sunday: "",
      },
      address_street: "",
      address_city: "",
      address_state: "",
      address_postal_code: "",
      address_country: "",
      address_latitude: "",
      address_longitude: "",
      founding_date: "",
      founder: "",
    },
    schema_source: "form" as const,
    schema_raw_json: "",
    basic_info_submitted: false,
    social_media_submitted: false,
    schema_submitted: false,
  })

  // True once the initial settings fetch has resolved. Consumers should not
  // render the editable form before this — the old flow issued three separate
  // setFormData calls seconds after mount, visibly overwriting the fields
  // (and any user input) once the network round-trip landed.
  const [isLoaded, setIsLoaded] = useState(false)
  // True when the initial GET failed. Consumers must NOT render the editable
  // form in this state: a transient 500 would present a blank form whose
  // Save overwrites every stored setting with empty values.
  const [loadFailed, setLoadFailed] = useState(false)
  const [isSaving, setIsSaving] = useState(false)
  const [saveNotice, setSaveNotice] = useState<SaveNotice | null>(null)
  const clearSaveNotice = useCallback(() => setSaveNotice(null), [])

  // Load existing site settings on component mount
  useEffect(() => {
    const loadSiteSettings = async () => {
      try {
        const existingData = await getSiteSettings();
        if (!existingData) {
          // getSiteSettings returns null only on request failure (a fresh
          // site still gets a success payload with empty fields).
          setLoadFailed(true);
        }
        if (existingData) {
          // Parse social media data if it exists
          let socialMediaData: any = {
            facebook_url: '',
            twitter_url: '',
            linkedin_url: '',
            instagram_url: '',
            youtube_url: '',
            crunchbase_url: '',
            custom_social_platforms: []
          };

          if (existingData.social_media_platforms) {
            try {
              const parsedData = typeof existingData.social_media_platforms === 'string'
                ? JSON.parse(existingData.social_media_platforms)
                : existingData.social_media_platforms;
              socialMediaData = { ...socialMediaData, ...parsedData };
            } catch (error) {
              console.error('Error parsing social media data:', error);
            }
          }

          // Compute the schema portion of the update synchronously so the
          // whole hydration lands in ONE setFormData call.
          let schemaUpdate: Partial<FormData> = {};
          let flatSchemaData: Record<string, any> | null = null;
          if (existingData.site_level_schema) {
            try {
              const professionalSchemaData = typeof existingData.site_level_schema === 'string'
                ? JSON.parse(existingData.site_level_schema)
                : existingData.site_level_schema;

              const isImported = professionalSchemaData._digispot_meta?.source === 'imported';

              if (isImported) {
                const cleanSchema = { ...professionalSchemaData };
                delete cleanSchema._digispot_meta; // Remove metadata for display
                schemaUpdate = {
                  schema_source: 'imported',
                  schema_raw_json: JSON.stringify(cleanSchema, null, 2),
                  schema_submitted: true
                };
              } else {
                flatSchemaData = convertProfessionalToFlat(professionalSchemaData);

                let logoWidth: number | undefined, logoHeight: number | undefined;
                if (professionalSchemaData.logo && typeof professionalSchemaData.logo === 'object') {
                  logoWidth = professionalSchemaData.logo.width;
                  logoHeight = professionalSchemaData.logo.height;
                }

                schemaUpdate = {
                  schema_source: 'form',
                  // schema_data merged against prev inside setFormData below
                  ...(logoWidth && logoHeight && {
                    site_logo_width: logoWidth,
                    site_logo_height: logoHeight
                  }),
                  schema_submitted: !!(flatSchemaData.organization_name || flatSchemaData.business_type)
                };
              }
            } catch (error) {
              console.error('Error parsing schema data:', error);
            }
          }

          setFormData((prev) => ({
            ...prev,
            site_title: existingData.site_title || '',
            site_url: existingData.site_url || '',
            meta_description: existingData.meta_description || '',
            site_logo: existingData.site_logo || '',
            favicon_logo: existingData.favicon_logo || '',
            facebook_url: socialMediaData.facebook_url || '',
            twitter_url: socialMediaData.twitter_url || '',
            linkedin_url: socialMediaData.linkedin_url || '',
            instagram_url: socialMediaData.instagram_url || '',
            youtube_url: socialMediaData.youtube_url || '',
            crunchbase_url: socialMediaData.crunchbase_url || '',
            custom_social_platforms: socialMediaData.custom_social_platforms || [],
            basic_info_submitted: !!(existingData.site_title || existingData.site_url || existingData.meta_description),
            social_media_submitted: !!(socialMediaData.facebook_url || socialMediaData.twitter_url || socialMediaData.linkedin_url || socialMediaData.instagram_url || socialMediaData.youtube_url || socialMediaData.crunchbase_url || (socialMediaData.custom_social_platforms && socialMediaData.custom_social_platforms.length > 0)),
            ...schemaUpdate,
            ...(flatSchemaData && {
              schema_data: { ...prev.schema_data, ...flatSchemaData }
            })
          }))
        }
      } catch (error) {
        console.error("Error loading site settings:", error)
        setLoadFailed(true)
      } finally {
        setIsLoaded(true)
      }
    };

    loadSiteSettings();
  }, [])

  const handleInputChange = (key: string, value: string) => {
    // Handle special schema-related fields that should be top-level
    if (key === "schema_source" || key === "schema_raw_json") {
      setFormData((prev) => ({ ...prev, [key]: value }))
    } else if (key.startsWith("schema_")) {
      const schemaKey = key.replace("schema_", "")
      setFormData((prev) => ({
        ...prev,
        schema_data: { ...prev.schema_data, [schemaKey]: value },
      }))
    } else {
      setFormData((prev) => ({ ...prev, [key]: value }))
    }
  }

  const handlePhoneNumbersChange = (phoneNumbers: PhoneNumber[]) => {
    setFormData((prev) => ({
      ...prev,
      schema_data: { ...prev.schema_data, phone_numbers: phoneNumbers },
    }))
  }

  const handleBusinessHoursChange = (businessHours: any) => {
    setFormData((prev) => ({
      ...prev,
      schema_data: { ...prev.schema_data, business_hours: businessHours },
    }))
  }

  const handleIndustryChange = (industries: Array<{ id: string; title: string; }>) => {
    setFormData((prev) => ({
      ...prev,
      schema_data: { ...prev.schema_data, industry: industries },
    }))
  }

  // Build a schema object representing current UI state for persistence
  const buildCurrentSchemaForSave = (): any | undefined => {
    try {
      if (formData.schema_source === 'imported' && formData.schema_raw_json) {
        const imported = JSON.parse(formData.schema_raw_json)
        return { ...imported, _digispot_meta: { source: 'imported' } }
      }
      const hasFormSchema = Boolean(
        formData.schema_data.organization_name ||
        formData.schema_data.business_type ||
        formData.schema_data.description
      )
      if (hasFormSchema) {
        const generated = generateProfessionalSchema()
        return { ...generated, _digispot_meta: { source: 'form' } }
      }
    } catch (e) {
      console.warn('Failed to build current schema for save:', e)
    }
    return undefined
  }

  // Convert professional JSON-LD format back to flat form data format
  const convertProfessionalToFlat = (professionalSchema: any) => {
    if (!professionalSchema) return {};
    
    // Convert industry array of strings back to objects with id/title
    const industryArray = professionalSchema.industry ? 
      professionalSchema.industry.map((title: string) => ({
        id: title.toLowerCase().replace(/\s+/g, '_').replace(/[^a-z_]/g, ''),
        title: title
      })) : [];
    
    // Convert contactPoint array back to phone_numbers format
    const phoneNumbers: any[] = [];
    let email = '';
    
    if (professionalSchema.contactPoint) {
      const contacts = Array.isArray(professionalSchema.contactPoint) 
        ? professionalSchema.contactPoint 
        : [professionalSchema.contactPoint];
      
      contacts.forEach((contact: any, index: number) => {
        if (contact.telephone) {
          phoneNumbers.push({
            id: index === 0 ? "1" : Date.now().toString() + index,
            number: contact.telephone,
            type: contact.contactType || "primary"
          });
        }
        if (contact.email && !email) {
          email = contact.email;
        }
      });
    }
    
    // Ensure at least one phone number entry
    if (phoneNumbers.length === 0) {
      phoneNumbers.push({ id: "1", number: "", type: "primary" });
    }
    
    // Convert address object back to flat fields
    const address = professionalSchema.address || {};
    
    return {
      organization_name: professionalSchema.name || '',
      organization_type: professionalSchema['@type'] || 'Organization',
      description: professionalSchema.description || '',
      logo: '', // Logo is handled separately in site_logo
      business_type: professionalSchema.businessType || '',
      price_range: professionalSchema.priceRange || '',
      industry: industryArray,
      phone_numbers: phoneNumbers,
      email: email,
      business_hours: {
        monday: "",
        tuesday: "",
        wednesday: "",
        thursday: "",
        friday: "",
        saturday: "",
        sunday: "",
      },
      address_street: address.streetAddress || '',
      address_city: address.addressLocality || '',
      address_state: address.addressRegion || '',
      address_postal_code: address.postalCode || '',
      address_country: address.addressCountry || '',
      address_latitude: address.geo?.latitude || '',
      address_longitude: address.geo?.longitude || '',
      founding_date: professionalSchema.foundingDate || '',
      founder: professionalSchema.founder?.name || professionalSchema.founder || '',
    };
  };

  // Transform form data to professional JSON-LD schema format
  const generateProfessionalSchema = () => {
    // Create proper contact points from phone numbers
    const contactPoints = formData.schema_data.phone_numbers
      .filter(phone => phone.number)
      .map(phone => ({
        "@type": "ContactPoint",
        "telephone": phone.number,
        "contactType": phone.type,
        ...(formData.schema_data.email && { "email": formData.schema_data.email }),
        "availableLanguage": ["English"],
        "areaServed": "Worldwide"
      }))

    // Add email-only contact point if no phone numbers but email exists
    if (contactPoints.length === 0 && formData.schema_data.email) {
      const emailContactPoint: any = {
        "@type": "ContactPoint",
        "email": formData.schema_data.email,
        "contactType": "customer service",
        "availableLanguage": ["English"],
        "areaServed": "Worldwide"
      }
      contactPoints.push(emailContactPoint)
    }

    // Create geo coordinates object
    const geoCoordinates = (formData.schema_data.address_latitude && formData.schema_data.address_longitude) ? {
      "@type": "GeoCoordinates",
      "latitude": formData.schema_data.address_latitude,
      "longitude": formData.schema_data.address_longitude
    } : undefined

    // Create address object
    const address = (formData.schema_data.address_street || formData.schema_data.address_city) ? {
      "@type": "PostalAddress",
      ...(formData.schema_data.address_street && { "streetAddress": formData.schema_data.address_street }),
      ...(formData.schema_data.address_city && { "addressLocality": formData.schema_data.address_city }),
      ...(formData.schema_data.address_state && { "addressRegion": formData.schema_data.address_state }),
      ...(formData.schema_data.address_postal_code && { "postalCode": formData.schema_data.address_postal_code }),
      ...(formData.schema_data.address_country && { "addressCountry": formData.schema_data.address_country }),
      ...(geoCoordinates && { "geo": geoCoordinates })
    } : undefined

    // Build logo object if available
    const logoObject = formData.site_logo ? {
      "@type": "ImageObject",
      "url": formData.site_logo,
      ...(formData.site_logo_width && formData.site_logo_height && {
        "width": formData.site_logo_width,
        "height": formData.site_logo_height
      })
    } : undefined

    // Create sameAs array from social media
    const sameAs = [
      formData.facebook_url,
      formData.twitter_url,
      formData.linkedin_url,
      formData.instagram_url,
      formData.youtube_url,
      formData.crunchbase_url,
      ...formData.custom_social_platforms.map((p) => p.url),
    ].filter(Boolean)

    // Build the professional schema structure
    const schema = {
      "@context": "https://schema.org",
      "@type": formData.schema_data.organization_type || "Organization",
      "@id": `${formData.site_url}/#organization`,
      "name": formData.schema_data.organization_name,
      ...(formData.schema_data.description && { "description": formData.schema_data.description }),
      ...(formData.site_url && { "url": formData.site_url }),
      ...(logoObject && { "logo": logoObject }),
      ...(formData.schema_data.founding_date && { "foundingDate": formData.schema_data.founding_date }),
      ...(formData.schema_data.founder && { 
        "founder": {
          "@type": "Person",
          "name": formData.schema_data.founder
        }
      }),
      ...(address && { "address": address }),
      ...(contactPoints.length > 0 && { "contactPoint": contactPoints.length === 1 ? contactPoints[0] : contactPoints }),
      ...(formData.schema_data.industry.length > 0 && { 
        "industry": formData.schema_data.industry.map(ind => ind.title)
      }),
      ...(formData.schema_data.business_type && { "businessType": formData.schema_data.business_type }),
      ...(formData.schema_data.price_range && { "priceRange": formData.schema_data.price_range }),
      ...(sameAs.length > 0 && { "sameAs": sameAs })
    }

    // Remove any undefined values
    return JSON.parse(JSON.stringify(schema))
  }

  // Validate a schema object for minimal requirements
  const validateSchemaObject = (schema: any): { valid: boolean; reason?: string } => {
    if (!schema || typeof schema !== 'object') return { valid: false, reason: __('Schema is not an object', 'digispot-ai') }
    if (!schema['@context']) return { valid: false, reason: __('Missing @context', 'digispot-ai') }
    if (!schema['@type']) return { valid: false, reason: __('Missing @type', 'digispot-ai') }
    if (!schema.name) return { valid: false, reason: __('Missing organization name', 'digispot-ai') }
    return { valid: true }
  }

  const handleFileUpload = (key: string) => {
    const isLogo = key === 'site_logo'
    const isFavicon = key === 'favicon_logo'
    
    // Set appropriate options based on file type
    let options = {}
    if (isLogo) {
      options = {
        title: __('Select Site Logo', 'digispot-ai'),
        buttonText: __('Use this Logo', 'digispot-ai'),
        library: { type: ['image'] }
      }
    } else if (isFavicon) {
      options = {
        title: __('Select Favicon', 'digispot-ai'),
        buttonText: __('Use this Favicon', 'digispot-ai'),
        library: { type: ['image'] }
      }
    }

    openMediaLibrary(options, (selectedMedia: any) => {
      // Update the form data with the selected image URL and dimensions for site logo
      if (isLogo) {
        setFormData((prev) => ({
          ...prev,
          [key]: selectedMedia.url,
          site_logo_width: selectedMedia.width,
          site_logo_height: selectedMedia.height
        }))
      } else {
        setFormData((prev) => ({
          ...prev,
          [key]: selectedMedia.url
        }))
      }
      
      console.log(`Selected ${key}:`, selectedMedia)
    })
  }

  const submitBasicInfo = async () => {
    if (isSaving) return false
    setIsSaving(true)
    setSaveNotice(null)
    try {
      const siteData = {
        site_title: formData.site_title,
        site_url: formData.site_url,
        meta_description: formData.meta_description,
        site_logo: formData.site_logo,
        favicon_logo: formData.favicon_logo,
        site_level_schema: buildCurrentSchemaForSave(),
      }

      const success = await saveSiteSettings(siteData)

      if (success) {
        setFormData((prev) => ({ ...prev, basic_info_submitted: true }))
        setSaveNotice({ type: "ok", msg: __('Basic site info saved.', 'digispot-ai') })
        return true
      }

      setSaveNotice({ type: "err", msg: __('Could not save basic site info. Try again.', 'digispot-ai') })
      return false
    } catch (error) {
      console.error("Error submitting basic info:", error)
      setSaveNotice({ type: "err", msg: toUserApiMessage(error) })
      return false
    } finally {
      setIsSaving(false)
    }
  }

  const submitSocialMedia = async () => {
    if (isSaving) return false
    setIsSaving(true)
    setSaveNotice(null)
    try {
      const socialMediaData = {
        facebook_url: formData.facebook_url,
        twitter_url: formData.twitter_url,
        linkedin_url: formData.linkedin_url,
        instagram_url: formData.instagram_url,
        youtube_url: formData.youtube_url,
        crunchbase_url: formData.crunchbase_url,
        custom_social_platforms: formData.custom_social_platforms,
      }

      const siteData = {
        site_title: formData.site_title,
        site_url: formData.site_url,
        meta_description: formData.meta_description,
        site_logo: formData.site_logo,
        favicon_logo: formData.favicon_logo,
        social_media_platforms: socialMediaData,
        site_level_schema: buildCurrentSchemaForSave(),
      }

      const success = await saveSiteSettings(siteData)

      if (success) {
        setFormData((prev) => ({ ...prev, social_media_submitted: true }))
        setSaveNotice({ type: "ok", msg: __('Social media profiles saved.', 'digispot-ai') })
        return true
      }

      setSaveNotice({ type: "err", msg: __('Could not save social media profiles. Try again.', 'digispot-ai') })
      return false
    } catch (error) {
      console.error("Error submitting social media:", error)
      setSaveNotice({ type: "err", msg: toUserApiMessage(error) })
      return false
    } finally {
      setIsSaving(false)
    }
  }

  const submitSchema = async () => {
    if (isSaving) return false
    setIsSaving(true)
    setSaveNotice(null)
    try {
      let schemaToSave

      if (formData.schema_source === "imported") {
        const importedSchema = JSON.parse(formData.schema_raw_json)
        const check = validateSchemaObject(importedSchema)
        if (!check.valid) {
          setSaveNotice({
            type: "err",
            msg: check.reason || __('Invalid imported schema.', 'digispot-ai'),
          })
          return false
        }
        schemaToSave = { ...importedSchema }
      } else {
        const transformedSchema = generateProfessionalSchema()
        const check = validateSchemaObject(transformedSchema)
        if (!check.valid) {
          setSaveNotice({
            type: "err",
            msg: check.reason || __('Invalid schema. Check required fields.', 'digispot-ai'),
          })
          return false
        }
        schemaToSave = { ...transformedSchema }
      }

      const siteData = {
        site_title: formData.site_title,
        site_url: formData.site_url,
        meta_description: formData.meta_description,
        site_logo: formData.site_logo,
        favicon_logo: formData.favicon_logo,
        social_media_platforms: {
          facebook_url: formData.facebook_url,
          twitter_url: formData.twitter_url,
          linkedin_url: formData.linkedin_url,
          instagram_url: formData.instagram_url,
          youtube_url: formData.youtube_url,
          crunchbase_url: formData.crunchbase_url,
          custom_social_platforms: formData.custom_social_platforms,
        },
        site_level_schema: schemaToSave,
      }

      const success = await saveSiteSettings(siteData)

      if (success) {
        setFormData((prev) => ({ ...prev, schema_submitted: true }))
        setSaveNotice({ type: "ok", msg: __('Organization schema saved.', 'digispot-ai') })
        return true
      }

      setSaveNotice({ type: "err", msg: __('Could not save schema. Try again.', 'digispot-ai') })
      return false
    } catch (error) {
      console.error("Error submitting schema:", error)
      setSaveNotice({ type: "err", msg: toUserApiMessage(error) })
      return false
    } finally {
      setIsSaving(false)
    }
  }

  const editBasicInfo = () => {
    setFormData((prev) => ({ ...prev, basic_info_submitted: false }))
  }

  const editSocialMedia = () => {
    setFormData((prev) => ({ ...prev, social_media_submitted: false }))
  }

  const editSchema = () => {
    setFormData((prev) => ({ ...prev, schema_submitted: false }))
  }

  const addCustomPlatform = (name: string, url: string) => {
    const newPlatform: CustomSocialPlatform = {
      id: Date.now().toString(),
      name,
      url,
    }
    setFormData((prev) => ({
      ...prev,
      custom_social_platforms: [...prev.custom_social_platforms, newPlatform],
    }))
  }

  const updateCustomPlatform = (id: string, field: "name" | "url", value: string) => {
    setFormData((prev) => ({
      ...prev,
      custom_social_platforms: prev.custom_social_platforms.map((platform) =>
        platform.id === id ? { ...platform, [field]: value } : platform,
      ),
    }))
  }

  const removeCustomPlatform = (id: string) => {
    setFormData((prev) => ({
      ...prev,
      custom_social_platforms: prev.custom_social_platforms.filter((platform) => platform.id !== id),
    }))
  }

  const updateSchemaWithSite = () => {
    // This function can handle the actual implementation of updating the schema
    // For now, we'll just log the action
    console.log("Schema update initiated:", formData.schema_data)

    // In a real WordPress plugin, this would:
    // 1. Generate the JSON-LD script
    // 2. Update the site's head section
    // 3. Save to WordPress options/meta
    // 4. Clear any caches

    return true
  }

  const submitImportedSchema = async (importedJsonString: string) => {
    if (isSaving) return false
    setIsSaving(true)
    setSaveNotice(null)
    try {
      const importedSchema = JSON.parse(importedJsonString)

      // Live renderer reads digispot_schema_config via POST /schema/site —
      // writing only site_level_schema left imports silent (no JSON-LD).
      try {
        await saveSiteSchemaConfig({
          schema_source: "imported",
          imported_schema: importedSchema,
        })
      } catch {
        setSaveNotice({
          type: "err",
          msg: __('Could not save imported schema. Try again.', 'digispot-ai'),
        })
        return false
      }

      setFormData((prev) => ({
        ...prev,
        schema_source: "imported",
        schema_raw_json: importedJsonString,
        schema_submitted: true,
      }))
      setSaveNotice({ type: "ok", msg: __('Imported schema saved.', 'digispot-ai') })
      return true
    } catch (error) {
      console.error("Error submitting schema:", error)
      setSaveNotice({ type: "err", msg: toUserApiMessage(error) })
      return false
    } finally {
      setIsSaving(false)
    }
  }

  return {
    formData,
    isLoaded,
    loadFailed,
    isSaving,
    saveNotice,
    clearSaveNotice,
    handleInputChange,
    handleFileUpload,
    handlePhoneNumbersChange,
    handleBusinessHoursChange,
    handleIndustryChange,
    submitBasicInfo,
    submitSocialMedia,
    submitSchema,
    submitImportedSchema,
    editBasicInfo,
    editSocialMedia,
    editSchema,
    addCustomPlatform,
    updateCustomPlatform,
    removeCustomPlatform,
    updateSchemaWithSite,
  }
}
