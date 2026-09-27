import type React from "react"
import { Card, CardContent, CardHeader, CardTitle } from "../ui/card"
import { Tag, Globe, Code, FileText, Info, Hash } from "lucide-react"

interface MetadataProps {
  title: string
  description: string
  canonical: string
  schema: string
  footnotes: string
}

interface MetadataPanelProps {
  metadata: MetadataProps
}

export const MetadataPanel: React.FC<MetadataPanelProps> = ({ metadata }) => {
  return (
    <div className="bg-white rounded-xl border border-gray-200 shadow-sm overflow-hidden">
      {/* Section Header */}
      <div className="bg-gradient-to-r from-blue-50 to-indigo-50 border-b border-gray-200 px-6 py-4">
        <div className="flex items-center justify-between">
          <div className="flex items-center space-x-3">
            <div className="p-2 bg-blue-100 rounded-lg">
              <Tag className="h-5 w-5 text-blue-600" />
            </div>
            <div>
              <h2 className="text-lg font-semibold text-gray-900">Page Metadata</h2>
              <p className="text-sm text-gray-600">SEO and technical page information</p>
            </div>
          </div>
          <div className="flex items-center space-x-2">
            <span className="px-3 py-1 bg-blue-100 text-blue-700 text-xs font-medium rounded-full">5 Fields</span>
          </div>
        </div>
      </div>

      {/* Cards Grid */}
      <div className="p-6">
        <div className="grid grid-cols-1 lg:grid-cols-5 gap-4">
          {/* Left Column - 3 Cards */}
          <div className="lg:col-span-3 space-y-4">
            {/* Meta Title Card */}
            <Card className="border border-gray-200 shadow-sm hover:shadow-md transition-all duration-200 bg-gradient-to-br from-white to-gray-50">
              <CardHeader className="pb-3">
                <CardTitle className="flex items-center text-sm font-medium">
                  <FileText className="h-4 w-4 mr-2 text-emerald-500" />
                  Meta Title
                </CardTitle>
              </CardHeader>
              <CardContent className="pt-0">
                <div className="p-3 bg-emerald-50 rounded-lg border border-emerald-100">
                  <p className="text-sm text-gray-800 leading-relaxed">{metadata.title}</p>
                </div>
              </CardContent>
            </Card>

            {/* Meta Description Card */}
            <Card className="border border-gray-200 shadow-sm hover:shadow-md transition-all duration-200 bg-gradient-to-br from-white to-gray-50">
              <CardHeader className="pb-3">
                <CardTitle className="flex items-center text-sm font-medium">
                  <Info className="h-4 w-4 mr-2 text-brand-500" />
                  Meta Description
                </CardTitle>
              </CardHeader>
              <CardContent className="pt-0">
                <div className="p-3 bg-blue-50 rounded-lg border border-blue-100">
                  <p className="text-sm text-gray-800 leading-relaxed">{metadata.description}</p>
                </div>
              </CardContent>
            </Card>

            {/* Canonical URL Card */}
            <Card className="border border-gray-200 shadow-sm hover:shadow-md transition-all duration-200 bg-gradient-to-br from-white to-gray-50">
              <CardHeader className="pb-3">
                <CardTitle className="flex items-center text-sm font-medium">
                  <Globe className="h-4 w-4 mr-2 text-purple-500" />
                  Canonical URL
                </CardTitle>
              </CardHeader>
              <CardContent className="pt-0">
                <div className="p-3 bg-purple-50 rounded-lg border border-purple-100">
                  <code className="text-sm text-gray-800 font-mono break-all">{metadata.canonical}</code>
                </div>
              </CardContent>
            </Card>
          </div>

          {/* Right Column - 2 Cards */}
          <div className="lg:col-span-2 space-y-4">
            {/* Schema Card */}
            <Card className="border border-gray-200 shadow-sm hover:shadow-md transition-all duration-200 bg-gradient-to-br from-white to-gray-50 h-fit">
              <CardHeader className="pb-3">
                <CardTitle className="flex items-center text-sm font-medium">
                  <Code className="h-4 w-4 mr-2 text-orange-500" />
                  Schema Markup
                </CardTitle>
              </CardHeader>
              <CardContent className="pt-0">
                <div className="p-3 bg-orange-50 rounded-lg border border-orange-100">
                  <pre className="text-xs text-gray-800 font-mono whitespace-pre-wrap overflow-hidden">
                    {JSON.stringify(metadata.schema, null, 2)}
                  </pre>
                </div>
              </CardContent>
            </Card>

            {/* Footnotes Card */}
            <Card className="border border-gray-200 shadow-sm hover:shadow-md transition-all duration-200 bg-gradient-to-br from-white to-gray-50">
              <CardHeader className="pb-3">
                <CardTitle className="flex items-center text-sm font-medium">
                  <Hash className="h-4 w-4 mr-2 text-indigo-500" />
                  Additional Notes
                </CardTitle>
              </CardHeader>
              <CardContent className="pt-0">
                <div className="p-3 bg-indigo-50 rounded-lg border border-indigo-100">
                  <p className="text-sm text-gray-800 leading-relaxed">{metadata.footnotes}</p>
                </div>
              </CardContent>
            </Card>
          </div>
        </div>
      </div>
    </div>
  )
}
