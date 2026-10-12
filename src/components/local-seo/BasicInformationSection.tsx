"use client"

import type React from "react"
import type { LocalSEOFormData, FormErrors } from "./types"
import { ServiceModePicker, ServeFields } from "./BusinessProfileFields"
import { __ } from '@wordpress/i18n';

interface BasicInformationSectionProps {
  formData: LocalSEOFormData
  errors: FormErrors
  onUpdate: (field: keyof LocalSEOFormData, value: any) => void
}

// Removed countries array - now using input field

export const BasicInformationSection: React.FC<BasicInformationSectionProps> = ({ formData, errors, onUpdate }) => {
  const mode = formData.serviceMode || "storefront"
  const storefront = mode === "storefront"
  return (
    <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
      <div className="md:col-span-2">
        <span className="block text-xs font-semibold text-gray-700 mb-1.5 uppercase tracking-wide">{__('How do customers reach you?', 'digispot-ai')}</span>
        <ServiceModePicker value={mode} onChange={(m) => onUpdate("serviceMode", m)} />
      </div>

      <div className="md:col-span-2">
        <label className="block text-xs font-semibold text-gray-700 mb-1.5 uppercase tracking-wide">
          {__('Business Name *', 'digispot-ai')}
        </label>
        <input
          type="text"
          value={formData.businessName}
          onChange={(e) => onUpdate("businessName", e.target.value)}
          className={`w-full px-3 py-2 text-sm border rounded-lg focus:outline-none focus:ring-2 focus:ring-blue-500/20 focus:border-brand-500 transition-all duration-200 ${
            errors.businessName ? "border-red-300 focus:border-red-500" : "border-gray-300"
          }`}
          placeholder={__('Enter your business name', 'digispot-ai')}
          maxLength={255}
        />
        <div className="flex justify-between mt-1">
          {errors.businessName && <p className="text-xs text-red-600">{errors.businessName}</p>}
          <p className="text-xs text-gray-500 ml-auto">{formData.businessName.length}/255</p>
        </div>
      </div>

      <div className="md:col-span-2">
        <label className="block text-xs font-semibold text-gray-700 mb-1.5 uppercase tracking-wide">
          {storefront ? __('Street Address *', 'digispot-ai') : __('Street Address (kept private)', 'digispot-ai')}
        </label>
        <input
          type="text"
          value={formData.streetAddress}
          onChange={(e) => onUpdate("streetAddress", e.target.value)}
          className={`w-full px-3 py-2 text-sm border rounded-lg focus:outline-none focus:ring-2 focus:ring-blue-500/20 focus:border-brand-500 transition-all duration-200 ${
            errors.streetAddress ? "border-red-300 focus:border-red-500" : "border-gray-300"
          }`}
          placeholder={__('123 Main Street', 'digispot-ai')}
        />
        {errors.streetAddress && <p className="mt-1 text-xs text-red-600">{errors.streetAddress}</p>}
      </div>

      <div>
        <label className="block text-xs font-semibold text-gray-700 mb-1.5 uppercase tracking-wide">{storefront ? __('City *', 'digispot-ai') : __('City', 'digispot-ai')}</label>
        <input
          type="text"
          value={formData.city}
          onChange={(e) => onUpdate("city", e.target.value)}
          className={`w-full px-3 py-2 text-sm border rounded-lg focus:outline-none focus:ring-2 focus:ring-blue-500/20 focus:border-brand-500 transition-all duration-200 ${
            errors.city ? "border-red-300 focus:border-red-500" : "border-gray-300"
          }`}
          placeholder={__('New York', 'digispot-ai')}
        />
        {errors.city && <p className="mt-1 text-xs text-red-600">{errors.city}</p>}
      </div>

      <div>
        <label className="block text-xs font-semibold text-gray-700 mb-1.5 uppercase tracking-wide">
          {__('State/Province', 'digispot-ai')}
        </label>
        <input
          type="text"
          value={formData.stateProvince}
          onChange={(e) => onUpdate("stateProvince", e.target.value)}
          className={`w-full px-3 py-2 text-sm border rounded-lg focus:outline-none focus:ring-2 focus:ring-blue-500/20 focus:border-brand-500 transition-all duration-200 ${
            errors.stateProvince ? "border-red-300 focus:border-red-500" : "border-gray-300"
          }`}
          placeholder={__('NY', 'digispot-ai')}
        />
        {errors.stateProvince && <p className="mt-1 text-xs text-red-600">{errors.stateProvince}</p>}
      </div>

      <div>
        <label className="block text-xs font-semibold text-gray-700 mb-1.5 uppercase tracking-wide">{__('Country *', 'digispot-ai')}</label>
        <input
          type="text"
          value={formData.country}
          onChange={(e) => onUpdate("country", e.target.value)}
          className={`w-full px-3 py-2 text-sm border rounded-lg focus:outline-none focus:ring-2 focus:ring-blue-500/20 focus:border-brand-500 transition-all duration-200 ${
            errors.country ? "border-red-300 focus:border-red-500" : "border-gray-300"
          }`}
          placeholder={__('United States', 'digispot-ai')}
        />
        {errors.country && <p className="mt-1 text-xs text-red-600">{errors.country}</p>}
      </div>

      <div>
        <label className="block text-xs font-semibold text-gray-700 mb-1.5 uppercase tracking-wide">{__('Postal Code', 'digispot-ai')}</label>
        <input
          type="text"
          value={formData.postalCode}
          onChange={(e) => onUpdate("postalCode", e.target.value)}
          className={`w-full px-3 py-2 text-sm border rounded-lg focus:outline-none focus:ring-2 focus:ring-blue-500/20 focus:border-brand-500 transition-all duration-200 ${
            errors.postalCode ? "border-red-300 focus:border-red-500" : "border-gray-300"
          }`}
          placeholder="10001"
        />
        {errors.postalCode && <p className="mt-1 text-xs text-red-600">{errors.postalCode}</p>}
      </div>

      <div>
        <label className="block text-xs font-semibold text-gray-700 mb-1.5 uppercase tracking-wide">
          {__('Latitude', 'digispot-ai')}
        </label>
        <input
          type="number"
          step="any"
          value={formData.latitude}
          onChange={(e) => onUpdate("latitude", e.target.value)}
          className={`w-full px-3 py-2 text-sm border rounded-lg focus:outline-none focus:ring-2 focus:ring-blue-500/20 focus:border-brand-500 transition-all duration-200 ${
            errors.latitude ? "border-red-300 focus:border-red-500" : "border-gray-300"
          }`}
          placeholder="40.7128"
        />
        {errors.latitude && <p className="mt-1 text-xs text-red-600">{errors.latitude}</p>}
      </div>

      <div>
        <label className="block text-xs font-semibold text-gray-700 mb-1.5 uppercase tracking-wide">
          {__('Longitude', 'digispot-ai')}
        </label>
        <input
          type="number"
          step="any"
          value={formData.longitude}
          onChange={(e) => onUpdate("longitude", e.target.value)}
          className={`w-full px-3 py-2 text-sm border rounded-lg focus:outline-none focus:ring-2 focus:ring-blue-500/20 focus:border-brand-500 transition-all duration-200 ${
            errors.longitude ? "border-red-300 focus:border-red-500" : "border-gray-300"
          }`}
          placeholder="-74.0060"
        />
        {errors.longitude && <p className="mt-1 text-xs text-red-600">{errors.longitude}</p>}
      </div>

      {/* Google Profile Integration Section */}
      <div className="md:col-span-2 mt-6 pt-6 border-t border-gray-200">
        <h3 className="text-sm font-bold text-gray-900 mb-3 flex items-center">
          <svg className="w-5 h-5 mr-2 text-blue-600" fill="currentColor" viewBox="0 0 24 24">
            <path d="M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zm-1 17.93c-3.95-.49-7-3.85-7-7.93 0-.62.08-1.21.21-1.79L9 15v1c0 1.1.9 2 2 2v1.93zm6.9-2.54c-.26-.81-1-1.39-1.9-1.39h-1v-3c0-.55-.45-1-1-1H8v-2h2c.55 0 1-.45 1-1V7h2c1.1 0 2-.9 2-2v-.41c2.93 1.19 5 4.06 5 7.41 0 2.08-.8 3.97-2.1 5.39z"/>
          </svg>
          {__('Google Business Integration (Optional)', 'digispot-ai')}
        </h3>
        <p className="text-xs text-gray-600 mb-4">{__('Link your Google Business Profile, Maps listing, and Place ID to enhance your local SEO.', 'digispot-ai')}</p>
      </div>

      <div className="md:col-span-2">
        <label className="block text-xs font-semibold text-gray-700 mb-1.5 uppercase tracking-wide">
          {__('Google Business Profile URL', 'digispot-ai')}
        </label>
        <input
          type="url"
          value={formData.googleBusinessProfileUrl || ""}
          onChange={(e) => onUpdate("googleBusinessProfileUrl", e.target.value)}
          className={`w-full px-3 py-2 text-sm border rounded-lg focus:outline-none focus:ring-2 focus:ring-blue-500/20 focus:border-brand-500 transition-all duration-200 ${
            errors.googleBusinessProfileUrl ? "border-red-300 focus:border-red-500" : "border-gray-300"
          }`}
          placeholder="https://business.google.com/..."
        />
        {errors.googleBusinessProfileUrl && <p className="mt-1 text-xs text-red-600">{errors.googleBusinessProfileUrl}</p>}
        <p className="mt-1 text-xs text-gray-500">{__('Your Google Business Profile management URL', 'digispot-ai')}</p>
      </div>

      <div className="md:col-span-2">
        <label className="block text-xs font-semibold text-gray-700 mb-1.5 uppercase tracking-wide">
          {__('Google Maps URL', 'digispot-ai')}
        </label>
        <input
          type="url"
          value={formData.googleMapsUrl || ""}
          onChange={(e) => onUpdate("googleMapsUrl", e.target.value)}
          className={`w-full px-3 py-2 text-sm border rounded-lg focus:outline-none focus:ring-2 focus:ring-blue-500/20 focus:border-brand-500 transition-all duration-200 ${
            errors.googleMapsUrl ? "border-red-300 focus:border-red-500" : "border-gray-300"
          }`}
          placeholder="https://maps.google.com/?cid=..."
        />
        {errors.googleMapsUrl && <p className="mt-1 text-xs text-red-600">{errors.googleMapsUrl}</p>}
        <p className="mt-1 text-xs text-gray-500">{__('Paste your business\'s Google Maps link (a Share link works). We read the map pin from it when you save, so you can leave latitude and longitude empty.', 'digispot-ai')}</p>
      </div>

      <div className="md:col-span-2">
        <label className="block text-xs font-semibold text-gray-700 mb-1.5 uppercase tracking-wide">
          {__('Google Place ID', 'digispot-ai')}
        </label>
        <input
          type="text"
          value={formData.googlePlaceId || ""}
          onChange={(e) => onUpdate("googlePlaceId", e.target.value)}
          className={`w-full px-3 py-2 text-sm border rounded-lg focus:outline-none focus:ring-2 focus:ring-blue-500/20 focus:border-brand-500 transition-all duration-200 ${
            errors.googlePlaceId ? "border-red-300 focus:border-red-500" : "border-gray-300"
          }`}
          placeholder={__('ChIJ...', 'digispot-ai')}
        />
        {errors.googlePlaceId && <p className="mt-1 text-xs text-red-600">{errors.googlePlaceId}</p>}
        <p className="mt-1 text-xs text-gray-500">{__('Unique identifier for your business location on Google', 'digispot-ai')}</p>
      </div>
      <div className="md:col-span-2 pt-2 border-t border-gray-100">
        <ServeFields formData={{ ...formData, serviceMode: mode }} errors={errors} onUpdate={onUpdate} />
      </div>
    </div>
  )
}
