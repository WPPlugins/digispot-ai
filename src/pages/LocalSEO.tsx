"use client"

import { useState, useEffect } from "react"
import { Zap, Wand2, Building2, Phone, Store, Clock, Plus, Eye, Edit, Trash2, ArrowLeft, MapPin, Mail, Star } from "lucide-react"
import { PreviewPanel } from "../components/local-seo/PreviewPanel"
import ShowOnSiteCard from "../components/local-seo/ShowOnSiteCard"
import { BasicInformationSection } from "../components/local-seo/BasicInformationSection"
import { ContactInformationSection } from "../components/local-seo/ContactInformationSection"
import { BusinessDetailsSection } from "../components/local-seo/BusinessDetailsSection"
import { BusinessHoursSection } from "../components/local-seo/BusinessHoursSection"
import type { LocalSEOFormData, FormErrors, BusinessTypeOption } from "../components/local-seo/types"
import { applyDetected, emptyBusinessProfile } from "../components/local-seo/BusinessProfileFields"
import { localSeoApi } from "../api/localSeoApi"
import { PageHeader } from "../components/ui/page-header"
import { EmptyState } from "../components/ui/empty-state"
import { Button } from "../components/ui/button"
import { Badge } from "../components/ui/badge"
import AppNotice from "../components/ui/app-notice"
import {
  Dialog,
  DialogContent,
  DialogHeader,
  DialogTitle,
  DialogDescription,
  DialogFooter,
} from "../components/ui/dialog"
import { __, _x, sprintf } from '@wordpress/i18n';
import { interpolate } from '../lib/i18n';

const initialFormData: LocalSEOFormData = emptyBusinessProfile

interface LocalSEOFormProps {
  initialData?: Partial<LocalSEOFormData>
}

const tabs = [
  {
    id: 'basic',
    title: __('Basic Information', 'digispot-ai'),
    description: __('Business name and location details', 'digispot-ai'),
    icon: Building2
  },
  {
    id: 'contact',
    title: __('Contact Information', 'digispot-ai'),
    description: __('Phone, email, and website details', 'digispot-ai'),
    icon: Phone
  },
  {
    id: 'details',
    title: __('Business Details', 'digispot-ai'),
    description: __('Type, description, and pricing', 'digispot-ai'),
    icon: Store
  },
  {
    id: 'hours',
    title: __('Business Hours', 'digispot-ai'),
    description: __('Operating hours for each day', 'digispot-ai'),
    icon: Clock
  }
]

type ViewMode = 'list' | 'form' | 'preview'

export default function LocalSEOForm({ initialData }: LocalSEOFormProps) {
  const [viewMode, setViewMode] = useState<ViewMode>('list')
  const [businessProfiles, setBusinessProfiles] = useState<LocalSEOFormData[]>([])
  const [selectedProfile, setSelectedProfile] = useState<LocalSEOFormData | null>(null)
  const [editingProfileIndex, setEditingProfileIndex] = useState<number | null>(null)
  const [editingProfileId, setEditingProfileId] = useState<number | null>(null)
  
  const [formData, setFormData] = useState<LocalSEOFormData>({ ...initialFormData, ...initialData })
  const [errors, setErrors] = useState<FormErrors>({})
  const [isSubmitting, setIsSubmitting] = useState(false)
  const [activeTab, setActiveTab] = useState('basic')
  const [isLoading, setIsLoading] = useState(true)
  const [apiError, setApiError] = useState<string | null>(null)
  const [siteSchemaId, setSiteSchemaId] = useState<number | null>(null)
  const [businessTypes, setBusinessTypes] = useState<BusinessTypeOption[]>([])
  const [detecting, setDetecting] = useState(false)
  const [detectNote, setDetectNote] = useState<string | null>(null)
  const [showSiteSchemaConfirm, setShowSiteSchemaConfirm] = useState<{ show: boolean; profileIndex: number; profileName: string }>({ show: false, profileIndex: -1, profileName: '' })

  // Load existing business profiles on component mount
  useEffect(() => {
    const loadBusinessProfiles = async () => {
      try {
        setIsLoading(true)
        setApiError(null)
        const [{ profiles, businessTypes: types }, currentSiteSchemaId] = await Promise.all([
          localSeoApi.list(),
          localSeoApi.getCurrentSiteSchemaId()
        ])

        setBusinessProfiles(profiles)
        setBusinessTypes(types)
        setSiteSchemaId(currentSiteSchemaId)
      } catch (error) {
        console.error("Error loading business profiles:", error)
        setApiError(__('Failed to load business profiles. Please refresh the page.', 'digispot-ai'))
        setBusinessProfiles([])
        setSiteSchemaId(null)
      } finally {
        setIsLoading(false)
      }
    }

    loadBusinessProfiles()
  }, [])

  // Mirrors digispot_validate_local_seo_data(): only what places the business is required.
  const validateForm = (): boolean => {
    const newErrors: FormErrors = {}
    const mode = formData.serviceMode || "storefront"

    if (!formData.businessName.trim()) {
      newErrors.businessName = __('Business name is required', 'digispot-ai')
    }
    if (!formData.businessType) {
      newErrors.businessType = __('Business type is required', 'digispot-ai')
    }
    if (!formData.country.trim()) {
      newErrors.country = __('Country is required', 'digispot-ai')
    }
    if (mode === "storefront") {
      if (!formData.streetAddress.trim()) {
        newErrors.streetAddress = __('Street address is required for a business customers visit', 'digispot-ai')
      }
      if (!formData.city.trim()) {
        newErrors.city = __('City is required', 'digispot-ai')
      }
    } else if (mode === "service_area" && !formData.city.trim() && !(formData.areasServed || []).length) {
      newErrors.areasServed = __('Add at least one city or area you serve', 'digispot-ai')
    }
    if (mode !== "online" && !formData.phoneNumbers.some((p) => p.number.trim())) {
      newErrors['phoneNumbers.0.number'] = __('At least one phone number is required', 'digispot-ai')
    }
    if (formData.websiteUrl.trim() && !/^https?:\/\/.+/.test(formData.websiteUrl)) {
      newErrors.websiteUrl = __('Please enter a valid URL (starting with http:// or https://)', 'digispot-ai')
    }
    if (formData.email.trim() && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(formData.email)) {
      newErrors.email = __('Please enter a valid email address', 'digispot-ai')
    }

    setErrors(newErrors)
    const first = Object.keys(newErrors)[0]
    if (first) {
      setActiveTab(first.startsWith('phoneNumbers') || first === 'email' || first === 'websiteUrl' ? 'contact' : first === 'businessType' ? 'details' : 'basic')
    }
    return !first
  }

  /** Fill empty fields from what the site already says about the business. */
  const fillFromSite = async () => {
    setDetecting(true)
    setDetectNote(null)
    try {
      const detected = await localSeoApi.detect()
      const { form, filled } = applyDetected(formData, detected)
      setFormData(form)
      setDetectNote(
        filled.length
          ? sprintf(_x('Filled %1$d fields from %2$s. Check them before saving.', '%1$d: count, %2$s: list of sources', 'digispot-ai'), filled.length, detected.sources.join(', '))
          : __('Nothing new found on your site. Every field we could fill already has a value.', 'digispot-ai')
      )
    } catch {
      setDetectNote(__('Could not read your site right now. You can fill the fields yourself.', 'digispot-ai'))
    } finally {
      setDetecting(false)
    }
  }

  const calculateProgress = (): number => {
    const totalFields = 21
    let completedFields = 0

    // Basic Information (8 fields)
    if (formData.businessName.trim()) completedFields++
    if (formData.streetAddress.trim()) completedFields++
    if (formData.city.trim()) completedFields++
    if (formData.stateProvince.trim()) completedFields++
    if (formData.country) completedFields++
    if (formData.postalCode.trim()) completedFields++
    if (formData.latitude.trim()) completedFields++
    if (formData.longitude.trim()) completedFields++

    // Contact Information (3 fields)
    if (formData.phoneNumbers.some((phone) => phone.number.trim())) completedFields++
    if (formData.websiteUrl.trim()) completedFields++
    if (formData.email.trim()) completedFields++

    // Business Details (3 fields)
    if (formData.businessType) completedFields++
    if (formData.priceRange) completedFields++
    if (formData.description.trim()) completedFields++

    // Business Hours (7 fields)
    const days = ["monday", "tuesday", "wednesday", "thursday", "friday", "saturday", "sunday"] as const
    days.forEach((day) => {
      if (formData.businessHours[day].trim()) completedFields++
    })

    return Math.round((completedFields / totalFields) * 100)
  }


  const handleSubmit = async () => {
    if (!validateForm()) {
      return
    }

    setIsSubmitting(true)
    setApiError(null)

    try {
      const dataToSave = editingProfileId 
        ? { ...formData, id: editingProfileId }
        : formData
      
      const result = await localSeoApi.save(dataToSave)
      
      if (result.success) {
        console.log("Form submitted successfully:", result)
        
        try {
          const updatedProfiles = await localSeoApi.get()
          setBusinessProfiles(updatedProfiles)
        } catch (error) {
          console.error("Error reloading profiles:", error)
          if (editingProfileIndex !== null) {
            const updatedProfiles = [...businessProfiles]
            updatedProfiles[editingProfileIndex] = formData
            setBusinessProfiles(updatedProfiles)
          } else {
            setBusinessProfiles([...businessProfiles, formData])
          }
        }
        
        setFormData(initialFormData)
        setEditingProfileIndex(null)
        setEditingProfileId(null)
        setViewMode('list')
      } else {
        throw new Error(result.message || __('Failed to save data', 'digispot-ai'))
      }
    } catch (error: any) {
      console.error("Submission error:", error)
      setApiError(error.message || __('Error submitting form. Please try again.', 'digispot-ai'))
    } finally {
      setIsSubmitting(false)
    }
  }

  const updateFormData = (field: keyof LocalSEOFormData, value: any) => {
    setFormData((prev) => ({ ...prev, [field]: value }))

    if (errors[field]) {
      setErrors((prev) => {
        const newErrors = { ...prev }
        delete newErrors[field]
        return newErrors
      })
    }
  }


  const handleAddNew = () => {
    setFormData(initialFormData)
    setEditingProfileIndex(null)
    setEditingProfileId(null)
    setActiveTab('basic')
    setErrors({})
    setViewMode('form')
  }

  const handleEdit = (index: number) => {
    const profile = businessProfiles[index]
    // Hours and phones are optional now: saved profiles may carry none.
    setFormData({
      ...initialFormData,
      ...profile,
      businessHours: { ...initialFormData.businessHours, ...(Array.isArray(profile.businessHours) ? {} : profile.businessHours) },
      phoneNumbers: profile.phoneNumbers?.length ? profile.phoneNumbers : initialFormData.phoneNumbers,
    })
    setEditingProfileIndex(index)
    setEditingProfileId(profile.id || null)
    setActiveTab('basic')
    setErrors({})
    setViewMode('form')
  }

  const handleView = (profile: LocalSEOFormData) => {
    setSelectedProfile(profile)
    setViewMode('preview')
  }

  const handleDelete = async (index: number) => {
    const profile = businessProfiles[index]
    
    if (window.confirm(__('Are you sure you want to delete this business profile?', 'digispot-ai'))) {
      try {
        if (profile.id) {
          await localSeoApi.delete(profile.id)
        }
        
        const updatedProfiles = businessProfiles.filter((_, i) => i !== index)
        setBusinessProfiles(updatedProfiles)
      } catch (error) {
        console.error('Error deleting profile:', error)
        setApiError(__('Failed to delete business profile. Please try again.', 'digispot-ai'))
      }
    }
  }

  const handleBackToList = () => {
    setViewMode('list')
    setSelectedProfile(null)
    setFormData(initialFormData)
    setActiveTab('basic')
    setEditingProfileIndex(null)
    setEditingProfileId(null)
    setErrors({})
  }

  const handleSetSiteSchema = (index: number) => {
    const profile = businessProfiles[index]
    setShowSiteSchemaConfirm({
      show: true,
      profileIndex: index,
      profileName: profile.businessName || __('Unnamed Business', 'digispot-ai')
    })
  }

  const confirmSetSiteSchema = async () => {
    const profile = businessProfiles[showSiteSchemaConfirm.profileIndex]
    
    if (!profile.id) {
      setApiError(__('Cannot set profile as site schema: Profile ID not found', 'digispot-ai'))
      setShowSiteSchemaConfirm({ show: false, profileIndex: -1, profileName: '' })
      return
    }

    try {
      await localSeoApi.setSiteSchema(profile.id)
      setSiteSchemaId(profile.id)
      setShowSiteSchemaConfirm({ show: false, profileIndex: -1, profileName: '' })
      setApiError(null)
    } catch (error) {
      console.error('Error setting site schema:', error)
      setApiError(__('Failed to set as site schema. Please try again.', 'digispot-ai'))
      setShowSiteSchemaConfirm({ show: false, profileIndex: -1, profileName: '' })
    }
  }

  // Show loading state
  if (isLoading) {
    return (
      <div className="bg-white py-6">
        <div className="max-w-2xl mx-auto px-4 sm:px-6 lg:px-8">
          <div className="text-center">
            <div className="bg-white rounded-card border border-gray-200 shadow-card hover:shadow-md transition-all duration-200 p-8">
              <div className="w-16 h-16 bg-gradient-to-br from-brand-500 to-brand-600 rounded-full flex items-center justify-center mx-auto mb-4 animate-pulse">
                <Zap className="w-8 h-8 text-white" />
              </div>
              <h1 className="text-2xl font-bold text-gray-900 mb-2">{__('Loading...', 'digispot-ai')}</h1>
              <p className="text-gray-600">{__('Loading your business profiles...', 'digispot-ai')}</p>
            </div>
          </div>
        </div>
      </div>
    )
  }

  // Show Business Profiles List
  if (viewMode === 'list') {
    return (
      <div className="space-y-4">
        <PageHeader
          title={__('Local SEO', 'digispot-ai')}
          description={__('Manage your local business profiles and Google Business Profile links', 'digispot-ai')}
          icon={<Building2 size={16} />}
          actions={
            <Button size="sm" onClick={handleAddNew}>
              <Plus className="w-3.5 h-3.5" />
              {__('Add New Profile', 'digispot-ai')}
            </Button>
          }
        />

        {apiError && (
          <AppNotice variant="error" title={__('Could not load profiles', 'digispot-ai')} message={apiError} />
        )}

        {businessProfiles.length > 1 && (
          <AppNotice
            variant="info"
            title={__('One primary location, multiple branches', 'digispot-ai')}
            message={__('Your Primary Location anchors the schema markup shown site-wide. Other locations still get their own LocalBusiness schema once you assign them to a page from that page’s SEO panel.', 'digispot-ai')}
          />
        )}

        {/* Profiles Grid */}
        {businessProfiles.length === 0 ? (
          <EmptyState
            icon={<Building2 className="w-10 h-10" />}
            title={__('No business profiles yet', 'digispot-ai')}
            description={__('Create a local business profile to power NAP consistency, LocalBusiness schema, and Google Business-ready fields.', 'digispot-ai')}
            action={
              <Button size="sm" onClick={handleAddNew}>
                <Plus className="w-4 h-4" />
                {__('Create first profile', 'digispot-ai')}
              </Button>
            }
          />
        ) : (
          <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-5">
            {businessProfiles.map((profile, index) => {
                // Robust comparison that handles type mismatches
                const isPrimary = profile.id && siteSchemaId && Number(profile.id) === Number(siteSchemaId)

                return (
                  <div
                    key={index}
                    className={`bg-white rounded-xl border p-5 flex flex-col h-full transition-shadow duration-200 hover:shadow-md ${
                      isPrimary ? 'border-brand-300 ring-1 ring-brand-100' : 'border-gray-200'
                    }`}
                  >
                    <div className="flex items-start gap-3 mb-3">
                      <div className={`w-9 h-9 shrink-0 rounded-lg flex items-center justify-center ${
                        isPrimary ? 'bg-brand-500' : 'bg-gray-600'
                      }`}>
                        <Store className="w-4.5 h-4.5 text-white" />
                      </div>
                      <div className="min-w-0 flex-1">
                        <h3 className="font-semibold text-gray-900 text-base truncate">
                          {profile.businessName || __('Unnamed Business', 'digispot-ai')}
                        </h3>
                        <div className="flex items-center gap-1.5 mt-0.5">
                          <p className="text-xs text-gray-500">{businessTypes.find((t) => t.value === profile.businessType)?.label || profile.businessType}</p>
                          {isPrimary && (
                            <Badge variant="default" size="xs" className="bg-brand-100 text-brand-700 border-brand-200">
                              <Star className="w-3 h-3 mr-1 fill-current" />
                              {__('Primary', 'digispot-ai')}
                            </Badge>
                          )}
                        </div>
                      </div>
                    </div>

                    <div className="space-y-1.5 mb-4 flex-grow">
                      <p className="text-sm text-gray-600 flex items-start gap-1.5">
                        <MapPin className="w-3.5 h-3.5 mt-0.5 text-gray-400 shrink-0" />
                        <span className="truncate">{profile.city}, {profile.stateProvince}</span>
                      </p>
                      <p className="text-sm text-gray-600 flex items-start gap-1.5">
                        <Mail className="w-3.5 h-3.5 mt-0.5 text-gray-400 shrink-0" />
                        <span className="truncate">{profile.email}</span>
                      </p>
                      {profile.description && (
                        <p className="text-sm text-gray-500 line-clamp-2 pt-0.5">{profile.description}</p>
                      )}
                    </div>

                    <div className="space-y-2 mt-auto pt-3 border-t border-gray-100">
                      <div className="flex items-center gap-2">
                        <Button variant="outline" size="sm" className="flex-1" onClick={() => handleView(profile)}>
                          <Eye className="w-3.5 h-3.5" />
                          {__('View', 'digispot-ai')}
                        </Button>
                        <Button variant="outline" size="sm" className="flex-1" onClick={() => handleEdit(index)}>
                          <Edit className="w-3.5 h-3.5" />
                          {__('Edit', 'digispot-ai')}
                        </Button>
                        <Button
                          variant="ghost"
                          size="icon"
                          className="h-9 w-9 shrink-0 text-gray-400 hover:text-red-600 hover:bg-red-50"
                          onClick={() => handleDelete(index)}
                          aria-label={__('Delete profile', 'digispot-ai')}
                        >
                          <Trash2 className="w-3.5 h-3.5" />
                        </Button>
                      </div>

                      {!isPrimary && (
                        <Button
                          variant="ghost"
                          size="sm"
                          className="w-full text-brand-700 hover:bg-brand-50"
                          onClick={() => handleSetSiteSchema(index)}
                        >
                          <Star className="w-3.5 h-3.5" />
                          {__('Make Primary Location', 'digispot-ai')}
                        </Button>
                      )}
                    </div>
                  </div>
                )
            })}
          </div>
        )}

        <ShowOnSiteCard profiles={businessProfiles} />

        {/* Primary Location Confirmation Dialog */}
        <Dialog
          open={showSiteSchemaConfirm.show}
          onOpenChange={(open) => {
            if (!open) setShowSiteSchemaConfirm({ show: false, profileIndex: -1, profileName: '' })
          }}
        >
          <DialogContent>
            <DialogHeader>
              <DialogTitle>{__('Set as Primary Location', 'digispot-ai')}</DialogTitle>
              <DialogDescription>
                {interpolate(
                  sprintf(
                    _x(
                      'Set "<strong>%s</strong>" as your Primary Location? Its details will anchor the Organization schema shown on every page of your site, and become the default parent for your other locations.',
                      '%s: profile name',
                      'digispot-ai'
                    ),
                    showSiteSchemaConfirm.profileName
                  ),
                  { strong: (c) => <strong>{c}</strong> }
                )}
              </DialogDescription>
            </DialogHeader>
            <DialogFooter>
              <Button
                variant="outline"
                onClick={() => setShowSiteSchemaConfirm({ show: false, profileIndex: -1, profileName: '' })}
              >
                {__('Cancel', 'digispot-ai')}
              </Button>
              <Button onClick={confirmSetSiteSchema}>
                {__('Set as Primary', 'digispot-ai')}
              </Button>
            </DialogFooter>
          </DialogContent>
        </Dialog>
      </div>
    )
  }

  // Show Preview
  if (viewMode === 'preview' && selectedProfile) {
    return (
      <div className="bg-white rounded-xl border border-gray-200/90 p-5 sm:p-6 shadow-xs">
        <div className="w-full">
          <div className="mb-5">
            <button
              onClick={handleBackToList}
              className="inline-flex items-center px-3.5 py-1.5 rounded-lg bg-gray-100 text-gray-700 hover:bg-gray-200 transition-colors text-xs font-semibold"
            >
              <ArrowLeft className="w-3.5 h-3.5 mr-1.5" />
              {__('Back to Profiles', 'digispot-ai')}
            </button>
          </div>
          <PreviewPanel
            formData={selectedProfile}
            businessTypes={businessTypes}
            onConfirm={() => {}}
            onEdit={() => {
              const profileIndex = businessProfiles.findIndex(p => p.businessName === selectedProfile.businessName)
              if (profileIndex !== -1) {
                handleEdit(profileIndex)
              }
            }}
            isSubmitting={false}
          />
        </div>
      </div>
    )
  }

  // Show Form (tabbed mode)
  const progress = calculateProgress()

  return (
    <div className="bg-white rounded-xl border border-gray-200/90 p-5 sm:p-6 shadow-xs">
      <div className="w-full">
        {/* Back to List Button */}
        <div className="mb-4">
          <button
            onClick={handleBackToList}
            className="inline-flex items-center px-3.5 py-1.5 rounded-lg bg-gray-100 text-gray-700 hover:bg-gray-200 transition-colors text-xs font-semibold"
          >
            <ArrowLeft className="w-3.5 h-3.5 mr-1.5" />
            {__('Back to Profiles', 'digispot-ai')}
          </button>
        </div>

        {/* Header with Progress */}
        <div className="mb-6">
          <div className="bg-white rounded-card border border-gray-200 shadow-card hover:shadow-md transition-all duration-200 p-5">
            <div className="mb-4">
              <div className="flex justify-between text-xs font-medium text-gray-600 mb-2">
                <span className="uppercase tracking-wider">{__('Overall Progress', 'digispot-ai')}</span>
                <span className="text-brand-600 font-bold">{sprintf(_x('%s%% Complete', '%s: progress', 'digispot-ai'), progress)}</span>
              </div>
              <div className="w-full bg-gray-200 rounded-full h-2.5 shadow-inner">
                <div
                  className="bg-gradient-to-r from-brand-500 to-brand-600 h-2.5 rounded-full transition-all duration-700 ease-out shadow-md"
                  style={{ width: `${progress}%` }}
                ></div>
              </div>
            </div>

            <div className="flex flex-wrap items-center gap-3">
              <Button size="sm" variant="outline" onClick={fillFromSite} disabled={detecting}>
                <Wand2 className="w-3.5 h-3.5 mr-1.5" />
                {detecting ? __('Reading your site…', 'digispot-ai') : __('Fill from my site', 'digispot-ai')}
              </Button>
              {detectNote && <p className="text-xs text-gray-600">{detectNote}</p>}
            </div>

            {apiError && (
              <AppNotice variant="error" title={__('Could not save', 'digispot-ai')} message={apiError} />
            )}
          </div>
        </div>

        {/* Tab Navigation */}
        <div className="bg-white rounded-card border border-gray-200 shadow-card hover:shadow-md transition-all duration-200 mb-6">
          <div className="border-b border-gray-200">
            <nav className="flex -mb-px">
              {tabs.map((tab) => {
                const Icon = tab.icon
                const isActive = activeTab === tab.id

                return (
                  <button
                    key={tab.id}
                    onClick={() => setActiveTab(tab.id)}
                    className={`flex-1 group inline-flex items-center justify-center px-4 py-4 border-b-2 font-medium text-sm transition-all duration-200 ${
                      isActive
                        ? 'border-brand-500 text-brand-600'
                        : 'border-transparent text-gray-500 hover:text-gray-700 hover:border-gray-300'
                    }`}
                  >
                    <Icon className={`w-5 h-5 mr-2 ${isActive ? 'text-brand-600' : 'text-gray-400 group-hover:text-gray-500'}`} />
                    <span className="hidden sm:inline">{tab.title}</span>
                  </button>
                )
              })}
            </nav>
          </div>

          {/* Tab Content */}
          <div className="p-6">
            {activeTab === 'basic' && (
              <BasicInformationSection formData={formData} errors={errors} onUpdate={updateFormData} />
            )}
            {activeTab === 'contact' && (
              <ContactInformationSection formData={formData} errors={errors} onUpdate={updateFormData} />
            )}
            {activeTab === 'details' && (
              <BusinessDetailsSection formData={formData} errors={errors} onUpdate={updateFormData} businessTypes={businessTypes} />
            )}
            {activeTab === 'hours' && (
              <BusinessHoursSection formData={formData} errors={errors} onUpdate={updateFormData} />
            )}
          </div>
        </div>

        {/* Save Button */}
        <div className="bg-white rounded-card border border-gray-200 shadow-card hover:shadow-md transition-all duration-200 p-6">
          <div className="flex justify-end">
            <button
              onClick={handleSubmit}
              disabled={isSubmitting}
              className="inline-flex items-center px-8 py-3 rounded-lg bg-brand-500 text-white hover:scale-[1.025] hover:-translate-y-0.5 hover:shadow-md hover:shadow-brand-500/25 hover:ring-2 hover:ring-brand-400/35 hover:ring-offset-1 active:scale-[0.98] active:translate-y-0 active:shadow-xs transition-all duration-150 text-sm font-medium shadow-md disabled:opacity-50"
            >
              {isSubmitting ? __('Saving...', 'digispot-ai') : (editingProfileId ? __('Update Profile', 'digispot-ai') : __('Save Profile', 'digispot-ai'))}
            </button>
          </div>
        </div>
      </div>
    </div>
  )
}


