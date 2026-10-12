import { apiCall } from './getApi';

/** Mirrors Digispot_Graph_Builder::assemble() (PHP). */
export interface GraphPageNode {
  id: string;
  type: 'page';
  label: string;
  url: string;
  post_type: string;
  post_id: number;
  grade: string | null;
  score: number | null;
  critical: number | null;
  author: string | null;
  lang: string;
  noindex: boolean;
  clicks: number;
  authority: number;
  cluster: string | null;
  inbound: number;
  outbound: number;
  focus: string | null;
  /** First H1 from the stored content facts (schema 5+). */
  h1?: string | null;
  /** What the page is for: focus keyword, else H1, else title (schema 5+). */
  target?: string;
  target_source?: 'focus' | 'h1' | 'title';
  /** No internal links in, not the front page, not noindex (schema 3+). */
  orphan?: boolean;
}

export interface GraphOtherNode {
  id: string;
  type: 'term' | 'person' | 'query';
  label: string;
  [key: string]: unknown;
}

export type GraphNode = GraphPageNode | GraphOtherNode;

export interface GraphLink {
  source: string;
  target: string;
  relation: 'links_to' | 'in_term' | 'authored_by' | 'ranks_for' | 'targets' | 'similar_to';
  weight: number;
  [key: string]: unknown;
}

export interface GraphCluster {
  id: string;
  label: string;
  size: number;
  members_count: number;
  clicks: number;
  head_query: string | null;
  pillar: string | null;
  pillar_title: string | null;
  /** Stable across rebuilds while the top keywords hold (schema 5+). */
  key?: string;
  /** Where the name came from: the site's category/tag, a shared phrase, a search query, a page title. */
  label_source?: 'term' | 'phrase' | 'query' | 'page' | 'locations' | 'none';
  /** Identity keywords the pages share, most-shared first: why they are grouped (schema 5+). */
  keywords?: string[];
  /** Strongest member by in-cluster links (the suggestion when there is no pillar). */
  pillar_candidate?: string;
  pillar_candidate_title?: string;
}

export interface GraphInsights {
  orphans: { page: string; title: string; clicks: number; cluster: string | null }[];
  cannibal_pairs: {
    query: string;
    a: string;
    b: string;
    a_title: string;
    b_title: string;
    a_clicks: number;
    b_clicks: number;
    impressions: number;
    window_days: number;
  }[];
  declared_vs_actual: { page: string; title: string; focus: string; top_queries: string[]; clicks: number }[];
  /** Focus keyword matches an earned query only as a close variant (not counted as a mismatch). */
  close_variants?: { page: string; title: string; focus: string; query: string; clicks: number }[];
  no_pillar_clusters: { cluster: string; label: string; size: number }[];
  link_candidates: { from: string; to: string; from_title: string; to_title: string; anchor?: string; score: number }[];
}

export interface SiteGraph {
  schema_version: number;
  generated_at: string;
  tier: 'S' | 'M' | 'L';
  truncated: boolean;
  method?: string;
  published: number;
  has_gsc: boolean;
  /** Any page has an audit grade (older payloads: absent). */
  has_audit?: boolean;
  /** admin_url('post.php?post=%d&action=edit'). */
  edit_url?: string;
  window_days: number;
  cached?: boolean;
  stats: {
    nodes: number;
    edges: number;
    by_type: Record<string, number>;
    by_relation: Record<string, number>;
    clusters: number;
    build_ms: number;
    peak_mem: number;
  };
  nodes: GraphNode[];
  links: GraphLink[];
  clusters: GraphCluster[];
  insights: GraphInsights;
  /** Totals before the insight lists were capped (orphans list holds at most 100). */
  counts?: { orphans: number };
  /** Pages with any outgoing row in the link map (it fills on save until the content backfill). */
  link_coverage?: { pages_with_links: number; pages: number };
}

/** GET /graph — computed on request, cached server-side by fingerprint. */
export async function getSiteGraph(refresh = false): Promise<SiteGraph> {
  return apiCall<SiteGraph>(`/graph${refresh ? '?refresh=1' : ''}`);
}
