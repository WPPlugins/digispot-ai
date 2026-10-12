"use client"

import type React from "react"
import { Plus, Trash2 } from "lucide-react"
import type { PhoneNumber } from "./types"
import { AppSelect } from "../ui/app-select"
import { __ } from '@wordpress/i18n';

interface PhoneNumberRepeaterProps {
  phoneNumbers: PhoneNumber[]
  onChange: (phoneNumbers: PhoneNumber[]) => void
  errors: { [key: string]: string }
}

export const PhoneNumberRepeater: React.FC<PhoneNumberRepeaterProps> = ({ phoneNumbers, onChange, errors }) => {
  const addPhoneNumber = () => {
    if (phoneNumbers.length < 10) {
      const newPhone: PhoneNumber = {
        id: Date.now().toString(),
        number: "",
        type: "primary",
      }
      onChange([...phoneNumbers, newPhone])
    }
  }

  const removePhoneNumber = (id: string) => {
    if (phoneNumbers.length > 1) {
      onChange(phoneNumbers.filter((phone) => phone.id !== id))
    }
  }

  const updatePhoneNumber = (id: string, field: keyof PhoneNumber, value: string) => {
    onChange(phoneNumbers.map((phone) => (phone.id === id ? { ...phone, [field]: value } : phone)))
  }

  return (
    <div className="space-y-3">
      <div className="flex items-center justify-between">
        <label className="block text-xs font-semibold text-gray-700 uppercase tracking-wide">{__('Phone Numbers *', 'digispot-ai')}</label>
        <button
          type="button"
          onClick={addPhoneNumber}
          disabled={phoneNumbers.length >= 10}
          className="inline-flex items-center px-3 py-1.5 text-xs bg-blue-600 text-white rounded-lg hover:scale-[1.025] hover:-translate-y-0.5 hover:shadow-md hover:shadow-brand-500/25 hover:ring-2 hover:ring-brand-400/35 hover:ring-offset-1 active:scale-[0.98] active:translate-y-0 active:shadow-xs disabled:opacity-50 disabled:cursor-not-allowed transition-all duration-150 shadow-xs"
        >
          <Plus className="w-3 h-3 mr-1" />
          {__('Add Phone', 'digispot-ai')}
        </button>
      </div>

      {phoneNumbers.map((phone, index) => (
        <div key={phone.id} className="flex items-center space-x-3 p-3 bg-gray-50 rounded-lg border border-gray-200">
          <div className="flex-1">
            <input
              type="tel"
              value={phone.number}
              onChange={(e) => updatePhoneNumber(phone.id, "number", e.target.value)}
              placeholder="(555) 123-4567"
              className={`w-full px-3 py-2 text-sm border rounded-lg focus:outline-none focus:ring-2 focus:ring-blue-500/20 transition-all duration-200 ${
                errors[`phoneNumbers.${index}.number`]
                  ? "border-red-300 focus:border-red-500"
                  : "border-gray-300 focus:border-brand-500"
              }`}
            />
            {errors[`phoneNumbers.${index}.number`] && (
              <p className="mt-1 text-xs text-red-600">{errors[`phoneNumbers.${index}.number`]}</p>
            )}
          </div>

          <AppSelect
            value={phone.type}
            onChange={(v) => updatePhoneNumber(phone.id, "type", v as PhoneNumber["type"])}
            aria-label={__('Phone type', 'digispot-ai')}
            className="w-auto min-w-[8.5rem]"
            options={[
              { value: "primary", label: __('Primary', 'digispot-ai') },
              { value: "secondary", label: __('Secondary', 'digispot-ai') },
              { value: "fax", label: __('Fax', 'digispot-ai') },
            ]}
          />

          <button
            type="button"
            onClick={() => removePhoneNumber(phone.id)}
            disabled={phoneNumbers.length <= 1}
            className="p-2 text-red-600 hover:bg-red-50 rounded-lg disabled:opacity-50 disabled:cursor-not-allowed transition-all duration-200"
          >
            <Trash2 className="w-4 h-4" />
          </button>
        </div>
      ))}
    </div>
  )
}
