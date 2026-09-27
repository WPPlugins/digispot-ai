"use client"

import type React from "react"
import { useState } from "react"
import { Calendar, X, Users } from "lucide-react"
import type { BusinessHours } from "./types"

interface BusinessHoursRepeaterProps {
  businessHours: BusinessHours
  onChange: (businessHours: BusinessHours) => void
  errors: { [key: string]: string }
}

const days = [
  { key: "monday", label: "Monday", short: "Mon", emoji: "💼" },
  { key: "tuesday", label: "Tuesday", short: "Tue", emoji: "💼" },
  { key: "wednesday", label: "Wednesday", short: "Wed", emoji: "💼" },
  { key: "thursday", label: "Thursday", short: "Thu", emoji: "💼" },
  { key: "friday", label: "Friday", short: "Fri", emoji: "💼" },
  { key: "saturday", label: "Saturday", short: "Sat", emoji: "🎉" },
  { key: "sunday", label: "Sunday", short: "Sun", emoji: "☀️" },
] as const

const quickTimes = [
  { label: "Early Bird", time: "6:00 AM", icon: "🌅" },
  { label: "Morning", time: "8:00 AM", icon: "☀️" },
  { label: "Standard", time: "9:00 AM", icon: "💼" },
  { label: "Late Start", time: "10:00 AM", icon: "😴" },
  { label: "Lunch", time: "12:00 PM", icon: "🍽️" },
  { label: "Afternoon", time: "2:00 PM", icon: "☕" },
  { label: "Evening", time: "6:00 PM", icon: "🌆" },
  { label: "Dinner", time: "8:00 PM", icon: "🍷" },
  { label: "Late Night", time: "10:00 PM", icon: "🌙" },
  { label: "Midnight", time: "12:00 AM", icon: "🌃" },
]

export const BusinessHoursRepeater: React.FC<BusinessHoursRepeaterProps> = ({ businessHours, onChange, errors }) => {
  const [editingDay, setEditingDay] = useState<string | null>(null)
  const [tempStartHour, setTempStartHour] = useState("9")
  const [tempStartMinute, setTempStartMinute] = useState("00")
  const [tempStartPeriod, setTempStartPeriod] = useState("AM")
  const [tempEndHour, setTempEndHour] = useState("5")
  const [tempEndMinute, setTempEndMinute] = useState("00")
  const [tempEndPeriod, setTempEndPeriod] = useState("PM")

  const generateHours = () => {
    const hours = []
    for (let i = 1; i <= 12; i++) {
      hours.push(i.toString())
    }
    return hours
  }

  const generateMinutes = () => {
    const minutes = []
    for (let i = 0; i < 60; i += 15) {
      minutes.push(i.toString().padStart(2, "0"))
    }
    return minutes
  }

  const formatTime = (hour: string, minute: string, period: string) => {
    return `${hour}:${minute} ${period}`
  }

  const updateHours = (day: keyof BusinessHours, value: string) => {
    onChange({
      ...businessHours,
      [day]: value,
    })
  }

  const setDayClosed = (day: keyof BusinessHours) => {
    updateHours(day, "Closed")
  }

  const setDay24Hours = (day: keyof BusinessHours) => {
    updateHours(day, "24 Hours")
  }

  const openTimeEditor = (day: string) => {
    setEditingDay(day)
    const currentHours = businessHours[day as keyof BusinessHours]
    if (currentHours && currentHours !== "Closed" && currentHours !== "24 Hours") {
      const parts = currentHours.split(" - ")
      if (parts.length === 2) {
        // Parse start time
        const startMatch = parts[0].match(/(\d+):(\d+)\s*(AM|PM)/)
        if (startMatch) {
          setTempStartHour(startMatch[1])
          setTempStartMinute(startMatch[2])
          setTempStartPeriod(startMatch[3])
        }
        // Parse end time
        const endMatch = parts[1].match(/(\d+):(\d+)\s*(AM|PM)/)
        if (endMatch) {
          setTempEndHour(endMatch[1])
          setTempEndMinute(endMatch[2])
          setTempEndPeriod(endMatch[3])
        }
      }
    } else {
      // Reset to defaults
      setTempStartHour("9")
      setTempStartMinute("00")
      setTempStartPeriod("AM")
      setTempEndHour("5")
      setTempEndMinute("00")
      setTempEndPeriod("PM")
    }
  }

  const saveTimeEdit = () => {
    if (editingDay) {
      const startTime = formatTime(tempStartHour, tempStartMinute, tempStartPeriod)
      const endTime = formatTime(tempEndHour, tempEndMinute, tempEndPeriod)
      updateHours(editingDay as keyof BusinessHours, `${startTime} - ${endTime}`)
    }
    setEditingDay(null)
  }

  const setQuickTime = (time: string, isStart: boolean) => {
    const match = time.match(/(\d+):(\d+)\s*(AM|PM)/)
    if (match) {
      if (isStart) {
        setTempStartHour(match[1])
        setTempStartMinute(match[2])
        setTempStartPeriod(match[3])
      } else {
        setTempEndHour(match[1])
        setTempEndMinute(match[2])
        setTempEndPeriod(match[3])
      }
    }
  }

  const copyToAllDays = (sourceDay: keyof BusinessHours) => {
    const sourceHours = businessHours[sourceDay]
    if (sourceHours) {
      const allDaysHours = days.reduce(
        (acc, day) => ({
          ...acc,
          [day.key]: sourceHours,
        }),
        {} as BusinessHours,
      )
      onChange(allDaysHours)
    }
  }

  const getStatusColor = (hours: string) => {
    if (hours === "Closed") return "bg-red-100 text-red-700 border-red-200"
    if (hours === "24 Hours") return "bg-green-100 text-green-700 border-green-200"
    if (hours) return "bg-brand-100 text-brand-700 border-brand-200"
    return "bg-gray-100 text-gray-500 border-gray-200"
  }

  return (
    <div className="space-y-4">
      {/* Days Grid Layout - Compact 2 Columns */}
      <div className="bg-white border border-gray-200 rounded-xl overflow-hidden">
        <div className="bg-gray-50 px-3 py-2 border-b border-gray-200">
          <h4 className="font-semibold text-gray-800 flex items-center text-sm">
            <Calendar className="w-4 h-4 mr-2 text-gray-600" />
            Weekly Schedule
          </h4>
        </div>

        <div className="p-3">
          <div className="grid grid-cols-1 lg:grid-cols-2 gap-3">
            {days.map((day) => {
              const hours = businessHours[day.key]
              const hasError = errors[`businessHours.${day.key}`]

              return (
                <div
                  key={day.key}
                  className={`p-3 rounded-lg border transition-all duration-200 ${
                    hasError
                      ? "border-red-300 bg-red-50"
                      : hours
                        ? "border-brand-200 bg-brand-50"
                        : "border-gray-200 bg-gray-50 hover:bg-gray-100"
                  }`}
                >
                  <div className="space-y-2">
                    {/* Day Header - Compact */}
                    <div className="flex items-center justify-between">
                      <div className="flex items-center space-x-2">
                        <div>
                          <h5 className="font-medium text-gray-900 text-sm">{day.label}</h5>
                          <span
                            className={`inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium border ${getStatusColor(hours)}`}
                          >
                            {hours || "Not set"}
                          </span>
                        </div>
                      </div>
                    </div>

                    {/* Action Buttons - Compact */}
                    <div className="flex flex-wrap items-center gap-1.5">
                      <button
                        type="button"
                        onClick={() => setDayClosed(day.key)}
                        className={`px-2 py-1 text-xs rounded transition-all duration-200 ${
                          hours === "Closed"
                            ? "bg-red-500 text-white"
                            : "bg-gray-200 text-gray-600 hover:bg-red-100 hover:text-red-600"
                        }`}
                      >
                        Closed
                      </button>

                      <button
                        type="button"
                        onClick={() => setDay24Hours(day.key)}
                        className={`px-2 py-1 text-xs rounded transition-all duration-200 ${
                          hours === "24 Hours"
                            ? "bg-green-500 text-white"
                            : "bg-gray-200 text-gray-600 hover:bg-green-100 hover:text-green-600"
                        }`}
                      >
                        24/7
                      </button>

                      <button
                        type="button"
                        onClick={() => openTimeEditor(day.key)}
                        className="px-2 py-1 text-xs bg-brand-500 text-white rounded hover:scale-[1.025] hover:-translate-y-0.5 hover:shadow-md hover:shadow-brand-500/25 hover:ring-2 hover:ring-brand-400/35 hover:ring-offset-1 active:scale-[0.98] active:translate-y-0 active:shadow-xs transition-all duration-150 cursor-pointer"
                      >
                        Set Hours
                      </button>

                      {hours && (
                        <button
                          type="button"
                          onClick={() => copyToAllDays(day.key)}
                          className="inline-flex items-center px-2 py-1 text-xs bg-brand-50 text-brand-700 rounded hover:bg-brand-100 transition-all duration-200 border border-brand-200"
                          title="Apply these hours to all 7 days"
                        >
                          <Users className="w-3 h-3 mr-1" />
                          Apply All
                        </button>
                      )}
                    </div>

                    {/* Error Display */}
                    {hasError && (
                      <p className="text-xs text-red-600 flex items-center">
                        <span className="mr-1">⚠️</span>
                        {hasError}
                      </p>
                    )}
                  </div>
                </div>
              )
            })}
          </div>
        </div>
      </div>

      {/* Custom Time Editor Modal */}
      {editingDay && (
        <div className="fixed inset-0 bg-black bg-opacity-50 flex items-center justify-center z-50 p-4">
          <div className="bg-white rounded-2xl p-6 max-w-2xl w-full max-h-[90vh] overflow-y-auto shadow-2xl">
            <div className="flex items-center justify-between mb-4">
              <h3 className="text-lg font-bold text-gray-900">
                Set Hours for {days.find((d) => d.key === editingDay)?.label}
              </h3>
              <button
                onClick={() => setEditingDay(null)}
                className="p-1 hover:bg-gray-100 rounded-full transition-colors"
              >
                <X className="w-5 h-5 text-gray-500" />
              </button>
            </div>

            <div className="space-y-6">
              {/* Quick Time Presets */}
              <div>
                <h4 className="font-medium text-gray-700 mb-3">Quick Times</h4>
                <div className="grid grid-cols-2 sm:grid-cols-5 gap-2">
                  {quickTimes.map((time) => (
                    <div key={time.time} className="space-y-1">
                      <button
                        type="button"
                        onClick={() => setQuickTime(time.time, true)}
                        className="w-full p-2 text-xs rounded-lg border border-gray-200 hover:border-brand-300 hover:bg-brand-50 transition-all duration-200"
                      >
                        <div className="flex flex-col items-center space-y-1">
                          <span>{time.icon}</span>
                          <span className="font-medium">{time.time}</span>
                          <span className="text-gray-500">{time.label}</span>
                        </div>
                      </button>
                      <button
                        type="button"
                        onClick={() => setQuickTime(time.time, false)}
                        className="w-full text-xs text-brand-600 hover:text-brand-700 transition-colors"
                      >
                        Use as End
                      </button>
                    </div>
                  ))}
                </div>
              </div>

              {/* Custom Time Selectors */}
              <div className="grid grid-cols-1 md:grid-cols-2 gap-6">
                {/* Opening Time */}
                <div className="space-y-3">
                  <h4 className="font-medium text-gray-700">Opening Time</h4>
                  <div className="flex items-center space-x-2">
                    <select
                      value={tempStartHour}
                      onChange={(e) => setTempStartHour(e.target.value)}
                      className="px-3 py-2 border border-gray-300 rounded-lg focus:outline-none focus:ring-2 focus:ring-brand-500/20 focus:border-brand-500"
                    >
                      {generateHours().map((hour) => (
                        <option key={hour} value={hour}>
                          {hour}
                        </option>
                      ))}
                    </select>
                    <span className="text-gray-500">:</span>
                    <select
                      value={tempStartMinute}
                      onChange={(e) => setTempStartMinute(e.target.value)}
                      className="px-3 py-2 border border-gray-300 rounded-lg focus:outline-none focus:ring-2 focus:ring-brand-500/20 focus:border-brand-500"
                    >
                      {generateMinutes().map((minute) => (
                        <option key={minute} value={minute}>
                          {minute}
                        </option>
                      ))}
                    </select>
                    <select
                      value={tempStartPeriod}
                      onChange={(e) => setTempStartPeriod(e.target.value)}
                      className="px-3 py-2 border border-gray-300 rounded-lg focus:outline-none focus:ring-2 focus:ring-brand-500/20 focus:border-brand-500"
                    >
                      <option value="AM">AM</option>
                      <option value="PM">PM</option>
                    </select>
                  </div>
                  <div className="text-sm text-gray-600">
                    Selected: {formatTime(tempStartHour, tempStartMinute, tempStartPeriod)}
                  </div>
                </div>

                {/* Closing Time */}
                <div className="space-y-3">
                  <h4 className="font-medium text-gray-700">Closing Time</h4>
                  <div className="flex items-center space-x-2">
                    <select
                      value={tempEndHour}
                      onChange={(e) => setTempEndHour(e.target.value)}
                      className="px-3 py-2 border border-gray-300 rounded-lg focus:outline-none focus:ring-2 focus:ring-brand-500/20 focus:border-brand-500"
                    >
                      {generateHours().map((hour) => (
                        <option key={hour} value={hour}>
                          {hour}
                        </option>
                      ))}
                    </select>
                    <span className="text-gray-500">:</span>
                    <select
                      value={tempEndMinute}
                      onChange={(e) => setTempEndMinute(e.target.value)}
                      className="px-3 py-2 border border-gray-300 rounded-lg focus:outline-none focus:ring-2 focus:ring-brand-500/20 focus:border-brand-500"
                    >
                      {generateMinutes().map((minute) => (
                        <option key={minute} value={minute}>
                          {minute}
                        </option>
                      ))}
                    </select>
                    <select
                      value={tempEndPeriod}
                      onChange={(e) => setTempEndPeriod(e.target.value)}
                      className="px-3 py-2 border border-gray-300 rounded-lg focus:outline-none focus:ring-2 focus:ring-brand-500/20 focus:border-brand-500"
                    >
                      <option value="AM">AM</option>
                      <option value="PM">PM</option>
                    </select>
                  </div>
                  <div className="text-sm text-gray-600">
                    Selected: {formatTime(tempEndHour, tempEndMinute, tempEndPeriod)}
                  </div>
                </div>
              </div>

              {/* Preview */}
              <div className="bg-brand-50 border border-brand-200 rounded-lg p-4">
                <h4 className="font-medium text-brand-800 mb-2">Preview</h4>
                <p className="text-lg text-brand-900">
                  {formatTime(tempStartHour, tempStartMinute, tempStartPeriod)} -{" "}
                  {formatTime(tempEndHour, tempEndMinute, tempEndPeriod)}
                </p>
              </div>
            </div>

            <div className="flex space-x-3 mt-6">
              <button
                type="button"
                onClick={() => setEditingDay(null)}
                className="flex-1 px-4 py-2 border border-gray-300 text-gray-700 rounded-lg hover:bg-gray-50 transition-all duration-200"
              >
                Cancel
              </button>
              <button
                type="button"
                onClick={saveTimeEdit}
                className="flex-1 px-4 py-2 bg-brand-500 text-white rounded-lg hover:scale-[1.025] hover:-translate-y-0.5 hover:shadow-md hover:shadow-brand-500/25 hover:ring-2 hover:ring-brand-400/35 hover:ring-offset-1 active:scale-[0.98] active:translate-y-0 active:shadow-xs transition-all duration-150"
              >
                Save Hours
              </button>
            </div>
          </div>
        </div>
      )}

      {/* Progress Indicator - Compact */}
      <div className="bg-white border border-gray-200 rounded-lg p-3">
        <div className="flex items-center justify-between">
          <span className="text-sm text-gray-600">Hours Completed:</span>
          <span className="font-semibold text-brand-600">
            {Object.values(businessHours).filter((h) => h.trim()).length}/7 days
          </span>
        </div>
        <div className="w-full bg-gray-200 rounded-full h-2 mt-2">
          <div
            className="bg-brand-500 h-2 rounded-full transition-all duration-500"
            style={{ width: `${(Object.values(businessHours).filter((h) => h.trim()).length / 7) * 100}%` }}
          />
        </div>
      </div>
    </div>
  )
}
