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
    <div className="group flex items-start justify-between py-2 px-1 hover:bg-gray-50/50 rounded-lg transition-all duration-300">
      <div className="flex-1 pr-3">
        <div className="flex items-center space-x-2">
          <label
            id={`${id}-label`}
            htmlFor={id}
            className={`block text-sm font-semibold ${disabled ? "text-gray-400" : "text-gray-800"} cursor-pointer group-hover:text-gray-900 transition-colors duration-200`}
          >
            {label}
          </label>
          {tooltipContent && (
            <Tooltip content={tooltipContent as any} isOpen={tooltipOpen} onClose={() => setTooltipOpen(false)}>
              <button
                type="button"
                onClick={() => setTooltipOpen(!tooltipOpen)}
                className="inline-flex items-center px-2 py-1 text-xs font-medium text-blue-600 hover:text-blue-800 hover:bg-blue-50 rounded-md transition-all duration-200 border border-blue-200 hover:border-blue-300"
              >
                <HelpCircle className="h-3 w-3 mr-1" />
                {__('Learn More', 'digispot-ai')}
              </button>
            </Tooltip>
          )}
        </div>
        {description && (
          <p
            className={`mt-0.5 text-xs leading-relaxed ${disabled ? "text-gray-300" : "text-gray-600"} group-hover:text-gray-700 transition-colors duration-200`}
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
            transition-all duration-300 ease-in-out focus:outline-none focus:ring-4 focus:ring-emerald-500/20 focus:ring-offset-2
            transform hover:scale-105 active:scale-95
            ${disabled ? "opacity-50 cursor-not-allowed" : ""}
            ${
              currentChecked
                ? "bg-gradient-to-r from-emerald-500 to-emerald-600 shadow-lg shadow-emerald-500/25"
                : "bg-gradient-to-r from-gray-200 to-gray-300 hover:from-gray-300 hover:to-gray-400"
            }
          `}
        >
          <span
            className={`
              pointer-events-none inline-block h-5 w-5 transform rounded-full shadow-lg ring-0 
              transition-all duration-300 ease-in-out
              ${currentChecked ? "translate-x-5 bg-white shadow-emerald-200" : "translate-x-0 bg-white"}
            `}
          >
            <span
              className={`
              absolute inset-0 flex items-center justify-center transition-opacity duration-200
              ${currentChecked ? "opacity-100" : "opacity-0"}
            `}
            >
              <svg className="h-3 w-3 text-emerald-600" fill="currentColor" viewBox="0 0 12 12">
                <path d="M3.707 5.293a1 1 0 00-1.414 1.414l1.414-1.414zM5 8l-.707.707a1 1 0 001.414 0L5 8zm4.707-3.293a1 1 0 00-1.414-1.414l1.414 1.414zm-7.414 2l2 2 4-4-1.414-1.414L5 6.586 3.707 5.293z" />
              </svg>
            </span>
          </span>
        </button>
      </div>
    </div>
  )
}
