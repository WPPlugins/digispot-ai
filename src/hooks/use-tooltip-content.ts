import tooltipData from "../data/tooltip-content"

export function useTooltipContent() {
  const getToggleContent = (id: string) => {
    return tooltipData.toggleOptions[id as keyof typeof tooltipData.toggleOptions]
  }

  const getInputContent = (id: string) => {
    return tooltipData.inputFields[id as keyof typeof tooltipData.inputFields]
  }

  return {
    getToggleContent,
    getInputContent,
  }
}
