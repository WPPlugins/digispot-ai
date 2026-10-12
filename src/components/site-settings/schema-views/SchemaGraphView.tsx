"use client"

import type React from "react"

import { useEffect, useRef, useState } from "react"
import { Badge } from "../../ui/badge"
import { __, _x, sprintf } from '@wordpress/i18n';

interface SchemaGraphViewProps {
  schemaData: any
}

interface Node {
  id: string
  label: string
  type: string
  x: number
  y: number
  color: string
  size: number
  data?: any
}

interface Edge {
  from: string
  to: string
  label?: string
}

export function SchemaGraphView({ schemaData }: SchemaGraphViewProps) {
  const canvasRef = useRef<HTMLCanvasElement>(null)
  const [selectedNode, setSelectedNode] = useState<Node | null>(null)
  const [nodes, setNodes] = useState<Node[]>([])
  const [edges, setEdges] = useState<Edge[]>([])

  useEffect(() => {
    generateGraphData()
  }, [schemaData])

  useEffect(() => {
    if (nodes.length > 0) {
      drawGraph()
    }
  }, [nodes, edges, selectedNode])

  const generateGraphData = () => {
    const newNodes: Node[] = []
    const newEdges: Edge[] = []

            // Central organization node
    newNodes.push({
      id: "organization",
      label: schemaData.name || __('Organization', 'digispot-ai'),
      type: "organization",
      x: 450,
      y: 350,
      color: "#3B82F6",
      size: 50,
      data: {
        name: schemaData.name,
        type: schemaData["@type"],
        description: schemaData.description,
        url: schemaData.url,
      },
    })

    // Business details node
    if (schemaData.businessType || schemaData.priceRange || (schemaData.industry && schemaData.industry.length > 0)) {
      newNodes.push({
        id: "business",
        label: __('Business Details', 'digispot-ai'),
        type: "business",
        x: 250,
        y: 200,
        color: "#8B5CF6",
        size: 35,
        data: {
          businessType: schemaData.businessType,
          priceRange: schemaData.priceRange,
          industry: schemaData.industry || [],
        },
      })
      newEdges.push({ from: "organization", to: "business", label: "has" })
    }

    // Contact node
    if (schemaData.contactPoint) {
      // Process contact data for both old and new formats
      let contactData = schemaData.contactPoint
      if (Array.isArray(schemaData.contactPoint)) {
        // New professional format: convert to display format
        const phones = schemaData.contactPoint
          .filter((contact: any) => contact.telephone)
          .map((contact: any) => `${contact.telephone} (${contact.contactType || 'general'})`)
        const email = schemaData.contactPoint.find((contact: any) => contact.email)?.email
        
        contactData = {
          telephone: phones,
          email: email || __('Not specified', 'digispot-ai')
        }
      }
      
      newNodes.push({
        id: "contact",
        label: __('Contact Info', 'digispot-ai'),
        type: "contact",
        x: 650,
        y: 200,
        color: "#10B981",
        size: 35,
        data: contactData,
      })
      newEdges.push({ from: "organization", to: "contact", label: __('contactPoint', 'digispot-ai') })
    }

    // Address node
    if (schemaData.address) {
      newNodes.push({
        id: "address",
        label: __('Address', 'digispot-ai'),
        type: "address",
        x: 250,
        y: 500,
        color: "#EF4444",
        size: 35,
        data: schemaData.address,
      })
      newEdges.push({ from: "organization", to: "address", label: "address" })

      // Geo coordinates node (if address has geo data)
      if (schemaData.address.geo) {
        newNodes.push({
          id: "geo",
          label: __('Location', 'digispot-ai'),
          type: "geo",
          x: 150,
          y: 500,
          color: "#059669",
          size: 25,
          data: {
            latitude: schemaData.address.geo.latitude,
            longitude: schemaData.address.geo.longitude
          },
        })
        newEdges.push({ from: "address", to: "geo", label: "geo" })
      }
    }

    // Business hours node
    if (schemaData.openingHours && schemaData.openingHours.length > 0) {
      newNodes.push({
        id: "hours",
        label: __('Business Hours', 'digispot-ai'),
        type: "hours",
        x: 650,
        y: 500,
        color: "#F59E0B",
        size: 35,
        data: { openingHours: schemaData.openingHours },
      })
      newEdges.push({ from: "organization", to: "hours", label: __('openingHours', 'digispot-ai') })
    }

    // Founder node
    if (schemaData.founder) {
      // Handle both old format (string) and new format (Person object)
      const founderName = typeof schemaData.founder === 'object' && schemaData.founder.name 
        ? schemaData.founder.name 
        : schemaData.founder
        
      newNodes.push({
        id: "founder",
        label: founderName,
        type: "person",
        x: 150,
        y: 350,
        color: "#06B6D4",
        size: 30,
        data: {
          founder: founderName,
          foundingDate: schemaData.foundingDate,
        },
      })
      newEdges.push({ from: "organization", to: "founder", label: "founder" })
    }

    // Social media nodes
    if (schemaData.sameAs && schemaData.sameAs.length > 0) {
      schemaData.sameAs.forEach((url: string, index: number) => {
        if (url) {
          const angle = (index * 2 * Math.PI) / schemaData.sameAs.length
          const radius = 100
          newNodes.push({
            id: `social-${index}`,
            label: getDomainFromUrl(url),
            type: "social",
            x: 450 + Math.cos(angle) * radius,
            y: 350 + Math.sin(angle) * radius,
            color: "#EC4899",
            size: 22,
            data: { url },
          })
          newEdges.push({ from: "organization", to: `social-${index}`, label: __('sameAs', 'digispot-ai') })
        }
      })
    }

    setNodes(newNodes)
    setEdges(newEdges)
  }

  const getDomainFromUrl = (url: string) => {
    try {
      const domain = new URL(url).hostname.replace("www.", "")
      return domain.split(".")[0].charAt(0).toUpperCase() + domain.split(".")[0].slice(1)
    } catch {
      return "Link"
    }
  }

  const drawGraph = () => {
    const canvas = canvasRef.current
    if (!canvas) return

    const ctx = canvas.getContext("2d")
    if (!ctx) return

    // High-DPI support for crisp rendering
    const dpr = window.devicePixelRatio || 1
    const rect = canvas.getBoundingClientRect()
    
    canvas.width = rect.width * dpr
    canvas.height = rect.height * dpr
    ctx.scale(dpr, dpr)
    
    // Enable anti-aliasing and better text rendering
    ctx.imageSmoothingEnabled = true
    ctx.imageSmoothingQuality = 'high'
    ctx.textBaseline = 'middle'
    ctx.textAlign = 'center'

    // Clear canvas with subtle background
    ctx.fillStyle = '#ffffff'
    ctx.fillRect(0, 0, rect.width, rect.height)

    // Draw clean, minimal edges
    edges.forEach((edge) => {
      const fromNode = nodes.find((n) => n.id === edge.from)
      const toNode = nodes.find((n) => n.id === edge.to)

      if (fromNode && toNode) {
        ctx.strokeStyle = '#e2e8f0'
        ctx.lineWidth = 1.5
        ctx.lineCap = 'round'
        
        ctx.beginPath()
        ctx.moveTo(fromNode.x, fromNode.y)
        ctx.lineTo(toNode.x, toNode.y)
        ctx.stroke()

        // Draw subtle edge label
        if (edge.label) {
          const midX = (fromNode.x + toNode.x) / 2
          const midY = (fromNode.y + toNode.y) / 2
          
          // Very subtle text only
          ctx.fillStyle = '#94a3b8'
          ctx.font = '9px -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif'
          ctx.fillText(edge.label, midX, midY - 6)
        }
      }
    })

    // Draw clean, minimal nodes
    nodes.forEach((node) => {
      const isSelected = selectedNode?.id === node.id
      const nodeRadius = node.size / 2
      
      // Node shadow (subtle)
      if (isSelected) {
        ctx.shadowColor = 'rgba(0, 0, 0, 0.1)'
        ctx.shadowBlur = 8
        ctx.shadowOffsetY = 2
      }
      
      // Main node circle (clean, solid color)
      ctx.beginPath()
      ctx.arc(node.x, node.y, nodeRadius, 0, 2 * Math.PI)
      ctx.fillStyle = isSelected ? '#1e293b' : node.color
      ctx.fill()

      // Clean border
      ctx.strokeStyle = isSelected ? '#334155' : '#ffffff'
      ctx.lineWidth = 2
      ctx.stroke()
      
      // Reset shadow
      ctx.shadowColor = 'transparent'
      ctx.shadowBlur = 0
      ctx.shadowOffsetY = 0

      // Simple node label
      const labelY = node.y + nodeRadius + 18
      
      ctx.fillStyle = isSelected ? '#1e293b' : '#475569'
      ctx.font = `500 ${node.size > 40 ? '13px' : '11px'} -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif`
      ctx.fillText(node.label, node.x, labelY)
    })
  }

  const handleCanvasClick = (event: React.MouseEvent<HTMLCanvasElement>) => {
    const canvas = canvasRef.current
    if (!canvas) return

    const rect = canvas.getBoundingClientRect()
    const scaleX = canvas.width / rect.width
    const scaleY = canvas.height / rect.height
    const x = (event.clientX - rect.left) * scaleX / (window.devicePixelRatio || 1)
    const y = (event.clientY - rect.top) * scaleY / (window.devicePixelRatio || 1)

    // Find clicked node
    const clickedNode = nodes.find((node) => {
      const distance = Math.sqrt((x - node.x) ** 2 + (y - node.y) ** 2)
      return distance <= node.size / 2
    })

    setSelectedNode(clickedNode || null)
  }

  return (
    <div className="space-y-6">
      <div className="bg-gradient-to-br from-gray-50 to-gray-100 rounded-xl p-6 border border-gray-200">
        <div className="flex items-center justify-between mb-4">
          <h3 className="text-base font-semibold text-gray-900">{__('Schema Graph Visualization', 'digispot-ai')}</h3>
          <div className="flex items-center gap-2">
            <Badge variant="outline" className="bg-blue-100 text-blue-800">
              {__('Interactive', 'digispot-ai')}
            </Badge>
            <Badge variant="outline" className="bg-green-100 text-green-800">
              {sprintf(_x('%s Nodes', '%s: nodes count', 'digispot-ai'), nodes.length)}
            </Badge>
          </div>
        </div>

        <div className="relative">
          <canvas
            ref={canvasRef}
            width={900}
            height={700}
            onClick={handleCanvasClick}
            className="border border-gray-200 rounded-lg bg-white cursor-pointer shadow-sm hover:shadow-md transition-shadow duration-200"
            style={{ width: '800px', height: '700px' }}
          />

          {selectedNode && (
            <div className="absolute top-4 right-4 bg-white rounded-card border border-gray-200 shadow-card hover:shadow-md transition-all duration-200 p-4 max-w-xs border border-gray-200">
              <div className="flex items-center gap-2 mb-3">
                <div 
                  className="w-3 h-3 rounded-full" 
                  style={{ backgroundColor: selectedNode.color }}
                />
                <h4 className="font-medium text-gray-900">{selectedNode.label}</h4>
              </div>
              <div className="space-y-2 text-sm">
                <div>
                  <span className="text-gray-500">{__('Type:', 'digispot-ai')}</span>
                  <span className="ml-2 text-gray-700 capitalize">{selectedNode.type}</span>
                </div>
                {selectedNode.data &&
                  Object.entries(selectedNode.data).map(([key, value]) => (
                    <div key={key}>
                      <span className="text-gray-500 capitalize">{key.replace(/([A-Z])/g, " $1")}:</span>
                      <span className="ml-2 text-gray-700">
                        {Array.isArray(value) ? value.join(", ") : String(value)}
                      </span>
                    </div>
                  ))}
              </div>
            </div>
          )}
        </div>

        <div className="mt-4 text-xs text-gray-500">
          {__('Click on any node to view details', 'digispot-ai')}
        </div>
      </div>
    </div>
  )
}
