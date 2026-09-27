"use client"

import type React from "react"
import { BusinessHoursRepeater } from "./BusinessHoursRepeater"
import type { LocalSEOFormData, FormErrors } from "./types"

interface BusinessHoursSectionProps {
  formData: LocalSEOFormData
  errors: FormErrors
  onUpdate: (field: keyof LocalSEOFormData, value: any) => void
}

export const BusinessHoursSection: React.FC<BusinessHoursSectionProps> = ({ formData, errors, onUpdate }) => {
  return (
    <BusinessHoursRepeater
      businessHours={formData.businessHours}
      onChange={(businessHours) => onUpdate("businessHours", businessHours)}
      errors={errors}
    />
  )
}
