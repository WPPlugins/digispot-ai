import * as React from "react"
import { Slot } from "./slot"
import { cva, type VariantProps } from "class-variance-authority"

import { cn } from "../../lib/utils"

const buttonVariants = cva(
  "inline-flex items-center justify-center gap-2 whitespace-nowrap rounded-md text-sm font-medium ring-offset-background transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 disabled:pointer-events-none disabled:opacity-50 [&_svg]:pointer-events-none [&_svg]:size-4 [&_svg]:shrink-0",
  {
    variants: {
      variant: {
        default:
          "bg-brand-500 text-white hover:text-white focus:text-white active:text-white shadow-xs hover:scale-[1.025] hover:-translate-y-0.5 hover:shadow-md hover:shadow-brand-500/25 hover:ring-2 hover:ring-brand-400/35 hover:ring-offset-1 active:scale-[0.98] active:translate-y-0 active:shadow-xs transition-all duration-150 ease-out",
        destructive:
          "bg-red-600 text-white hover:text-white focus:text-white active:text-white shadow-xs hover:scale-[1.025] hover:-translate-y-0.5 hover:shadow-md hover:shadow-red-600/25 hover:ring-2 hover:ring-red-400/35 hover:ring-offset-1 active:scale-[0.98] active:translate-y-0 active:shadow-xs transition-all duration-150 ease-out",
        success:
          "bg-emerald-600 text-white hover:text-white focus:text-white active:text-white shadow-xs hover:scale-[1.025] hover:-translate-y-0.5 hover:shadow-md hover:shadow-emerald-600/25 hover:ring-2 hover:ring-emerald-400/35 hover:ring-offset-1 active:scale-[0.98] active:translate-y-0 active:shadow-xs transition-all duration-150 ease-out",
        outline:
          "border border-gray-300 bg-white text-gray-700 shadow-xs hover:scale-[1.025] hover:-translate-y-0.5 hover:shadow-sm hover:border-gray-400 hover:text-gray-900 active:scale-[0.98] active:translate-y-0 transition-all duration-150 ease-out",
        secondary:
          "bg-gray-100 text-gray-800 shadow-xs hover:scale-[1.025] hover:-translate-y-0.5 hover:bg-gray-200 hover:shadow-sm active:scale-[0.98] active:translate-y-0 transition-all duration-150 ease-out",
        ghost: "text-gray-600 hover:bg-gray-100 hover:text-gray-900 transition-all duration-150",
        link: "text-brand-600 underline-offset-4 hover:underline",
      },
      size: {
        default: "h-10 px-4 py-2",
        sm: "h-9 rounded-md px-3",
        lg: "h-11 rounded-md px-8",
        icon: "h-10 w-10",
      },
    },
    defaultVariants: {
      variant: "default",
      size: "default",
    },
  }
)

export interface ButtonProps
  extends React.ButtonHTMLAttributes<HTMLButtonElement>,
  VariantProps<typeof buttonVariants> {
  asChild?: boolean
}

const Button = React.forwardRef<HTMLButtonElement, ButtonProps>(
  ({ className, variant, size, asChild = false, ...props }, ref) => {
    const Comp = asChild ? Slot : "button"
    return (
      <Comp
        className={cn(buttonVariants({ variant, size, className }))}
        ref={ref}
        {...props}
      />
    )
  }
)
Button.displayName = "Button"

export { Button, buttonVariants }
