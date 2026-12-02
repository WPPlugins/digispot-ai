"use client"

import { useState, useEffect } from "react"
import { HelpCircle } from "lucide-react"
import { Tooltip } from "./tooltip"
import { useTooltipContent } from "../../hooks/use-tooltip-content"
import { __ } from '@wordpress/i18n';

interface ToggleSwitchProps {
  id: string
  label: string
  description?: string
  defaultChecked?: boolean
  checked?: boolean
  onChange?: (checked: boolean) => void
  disabled?: boolean
}

export function ToggleSwitch({
  id,
  label,
  description,
  defaultChecked = false,
  checked,
  onChange,
  disabled = false,
}: ToggleSwitchProps) {
  const isControlled = checked !== undefined
  const [internalChecked, setInternalChecked] = useState(defaultChecked)
  const [tooltipOpen, setTooltipOpen] = useState(false)
  const { getToggleContent } = useTooltipContent()

  useEffect(() => {
    if (isControlled && checked !== internalChecked) {
      setInternalChecked(checked)
    }
  }, [checked, isControlled, internalChecked])

  const currentChecked = isControlled ? checked : internalChecked

  const handleToggle = () => {
    if (disabled) return
    const newChecked = !currentChecked
    
    if (!isControlled) {
      setInternalChecked(newChecked)
    }
    
    onChange?.(newChecked)
  }

  const tooltipContent = getToggleContent(id)

  return (
    <div className="group flex items-start justify-between rounded-md px-1 py-2 transition-colors duration-150 hover:bg-gray-50/70">
      <div className="flex-1 pr-3">
        <div className="flex items-center space-x-2">
          <label
            id={`${id}-label`}
            htmlFor={id}
          className={`block cursor-pointer text-sm font-medium ${disabled ? "text-gray-500" : "text-gray-800"} group-hover:text-gray-900 transition-colors duration-150`}
          >
            {label}
          </label>
          {tooltipContent && (
            <Tooltip content={tooltipContent as any} isOpen={tooltipOpen} onClose={() => setTooltipOpen(false)}>
              <button
                type="button"
                onClick={() => setTooltipOpen(!tooltipOpen)}
                className="inline-flex items-center rounded-md border border-gray-300 px-2 py-1 text-xs font-medium text-gray-700 transition-colors hover:border-gray-400 hover:bg-gray-50 hover:text-gray-900 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500/40"
              >
                <HelpCircle className="h-3 w-3 mr-1" />
                {__('Learn More', 'digispot-ai')}
              </button>
            </Tooltip>
          )}
        </div>
        {description && (
          <p
            className={`mt-0.5 text-xs leading-relaxed ${disabled ? "text-gray-500" : "text-gray-600"} transition-colors duration-150 group-hover:text-gray-700`}
          >
            {description}
          </p>
        )}
      </div>
      <div className="flex items-center">
        <button
          type="button"
          id={id}
          role="switch"
          aria-checked={currentChecked}
          aria-labelledby={`${id}-label`}
          disabled={disabled}
          onClick={handleToggle}
          className={`
            relative inline-flex h-6 w-11 flex-shrink-0 cursor-pointer rounded-full border-2 border-transparent 
            transition-colors duration-150 ease-in-out focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 focus-visible:ring-offset-2
            ${disabled ? "opacity-50 cursor-not-allowed" : ""}
            ${
              currentChecked
                ? "bg-brand-600"
                : "bg-gray-300 hover:bg-gray-400"
            }
          `}
        >
          <span
            className={`
              pointer-events-none inline-block h-5 w-5 transform rounded-full bg-white shadow-sm ring-0
              transition-transform duration-150 ease-in-out
              ${currentChecked ? "translate-x-5" : "translate-x-0"}
            `}
          >
            <span
              className={`
              absolute inset-0 flex items-center justify-center transition-opacity duration-200
              ${currentChecked ? "opacity-100" : "opacity-0"}
            `}
            >
              <svg className="h-3 w-3 text-brand-600" fill="currentColor" viewBox="0 0 12 12">
                <path d="M3.707 5.293a1 1 0 00-1.414 1.414l1.414-1.414zM5 8l-.707.707a1 1 0 001.414 0L5 8zm4.707-3.293a1 1 0 00-1.414-1.414l1.414 1.414zm-7.414 2l2 2 4-4-1.414-1.414L5 6.586 3.707 5.293z" />
              </svg>
            </span>
          </span>
        </button>
      </div>
    </div>
  )
}
