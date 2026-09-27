"use client"

import { Plus, Trash2 } from "lucide-react"
import { Input } from "../ui/input"
import { Button } from "../ui/button"
import type { PhoneNumber } from "./types"

interface PhoneNumberRepeaterProps {
  phoneNumbers: PhoneNumber[]
  onChange: (phoneNumbers: PhoneNumber[]) => void
}

export function PhoneNumberRepeater({ phoneNumbers, onChange }: PhoneNumberRepeaterProps) {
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
    <div className="space-y-4">
      <div className="flex items-center justify-between">
        <label className="text-sm font-medium text-gray-700">Phone Numbers</label>
        <Button
          type="button"
          onClick={addPhoneNumber}
          disabled={phoneNumbers.length >= 10}
          variant="outline"
          size="sm"
          className="hover:bg-blue-50 hover:border-blue-300 transition-all duration-200"
        >
          <Plus className="h-4 w-4 mr-2" />
          Add Phone
        </Button>
      </div>

      <div className="space-y-3">
        {phoneNumbers.map((phone) => (
          <div key={phone.id} className="flex items-center gap-3 p-4 bg-gray-50 rounded-lg border border-gray-200">
            <div className="flex-1">
              <Input
                type="tel"
                value={phone.number}
                onChange={(e) => updatePhoneNumber(phone.id, "number", e.target.value)}
                placeholder="(555) 123-4567"
                className="border-gray-200 focus:border-indigo-500 focus:ring-indigo-500/20 transition-all duration-200 h-11"
              />
            </div>

            <select
              value={phone.type}
              onChange={(e) => updatePhoneNumber(phone.id, "type", e.target.value as PhoneNumber["type"])}
              className="px-3 py-2 border border-gray-200 rounded-lg focus:outline-none focus:ring-2 focus:ring-indigo-500/20 focus:border-indigo-500 transition-all duration-200 h-11"
            >
              <option value="primary">Primary</option>
              <option value="secondary">Secondary</option>
              <option value="customer service">Customer Service</option>
              <option value="sales">Sales</option>
              <option value="support">Support</option>
              <option value="mobile">Mobile</option>
              <option value="landline">Landline</option>
              <option value="emergency">Emergency</option>
              <option value="fax">Fax</option>
            </select>

            <Button
              type="button"
              onClick={() => removePhoneNumber(phone.id)}
              disabled={phoneNumbers.length <= 1}
              variant="ghost"
              size="sm"
              className="text-red-600 hover:text-red-700 hover:bg-red-50 disabled:opacity-50 disabled:cursor-not-allowed p-2"
            >
              <Trash2 className="h-4 w-4" />
            </Button>
          </div>
        ))}
      </div>
    </div>
  )
}
