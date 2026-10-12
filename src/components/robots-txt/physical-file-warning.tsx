import { AlertTriangle, FileText, RefreshCw, Zap } from "lucide-react"
import { Button } from "../ui/button"
import { Card } from "../ui/card"
import type { PhysicalFileDetection } from "./types/RobotsTypes"
import { __ } from '@wordpress/i18n';
import { interpolate } from '../../lib/i18n';

interface PhysicalFileWarningProps {
  fileData: PhysicalFileDetection
  onRecheck: () => void
  isRechecking: boolean
}

export function PhysicalFileWarning({ fileData, onRecheck, isRechecking }: PhysicalFileWarningProps) {
  return (
    <div className="absolute inset-0 z-50 flex items-center justify-center">
      {/* Blurred Background Overlay - Only covers robots manager content */}
      <div className="absolute inset-0 bg-gray-900/20 backdrop-blur-md rounded-lg" />
      
      {/* Warning Card */}
      <Card className="relative z-10 w-full max-w-2xl mx-4 p-8 bg-white/95 backdrop-blur-sm border-2 border-amber-200/50 shadow-2xl">
        <div className="text-center space-y-6">
          {/* Warning Icon */}
          <div className="flex justify-center">
            <div className="relative">
              <div className="absolute inset-0 bg-gradient-to-r from-amber-400/30 to-orange-400/30 rounded-full blur-xl" />
              <div className="relative bg-gradient-to-r from-amber-400/80 to-orange-400/80 p-4 rounded-full shadow-lg">
                <AlertTriangle className="h-8 w-8 text-white" />
              </div>
            </div>
          </div>

          {/* Title */}
          <div>
            <h2 className="text-base font-semibold text-gray-900 mb-1">
              {__('Physical Robots.txt File Detected', 'digispot-ai')}
            </h2>
            <p className="text-sm text-gray-600">
              {__('Your robots.txt configuration is currently being overridden', 'digispot-ai')}
            </p>
          </div>

          {/* File Info */}
          <div className="bg-gray-50/80 rounded-xl p-6 border border-gray-200/50">
            <div className="flex items-center justify-center gap-3 mb-4">
              <FileText className="h-5 w-5 text-gray-500" />
              <span className="font-medium text-gray-700">{__('Detected File:', 'digispot-ai')}</span>
            </div>
            <div className="space-y-2 text-sm">
              <div className="flex items-center justify-between">
                <span className="text-gray-600">{__('Location:', 'digispot-ai')}</span>
                <code className="bg-gray-200/70 px-2 py-1 rounded text-gray-800 font-mono text-xs">
                  {fileData.path}
                </code>
              </div>
              <div className="flex items-center justify-between">
                <span className="text-gray-600">{__('File Size:', 'digispot-ai')}</span>
                <span className="text-gray-800 font-medium">{fileData.size} {__('characters', 'digispot-ai')}</span>
              </div>
            </div>
          </div>

          {/* Explanation */}
          <div className="bg-gradient-to-r from-blue-50/80 to-indigo-50/80 rounded-xl p-6 border border-brand-200/30">
            <div className="flex items-start gap-4">
              <div className="bg-brand-100/60 p-2 rounded-lg">
                <Zap className="h-5 w-5 text-brand-600" />
              </div>
              <div className="text-left space-y-3">
                <h3 className="font-semibold text-gray-800">
                  {__('Why This Matters & How to Fix It', 'digispot-ai')}
                </h3>
                <div className="text-gray-700 space-y-2 text-sm leading-relaxed">
                  <p>
                    {interpolate(__('<strong>Current Issue:</strong> A physical robots.txt file exists in your website root, which takes precedence over our plugin\'s dynamic SEO-optimized configuration.', 'digispot-ai'), { strong: (c) => <strong>{c}</strong> })}
                  </p>
                  <p>
                    {interpolate(__('<strong>Impact:</strong> A physical robots.txt file overrides the one this plugin generates, so crawler rules and sitemap references configured here won\'t take effect.', 'digispot-ai'), { strong: (c) => <strong>{c}</strong> })}
                  </p>
                  <p>
                    {interpolate(__('<strong>Recommended:</strong> Delete the physical file so the plugin can serve robots.txt dynamically, including crawler rules, path controls, and sitemap references.', 'digispot-ai'), { strong: (c) => <strong>{c}</strong> })}
                  </p>
                </div>
              </div>
            </div>
          </div>

          {/* Action Steps */}
          <div className="bg-amber-50/60 rounded-xl p-6 border border-amber-200/50">
            <h3 className="font-semibold text-gray-800 mb-3">{__('How to Enable Plugin Control:', 'digispot-ai')}</h3>
            <div className="text-left space-y-2 text-sm text-gray-700">
              <div className="flex items-center gap-2">
                <div className="w-6 h-6 bg-amber-500/20 rounded-full flex items-center justify-center text-amber-700 font-bold text-xs">1</div>
                <span>{__('Access your hosting file manager or FTP', 'digispot-ai')}</span>
              </div>
              <div className="flex items-center gap-2">
                <div className="w-6 h-6 bg-amber-500/20 rounded-full flex items-center justify-center text-amber-700 font-bold text-xs">2</div>
                <span>{__('Navigate to your website root directory', 'digispot-ai')}</span>
              </div>
              <div className="flex items-center gap-2">
                <div className="w-6 h-6 bg-amber-500/20 rounded-full flex items-center justify-center text-amber-700 font-bold text-xs">3</div>
                <span>{__('Delete or rename the existing robots.txt file', 'digispot-ai')}</span>
              </div>
              <div className="flex items-center gap-2">
                <div className="w-6 h-6 bg-amber-500/20 rounded-full flex items-center justify-center text-amber-700 font-bold text-xs">4</div>
                <span>{__('Click "Test Again" below to verify the change', 'digispot-ai')}</span>
              </div>
            </div>
          </div>

          {/* Actions */}
          <div className="flex justify-center pt-4">
            <Button
              onClick={onRecheck}
              disabled={isRechecking}
              className="bg-brand-500 hover:scale-[1.025] hover:-translate-y-0.5 hover:shadow-md hover:shadow-brand-500/25 hover:ring-2 hover:ring-brand-400/35 hover:ring-offset-1 active:scale-[0.98] active:translate-y-0 active:shadow-xs transition-all duration-150 text-white px-8 py-3 shadow-xs font-medium"
            >
              {isRechecking ? (
                <>
                  <RefreshCw className="h-4 w-4 mr-2 animate-spin" />
                  {__('Checking...', 'digispot-ai')}
                </>
              ) : (
                <>
                  <RefreshCw className="h-4 w-4 mr-2" />
                  {__('Test Again', 'digispot-ai')}
                </>
              )}
            </Button>
          </div>
        </div>
      </Card>
    </div>
  )
}