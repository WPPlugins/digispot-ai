"use client"

import type React from "react"

import { useRef, useEffect } from "react"
import { X, AlertTriangle, AlertCircle, Clock, CheckCircle } from "lucide-react"

interface TooltipProps {
  content: {
    title: string
    description: string
    impact: {
      level: "critical" | "high" | "moderate" | "low"
      text: string
      description: string
    }
    consequences: string[]
  }
  children: React.ReactNode
  isOpen: boolean
  onClose: () => void
}

const impactConfig = {
  critical: {
    color: "bg-gradient-to-r from-red-500 to-red-600",
    bgColor: "bg-gradient-to-r from-red-50 to-red-100",
    textColor: "text-red-900",
    borderColor: "border-red-300",
    shadowColor: "shadow-red-500/20",
    icon: AlertTriangle,
    glowColor: "shadow-lg shadow-red-500/25",
  },
  high: {
    color: "bg-gradient-to-r from-orange-500 to-orange-600",
    bgColor: "bg-gradient-to-r from-orange-50 to-orange-100",
    textColor: "text-orange-900",
    borderColor: "border-orange-300",
    shadowColor: "shadow-orange-500/20",
    icon: AlertCircle,
    glowColor: "shadow-lg shadow-orange-500/25",
  },
  moderate: {
    color: "bg-gradient-to-r from-amber-500 to-yellow-500",
    bgColor: "bg-gradient-to-r from-amber-50 to-yellow-100",
    textColor: "text-amber-900",
    borderColor: "border-amber-300",
    shadowColor: "shadow-amber-500/20",
    icon: Clock,
    glowColor: "shadow-lg shadow-amber-500/25",
  },
  low: {
    color: "bg-gradient-to-r from-emerald-500 to-green-500",
    bgColor: "bg-gradient-to-r from-emerald-50 to-green-100",
    textColor: "text-emerald-900",
    borderColor: "border-emerald-300",
    shadowColor: "shadow-emerald-500/20",
    icon: CheckCircle,
    glowColor: "shadow-lg shadow-emerald-500/25",
  },
}

export function Tooltip({ content, children, isOpen, onClose }: TooltipProps) {
  const modalRef = useRef<HTMLDivElement>(null)
  const config = impactConfig[content.impact.level]
  const Icon = config.icon

  // Handle ESC key press
  useEffect(() => {
    const handleEscKey = (event: KeyboardEvent) => {
      if (event.key === "Escape" && isOpen) {
        onClose()
      }
    }

    if (isOpen) {
      document.addEventListener("keydown", handleEscKey)
      // Prevent body scroll when modal is open
      document.body.style.overflow = "hidden"

      return () => {
        document.removeEventListener("keydown", handleEscKey)
        document.body.style.overflow = "unset"
      }
    }
  }, [isOpen, onClose])

  // Handle backdrop click
  const handleBackdropClick = (event: React.MouseEvent) => {
    if (event.target === event.currentTarget) {
      onClose()
    }
  }

  if (!isOpen) {
    return <>{children}</>
  }

  return (
    <>
      {children}

      {/* Modal Backdrop with Blur Effect - Higher z-index to cover sidebar */}
      <div
        className="fixed inset-0 z-[99999] flex items-center justify-center p-4"
        onClick={handleBackdropClick}
        style={{
          backgroundColor: "rgba(0, 0, 0, 0.4)",
          backdropFilter: "blur(8px)",
          WebkitBackdropFilter: "blur(8px)",
        }}
      >
        {/* Modal Content - Even higher z-index */}
        <div
          ref={modalRef}
          className={`relative w-full max-w-md bg-white rounded-2xl border border-gray-200 overflow-hidden transform transition-all duration-300 ${config.glowColor} animate-in fade-in-0 zoom-in-95 z-[999999]`}
          style={{
            boxShadow: "0 20px 40px -12px rgba(0, 0, 0, 0.25), 0 8px 16px -5px rgba(0, 0, 0, 0.15)",
            animation: "modalSlideIn 0.4s cubic-bezier(0.16, 1, 0.3, 1)",
          }}
          onClick={(e) => e.stopPropagation()}
        >
          {/* Compact Header */}
          <div className="px-4 py-3 bg-gradient-to-r from-slate-50 via-white to-slate-50 border-b border-gray-100 relative">
            <div className="flex items-start justify-between">
              <div className="flex-1 pr-3">
                <h3 className="text-sm font-bold text-slate-900 leading-tight mb-2">{content.title}</h3>
                <div
                  className={`inline-flex items-center px-2 py-1 rounded-full text-xs font-bold ${config.color} text-white ${config.glowColor} border border-white/20`}
                >
                  <Icon className="h-3 w-3 mr-1" />
                  {content.impact.text}
                </div>
              </div>
              <button
                onClick={onClose}
                className="absolute top-2 right-2 p-1 hover:bg-gray-100 rounded-full transition-all duration-200 group"
              >
                <X className="h-4 w-4 text-gray-500 group-hover:text-gray-700" />
              </button>
            </div>
          </div>

          {/* Compact Content */}
          <div className="p-4">
            <p className="text-xs text-slate-700 leading-relaxed mb-3">{content.description}</p>

            <div
              className={`p-3 rounded-lg ${config.bgColor} border ${config.borderColor} mb-3 ${config.shadowColor} shadow-sm`}
            >
              <div className="flex items-center mb-2">
                <div className={`p-1 rounded-md ${config.color} mr-2 ${config.glowColor}`}>
                  <Icon className="h-3 w-3 text-white" />
                </div>
                <p className={`text-xs font-bold ${config.textColor} uppercase tracking-wide`}>SEO Impact</p>
              </div>
              <p className={`text-xs ${config.textColor} font-medium leading-relaxed`}>{content.impact.description}</p>
            </div>

            <div className="bg-gradient-to-r from-gray-50 to-slate-50 rounded-lg p-3 border border-gray-200">
              <div className="flex items-center mb-2">
                <div className="p-1 bg-slate-600 rounded-md mr-2">
                  <AlertTriangle className="h-3 w-3 text-white" />
                </div>
                <p className="text-xs font-bold text-slate-800 uppercase tracking-wide">Consequences</p>
              </div>
              <ul className="space-y-1">
                {content.consequences.slice(0, 3).map((consequence, index) => (
                  <li key={index} className="flex items-start text-xs text-slate-700">
                    <div className="w-1 h-1 bg-slate-400 rounded-full mt-1.5 mr-2 flex-shrink-0"></div>
                    <span className="leading-relaxed font-medium">{consequence}</span>
                  </li>
                ))}
                {content.consequences.length > 3 && (
                  <li className="text-xs text-slate-500 italic mt-1">
                    +{content.consequences.length - 3} more potential issues...
                  </li>
                )}
              </ul>
            </div>
          </div>

          {/* Compact Footer */}
          <div className="px-4 py-2 bg-gradient-to-r from-gray-50 to-slate-50 border-t border-gray-100">
            <div className="flex justify-end">
              <button
                onClick={onClose}
                className="px-4 py-1.5 bg-gradient-to-r from-slate-600 to-slate-700 text-white text-xs font-semibold rounded-lg hover:from-slate-700 hover:to-slate-800 transition-all duration-200 shadow-md hover:shadow-lg transform hover:scale-105"
              >
                Got it!
              </button>
            </div>
          </div>
        </div>
      </div>

      {/* Custom CSS for modal animations */}
      <style>{`
        @keyframes modalSlideIn {
          from {
            opacity: 0;
            transform: scale(0.9) translateY(-20px);
          }
          to {
            opacity: 1;
            transform: scale(1) translateY(0);
          }
        }
        
        .animate-in {
          animation-fill-mode: both;
        }
        
        .fade-in-0 {
          animation-name: fadeIn;
        }
        
        .zoom-in-95 {
          animation-name: zoomIn;
        }
        
        @keyframes fadeIn {
          from { opacity: 0; }
          to { opacity: 1; }
        }
        
        @keyframes zoomIn {
          from { transform: scale(0.95); }
          to { transform: scale(1); }
        }
      `}</style>
    </>
  )
}
