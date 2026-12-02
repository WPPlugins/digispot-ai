"use client"

import { useState, useRef, useEffect, useId, type KeyboardEvent } from "react"
import { X, ChevronDown } from "lucide-react"
import { __, _x, sprintf } from '@wordpress/i18n';

interface SearchSelectProps {
  label?: string
  description?: string
  placeholder?: string
  options: Array<{ id: string; title: string; }>
  selectedItems: Array<{ id: string; title: string; }>
  onSelectionChange: (items: Array<{ id: string; title: string; }>) => void
}

export function SearchSelect({
  label,
  description,
  placeholder = "Search...",
  options,
  selectedItems,
  onSelectionChange,
}: SearchSelectProps) {
  const generatedId = useId()
  const inputId = `search-select-${generatedId}`
  const descriptionId = `${inputId}-description`
  const optionsId = `${inputId}-options`
  const [isOpen, setIsOpen] = useState(false)
  const [searchTerm, setSearchTerm] = useState("")
  const [filteredOptions, setFilteredOptions] = useState(options)
  const dropdownRef = useRef<HTMLDivElement>(null)
  const inputRef = useRef<HTMLInputElement>(null)
  const containerRef = useRef<HTMLDivElement>(null)

  useEffect(() => {
    // Show all options when search is empty, otherwise filter
    const filtered =
      searchTerm.trim() === ""
        ? options.filter((option) => !selectedItems.some((selected) => selected.id === option.id))
        : options.filter(
            (option) =>
              option.title.toLowerCase().includes(searchTerm.toLowerCase()) &&
              !selectedItems.some((selected) => selected.id === option.id),
          )
    setFilteredOptions(filtered)
  }, [searchTerm, options, selectedItems])

  useEffect(() => {
    const handleClickOutside = (event: MouseEvent) => {
      if (containerRef.current && !containerRef.current.contains(event.target as Node)) {
        setIsOpen(false)
      }
    }

    document.addEventListener("mousedown", handleClickOutside)
    return () => document.removeEventListener("mousedown", handleClickOutside)
  }, [])

  const handleSelect = (option: { id: string; title: string; }) => {
    const newSelection = [...selectedItems, option]
    onSelectionChange(newSelection)
    setSearchTerm("")
    // Keep dropdown open for multiple selections
    inputRef.current?.focus()
  }

  const handleInputKeyDown = (event: KeyboardEvent<HTMLInputElement>) => {
    if (event.key === 'Escape' && isOpen) {
      event.preventDefault()
      setIsOpen(false)
    } else if (event.key === 'Enter' && isOpen && filteredOptions[0]) {
      event.preventDefault()
      handleSelect(filteredOptions[0])
    }
  }

  const handleRemove = (optionId: string) => {
    const newSelection = selectedItems.filter((item) => item.id !== optionId)
    onSelectionChange(newSelection)
  }

  const handleInputClick = () => {
    setIsOpen(true)
  }

  const handleChevronClick = () => {
    setIsOpen(!isOpen)
    if (!isOpen) {
      inputRef.current?.focus()
    }
  }

  return (
    <div className="w-full" ref={containerRef}>
      {label && <label htmlFor={inputId} className="mb-1 block text-sm font-medium text-gray-800">{label}</label>}

      <div className="relative">
        <div className="relative">
          <input
            ref={inputRef}
            id={inputId}
            type="text"
            value={searchTerm}
            onChange={(e) => setSearchTerm(e.target.value)}
            onFocus={() => setIsOpen(true)}
            onClick={handleInputClick}
            onKeyDown={handleInputKeyDown}
            placeholder={placeholder}
            aria-describedby={description ? descriptionId : undefined}
            aria-expanded={isOpen}
            aria-controls={optionsId}
            className="h-10 w-full rounded-md border border-gray-300 bg-white py-2 pl-3 pr-10 text-sm text-gray-900 placeholder:text-gray-500 transition-colors duration-150 hover:border-gray-400 focus:border-brand-500 focus:outline-none focus:ring-2 focus:ring-brand-500/20"
          />
          <button
            type="button"
            onClick={handleChevronClick}
            aria-label={isOpen ? __('Hide options', 'digispot-ai') : __('Show options', 'digispot-ai')}
            aria-expanded={isOpen}
            aria-controls={optionsId}
            className="absolute right-2 top-1/2 -translate-y-1/2 rounded p-1 text-gray-500 hover:bg-gray-100 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500/40"
          >
            <ChevronDown
              className={`h-4 w-4 text-gray-400 transition-transform duration-200 ${isOpen ? "rotate-180" : ""}`}
            />
          </button>
        </div>

        {/* Dropdown with fixed positioning */}
        {isOpen && (
          <div
            id={optionsId}
            ref={dropdownRef}
            className="absolute z-[100] mt-1 max-h-60 w-full overflow-y-auto rounded-md border border-gray-200 bg-white shadow-md"
          >
            {filteredOptions.length > 0 ? (
              <>
                {searchTerm.trim() === "" && (
                  <div className="border-b border-gray-100 bg-gray-50 px-3 py-2">
                    <p className="text-xs text-gray-600 font-medium">{sprintf(_x('Available items (%s)', '%s: filtered options count', 'digispot-ai'), filteredOptions.length)}</p>
                  </div>
                )}
                {filteredOptions.map((option) => (
                  <button
                    key={option.id}
                    type="button"
                    onClick={() => handleSelect(option)}
                    className="group w-full border-b border-gray-100 px-3 py-2.5 text-left transition-colors last:border-b-0 hover:bg-blue-50 focus-visible:bg-blue-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-brand-500"
                  >
                    <div className="flex items-center justify-between">
                      <div className="min-w-0 flex-1">
                        <div className="break-words text-sm font-medium text-gray-900 group-hover:text-brand-900">
                          {option.title}
                        </div>
                      </div>
                      <div className="ml-2 opacity-0 group-hover:opacity-100 transition-opacity duration-200">
                        <div className="w-2 h-2 bg-blue-500 rounded-full"></div>
                      </div>
                    </div>
                  </button>
                ))}
              </>
            ) : (
              <div className="p-4">
                <p className="text-sm text-gray-500 text-center">
                  {searchTerm.trim() === "" ? __('All items are already selected', 'digispot-ai') : sprintf(_x('No results found for "%s"', '%s: search term', 'digispot-ai'), searchTerm)}
                </p>
              </div>
            )}
          </div>
        )}
      </div>

      {description && <p id={descriptionId} className="mt-1 text-xs leading-relaxed text-gray-600">{description}</p>}

      {/* Selected Items Display - Separate container to avoid affecting dropdown */}
      {selectedItems.length > 0 && (
        <div className="mt-4">
          <div className="flex items-center justify-between mb-2">
            <h4 className="text-sm font-semibold text-gray-800">{sprintf(_x('Selected Items (%s)', '%s: selected items count', 'digispot-ai'), selectedItems.length)}</h4>
            <button
              type="button"
              onClick={() => onSelectionChange([])}
              className="text-xs font-medium text-red-700 transition-colors hover:text-red-800 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-red-600/40"
            >
              {__('Clear All', 'digispot-ai')}
            </button>
          </div>
          <div className="flex flex-wrap gap-2 max-h-40 overflow-y-auto">
            {selectedItems.map((item) => (
              <div
                key={item.id}
                className="inline-flex max-w-full min-w-0 items-center rounded-md border border-red-200 bg-red-50 p-2 transition-colors duration-150"
              >
                <div className="min-w-0 break-words text-sm font-medium text-red-800">{item.title}</div>
                <button
                  type="button"
                  onClick={() => handleRemove(item.id)}
                  className="ml-2 rounded-full p-1 text-red-700 transition-colors hover:bg-red-100 hover:text-red-800 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-red-600/40"
                  title={__('Remove from exclusion list', 'digispot-ai')}
                  aria-label={sprintf(_x('Remove %s', '%s: selected item', 'digispot-ai'), item.title)}
                >
                  <X className="h-3 w-3" />
                </button>
              </div>
            ))}
          </div>
        </div>
      )}
    </div>
  )
}
