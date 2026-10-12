"use client"

import type React from "react"
import type { LocalSEOFormData, FormErrors, BusinessTypeOption } from "./types"
import { BusinessTypeSelect } from "./BusinessProfileFields"
import { AppSelect } from "../ui/app-select"
import { __ } from '@wordpress/i18n';

interface BusinessDetailsSectionProps {
  formData: LocalSEOFormData
  errors: FormErrors
  onUpdate: (field: keyof LocalSEOFormData, value: any) => void
  businessTypes: BusinessTypeOption[]
}

const priceRanges = [
  { value: "$", label: __('$ - Budget friendly (Under $10)', 'digispot-ai') },
  { value: "$$", label: __('$$ - Moderate ($10-$25)', 'digispot-ai') },
  { value: "$$$", label: __('$$$ - Expensive ($25-$50)', 'digispot-ai') },
  { value: "$$$$", label: __('$$$$ - Very expensive ($50+)', 'digispot-ai') }
]

export const BusinessDetailsSection: React.FC<BusinessDetailsSectionProps> = ({ formData, errors, onUpdate, businessTypes }) => {
  return (
    <div className="space-y-4">
      {/* Business Type and Price Range - Side by Side */}
      <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
        <div>
          <label className="block text-xs font-semibold text-gray-700 mb-1.5 uppercase tracking-wide">
            {__('Business Type *', 'digispot-ai')}
          </label>
          <BusinessTypeSelect value={formData.businessType} types={businessTypes} onChange={(v) => onUpdate("businessType", v)} error={errors.businessType} />
        </div>

        <div>
          <label htmlFor="digispot-price-range" className="block text-xs font-semibold text-gray-700 mb-1.5 uppercase tracking-wide">
            {__('Price Range', 'digispot-ai')}
          </label>
          <AppSelect
            id="digispot-price-range"
            value={formData.priceRange}
            onChange={(v) => onUpdate("priceRange", v)}
            className={errors.priceRange ? "border-red-300" : undefined}
            options={[
              { value: "", label: __('Select price range', 'digispot-ai') },
              ...priceRanges.map((range) => ({ value: range.value, label: range.label })),
            ]}
          />
          {errors.priceRange && <p className="mt-1 text-xs text-red-600">{errors.priceRange}</p>}
        </div>
      </div>

      <div>
        <label className="block text-xs font-semibold text-gray-700 mb-1.5 uppercase tracking-wide">
          {__('Business Description', 'digispot-ai')}
        </label>
        <textarea
          value={formData.description}
          onChange={(e) => onUpdate("description", e.target.value)}
          rows={3}
          maxLength={500}
          className={`w-full px-3 py-2 text-sm border rounded-lg focus:outline-none focus:ring-2 focus:ring-blue-500/20 focus:border-brand-500 transition-all duration-200 resize-none ${
            errors.description ? "border-red-300 focus:border-red-500" : "border-gray-300"
          }`}
          placeholder={__('Describe your business and what makes it unique...', 'digispot-ai')}
        />
        <div className="flex justify-between mt-1">
          {errors.description && <p className="text-xs text-red-600">{errors.description}</p>}
          <p className="text-xs text-gray-500 ml-auto">{formData.description.length}/500</p>
        </div>
      </div>
    </div>
  )
}
