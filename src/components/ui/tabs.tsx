"use client"

import * as React from "react"

import { cn } from "../../lib/utils"

/*
 * Navigation levels, one look per level across the plugin:
 *  1. Header: the main sections.
 *  2. Section tabs (SectionShell): underlined tabs on a full-width rule.
 *  3. View tabs inside a page (Keywords views, Google views, Redirects): viewTabListClass / viewTabClass.
 *  4. Small filters and toggles (1/2/3 words, 7/28/90 days, Mobile/Desktop): filterTabListClass /
 *     filterTabClass, which TabsList / TabsTrigger below also use.
 */
export const viewTabListClass = 'inline-flex max-w-full flex-wrap items-center gap-1 rounded-lg border border-gray-200 bg-gray-100 p-1'
export function viewTabClass(active: boolean): string {
  return cn(
    'inline-flex items-center gap-1.5 whitespace-nowrap rounded-md px-3 py-1.5 text-sm font-medium transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500/40',
    active ? 'bg-white text-gray-900 shadow-sm ring-1 ring-gray-200' : 'text-gray-600 hover:bg-white/60 hover:text-gray-900'
  )
}
export const filterTabListClass = 'inline-flex items-center gap-0.5 rounded-md border border-gray-200 bg-gray-100 p-0.5'
export function filterTabClass(active: boolean): string {
  return cn(
    'inline-flex items-center gap-1 whitespace-nowrap rounded px-2.5 py-1 text-xs font-medium transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500/40',
    active ? 'bg-white text-gray-900 shadow-sm' : 'text-gray-600 hover:text-gray-900'
  )
}

// Context for managing tab state
interface TabsContextValue {
  value?: string
  onValueChange?: (value: string) => void
  id: string
}

const TabsContext = React.createContext<TabsContextValue | null>(null)

const useTabsContext = () => {
  const context = React.useContext(TabsContext)
  if (!context) {
    // eslint-disable-next-line digispot-i18n/no-untranslated -- developer error, never shown
    throw new Error('Tabs components must be used within a Tabs component')
  }
  return context
}

// Root Tabs component
interface TabsProps {
  value?: string
  defaultValue?: string
  onValueChange?: (value: string) => void
  children: React.ReactNode
  className?: string
  [key: string]: any
}

const Tabs = React.forwardRef<HTMLDivElement, TabsProps>(
  ({ value, defaultValue, onValueChange, children, className, ...props }, ref) => {
    const [internalValue, setInternalValue] = React.useState(defaultValue || '')
    const id = React.useId()
    const isControlled = value !== undefined
    const currentValue = isControlled ? value : internalValue

    const handleValueChange = React.useCallback((newValue: string) => {
      if (!isControlled) {
        setInternalValue(newValue)
      }
      onValueChange?.(newValue)
    }, [isControlled, onValueChange])

    const contextValue = React.useMemo(() => ({
      value: currentValue,
      onValueChange: handleValueChange,
      id,
    }), [currentValue, handleValueChange, id])

    return (
      <TabsContext.Provider value={contextValue}>
        <div ref={ref} className={className} {...props}>
          {children}
        </div>
      </TabsContext.Provider>
    )
  }
)
Tabs.displayName = "Tabs"

// List component
interface TabsListProps {
  children: React.ReactNode
  className?: string
  [key: string]: any
}

const TabsList = React.forwardRef<HTMLDivElement, TabsListProps>(
  ({ className, children, ...props }, ref) => (
    <div
      ref={ref}
      role="tablist"
      className={cn(
        // Compact WP-native segmented control: a subtle inset track holding pills.
        filterTabListClass,
        className
      )}
      {...props}
    >
      {children}
    </div>
  )
)
TabsList.displayName = "TabsList"

// Trigger component
interface TabsTriggerProps {
  value: string
  children: React.ReactNode
  className?: string
  disabled?: boolean
  [key: string]: any
}

const TabsTrigger = React.forwardRef<HTMLButtonElement, TabsTriggerProps>(
  ({ className, value, children, disabled, ...props }, ref) => {
    const { value: selectedValue, onValueChange, id } = useTabsContext()
    const isActive = selectedValue === value
    const safeValue = encodeURIComponent(value)

    const handleClick = () => {
      if (!disabled && onValueChange) {
        onValueChange(value)
      }
    }

    const handleKeyDown = (event: React.KeyboardEvent) => {
      const tabs = Array.from(
        event.currentTarget.closest('[role="tablist"]')?.querySelectorAll<HTMLButtonElement>('[role="tab"]:not(:disabled)') ?? [],
      )
      const currentIndex = tabs.indexOf(event.currentTarget as HTMLButtonElement)
      let nextIndex = currentIndex
      if (event.key === 'ArrowRight' || event.key === 'ArrowDown') {
        nextIndex = (currentIndex + 1) % tabs.length
      } else if (event.key === 'ArrowLeft' || event.key === 'ArrowUp') {
        nextIndex = (currentIndex - 1 + tabs.length) % tabs.length
      } else if (event.key === 'Home') {
        nextIndex = 0
      } else if (event.key === 'End') {
        nextIndex = tabs.length - 1
      } else {
        return
      }

      if (tabs.length > 0) {
        event.preventDefault()
        tabs[nextIndex]?.focus()
        tabs[nextIndex]?.click()
      }
    }

    return (
      <button
        ref={ref}
        id={`${id}-tab-${safeValue}`}
        role="tab"
        aria-selected={isActive}
        aria-controls={`${id}-panel-${safeValue}`}
        data-state={isActive ? 'active' : 'inactive'}
        tabIndex={isActive ? 0 : -1}
        disabled={disabled}
        onClick={handleClick}
        onKeyDown={handleKeyDown}
        className={cn(
          filterTabClass(isActive),
          "justify-center disabled:pointer-events-none disabled:opacity-50",
          className
        )}
        {...props}
      >
        {children}
      </button>
    )
  }
)
TabsTrigger.displayName = "TabsTrigger"

// Content component
interface TabsContentProps {
  value: string
  children: React.ReactNode
  className?: string
  forceMount?: boolean
  [key: string]: any
}

const TabsContent = React.forwardRef<HTMLDivElement, TabsContentProps>(
  ({ className, value, children, forceMount, ...props }, ref) => {
    const { value: selectedValue, id } = useTabsContext()
    const isActive = selectedValue === value
    const safeValue = encodeURIComponent(value)

    if (!forceMount && !isActive) {
      return null
    }

    return (
      <div
        ref={ref}
        id={`${id}-panel-${safeValue}`}
        role="tabpanel"
        aria-labelledby={`${id}-tab-${safeValue}`}
        data-state={isActive ? 'active' : 'inactive'}
        hidden={!isActive}
        tabIndex={0}
        className={cn(
          "mt-3 focus-visible:outline-none",
          className
        )}
        {...props}
      >
        {children}
      </div>
    )
  }
)
TabsContent.displayName = "TabsContent"

export { Tabs, TabsList, TabsTrigger, TabsContent }
