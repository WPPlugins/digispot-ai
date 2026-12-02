import type React from 'react'
import { Search, X } from 'lucide-react'
import { cn } from '../../lib/utils'
import { __ } from '@wordpress/i18n';

export interface SearchInputProps
  extends Omit<React.InputHTMLAttributes<HTMLInputElement>, 'type' | 'onChange' | 'value' | 'size'> {
  value: string
  onChange: (value: string) => void
  onClear?: () => void
  /** Extra classes on the wrapping relative container */
  containerClassName?: string
  /** Show clear (X) when value is non-empty. Default true. */
  clearable?: boolean
}

/**
 * Search field with a leading icon.
 *
 * Uses `.digispot-search-input` so padding beats WordPress admin forms.css
 * (`input { padding: 0 8px }`), which otherwise overlaps the icon and text.
 */
export function SearchInput({
  value,
  onChange,
  onClear,
  placeholder = 'Search…',
  className,
  containerClassName,
  clearable = true,
  disabled,
  ...rest
}: SearchInputProps) {
  const showClear = clearable && !!value && !disabled

  const handleClear = () => {
    if (onClear) onClear()
    else onChange('')
  }

  return (
    <div className={cn('relative', containerClassName)}>
      <Search
        size={14}
        className="pointer-events-none absolute left-3 top-1/2 z-[1] -translate-y-1/2 text-gray-400"
        aria-hidden
      />
      <input
        type="search"
        value={value}
        disabled={disabled}
        placeholder={placeholder}
        onChange={(e) => onChange(e.target.value)}
        className={cn(
          'digispot-search-input h-10 w-full rounded-md border border-gray-300 bg-white py-2 text-sm text-gray-800 placeholder:text-gray-500 transition-colors duration-150 focus:border-brand-500 focus:outline-none focus:ring-2 focus:ring-brand-500/20 disabled:cursor-not-allowed disabled:opacity-50',
          showClear && 'digispot-search-input--clearable',
          className
        )}
        {...rest}
      />
      {showClear && (
        <button
          type="button"
          onClick={handleClear}
          aria-label={__('Clear search', 'digispot-ai')}
          className="absolute right-2.5 top-1/2 z-[1] -translate-y-1/2 rounded p-0.5 text-gray-400 hover:text-gray-600"
        >
          <X size={13} />
        </button>
      )}
    </div>
  )
}
