"use client"

import type React from "react"
import { forwardRef, useId } from "react"
import { useTooltipContent } from "../../hooks/use-tooltip-content"
import { __ } from '@wordpress/i18n';

interface InputProps extends React.InputHTMLAttributes<HTMLInputElement> {
  label?: string
  description?: string
  error?: string
  showRecommended?: boolean
}

const Input = forwardRef<HTMLInputElement, InputProps>(
  ({
    className,
    type = "text",
    label,
    description,
    error,
    id,
    showRecommended = false,
    "aria-describedby": ariaDescribedBy,
    "aria-invalid": ariaInvalid,
    ...props
  }, ref) => {
    const generatedId = useId()
    const inputId = id || generatedId
    const helperId = `${inputId}-description`
    const errorId = `${inputId}-error`
    const { getInputContent } = useTooltipContent()
    const inputContent = showRecommended && id ? getInputContent(id) : null

    return (
      <div className="w-full">
        {label && <label htmlFor={inputId} className="mb-1 block text-sm font-medium text-gray-800">{label}</label>}

        {inputContent && (
          <div className="mb-2 rounded-md border border-gray-200 bg-gray-50 p-2">
            <p className="mb-0.5 text-xs font-semibold text-gray-700">{__('Recommended', 'digispot-ai')}</p>
            <p className="text-xs text-gray-500">{inputContent.recommendedText}</p>
          </div>
        )}

        <input
          type={type}
          id={inputId}
          className={`
            flex h-10 w-full rounded-md border border-gray-300 bg-white px-3 py-2 text-sm text-gray-900
            placeholder:text-gray-500 focus:outline-none focus:ring-2 focus:ring-brand-500/20
            focus:border-brand-500 disabled:cursor-not-allowed disabled:opacity-50
            transition-colors duration-150 hover:border-gray-400
            ${error ? "border-red-600 focus:border-red-600 focus:ring-red-600/20" : ""}
            ${className}
          `}
          aria-invalid={error ? true : ariaInvalid}
          aria-describedby={[
            ariaDescribedBy,
            error ? errorId : description ? helperId : undefined,
          ].filter(Boolean).join(' ') || undefined}
          ref={ref}
          {...props}
        />
        {description && !error && <p id={helperId} className="mt-1 text-xs leading-relaxed text-gray-600">{description}</p>}
        {error && <p id={errorId} className="mt-1 text-xs leading-relaxed text-red-700">{error}</p>}
      </div>
    )
  },
)
Input.displayName = "Input"

export { Input }
