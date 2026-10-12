import * as React from 'react';
import * as SelectPrimitive from '@radix-ui/react-select';
import { Check, ChevronDown } from 'lucide-react';
import { cn } from '../../lib/utils';

export interface AppSelectOption {
  value: string;
  label: React.ReactNode;
  /** Second line under the label in the open list (not shown in the closed field). */
  hint?: React.ReactNode;
  disabled?: boolean;
  /** Heading shown above a run of options that share it. */
  group?: string;
}

export interface AppSelectProps {
  value: string;
  onChange: (value: string) => void;
  options: AppSelectOption[];
  placeholder?: string;
  disabled?: boolean;
  size?: 'sm' | 'md';
  className?: string;
  /** Classes for the open list, e.g. a wider min-width. */
  contentClassName?: string;
  id?: string;
  'aria-label'?: string;
  'aria-labelledby'?: string;
}

// Radix reserves "" for "no selection"; real empty-string options map to this.
const EMPTY = '__digispot_empty__';
const toItem = (v: string) => (v === '' ? EMPTY : v);
const fromItem = (v: string) => (v === EMPTY ? '' : v);

/** The plugin's dropdown: replaces native <select> with a styled, keyboard-accessible list. */
export function AppSelect({
  value,
  onChange,
  options,
  placeholder,
  disabled,
  size = 'md',
  className,
  contentClassName,
  id,
  ...aria
}: AppSelectProps) {
  // A saved value outside the list (e.g. set by another tool) still shows, rather than a blank field.
  const list = value !== '' && !options.some((o) => o.value === value) ? [...options, { value, label: value }] : options;
  const known = list.some((o) => o.value === value);
  return (
    <SelectPrimitive.Root value={known ? toItem(value) : undefined} onValueChange={(v) => onChange(fromItem(v))} disabled={disabled}>
      <SelectPrimitive.Trigger
        id={id}
        {...aria}
        className={cn(
          'group inline-flex w-full items-center justify-between gap-2 rounded-lg border border-gray-300 bg-white text-left text-gray-900 shadow-[0_1px_2px_rgba(16,24,40,0.05)] transition-colors',
          'hover:border-gray-400 focus:outline-none focus-visible:border-brand-500 focus-visible:ring-2 focus-visible:ring-brand-100',
          'data-[state=open]:border-brand-500 data-[state=open]:ring-2 data-[state=open]:ring-brand-100',
          'disabled:cursor-not-allowed disabled:bg-gray-50 disabled:text-gray-500 data-[placeholder]:text-gray-400',
          size === 'sm' ? 'h-8 px-2.5 text-xs' : 'h-9 px-3 text-sm',
          className,
        )}
      >
        <span className="min-w-0 truncate">
          <SelectPrimitive.Value placeholder={placeholder} />
        </span>
        <SelectPrimitive.Icon asChild>
          <ChevronDown className="h-4 w-4 shrink-0 text-gray-400 transition-transform duration-150 group-data-[state=open]:rotate-180" />
        </SelectPrimitive.Icon>
      </SelectPrimitive.Trigger>
      <SelectPrimitive.Portal>
        <SelectPrimitive.Content
          position="popper"
          sideOffset={4}
          className={cn(
            'relative z-[100050] max-h-80 min-w-[var(--radix-select-trigger-width)] overflow-hidden rounded-lg border border-gray-200 bg-white text-gray-900',
            'shadow-[0_8px_24px_-4px_rgba(16,24,40,0.14),0_2px_6px_-2px_rgba(16,24,40,0.08)]',
            contentClassName,
          )}
        >
          <SelectPrimitive.Viewport className="max-h-80 p-1">
            {list.map((o: AppSelectOption, i) => (
              <React.Fragment key={o.value}>
              {o.group && o.group !== list[i - 1]?.group && (
                <div className="px-2.5 pb-1 pt-2 text-2xs font-semibold uppercase tracking-wide text-gray-400">{o.group}</div>
              )}
              <SelectPrimitive.Item
                value={toItem(o.value)}
                disabled={o.disabled}
                className={cn(
                  'relative flex w-full cursor-pointer select-none flex-col rounded-md py-2 pl-8 pr-3 outline-none',
                  size === 'sm' ? 'text-xs' : 'text-sm',
                  'data-[highlighted]:bg-brand-50 data-[highlighted]:text-brand-800 data-[state=checked]:font-medium data-[state=checked]:text-brand-700',
                  'data-[disabled]:pointer-events-none data-[disabled]:opacity-50',
                )}
              >
                <span className="absolute left-2.5 top-2.5 flex h-3.5 w-3.5 items-center justify-center">
                  <SelectPrimitive.ItemIndicator>
                    <Check className="h-3.5 w-3.5 text-brand-600" />
                  </SelectPrimitive.ItemIndicator>
                </span>
                <SelectPrimitive.ItemText>{o.label}</SelectPrimitive.ItemText>
                {o.hint && <span className="mt-0.5 text-xs font-normal text-gray-500">{o.hint}</span>}
              </SelectPrimitive.Item>
              </React.Fragment>
            ))}
          </SelectPrimitive.Viewport>
        </SelectPrimitive.Content>
      </SelectPrimitive.Portal>
    </SelectPrimitive.Root>
  );
}

export default AppSelect;
