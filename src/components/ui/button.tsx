import * as React from "react"
import { Slot } from "./slot"
import { cva, type VariantProps } from "class-variance-authority"

import { cn } from "../../lib/utils"

const buttonVariants = cva(
  "inline-flex items-center justify-center gap-2 whitespace-nowrap rounded-md text-sm font-medium ring-offset-background transition-colors duration-150 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 disabled:pointer-events-none disabled:opacity-50 [&_svg]:pointer-events-none [&_svg]:size-4 [&_svg]:shrink-0",
  {
    variants: {
      variant: {
        default:
          "bg-brand-500 text-white shadow-xs hover:bg-brand-600 hover:text-white focus:text-white active:bg-brand-700 active:text-white",
        destructive:
          "bg-red-600 text-white shadow-xs hover:bg-red-700 hover:text-white focus:text-white active:bg-red-800 active:text-white",
        success:
          "bg-emerald-600 text-white shadow-xs hover:bg-emerald-700 hover:text-white focus:text-white active:bg-emerald-800 active:text-white",
        outline:
          "border border-gray-300 bg-white text-gray-700 shadow-xs hover:border-gray-400 hover:bg-gray-50 hover:text-gray-900 active:bg-gray-100",
        secondary:
          "bg-gray-100 text-gray-800 shadow-xs hover:bg-gray-200 hover:text-gray-900 active:bg-gray-300",
        ghost: "text-gray-600 hover:bg-gray-100 hover:text-gray-900",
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
