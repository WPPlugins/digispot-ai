"use client"

interface SchemaRawViewProps {
  schemaData: any
}

export function SchemaRawView({ schemaData }: SchemaRawViewProps) {
  return (
    <div className="bg-gray-900 rounded-xl p-6 overflow-hidden">
      <pre className="text-sm text-gray-100 font-mono leading-relaxed max-w-7xl overflow-x-auto">
        <code>{JSON.stringify(schemaData, null, 2)}</code>
      </pre>
    </div>
  )
}
