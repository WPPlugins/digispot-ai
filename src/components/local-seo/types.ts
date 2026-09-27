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
