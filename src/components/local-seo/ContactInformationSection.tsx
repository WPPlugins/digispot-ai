"use client"

import type React from "react"
import { PhoneNumberRepeater } from "./PhoneNumberRepeater"
import type { LocalSEOFormData, FormErrors } from "./types"
import { __ } from '@wordpress/i18n';

interface ContactInformationSectionProps {
  formData: LocalSEOFormData
  errors: FormErrors
  onUpdate: (field: keyof LocalSEOFormData, value: any) => void
}

export const ContactInformationSection: React.FC<ContactInformationSectionProps> = ({ formData, errors, onUpdate }) => {
  return (
    <div className="space-y-4">
      <PhoneNumberRepeater
        phoneNumbers={formData.phoneNumbers}
        onChange={(phoneNumbers) => onUpdate("phoneNumbers", phoneNumbers)}
        errors={errors}
      />

      <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
        <div>
          <label className="block text-xs font-semibold text-gray-700 mb-1.5 uppercase tracking-wide">
            {__('Website URL', 'digispot-ai')}
          </label>
          <input
            type="url"
            value={formData.websiteUrl}
            onChange={(e) => onUpdate("websiteUrl", e.target.value)}
            className={`w-full px-3 py-2 text-sm border rounded-lg focus:outline-none focus:ring-2 focus:ring-blue-500/20 focus:border-brand-500 transition-all duration-200 ${
              errors.websiteUrl ? "border-red-300 focus:border-red-500" : "border-gray-300"
            }`}
            placeholder="https://www.example.com"
          />
          {errors.websiteUrl && <p className="mt-1 text-xs text-red-600">{errors.websiteUrl}</p>}
        </div>

        <div>
          <label className="block text-xs font-semibold text-gray-700 mb-1.5 uppercase tracking-wide">
            {__('Email Address', 'digispot-ai')}
          </label>
          <input
            type="email"
            value={formData.email}
            onChange={(e) => onUpdate("email", e.target.value)}
            className={`w-full px-3 py-2 text-sm border rounded-lg focus:outline-none focus:ring-2 focus:ring-blue-500/20 focus:border-brand-500 transition-all duration-200 ${
              errors.email ? "border-red-300 focus:border-red-500" : "border-gray-300"
            }`}
            placeholder={__('contact@example.com', 'digispot-ai')}
          />
          {errors.email && <p className="mt-1 text-xs text-red-600">{errors.email}</p>}
        </div>
      </div>
    </div>
  )
}
