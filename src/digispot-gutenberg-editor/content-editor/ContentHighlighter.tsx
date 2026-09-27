// Get React from WordPress
declare const wp: any;

import { TextRange } from '../types/ContentEditor';

export class ContentHighlighter {
    static findDifferences(originalText: string, newText: string): TextRange[] {
        // Simple diff algorithm - can be enhanced later with more sophisticated diffing
        const ranges: TextRange[] = [];
        
        if (originalText === newText) {
            return ranges;
        }
        
        // For now, mark the entire content as modified if it's different
        // This is a simplified approach - real diff algorithms would be more complex
        if (newText.length > 0) {
            ranges.push({
                start: 0,
                end: newText.length,
                type: 'modification'
            });
        }
        
        return ranges;
    }

    static highlightText(text: string, ranges: TextRange[]): string {
        if (ranges.length === 0) {
            return text;
        }
        
        // Sort ranges by start position
        const sortedRanges = ranges.sort((a, b) => a.start - b.start);
        
        let result = '';
        let lastEnd = 0;
        
        for (const range of sortedRanges) {
            // Add text before the range
            result += text.substring(lastEnd, range.start);
            
            // Add highlighted text
            const highlightedText = text.substring(range.start, range.end);
            const highlightStyle = this.getHighlightStyle(range.type);
            result += `<span style="${highlightStyle}">${highlightedText}</span>`;
            
            lastEnd = range.end;
        }
        
        // Add remaining text
        result += text.substring(lastEnd);
        
        return result;
    }

    static getHighlightStyle(type: 'addition' | 'deletion' | 'modification'): string {
        switch (type) {
            case 'addition':
                return 'background-color: rgba(34, 197, 94, 0.2); padding: 2px 4px; border-radius: 3px; border-left: 3px solid #22c55e;';
            case 'deletion':
                return 'background-color: rgba(239, 68, 68, 0.2); padding: 2px 4px; border-radius: 3px; border-left: 3px solid #ef4444; text-decoration: line-through;';
            case 'modification':
                return 'background-color: rgba(59, 130, 246, 0.2); padding: 2px 4px; border-radius: 3px; border-left: 3px solid #3b82f6;';
            default:
                return '';
        }
    }
}

// React component for displaying highlighted content
export default function ContentHighlighterComponent({ 
    originalContent, 
    newContent, 
    className = '' 
}: {
    originalContent: string;
    newContent: string;
    className?: string;
}) {
    const el = wp.element.createElement;
    
    const ranges = ContentHighlighter.findDifferences(originalContent, newContent);
    const highlightedText = ContentHighlighter.highlightText(newContent, ranges);
    
    return el('div', {
        className: className,
        dangerouslySetInnerHTML: { __html: highlightedText },
        style: {
            lineHeight: '1.6',
            fontSize: '14px',
            whiteSpace: 'pre-wrap'
        }
    });
} 