"use client"

import { Badge } from "../../ui/badge"
import {
  Building,
  MapPin,
  Phone,
  Mail,
  Clock,
  Calendar,
  User,
  Briefcase,
  DollarSign,
  Globe,
  ExternalLink,
} from "lucide-react"
import { __ } from '@wordpress/i18n';

interface SchemaListViewProps {
  schemaData: any
}

export function SchemaListView({ schemaData }: SchemaListViewProps) {
  const formatPhoneNumbers = (contactPoint: any) => {
    if (!contactPoint) return __('Not specified', 'digispot-ai')
    
    // Handle both old format (array of strings) and new format (array of objects)
    if (Array.isArray(contactPoint)) {
      // New professional format: array of ContactPoint objects
      const phones = contactPoint
        .filter(contact => contact.telephone)
        .map(contact => `${contact.telephone} (${contact.contactType || 'general'})`)
      return phones.length > 0 ? phones.join(", ") : __('Not specified', 'digispot-ai')
    } else if (contactPoint.telephone) {
      // Old format: object with telephone array
      if (Array.isArray(contactPoint.telephone)) {
        return contactPoint.telephone.join(", ")
      } else {
        return contactPoint.telephone
      }
    }
    return __('Not specified', 'digispot-ai')
  }
  
  const getContactEmail = (contactPoint: any) => {
    if (!contactPoint) return __('Not specified', 'digispot-ai')
    
    // Handle both old format and new format
    if (Array.isArray(contactPoint)) {
      // New professional format: array of ContactPoint objects
      const emailContact = contactPoint.find(contact => contact.email)
      return emailContact?.email || __('Not specified', 'digispot-ai')
    } else if (contactPoint.email) {
      // Old format: object with email field
      return contactPoint.email
    }
    return __('Not specified', 'digispot-ai')
  }

  const formatSameAs = (urls: string[]) => {
    if (!urls || urls.length === 0) return []
    return urls.filter(Boolean)
  }

  // Early return if no data
  if (!schemaData) {
    return (
      <div className="text-center py-8">
        <p className="text-gray-500">{__('No schema data available', 'digispot-ai')}</p>
      </div>
    )
  }

  return (
    <div className="space-y-6">
      {/* Organization Details */}
      <div className="bg-gradient-to-r from-blue-50 to-indigo-50 rounded-xl p-6 border border-blue-200/50">
        <div className="flex items-center gap-3 mb-4">
          <div className="p-2 bg-blue-500 rounded-lg">
            <Building className="h-5 w-5 text-white" />
          </div>
          <h3 className="text-base font-semibold text-gray-900">{__('Organization Information', 'digispot-ai')}</h3>
        </div>
        <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
          <div>
            <p className="text-sm font-medium text-gray-600 mb-1">{__('Name', 'digispot-ai')}</p>
            <p className="text-lg font-bold text-gray-900">{schemaData.name || __('Not specified', 'digispot-ai')}</p>
          </div>
          <div>
            <p className="text-sm font-medium text-gray-600 mb-1">{__('Type', 'digispot-ai')}</p>
            <Badge variant="outline" className="bg-blue-100 text-blue-800 border-blue-300">
              {schemaData["@type"] || __('Not specified', 'digispot-ai')}
            </Badge>
          </div>
          <div className="md:col-span-2">
            <p className="text-sm font-medium text-gray-600 mb-1">{__('Description', 'digispot-ai')}</p>
            <p className="text-gray-800 leading-relaxed">{schemaData.description || __('Not specified', 'digispot-ai')}</p>
          </div>
          {schemaData.url && (
            <div>
              <p className="text-sm font-medium text-gray-600 mb-1">{__('Website', 'digispot-ai')}</p>
              <p className="text-blue-600 flex items-center gap-1">
                <Globe className="h-4 w-4" />
                {schemaData.url}
                <ExternalLink className="h-3 w-3" />
              </p>
            </div>
          )}
        </div>
      </div>

      {/* Business Details */}
      {(schemaData.businessType || schemaData.priceRange || schemaData.industry) && (
        <div className="bg-gradient-to-r from-blue-50 to-indigo-50/50 rounded-xl p-6 border border-blue-200/50">
          <div className="flex items-center gap-3 mb-4">
            <div className="p-2 bg-blue-600 rounded-lg">
              <Briefcase className="h-5 w-5 text-white" />
            </div>
            <h3 className="text-base font-semibold text-gray-900">{__('Business Details', 'digispot-ai')}</h3>
          </div>
          <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
            {schemaData.businessType && (
              <div>
                <p className="text-sm font-medium text-gray-600 mb-1">{__('Business Type', 'digispot-ai')}</p>
                <p className="text-gray-800">{schemaData.businessType}</p>
              </div>
            )}
            {schemaData.priceRange && (
              <div>
                <p className="text-sm font-medium text-gray-600 mb-1">{__('Price Range', 'digispot-ai')}</p>
                <div className="flex items-center gap-2">
                  <DollarSign className="h-4 w-4 text-green-600" />
                  <Badge variant="outline" className="bg-green-100 text-green-800 border-green-300">
                    {schemaData.priceRange}
                  </Badge>
                </div>
              </div>
            )}
            {schemaData.industry && schemaData.industry.length > 0 && (
              <div className="md:col-span-2">
                <p className="text-sm font-medium text-gray-600 mb-2">{__('Industries', 'digispot-ai')}</p>
                <div className="flex flex-wrap gap-2">
                  {schemaData.industry.map((industry: string, index: number) => (
                    <Badge key={index} variant="outline" className="bg-blue-50 text-blue-700 border-blue-200">
                      {industry}
                    </Badge>
                  ))}
                </div>
              </div>
            )}
          </div>
        </div>
      )}

      {/* Contact Information */}
      {schemaData.contactPoint && (
        <div className="bg-gradient-to-r from-green-50 to-emerald-50 rounded-xl p-6 border border-green-200/50">
          <div className="flex items-center gap-3 mb-4">
            <div className="p-2 bg-green-500 rounded-lg">
              <Phone className="h-5 w-5 text-white" />
            </div>
            <h3 className="text-base font-semibold text-gray-900">{__('Contact Information', 'digispot-ai')}</h3>
          </div>
          <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
            <div>
              <p className="text-sm font-medium text-gray-600 mb-1">{__('Phone Numbers', 'digispot-ai')}</p>
              <p className="text-gray-800">{formatPhoneNumbers(schemaData.contactPoint)}</p>
            </div>
            <div>
              <p className="text-sm font-medium text-gray-600 mb-1">{__('Email', 'digispot-ai')}</p>
              <p className="text-gray-800 flex items-center gap-2">
                <Mail className="h-4 w-4 text-gray-500" />
                {getContactEmail(schemaData.contactPoint)}
              </p>
            </div>
          </div>
        </div>
      )}

      {/* Business Hours */}
      {schemaData.openingHours && schemaData.openingHours.length > 0 && (
        <div className="bg-gradient-to-r from-orange-50 to-amber-50 rounded-xl p-6 border border-orange-200/50">
          <div className="flex items-center gap-3 mb-4">
            <div className="p-2 bg-orange-500 rounded-lg">
              <Clock className="h-5 w-5 text-white" />
            </div>
            <h3 className="text-base font-semibold text-gray-900">{__('Business Hours', 'digispot-ai')}</h3>
          </div>
          <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-3">
            {schemaData.openingHours.map((hour: string, index: number) => (
              <div key={index} className="bg-white/80 rounded-lg p-3 border border-orange-200/30">
                <p className="text-sm font-medium text-gray-800">{hour}</p>
              </div>
            ))}
          </div>
        </div>
      )}

      {/* Address */}
      {schemaData.address && (
        <div className="bg-gradient-to-r from-red-50 to-rose-50 rounded-xl p-6 border border-red-200/50">
          <div className="flex items-center gap-3 mb-4">
            <div className="p-2 bg-red-500 rounded-lg">
              <MapPin className="h-5 w-5 text-white" />
            </div>
            <h3 className="text-base font-semibold text-gray-900">{__('Address', 'digispot-ai')}</h3>
          </div>
          <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
            {schemaData.address.streetAddress && (
              <div>
                <p className="text-sm font-medium text-gray-600 mb-1">{__('Street Address', 'digispot-ai')}</p>
                <p className="text-gray-800">{schemaData.address.streetAddress}</p>
              </div>
            )}
            {schemaData.address.addressLocality && (
              <div>
                <p className="text-sm font-medium text-gray-600 mb-1">{__('City', 'digispot-ai')}</p>
                <p className="text-gray-800">{schemaData.address.addressLocality}</p>
              </div>
            )}
            {schemaData.address.addressRegion && (
              <div>
                <p className="text-sm font-medium text-gray-600 mb-1">State/Region</p>
                <p className="text-gray-800">{schemaData.address.addressRegion}</p>
              </div>
            )}
            {schemaData.address.postalCode && (
              <div>
                <p className="text-sm font-medium text-gray-600 mb-1">{__('Postal Code', 'digispot-ai')}</p>
                <p className="text-gray-800">{schemaData.address.postalCode}</p>
              </div>
            )}
            {schemaData.address.addressCountry && (
              <div>
                <p className="text-sm font-medium text-gray-600 mb-1">{__('Country', 'digispot-ai')}</p>
                <p className="text-gray-800">{schemaData.address.addressCountry}</p>
              </div>
            )}
            {schemaData.address.geo && (
              <div className="md:col-span-2">
                <p className="text-sm font-medium text-gray-600 mb-2">{__('Geo Coordinates', 'digispot-ai')}</p>
                <div className="flex gap-4">
                  <Badge variant="outline" className="bg-red-100 text-red-800 border-red-300">
                    {__('Lat:', 'digispot-ai')} {schemaData.address.geo.latitude}
                  </Badge>
                  <Badge variant="outline" className="bg-red-100 text-red-800 border-red-300">
                    {__('Lng:', 'digispot-ai')} {schemaData.address.geo.longitude}
                  </Badge>
                </div>
              </div>
            )}
          </div>
        </div>
      )}

      {/* Additional Information */}
      {(schemaData.foundingDate || schemaData.founder) && (
        <div className="bg-gradient-to-r from-teal-50 to-cyan-50 rounded-xl p-6 border border-teal-200/50">
          <div className="flex items-center gap-3 mb-4">
            <div className="p-2 bg-teal-500 rounded-lg">
              <User className="h-5 w-5 text-white" />
            </div>
            <h3 className="text-base font-semibold text-gray-900">{__('Additional Information', 'digispot-ai')}</h3>
          </div>
          <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
            {schemaData.foundingDate && (
              <div>
                <p className="text-sm font-medium text-gray-600 mb-1">{__('Founding Date', 'digispot-ai')}</p>
                <p className="text-gray-800 flex items-center gap-2">
                  <Calendar className="h-4 w-4 text-gray-500" />
                  {new Date(schemaData.foundingDate).toLocaleDateString()}
                </p>
              </div>
            )}
            {schemaData.founder && (
              <div>
                <p className="text-sm font-medium text-gray-600 mb-1">{__('Founder', 'digispot-ai')}</p>
                <p className="text-gray-800">
                  {typeof schemaData.founder === 'object' && schemaData.founder.name 
                    ? schemaData.founder.name 
                    : schemaData.founder}
                </p>
              </div>
            )}
          </div>
        </div>
      )}

      {/* Social Media Links */}
      {formatSameAs(schemaData.sameAs).length > 0 && (
        <div className="bg-gradient-to-r from-blue-50 to-gray-50 rounded-xl p-6 border border-blue-200/50">
          <div className="flex items-center gap-3 mb-4">
            <div className="p-2 bg-blue-600 rounded-lg">
              <ExternalLink className="h-5 w-5 text-white" />
            </div>
            <h3 className="text-base font-semibold text-gray-900">{__('Social Media & External Links', 'digispot-ai')}</h3>
          </div>
          <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-3">
            {formatSameAs(schemaData.sameAs).map((url: string, index: number) => (
              <div key={index} className="bg-white/80 rounded-lg p-3 border border-blue-200/30">
                <p className="text-sm text-blue-600 flex items-center gap-2 truncate">
                  <ExternalLink className="h-3 w-3 flex-shrink-0" />
                  {url}
                </p>
              </div>
            ))}
          </div>
        </div>
      )}
    </div>
  )
}
