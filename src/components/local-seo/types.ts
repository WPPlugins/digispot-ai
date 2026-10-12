export interface BusinessHours {
  monday: string
  tuesday: string
  wednesday: string
  thursday: string
  friday: string
  saturday: string
  sunday: string
}

export interface PhoneNumber {
  id: string
  number: string
  type: "primary" | "secondary" | "fax"
}

export interface LocalSEOFormData {
  id?: number
  businessName: string
  streetAddress: string
  city: string
  stateProvince: string
  country: string
  postalCode: string
  latitude: string
  longitude: string
  phoneNumbers: PhoneNumber[]
  websiteUrl: string
  email: string
  businessType: string
  description: string
  priceRange: string
  businessHours: BusinessHours
  googleBusinessProfileUrl?: string
  googleMapsUrl?: string
  googlePlaceId?: string
  /** storefront = customers visit; service_area = you go to them (address kept private); online = no premises */
  serviceMode?: ServiceMode
  areasServed?: string[]
  services?: string[]
  audience?: string
}

export type ServiceMode = "storefront" | "service_area" | "online"

/** One business type from the server's list (value = stored key, schemaType = schema.org type). */
export interface BusinessTypeOption {
  value: string
  label: string
  group: string
  groupLabel: string
  schemaType: string
}

/** A value found on the site by GET /local-seo/detect, with where it came from. */
export interface DetectedField<T = unknown> {
  value: T
  source: string
}

export interface DetectedBusiness {
  fields: Partial<{
    businessName: DetectedField<string>
    businessType: DetectedField<string>
    streetAddress: DetectedField<string>
    city: DetectedField<string>
    stateProvince: DetectedField<string>
    postalCode: DetectedField<string>
    country: DetectedField<string>
    phone: DetectedField<string>
    email: DetectedField<string>
    description: DetectedField<string>
    websiteUrl: DetectedField<string>
    priceRange: DetectedField<string>
    googleMapsUrl: DetectedField<string>
    coordinates: DetectedField<{ latitude: number; longitude: number }>
    areasServed: DetectedField<string[]>
  }>
  sources: string[]
}

export interface FieldStatus {
  status: "google-maps" | "manual-required" | "user-provided"
  label: string
  color: string
  icon: string
}

export interface FormErrors {
  [key: string]: string
}

export interface URLFetchData {
  url: string
  isLoading: boolean
  error: string | null
}

export interface AppState {
  currentStep: "url-fetch" | "form-entry"
  urlFetchData: URLFetchData
}
