export interface ImageData {
    url: string;
    alt: string;
    width: number;
    height: number;
}

export interface OGCardData {
    title: string;
    site_name: string;
    description: string;
    type: string;
    locale: string;
    image: ImageData;
}

export interface TwitterCardData {
    card: string;
    site: string;
    title: string;
    description: string;
    image: ImageData;
}

export type SuggestionData = {
    pageId: number;
    issueType: string;
    currentValue: string;
    suggestion: string;
};