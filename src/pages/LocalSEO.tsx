"use client"

import { useState, useEffect } from "react"
import { Zap, Building2, Phone, Store, Clock, Plus, Eye, Edit, Trash2, ArrowLeft, Globe, Crown } from "lucide-react"
import { PreviewPanel } from "../components/local-seo/PreviewPanel"
import { BasicInformationSection } from "../components/local-seo/BasicInformationSection"
import { ContactInformationSection } from "../components/local-seo/ContactInformationSection"
import { BusinessDetailsSection } from "../components/local-seo/BusinessDetailsSection"
import { BusinessHoursSection } from "../components/local-seo/BusinessHoursSection"
import type { LocalSEOFormData, FormErrors } from "../components/local-seo/types"
import { localSeoApi } from "../api/localSeoApi"
import { PageHeader } from "../components/ui/page-header"
import { EmptyState } from "../components/ui/empty-state"
import { Button } from "../components/ui/button"
import AppNotice from "../components/ui/app-notice"

const initialFormData: LocalSEOFormData = {
  businessName: "",
  streetAddress: "",
  city: "",
  stateProvince: "",
  country: "",
  postalCode: "",
  latitude: "",
  longitude: "",
  phoneNumbers: [{ id: "1", number: "", type: "primary" }],
  websiteUrl: "",
  email: "",
  businessType: "",
  description: "",
  priceRange: "",
  businessHours: {
    monday: "",
    tuesday: "",
    wednesday: "",
    thursday: "",
    friday: "",
    saturday: "",
    sunday: "",
  },
  googleBusinessProfileUrl: "",
  googleMapsUrl: "",
  googlePlaceId: "",
}

interface LocalSEOFormProps {
  initialData?: Partial<LocalSEOFormData>
}

const tabs = [
  {
    id: 'basic',
    title: "Basic Information",
    description: "Business name and location details",
    icon: Building2
  },
  {
    id: 'contact',
    title: "Contact Information",
    description: "Phone, email, and website details",
    icon: Phone
  },
  {
    id: 'details',
    title: "Business Details",
    description: "Type, description, and pricing",
    icon: Store
  },
  {
    id: 'hours',
    title: "Business Hours",
    description: "Operating hours for each day",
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
  const [showSiteSchemaConfirm, setShowSiteSchemaConfirm] = useState<{ show: boolean; profileIndex: number; profileName: string }>({ show: false, profileIndex: -1, profileName: '' })

  // Load existing business profiles on component mount
  useEffect(() => {
    const loadBusinessProfiles = async () => {
      try {
        setIsLoading(true)
        setApiError(null)
        const [profiles, currentSiteSchemaId] = await Promise.all([
          localSeoApi.get(),
          localSeoApi.getCurrentSiteSchemaId()
        ])

        setBusinessProfiles(profiles)
        setSiteSchemaId(currentSiteSchemaId)
      } catch (error) {
        console.error("Error loading business profiles:", error)
        setApiError("Failed to load business profiles. Please refresh the page.")
        setBusinessProfiles([])
        setSiteSchemaId(null)
      } finally {
        setIsLoading(false)
      }
    }

    loadBusinessProfiles()
  }, [])

  const validateForm = (): boolean => {
    const newErrors: FormErrors = {}

    // Basic Information
    if (!formData.businessName.trim()) {
      newErrors.businessName = "Business name is required"
    }
    if (!formData.streetAddress.trim()) {
      newErrors.streetAddress = "Street address is required"
    }
    if (!formData.city.trim()) {
      newErrors.city = "City is required"
    }
    if (!formData.stateProvince.trim()) {
      newErrors.stateProvince = "State/Province is required"
    }
    if (!formData.country) {
      newErrors.country = "Country is required"
    }
    if (!formData.postalCode.trim()) {
      newErrors.postalCode = "Postal code is required"
    }

    // Contact Information
    formData.phoneNumbers.forEach((phone, index) => {
      if (!phone.number.trim()) {
        newErrors[`phoneNumbers.${index}.number`] = "Phone number is required"
      }
    })

    if (!formData.websiteUrl.trim()) {
      newErrors.websiteUrl = "Website URL is required"
    } else if (!/^https?:\/\/.+/.test(formData.websiteUrl)) {
      newErrors.websiteUrl = "Please enter a valid URL (starting with http:// or https://)"
    }

    if (!formData.email.trim()) {
      newErrors.email = "Email address is required"
    } else if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(formData.email)) {
      newErrors.email = "Please enter a valid email address"
    }

    // Business Details
    if (!formData.businessType) {
      newErrors.businessType = "Business type is required"
    }
    if (!formData.priceRange) {
      newErrors.priceRange = "Price range is required"
    }
    if (!formData.description.trim()) {
      newErrors.description = "Business description is required"
    }

    // Business Hours
    const days = ["monday", "tuesday", "wednesday", "thursday", "friday", "saturday", "sunday"] as const
    days.forEach((day) => {
      if (!formData.businessHours[day].trim()) {
        newErrors[`businessHours.${day}`] = `${day.charAt(0).toUpperCase() + day.slice(1)} hours are required`
      }
    })

    setErrors(newErrors)
    return Object.keys(newErrors).length === 0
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
        throw new Error(result.message || 'Failed to save data')
      }
    } catch (error: any) {
      console.error("Submission error:", error)
      setApiError(error.message || "Error submitting form. Please try again.")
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
    setFormData(profile)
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
    
    if (window.confirm('Are you sure you want to delete this business profile?')) {
      try {
        if (profile.id) {
          await localSeoApi.delete(profile.id)
        }
        
        const updatedProfiles = businessProfiles.filter((_, i) => i !== index)
        setBusinessProfiles(updatedProfiles)
      } catch (error) {
        console.error('Error deleting profile:', error)
        setApiError('Failed to delete business profile. Please try again.')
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
      profileName: profile.businessName || 'Unnamed Business'
    })
  }

  const confirmSetSiteSchema = async () => {
    const profile = businessProfiles[showSiteSchemaConfirm.profileIndex]
    
    if (!profile.id) {
      setApiError('Cannot set profile as site schema: Profile ID not found')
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
      setApiError('Failed to set as site schema. Please try again.')
      setShowSiteSchemaConfirm({ show: false, profileIndex: -1, profileName: '' })
    }
  }

  // Show loading state
  if (isLoading) {
    return (
      <div className="bg-white py-6">
        <div className="max-w-2xl mx-auto px-4 sm:px-6 lg:px-8">
          <div className="text-center">
            <div className="bg-white rounded-xl shadow-sm border border-gray-200 hover:shadow-md transition-all duration-200 p-8">
              <div className="w-16 h-16 bg-gradient-to-br from-brand-500 to-brand-600 rounded-full flex items-center justify-center mx-auto mb-4 animate-pulse">
                <Zap className="w-8 h-8 text-white" />
              </div>
              <h1 className="text-2xl font-bold text-gray-900 mb-2">Loading...</h1>
              <p className="text-gray-600">Loading your business profiles...</p>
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
          title="Local SEO"
          description="Manage your local business profiles, schema, and Google Business Profile links"
          icon={<Building2 size={16} />}
          actions={
            <button
              onClick={handleAddNew}
              className="inline-flex items-center px-3.5 py-1.5 rounded-lg bg-brand-500 text-white hover:scale-[1.025] hover:-translate-y-0.5 hover:shadow-md hover:shadow-brand-500/25 hover:ring-2 hover:ring-brand-400/35 hover:ring-offset-1 active:scale-[0.98] active:translate-y-0 active:shadow-xs transition-all duration-150 text-xs font-semibold shadow-2xs"
            >
              <Plus className="w-3.5 h-3.5 mr-1" />
              Add New Profile
            </button>
          }
        />

        {apiError && (
          <AppNotice variant="error" title="Could not load profiles" message={apiError} />
        )}

        {/* Profiles Grid */}
        {businessProfiles.length === 0 ? (
          <EmptyState
            icon={<Building2 className="w-10 h-10" />}
            title="No business profiles yet"
            description="Create a local business profile to power NAP consistency, LocalBusiness schema, and Google Business-ready fields."
            action={
              <Button size="sm" onClick={handleAddNew}>
                <Plus className="w-4 h-4" />
                Create first profile
              </Button>
            }
          />
        ) : (
          <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-6">
            {businessProfiles.map((profile, index) => {
                // Robust comparison that handles type mismatches
                const isActiveSiteSchema = profile.id && siteSchemaId && Number(profile.id) === Number(siteSchemaId)
                
                return (
                  <div key={index} className={`bg-white rounded-xl shadow-sm border border-gray-200 hover:shadow-md transition-all duration-200 p-6 hover:shadow-xl transition-all duration-200 flex flex-col h-full ${
                    isActiveSiteSchema 
                      ? 'border-amber-300 bg-gradient-to-br from-amber-50 to-yellow-50 shadow-amber-200/50' 
                      : 'border-gray-200'
                  }`}>
                    <div className="flex items-start justify-between mb-4">
                      <div className="flex items-center space-x-3">
                        <div className={`w-10 h-10 rounded-lg flex items-center justify-center ${
                          isActiveSiteSchema 
                            ? 'bg-gradient-to-br from-amber-500 to-yellow-600' 
                            : 'bg-gradient-to-br from-slate-600 to-slate-700'
                        }`}>
                          {isActiveSiteSchema ? (
                            <Crown className="w-5 h-5 text-white" />
                          ) : (
                            <Store className="w-5 h-5 text-white" />
                          )}
                        </div>
                        <div>
                          <div className="flex items-center gap-2">
                            <h3 className="font-bold text-gray-900 text-lg">{profile.businessName || 'Unnamed Business'}</h3>
                            {isActiveSiteSchema && (
                              <span className="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium bg-amber-100 text-amber-800 border border-amber-200">
                                <Globe className="w-3 h-3 mr-1" />
                                Site Schema
                              </span>
                            )}
                          </div>
                          <p className="text-sm text-gray-500">{profile.businessType}</p>
                        </div>
                      </div>
                      <span className="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-green-100 text-green-800">
                        {profile.priceRange || 'N/A'}
                      </span>
                    </div>

                    <div className="space-y-2 mb-4 flex-grow">
                      <p className="text-sm text-gray-600">
                        <span className="font-medium">Location:</span> {profile.city}, {profile.stateProvince}
                      </p>
                      <p className="text-sm text-gray-600">
                        <span className="font-medium">Email:</span> {profile.email}
                      </p>
                      <p className="text-sm text-gray-600">
                        <span className="font-medium">Description:</span> {profile.description}
                      </p>
                    </div>

                    <div className="space-y-2 mt-auto">
                      <div className="flex space-x-2">
                        <button
                          onClick={() => handleView(profile)}
                          className="flex-1 inline-flex items-center justify-center px-3 py-2 rounded-lg bg-gray-100 text-gray-700 hover:bg-gray-200 transition-colors duration-200 text-sm font-medium"
                        >
                          <Eye className="w-4 h-4 mr-1" />
                          View
                        </button>
                        <button
                          onClick={() => handleEdit(index)}
                          className="flex-1 inline-flex items-center justify-center px-3 py-2 rounded-lg bg-brand-100 text-brand-700 hover:bg-blue-200 transition-colors duration-200 text-sm font-medium"
                        >
                          <Edit className="w-4 h-4 mr-1" />
                          Edit
                        </button>
                        <button
                          onClick={() => handleDelete(index)}
                          className="inline-flex items-center justify-center px-3 py-2 rounded-lg bg-red-100 text-red-700 hover:bg-red-200 transition-colors duration-200 text-sm font-medium"
                        >
                          <Trash2 className="w-4 h-4" />
                        </button>
                      </div>
                      
                      {isActiveSiteSchema ? (
                        <div className="flex items-center justify-center py-2 px-3 rounded-lg bg-amber-100 text-amber-800 text-sm font-medium border border-amber-200">
                          <Crown className="w-4 h-4 mr-2" />
                          Active Site Schema
                        </div>
                      ) : (
                        <button
                          onClick={() => handleSetSiteSchema(index)}
                          className="w-full inline-flex items-center justify-center px-3 py-2 rounded-lg bg-brand-50 text-brand-700 hover:bg-brand-100 transition-colors duration-200 text-sm font-medium border border-brand-200"
                        >
                          <Globe className="w-4 h-4 mr-2" />
                          Set as Site Schema
                        </button>
                      )}
                    </div>
                  </div>
                )
            })}
          </div>
        )}

        {/* Site Schema Confirmation Dialog */}
        {showSiteSchemaConfirm.show && (
          <div className="fixed inset-0 bg-black bg-opacity-50 flex items-center justify-center z-50">
            <div className="bg-white rounded-xl shadow-sm border border-gray-200 hover:shadow-md transition-all duration-200 p-6 max-w-md w-full mx-4">
              <div className="text-center mb-6">
                <div className="w-16 h-16 bg-gradient-to-br from-brand-500 to-brand-600 rounded-full flex items-center justify-center mx-auto mb-4">
                  <Globe className="w-8 h-8 text-white" />
                </div>
                <h3 className="text-lg font-bold text-gray-900 mb-2">Set as Site Schema</h3>
                <p className="text-gray-600 text-sm">
                  Are you sure you want to set "<strong>{showSiteSchemaConfirm.profileName}</strong>" as your site-wide schema markup? This will affect your entire website's structured data.
                </p>
              </div>
              
              <div className="flex space-x-3">
                <button
                  onClick={() => setShowSiteSchemaConfirm({ show: false, profileIndex: -1, profileName: '' })}
                  className="flex-1 px-4 py-2 rounded-lg bg-gray-100 text-gray-700 hover:bg-gray-200 transition-colors duration-200 text-sm font-medium"
                >
                  Cancel
                </button>
                <button
                  onClick={confirmSetSiteSchema}
                  className="flex-1 px-4 py-2 rounded-lg bg-brand-500 text-white hover:scale-[1.025] hover:-translate-y-0.5 hover:shadow-md hover:shadow-brand-500/25 hover:ring-2 hover:ring-brand-400/35 hover:ring-offset-1 active:scale-[0.98] active:translate-y-0 active:shadow-xs transition-all duration-150 text-sm font-medium"
                >
                  Confirm
                </button>
              </div>
            </div>
          </div>
        )}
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
              Back to Profiles
            </button>
          </div>
          <PreviewPanel
            formData={selectedProfile}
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
            Back to Profiles
          </button>
        </div>

        {/* Header with Progress */}
        <div className="mb-6">
          <div className="bg-white rounded-xl shadow-sm border border-gray-200 hover:shadow-md transition-all duration-200 p-5">
            <div className="mb-4">
              <div className="flex justify-between text-xs font-medium text-gray-600 mb-2">
                <span className="uppercase tracking-wider">Overall Progress</span>
                <span className="text-brand-600 font-bold">{progress}% Complete</span>
              </div>
              <div className="w-full bg-gray-200 rounded-full h-2.5 shadow-inner">
                <div
                  className="bg-gradient-to-r from-brand-500 to-brand-600 h-2.5 rounded-full transition-all duration-700 ease-out shadow-md"
                  style={{ width: `${progress}%` }}
                ></div>
              </div>
            </div>

            {apiError && (
              <AppNotice variant="error" title="Could not save" message={apiError} />
            )}
          </div>
        </div>

        {/* Tab Navigation */}
        <div className="bg-white rounded-xl shadow-sm border border-gray-200 hover:shadow-md transition-all duration-200 mb-6">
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
              <BusinessDetailsSection formData={formData} errors={errors} onUpdate={updateFormData} />
            )}
            {activeTab === 'hours' && (
              <BusinessHoursSection formData={formData} errors={errors} onUpdate={updateFormData} />
            )}
          </div>
        </div>

        {/* Save Button */}
        <div className="bg-white rounded-xl shadow-sm border border-gray-200 hover:shadow-md transition-all duration-200 p-6">
          <div className="flex justify-end">
            <button
              onClick={handleSubmit}
              disabled={isSubmitting}
              className="inline-flex items-center px-8 py-3 rounded-lg bg-brand-500 text-white hover:scale-[1.025] hover:-translate-y-0.5 hover:shadow-md hover:shadow-brand-500/25 hover:ring-2 hover:ring-brand-400/35 hover:ring-offset-1 active:scale-[0.98] active:translate-y-0 active:shadow-xs transition-all duration-150 text-sm font-medium shadow-md disabled:opacity-50"
            >
              {isSubmitting ? "Saving..." : (editingProfileId ? "Update Profile" : "Save Profile")}
            </button>
          </div>
        </div>
      </div>
    </div>
  )
}


