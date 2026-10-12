import { type ClassValue, clsx } from "clsx"
import { twMerge } from "tailwind-merge"

export function cn(...inputs: ClassValue[]) {
  return twMerge(clsx(inputs))
} 
/**
 * Turn HTML entities WordPress puts in titles (&#8211;, &amp;, &#8217;…)
 * into plain text for display. React escapes the result again, so this is safe.
 */
export function decodeEntities(text: string): string {
  if (!text || !text.includes("&")) return text
  const el = document.createElement("textarea")
  el.innerHTML = text
  return el.value
}
