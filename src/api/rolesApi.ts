/** Team access: which roles get the Digispot levels (GET/POST /roles, administrators only). */
import { apiCall, apiSend } from './getApi';

export interface TeamRole {
  slug: string;
  name: string;
  /** "Use SEO tools" granted to the role. */
  manage_seo: boolean;
  /** "Change Digispot settings" granted to the role. */
  manage_settings: boolean;
  /** WordPress lets the role edit posts or pages (so it already edits the SEO of those). */
  edits_content: boolean;
  /** WordPress lets the role edit other people's content (Editors…). */
  edits_others: boolean;
  /** Opens the SEO workspace today (granted, or included by default). */
  workspace: boolean;
  users: number;
}

export interface TeamAccess {
  restricted: boolean;
  roles: TeamRole[];
  administrators: number;
  agent_accounts: number;
  new_user_url: string;
  users_url: string;
}

export interface TeamAccessChange {
  restricted?: boolean;
  roles?: Array<{ slug: string; manage_seo?: boolean; manage_settings?: boolean }>;
}

export function getTeamAccess(): Promise<TeamAccess> {
  return apiCall<TeamAccess>('/roles');
}

export function saveTeamAccess(change: TeamAccessChange): Promise<TeamAccess> {
  return apiSend<TeamAccess>('/roles', change);
}


/** Digispot level a person or role ends up with. */
export type TeamLevel = 'admin' | 'settings' | 'workspace' | 'writer' | 'none';

export interface TeamPerson {
  id: number;
  name: string;
  email: string;
  login: string;
  avatar: string;
  role: string;
  role_name: string;
  level: TeamLevel;
  is_self: boolean;
  is_agent: boolean;
  /** The current user may change this person's role. */
  can_promote: boolean;
  edit_url: string;
  /** WordPress's own delete (single site) or remove (multisite) confirmation screen. */
  remove_url: string;
  remove_kind: 'delete' | 'remove';
}

export interface AssignableRole {
  slug: string;
  name: string;
  level: TeamLevel;
}

export interface TeamPeople {
  people: TeamPerson[];
  total: number;
  page: number;
  per_page: number;
  roles: AssignableRole[];
  can_create: boolean;
  users_url: string;
}

export function getTeamPeople(params: { search?: string; role?: string; page?: number } = {}): Promise<TeamPeople> {
  const q = new URLSearchParams();
  if (params.search) q.set('search', params.search);
  if (params.role) q.set('role', params.role);
  if (params.page && params.page > 1) q.set('page', String(params.page));
  const qs = q.toString();
  return apiCall<TeamPeople>('/roles/people' + (qs ? '?' + qs : ''));
}

export function addTeamPerson(body: { email: string; first_name?: string; last_name?: string; role: string; notify?: boolean }): Promise<{ person: TeamPerson; created: boolean }> {
  return apiSend('/roles/people', body);
}

export function changeTeamRole(id: number, role: string): Promise<{ person: TeamPerson }> {
  return apiSend(`/roles/people/${id}`, { role });
}
