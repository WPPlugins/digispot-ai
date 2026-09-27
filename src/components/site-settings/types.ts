import type React from "react"

export interface CustomSocialPlatform {
  id: string
  name: string
  url: string
}

export interface PhoneNumber {
  id: string
  number: string
  type: "primary" | "secondary" | "fax" | "customer service" | "sales" | "support" | "emergency" | "mobile" | "landline"
}

export interface BusinessHours {
  monday: string
  tuesday: string
  wednesday: string
  thursday: string
  friday: string
  saturday: string
  sunday: string
}

export interface SchemaData {
  organization_name: string
  organization_type: string
  description: string
  logo: string
  business_type: string
  price_range: string
  industry: Array<{ id: string; title: string; }>
  phone_numbers: PhoneNumber[]
  email: string
  business_hours: BusinessHours
  address_street: string
  address_city: string
  address_state: string
  address_postal_code: string
  address_country: string
  address_latitude: string
  address_longitude: string
  founding_date: string
  founder: string
}

export interface MediaFile {
  id?: number
  url: string
  alt?: string
  width?: number
  height?: number
  filename?: string
  title?: string
}

export type SchemaSource = 'form' | 'imported'

export interface FormData {
  site_title: string
  meta_description: string
  site_logo: string
  site_logo_width?: number
  site_logo_height?: number
  site_url: string
  favicon_logo: string
  facebook_url: string
  twitter_url: string
  linkedin_url: string
  instagram_url: string
  youtube_url: string
  crunchbase_url: string
  custom_social_platforms: CustomSocialPlatform[]
  schema_data: SchemaData
  schema_source: SchemaSource
  schema_raw_json: string
  basic_info_submitted: boolean
  social_media_submitted: boolean
  schema_submitted: boolean
}

export interface SidebarItem {
  id: string
  label: string
  icon: React.ComponentType<{ className?: string }>
  badge?: string
}

export interface SiteSettingsProps {
  formData: FormData
  onInputChange: (key: string, value: string) => void
  onFileUpload: (key: string) => void
}
