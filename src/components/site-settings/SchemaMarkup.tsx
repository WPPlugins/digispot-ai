"use client"

import { useState, useEffect } from "react"
import { Input } from "../ui/input"
import { Label } from "../ui/label"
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
import { getAPIBase, getDefaultHeaders } from "../../api/apiConfig"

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
  onInputChange,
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
        const response = await fetch(`${getAPIBase()}/local-seo`, {
          headers: getDefaultHeaders(),
        })
        if (response.ok) {
          const payload = await response.json()
          // API returns { success, data, count } — not a bare array.
          const profiles = Array.isArray(payload)
            ? payload
            : Array.isArray(payload?.data)
              ? payload.data
              : []
          setLocalSeoProfiles(profiles)

          const siteSchemaProfile = profiles.find((p: { isSiteSchema?: boolean }) => p.isSiteSchema)
          if (siteSchemaProfile) {
            setSelectedProfileId(siteSchemaProfile.id)
          }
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
            setJsonError("Failed to save imported schema")
            setSaveError("Could not save imported schema. Try again.")
          }
          setLoading(false)
          return
        } catch (error) {
          setJsonError("Invalid JSON format")
          setSaveError("Invalid JSON format")
          setLoading(false)
          return
        }
      }

      // Save schema configuration
      const response = await fetch(`${getAPIBase()}/schema/site`, {
        method: 'POST',
        headers: getDefaultHeaders(),
        body: JSON.stringify(schemaData),
      })

      if (response.ok) {
        setSaveSuccess(true)
        // Best-effort sync of site_level_schema / submitted flag — digispot_schema_config
        // (this POST) is the live renderer source of truth.
        await onSubmit()
      } else {
        throw new Error('Failed to save schema')
      }
    } catch (error) {
      console.error('Save error:', error)
      setSaveError('Failed to save schema configuration. Try again.')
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
          <div className="p-3 bg-gradient-to-br from-blue-600 to-brand-600 rounded-xl shadow-lg">
            <Code2 className="h-6 w-6 text-white" />
          </div>
          <div>
            <h2 className="text-2xl font-bold text-gray-900">Schema Markup</h2>
            <p className="text-gray-600">Choose how you'd like to create your structured data</p>
          </div>
        </div>
      </div>

      {/* Source Selection */}
      <Card className="border-2">
        <CardHeader>
          <CardTitle>Select Schema Source</CardTitle>
          <CardDescription>
            Choose the method that best fits your business type and needs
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
                    Use Local SEO Profile <span className="text-brand-600">(Recommended)</span>
                  </h3>
                </div>
                <p className="text-sm text-gray-600 mb-3">
                  Link to an existing Local SEO business profile. Perfect for businesses with physical locations.
                </p>

                {schemaSource === 'local-seo' && (
                  <div className="mt-4 space-y-3">
                    {localSeoProfiles.length > 0 ? (
                      <>
                        <Label className="text-sm font-medium">Select Profile</Label>
                        <select
                          value={selectedProfileId || ''}
                          onChange={(e) => setSelectedProfileId(Number(e.target.value))}
                          className="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-brand-500 focus:border-brand-500"
                        >
                          <option value="">-- Select a profile --</option>
                          {localSeoProfiles.map((profile) => (
                            <option key={profile.id} value={profile.id}>
                              {profile.businessName} - {profile.city}, {profile.stateProvince}
                            </option>
                          ))}
                        </select>
                        <p className="text-xs text-gray-500">
                          The selected profile's data will be used for your site-wide schema markup
                        </p>
                      </>
                    ) : (
                      <div className="bg-amber-50 border border-amber-200 rounded-lg p-4">
                        <div className="flex items-start gap-2">
                          <AlertCircle className="h-5 w-5 text-amber-600 flex-shrink-0 mt-0.5" />
                          <div>
                            <p className="text-sm font-medium text-amber-900">No Local SEO profiles found</p>
                            <p className="text-xs text-amber-700 mt-1">
                              Create a Local SEO profile first, then come back here to link it.
                            </p>
                            <a
                              href="?page=digispot-ai-local-seo"
                              className="inline-flex items-center gap-1 text-xs text-amber-800 font-medium mt-2 hover:underline"
                            >
                              <MapPin className="h-3 w-3" />
                              Go to Local SEO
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
                  <h3 className="font-semibold text-gray-900">Manual Organization Schema</h3>
                </div>
                <p className="text-sm text-gray-600 mb-3">
                  Enter basic organization details manually. Ideal for online-only businesses, SaaS, or e-commerce.
                </p>

                {schemaSource === 'manual' && (
                  <div className="mt-4 space-y-4">
                    <div>
                      <Label className="text-sm font-medium">Organization Name *</Label>
                      <Input
                        value={manualOrgName}
                        onChange={(e) => setManualOrgName(e.target.value)}
                        placeholder="e.g., Acme Corporation"
                        className="mt-1"
                      />
                    </div>

                    <div>
                      <Label className="text-sm font-medium">Organization Type</Label>
                      <select
                        value={manualOrgType}
                        onChange={(e) => setManualOrgType(e.target.value)}
                        className="w-full mt-1 px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-brand-500 focus:border-brand-500"
                      >
                        <option value="Organization">Organization</option>
                        <option value="Corporation">Corporation</option>
                        <option value="NGO">Non-Profit (NGO)</option>
                        <option value="GovernmentOrganization">Government Organization</option>
                        <option value="EducationalOrganization">Educational Organization</option>
                        <option value="SportsOrganization">Sports Organization</option>
                      </select>
                    </div>

                    <div>
                      <Label className="text-sm font-medium">Description</Label>
                      <Textarea
                        value={manualDescription}
                        onChange={(e) => setManualDescription(e.target.value)}
                        placeholder="Brief description of your organization..."
                        className="mt-1"
                        rows={3}
                      />
                    </div>

                    <p className="text-xs text-gray-500">
                      Logo and social profiles will be automatically included from Basic Site Info and Social Media sections.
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
                  <h3 className="font-semibold text-gray-900">Import Existing JSON-LD</h3>
                </div>
                <p className="text-sm text-gray-600 mb-3">
                  Already have a JSON-LD schema? Paste it here and we'll use it exactly as provided.
                </p>

                {schemaSource === 'import' && (
                  <div className="mt-4 space-y-3">
                    <Label className="text-sm font-medium">JSON-LD Schema Code</Label>
                    <Textarea
                      value={importedJson}
                      onChange={(e) => {
                        setImportedJson(e.target.value)
                        setJsonError("")
                      }}
                      placeholder={`{
  "@context": "https://schema.org",
  "@type": "Organization",
  "name": "Your Organization",
  "url": "https://example.com"
}`}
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
          {showPreview ? 'Hide' : 'Show'} Preview
        </Button>

        <Button
          onClick={handleSave}
          disabled={loading || isSaving || (schemaSource === 'local-seo' && !selectedProfileId) || (schemaSource === 'manual' && !manualOrgName)}
          className="flex items-center gap-2 bg-brand-500 text-white hover:text-white focus:text-white active:text-white hover:scale-[1.025] hover:-translate-y-0.5 hover:shadow-md hover:shadow-brand-500/25 hover:ring-2 hover:ring-brand-400/35 hover:ring-offset-1 active:scale-[0.98] active:translate-y-0 active:shadow-xs transition-all duration-150 disabled:opacity-50"
        >
          {loading || isSaving ? (
            <>Saving…</>
          ) : (
            <>
              <CheckCircle2 className="h-4 w-4" />
              Save Schema Configuration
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
              Schema configuration saved successfully!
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
              Schema Preview
            </CardTitle>
            <CardDescription>
              This is how your schema will appear to search engines
            </CardDescription>
          </CardHeader>
          <CardContent>
            <pre className="bg-gray-50 p-4 rounded-lg text-xs overflow-auto max-h-96">
              {schemaSource === 'import' ? importedJson : "Schema preview will be generated after saving"}
            </pre>
          </CardContent>
        </Card>
      )}
    </div>
  )
}
