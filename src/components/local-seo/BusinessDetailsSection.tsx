"use client"

import type React from "react"
import type { LocalSEOFormData, FormErrors } from "./types"

interface BusinessDetailsSectionProps {
  formData: LocalSEOFormData
  errors: FormErrors
  onUpdate: (field: keyof LocalSEOFormData, value: any) => void
}

const businessTypes = [
  // Professional Services
  "Accountant",
  "Attorney / Lawyer",
  "Bookkeeper",
  "Consultant",
  "Financial Advisor",
  "Insurance Agency",
  "Marketing Agency",
  "Notary Public",
  "Property Management",
  "Real Estate Agent",
  "Tax Preparation",
  "Web Designer / Developer",

  // Healthcare & Medical
  "Acupuncture",
  "Chiropractor",
  "Clinic / Medical Center",
  "Dentist",
  "Dental Clinic",
  "Doctor / Physician",
  "Home Health Care",
  "Massage Therapist",
  "Mental Health Counselor",
  "Optometrist",
  "Orthodontist",
  "Pediatrician",
  "Pharmacy",
  "Physical Therapist",
  "Therapist / Counselor",
  "Urgent Care",
  "Veterinarian",
  "Vision Center",

  // Home Services & Contractors
  "Appliance Repair",
  "Carpenter",
  "Carpet Cleaning",
  "Cleaning Service",
  "Contractor",
  "Drywall Installation",
  "Electrician",
  "Fence Installation",
  "Flooring Installation",
  "Garage Door Service",
  "Handyman",
  "HVAC Service",
  "Interior Designer",
  "Kitchen & Bath Remodeling",
  "Landscaping Service",
  "Lawn Care Service",
  "Locksmith",
  "Moving Company",
  "Painting Service",
  "Pest Control",
  "Plumber",
  "Pool Service",
  "Pressure Washing",
  "Roofing Service",
  "Security System Installation",
  "Tree Service",
  "Window Cleaning",
  "Window Installation",

  // Automotive
  "Auto Body Shop",
  "Auto Detailing",
  "Auto Repair",
  "Brake Service",
  "Car Dealer",
  "Car Wash",
  "Oil Change Service",
  "Tire Shop",
  "Towing Service",
  "Transmission Repair",

  // Beauty & Personal Care
  "Barber Shop",
  "Beauty Salon",
  "Day Spa",
  "Hair Salon",
  "Massage Spa",
  "Nail Salon",
  "Pet Grooming",
  "Spa / Wellness Center",
  "Tanning Salon",
  "Tattoo Parlor",

  // Food & Beverage
  "Bakery",
  "Bar / Pub",
  "Brewery",
  "Café / Coffee Shop",
  "Catering",
  "Food Truck",
  "Pizzeria",
  "Restaurant",
  "Wine Shop",

  // Retail & Shopping
  "Appliance Store",
  "Convenience Store",
  "Florist",
  "Furniture Store",
  "Gift Shop",
  "Grocery Store",
  "Hardware Store",
  "Liquor Store",
  "Pet Store",

  // Fitness & Recreation
  "Dance Studio",
  "Fitness Center / Gym",
  "Golf Course",
  "Martial Arts School",
  "Music School",
  "Personal Trainer",
  "Yoga Studio",

  // Hospitality & Events
  "Bed & Breakfast",
  "Event Venue",
  "Hotel / Motel",
  "Wedding Planner",

  // Education & Childcare
  "Child Care Center",
  "Daycare",
  "Preschool",
  "Tutoring Service",

  // Technology & IT
  "Computer Repair",
  "IT Support",
  "Phone Repair",

  // Other Professional Services
  "Bank",
  "Credit Union",
  "Dry Cleaning / Laundry",
  "Photographer",
  "Printing Services",
  "Senior Care",
  "Sign Company",
  "Storage Facility",
  "Tailor / Alterations",
  "Travel Agency",

  // General
  "Other"
]

const priceRanges = [
  { value: "$", label: "$ - Budget friendly (Under $10)" },
  { value: "$$", label: "$$ - Moderate ($10-$25)" },
  { value: "$$$", label: "$$$ - Expensive ($25-$50)" },
  { value: "$$$$", label: "$$$$ - Very expensive ($50+)" }
]

export const BusinessDetailsSection: React.FC<BusinessDetailsSectionProps> = ({ formData, errors, onUpdate }) => {
  return (
    <div className="space-y-4">
      {/* Business Type and Price Range - Side by Side */}
      <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
        <div>
          <label className="block text-xs font-semibold text-gray-700 mb-1.5 uppercase tracking-wide">
            Business Type *
          </label>
          <select
            value={formData.businessType}
            onChange={(e) => onUpdate("businessType", e.target.value)}
            className={`w-full px-3 py-2 text-sm border rounded-lg focus:outline-none focus:ring-2 focus:ring-blue-500/20 focus:border-brand-500 transition-all duration-200 ${
              errors.businessType ? "border-red-300 focus:border-red-500" : "border-gray-300"
            }`}
          >
            <option value="">Select type</option>
            {businessTypes.map((type) => (
              <option key={type} value={type}>
                {type}
              </option>
            ))}
          </select>
          {errors.businessType && <p className="mt-1 text-xs text-red-600">{errors.businessType}</p>}
        </div>

        <div>
          <label className="block text-xs font-semibold text-gray-700 mb-1.5 uppercase tracking-wide">
            Price Range *
          </label>
          <select
            value={formData.priceRange}
            onChange={(e) => onUpdate("priceRange", e.target.value)}
            className={`w-full px-3 py-2 text-sm border rounded-lg focus:outline-none focus:ring-2 focus:ring-blue-500/20 focus:border-brand-500 transition-all duration-200 ${
              errors.priceRange ? "border-red-300 focus:border-red-500" : "border-gray-300"
            }`}
          >
            <option value="">Select price range</option>
            {priceRanges.map((range) => (
              <option key={range.value} value={range.value}>
                {range.label}
              </option>
            ))}
          </select>
          {errors.priceRange && <p className="mt-1 text-xs text-red-600">{errors.priceRange}</p>}
        </div>
      </div>

      <div>
        <label className="block text-xs font-semibold text-gray-700 mb-1.5 uppercase tracking-wide">
          Business Description *
        </label>
        <textarea
          value={formData.description}
          onChange={(e) => onUpdate("description", e.target.value)}
          rows={3}
          maxLength={500}
          className={`w-full px-3 py-2 text-sm border rounded-lg focus:outline-none focus:ring-2 focus:ring-blue-500/20 focus:border-brand-500 transition-all duration-200 resize-none ${
            errors.description ? "border-red-300 focus:border-red-500" : "border-gray-300"
          }`}
          placeholder="Describe your business and what makes it unique..."
        />
        <div className="flex justify-between mt-1">
          {errors.description && <p className="text-xs text-red-600">{errors.description}</p>}
          <p className="text-xs text-gray-500 ml-auto">{formData.description.length}/500</p>
        </div>
      </div>
    </div>
  )
}
