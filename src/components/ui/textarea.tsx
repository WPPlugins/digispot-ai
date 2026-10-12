"use client"

import type React from "react"
import { forwardRef } from "react"
import { useTooltipContent } from "../../hooks/use-tooltip-content"
import { __ } from '@wordpress/i18n';

interface TextareaProps extends React.TextareaHTMLAttributes<HTMLTextAreaElement> {
  label?: string
  description?: string
  error?: string
  showRecommended?: boolean
}

const Textarea = forwardRef<HTMLTextAreaElement, TextareaProps>(
  ({ className, label, description, error, id, showRecommended = false, ...props }, ref) => {
    const { getInputContent } = useTooltipContent()
    const inputContent = showRecommended && id ? getInputContent(id) : null

    return (
      <div className="w-full">
        {label && <label className="block text-sm font-semibold text-gray-800 mb-1">{label}</label>}

        {inputContent && (
          <div className="mb-2 rounded-md border border-gray-200 bg-gray-50 p-2">
            <p className="mb-0.5 text-xs font-semibold text-gray-700">{__('Recommended', 'digispot-ai')}</p>
            <p className="text-xs text-gray-500">{inputContent.recommendedText}</p>
          </div>
        )}

        <textarea
          id={id}
          className={`
            flex min-h-[80px] w-full rounded-lg border-2 border-gray-200 bg-white px-3 py-2 text-sm 
            placeholder:text-gray-500 focus:outline-none focus:ring-4 focus:ring-blue-500/20 
            focus:border-brand-500 disabled:cursor-not-allowed disabled:opacity-50
            transition-all duration-300 hover:border-gray-300
            ${error ? "border-red-500 focus:border-red-500 focus:ring-red-500/20" : ""}
            ${className}
          `}
          ref={ref}
          {...props}
        />
        {description && !error && <p className="mt-1 text-xs text-gray-600 leading-relaxed">{description}</p>}
        {error && <p className="mt-1 text-xs text-red-600 leading-relaxed">{error}</p>}
      </div>
    )
  },
)
Textarea.displayName = "Textarea"

export { Textarea } 