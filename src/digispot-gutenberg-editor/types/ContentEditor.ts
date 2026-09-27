export interface ContentSuggestion {
    pageId: number;
    issueType: string;
    currentValue: string;
    suggestion: string;
    title?: string;
    description?: string;
}

export interface ContentEditorState {
    originalContent: string;
    currentContent: string;
    suggestedContent: string;
    isContentModified: boolean;
    highlightedRanges: TextRange[];
}

export interface TextRange {
    start: number;
    end: number;
    type: 'addition' | 'deletion' | 'modification';
}

export interface ContentUpdateRequest {
    id: number;
    type: string;
    changes: {
        content: string;
    };
}

export interface ContentFieldProps {
    label: string;
    originalContent: string;
    currentContent: string;
    suggestedContent: string;
    onApply: (content: string) => void;
    onCancel: () => void;
    isModified: boolean;
    highlightedRanges?: TextRange[];
} 