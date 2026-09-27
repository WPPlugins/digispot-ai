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

interface SchemaListViewProps {
  schemaData: any
}

export function SchemaListView({ schemaData }: SchemaListViewProps) {
  const formatPhoneNumbers = (contactPoint: any) => {
    if (!contactPoint) return "Not specified"
    
    // Handle both old format (array of strings) and new format (array of objects)
    if (Array.isArray(contactPoint)) {
      // New professional format: array of ContactPoint objects
      const phones = contactPoint
        .filter(contact => contact.telephone)
        .map(contact => `${contact.telephone} (${contact.contactType || 'general'})`)
      return phones.length > 0 ? phones.join(", ") : "Not specified"
    } else if (contactPoint.telephone) {
      // Old format: object with telephone array
      if (Array.isArray(contactPoint.telephone)) {
        return contactPoint.telephone.join(", ")
      } else {
        return contactPoint.telephone
      }
    }
    return "Not specified"
  }
  
  const getContactEmail = (contactPoint: any) => {
    if (!contactPoint) return "Not specified"
    
    // Handle both old format and new format
    if (Array.isArray(contactPoint)) {
      // New professional format: array of ContactPoint objects
      const emailContact = contactPoint.find(contact => contact.email)
      return emailContact?.email || "Not specified"
    } else if (contactPoint.email) {
      // Old format: object with email field
      return contactPoint.email
    }
    return "Not specified"
  }

  const formatSameAs = (urls: string[]) => {
    if (!urls || urls.length === 0) return []
    return urls.filter(Boolean)
  }

  // Early return if no data
  if (!schemaData) {
    return (
      <div className="text-center py-8">
        <p className="text-gray-500">No schema data available</p>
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
          <h3 className="text-lg font-semibold text-gray-900">Organization Information</h3>
        </div>
        <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
          <div>
            <p className="text-sm font-medium text-gray-600 mb-1">Name</p>
            <p className="text-lg font-bold text-gray-900">{schemaData.name || "Not specified"}</p>
          </div>
          <div>
            <p className="text-sm font-medium text-gray-600 mb-1">Type</p>
            <Badge variant="outline" className="bg-blue-100 text-blue-800 border-blue-300">
              {schemaData["@type"] || "Not specified"}
            </Badge>
          </div>
          <div className="md:col-span-2">
            <p className="text-sm font-medium text-gray-600 mb-1">Description</p>
            <p className="text-gray-800 leading-relaxed">{schemaData.description || "Not specified"}</p>
          </div>
          {schemaData.url && (
            <div>
              <p className="text-sm font-medium text-gray-600 mb-1">Website</p>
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
            <h3 className="text-lg font-semibold text-gray-900">Business Details</h3>
          </div>
          <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
            {schemaData.businessType && (
              <div>
                <p className="text-sm font-medium text-gray-600 mb-1">Business Type</p>
                <p className="text-gray-800">{schemaData.businessType}</p>
              </div>
            )}
            {schemaData.priceRange && (
              <div>
                <p className="text-sm font-medium text-gray-600 mb-1">Price Range</p>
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
                <p className="text-sm font-medium text-gray-600 mb-2">Industries</p>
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
            <h3 className="text-lg font-semibold text-gray-900">Contact Information</h3>
          </div>
          <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
            <div>
              <p className="text-sm font-medium text-gray-600 mb-1">Phone Numbers</p>
              <p className="text-gray-800">{formatPhoneNumbers(schemaData.contactPoint)}</p>
            </div>
            <div>
              <p className="text-sm font-medium text-gray-600 mb-1">Email</p>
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
            <h3 className="text-lg font-semibold text-gray-900">Business Hours</h3>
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
            <h3 className="text-lg font-semibold text-gray-900">Address</h3>
          </div>
          <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
            {schemaData.address.streetAddress && (
              <div>
                <p className="text-sm font-medium text-gray-600 mb-1">Street Address</p>
                <p className="text-gray-800">{schemaData.address.streetAddress}</p>
              </div>
            )}
            {schemaData.address.addressLocality && (
              <div>
                <p className="text-sm font-medium text-gray-600 mb-1">City</p>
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
                <p className="text-sm font-medium text-gray-600 mb-1">Postal Code</p>
                <p className="text-gray-800">{schemaData.address.postalCode}</p>
              </div>
            )}
            {schemaData.address.addressCountry && (
              <div>
                <p className="text-sm font-medium text-gray-600 mb-1">Country</p>
                <p className="text-gray-800">{schemaData.address.addressCountry}</p>
              </div>
            )}
            {schemaData.address.geo && (
              <div className="md:col-span-2">
                <p className="text-sm font-medium text-gray-600 mb-2">Geo Coordinates</p>
                <div className="flex gap-4">
                  <Badge variant="outline" className="bg-red-100 text-red-800 border-red-300">
                    Lat: {schemaData.address.geo.latitude}
                  </Badge>
                  <Badge variant="outline" className="bg-red-100 text-red-800 border-red-300">
                    Lng: {schemaData.address.geo.longitude}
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
            <h3 className="text-lg font-semibold text-gray-900">Additional Information</h3>
          </div>
          <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
            {schemaData.foundingDate && (
              <div>
                <p className="text-sm font-medium text-gray-600 mb-1">Founding Date</p>
                <p className="text-gray-800 flex items-center gap-2">
                  <Calendar className="h-4 w-4 text-gray-500" />
                  {new Date(schemaData.foundingDate).toLocaleDateString()}
                </p>
              </div>
            )}
            {schemaData.founder && (
              <div>
                <p className="text-sm font-medium text-gray-600 mb-1">Founder</p>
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
        <div className="bg-gradient-to-r from-blue-50 to-slate-50 rounded-xl p-6 border border-blue-200/50">
          <div className="flex items-center gap-3 mb-4">
            <div className="p-2 bg-blue-600 rounded-lg">
              <ExternalLink className="h-5 w-5 text-white" />
            </div>
            <h3 className="text-lg font-semibold text-gray-900">Social Media & External Links</h3>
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
