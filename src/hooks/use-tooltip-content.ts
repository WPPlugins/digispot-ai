"use client"

import { useState } from "react"
import tooltipData from "../data/tooltip-content.json"

export function useTooltipContent() {
  const [content, setContent] = useState(tooltipData)

  const getToggleContent = (id: string) => {
    return content.toggleOptions[id as keyof typeof content.toggleOptions]
  }

  const getInputContent = (id: string) => {
    return content.inputFields[id as keyof typeof content.inputFields]
  }

  return {
    getToggleContent,
    getInputContent,
  }
}
