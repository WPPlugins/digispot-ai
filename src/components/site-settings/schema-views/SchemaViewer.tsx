"use client"

import { useState } from "react"
import { Button } from "../../ui/button"
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from "../../ui/card"
import { Tabs, TabsContent, TabsList, TabsTrigger } from "../../ui/tabs"
import { Code2, List, Network, Edit3, Copy, CheckCircle2 } from "lucide-react"
import { SchemaRawView } from "./SchemaRawView"
import { SchemaListView } from "./SchemaListView"
import { SchemaGraphView } from "./SchemaGraphView"
import type { FormData } from "../types"
import { __ } from '@wordpress/i18n';

interface SchemaViewerProps {
  formData: FormData
  onEdit: () => void
  onUpdateSchema: () => void
}

export function SchemaViewer({ formData, onEdit }: SchemaViewerProps) {
  const [activeView, setActiveView] = useState("raw")
  const isImported = formData.schema_source === 'imported'

  const generateSchemaJSON = () => {
    // For imported schemas, return the raw JSON directly
    if (isImported && formData.schema_raw_json) {
      try {
        return JSON.parse(formData.schema_raw_json)
      } catch (error) {
        console.error('Error parsing imported JSON:', error)
        return { error: __('Invalid JSON format', 'digispot-ai') }
      }
    }
    // Create professional schema format (same as what's stored in database)
    
    // Create logo object with dimensions if available
    const logoObject = formData.site_logo ? {
      "@type": "ImageObject",
      "url": formData.site_logo,
      ...(formData.site_logo_width && formData.site_logo_height && {
        "width": formData.site_logo_width,
        "height": formData.site_logo_height
      })
    } : undefined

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

    // Convert business hours to openingHours format
    const openingHours: string[] = []
    if (formData.schema_data.business_hours) {
      const days = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'] as const
      days.forEach(day => {
        const hours = formData.schema_data.business_hours[day]
        if (hours && hours !== 'Closed') {
          if (hours === '24 Hours') {
            openingHours.push(`${day.charAt(0).toUpperCase() + day.slice(1)} 00:00-23:59`)
          } else {
            openingHours.push(`${day.charAt(0).toUpperCase() + day.slice(1)} ${hours}`)
          }
        }
      })
    }

    // Build the professional schema structure (same as stored in database)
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
      ...(sameAs.length > 0 && { "sameAs": sameAs }),
      ...(formData.schema_data.industry.length > 0 && { 
        "industry": formData.schema_data.industry.map(ind => ind.title)
      }),
      ...(formData.schema_data.business_type && { "businessType": formData.schema_data.business_type }),
      ...(formData.schema_data.price_range && { "priceRange": formData.schema_data.price_range }),
      ...(openingHours.length > 0 && { "openingHours": openingHours })
    }

    // Remove any undefined values
    return JSON.parse(JSON.stringify(schema))
  }

  const copyToClipboard = () => {
    navigator.clipboard.writeText(JSON.stringify(generateSchemaJSON(), null, 2))
  }

  const schemaData = generateSchemaJSON()

  return (
    <div className="space-y-8 max-w-7xl mx-auto">
      <div className="mb-8">
        <div className="flex items-center justify-between mb-4">
          <div className="flex items-center gap-3">
            <div className="flex h-8 w-8 shrink-0 items-center justify-center rounded-md bg-brand-50 text-brand-600">
              <CheckCircle2 className="h-4 w-4" />
            </div>
            <div>
              <h2 className="text-base font-semibold text-gray-900">{__('Schema Markup', 'digispot-ai')}</h2>
              <p className="text-xs text-indigo-700 mt-0.5 font-medium flex items-center gap-1.5">
                <CheckCircle2 className="h-3.5 w-3.5" />
                {__('Schema Generated Successfully', 'digispot-ai')}
              </p>
            </div>
          </div>
          <div className="flex items-center gap-3">
            <Button
              onClick={copyToClipboard}
              variant="outline"
              size="sm"
              className="hover:bg-indigo-50 hover:border-indigo-300 transition-all duration-200 bg-transparent"
            >
              <Copy className="h-4 w-4 mr-2" />
              {__('Copy JSON-LD', 'digispot-ai')}
            </Button>
            <Button
              onClick={onEdit}
              variant="outline"
              className="hover:bg-blue-50 hover:border-blue-300 transition-all duration-200 bg-transparent"
            >
              <Edit3 className="h-4 w-4 mr-2" />
              {__('Edit Schema', 'digispot-ai')}
            </Button>
          </div>
        </div>
      </div>

      <Card className="border-0 shadow-lg bg-white/80 backdrop-blur-sm">
        <CardHeader className="pb-4">
          <CardTitle className="text-lg font-semibold text-gray-900">{__('Schema Visualization', 'digispot-ai')}</CardTitle>
          <CardDescription className="text-gray-600">{__('View your structured data in different formats', 'digispot-ai')}</CardDescription>
        </CardHeader>
        <CardContent>
          <Tabs value={activeView} onValueChange={setActiveView} className="w-full">
            <TabsList className={`grid w-full mb-6 ${isImported ? 'grid-cols-1' : 'grid-cols-3'}`}>
              <TabsTrigger value="raw" className="flex items-center gap-2">
                <Code2 className="h-4 w-4" />
                {__('Raw Mode', 'digispot-ai')}
              </TabsTrigger>
              {!isImported && (
                <>
                  <TabsTrigger value="list" className="flex items-center gap-2">
                    <List className="h-4 w-4" />
                    {__('List View', 'digispot-ai')}
                  </TabsTrigger>
                  <TabsTrigger value="graph" className="flex items-center gap-2">
                    <Network className="h-4 w-4" />
                    {__('Graph View', 'digispot-ai')}
                  </TabsTrigger>
                </>
              )}
            </TabsList>

            <TabsContent value="raw" className="mt-0">
              <SchemaRawView schemaData={schemaData} />
              {isImported && (
                <div className="mt-4 p-4 bg-blue-50 border border-blue-200 rounded-lg">
                  <div className="flex items-start gap-3">
                    <Code2 className="h-5 w-5 text-blue-600 mt-0.5" />
                    <div>
                      <h4 className="font-medium text-blue-800 mb-1">{__('Imported JSON-LD Schema', 'digispot-ai')}</h4>
                      <p className="text-sm text-blue-700">
                        {__('List View and Graph View are only available for schemas created using our guided form. Your imported schema is displayed exactly as provided in Raw Mode.', 'digispot-ai')}
                      </p>
                    </div>
                  </div>
                </div>
              )}
            </TabsContent>

            {!isImported && (
              <>
                <TabsContent value="list" className="mt-0">
                  <SchemaListView schemaData={schemaData} />
                </TabsContent>

                <TabsContent value="graph" className="mt-0">
                  <SchemaGraphView schemaData={schemaData} />
                </TabsContent>
              </>
            )}
          </Tabs>
        </CardContent>
      </Card>
    </div>
  )
}
