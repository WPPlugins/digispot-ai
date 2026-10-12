"use client"

import { useState, useEffect } from "react"
import { Input } from "../ui/input"
import { Label } from "../ui/label"
import { AppSelect } from "../ui/app-select"
import { Textarea } from "../ui/textarea"
import { Button } from "../ui/button"
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from "../ui/card"
import {
  Code2,
  Eye,
  Building,
  Link2,
  Upload,
  CheckCircle2,
  ExternalLink,
  MapPin,
  AlertCircle,
} from "lucide-react"
import { SchemaViewer } from "./schema-views/SchemaViewer"
import type { SiteSettingsProps } from "./types"
import { localSeoApi } from "../../api/localSeoApi"
import { saveSiteSchemaConfig } from "../../api/siteSettingsApi"
import { __ } from '@wordpress/i18n';
import { interpolate } from '../../lib/i18n';

interface LocalSEOProfile {
  id: number
  businessName: string
  streetAddress: string
  city: string
  stateProvince: string
}

interface SchemaMarkupProps extends SiteSettingsProps {
  onSubmit: () => void | Promise<boolean>
  onSubmitImported: (importedJson: string) => Promise<boolean>
  onEdit: () => void
  isSubmitted: boolean
  onUpdateSchema: () => void
  isSaving?: boolean
}

export function SchemaMarkup({
  formData,
  onSubmit,
  onSubmitImported,
  onEdit,
  isSubmitted,
  onUpdateSchema,
  isSaving = false,
}: SchemaMarkupProps) {
  const [schemaSource, setSchemaSource] = useState<'local-seo' | 'manual' | 'import'>('local-seo')
  const [localSeoProfiles, setLocalSeoProfiles] = useState<LocalSEOProfile[]>([])
  const [selectedProfileId, setSelectedProfileId] = useState<number | null>(null)
  const [importedJson, setImportedJson] = useState("")
  const [jsonError, setJsonError] = useState("")
  const [showPreview, setShowPreview] = useState(false)
  const [loading, setLoading] = useState(false)
  const [saveSuccess, setSaveSuccess] = useState(false)
  const [saveError, setSaveError] = useState<string | null>(null)

  // Manual schema fields
  const [manualOrgName, setManualOrgName] = useState("")
  const [manualOrgType, setManualOrgType] = useState("Organization")
  const [manualDescription, setManualDescription] = useState("")

  // Load Local SEO profiles
  useEffect(() => {
    const loadProfiles = async () => {
      try {
        const profiles = (await localSeoApi.get()) as unknown as Array<LocalSEOProfile & { isSiteSchema?: boolean }>
        setLocalSeoProfiles(profiles)

        const siteSchemaProfile = profiles.find((p) => p.isSiteSchema)
        if (siteSchemaProfile) {
          setSelectedProfileId(siteSchemaProfile.id)
        }
      } catch (error) {
        console.error('Failed to load Local SEO profiles:', error)
      }
    }
    loadProfiles()
  }, [])

  const handleSave = async () => {
    if (loading || isSaving) return
    setLoading(true)
    setSaveSuccess(false)
    setSaveError(null)

    try {
      let schemaData: any = {}

      if (schemaSource === 'local-seo' && selectedProfileId) {
        // Save reference to Local SEO profile
        schemaData = {
          schema_source: 'local-seo',
          local_seo_profile_id: selectedProfileId,
        }
      } else if (schemaSource === 'manual') {
        // Save manual organization schema
        schemaData = {
          schema_source: 'manual',
          manual_schema: {
            name: manualOrgName,
            type: manualOrgType,
            logo: formData.site_logo,
            description: manualDescription,
          },
        }
      } else if (schemaSource === 'import') {
        // Validate and save imported JSON
        try {
          JSON.parse(importedJson)
          const success = await onSubmitImported(importedJson)
          if (success) {
            setSaveSuccess(true)
          } else {
            setJsonError(__('Failed to save imported schema', 'digispot-ai'))
            setSaveError(__('Could not save imported schema. Try again.', 'digispot-ai'))
          }
          setLoading(false)
          return
        } catch (error) {
          setJsonError(__('Invalid JSON format', 'digispot-ai'))
          setSaveError(__('Invalid JSON format', 'digispot-ai'))
          setLoading(false)
          return
        }
      }

      // Save schema configuration
      await saveSiteSchemaConfig(schemaData)
      setSaveSuccess(true)
      // Best-effort sync of site_level_schema / submitted flag — digispot_schema_config
      // (this POST) is the live renderer source of truth.
      await onSubmit()
    } catch (error) {
      console.error('Save error:', error)
      setSaveError(__('Failed to save schema configuration. Try again.', 'digispot-ai'))
    } finally {
      setLoading(false)
    }
  }

  if (isSubmitted) {
    return <SchemaViewer formData={formData} onEdit={onEdit} onUpdateSchema={onUpdateSchema} />
  }

  return (
    <div className="space-y-6">
      {/* Header */}
      <div className="mb-8">
        <div className="flex items-center gap-3 mb-2">
          <div className="flex h-8 w-8 shrink-0 items-center justify-center rounded-md bg-brand-50 text-brand-600">
            <Code2 className="h-4 w-4" />
          </div>
          <div>
            <h2 className="text-base font-semibold text-gray-900">{__('Schema Markup', 'digispot-ai')}</h2>
            <p className="text-xs text-gray-500 mt-0.5">{__('Choose how you\'d like to create your structured data', 'digispot-ai')}</p>
          </div>
        </div>
      </div>

      {/* Source Selection */}
      <Card className="border-2">
        <CardHeader>
          <CardTitle>{__('Select Schema Source', 'digispot-ai')}</CardTitle>
          <CardDescription>
            {__('Choose the method that best fits your business type and needs', 'digispot-ai')}
          </CardDescription>
        </CardHeader>
        <CardContent className="space-y-4">
          {/* Option 1: Link to Local SEO Profile */}
          <div
            className={`border-2 rounded-lg p-4 cursor-pointer transition-all ${
              schemaSource === 'local-seo'
                ? 'border-brand-500 bg-brand-50'
                : 'border-gray-200 hover:border-gray-300'
            }`}
            onClick={() => setSchemaSource('local-seo')}
          >
            <div className="flex items-start gap-3">
              <input
                type="radio"
                checked={schemaSource === 'local-seo'}
                onChange={() => setSchemaSource('local-seo')}
                className="mt-1"
              />
              <div className="flex-1">
                <div className="flex items-center gap-2 mb-2">
                  <Link2 className="h-5 w-5 text-brand-600" />
                  <h3 className="font-semibold text-gray-900">
                    {interpolate(__('Use Local SEO Profile <span>(Recommended)</span>', 'digispot-ai'), { span: (c) => <span className="text-brand-600">{c}</span> })}
                  </h3>
                </div>
                <p className="text-sm text-gray-600 mb-3">
                  {__('Link to an existing Local SEO business profile. Perfect for businesses with physical locations.', 'digispot-ai')}
                </p>

                {schemaSource === 'local-seo' && (
                  <div className="mt-4 space-y-3">
                    {localSeoProfiles.length > 0 ? (
                      <>
                        <Label htmlFor="schema-local-seo-profile" className="text-sm font-medium">{__('Select Profile', 'digispot-ai')}</Label>
                        <AppSelect
                          id="schema-local-seo-profile"
                          value={selectedProfileId ? String(selectedProfileId) : ''}
                          onChange={(v) => setSelectedProfileId(Number(v))}
                          options={[
                            { value: '', label: __('-- Select a profile --', 'digispot-ai') },
                            ...localSeoProfiles.map((profile) => ({
                              value: String(profile.id),
                              label: `${profile.businessName} - ${profile.city}, ${profile.stateProvince}`,
                            })),
                          ]}
                        />
                        <p className="text-xs text-gray-500">
                          {__('The selected profile\'s data will be used for your site-wide schema markup', 'digispot-ai')}
                        </p>
                      </>
                    ) : (
                      <div className="bg-amber-50 border border-amber-200 rounded-lg p-4">
                        <div className="flex items-start gap-2">
                          <AlertCircle className="h-5 w-5 text-amber-600 flex-shrink-0 mt-0.5" />
                          <div>
                            <p className="text-sm font-medium text-amber-900">{__('No Local SEO profiles found', 'digispot-ai')}</p>
                            <p className="text-xs text-amber-700 mt-1">
                              {__('Create a Local SEO profile first, then come back here to link it.', 'digispot-ai')}
                            </p>
                            <a
                              href="?page=digispot-ai-local-seo"
                              className="inline-flex items-center gap-1 text-xs text-amber-800 font-medium mt-2 hover:underline"
                            >
                              <MapPin className="h-3 w-3" />
                              {__('Go to Local SEO', 'digispot-ai')}
                              <ExternalLink className="h-3 w-3" />
                            </a>
                          </div>
                        </div>
                      </div>
                    )}
                  </div>
                )}
              </div>
            </div>
          </div>

          {/* Option 2: Manual Organization Schema */}
          <div
            className={`border-2 rounded-lg p-4 cursor-pointer transition-all ${
              schemaSource === 'manual'
                ? 'border-brand-500 bg-brand-50'
                : 'border-gray-200 hover:border-gray-300'
            }`}
            onClick={() => setSchemaSource('manual')}
          >
            <div className="flex items-start gap-3">
              <input
                type="radio"
                checked={schemaSource === 'manual'}
                onChange={() => setSchemaSource('manual')}
                className="mt-1"
              />
              <div className="flex-1">
                <div className="flex items-center gap-2 mb-2">
                  <Building className="h-5 w-5 text-brand-600" />
                  <h3 className="font-semibold text-gray-900">{__('Manual Organization Schema', 'digispot-ai')}</h3>
                </div>
                <p className="text-sm text-gray-600 mb-3">
                  {__('Enter basic organization details manually. Ideal for online-only businesses, SaaS, or e-commerce.', 'digispot-ai')}
                </p>

                {schemaSource === 'manual' && (
                  <div className="mt-4 space-y-4">
                    <div>
                      <Label className="text-sm font-medium">{__('Organization Name *', 'digispot-ai')}</Label>
                      <Input
                        value={manualOrgName}
                        onChange={(e) => setManualOrgName(e.target.value)}
                        placeholder={__('e.g., Acme Corporation', 'digispot-ai')}
                        className="mt-1"
                      />
                    </div>

                    <div>
                      <Label htmlFor="schema-manual-org-type" className="text-sm font-medium">{__('Organization Type', 'digispot-ai')}</Label>
                      <AppSelect
                        id="schema-manual-org-type"
                        value={manualOrgType}
                        onChange={(v) => setManualOrgType(v)}
                        className="mt-1"
                        options={[
                          { value: 'Organization', label: __('Organization', 'digispot-ai') },
                          { value: 'Corporation', label: __('Corporation', 'digispot-ai') },
                          { value: 'NGO', label: __('Non-Profit (NGO)', 'digispot-ai') },
                          { value: 'GovernmentOrganization', label: __('Government Organization', 'digispot-ai') },
                          { value: 'EducationalOrganization', label: __('Educational Organization', 'digispot-ai') },
                          { value: 'SportsOrganization', label: __('Sports Organization', 'digispot-ai') },
                        ]}
                      />
                    </div>

                    <div>
                      <Label className="text-sm font-medium">{__('Description', 'digispot-ai')}</Label>
                      <Textarea
                        value={manualDescription}
                        onChange={(e) => setManualDescription(e.target.value)}
                        placeholder={__('Brief description of your organization...', 'digispot-ai')}
                        className="mt-1"
                        rows={3}
                      />
                    </div>

                    <p className="text-xs text-gray-500">
                      {__('Logo and social profiles will be automatically included from Basic Site Info and Social Media sections.', 'digispot-ai')}
                    </p>
                  </div>
                )}
              </div>
            </div>
          </div>

          {/* Option 3: Import JSON-LD */}
          <div
            className={`border-2 rounded-lg p-4 cursor-pointer transition-all ${
              schemaSource === 'import'
                ? 'border-emerald-500 bg-emerald-50'
                : 'border-gray-200 hover:border-gray-300'
            }`}
            onClick={() => setSchemaSource('import')}
          >
            <div className="flex items-start gap-3">
              <input
                type="radio"
                checked={schemaSource === 'import'}
                onChange={() => setSchemaSource('import')}
                className="mt-1"
              />
              <div className="flex-1">
                <div className="flex items-center gap-2 mb-2">
                  <Upload className="h-5 w-5 text-emerald-600" />
                  <h3 className="font-semibold text-gray-900">{__('Import Existing JSON-LD', 'digispot-ai')}</h3>
                </div>
                <p className="text-sm text-gray-600 mb-3">
                  {__('Already have a JSON-LD schema? Paste it here and we\'ll use it exactly as provided.', 'digispot-ai')}
                </p>

                {schemaSource === 'import' && (
                  <div className="mt-4 space-y-3">
                    <Label className="text-sm font-medium">{__('JSON-LD Schema Code', 'digispot-ai')}</Label>
                    <Textarea
                      value={importedJson}
                      onChange={(e) => {
                        setImportedJson(e.target.value)
                        setJsonError("")
                      }}
                      placeholder={__('{\n  "@context": "https://schema.org",\n  "@type": "Organization",\n  "name": "Your Organization",\n  "url": "https://example.com"\n}', 'digispot-ai')}
                      className="mt-1 font-mono text-xs"
                      rows={10}
                    />
                    {jsonError && (
                      <p className="text-sm text-red-600 flex items-center gap-1">
                        <AlertCircle className="h-4 w-4" />
                        {jsonError}
                      </p>
                    )}
                  </div>
                )}
              </div>
            </div>
          </div>
        </CardContent>
      </Card>

      {/* Action Buttons */}
      <div className="flex items-center justify-between">
        <Button
          variant="outline"
          onClick={() => setShowPreview(!showPreview)}
          className="flex items-center gap-2"
        >
          <Eye className="h-4 w-4" />
          {showPreview ? __('Hide', 'digispot-ai') : __('Show', 'digispot-ai')} {__('Preview', 'digispot-ai')}
        </Button>

        <Button
          onClick={handleSave}
          disabled={loading || isSaving || (schemaSource === 'local-seo' && !selectedProfileId) || (schemaSource === 'manual' && !manualOrgName)}
          className="flex items-center gap-2 bg-brand-500 text-white hover:text-white focus:text-white active:text-white hover:scale-[1.025] hover:-translate-y-0.5 hover:shadow-md hover:shadow-brand-500/25 hover:ring-2 hover:ring-brand-400/35 hover:ring-offset-1 active:scale-[0.98] active:translate-y-0 active:shadow-xs transition-all duration-150 disabled:opacity-50"
        >
          {loading || isSaving ? (
            <>{__('Saving…', 'digispot-ai')}</>
          ) : (
            <>
              <CheckCircle2 className="h-4 w-4" />
              {__('Save Schema Configuration', 'digispot-ai')}
            </>
          )}
        </Button>
      </div>

      {/* Success Message */}
      {saveSuccess && (
        <div className="bg-green-50 border border-green-200 rounded-lg p-4">
          <div className="flex items-center gap-2">
            <CheckCircle2 className="h-5 w-5 text-green-600" />
            <p className="text-sm font-medium text-green-900">
              {__('Schema configuration saved successfully!', 'digispot-ai')}
            </p>
          </div>
        </div>
      )}

      {saveError && (
        <div className="bg-red-50 border border-red-200 rounded-lg p-4">
          <div className="flex items-center gap-2">
            <AlertCircle className="h-5 w-5 text-red-600" />
            <p className="text-sm font-medium text-red-900">{saveError}</p>
          </div>
        </div>
      )}

      {/* Preview Section */}
      {showPreview && (
        <Card>
          <CardHeader>
            <CardTitle className="flex items-center gap-2">
              <Eye className="h-5 w-5" />
              {__('Schema Preview', 'digispot-ai')}
            </CardTitle>
            <CardDescription>
              {__('This is how your schema will appear to search engines', 'digispot-ai')}
            </CardDescription>
          </CardHeader>
          <CardContent>
            <pre className="bg-gray-50 p-4 rounded-lg text-xs overflow-auto max-h-96">
              {schemaSource === 'import' ? importedJson : __('Schema preview will be generated after saving', 'digispot-ai')}
            </pre>
          </CardContent>
        </Card>
      )}
    </div>
  )
}
