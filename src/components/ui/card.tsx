import type React from "react"

interface CardProps {
  children: React.ReactNode
  className?: string
}

interface CardHeaderProps extends CardProps {
  onClick?: () => void
}

export const Card: React.FC<CardProps> = ({ children, className = "" }) => {
  return <div className={`bg-white rounded-card border border-gray-200 shadow-card ${className}`}>{children}</div>
}

export const CardHeader: React.FC<CardHeaderProps> = ({ children, className = "", onClick }) => {
  return (
    <div className={`px-4 py-3 ${className}`} onClick={onClick}>
      {children}
    </div>
  )
}

export const CardContent: React.FC<CardProps> = ({ children, className = "" }) => {
  return <div className={`px-4 pb-4 ${className}`}>{children}</div>
}

export const CardTitle: React.FC<CardProps> = ({ children, className = "" }) => {
  return <h3 className={`text-sm font-semibold text-gray-900 ${className}`}>{children}</h3>
}

export const CardDescription: React.FC<CardProps> = ({ children, className = "" }) => {
  return <p className={`text-xs text-gray-500 ${className}`}>{children}</p>
}
