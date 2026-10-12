"use client"

import { useState, useRef, useEffect } from "react"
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
      {label && <label className="block text-sm font-semibold text-gray-800 mb-1">{label}</label>}

      <div className="relative">
        <div className="relative">
          <input
            ref={inputRef}
            type="text"
            value={searchTerm}
            onChange={(e) => setSearchTerm(e.target.value)}
            onFocus={() => setIsOpen(true)}
            onClick={handleInputClick}
            placeholder={placeholder}
            className="flex h-10 w-full rounded-lg border-2 border-gray-200 bg-white pl-20 pr-10 py-2 text-sm 
                     placeholder:text-gray-500 focus:outline-none focus:ring-4 focus:ring-blue-500/20 
                     focus:border-brand-500 transition-all duration-300 hover:border-gray-300"
          />
          {/* <Search className="absolute left-3 top-1/2 transform -translate-y-1/2 h-4 w-4 text-gray-400" /> */}
          <button
            type="button"
            onClick={handleChevronClick}
            className="absolute right-3 top-1/2 transform -translate-y-1/2 p-1 hover:bg-gray-100 rounded transition-colors duration-200"
          >
            <ChevronDown
              className={`h-4 w-4 text-gray-400 transition-transform duration-200 ${isOpen ? "rotate-180" : ""}`}
            />
          </button>
        </div>

        {/* Dropdown with fixed positioning */}
        {isOpen && (
          <div
            ref={dropdownRef}
            className="absolute z-[100] w-auto mt-1 bg-white border-2 border-gray-200 rounded-lg shadow-xl max-h-40 overflow-y-auto"
            style={{
              boxShadow: "0 10px 25px -5px rgba(0, 0, 0, 0.1), 0 10px 10px -5px rgba(0, 0, 0, 0.04)",
            }}
          >
            {filteredOptions.length > 0 ? (
              <>
                {searchTerm.trim() === "" && (
                  <div className="px-4 py-2 bg-gray-50 border-b border-gray-100">
                    <p className="text-xs text-gray-600 font-medium">{sprintf(_x('Available items (%s)', '%s: filtered options count', 'digispot-ai'), filteredOptions.length)}</p>
                  </div>
                )}
                {filteredOptions.map((option) => (
                  <button
                    key={option.id}
                    onClick={() => handleSelect(option)}
                    className="w-full px-4 py-3 text-left hover:bg-blue-50 focus:bg-blue-50 focus:outline-none transition-colors duration-200 border-b border-gray-50 last:border-b-0 group"
                  >
                    <div className="flex items-center justify-between">
                      <div className="flex-1">
                        <div className="text-sm font-medium text-gray-900 group-hover:text-brand-900">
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

      {description && <p className="mt-1 text-xs text-gray-600 leading-relaxed">{description}</p>}

      {/* Selected Items Display - Separate container to avoid affecting dropdown */}
      {selectedItems.length > 0 && (
        <div className="mt-4">
          <div className="flex items-center justify-between mb-2">
            <h4 className="text-sm font-semibold text-gray-800">{sprintf(_x('Selected Items (%s)', '%s: selected items count', 'digispot-ai'), selectedItems.length)}</h4>
            <button
              onClick={() => onSelectionChange([])}
              className="text-xs text-red-600 hover:text-red-800 font-medium transition-colors duration-200"
            >
              {__('Clear All', 'digispot-ai')}
            </button>
          </div>
          <div className="flex flex-wrap gap-2 max-h-40 overflow-y-auto">
            {selectedItems.map((item) => (
              <div
                key={item.id}
                className="inline-flex items-center p-2 bg-gradient-to-r from-red-50 to-red-100 border border-red-200 rounded-lg group hover:shadow-md transition-all duration-300"
              >
                <div className="text-sm font-medium text-red-800 whitespace-nowrap">{item.title}</div>
                <button
                  onClick={() => handleRemove(item.id)}
                  className="ml-2 p-1 text-red-600 hover:text-red-800 hover:bg-red-200 rounded-full transition-all duration-200 group-hover:scale-110"
                  title={__('Remove from exclusion list', 'digispot-ai')}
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
